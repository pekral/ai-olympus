'use strict';

// Only the public part of the confirmed review is mirrored. No tracker or model calls.
const fs = require('node:fs');
const path = require('node:path');
const {createHash} = require('node:crypto');
const {execFileSync} = require('node:child_process');
const {approved} = require('../pr-artifacts.cjs');

const digest = bytes => createHash('sha256').update(bytes).digest('hex');
const json = file => JSON.parse(fs.readFileSync(file,'utf8'));
const valid = value => { if (!value) throw Error('Invalid public evidence'); };
const number = n => Number.isSafeInteger(n) && n >= 0 ? n : '—';

function cell(value) {
  valid(typeof value === 'string' && value.length <= 500 && !/[\p{Cc}\p{Cf}]/u.test(value));
  return value.replace(/[^\p{L}\p{N} ,.-]/gu, c => '&#'+c.codePointAt(0)+';');
}

function link(root, files, ref) {
  const [file,line] = ref.split('#L');
  valid(!file.split('/').some(part => ['.','..',''].includes(part)));
  valid(files.has(file) && files.get(file).status !== 'removed' && (!line || /^[1-9]\d*$/.test(line)));
  const encoded = file.split('/').map(encodeURIComponent).join('/').replaceAll('(', '%28').replaceAll(')', '%29');
  return '['+cell(path.basename(file))+(line ? ':'+line : '')+']('+root+encoded+(line ? '#L'+line : '')+')';
}

function render(input, evidence = {}) {
  const {repo,pr,sha,review,body,areas,scenarios,changes} = input;
  valid(/^[\w.-]+\/[\w.-]+$/.test(repo) && /^[1-9]\d*$/.test(pr) &&
    /^[1-9]\d*$/.test(review) && /^[0-9a-f]{40}$/.test(sha));
  const split = body.split('\n\n<!-- cr-review-meta\n');
  valid(split.length === 2 && split[0].trim() && !split[0].includes('<!-- cr-'));
  const root = 'https://github.com/'+repo;
  const files = new Map(changes.map(f => [f.filename,f]));
  const isTest = ref => {
    const file = ref.split('#L')[0];
    return files.get(file)?.test === true || /^commands\/_shared\/(?:[\w-]+\/)*[\w-]+-cases\.cjs$/.test(file);
  };
  const source = ref => link(root+'/blob/'+sha+'/',files,ref);
  const rows = ['# Code review · #'+pr+' · '+sha.slice(0,7),
    '[Original review]('+root+'/pull/'+pr+'#pullrequestreview-'+review+')',split[0],
    '## Acceptance criteria'];
  const criteria = evidence.criteria ?? [];
  if (criteria.length) {
    const table = ['| AC | Requirement | Status | Code | Tests | Manual check |','|---|---|---|---|---|---|'];
    for (const [i,c] of criteria.entries()) {
      const manual = c.scenario == null ? null : scenarios[c.scenario-1];
      valid(c.scenario == null || (Number.isInteger(c.scenario) && manual));
      const refs = list => list?.map(source).join('<br>') || 'No evidence';
      const status = c.status ?? 'Not verified';
      valid(['Met','Partial','Not met','Not verified'].includes(status));
      valid(!c.tests || c.tests.every(isTest));
      valid(status !== 'Met' || (c.code?.some(ref => !isTest(ref)) && c.tests?.length &&
        !['Failed','Partial'].includes(manual?.verdict)));
      table.push('| '+(i+1)+' | '+cell(c.requirement)+' | '+status+' | '+refs(c.code)+' | '+refs(c.tests)+' | '+
        (manual ? cell(manual.verdict)+' · '+cell(manual.observation) : 'Not verified')+' |');
    }
    rows.push(table.join('\n'));
  } else if (scenarios.length) {
    rows.push(['| Scenario | Manual check | Observation |','|---|---|---|',
      ...scenarios.map(s => '| '+[s.scenario,s.verdict,s.observation].map(cell).join(' | ')+' |')].join('\n'));
  } else rows.push('No acceptance evidence supplied. Manual verification is unknown.');

  rows.push('## Change map');
  for (const flow of evidence.paths ?? []) {
    const steps = flow.steps.map(step => {
      valid(!step.tests || step.tests.every(isTest));
      return source(step.code)+
        (step.tests?.length ? ' · '+step.tests.map(source).join(', ') : '');
    });
    rows.push('<details open>\n<summary>'+cell(flow.title)+'</summary>\n\n'+
      steps.map((step,i) => (i+1)+'. '+step).join('\n')+'\n\n</details>');
  }
  const map = ['| Layer | File | Change | Lines | Tests |','|---|---|---|---:|---|'];
  for (const file of changes) {
    const name = file.filename;
    const tests = new Set(criteria.filter(c => c.code?.some(ref => ref.split('#L')[0] === name))
      .flatMap(c => c.tests ?? []));
    const area = areas.find(a => a.files.includes(name));
    const status = file.status ?? 'modified';
    const target = status === 'removed' ? cell(name) : source(name);
    map.push('| '+(area ? cell(area.layer) : isTest(name) ? 'Tests' : 'Other')+' | '+target+' | '+
      cell(status)+' | +'+number(file.additions)+' / −'+number(file.deletions)+' | '+
      ([...tests].map(source).join('<br>') || '—')+' |');
  }
  rows.push(map.join('\n'),'## Query plans');
  if (evidence.plans?.length) {
    rows.push(['| Operation | Before | After |','|---|---|---|',
      ...evidence.plans.map(p => '| '+[p.operation,p.before,p.after].map(cell).join(' | ')+' |')].join('\n'));
  } else rows.push(evidence.database === 'unchanged' ? 'Not applicable. No database changes.' :
    'No verified plans supplied. No performance conclusion.');
  return rows.join('\n\n');
}

