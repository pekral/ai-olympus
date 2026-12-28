#!/usr/bin/env bash
# Select the inline database lens and optional runtime acceptance for a single-reviewer round.
set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

usage() {
  printf '%s\n' 'Usage: review-dispatch.sh --files <path|-> [--interactive-testing-off]' >&2
  printf '%s\n' '       review-dispatch.sh --verify-heads <pinned> <live> <reviewed> <run|skip> <tested> <brief> <review-state>' >&2
  printf '%s\n' '       review-dispatch.sh --verify-scenarios <round-plan.json> <round-report.json>' >&2
  printf '%s\n' '       review-dispatch.sh --verify-scenarios-at-head <commit> <round-plan.json> <round-report.json>' >&2
  printf '%s\n' '       review-dispatch.sh --verify-rendered-scenarios <round-report.json> <review-record.md>' >&2
  printf '%s\n' '       review-dispatch.sh --coverage-ci <default-manifest.json> <pr.json> <pinned> <checked-out-sha|empty>' >&2
  printf '%s\n' '       review-dispatch.sh --require-memory <brief> <round-key> <run|skip>' >&2
}

DB_RE='(^|/)(database|migrations|models|repositories|modelmanagers)/|(^|/)config/(database|cache)\.php$|\.sql$'
UI_RE='(^|/)(resources/|public/|routes/|app/(http|livewire|filament|console|jobs|notifications)/)'
SAFE_RE='(^|/)(agents|commands|rules|skills|codex|docs|tests|\.github|assets)/|(^|/)(readme|changelog|license|contributing|code_of_conduct)(\.[a-z0-9]+)?$|(^|/)(composer|package)(\.lock|\.json)$|(^|/)phpunit\.xml$|(^|/)(pint|rector)\.php$'
SAFE_NON_DB_RE="$SAFE_RE|(^|/)(resources/|public/)"
SAFE_NON_UI_RE="$SAFE_RE|$DB_RE"
emit() {
  local database="$1" database_reason="$2" raphael="$3" raphael_reason="$4"
  if [[ "$interactive_off" == true ]]; then
    raphael=skip
    raphael_reason='interactive testing switched off for this project'
  fi
  printf 'reviewer=leonardo\ndatabase=%s\ndatabase-reason=%s\nraphael=%s\nraphael-reason=%s\n' \
    "$database" "$database_reason" "$raphael" "$raphael_reason"
}

TEAM="$HOME/.local/bin/ai-team"
verify_heads() { "$TEAM" review-evidence "$HERE" verify-heads "$@"; }
require_memory() { "$TEAM" review-evidence "$HERE" require-memory "$@"; }

ENGINE="$HOME/.local/bin/ai-review-engine"
verify_scenarios() { "$ENGINE" scenarios verify -- "$1" "$2"; }
verify_scenarios_at_head() { "$ENGINE" scenarios verify --head="$1" -- "$2" "$3"; }
verify_rendered_scenarios() { "$ENGINE" scenarios rendered -- "$1" "$2"; }

