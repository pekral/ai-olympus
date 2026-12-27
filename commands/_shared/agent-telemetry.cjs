'use strict';

// Preserve the public Node module for existing callers. AI Team owns telemetry.
const fs = require('node:fs');
const {execFileSync} = require('node:child_process');
const binary = require('node:path').join(require('node:os').homedir(), '.local/bin/ai-team');
const invoke = (args, value) => execFileSync(binary, args, {
  encoding:'utf8', input:JSON.stringify(value), stdio:['pipe','pipe','pipe']
});
function record(event) { invoke(['record'], event); }
function summary(run, file) { return JSON.parse(invoke(['summary', '--', run, ...(file ? [file] : [])])); }
function table(report) { return invoke(['table'], report).trimEnd(); }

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
