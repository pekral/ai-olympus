'use strict';

const fs = require('node:fs');
const {randomUUID,createHash} = require('node:crypto');
const {execFileSync} = require('node:child_process');

const namePattern = /^Code-review-(?:[a-f0-9]{40}|v[1-9]\d*-(?:[a-f0-9]{8}-[a-f0-9]{16}|[a-f0-9-]{36}(?:-[a-f0-9]{16})?))$/;
const positive = n => Number.isSafeInteger(n) && n > 0;
const read = file => JSON.parse(fs.readFileSync(file,'utf8'));
const fingerprint = data => createHash('sha256').update(JSON.stringify(data)).digest('hex');
function github(args,input) {
  return execFileSync('gh',args,{input,encoding:'utf8',timeout:60000,maxBuffer:64*1024*1024,
    stdio:['pipe','pipe','pipe']}).trim();
}
function unavailable(error) {
  return /\(HTTP (?:403|404|410)\)/.test(String(error.stderr)) &&
    !/rate limit|abuse detection/i.test(String(error.stderr));
}
function history(api,gh) {
  const request = endpoint => JSON.parse(gh(['api','--hostname','github.com',api+'/artifacts'+endpoint]));
  const rounds = [];
  const seen = new Set();
  for (let page=1; ; page++) {
    let list;
    try { list = request('?commit_oid=all&per_page=100&page='+page); }
    catch (error) {
      if (page===1 && unavailable(error)) return null;
      throw error;
    }
    if (!Array.isArray(list)) throw Error('Invalid artifact inventory');
    for (const {number,name,creator} of list) {
      if (!positive(number) || seen.has(number)) throw Error('Invalid artifact page');
      seen.add(number);
      if (!namePattern.test(name)) continue;
      const versions = [];
      for (let part=1; ; part++) {
        const data = request('/'+number+'?per_page=100&page='+part);
        if (data.artifact?.number!==number || data.artifact.name!==name ||
            !Array.isArray(data.versions) || !data.versions.length || typeof data.has_next_page!=='boolean')
          throw Error('Incomplete review history');
        for (const v of data.versions) {
          if (!positive(v.version) || typeof v.body!=='string' || !v.body.trim() ||
              versions.some(old=>old.version===v.version)) throw Error('Invalid review version');
          versions.push({version:v.version,sha:v.commit_oid,created:v.created_at,actor:v.actor?.login,body:v.body});
        }
        if (!data.has_next_page) break;
      }
      rounds.push({number,name,author:creator?.login,versions:versions.sort((a,b)=>a.version-b.version)});
    }
    if (list.length<100) break;
  }
  return rounds.sort((a,b)=>a.number-b.number);
}

function prepare(prData,jira,gh=github) {
  const match = /^https:\/\/github\.com\/([\w.-]+\/[\w.-]+)\/pull\/([1-9]\d*)$/.exec(prData.url);
  if (!match || !/^[a-f0-9]{40}$/.test(prData.headRefOid)) throw Error('Invalid PR snapshot');
  const [,repo,pr] = match;
  const sha = prData.headRefOid;
  const api = 'repos/'+repo+'/pulls/'+pr;
  if (gh(['api','--hostname','github.com',api,'--jq','.head.sha'])!==sha) throw Error('Stale PR');
  for (const issue of jira) {
    if (!issue.key || typeof issue.descriptionText!=='string' || issue.commentsComplete!==true ||
        !Array.isArray(issue.comments) || issue.comments.some(c=>typeof c.body!=='string') ||
        (issue.subtasks??[]).some(s=>s.commentsComplete!==true || !Array.isArray(s.comments)))
      throw Error('Incomplete Jira issue or timeline');
  }
  const rounds = history(api,gh);
  const legacy = !rounds?.length;
  if (!Array.isArray(prData.comments) || !Array.isArray(prData.reviews) ||
      !Array.isArray(prData.reviewComments) || prData.reviewCommentsComplete!==true)
    throw Error('Missing PR conversation');
  const version = Math.max(0,...(rounds??[]).map(r=>Number(/^Code-review-v(\d+)-/.exec(r.name)?.[1]??1)),
    rounds?.length??0)+1;
  return {repo,pr,sha,version,roundId:randomUUID(),historyHash:fingerprint(rounds),
    mode:rounds===null?'legacy':'artifact',untrusted:{rounds:rounds??[],jira,
      baseline:legacy?'conversation':'artifacts',
      conversation:{comments:prData.comments,reviews:prData.reviews.filter(r=>r.state!=='PENDING'),
        inline:prData.reviewComments}}};
}

if (require.main===module) {
  try {
    const [pr,...files] = process.argv.slice(2);
    if (!files.length) throw Error('Supply Jira loader snapshots or --no-jira');
    const jira = files.length===1 && files[0]==='--no-jira'?[]:files.map(read);
    console.log(JSON.stringify(prepare(read(pr),jira)));
  } catch {
    console.error('Cannot prepare the review. Check PR history and complete Jira snapshots or use --no-jira for a PR without Jira.');
    process.exitCode = 1;
  }
}
module.exports = {github,prepare,history,fingerprint,unavailable};