self_test() (
  local fixture script output
  fixture="$(mktemp -d)"
  trap 'rm -rf -- "$fixture"' EXIT
  script="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/review-dispatch.sh"
  assert_row() { grep -Fxq -- "$1=$2" <<<"$output" || { printf 'FAIL %s expected %s\n' "$1" "$2" >&2; return 1; }; }
  assert_views() {
    assert_row database "$1"
    assert_row raphael "$2"
    assert_row reviewer leonardo
    [[ "$(grep -c '^reviewer=' <<<"$output")" == 1 ]]
    if grep -Eq '^(round-views|casey)=' <<<"$output"; then return 1; fi
  }
  output="$(printf '%s\n' commands/_shared/krang-workflow.inc | bash "$script" --files -)"
  assert_views skip skip
  assert_row database-reason 'no database path in complete known-non-database file list'
  assert_row raphael-reason 'no user-visible path in complete known-non-UI file list'
  printf '%s\n' 'ok    known non-product change omits both optional checks and records both reasons'
  output="$(printf '%s\n' database/migrations/2026_01_01_create_items.php | bash "$script" --files -)"
  assert_views run skip
  output="$(printf '%s\n' resources/views/items/index.blade.php | bash "$script" --files -)"
  assert_views skip run
  printf '%s\n' 'ok    database and user-visible changes select their respective checks'
  output="$(printf '%s\n' src/NewArea.php | bash "$script" --files -)"
  assert_views run run
  output="$(bash "$script" --files - </dev/null)"
  assert_views run run
  output="$(bash "$script" --files "$fixture/missing")"
  assert_views run run
  output="$(printf '\n' | bash "$script" --files -)"
  assert_views run run
  output="$(printf '%s\n' src/NewArea.php | bash "$script" --files - --interactive-testing-off)"
  assert_views run skip
  assert_row raphael-reason 'interactive testing switched off for this project'
  printf '%s\n' 'ok    unknown and incomplete inputs select both checks unless interactive testing is off'

  local head=1111111111111111111111111111111111111111 stale=2222222222222222222222222222222222222222 code
  mkdir -p "$fixture/.claude/run"
  cd "$fixture"
  local brief=.claude/run/v.md state=.claude/run/v-state.json ledger=.claude/run/v.memory-reads
  printf '%s\n' '{"event":"read","phase":"review","role":"leonardo","key":"round1","status":"none","slice":null}' \
    '{"event":"read","phase":"review","role":"raphael","key":"round1","status":"none","slice":null}' >"$ledger"
  output="$(bash "$script" --verify-heads "$head" "$head" "$head" run "$head" "$brief" "$state")"
  [[ "$output" == "verified-head=$head" ]]
  output="$(bash "$script" --verify-heads "$head" "$head" "$head" skip '' "$brief" "$state")"
  [[ "$output" == "verified-head=$head" ]]
  assert_stale() {
    local reason="$1"
    shift
    if output="$(bash "$script" --verify-heads "$head" "$@" "$brief" "$state" 2>&1)"; then return 1; fi
    [[ "$output" == "blocked=$reason" ]]
  }
  assert_stale 'pull request head changed or unreadable' "$stale" "$head" run "$head"
  assert_stale 'Leonardo result missing or stale' "$head" "$stale" run "$head"
  assert_stale 'Raphael result missing or stale' "$head" "$head" run "$stale"
  assert_stale 'Raphael result missing or stale' "$head" "$head" run ''
  assert_stale 'invalid Raphael selection or unexpected result' "$head" "$head" skip "$head"
  assert_stale 'invalid Raphael selection or unexpected result' "$head" "$head" off ''
  if output="$(bash "$script" --verify-heads '' '' '' run '' "$brief" "$state" 2>&1)"; then return 1; fi
  [[ "$output" == 'blocked=pinned head missing or invalid' ]]
  if output="$(bash "$script" --verify-heads "$head" "$head" "$head" skip '' 2>&1)"; then return 1; fi
  printf '%s\n' 'ok    selected review evidence must match the pinned and live heads'

  assert_memory_refused() {
    local reason="$1"
    shift
    code=0
    output="$(bash "$script" --verify-heads "$@" "$brief" "$state" 2>&1)" || code=$?
    [[ "$code" == 3 && "$output" == *"blocked=$reason" ]]
  }
  : >"$ledger"
  assert_memory_refused 'no code-review memory search is recorded for the first review round' "$head" "$head" "$head" skip ''
  printf '%s\n' '{"event":"read","phase":"review","role":"leonardo","key":"round1","status":"none","slice":null}' >"$ledger"
  assert_memory_refused 'no code-review memory search is recorded for the first review round' "$head" "$head" "$head" run "$head"
  : >"$ledger"
  local dispatches=.claude/run/v.dispatches
  jq -n --arg revision "$stale" '{iteration: 2, revision: $revision, findings: [{finding_id: "r-b", severity: "medium", status: "new"}]}' >"$state"
  output="$(bash "$script" --verify-heads "$head" "$head" "$head" skip '' "$brief" "$state")"
  [[ "$output" == "verified-head=$head" ]]
  jq -n --arg revision "$stale" '{iteration: 2, revision: $revision, findings: [{finding_id: "r-a", severity: "critical", status: "confirmed"}]}' >"$state"
  printf '%s\n' "leonardo:cr|$head|3|dispatched|2026-12-18T10:00:00Z" >"$dispatches"
  output="$(bash "$script" --verify-heads "$head" "$head" "$head" skip '' "$brief" "$state")"
  [[ "$output" == "verified-head=$head" ]]
  printf '%s\n' 'ok    a loop state that an earlier run left behind owes no search of this run'
  jq -n --arg revision "$stale" '{iteration: 1, revision: $revision, findings: [
    {finding_id: "r-a", severity: "critical", status: "confirmed"}, {finding_id: "r-b", severity: "medium", status: "new"}]}' >"$state"
  printf '%s\n' "donatello:fix|$stale|1|dispatched|2026-12-18T10:01:00Z" "donatello:fix|$head|1|delivered|2026-12-18T10:02:00Z" >>"$dispatches"
  assert_memory_refused 'no code-review memory search is recorded for the fix of the Critical findings of round 1' \
    "$head" "$head" "$head" run "$head"
  printf '%s\n' '{"event":"read","phase":"critical","role":"donatello","key":"r1","status":"none","slice":null}' >>"$ledger"
  output="$(bash "$script" --verify-heads "$head" "$head" "$head" run "$head" "$brief" "$state")"
  [[ "$output" == "verified-head=$head" ]]
  jq -n --arg revision "$head" '{iteration: 1, revision: $revision, findings: [{finding_id: "r-a", severity: "critical", status: "confirmed"}]}' >"$state"
  : >"$ledger"
  assert_memory_refused 'no code-review memory search is recorded for the fix of the Critical findings of round 1' \
    "$head" "$head" "$head" skip ''
  jq -n --arg revision "$stale" '{iteration: 2, revision: $revision, findings: [{finding_id: "r-a", severity: "critical", status: "resolved"}]}' >"$state"
  output="$(bash "$script" --verify-heads "$head" "$head" "$head" skip '' "$brief" "$state")"
  [[ "$output" == "verified-head=$head" ]]
  printf '%s\n' 'not json' >"$state"
  if output="$(bash "$script" --verify-heads "$head" "$head" "$head" skip '' "$brief" "$state" 2>&1)"; then return 1; fi
  [[ "$output" == 'blocked=the review state is unreadable' ]]
  printf '%s\n' 'ok    a round is accepted only with the memory searches of the first round and of the last Critical fix'

  jq -n --arg head "$head" '{head: $head, round: "round-1", scenarios: [
    {id: "upload-combined", scenario: "Upload one CSV with new and existing contacts.", channel: "browser", input: "CSV upload"},
    {id: "unsubscribe-link", scenario: "Use the unsubscribe link from the contact page.", channel: "browser", input: "contact-page link"}
  ]}' >"$fixture/scenario-plan.json"
  jq '. + {scenarios: [
    (.scenarios[0] + {verdict: "Passed", observation: "The combined CSV import completed in the local browser.", exception: null}),
    (.scenarios[1] + {verdict: "Not verified", observation: "The link remains visibly unverified.", exception: {scope: "local", reason: "The local environment cannot start the external provider callback.", unavailable_prerequisite: "provider callback service", evidence: "curl -sS http://localhost:9300/health exited 7: connection refused; grep -c callback docker-compose.yml printed 0"}})
  ]}' "$fixture/scenario-plan.json" >"$fixture/scenario-report.json"
  output="$(bash "$script" --verify-scenarios "$fixture/scenario-plan.json" "$fixture/scenario-report.json")"
  [[ "$output" == $'status=verified\nscenarios=2' ]]
  output="$(bash "$script" --verify-scenarios-at-head "$head" "$fixture/scenario-plan.json" "$fixture/scenario-report.json")"
  [[ "$output" == $'status=verified\nscenarios=2' ]]
  jq --arg stale "$stale" '.head = $stale' "$fixture/scenario-report.json" >"$fixture/scenario-stale-report.json"
  if output="$(bash "$script" --verify-scenarios-at-head "$head" "$fixture/scenario-plan.json" "$fixture/scenario-stale-report.json" 2>&1)"; then return 1; fi
  [[ "$output" == $'status=blocked\nreason=reported scenario head or round does not match the round plan' ]]
  jq --arg stale "$stale" '.head = $stale' "$fixture/scenario-plan.json" >"$fixture/scenario-stale-plan.json"
  if output="$(bash "$script" --verify-scenarios-at-head "$head" "$fixture/scenario-stale-plan.json" "$fixture/scenario-stale-report.json" 2>&1)"; then return 1; fi
  [[ "$output" == $'status=blocked\nreason=accepted scenario head does not match the publication head' ]]
  jq '.scenarios = []' "$fixture/scenario-report.json" >"$fixture/scenario-empty.json"
  if output="$(bash "$script" --verify-scenarios "$fixture/scenario-plan.json" "$fixture/scenario-empty.json" 2>&1)"; then return 1; fi
  [[ "$output" == $'status=recovery-required\npending_ids=upload-combined,unsubscribe-link\nreason=planned scenarios are missing or Blocked' ]]
  jq '.scenarios = [.scenarios[0]]' "$fixture/scenario-report.json" >"$fixture/scenario-missing.json"
  if output="$(bash "$script" --verify-scenarios "$fixture/scenario-plan.json" "$fixture/scenario-missing.json" 2>&1)"; then return 1; fi
  [[ "$output" == $'status=recovery-required\npending_ids=unsubscribe-link\nreason=planned scenarios are missing or Blocked' ]]
  jq '(.scenarios[1].verdict) = "Blocked" | .scenarios[1].exception = null' "$fixture/scenario-report.json" >"$fixture/scenario-blocked.json"
  if output="$(bash "$script" --verify-scenarios "$fixture/scenario-plan.json" "$fixture/scenario-blocked.json" 2>&1)"; then return 1; fi
  [[ "$output" == $'status=recovery-required\npending_ids=unsubscribe-link\nreason=planned scenarios are missing or Blocked' ]]
  jq '.scenarios += [{id: "late-unsubscribe", scenario: "Use the unsubscribe button in the local browser.", channel: "browser", input: "settings button"}]' "$fixture/scenario-plan.json" >"$fixture/scenario-late-plan.json"
  if output="$(bash "$script" --verify-scenarios "$fixture/scenario-late-plan.json" "$fixture/scenario-report.json" 2>&1)"; then return 1; fi
  [[ "$output" == $'status=recovery-required\npending_ids=late-unsubscribe\nreason=planned scenarios are missing or Blocked' ]]
  jq '.scenarios += [{id: "late-unsubscribe", scenario: "Use the unsubscribe button in the local browser.", channel: "browser", input: "settings button", verdict: "Passed", observation: "The settings button unsubscribed the local account.", exception: null}]' "$fixture/scenario-report.json" >"$fixture/scenario-late-complete.json"
  output="$(bash "$script" --verify-scenarios "$fixture/scenario-late-plan.json" "$fixture/scenario-late-complete.json")"
  [[ "$output" == $'status=verified\nscenarios=3' ]]
  cat >"$fixture/rendered-record.md" <<'EOF'
