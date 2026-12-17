'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const {createHash} = require('node:crypto');
const {publish,render} = require('./review-artifact.cjs');

const tmp = fs.realpathSync(fs.mkdtempSync(os.tmpdir()+'/review-artifact-'));
const sha = 'a'.repeat(40);
const digest = value => createHash('sha256').update(value).digest('hex');
const publicBody = 'Summary\n\n<details>\n<summary>Walkthrough</summary>\n\n![Defect](https://example.org/cr-assets/head.png)\n\n</details>';
const input = {sha,repo:'o/r',pr:'7',review:'99',body:publicBody+'\n\n<!-- cr-review-meta\nPRIVATE\n-->',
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
function gh(args,bytes) {
  if (args.includes('.head.sha')) return sha;
  writes.push({args,bytes});
  return '{"number":17}';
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
  assert.match(render({...input,reviewRevision:'b'.repeat(40)}),/Review pending/);
  const text = render(input,evidence);
  assert.match(text,/^# Code review\n\n\*\*Merge risk\*\*/);
  assert.match(text,/Criteria met/);
  const shots = [{caption:'Defect',url:'https://example.org/cr-assets/head.png'},
    {caption:'Hidden',url:'https://example.org/hidden.png'}];
  const preview = render({...input,shots},evidence).split('<summary><strong>🗺️ Change map</strong>')[0];
  assert.match(preview,/Raphael[\s\S]*!\[Defect\]/);
  assert.doesNotMatch(preview,/hidden.png/);
  assert.match(preview,/⚠️ Not verified/);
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
  for (const label of ['critical','moderate','low']) assert.ok(report.includes('/'+label+'.svg) **1**'));
  assert.ok(report.includes('- ℹ️ **(question):** Why?'));
  assert.doesNotMatch(report,/Private/);
  console.log('Review artifact checks passed');
} finally { fs.rmSync(tmp,{recursive:true,force:true}); }
