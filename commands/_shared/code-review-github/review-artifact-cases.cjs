'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const {createHash} = require('node:crypto');
const {prepare,fingerprint,history} = require('./review-context.cjs');
const {publish,render} = require('./review-artifact.cjs');

const tmp = fs.realpathSync(fs.mkdtempSync(os.tmpdir()+'/review-artifact-'));
const sha = 'a'.repeat(40);
const digest = value => createHash('sha256').update(value).digest('hex');
const publicBody = 'Summary\n\n<details>\n<summary>Walkthrough</summary>\n\n![Defect](https://example.org/cr-assets/head.png)\n\n</details>';
const input = {sha,repo:'o/r',pr:'7',version:1,roundId:'12345678-1234-1234-1234-123456789012',historyHash:fingerprint([]),body:publicBody+'\n\n<!-- cr-review-meta\nPRIVATE\n-->',
  scenarios:[{scenario:'Save',verdict:'Failed',observation:'No confirmation'}],
  areas:[{layer:'Controller',files:['src/A.php']}],
  changes:[{filename:'src/A.php',status:'modified',additions:3,deletions:1},
    {filename:'tests/T.php',status:'added',test:true}]};
const evidence = {sha,repo:'o/r',pr:'7',
  criteria:[{requirement:'Save | <script>',code:['src/A.php#L10'],tests:['tests/T.php#L7'],scenario:1}],
  paths:[{title:'Save flow',steps:[{code:'src/A.php#L10',tests:['tests/T.php#L7']}]}],
  plans:[{operation:'Read',before:'scan',after:'index'}],
  media:[{name:'page-1.webm',scenario:1,sha256:digest('approved')}]};