## Interactive testing

| Scenario | Viewport | Verdict | Observation |
|---|---|---|---|
| Upload one CSV with new and existing contacts. | desktop | Passed | The combined CSV import completed in the local browser. |
| Use the unsubscribe link from the contact page. | desktop | Not verified | The link remains visibly unverified. Local limitation: The local environment cannot start the external provider callback.. Unavailable prerequisite: provider callback service. |
EOF
  output="$(bash "$script" --verify-rendered-scenarios "$fixture/scenario-report.json" "$fixture/rendered-record.md")"
  [[ "$output" == $'status=rendered\nscenarios=2' ]]
  jq '(.scenarios[0].scenario) = "Upload | combine contacts"' "$fixture/scenario-report.json" >"$fixture/scenario-pipe-report.json"
  sed 's/Upload one CSV with new and existing contacts./Upload \&#124; combine contacts/' "$fixture/rendered-record.md" >"$fixture/rendered-pipe.md"
  output="$(bash "$script" --verify-rendered-scenarios "$fixture/scenario-pipe-report.json" "$fixture/rendered-pipe.md")"
  [[ "$output" == $'status=rendered\nscenarios=2' ]]
  sed '/Use the unsubscribe link/d' "$fixture/rendered-record.md" >"$fixture/rendered-missing.md"
  if output="$(bash "$script" --verify-rendered-scenarios "$fixture/scenario-report.json" "$fixture/rendered-missing.md" 2>&1)"; then return 1; fi
  [[ "$output" == $'status=blocked\nreason=review record Interactive testing rows do not match the accepted scenario report' ]]
  sed 's/contact page/contact settings/' "$fixture/rendered-record.md" >"$fixture/rendered-mutated.md"
  if output="$(bash "$script" --verify-rendered-scenarios "$fixture/scenario-report.json" "$fixture/rendered-mutated.md" 2>&1)"; then return 1; fi
  [[ "$output" == $'status=blocked\nreason=review record Interactive testing rows do not match the accepted scenario report' ]]
  jq '(.scenarios[0].channel) = "http"' "$fixture/scenario-report.json" >"$fixture/scenario-wrong-channel.json"
  if output="$(bash "$script" --verify-scenarios "$fixture/scenario-plan.json" "$fixture/scenario-wrong-channel.json" 2>&1)"; then return 1; fi
  [[ "$output" == $'status=blocked\nreason=reported scenarios are reordered or do not exactly match the round plan' ]]
  jq '.scenarios |= reverse' "$fixture/scenario-report.json" >"$fixture/scenario-reordered.json"
  if output="$(bash "$script" --verify-scenarios "$fixture/scenario-plan.json" "$fixture/scenario-reordered.json" 2>&1)"; then return 1; fi
  [[ "$output" == $'status=blocked\nreason=reported scenarios are reordered or do not exactly match the round plan' ]]
  jq '(.scenarios[1].exception.reason) = "Covered by automated tests."' "$fixture/scenario-report.json" >"$fixture/scenario-automated.json"
  if output="$(bash "$script" --verify-scenarios "$fixture/scenario-plan.json" "$fixture/scenario-automated.json" 2>&1)"; then return 1; fi
  [[ "$output" == $'status=blocked\nreason=Not verified needs a verified local limitation, never automated coverage, another channel, or preparable local data' ]]
  jq '(.scenarios[1].exception.unavailable_prerequisite) = "missing test data"' "$fixture/scenario-report.json" >"$fixture/scenario-preparable.json"
  if output="$(bash "$script" --verify-scenarios "$fixture/scenario-plan.json" "$fixture/scenario-preparable.json" 2>&1)"; then return 1; fi
  [[ "$output" == $'status=blocked\nreason=Not verified needs a verified local limitation, never automated coverage, another channel, or preparable local data' ]]
  jq '(.scenarios[1].exception.evidence) = ""' "$fixture/scenario-report.json" >"$fixture/scenario-no-evidence.json"
  if output="$(bash "$script" --verify-scenarios "$fixture/scenario-plan.json" "$fixture/scenario-no-evidence.json" 2>&1)"; then return 1; fi
  [[ "$output" == $'status=blocked\nreason=Not verified needs evidence: the command that shows the local prerequisite unavailable and its result' ]]
  jq '.scenarios[1].exception |= del(.evidence)' "$fixture/scenario-report.json" >"$fixture/scenario-legacy-exception.json"
  if output="$(bash "$script" --verify-scenarios "$fixture/scenario-plan.json" "$fixture/scenario-legacy-exception.json" 2>&1)"; then return 1; fi
  [[ "$output" == $'status=blocked\nreason=round scenario data is malformed' ]]
  # The 2026-12-18 incident: the tester claimed a missing UI path for an action that a route serves.
  jq '(.scenarios[1].observation) = "Re-adding the e-mail through Add contact did not resubscribe it; the resubscribe ran through the contact facade." | (.scenarios[1].exception.reason) = "There is no UI path to resubscribe an unsubscribed contact." | (.scenarios[1].exception.unavailable_prerequisite) = "resubscribe control"' "$fixture/scenario-report.json" >"$fixture/scenario-no-ui-path.json"
  if output="$(bash "$script" --verify-scenarios "$fixture/scenario-plan.json" "$fixture/scenario-no-ui-path.json" 2>&1)"; then return 1; fi
  [[ "$output" == $'status=blocked\nreason=a missing UI path or control is a finding or an unfinished walkthrough, never a local limitation' ]]
  jq '(.scenarios[1].exception.evidence) = ""' "$fixture/scenario-no-ui-path.json" >"$fixture/scenario-no-ui-path-unproven.json"
  if output="$(bash "$script" --verify-scenarios "$fixture/scenario-plan.json" "$fixture/scenario-no-ui-path-unproven.json" 2>&1)"; then return 1; fi
  [[ "$output" == $'status=blocked\nreason=a missing UI path or control is a finding or an unfinished walkthrough, never a local limitation' ]]
  jq '(.scenarios[1].exception.reason) = "Aplikace nemá ovládací prvek pro opětovné přihlášení kontaktu."' "$fixture/scenario-report.json" >"$fixture/scenario-no-ui-path-cs.json"
  if output="$(bash "$script" --verify-scenarios "$fixture/scenario-plan.json" "$fixture/scenario-no-ui-path-cs.json" 2>&1)"; then return 1; fi
  [[ "$output" == $'status=blocked\nreason=a missing UI path or control is a finding or an unfinished walkthrough, never a local limitation' ]]
  local phrase
  while IFS= read -r phrase; do
    jq --arg phrase "$phrase" '(.scenarios[1].exception.reason) = $phrase' "$fixture/scenario-report.json" >"$fixture/scenario-phrase.json"
    if output="$(bash "$script" --verify-scenarios "$fixture/scenario-plan.json" "$fixture/scenario-phrase.json" 2>&1)"; then
      printf 'FAIL logging limitation accepted: %s\n' "$phrase" >&2; return 1
    fi
    [[ "$output" == $'status=blocked\nreason=logging that no local or test environment shows is left out of the scenario, never a local limitation' ]] \
      || { printf 'FAIL logging limitation not named: %s\n' "$phrase" >&2; return 1; }
  done <<'PHRASES'
