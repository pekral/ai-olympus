'use strict';

// Invoked by the installed command integration tests. Fake bytes exercise storage, never playback.
const {test, before, after} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const {EventEmitter} = require('node:events');
const {openAttempt, runAttempt, cleanup} = require('./acceptance-video.cjs');
const acceptanceTest = require('./acceptance-video-fixture.cjs');

const cwd = process.cwd();
let project, root;
const opts = {runDir: '.codex/run', criterion: 'AC-1', viewport: 'mobile', revision: 'a'.repeat(40),
  attempt: 0, video: 'retain-on-failure', contextOptions: {locale: 'cs-CZ', viewport: {width: 390, height: 844}}};
before(() => {
  project = fs.realpathSync(fs.mkdtempSync(path.join(os.tmpdir(), 'acceptance-video-test-')));
  process.chdir(project);
  execFileSync('git', ['init', '-q']);
  fs.writeFileSync('.gitignore', '.codex/run/\n.claude/run/\n');
  root = path.join(project, opts.runDir, 'acceptance-videos');
});
after(() => { process.chdir(cwd); fs.rmSync(project, {recursive: true, force: true}); });

function browser(behavior = {}) {
  const calls = [];
  return {calls, async newContext(options) {
    calls.push(options);
    if (behavior.rejectAll || (options.recordVideo && behavior.rejectRecording)) throw Error('setup');
    const context = new EventEmitter();
    const pages = [];
    let closed = false;
    context.pages = () => [...pages];
    context.newPage = async () => {
      const index = pages.length;
      const file = options.recordVideo && path.join(options.recordVideo.dir, 'raw-' + index + '.webm');
      const page = {video: () => file ? {path: async () => {
        assert.equal(closed, true, 'context must be closed before reading the recording');
        if (behavior.failSave || behavior.rejectPathAt === index) throw Error('private data must never be reported');
        if (behavior.hangPathAt === index) return new Promise(() => {});
        if (behavior.onPath) behavior.onPath(file);
        return file;
      }} : null};
      pages.push(page);
      context.emit('page', page);
      return page;
    };
    context.close = async () => {
      if (behavior.hangClose) return new Promise(() => {});
      await Promise.resolve();
      closed = true;
      if (options.recordVideo) {
        pages.forEach((_, i) => fs.writeFileSync(path.join(options.recordVideo.dir, 'raw-' + i + '.webm'),
          behavior.emptyPageAt === i ? '' : 'fixture'));
        if (behavior.afterClose) behavior.afterClose(options.recordVideo.dir);
      }
    };
    return context;
  }};
}

async function failure(configuration = opts, behavior = {}) {
  const attempt = await openAttempt(browser(behavior), configuration);
  await attempt.context.newPage();
  return await attempt.finish('failed');
}

test('failed pages and popup have private, per-attempt references after a passing retry', async () => {
  const engine = browser();
  const outcome = Error('the acceptance assertion');
  let first, retry;
  await assert.rejects(runAttempt(engine, opts, async ({context}) => {
    await context.newPage();
    await context.newPage();
    throw outcome;
  }, evidence => { first = evidence; }), error => error === outcome);
  assert.equal(first.status, 'retained');
  assert.equal(first.files.length, 2);
  const dir = path.dirname(first.files[0]);
  const record = JSON.parse(fs.readFileSync(path.join(dir, 'attempt.json')));
  assert.deepEqual([record.criterion, record.viewport, record.revision, record.attempt, record.outcome],
    ['AC-1', 'mobile', opts.revision, 0, 'failed']);
  assert.equal(record.expiresAt - record.finalizedAt, 7 * 86400000);
  assert.equal(fs.statSync(dir).mode & 0o777, 0o700);
  for (const file of [...first.files, path.join(dir, 'attempt.json')]) assert.equal(fs.statSync(file).mode & 0o777, 0o600);
  const beforeRetry = fs.readdirSync(root).sort();
  const value = await runAttempt(engine, {...opts, attempt: 1}, async ({context}) => {
    await context.newPage(); return 17;
  }, evidence => { retry = evidence; });
  assert.equal(value, 17);
  assert.deepEqual([retry.attempt, retry.outcome, retry.status, retry.files], [1, 'passed', 'discarded', []]);
  assert.deepEqual(fs.readdirSync(root).sort(), beforeRetry);
  first.files.forEach(file => assert.equal(fs.readFileSync(file, 'utf8'), 'fixture'));
});