const filename = tmp+'/evidence.json';
const writes = [];
let saved;
function gh(args,bytes) {
  if (args.includes('.head.sha')) return sha;
  if (args[3]?.includes('/artifacts?')) return '[]';
  if (args[3]?.endsWith('/artifacts/17')) return JSON.stringify({artifact:saved,versions:[{version:1}],has_next_page:false});
  writes.push({args,bytes});
  const name = bytes ? args[3].split('/').pop() : args[args.indexOf('--name')+1];
  const body = bytes ? JSON.parse(bytes).body : fs.readFileSync(args[args.indexOf('--body-file')+1],'utf8')
    .replace('./page-1.webm','https://github.com/user-attachments/assets/abcd');
  saved = {name,body,commit_oid:sha,number:17};
  return bytes ? '{"number":17}' : 'created\t17\t'+name+'\tfile';
}
function run(data, packet, hash) {
  const dir = fs.mkdtempSync(tmp+'/publish-');
  const bytes = JSON.stringify(packet);
  fs.writeFileSync(filename,bytes);
  publish(data,dir,filename,hash ?? digest(bytes),gh);
  return fs.readFileSync(dir+'/code-review.md','utf8');
}
try {
  const layout = tmp+'/artifact-templates';
  fs.mkdirSync(layout);
  fs.copyFileSync(__dirname+'/../artifact-template.cjs',tmp+'/artifact-template.cjs');
  const template = require(tmp+'/artifact-template.cjs');
  const write = value => fs.writeFileSync(layout+'/review.md.inc',value);
  write('First {{sample}}');
  assert.equal(template('review',{sample:'{{sample}}'}),'First {{sample}}');
  write('Second {{sample}}');
  assert.equal(template('review',{sample:'example'}),'Second example');
  assert.throws(()=>template('review',{other:'example'}),/Unknown template field/);
  write('Missing value');
  assert.throws(()=>template('review',{sample:'example'}),/Incomplete artifact template/);
  const step = evidence.paths[0].steps[0];
  const flow = labels => render(input,{paths:[{title:'Save',steps:labels.map(label=>({...step,label}))}]});
  assert.match(flow(['Submit','Persist']),/flowchart LR/);
  assert.doesNotMatch(flow(['Submit',undefined]),/flowchart/);
  assert.match(render(input),/CR v1/);
  const text = render(input,evidence);
  assert.match(text,/^# Code review\n\n\*\*Merge risk\*\*/);
  assert.match(text,/Criteria met/);
  const shots = [{caption:'Defect',url:'https://example.org/cr-assets/head.png'},
    {caption:'Hidden',url:'https://example.org/hidden.png'}];
  const preview = render({...input,shots},evidence).split('<summary><strong>🗺️ Change map</strong>')[0];
  assert.match(preview,/Raphael[\s\S]*!\[Defect\]/);
  assert.doesNotMatch(preview,/hidden.png/);
  assert.match(preview,/⚠️\u00a0Not\u00a0verified/);
  assert.match(render(input),/❌ Save/);
  assert.ok(text.includes(publicBody));
  assert.doesNotMatch(text,/PRIVATE|<script>|cr-review-meta/);
  for (const word of ['Save flow','Failed','No confirmation','tests/T.php#L7','src/A.php#L10','scan','index','Controller','+3 / −1']) {
    assert.ok(text.includes(word),word);
  }
  assert.throws(()=>render(input,{criteria:[{...evidence.criteria[0],status:'Met'}]}));
  const met = {...evidence.criteria[0],status:'Met',scenario:null};
  assert.match(render(input,{criteria:[met]}),/Met/);
  assert.throws(()=>render(input,{criteria:[{...met,tests:met.code}]}));
  assert.throws(()=>render({...input,changes:input.changes.map(f=>({...f,status:'removed'}))},{criteria:[met]}));
  assert.match(render(input),/Save \| Failed/);
  assert.match(render({...input,scenarios:[]}),/No acceptance evidence/);
  assert.throws(()=>render({...input,body:'missing boundary'}));
  assert.throws(()=>run(input,evidence,'wrong'));
  assert.throws(()=>run(input,{...evidence,sha:'b'.repeat(40)}));
  assert.throws(()=>run({...input,scenarios:[{...input.scenarios[0],verdict:'Passed'}]},evidence));
  fs.writeFileSync(tmp+'/page-1.webm','different');
  assert.throws(()=>run(input,evidence));
  assert.equal(writes.length,0);
  fs.writeFileSync(tmp+'/page-1.webm','approved');
  const playback = run(input,evidence);
  assert.match(playback,/Failed scenario 1 · Save/);
  assert.match(playback,/🎬 Watch recording · page-1.webm/);
  assert.ok(writes[0].args.includes('--attach'));
  assert.equal(fs.readFileSync(writes[0].args.at(-1),'utf8'),'approved');
  assert.doesNotMatch(run({...input,withheld:true},evidence),/webm|scan|<script>/);
  assert.equal(JSON.parse(writes[1].bytes).commit_oid,sha);
  assert.throws(()=>publish(input,fs.mkdtempSync(tmp+'/stale-'),'','',()=> 'b'.repeat(40)));
  assert.equal(writes.length,2);
  for (const section of ['🎯 Acceptance criteria','📸 Raphael · Interactive testing','🗺️ Change map']) {
    assert.ok(text.includes('<details>\n<summary><strong>'+section+'</strong>'));
  }
  assert.equal(text.match(/<details[ >]/g).length,text.match(/<\/details>/g).length);
  const findings = ['🔴 **(bug):** One','🟡 **(tests):** Two','🟢 **(refactor):** Three','ℹ️ **(question):** Why?'];
  const report = render({...input,findings:[...findings,'🔴 Private'],body:findings.join('\n')+'\n'+input.body});
  for (const label of ['critical','moderate','low']) assert.ok(report.includes('/'+label+'.svg" alt="'));
  assert.ok(report.includes('- ℹ️ **(question):** Why?'));
  assert.doesNotMatch(report,/Private/);
  assert.equal(report.match(/valign="middle"><strong>1<\/strong>/g).length,3);
  const pr = {url:'https://github.com/o/r/pull/7',headRefOid:sha,reviews:[{body:'Earlier review',state:'CHANGES_REQUESTED'}],comments:[],reviewCommentsComplete:true,reviewComments:[]};
  const issue = {key:'EX-1',descriptionText:'Private assignment',commentsComplete:true,comments:[{body:'Private comment'}]};
  const first = prepare(pr,[issue],gh);
  assert.equal(first.mode,'artifact');
  assert.equal(first.untrusted.conversation.reviews[0].body,'Earlier review');
  const denied = () => { throw Object.assign(Error(),{stderr:'gh: Forbidden (HTTP 403)'}); };
  assert.equal(prepare(pr,[],args=>args.includes('.head.sha')?sha:denied()).mode,'legacy');
  assert.throws(()=>prepare(pr,[{...issue,commentsComplete:false}],gh));
  const old = {number:1,name:'Code-review-'+sha};
  const inventory = args => {
    if (args.includes('.head.sha')) return sha;
    const endpoint = args[3];
    if (endpoint.includes('/artifacts?')) assert.ok(endpoint.includes('commit_oid=all'));
    if (endpoint.includes('/artifacts?')) return JSON.stringify(endpoint.endsWith('page=1') ?
      [old,...Array.from({length:99},(_,i)=>({number:i+2,name:'QA'}))] : [{number:101,name:saved.name}]);
    const artifact = endpoint.includes('/artifacts/1?')?old:{number:101,name:saved.name};
    const more = artifact===old && endpoint.endsWith('page=1');
    return JSON.stringify({artifact,has_next_page:more,versions:[{version:more?2:1,body:more?'Second':'First',commit_oid:sha}]});
  };
  const next = prepare(pr,[issue],inventory);
  assert.equal(next.version,3);
  assert.deepEqual(next.untrusted.rounds.map(r=>r.versions.map(v=>v.body)),[['First','Second'],['First']]);
  assert.equal(next.untrusted.jira[0].comments[0].body,'Private comment');
  assert.equal(next.untrusted.baseline,'artifacts');
  assert.equal(next.untrusted.conversation.reviews[0].state,'CHANGES_REQUESTED');
  assert.throws(()=>prepare({...pr,reviewCommentsComplete:false},[],gh));
  assert.throws(()=>prepare({...pr,reviewCommentsComplete:false},[],inventory));
  assert.notEqual(next.roundId,first.roundId);
  assert.throws(()=>history('repos/o/r/pulls/7',args=>args[3].includes('/1?')?denied():inventory(args)));
  assert.throws(()=>publish({...input,historyHash:next.historyHash},fs.mkdtempSync(tmp+'/retry-'),'','',inventory));
  const second = {...input,...next};
  assert.equal(publish(second,fs.mkdtempSync(tmp+'/next-'),'','',argsOrWrite),'https://github.com/o/r/pull/7/artifacts/17');
  function argsOrWrite(args,bytes) {
    return bytes || args[3]?.endsWith('/artifacts/17') ? gh(args,bytes) : inventory(args);
  }
  assert.ok(saved.name.startsWith('Code-review-v3-'));
  assert.match(saved.name,/^Code-review-v3-[a-f0-9]{8}-[a-f0-9]{16}$/);
  assert.ok(saved.body.includes('| :---: | :---: | :---: |'));
  assert.doesNotMatch(saved.body,/Private assignment|Private comment|pullrequestreview/);
  console.log('Review artifact checks passed');
} finally { fs.rmSync(tmp,{recursive:true,force:true}); }
