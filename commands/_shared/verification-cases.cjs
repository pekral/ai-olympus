'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const {createHash} = require('node:crypto');
const {generate,render,publish,read} = require('./pr-artifacts.cjs');

const dir = fs.realpathSync(fs.mkdtempSync(os.tmpdir()+'/verification-'));
const sha = 'a'.repeat(40);
const url = 'https://github.com/example/project/pull/42';
try {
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
  console.log('Verification artifact tests passed');
} finally { fs.rmSync(dir,{recursive:true,force:true}); }