Error reporting is production-only; the application provides no local Bugsnag endpoint.
Lokální aplikace nemá přístup k produkčnímu Bugsnagu.
Bugsnag není lokálně dostupný pro akceptační kritérium.
Sentry receives events only in production.
The production log channel is not available locally.
Chybové hlášení odchází jen z produkce.
Metrics go to Datadog only in production.
Logy odcházejí do Papertrailu jen z produkce.
Application performance monitoring runs only in production.
PHRASES
  while IFS= read -r phrase; do
    jq --arg phrase "$phrase" '(.scenarios[1].exception.reason) = $phrase' "$fixture/scenario-report.json" >"$fixture/scenario-phrase.json"
    if output="$(bash "$script" --verify-scenarios "$fixture/scenario-plan.json" "$fixture/scenario-phrase.json" 2>&1)"; then
      printf 'FAIL absence claim accepted: %s\n' "$phrase" >&2; return 1
    fi
    [[ "$output" == *'never a local limitation' ]] || { printf 'FAIL absence claim not named: %s\n' "$phrase" >&2; return 1; }
  done <<'PHRASES'
There is no way to resubscribe a contact in the UI.
The UI does not offer a resubscribe action.
The UI lacks a resubscribe button.
There is no resubscribe button.
The contact detail has no resubscribe control.
Unsubscribed contacts cannot be resubscribed from the UI.
No UI exists for resubscribing.
The UI doesn't have a resubscribe option.
UI neumožňuje znovu přihlásit kontakt.
Nelze to udělat v UI.
V aplikaci neexistuje tlačítko pro opětovné přihlášení.
PHRASES
  while IFS= read -r phrase; do
    jq --arg phrase "$phrase" '(.scenarios[1].exception.reason) = $phrase' "$fixture/scenario-report.json" >"$fixture/scenario-phrase.json"
    output="$(bash "$script" --verify-scenarios "$fixture/scenario-plan.json" "$fixture/scenario-phrase.json" 2>&1)" \
      || { printf 'FAIL environment limitation refused: %s\n' "$phrase" >&2; return 1; }
  done <<'PHRASES'
