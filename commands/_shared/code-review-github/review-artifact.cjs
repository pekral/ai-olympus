'use strict';

// Publish only the public portion of a validated review. No tracker or model calls.
const fs = require('node:fs');
const path = require('node:path');
const {createHash,randomBytes} = require('node:crypto');
const {github,history,fingerprint,unavailable} = require('./review-context.cjs');
const {execFileSync} = require('node:child_process');
const team = path.join(require('node:os').homedir(),'.local/bin/ai-team');
const shared = path.resolve(__dirname,'..');
function verification(mode,argument,data) {
  return execFileSync(team,['verification',shared,mode,argument],
    {encoding:'utf8',input:JSON.stringify(data),stdio:['pipe','pipe','pipe']});
}
const template = (kind,fields) => verification('template',kind,fields);
const approved = (data,dir) => JSON.parse(verification('approved',dir,data));

const digest = bytes => createHash('sha256').update(bytes).digest('hex');
const json = file => JSON.parse(fs.readFileSync(file,'utf8'));
const valid = value => { if (!value) throw Error('Invalid public evidence'); };
const number = n => Number.isSafeInteger(n) && n >= 0 ? n : '—';

function cell(value) {
  valid(typeof value === 'string' && value.length <= 500 && !/[\p{Cc}\p{Cf}]/u.test(value));
  return value.replace(/[^\p{L}\p{N} ,.-]/gu, c => '&#'+c.codePointAt(0)+';');
}

function link(root, files, ref, label) {
  const [file,line] = ref.split('#L');
  valid(!file.split('/').some(part => ['.','..',''].includes(part)));
  valid(files.has(file) && files.get(file).status !== 'removed' && (!line || /^[1-9]\d*$/.test(line)));
  const encoded = file.split('/').map(encodeURIComponent).join('/').replaceAll('(', '%28').replaceAll(')', '%29');
  return '['+(label || cell(path.basename(file)))+(line ? ':'+line : '')+']('+root+encoded+(line ? '#L'+line : '')+')';
}

function flowDiagram(steps) {
  if (steps.length < 2 || !steps.every(step => typeof step.label === 'string' && /^[a-zA-Z0-9 ,.-]{1,42}$/.test(step.label))) return '';
  const lines = steps.map((step,i) => '  n'+i+'["'+step.label+'"]');
  lines.push('  '+steps.map((_,i) => 'n'+i).join(' --> '),
    '  style n0 fill:#dbeafe,stroke:#2563eb,color:#172554',
    '  style n'+(steps.length-1)+' fill:#ccfbf1,stroke:#0f766e,color:#134e4a');
  return ['```mermaid','flowchart '+(steps.length <= 4 ? 'LR' : 'TD'),...lines,'```'].join('\n');
}

function resultIcon(status) {
  if (['Passed','Met'].includes(status)) return '✅';
  return ['Failed','Not met'].includes(status) ? '❌' : '⚠️';
}

function gallery(input, reviewText, media) {
  const blocks = [];
  for (const shot of input.shots ?? []) {
    const image = '!['+shot.caption+']('+shot.url+')';
    if (reviewText.includes('\n'+image)) blocks.push('**📷 '+cell(shot.caption)+'**\n\n'+image);
  }
  for (const [i,s] of input.scenarios.entries()) {
    const items = media.filter(item => item.scenario === i+1);
    if (!items.length) continue;
    blocks.push('### ❌ Failed scenario '+(i+1)+' · '+cell(s.scenario),cell(s.observation));
    for (const {name} of items) {
      blocks.push(name.endsWith('.png') ? '![Failure screenshot](./'+name+')' :
        '[🎬 Watch recording · '+name+'](./'+name+')');
    }
  }
  return blocks.join('\n\n') || (input.scenarios.length
    ? 'No approved screenshots or failure recordings for these scenarios.'
    : '⚠️ No interactive test results or approved media for this revision.');
}

