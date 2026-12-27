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
run() { "$HOME/.local/bin/ai-team" "$@"; }

run contracts install "$work/project" codex >/dev/null
test -s .agents/skills/ai-contracts/references/handoff.md
"$root/.tools/skill-checker" check --fail-on warning .agents/skills/ai-contracts | jq -e '.complete and .summary.skills==1'
run contracts install "$work/project" codex >/dev/null
printf '/.agents/\n/.agentic-vibes/\n' >> .git/info/exclude
"$HOME/.local/bin/ai-team" route --tier FAST --tracker no | jq -e '.plan_id and (.stages | length == 3)'
run event-context "$base" --tier FAST --tracker no > "$work/context"
jq -e --arg rev "$head" --arg base "$base" '.revision==$rev and .output.base==$base and .output.version==1 and .output.plan_id' "$work/context"
jq -nc --slurpfile context "$work/context" '
  ["implementation","classification","scoped-validation","complete"] | to_entries[] |
  $context[0] + {seq:(.key+1),run:"fixture",source:"runner",role:(if .key==0 then "donatello" else "krang" end),
   action:.value,outcome:"ok",elapsed_ms:.key}' > "$work/traces/olympus.jsonl"
run replay "$base" "$work/traces" --tier FAST --tracker no > "$work/result"
jq -e '.verdict == "valid" and .data.fresh_passed' "$work/result"
cp "$work/traces/olympus.jsonl" "$work/trusted"
run event-context "$base" --tier STANDARD --tracker no > "$work/context"
jq -e --arg rev "$head" --arg base "$base" '.revision==$rev and .output.base==$base and .output.version==1 and .output.plan_id' "$work/context"
jq -nc --slurpfile context "$work/context" '
  ["implementation","classification","review","scoped-validation","complete"] | to_entries[] |
  $context[0] + {seq:(.key+1),run:"standard",source:"runner",
   role:(["donatello","krang","leonardo","krang","krang"][.key]),
   action:.value,outcome:"ok",elapsed_ms:.key}' > "$work/traces/olympus.jsonl"
run replay "$base" "$work/traces" --tier STANDARD --tracker no | jq -e '.verdict == "valid"'
# A correct final event cannot vouch for a stage from another plan or base.
for field in plan_id base version; do
  jq -c --arg field "$field" 'if .seq == 2 then .output[$field]="stale" else . end' "$work/trusted" > "$work/traces/olympus.jsonl"
  if run replay "$base" "$work/traces" --tier FAST --tracker no 2> "$work/error"; then exit 1; fi
  grep -q 'event context' "$work/error"
done
jq -c 'if .action == "complete" then .output.plan_id="stale" else . end' "$work/trusted" > "$work/traces/olympus.jsonl"
if run replay "$base" "$work/traces" --tier FAST --tracker no; then exit 1; fi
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
"$HOME/.local/bin/ai-team" record <<'JSON'
{"run":"fixture","id":"a","agent":"donatello","model":"small","phase":"implementation","iteration":1,"attempt":1,"start":1,"end":10,"outcome":"passed"}
JSON
node "$shared/verification-cases.cjs"
run record-metrics "$shared" --initial-tier FAST --final-tier FAST --status success --agent-dispatches 1
"$HOME/.local/bin/ai-team" summary -- fixture | "$HOME/.local/bin/ai-team" table | grep -F 'Wall time (ms)   9'
run stats > "$work/first"
run stats > "$work/second"
cmp "$work/first" "$work/second"
jq -e '.data | .calls==1 and .agent_ms==9 and .legacy_summaries.all.completions==1' "$work/second"

# Use a private home so native evidence never enters the operator's store.
mkdir -p "$work/home/.local/bin"
ln -s "$HOME/.local/bin/ai-quality-gate" "$work/home/.local/bin/ai-quality-gate"
ln -s "$HOME/.local/bin/ai-agent-policy" "$work/home/.local/bin/ai-agent-policy"
export HOME="$work/home" AI_OLYMPUS_LOCK_DIR="$work/locks"
printf '/.claude/run/\n' >> .gitignore
printf '%s\n' '{"extra":{"ai-olympus":{"gate":["make --version"],"gate-fresh":["make --version"]}}}' > composer.json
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
sed 's/"gate-fresh":\["make --version"\]/"gate-fresh":[]/' composer.json > next.json
mv next.json composer.json
git commit -qam no-fresh
git update-ref refs/remotes/origin/master HEAD
bash "$shared/run-gate.sh" --tier full | jq -e '.status=="passed" and .fresh==[]'