The application provides no local endpoint for the shipping carrier.
Lokální aplikace nemá přístup k produkčnímu skladovému systému.
V aplikaci chybí lokální SMTP služba.
The WhatsApp app has no local runtime.
The app has no local sandbox for the WhatsApp provider.
The application has no credentials for the payment gateway sandbox locally.
The frontend has no local build: the SPA lives in a separate repository.
The provider callback service is not reachable through the frontend proxy locally.
The external provider sends no unsubscribe link to the local mail catcher.
The OAuth provider has no local callback path.
The payment provider offers no sandbox for checkout path testing.
The status page does not load the provider callback link locally.
There is no way to start the SMS gateway locally, so the verification code cannot be typed in the browser.
Platební brána není lokálně dostupná, akce platby proto nejde dokončit.
Dopravce není lokálně dostupný pro akceptační kritérium.
Lokálně chybí SMTP server pro odkaz v e-mailu.
No local mail catcher runs, so the reset link cannot be opened.
The local environment has no SMS gateway.
Logging in through the SSO provider needs the identity provider, which has no local runtime.
The OAuth identity provider has no local runtime, so logging into the customer portal cannot finish.
The uptime monitoring provider has no local sandbox for the status check webhook.
The customer error report e-mail needs an SMTP server, which runs only in production.
The import log file upload needs S3, which has no local runtime.
PHRASES
  jq '.scenarios += [.scenarios[0]]' "$fixture/scenario-plan.json" >"$fixture/scenario-duplicate.json"
  if output="$(bash "$script" --verify-scenarios "$fixture/scenario-duplicate.json" "$fixture/scenario-report.json" 2>&1)"; then return 1; fi
  [[ "$output" == $'status=blocked\nreason=round scenario data is malformed' ]]
  printf '%s\n' 'ok    every planned browser scenario keeps its exact input and needs observed evidence or a concrete local limitation with its check; a missing UI path is never a limitation; missing and Blocked rows name the same-head follow-up ids'

  printf '%s\n' '{"coverage":{"ci-check":"Changed lines"}}' >"$fixture/manifest.json"
  jq -nc --arg head "$head" --arg url 'https://github.com/acme/app/actions/runs/42/job/21' '
    {kind:"pr",headRefOid:$head,repo:{nameWithOwner:"acme/app"},changedFiles:1,files:[{path:"src/Foo.php"}],
     statusCheckRollup:[{context:"Changed lines",state:"SUCCESS",targetUrl:$url}]}' >"$fixture/pr.json"
  assert_coverage() {
    local expected="$1" checkout="$2" changes="${3:-.}"
    jq -c "$changes" "$fixture/pr.json" >"$fixture/candidate.json"
    output="$(bash "$script" --coverage-ci "$fixture/manifest.json" "$fixture/candidate.json" "$head" "$checkout")"
    [[ "$(jq -r '.decision' <<<"$output")" == "$expected" ]] || { printf 'FAIL expected coverage %s\n' "$expected" >&2; return 1; }
  }
  assert_coverage verify ''
  assert_coverage ci "$head"
  assert_coverage local "$stale"
  assert_coverage local "$head" '.headRefOid = "another revision"'
  assert_coverage local "$head" '.statusCheckRollup[0].context = "Other coverage"'
  assert_coverage local "$head" '.statusCheckRollup[0].state = "SKIPPED"'
  assert_coverage local "$head" '.statusCheckRollup += .statusCheckRollup'
  assert_coverage local "$head" '.files[0].path = ".github/workflows/coverage.yml"'
  assert_coverage local "$head" '.statusCheckRollup[0].targetUrl = "https://github.com/other/app/actions/runs/42/job/21"'
  assert_coverage failed "$head" '.statusCheckRollup[0].state = "FAILURE"'
  printf '%s\n' 'ok    CI coverage needs the unique configured check and evidence of the exact checkout'

  mkdir -p "$fixture/.claude/run"
  (
    cd "$fixture"
    code=0
    bash "$script" --require-memory .claude/run/t.md round1 skip >/dev/null 2>&1 || code=$?
    [[ "$code" == 3 ]]
    printf '%s\n' '{"event":"read","phase":"review","role":"leonardo","key":"round1","status":"none","slice":null}' >.claude/run/t.memory-reads
    bash "$script" --require-memory .claude/run/t.md round1 skip >/dev/null
    code=0
    bash "$script" --require-memory .claude/run/t.md round1 run >/dev/null 2>&1 || code=$?
    [[ "$code" == 3 ]]
    code=0
    bash "$script" --require-memory .claude/run/t.md round1 maybe >/dev/null 2>&1 || code=$?
    [[ "$code" == 1 ]]
  )
  printf '%s\n' 'ok    the first review round needs a recorded memory search for each selected recipient'

)

