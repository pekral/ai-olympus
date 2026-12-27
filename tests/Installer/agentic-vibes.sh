#!/usr/bin/env bash
# Exercise real tools against a disposable checkout. Never read a user's run history.
set -euo pipefail
shared="$(pwd)/commands/_shared"
work="$(mktemp -d)"
trap 'rm -rf -- "$work"' EXIT
export AI_OLYMPUS_HOME="$work/metrics"
mkdir "$work/project" "$work/traces"
cd "$work/project"
git init -q
git config user.name Fixture
git config user.email fixture@example.invalid
git commit -qm base --allow-empty
base="$(git rev-parse HEAD)"
echo 'example' > README.md
git add README.md
git commit -qm docs
head="$(git rev-parse HEAD)"
run() { bash "$shared/agentic-vibes.sh" "$@"; }

run contracts install "$work/project" codex >/dev/null
test -s .agents/skills/ai-contracts/references/handoff.md
run contracts install "$work/project" codex >/dev/null
printf '/.agents/\n/.agentic-vibes/\n' >> .git/info/exclude
bash "$shared/plan-route.sh" --tier FAST --tracker no | jq -e '.plan_id and (.stages | length == 3)'
jq -nc --arg rev "$head" '
  ["implementation","classification","scoped-validation","complete"] | to_entries[] |
  {seq:(.key+1),run:"fixture",task:"olympus",source:"runner",role:(if .key==0 then "donatello" else "krang" end),
   action:.value,revision:$rev,outcome:"ok",elapsed_ms:.key}' > "$work/traces/olympus.jsonl"
run replay "$base" "$work/traces" --tier FAST --tracker no > "$work/result"
jq -e '.verdict == "valid" and .data.fresh_passed' "$work/result"
cp "$work/traces/olympus.jsonl" "$work/trusted"
sed 's/donatello/april/' "$work/trusted" > "$work/traces/olympus.jsonl"
if run replay "$base" "$work/traces" --tier FAST --tracker no; then exit 1; fi
cp "$work/trusted" "$work/traces/olympus.jsonl"
sed 's/"source":"runner"/"source":"assistant"/' "$work/traces/olympus.jsonl" > "$work/claims"
mv "$work/claims" "$work/traces/olympus.jsonl"
if run replay "$base" "$work/traces" --tier FAST --tracker no > "$work/result"; then exit 1; fi
jq -e '.reason == "fresh_check_failed"' "$work/result"
mkdir tests
echo 'test("example", fn () => true)->skip();' > tests/SampleTest.php
git add tests
git commit -qm skipped
sed "s/$head/$(git rev-parse HEAD)/g" "$work/trusted" > "$work/traces/olympus.jsonl"
if run replay "$base" "$work/traces" --tier FAST --tracker no > "$work/result"; then exit 1; fi
jq -e '.data.steps[0] | .id=="integrity" and .exit==1' "$work/result"
node "$shared/agent-telemetry.cjs" record <<'JSON'
{"run":"fixture","id":"a","agent":"donatello","model":"small","phase":"implementation","iteration":1,"attempt":1,"start":1,"end":10,"outcome":"passed"}
JSON
bash "$shared/record-metrics.sh" --initial-tier FAST --final-tier FAST --status success --agent-dispatches 1
run stats > "$work/first"
run stats > "$work/second"
cmp "$work/first" "$work/second"
jq -e '.data | .calls==1 and .agent_ms==9 and .legacy_summaries.all.completions==1' "$work/second"
