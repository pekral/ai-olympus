'use strict';

const fs = require('node:fs');
const path = require('node:path');
const {randomUUID} = require('node:crypto');
const {execFileSync} = require('node:child_process');

const day = 86_400_000;
const budget = 3000;
const uuid = /^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/;
const pageName = /^page-[1-9]\d*\.webm$/;
const failed = new Set(['failed', 'timedOut', 'interrupted']);
const discard = new Set(['passed', 'skipped']);
const metadata = 'attempt.json';

function directory(dir, privateMode = false) {
  const stat = fs.lstatSync(dir);
  if (!stat.isDirectory() || fs.realpathSync(dir) !== dir ||
      (privateMode && (stat.uid !== process.getuid() || (stat.mode & 0o077) !== 0))) {
    throw Error('unsafe-directory');
  }
  return dir;
}

function childDirectory(parent, name, privateMode = false) {
  directory(parent);
  const dir = path.join(parent, name);
  try { fs.mkdirSync(dir, {mode: 0o700}); } catch (error) { if (error.code !== 'EEXIST') throw error; }
  return directory(dir, privateMode);
}

function regular(file) {
  directory(path.dirname(file), true);
  const stat = fs.lstatSync(file);
  if (!stat.isFile() || stat.nlink !== 1 || stat.uid !== process.getuid() || fs.realpathSync(file) !== file) {
    throw Error('unsafe-file');
  }
  return stat;
}