if [[ $# == 1 && "$1" == --self-test ]]; then self_test; exit 0; fi
if [[ $# == 8 && "$1" == --verify-heads ]]; then shift; verify_heads "$@"; exit 0; fi
if [[ $# == 3 && "$1" == --verify-scenarios ]]; then shift; verify_scenarios "$@"; exit 0; fi
if [[ $# == 4 && "$1" == --verify-scenarios-at-head ]]; then shift; verify_scenarios_at_head "$@"; exit 0; fi
if [[ $# == 3 && "$1" == --verify-rendered-scenarios ]]; then shift; verify_rendered_scenarios "$@"; exit 0; fi
if [[ $# == 5 && "$1" == --coverage-ci ]]; then shift; exec "$HOME/.local/bin/ai-test-checks" coverage-ci "$@"; fi
if [[ $# == 4 && "$1" == --require-memory ]]; then shift; require_memory "$@"; exit $?; fi

interactive_off=false
if [[ "$#" -eq 3 && "$3" == '--interactive-testing-off' ]]; then interactive_off=true
elif [[ "$#" -ne 2 ]]; then usage; exit 1; fi
[[ "$1" == '--files' ]] || { usage; exit 1; }
list="$2"
[[ "$list" == '-' ]] && list=/dev/stdin
[[ -r "$list" ]] || { emit run 'fail-open — changed-file list is unreadable' run 'fail-open — changed-file list is unreadable'; exit 0; }

database=skip; database_reason='no database path in complete known-non-database file list'
raphael=skip; raphael_reason='no user-visible path in complete known-non-UI file list'
count=0
shopt -s nocasematch
while IFS= read -r path || [[ -n "$path" ]]; do
  [[ -n "$path" && "$path" != *$'\r'* ]] || { emit run 'fail-open — changed-file list is malformed' run 'fail-open — changed-file list is malformed'; exit 0; }
  count=$((count + 1))
  if [[ "$path" =~ $DB_RE ]]; then database=run; database_reason="database-relevant path: $path"
  elif [[ ! "$path" =~ $SAFE_NON_DB_RE ]]; then database=run; database_reason="fail-open — unclassified path: $path"; fi
  if [[ "$path" =~ $UI_RE ]]; then raphael=run; raphael_reason="user-visible path: $path"
  elif [[ ! "$path" =~ $SAFE_NON_UI_RE ]]; then raphael=run; raphael_reason="fail-open — unclassified path: $path"; fi
done <"$list"
[[ "$count" -gt 0 ]] || { emit run 'fail-open — changed-file list is empty' run 'fail-open — changed-file list is empty'; exit 0; }
emit "$database" "$database_reason" "$raphael" "$raphael_reason"
