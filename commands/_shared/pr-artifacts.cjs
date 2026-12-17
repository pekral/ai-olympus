'use strict';

const template = require('./artifact-template.cjs');
const card = require('./report-card.cjs');
const {createHash} = require('node:crypto');
const fs = require('node:fs');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const oid = /^(?:[a-f0-9]{40}|[a-f0-9]{64})$/;
const count = n => Number.isSafeInteger(n) && n >= 0 ? n : null;

const checks = ['Tests','PHPStan','Rector','Review','Acceptance'];
const states = ['passed','failed','skipped','unavailable'];
const target = /^https:\/\/github\.com\/([\w.-]+\/[\w.-]+)\/pull\/([1-9]\d*)$/;

function render(data, media = '') {
  const {sha} = data;
  if (typeof sha !== 'string' || !oid.test(sha)) throw Error('Invalid revision');
  const results = checks.map(name => [name, states.includes(data[name]) ? data[name] : 'unavailable']);
  const passed = results.filter(([,state]) => state === 'passed').length;
  const verdict = results.some(([,s]) => s === 'failed') ? 'Changes needed' :
    passed === checks.length ? 'All checks passed' : 'Incomplete checks';
  const metrics = [['Critical',count(data.critical)],['Moderate',count(data.moderate)],
    ['Before (ms)',count(data.beforeMs)],['After (ms)',count(data.afterMs)]]
    .filter(([,v]) => v !== null);
  const markdown = template('qa',{verdict,sha,media,
    checks:results.map(([k,v]) => '| '+k+' | '+v+' |').join('\n'),
    metrics:metrics.map(([k,v]) => '- '+k+' · '+v).join('\n')});
  const svg = card({sha, demo:data.demo === true, verdict, results, metrics});
  const html = '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">' +
    '<title>AI Olympus verification</title><style>body{margin:0}svg{display:block;width:100%;max-width:640px;height:auto;margin:auto}code{overflow-wrap:anywhere}</style>' +
    '<main>' + svg + '<details><summary>Tested revision</summary><code>'+sha+'</code></details></main></html>';
  return {svg,html,markdown};
}

function github(args) {
  return execFileSync('gh',args,{encoding:'utf8',timeout:60000,stdio:['ignore','pipe','pipe']}).trim();
}

function destination(url,sha) {
  const match = target.exec(url);
  if (!match || !oid.test(sha)) throw Error('Invalid target');
  return 'repos/'+match[1]+'/pulls/'+match[2];
}

function publish(url, data, dir, gh = github) {
  const api = destination(url,data.sha);
  if (data.demo === true || gh(['api',api,'--jq','.head.sha']) !== data.sha) return 'stale';
  const args = ['pr-artifact','publish',url,'--commit',data.sha,
    path.join(dir,'verification.md')+'#olympus-'+data.sha+'-verification.md'];
  for (const name of ['overview.svg',...approved(data,dir)]) {
    args.push('--attach',path.join(dir,name));
  }
  gh(args);
  return 'published';
}

function read(url, sha, gh = github) {
  const api = destination(url,sha);
  if (gh(['api',api,'--jq','.head.sha']) !== sha) return {stale:true};
  const items = JSON.parse(gh(['pr-artifact','list',url,'--commit',sha,'--json','name,commitOid,body']));
  return {stale:false, untrusted:items.filter(i => i.commitOid === sha &&
    i.name === 'olympus-'+sha+'-verification.md').map(i => i.body)};
}

function approved(data,dir) {
  return Object.keys(data.approved ?? {}).filter(name => {
    if (!/^(before|after|architecture)\.png$/.test(name) &&
        !(data.Acceptance === 'failed' && /^(failure\.png|page-[1-9]\d*\.webm)$/.test(name))) return false;
    const file = path.join(dir,name);
    const stat = fs.lstatSync(file);
    if (!stat.isFile() || stat.nlink !== 1 || fs.realpathSync(file) !== file ||
        stat.size > (name.endsWith('.png') ? 10 : 100)*1024*1024 ||
        createHash('sha256').update(fs.readFileSync(file)).digest('hex') !== data.approved[name]) {
      throw Error('Unapproved evidence');
    }
    return true;
  });
}

function generate(data, dir) {
  fs.mkdirSync(dir,{recursive:true,mode:0o700});
  dir = fs.realpathSync(dir);
  const links = ['![Quality checks](./overview.svg)'];
  for (const name of approved(data,dir)) {
    links.push((name.endsWith('.png') ? '!' : '')+'['+name+'](./'+name+')');
  }
  const {markdown,svg} = render(data,links.join('\n\n'));
  for (const [file,body] of [['verification.md',markdown],['overview.svg',svg]]) {
    const dest = path.join(dir,file);
    const tmp = fs.mkdtempSync(path.join(dir,'.report-'));
    try {
      fs.writeFileSync(path.join(tmp,file),body,{mode:0o600});
      fs.renameSync(path.join(tmp,file),dest);
    } finally { fs.rmSync(tmp,{recursive:true,force:true}); }
  }
}

if (require.main === module) {
  const [mode,input,output,url] = process.argv.slice(2);
  try {
    if (mode === 'read') console.log(JSON.stringify(read(input,output)));
    else {
      const data = JSON.parse(fs.readFileSync(input,'utf8'));
      if (mode === 'html') return console.log(render(data).html);
      generate(data,path.resolve(output));
      if (mode === 'publish') {
        try {
          const status = publish(url,data,fs.realpathSync(output));
          console.log(status === 'stale' ? 'Skipped stale or sample report. Verify the tested SHA.' : status);
        } catch {
          console.error('Report saved locally. Check gh pr-artifact, PR permissions and preview access. QA verdict unchanged.');
        }
      }
    }
  } catch {
    console.error('Report unavailable. Check revision, approved files, gh pr-artifact installation and PR permissions. QA verdict unchanged.');
    process.exitCode = 1;
  }
}
module.exports = {generate, render, publish, read, approved};