function store(runDir) {
  if (!['.claude/run', '.codex/run'].includes(runDir)) throw Error('invalid-harness');
  const git = (...args) => execFileSync('git', args, {encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'], timeout: 500});
  const main = git('worktree', 'list', '--porcelain', '-z').split('\0')[0];
  if (!main.startsWith('worktree ')) throw Error('missing-worktree');
  const project = fs.realpathSync(main.slice('worktree '.length));
  const relative = runDir + '/acceptance-videos';
  git('-C', project, 'check-ignore', '-q', '--', relative + '/');
  if (git('-C', project, 'ls-files', '--', relative) !== '') throw Error('tracked-storage');
  const harness = childDirectory(project, runDir.split('/')[0]);
  const run = childDirectory(harness, 'run');
  const root = path.join(run, 'acceptance-videos');
  const marker = path.join(root, '.owner');
  let created = false;
  try { fs.mkdirSync(root, {mode: 0o700}); created = true; }
  catch (error) { if (error.code !== 'EEXIST') throw error; }
  directory(root, true);
  if (created) fs.writeFileSync(marker, randomUUID(), {flag: 'wx', mode: 0o600});
  if (regular(marker).size !== 36) throw Error('invalid-owner');
  const owner = fs.readFileSync(marker, 'utf8');
  if (!uuid.test(owner)) throw Error('invalid-owner');
  return {root, owner, relative};
}

function collectExpired(storage) {
  const root = directory(storage.root, true);
  const scanDeadline = Date.now() + 300;
  const entries = fs.readdirSync(root);
  // Start at different entries on successive bounded sweeps of a busy checkout.
  const start = Math.floor(Math.random() * entries.length);
  for (let scanned = 0; scanned < entries.length; scanned++) {
    if (Date.now() >= scanDeadline) break;
    const name = entries[(start + scanned) % entries.length];
    if (!name.startsWith('attempt-') || !uuid.test(name.slice(8))) continue;
    const dir = path.join(root, name);
    try {
      directory(dir, true);
      const file = path.join(dir, metadata);
      if (regular(file).size > 65536) continue;
      const record = JSON.parse(fs.readFileSync(file, 'utf8'));
      if (record.version !== 1 || record.owner !== storage.owner || record.id !== name.slice(8) || Object.values(identity(record)).includes(null) ||
          !failed.has(record.outcome) || !['retained', 'unavailable', 'error'].includes(record.status) ||
          !Number.isSafeInteger(record.createdAt) || !Number.isSafeInteger(record.finalizedAt) ||
          record.createdAt > record.finalizedAt ||
          !Number.isSafeInteger(record.expiresAt) || record.expiresAt <= record.finalizedAt ||
          record.expiresAt > Date.now() || !Array.isArray(record.files) ||
          new Set(record.files).size !== record.files.length || !record.files.every(item => typeof item === 'string' && pageName.test(item))) continue;
      const expected = [...new Set(record.files), metadata].sort();
      if (JSON.stringify(expected) !== JSON.stringify(fs.readdirSync(dir).sort())) continue;
      // Check the whole set before unlinking the first file. Never follow a stored path.
      for (const child of expected) regular(path.join(dir, child));
      // Claim this finalized attempt atomically. An interrupted expiry cannot lock unrelated attempts.
      const claim = path.join(root, '.expiring-' + record.id);
      if (fs.existsSync(claim)) continue;
      fs.renameSync(dir, claim);
      for (const child of [...record.files, metadata]) {
        const target = path.join(directory(claim, true), child);
        regular(target);
        fs.unlinkSync(target);
      }
      fs.rmdirSync(claim);
    } catch { /* Active, incomplete or unrecognised ownership remains untouched. */ }
  }
}

function cleanup(runDir) {
  collectExpired(store(runDir));
}

function bounded(promise, deadline) {
  let timer;
  return Promise.race([promise, new Promise((_, reject) => {
    timer = setTimeout(() => reject(Error('evidence-timeout')), Math.max(0, deadline - Date.now()));
  })]).finally(() => clearTimeout(timer));
}

function identity(options) {
  const {criterion, viewport, revision, attempt} = options;
  const label = /^[A-Za-z0-9][A-Za-z0-9._-]{0,79}$/;
  return {
    criterion: typeof criterion === 'string' && label.test(criterion) ? criterion : null,
    viewport: typeof viewport === 'string' && label.test(viewport) ? viewport : null,
    revision: typeof revision === 'string' && /^(?:[0-9a-f]{40}|[0-9a-f]{64})$/.test(revision) ? revision : null,
    attempt: Number.isSafeInteger(attempt) && attempt >= 0 ? attempt : null,
  };
}

function allocate(options) {
  const {runDir, retentionDays = 7} = options;
  const fields = identity(options);
  if (Object.values(fields).includes(null) || !Number.isSafeInteger(retentionDays) || retentionDays <= 0 ||
      !Number.isSafeInteger(Date.now() + retentionDays * day)) throw Error('invalid-attempt');
  const storage = store(runDir);
  collectExpired(storage);
  const id = randomUUID();
  const dir = path.join(storage.root, '.active-' + id);
  fs.mkdirSync(dir, {mode: 0o700});
  const raw = childDirectory(dir, 'raw', true);
  return {storage, id, dir, raw, createdAt: Date.now(), retentionDays};
}

// A newly allocated raw directory is exclusive to this BrowserContext. A foreign entry or link stops removal.
function clearRaw(slot) {
  directory(slot.dir, true);
  directory(slot.raw, true);
  const names = fs.readdirSync(slot.raw);
  for (const name of names) {
    if (!/^[\w.-]+\.webm$/.test(name)) throw Error('unexpected-recording-file');
    regular(path.join(slot.raw, name));
  }
  for (const name of names) fs.unlinkSync(path.join(directory(slot.raw, true), name));
  fs.rmdirSync(slot.raw);
}

function removeEmptyAttempt(slot) {
  clearRaw(slot);
  fs.rmdirSync(directory(slot.dir, true));
}

async function openAttempt(browser, options) {
  const {recordVideo, ...contextOptions} = options.contextOptions || {};
  let context, slot, stage, pendingSetup = false;
  const videos = new Set();
  if (options.video === 'retain-on-failure') {
    try {
      stage = 'storage';
      slot = allocate(options);
      stage = 'recording-setup';
      const opening = Promise.resolve().then(() => browser.newContext({...contextOptions, recordVideo: {...recordVideo, dir: slot.raw}}));
      try {
        context = await bounded(opening, Date.now() + budget);
      } catch (error) {
        // A timed-out setup may still resolve. Close that unused context without replaying any actions.
        pendingSetup = true;
        opening.then(async late => { await late.close(); removeEmptyAttempt(slot); },
          () => removeEmptyAttempt(slot)).catch(() => {});
        throw error;
      }
      const capture = page => {
        try {
          const video = page.video();
          if (video) videos.add(video);
          else stage = 'page-recording';
        } catch { stage = 'page-recording'; }
      };
      stage = undefined;
      context.on('page', capture);
      context.pages().forEach(capture);
    } catch { stage ||= 'page-recording'; }
  }
  // Failure here is genuine browser setup failure and belongs to the scenario.
  if (!context) context = await browser.newContext(contextOptions);
  let finishing;
  let privatePixels = true;
  async function finalize(outcome) {
    const deadline = Date.now() + budget;
    const evidence = {...identity(options), outcome, status: 'unavailable', files: []};
    const files = [];
    let ready;
    try {
      const closing = Promise.resolve().then(() => context.close());
      try { await bounded(closing, deadline); }
      catch {
        if (slot && !pendingSetup) closing.then(() => removeEmptyAttempt(slot)).catch(() => {});
        return {...evidence, status: 'error', stage: 'context-close'};
      }
      if (!slot || pendingSetup) return {...evidence, stage: stage || 'recording-off'};
      // page.video() handles were collected before closing, including popups that have since closed.
      if (!privatePixels || discard.has(outcome) || !failed.has(outcome)) {
        stage = 'discard';
        removeEmptyAttempt(slot);
        return {...evidence, status: 'discarded'};
      }
      let captureError = stage;
      stage = 'recording-save';
      // Each path gets the same deadline. A single rejected or timed-out popup cannot mask a ready page.
      const destinationDir = path.join(directory(slot.dir, true), 'ready');
      fs.mkdirSync(destinationDir, {mode: 0o700});
      ready = destinationDir;
      const paths = await Promise.allSettled([...videos].map(video =>
        bounded(Promise.resolve().then(() => video.path()), deadline)));
      const seen = new Set();
      for (const [index, result] of paths.entries()) {
        try {
          if (result.status === 'rejected') throw Error('unavailable-recording');
          const source = result.value;
          if (seen.has(source)) continue;
          if (path.dirname(source) !== slot.raw || path.extname(source) !== '.webm' || regular(source).size === 0) {
            throw Error('invalid-recording');
          }
          const name = 'page-' + (index + 1) + '.webm';
          const destination = path.join(directory(ready, true), name);
          fs.chmodSync(source, 0o600);
          fs.linkSync(source, destination);
          try { fs.unlinkSync(source); } catch (error) { fs.unlinkSync(destination); throw error; }
          files.push(name);
          seen.add(source);
        } catch { captureError ||= 'recording-save'; }
      }
      // Only verified outputs move into the finalized bundle, even if raw cleanup encounters an unsafe entry.
      try { clearRaw(slot); } catch { captureError ||= 'recording-cleanup'; }
      stage = 'metadata';
      const contents = fs.readdirSync(directory(ready, true));
      if (contents.length !== files.length || contents.some(name => !files.includes(name))) throw Error('unexpected-output');
      for (const name of files) {
        if (regular(path.join(ready, name)).size === 0) throw Error('missing-output');
      }
      const finalizedAt = Date.now();
      const status = captureError ? 'error' : files.length ? 'retained' : 'unavailable';
      const record = {...evidence, status, files, version: 1, owner: slot.storage.owner, id: slot.id,
        createdAt: slot.createdAt, finalizedAt, expiresAt: finalizedAt + slot.retentionDays * day};
      if (captureError) record.stage = captureError;
      fs.writeFileSync(path.join(directory(ready, true), metadata), JSON.stringify(record), {flag: 'wx', mode: 0o600});
      const finalName = 'attempt-' + slot.id;
      fs.renameSync(ready, path.join(directory(slot.storage.root, true), finalName));
      try { fs.rmdirSync(directory(slot.dir, true)); } catch { /* Leave incomplete raw cleanup in private active storage. */ }
      return {...evidence, status, ...(captureError ? {stage: captureError} : {}),
        files: files.map(name => path.posix.join(slot.storage.relative, finalName, name))};
    } catch {
      // The context has closed. Discard only data created by this attempt; leave an unrecognised entry alone.
      if (slot && !pendingSetup) {
        try {
          if (ready && fs.existsSync(ready)) {
            for (const name of files) {
              const file = path.join(directory(ready, true), name);
              regular(file);
              fs.unlinkSync(file);
            }
            fs.rmdirSync(directory(ready, true));
          }
          if (fs.existsSync(slot.raw)) clearRaw(slot);
          fs.rmdirSync(directory(slot.dir, true));
        } catch { /* The stage in the handoff identifies incomplete private cleanup. */ }
      }
      return {...evidence, status: 'error', stage};
    } finally {
      if (slot) {
        try { collectExpired(slot.storage); } catch { /* Cleanup can be retried independently. */ }
      }
    }
  }
  return {
    context,
    discardVideo() { privatePixels = false; },
    finish(outcome, onEvidence) {
      finishing ||= finalize(outcome).then(async evidence => {
        if (onEvidence) {
          try { await bounded(Promise.resolve().then(() => onEvidence(evidence)), Date.now() + budget); }
          catch { /* Evidence handoff never replaces the scenario's own result. */ }
        }
        return evidence;
      });
      return finishing;
    },
  };
}

async function runAttempt(browser, options, scenario, onEvidence) {
  const attempt = await openAttempt(browser, options);
  let outcome = 'failed';
  try {
    const value = await scenario(attempt);
    outcome = 'passed';
    return value;
  } finally {
    await attempt.finish(outcome, onEvidence);
  }
}

module.exports = {openAttempt, runAttempt, cleanup};