test('a broken page keeps the valid recording, manifest and error stage through a passing retry', async () => {
  for (const behavior of [{emptyPageAt: 1}, {rejectPathAt: 1}, {hangPathAt: 1}, {rejectPathAt: 0},
    {afterClose: raw => {
      const file = path.join(raw, 'raw-1.webm');
      fs.unlinkSync(file);
      fs.symlinkSync(path.join(project, 'outside-recording'), file);
    }}]) {
    const original = Error('main-page acceptance assertion');
    let first, retry, actions = 0;
    await assert.rejects(runAttempt(browser(behavior), opts, async ({context}) => {
      actions++;
      await context.newPage(); await context.newPage();
      throw original;
    }, row => { first = row; }), error => error === original);
    assert.deepEqual([actions, first.outcome, first.status, first.stage, first.files.length],
      [1, 'failed', 'error', 'recording-save', 1]);
    const file = first.files[0], dir = path.dirname(file);
    const record = JSON.parse(fs.readFileSync(path.join(dir, 'attempt.json')));
    assert.deepEqual([record.criterion, record.viewport, record.revision, record.attempt, record.outcome,
      record.status, record.stage, record.files], [opts.criterion, opts.viewport, opts.revision, 0,
      'failed', 'error', 'recording-save', [path.basename(file)]]);
    const expectedFile = behavior.rejectPathAt === 0 ? 'page-2.webm' : 'page-1.webm';
    assert.deepEqual(fs.readdirSync(dir).sort(), ['attempt.json', expectedFile]);
    assert.equal(fs.readFileSync(file, 'utf8'), 'fixture');
    const beforeRetry = fs.readdirSync(root).sort();
    await runAttempt(browser(), {...opts, attempt: 1}, async ({context}) => {
      actions++; await context.newPage();
    }, row => { retry = row; });
    assert.deepEqual([actions, retry.outcome, retry.status, retry.files], [2, 'passed', 'discarded', []]);
    assert.deepEqual(fs.readdirSync(root).sort(), beforeRetry);
    assert.equal(fs.readFileSync(file, 'utf8'), 'fixture');
  }
});

test('recording setup fallback executes each scenario once, preserving its options and result', async () => {
  for (const fails of [false, true]) {
    const engine = browser({rejectRecording: true});
    let actions = 0, evidence;
    const original = Error('scenario');
    const work = runAttempt(engine, opts, async () => {
      actions++;
      if (fails) throw original;
      return 9;
    }, row => { evidence = row; });
    if (fails) await assert.rejects(work, error => error === original);
    else assert.equal(await work, 9);
    assert.deepEqual([actions, engine.calls.length, evidence.status, evidence.stage], [1, 2, 'unavailable', 'recording-setup']);
    assert.deepEqual(engine.calls[1], opts.contextOptions);
    const {recordVideo, ...recorded} = engine.calls[0];
    assert.ok(recordVideo.dir);
    assert.deepEqual(recorded, engine.calls[1]);
  }
  let actions = 0;
  const engine = browser({rejectAll: true});
  await assert.rejects(runAttempt(engine, opts, () => { actions++; }), /setup/);
  assert.deepEqual([engine.calls.length, actions], [2, 0]);
});

test('a late recording context is closed without replaying the completed fallback scenario', async () => {
  const ordinary = browser();
  const before = fs.readdirSync(root).sort();
  let resolveRecorded, actions = 0, lateClosed = 0, evidence;
  const engine = {newContext(options) {
    if (options.recordVideo) return new Promise(resolve => { resolveRecorded = resolve; });
    return ordinary.newContext(options);
  }};
  const result = await runAttempt(engine, opts, async () => { actions++; return 11; }, row => { evidence = row; });
  assert.deepEqual([result, actions, ordinary.calls.length, evidence.status], [11, 1, 1, 'unavailable']);
  resolveRecorded({close: async () => { lateClosed++; }});
  await new Promise(resolve => setImmediate(resolve));
  assert.equal(lateClosed, 1);
  assert.deepEqual(fs.readdirSync(root).sort(), before);
});

test('runner adapter reads retry and actual status and never uses the stock recording context', async () => {
  const evidence = [];
  const base = {extend: definitions => definitions};
  const {acceptanceAttempt: [fixture, spec]} = acceptanceTest(base, () => opts, row => evidence.push(row));
  assert.equal(spec.auto, undefined); // An API-only spec never requests the named fixture.
  const engine = browser();
  let actions = 0;
  for (const [retry, status] of [[0, 'failed'], [1, 'passed']]) {
    const info = {retry, status: undefined};
    await fixture({browser: engine, video: 'retain-on-failure', contextOptions: {baseURL: 'http://127.0.0.1'}},
      async ({context}) => { actions++; await context.newPage(); info.status = status; }, info);
  }
  assert.equal(actions, 2);
  assert.deepEqual(evidence.map(row => [row.attempt, row.outcome, row.status]), [[0, 'failed', 'retained'], [1, 'passed', 'discarded']]);
  assert.ok(fs.existsSync(evidence[0].files[0]));
  assert.equal(engine.calls[0].baseURL, 'http://127.0.0.1');
  assert.deepEqual(engine.calls[0].viewport, opts.contextOptions.viewport);
  const fallback = browser({rejectRecording: true});
  const original = Error('runner assertion');
  await assert.rejects(fixture({browser: fallback, video: 'retain-on-failure', contextOptions: {}}, async () => {
    actions++; throw original;
  }, {retry: 2, status: 'failed'}), error => error === original);
  assert.deepEqual([actions, fallback.calls.length, evidence[2].status], [3, 2, 'unavailable']);
});

