'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const {createHash} = require('node:crypto');
const {record,summary,table} = require('./agent-telemetry.cjs');
const {generate,render,publish,read} = require('./pr-artifacts.cjs');

const dir = fs.realpathSync(fs.mkdtempSync(os.tmpdir()+'/verification-'));
process.env.AI_OLYMPUS_HOME = dir;
const sha = 'a'.repeat(40);
const url = 'https://github.com/example/project/pull/42';
try {
  const event = {run:'r',agent:'raphael',model:'small',phase:'qa',id:'a',attempt:1,iteration:1,
    input:50,output:20,start:20,end:40,outcome:'failed',sha,microUSD:100,prompt:'PRIVATE'};
  record({...event,id:'root',rollup:true,start:0,end:90});
  record(event);
  record(event);
  record({...event,id:'b',attempt:2,iteration:2,start:40,end:70,outcome:'passed',microUSD:null,
    estimateMicroUSD:150,priceSource:'prices-v1'});
  record({...event,id:'c',agent:'leonardo',start:10,end:75,outcome:'cancelled'});
  fs.appendFileSync(dir+'/metrics.jsonl','{"final_tier":"FAST"}\nbroken\n');
  const data = summary('r');
  assert.equal(data.total.calls,3);
  assert.equal(data.total.input,150);
  assert.equal(data.total.cached,null);
  assert.equal(data.total.retries,1);
  assert.equal(data.total.iterations,2);
  assert.equal(data.total.cancelled,1);
  assert.equal(data.total.microUSD,350);
  assert.equal(data.total.agentMs,115);
  assert.equal(data.wallMs,90);
  assert.match(table(data),/prices-v1/);
  assert.doesNotMatch(fs.readFileSync(dir+'/metrics.jsonl','utf8'),/PRIVATE/);
  assert.throws(()=>record({...event,agent:'<script>'}));
  record({...event,run:'partial',microUSD:null});
  assert.equal(summary('partial').total.microUSD,null);

  const video = 'page-1.webm';
  fs.writeFileSync(dir+'/'+video,'sanitized');
  const approved = {[video]:createHash('sha256').update('sanitized').digest('hex')};
  const qa = {sha,approved,Tests:'passed',Review:'<script>',Acceptance:'failed',run:'r',prompt:'PRIVATE'};
  const calls = [];
  const gh = args => args[0]==='api'?sha:calls.push(args);
  generate(qa,dir);
  publish(url,qa,dir,gh);
  publish(url,qa,dir,gh);
  assert.deepEqual(calls[0],calls[1]);
  assert.ok(calls[0].includes(dir+'/'+video));
  assert.equal(publish(url,qa,dir,()=> 'b'.repeat(40)),'stale');
  assert.throws(()=>publish(url,qa,dir,()=>{throw Error('403')}));
  assert.equal(read(url,sha,()=> 'old').stale,true);
  const items = [{name:'olympus-'+sha+'-verification.md',commitOid:sha,body:'evidence'}];
  assert.deepEqual(read(url,sha,args=>args[0]==='api'?sha:JSON.stringify(items)).untrusted,['evidence']);
  assert.throws(()=>render({...qa,sha:'invalid'}));
  for (const body of Object.values(render(qa))) assert.doesNotMatch(body,/PRIVATE|raphael|microUSD|<script>/);
  assert.match(render(qa).svg,/Changes needed/);
  assert.match(render(qa).markdown,/unavailable/);
  assert.throws(()=>generate({...qa,approved:{[video]:'wrong'}},dir));
  qa.Acceptance='passed';
  generate(qa,dir);
  publish(url,qa,dir,gh);
  assert.ok(!calls[2].includes(dir+'/'+video));
  assert.doesNotMatch(fs.readFileSync(dir+'/verification.md','utf8'),/webm/);
  console.log('Verification and console telemetry tests passed');
} finally { fs.rmSync(dir,{recursive:true,force:true}); }