function evidenceFor(input, manifest, hash) {
  if (!manifest || input.withheld) return {};
  const bytes = fs.readFileSync(manifest);
  valid(digest(bytes) === hash);
  const data = JSON.parse(bytes);
  valid(data.sha === input.sha && data.repo === input.repo && data.pr === input.pr);
  return data;
}

function attachments(input, evidence, manifest, dir) {
  const result = [];
  for (const item of evidence.media ?? []) {
    const {name,scenario,sha256} = item;
    valid(Number.isInteger(scenario) && input.scenarios[scenario-1]?.verdict === 'Failed');
    valid(typeof name === 'string' && /^(failure\.png|page-[1-9]\d*\.webm)$/.test(name) &&
      !result.some(r => r.name === name));
    const folder = fs.realpathSync(path.dirname(manifest));
    const list = approved({Acceptance:'failed',approved:{[name]:sha256}},folder);
    valid(list.length === 1);
    const bytes = fs.readFileSync(path.join(folder,name));
    valid(digest(bytes) === sha256);
    fs.writeFileSync(path.join(dir,name),bytes,{flag:'wx',mode:0o600});
    result.push({name,scenario});
  }
  return result;
}

function github(args, input) {
  return execFileSync('gh',args,{input,encoding:'utf8',timeout:60000,stdio:['pipe','pipe','pipe']}).trim();
}

function publish(input, dir, manifest, hash, gh = github) {
  const evidence = evidenceFor(input,manifest,hash);
  let body = render(input,evidence);
  const media = attachments(input,evidence,manifest,dir);
  for (const {name,scenario} of media) {
    body += '\n\n### Failed scenario '+scenario+' · '+cell(input.scenarios[scenario-1].scenario)+'\n\n'+
      (name.endsWith('.png') ? '!' : '')+'[Evidence](./'+name+')';
  }
  const {repo,pr,sha} = input;
  const api = 'repos/'+repo+'/pulls/'+pr;
  const url = 'https://github.com/'+repo+'/pull/'+pr;
  const name = 'Code-review-'+sha;
  const request = ['api','--hostname','github.com'];
  const file = path.join(dir,'code-review.md');
  fs.writeFileSync(file,body,{mode:0o600,flag:'wx'});
  if (gh([...request,api,'--jq','.head.sha']) !== sha) throw Error('Stale review');
  if (media.length) {
    gh(['pr-artifact','publish',url,'--commit',sha,'--name',name,'--body-file',file,
      ...media.flatMap(m => ['--attach',path.join(dir,m.name)])]);
  } else {
    const result = JSON.parse(gh([...request,api+'/artifacts/'+name,'-X','PUT','--input','-'],
      JSON.stringify({type:'generic',commit_oid:sha,body})));
    const id = (result.artifact ?? result).number;
    valid(Number.isSafeInteger(id) && id > 0);
    return url+'/artifacts/'+id;
  }
  return url+'/artifacts';
}

if (require.main === module) {
  try {
    const [file,manifest,hash] = process.argv.slice(2);
    console.log(publish(json(file),path.dirname(file),manifest,hash));
  } catch {
    console.error('Review saved. Check artifact access, current head, evidence approval and gh-pr-artifact for media.');
    process.exitCode = 1;
  }
}
module.exports = {render,publish};
