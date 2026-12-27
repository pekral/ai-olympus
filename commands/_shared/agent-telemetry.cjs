'use strict';

const fs = require('node:fs');
const path = require('node:path');
const os = require('node:os');

const store = () => path.join(process.env.AI_OLYMPUS_HOME || path.join(os.homedir(), '.ai-olympus'), 'metrics.jsonl');
const oid = /^(?:[a-f0-9]{40}|[a-f0-9]{64})$/;
const count = n => Number.isSafeInteger(n) && n >= 0 ? n : null;
const label = s => typeof s === 'string' && /^[a-z0-9][a-z0-9._-]{0,63}$/i.test(s) &&
  !/^(?:gh[pousr]_|github_pat_|sk-|AKIA)/i.test(s);
const {execFileSync} = require('node:child_process');

function clean(e) {
  if (![e.run, e.id, e.agent, e.model, e.phase].every(label) ||
      (e.parent != null && !label(e.parent)) || (e.sha != null && (typeof e.sha !== 'string' || !oid.test(e.sha))) ||
      !['passed','failed','cancelled'].includes(e.outcome) ||
      !count(e.attempt) || !count(e.iteration) || count(e.start) === null ||
      count(e.end) === null || e.end < e.start) throw Error('Invalid invocation');
  const provider = count(e.microUSD);
  const estimated = label(e.priceSource) ? count(e.estimateMicroUSD) : null;
  return {kind:'agent-v1', run:e.run, id:e.id, parent:e.parent ?? null, sha:e.sha ?? null,
    agent:e.agent, model:e.model, phase:e.phase, attempt:e.attempt, iteration:e.iteration,
    start:e.start, end:e.end, outcome:e.outcome, rollup:e.rollup === true,
    input:count(e.input), output:count(e.output), cached:count(e.cached),
    microUSD:provider, estimateMicroUSD:provider === null ? estimated : null,
    priceSource:provider === null && estimated !== null ? e.priceSource : null};
}

function record(event) {
  const line = JSON.stringify(clean(event));
  fs.mkdirSync(path.dirname(store()), {recursive:true, mode:0o700});
  fs.appendFileSync(store(), line + '\n', {mode:0o600});
}

function totals(rows) {
  // The CLI reports one set of totals per stream. Use isolated snapshots for
  // each console group so filtering never rewinds the user's append-only store.
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'olympus-totals-'));
  try {
    fs.writeFileSync(path.join(dir, 'metrics.jsonl'), rows.map(row => JSON.stringify(row)).join('\n') + '\n');
    const output = execFileSync('bash', [path.join(__dirname, 'agentic-vibes.sh'), 'stats'], {
      env: {...process.env, AI_OLYMPUS_HOME:dir}, encoding:'utf8', stdio:['ignore','pipe','pipe']
    });
    const {data} = JSON.parse(output);
    return {calls:data.calls, retries:data.retries, iterations:data.iterations, agentMs:data.agent_ms,
      estimates:rows.filter(r => r.priceSource !== null).length, failed:data.failures, cancelled:data.cancellations,
      input:data.input, output:data.output, cached:data.cache, microUSD:data.total_microusd};
  } finally {
    fs.rmSync(dir, {recursive:true, force:true});
  }
}

function summary(run, file = store()) {
  if (!label(run)) throw Error('Invalid run');
  const calls = new Map();
  for (const line of (fs.existsSync(file) ? fs.readFileSync(file,'utf8') : '').split('\n')) {
    if (!line) continue;
    try {
      const row = JSON.parse(line);
      if (row?.kind !== 'agent-v1' || row.run !== run || calls.has(row.id)) continue;
      const e = clean(row);
      calls.set(e.id,e);
    } catch { /* Ignore damaged lines just like MetricsStore. */ }
  }
  const events = [...calls.values()];
  if (!events.length) throw Error('No recorded invocations');
  const rows = events.filter(e => !e.rollup);
  if (!rows.length) throw Error('No individual invocations');
  const agents = [...new Set(rows.map(r => r.agent))].sort().map(agent =>
    ({agent, ...totals(rows.filter(r => r.agent === agent))}));
  const wallMs = events.reduce((n,r) => Math.max(n,r.end),0) -
    events.reduce((n,r) => Math.min(n,r.start),Infinity);
  return {wallMs, total:totals(rows), agents, sources:[...new Set(rows.map(r => r.priceSource).filter(Boolean))]};
}

function table(report) {
  return ['Agent   Calls   Input   Output   Cached   Agent ms   USD   Retries   Iterations',
    ...[...report.agents,report.total].map(r => [r.agent ?? 'Total',r.calls,r.input,r.output,r.cached,
      r.agentMs,r.microUSD === null ? null : (r.estimates ? '~' : '') + r.microUSD/1e6,
      r.retries,r.iterations].map(x => x ?? 'unknown').join('   ')),
    'Wall time (ms)   ' + report.wallMs, ...(report.sources.length ? ['~ Estimated USD using ' + report.sources.join(', ')] : [])].join('\n');
}

if (require.main === module) {
  const [mode,run,file] = process.argv.slice(2);
  try {
    if (mode === 'record') record(JSON.parse(fs.readFileSync(0,'utf8')));
    else {
      const report = summary(run,file);
      console.log(table(report));
    }
  } catch {
    console.error('Agent telemetry unavailable. Check the run ID, event fields and metrics store permissions.');
    if (mode !== 'record') process.exitCode = 1;
  }
}
module.exports = {record, summary, table};
