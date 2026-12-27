#!/usr/bin/env bash
# Exercise real tools against a disposable checkout. Never read a user's run history.
set -euo pipefail
root="$(pwd)"
shared="$root/commands/_shared"
work="$(mktemp -d)"
trap 'rm -rf -- "$work"' EXIT
export AI_OLYMPUS_HOME="$work/metrics"
mkdir "$work/project" "$work/traces"
cd "$work/project"
git init -q
git config user.name Fixture
git config user.email fixture@example.invalid
mkdir tests
printf 'fn exercise() {}\n' > tests/example.rs
git add tests
git commit -qm base
base="$(git rev-parse HEAD)"
echo 'example' > README.md
git add README.md
git commit -qm docs
head="$(git rev-parse HEAD)"
run() { bash "$shared/agentic-vibes.sh" "$@"; }

run contracts install "$work/project" codex >/dev/null
test -s .agents/skills/ai-contracts/references/handoff.md
"$root/.tools/skill-checker" check --fail-on warning .agents/skills/ai-contracts | jq -e '.complete and .summary.skills==1'
run contracts install "$work/project" codex >/dev/null
printf '/.agents/\n/.agentic-vibes/\n' >> .git/info/exclude
bash "$shared/plan-route.sh" --tier FAST --tracker no | jq -e '.plan_id and (.stages | length == 3)'
jq -nc --arg rev "$head" --arg plan "$(bash "$shared/plan-route.sh" --tier FAST --tracker no | jq -r .plan_id)" '
  ["implementation","classification","scoped-validation","complete"] | to_entries[] |
  {seq:(.key+1),run:"fixture",task:"olympus",source:"runner",role:(if .key==0 then "donatello" else "krang" end),
   action:.value,output:{plan_id:$plan},revision:$rev,outcome:"ok",elapsed_ms:.key}' > "$work/traces/olympus.jsonl"
run replay "$base" "$work/traces" --tier FAST --tracker no > "$work/result"
jq -e '.verdict == "valid" and .data.fresh_passed' "$work/result"
cp "$work/traces/olympus.jsonl" "$work/trusted"
jq -nc --arg rev "$head" --arg plan "$(bash "$shared/plan-route.sh" --tier STANDARD --tracker no | jq -r .plan_id)" '
  ["implementation","classification","review","scoped-validation","complete"] | to_entries[] |
  {seq:(.key+1),run:"standard",task:"olympus",source:"runner",
   role:(["donatello","krang","leonardo","krang","krang"][.key]),
   action:.value,output:{plan_id:$plan},revision:$rev,outcome:"ok",elapsed_ms:.key}' > "$work/traces/olympus.jsonl"
run replay "$base" "$work/traces" --tier STANDARD --tracker no | jq -e '.verdict == "valid"'
jq -c '.output.plan_id="stale"' "$work/trusted" > "$work/traces/olympus.jsonl"
if run replay "$base" "$work/traces" --tier FAST --tracker no > "$work/result"; then exit 1; fi
jq -e '.reason == "fresh_check_failed"' "$work/result"
sed 's/donatello/april/' "$work/trusted" > "$work/traces/olympus.jsonl"
if run replay "$base" "$work/traces" --tier FAST --tracker no; then exit 1; fi
cp "$work/trusted" "$work/traces/olympus.jsonl"
sed 's/"source":"runner"/"source":"assistant"/' "$work/traces/olympus.jsonl" > "$work/claims"
mv "$work/claims" "$work/traces/olympus.jsonl"
if run replay "$base" "$work/traces" --tier FAST --tracker no > "$work/result"; then exit 1; fi
jq -e '.reason == "fresh_check_failed"' "$work/result"
echo 'test("example", fn () => true)->skip();' > tests/SampleTest.php
git add tests
git commit -qm skipped
sed "s/$head/$(git rev-parse HEAD)/g" "$work/trusted" > "$work/traces/olympus.jsonl"
if run replay "$base" "$work/traces" --tier FAST --tracker no > "$work/result"; then exit 1; fi
jq -e '.data.steps[0] | .id=="integrity" and .exit==1' "$work/result"
printf '#[ignore]\nfn exercise() {}\n' > tests/example.rs
git commit -qam ignored
assert_ignored_test() {
  local code=0
  bash "$root/skills/_shared/test-integrity.sh" scan --base "$base" --head "$(git rev-parse HEAD)" > "$work/scan" || code=$?
  [[ "$code" == 5 ]]
  grep -Fx $'candidate\ttest-skipped\ttests/example.rs\t1' "$work/scan"
}
assert_ignored_test
printf '\0binary' > image.bin
git add image.bin
git commit -qm binary
assert_ignored_test
node "$shared/agent-telemetry.cjs" record <<'JSON'
{"run":"fixture","id":"a","agent":"donatello","model":"small","phase":"implementation","iteration":1,"attempt":1,"start":1,"end":10,"outcome":"passed"}
JSON
bash "$shared/record-metrics.sh" --initial-tier FAST --final-tier FAST --status success --agent-dispatches 1
node "$shared/agent-telemetry.cjs" table fixture | grep -F 'Wall time (ms)   9'
run stats > "$work/first"
run stats > "$work/second"
cmp "$work/first" "$work/second"
jq -e '.data | .calls==1 and .agent_ms==9 and .legacy_summaries.all.completions==1' "$work/second"

# Use a private home so native evidence never enters the operator's store.
mkdir -p "$work/home/.local/bin"
ln -s "$HOME/.local/bin/ai-quality-gate" "$work/home/.local/bin/ai-quality-gate"
export HOME="$work/home" AI_OLYMPUS_LOCK_DIR="$work/locks"
printf '/.claude/run/\n' >> .gitignore
printf '%s\n' '{"extra":{"ai-olympus":{"gate":["php --version"],"gate-fresh":["php --version"]}}}' > composer.json
git add composer.json .gitignore
git commit -qm manifest
git update-ref refs/remotes/origin/master HEAD
git symbolic-ref refs/remotes/origin/HEAD refs/remotes/origin/master
bash "$shared/run-gate.sh" --tier full > "$work/gate"
jq -e '.quality_gate=="ai-quality-gate"' "$(jq -r .record "$work/gate")"
bash "$shared/verify-gate.sh" --tier full "$(git rev-parse HEAD)" | jq -e '.status=="valid"'
mv "$HOME/.ai-quality-gate" "$work/old-store"
if bash "$shared/verify-gate.sh" --tier full "$(git rev-parse HEAD)" > "$work/verify"; then exit 1; fi
jq -e '.status=="stale"' "$work/verify"
sed 's/"gate-fresh":\["php --version"\]/"gate-fresh":[]/' composer.json > next.json
mv next.json composer.json
git commit -qam no-fresh
git update-ref refs/remotes/origin/master HEAD
bash "$shared/run-gate.sh" --tier full | jq -e '.status=="passed" and .fresh==[]'