function render(input, evidence = {}, media = []) {
  const {repo,pr,sha,version,body,areas,scenarios,changes} = input;
  valid(/^[\w.-]+\/[\w.-]+$/.test(repo) && /^[1-9]\d*$/.test(pr) &&
    Number.isSafeInteger(version) && version>0 && /^[0-9a-f]{40}$/.test(sha));
  const split = body.split('\n\n<!-- cr-review-meta\n');
  valid(split.length === 2 && split[0].trim() && !split[0].includes('<!-- cr-'));
  const root = 'https://github.com/'+repo;
  const files = new Map(changes.map(f => [f.filename,f]));
  const isTest = ref => {
    const file = ref.split('#L')[0];
    return files.get(file)?.test === true || /^commands\/_shared\/(?:[\w-]+\/)*[\w-]+-cases\.cjs$/.test(file);
  };
  const source = (ref,label) => link(root+'/blob/'+sha+'/',files,ref,label);
  const reviewText = split[0];
  const risk = reviewText.match(/<strong>Merge Risk:<\/strong> <strong>(🟡 Medium|🟢 Low|🔴 High)<\/strong>/u)?.[1] ?? 'See review';
  const previous = input.reviewRevision && input.reviewRevision !== sha;
  if (previous) valid(/^[0-9a-f]{40}$/.test(input.reviewRevision));
  const riskNote = reviewText.match(/<summary><strong>Merge Risk:<\/strong>[^\n]*\n<dl>\n<dd>\n<br>\n\n([^\n]+)/)?.[1] ?? '';
  const summary = previous
    ? '> The original review covers [`'+input.reviewRevision.slice(0,7)+'`]('+root+'/commit/'+input.reviewRevision+'). The evidence and change map cover the current revision.'
    : reviewText.split('\n<details>')[0].trim();
  const rows = [];
  const notes = [];
  const criteria = evidence.criteria ?? [];
  if (criteria.length) {
    const table = ['| Result | Requirement | Evidence |','| :---: | :--- | :---: |'];
    for (const [i,c] of criteria.entries()) {
      const manual = c.scenario == null ? null : scenarios[c.scenario-1];
      valid(c.scenario == null || (Number.isInteger(c.scenario) && manual));
      const refs = (list,label) => (list ?? []).map((ref,n) => source(ref,label+(list.length>1 ? ' '+(n+1) : '')));
      const status = c.status ?? 'Not verified';
      valid(['Met','Partial','Not met','Not verified'].includes(status));
      valid(!c.tests || c.tests.every(isTest));
      valid(status !== 'Met' || (c.code?.some(ref => !isTest(ref)) && c.tests?.length &&
        !['Failed','Partial'].includes(manual?.verdict)));
      const links = [...refs(c.code,'Code'),...refs(c.tests,'Test')];
      const id = 'AC\u00a0'+(i+1);
      table.push('| '+resultIcon(status)+'\u00a0'+status.replaceAll(' ','\u00a0')+' | **'+id+'** · '+cell(c.requirement)+' | '+(links.join('<br>') || '—')+' |');
      if (manual) notes.push('- '+resultIcon(manual.verdict)+' **'+id+'** · '+cell(manual.verdict)+' — '+cell(manual.observation));
    }
    rows.push(table.join('\n'));
  } else if (scenarios.length) {
    rows.push(['| Scenario | Manual check | Observation |','|---|---|---|',
      ...scenarios.map(s => '| '+resultIcon(s.verdict)+' '+[s.scenario,s.verdict,s.observation].map(cell).join(' | ')+' |')].join('\n'));
  } else rows.push('No acceptance evidence supplied. Manual verification is unknown.');

  const flows = [];
  for (const flow of evidence.paths ?? []) {
    const steps = flow.steps.map(step => {
      valid(!step.tests || step.tests.every(isTest));
      return (step.label ? cell(step.label)+' · ' : '')+source(step.code)+
        (step.tests?.length ? ' · '+step.tests.map(ref => source(ref)).join(', ') : '');
    });
    const diagram = flowDiagram(flow.steps);
    flows.push('### 🔀 '+cell(flow.title),diagram,
      '<details'+(diagram ? '' : ' open')+'>\n<summary>🔗 Code and tests for each step</summary>\n\n'+
      steps.map((step,i) => (i+1)+'. '+step).join('\n')+'\n\n</details>');
  }
  const map = ['| Area | File | Change | Lines |','| :--- | :--- | :--- | ---: |'];
  for (const file of changes) {
    const name = file.filename;
    const area = areas.find(a => a.files.includes(name));
    const status = file.status ?? 'modified';
    const target = status === 'removed' ? cell(name) : source(name);
    map.push('| '+(area ? cell(area.layer) : isTest(name) ? 'Tests' : 'Other')+' | '+target+' | '+
      cell(status)+' | +'+number(file.additions)+' / −'+number(file.deletions)+' |');
  }
  const plans = evidence.plans ?? [];
  const planStatus = plans.length ? plans.length+' compared' :
    evidence.database === 'unchanged' ? 'No database changes' : 'No verified plans';
  const total = key => changes.every(f => number(f[key]) !== '—') ? changes.reduce((n,f)=>n+f[key],0) : '—';
  return template('review',{
    findings:findingSummary(input.findings,reviewText),
    pr,revision:sha.slice(0,7),commitUrl:root+'/commit/'+sha,
    version,filesUrl:root+'/pull/'+pr+'/files',
    risk:previous ? risk+' · reviewed at `'+input.reviewRevision.slice(0,7)+'` · ⚠️ Review pending for this revision' : risk,riskNote,summary,review:reviewText,files:changes.length,lines:'+'+total('additions')+' / −'+total('deletions'),
    met:criteria.length ? criteria.filter(c=>c.status==='Met').length+' / '+criteria.length : 'Unknown',
    manual:scenarios.length ? scenarios.filter(s=>['Passed','Met'].includes(s.verdict)).length+' / '+scenarios.length+' passed' : '⚠️ Not verified',
    criteria:rows.join('\n\n'),manualNotes:notes.length ? '### 🧪 Manual checks\n\n'+notes.join('\n') : '',
    flows:flows.filter(Boolean).join('\n\n') || 'No execution paths supplied. See the file list below.',
    fileTable:map.join('\n'),planStatus,media:gallery(input,reviewText,media),
    plans:plans.length ? ['| Operation | Before | After |','|---|---|---|',
      ...plans.map(p => '| '+[p.operation,p.before,p.after].map(cell).join(' | ')+' |')].join('\n') :
      evidence.database === 'unchanged' ? 'Not applicable. No database changes.' : 'No verified plans supplied. No performance conclusion.'
  });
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

// Pin the public assets so an old report keeps its original palette.
function findingSummary(headers, reviewText) {
  if (!Array.isArray(headers)) return '';
  const base = 'https://raw.githubusercontent.com/pekral/ai-olympus/1e44c46389640a4afa162f22ac6602f6ab00551c/assets/review/';
  const grades = new Map([['🔴','Critical'],['🟡','Moderate'],['🟢','Low']]);
  const colouredText = label => '!['+label+']('+base+label.toLowerCase()+'.svg)';
  const lines = new Set(reviewText.split('\n'));
  const visible = headers.filter(header => lines.has(header));
  const counts = Array.from(grades,([icon,label]) =>
    '<td align="center" valign="middle"><img src="'+base+label.toLowerCase()+'.svg" alt="'+label+
    '" height="22" align="middle"></td><td align="center" valign="middle"><strong>'+
    visible.filter(h=>h.startsWith(icon+' ')).length+'</strong></td>');
  const items = visible.map(header => {
    const icon = header.split(' ')[0];
    return '- '+(grades.has(icon) ? colouredText(grades.get(icon))+header.slice(icon.length) : header);
  });
  return ['**Review findings**','<table><tr>'+counts.join('')+'</tr></table>',items.join('\n')].filter(Boolean).join('\n\n');
}

function publish(input, dir, manifest, hash, gh = github) {
  const {repo,pr,sha,roundId,version,historyHash} = input;
  valid(/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/.test(roundId));
  const evidence = evidenceFor(input,manifest,hash);
  const media = attachments(input,evidence,manifest,dir);
  const body = render(input,evidence,media);
  const api = 'repos/'+repo+'/pulls/'+pr;
  const url = 'https://github.com/'+repo+'/pull/'+pr;
  const round = 'Code-review-v'+version+'-'+roundId.slice(0,8);
  // GitHub upserts by name. Even concurrent attempts must never address the same object.
  const name = round+'-'+randomBytes(8).toString('hex');
  const request = ['api','--hostname','github.com'];
  const file = path.join(dir,'code-review.md');
  fs.writeFileSync(file,body,{mode:0o600,flag:'wx'});
  const rounds = history(api,gh);
  if (!rounds) return null;
  if (rounds.some(r=>r.name===round || r.name.startsWith(round+'-')) || fingerprint(rounds)!==historyHash)
    throw Error('Review history changed. Reconcile this round before retrying.');
  if (gh([...request,api,'--jq','.head.sha']) !== sha) throw Error('Stale review');
  let number;
  if (media.length) {
    const result = gh(['pr-artifact','publish',url,'--commit',sha,'--name',name,'--body-file',file,
      ...media.flatMap(m => ['--attach',path.join(dir,m.name)])]).split('\t');
    valid(result[0]==='created' && result[2]===name);
    number = Number(result[1]);
  } else {
    let response;
    try {
      response = gh([...request,api+'/artifacts/'+name,'-X','PUT','--input','-'],
        JSON.stringify({type:'generic',commit_oid:sha,body}));
    } catch (error) {
      if (unavailable(error)) return null;
      throw error;
    }
    const result = JSON.parse(response);
    number = (result.artifact ?? result).number;
  }
  valid(Number.isSafeInteger(number) && number>0);
  const saved = JSON.parse(gh([...request,api+'/artifacts/'+number]));
  const artifact = saved.artifact;
  valid(artifact.number===number && artifact.name===name && artifact.commit_oid===sha &&
    saved.versions.length===1 && saved.versions[0].version===1 && saved.has_next_page===false);
  if (!media.length) valid(artifact.body===body);
  else {
    let expected = body;
    for (const {name} of media) {
      const match = artifact.body.match(/https:\/\/github\.com\/user-attachments\/assets\/[a-f0-9-]+/g)??[];
      const marker = './'+name;
      const start = expected.indexOf(marker);
      const replacement = match.find(link=>artifact.body.startsWith(link,start));
      valid(start>=0 && replacement);
      expected = expected.replace(marker,replacement);
    }
    valid(artifact.body===expected);
  }
  return url+'/artifacts/'+number;
}

if (require.main === module) {
  try {
    const [file,manifest,hash] = process.argv.slice(2);
    const url = publish(json(file),path.dirname(file),manifest,hash);
    if (url) console.log(url);
    else process.exitCode = 20;
  } catch {
    console.error('Artifact not confirmed. Reconcile this round before retrying. No conversation fallback.');
    process.exitCode = 1;
  }
}
module.exports = {render,publish};