test('recorder save, metadata and discard errors have their own stage and leave assertions intact', async () => {
  for (const [behavior, expected, successful] of [
    [{failSave: true}, 'recording-save', false],
    [{onPath: file => fs.writeFileSync(path.join(path.dirname(path.dirname(file)), 'ready', 'attempt.json'), 'foreign')}, 'metadata', false],
    [{afterClose: raw => fs.symlinkSync('/missing', path.join(raw, 'unowned.webm'))}, 'discard', true],
  ]) {
    const original = Error('original verdict');
    let evidence;
    const action = runAttempt(browser(behavior), opts, async ({context}) => {
      await context.newPage(); if (!successful) throw original; return 3;
    }, row => { evidence = row; });
    if (successful) assert.equal(await action, 3);
    else await assert.rejects(action, error => error === original);
    assert.deepEqual([evidence.status, evidence.stage, evidence.files], ['error', expected, []]);
    assert.ok(!JSON.stringify(evidence).includes('private data'));
  }
  const attempt = await openAttempt(browser({hangClose: true}), opts);
  const start = Date.now();
  const first = attempt.finish('passed');
  assert.equal(attempt.finish('failed'), first);
  const row = await first;
  assert.deepEqual([row.status, row.stage, row.outcome], ['error', 'context-close', 'passed']);
  assert.ok(Date.now() - start < 8000);
});

test('private pixels and off-mode are discarded without touching the result', async () => {
  const before = fs.readdirSync(root).sort();
  const privateAttempt = await openAttempt(browser(), opts);
  await privateAttempt.context.newPage(); privateAttempt.discardVideo();
  assert.equal((await privateAttempt.finish('failed')).status, 'discarded');
  const disabled = browser();
  const attempt = await openAttempt(disabled, {...opts, video: 'off'});
  assert.equal((await attempt.finish('failed')).status, 'unavailable');
  assert.deepEqual(disabled.calls, [opts.contextOptions]);
  assert.deepEqual(fs.readdirSync(root).sort(), before);
});

test('expiry removes only complete, owned, regular files and leaves active or uncertain entries', async () => {
  async function expire() {
    const row = await failure({...opts, retentionDays: 2});
    const dir = path.dirname(row.files[0]), file = path.join(dir, 'attempt.json');
    const record = JSON.parse(fs.readFileSync(file));
    assert.equal(record.expiresAt - record.finalizedAt, 2 * 86400000);
    return {dir, file, video: row.files[0], record};
  }
  const expired = await expire(), forged = await expire(), linked = await expire(), fresh = await failure();
  const active = await openAttempt(browser(), opts);
  const sentinel = path.join(project, 'sentinel');
  fs.writeFileSync(sentinel, 'keep');
  for (const item of [expired, forged, linked]) {
    item.record.createdAt = 1; item.record.finalizedAt = 2; item.record.expiresAt = 3;
    if (item === forged) item.record.files = ['../../sentinel'];
    if (item === linked) { fs.unlinkSync(item.video); fs.symlinkSync(sentinel, item.video); }
    fs.writeFileSync(item.file, JSON.stringify(item.record));
  }
  fs.writeFileSync(path.join(root, 'unrelated'), 'keep');
  cleanup('.codex/run');
  assert.equal(fs.existsSync(expired.dir), false);
  assert.ok(fs.existsSync(forged.file) && fs.existsSync(linked.file) && fs.existsSync(fresh.files[0]));
  assert.equal(fs.readFileSync(sentinel, 'utf8'), 'keep');
  assert.equal(fs.readFileSync(path.join(root, 'unrelated'), 'utf8'), 'keep');
  await active.context.newPage();
  assert.equal((await active.finish('failed')).status, 'retained');
  assert.throws(() => cleanup('../../other'));
  fs.symlinkSync(project, path.join(project, '.claude'));
  const storageFailure = await failure({...opts, runDir: '.claude/run'});
  assert.deepEqual([storageFailure.status, storageFailure.stage], ['unavailable', 'storage']);
});
