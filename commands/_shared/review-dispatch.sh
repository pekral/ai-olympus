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
# An absence claim about the application ("the UI has no path for X") is never an
# environment limitation: it is a finding or an unfinished walkthrough.
# Every alternative is anchored to the UI or to a UI control, so a missing link from a local
# mail catcher or a provider with no local runtime stays a valid environment limitation.
UI_WORD='(ui|user interface)'
# Logging, monitoring, or error reporting is never a local limitation: a part that no local or
# test environment shows is left out of the scenario, and a required one is judged from code and tests.
LOGGING_RE='\b(bugsnag(u|em)?|sentry)\b|\blogging\b(?! (in|into|on|out)\b)|\b(error|exception) report(ing|er|ers)\b|\b(error|application|performance) monitoring\b|\b(log channel|application logs?|log entr(y|ies))\b|\bmetrics? (go|goes|are sent|is sent)\b|\blogování\b|\blogy\b|hlášení chyb|chybové hlášení'
CS_CONTROL='(ovládací prvek|tlačítko|cesta|cestu|akce|akci|odkaz|volba|volbu)([ ,;.]|$)'
ABSENCE_RE="\\bno( [a-z-]+){0,3} (control|button)s?\\b"
ABSENCE_RE+="|\\bno $UI_WORD\\b( [a-z]+)? (exists|for|to|path|control|way|route|button|option|action|entry)"
ABSENCE_RE+="|\\b$UI_WORD\\b( [a-z']+){0,2} (lacks|does not|doesn't|has no|offers no|provides no|exposes no)( [a-z-]+){0,4} (path|control|button|action|option|link|menu|way)s?\\b"
ABSENCE_RE+="|\\bno( [a-z-]+){0,3} (path|action|option|link|way)s?\\b[^,;.]* (in|on|from|through|via) the $UI_WORD\\b"
ABSENCE_RE+="|\\b(cannot|can.t) be [a-z]+ (from|in|through|via) the $UI_WORD\\b"
ABSENCE_RE+="|\\bnot (possible|available|exposed|doable) (from|in|through|via) the $UI_WORD\\b"
ABSENCE_RE+='|\b(ui|rozhraní) (neumožňuje|nenabízí)'
ABSENCE_RE+="|(ui|rozhraní|aplikace) nemá( [^ ,;.]+){0,2} $CS_CONTROL"
ABSENCE_RE+="|v (ui|rozhraní|aplikaci) (není|neexistuje|chybí)( [^ ,;.]+){0,2} $CS_CONTROL"
ABSENCE_RE+='|(nelze|nejde)( [^ ,;.]+){0,4} (v|z|přes) (ui|rozhraní)([ ,;.]|$)'
ABSENCE_RE+='|(v|z|přes) (ui|rozhraní) (nelze|nejde)'

emit() {
  local database="$1" database_reason="$2" raphael="$3" raphael_reason="$4"
  if [[ "$interactive_off" == true ]]; then
    raphael=skip
    raphael_reason='interactive testing switched off for this project'
  fi
  printf 'reviewer=leonardo\ndatabase=%s\ndatabase-reason=%s\nraphael=%s\nraphael-reason=%s\n' \
    "$database" "$database_reason" "$raphael" "$raphael_reason"
}

verify_heads() {
  local pinned="$1" live="$2" reviewed="$3" qa_mode="$4" tested="$5" brief="$6" state="$7" reason
  if [[ ! "$pinned" =~ ^[0-9a-f]{40}$ ]]; then
    reason='pinned head missing or invalid'
  elif [[ "$live" != "$pinned" ]]; then
    reason='pull request head changed or unreadable'
  elif [[ "$reviewed" != "$pinned" ]]; then
    reason='Leonardo result missing or stale'
  elif [[ "$qa_mode" == run && "$tested" != "$pinned" ]]; then
    reason='Raphael result missing or stale'
  elif [[ "$qa_mode" != run && ( "$qa_mode" != skip || -n "$tested" ) ]]; then
    reason='invalid Raphael selection or unexpected result'
  else
    verify_memory "$brief" "$state" "$qa_mode" || return $?
    printf 'verified-head=%s\n' "$pinned"
    return 0
  fi
  printf 'blocked=%s\n' "$reason" >&2
  return 1
}

# A round is accepted only when the code-review memory searches that this run owed for it are on record (issue #940).
# The loop state may come from an earlier run, and the records of that run are gone, so each check is bound to what
# this run dispatched: the searches of leonardo and the selected raphael when the round is the first of the loop
# (the state records no round yet), and the search for the fix of the Critical findings that the last recorded round
# left open when this run's dispatch ledger holds that fix (`memory-read.sh dispatched`).
verify_memory() {
  local brief="$1" state="$2" qa_mode="$3" summary iteration=0 critical=0 code=0
  if [[ -z "$state" ]]; then
    printf 'blocked=%s\n' 'the review state path is missing' >&2
    return 1
  fi
  if [[ -e "$state" ]]; then
    summary="$(jq -er '[(.iteration // 0), ([.findings[]? | select(.severity == "critical"
      and (.status == "new" or .status == "confirmed" or .status == "needs-verification"))] | length)] | @tsv' "$state" 2>/dev/null)" || {
      printf 'blocked=%s\n' 'the review state is unreadable' >&2
      return 1
    }
    IFS=$'\t' read -r iteration critical <<<"$summary"
  fi
  if [[ "$iteration" == 0 ]]; then
    require_memory "$brief" round1 "$qa_mode" >/dev/null || {
      printf 'blocked=%s\n' 'no code-review memory search is recorded for the first review round' >&2
      return 3
    }
  fi
  [[ "$critical" -gt 0 ]] || return 0
  "$HERE/memory-read.sh" dispatched --phase critical --key "r$iteration" --brief "$brief" 2>/dev/null || code=$?
  case "$code" in
  0) ;;
  3) return 0 ;;
  *) printf 'blocked=%s\n' 'the dispatch ledger check failed' >&2; return 1 ;;
  esac
  "$HERE/memory-read.sh" require --phase critical --key "r$iteration" --brief "$brief" --role donatello >/dev/null || {
    printf 'blocked=%s\n' "no code-review memory search is recorded for the fix of the Critical findings of round $iteration" >&2
    return 3
  }
}

# The first review round dispatches only after the code-review memory search of every recipient is recorded:
# leonardo, and raphael when the selector says run. `memory-read.sh require` owns the check.
require_memory() {
  local brief="$1" key="$2" raphael="$3" roles=(--role leonardo)
  case "$raphael" in
  run) roles+=(--role raphael) ;;
  skip) ;;
  *) printf 'blocked=%s\n' 'the raphael selection must be run or skip' >&2; return 1 ;;
  esac
  "$HERE/memory-read.sh" require --phase review --key "$key" --brief "$brief" "${roles[@]}"
}

verify_scenarios() {
  local plan="$1" report="$2" result
  if [[ ! -r "$plan" || ! -r "$report" ]]; then
    printf '%s\n' 'status=blocked' 'reason=round scenario plan or report is unreadable' >&2
    return 1
  fi

  result="$(jq -r -n --arg absence "$ABSENCE_RE" --arg logging "$LOGGING_RE" --slurpfile plan "$plan" --slurpfile report "$report" '
    def nonempty: type == "string" and length >= 1 and (test("[\\r\\n]") | not);
    def head: type == "string" and test("^[0-9a-f]{40}$");
    def round: nonempty;
    def plan_row:
      type == "object"
      and (keys == ["channel", "id", "input", "scenario"])
      and (.id | type == "string" and test("^[a-z][a-z0-9-]*$"))
      and (.scenario | nonempty)
      and (.input | nonempty)
      and (.channel | IN("browser", "http"));
    def report_row:
      type == "object"
      and (keys == ["channel", "exception", "id", "input", "observation", "scenario", "verdict"])
      and (.id | type == "string" and test("^[a-z][a-z0-9-]*$"))
      and (.scenario | nonempty)
      and (.input | nonempty)
      and (.channel | IN("browser", "http"))
      and (.verdict | IN("Passed", "Failed", "Partial", "Not verified", "Blocked"))
      and (.observation | nonempty)
      and (if .verdict == "Not verified" then (.exception | type == "object") else .exception == null end)
      and (.exception == null or (
        (.exception | type == "object")
        and (.exception | keys == ["evidence", "reason", "scope", "unavailable_prerequisite"])
        and (.exception.scope == "local")
        and (.exception.reason | nonempty)
        and (.exception.unavailable_prerequisite | nonempty)
        and (.exception.evidence | type == "string" and (test("[\\r\\n]") | not))
      ));
    def plan_document:
      type == "object"
      and (keys == ["head", "round", "scenarios"])
      and (.head | head)
      and (.round | round)
      and (.scenarios | type == "array" and length >= 1 and all(.[]; plan_row))
      and ([.scenarios[].id] | length == (unique | length));
    def report_document:
      type == "object"
      and (keys == ["head", "round", "scenarios"])
      and (.head | head)
      and (.round | round)
      and (.scenarios | type == "array" and all(.[]; report_row))
      and ([.scenarios[].id] | length == (unique | length));
    if ($plan | length) != 1 or ($report | length) != 1 then
      "round scenario plan or report is unreadable"
    elif ($plan[0] | plan_document | not) or ($report[0] | report_document | not) then
      "round scenario data is malformed"
    elif $plan[0].head != $report[0].head or $plan[0].round != $report[0].round then
      "reported scenario head or round does not match the round plan"
    elif ([
      $report[0].scenarios[] as $row
      | $plan[0].scenarios[] | select(.id == $row.id) | {id, scenario, channel, input}
    ] | length) != ($report[0].scenarios | length) then
      "reported scenarios contain an unknown id"
    elif [$report[0].scenarios[] | {id, scenario, channel, input}]
      != [$plan[0].scenarios[] | select(.id as $id | ($report[0].scenarios | map(.id) | index($id)))] then
      "reported scenarios are reordered or do not exactly match the round plan"
    elif any($report[0].scenarios[];
      .verdict == "Not verified"
      and (.channel != "browser"
        or .exception == null
        or ([.observation, .exception.reason, .exception.unavailable_prerequisite] | join(" ")
          | test("automated tests|same code path|not done in this walkthrough|another input channel|missing sign-in|missing test data|missing local table"; "i")))) then
      "Not verified needs a verified local limitation, never automated coverage, another channel, or preparable local data"
    elif any($report[0].scenarios[];
      .verdict == "Not verified"
      and ([.exception.reason, .exception.unavailable_prerequisite] | join(" ")
        | test($absence; "i"))) then
      "a missing UI path or control is a finding or an unfinished walkthrough, never a local limitation"
    elif any($report[0].scenarios[];
      .verdict == "Not verified"
      and ([.exception.reason, .exception.unavailable_prerequisite] | join(" ")
        | test($logging; "i"))) then
      "logging that no local or test environment shows is left out of the scenario, never a local limitation"
    elif any($report[0].scenarios[]; .verdict == "Not verified" and (.exception.evidence | nonempty | not)) then
      "Not verified needs evidence: the command that shows the local prerequisite unavailable and its result"
    elif any($report[0].scenarios[]; .verdict != "Not verified" and .exception != null) then
      "only Not verified may carry a local limitation"
    else
      [$plan[0].scenarios[] | .id as $id
        | ($report[0].scenarios | map(select(.id == $id)) | first) as $row
        | select($row == null or $row.verdict == "Blocked") | $id] as $pending
      | if ($pending | length) > 0 then
          "status=recovery-required\npending_ids=\($pending | join(","))\nreason=planned scenarios are missing or Blocked"
        else "status=verified\nscenarios=\($plan[0].scenarios | length)" end
    end
  ')" || {
    printf '%s\n' 'status=blocked' 'reason=round scenario data is malformed' >&2
    return 1
  }

  if [[ "$result" == $'status=verified\nscenarios='* ]]; then
    printf '%s\n' "$result"
    return 0
  fi

  if [[ "$result" == $'status=recovery-required\npending_ids='* ]]; then
    printf '%s\n' "$result" >&2
    return 1
  fi

  printf 'status=blocked\nreason=%s\n' "$result" >&2
  return 1
}

# A delayed publisher must bind an otherwise internally consistent accepted pair to
# the exact commit it is about to publish.  Keeping this check here gives every
# publisher the same fail-closed verdict rather than each one re-reading JSON.
verify_scenarios_at_head() {
  local head="$1" plan="$2" report="$3" accepted verified
  [[ "$head" =~ ^[0-9a-f]{40}$ ]] || {
    printf '%s\n' 'status=blocked' 'reason=publication head is missing or invalid' >&2
    return 1
  }
  verified="$(verify_scenarios "$plan" "$report")" || return 1
  accepted="$(jq -nr --slurpfile plan "$plan" --slurpfile report "$report" '
    if ($plan | length) == 1 and ($report | length) == 1
       and $plan[0].head == $report[0].head then $plan[0].head else empty end
  ' 2>/dev/null || true)"
  if [[ "$accepted" != "$head" ]]; then
    printf '%s\n' 'status=blocked' 'reason=accepted scenario head does not match the publication head' >&2
    return 1
  fi
  printf '%s\n' "$verified"
}

verify_rendered_scenarios() {
  local report="$1" record="$2" result
  if [[ ! -r "$report" || ! -r "$record" ]]; then
    printf '%s\n' 'status=blocked' 'reason=accepted scenario report or review record is unreadable' >&2
    return 1
  fi

  result="$(jq -r -n --rawfile report "$report" --rawfile record "$record" '
    def nonempty: type == "string" and length >= 1 and (test("[\\r\\n]") | not);
    def exception:
      type == "object" and (keys == ["evidence", "reason", "scope", "unavailable_prerequisite"])
      and .scope == "local" and (.reason | nonempty) and (.unavailable_prerequisite | nonempty)
      and (.evidence | nonempty);
    def report_row:
      type == "object" and (keys == ["channel", "exception", "id", "input", "observation", "scenario", "verdict"])
      and (.scenario | nonempty) and (.observation | nonempty)
      and (.verdict | IN("Passed", "Failed", "Partial", "Not verified"))
      and (if .verdict == "Not verified" then (.exception | exception) else .exception == null end);
    def trim: gsub("^[[:space:]]+|[[:space:]]+$"; "");
    def cells: split("|")[1:-1] | map(trim | gsub("&#124;"; "|"));
    def visible_observation:
      if .verdict == "Not verified" then
        .observation + " Local limitation: " + .exception.reason + ". Unavailable prerequisite: " + .exception.unavailable_prerequisite + "."
      else .observation end;
    if (($report | fromjson?) | type) != "object" then "accepted scenario report is malformed"
    elif (($report | fromjson) | keys != ["head", "round", "scenarios"] or (.scenarios | type) != "array" or any(.scenarios[]; report_row | not)) then "accepted scenario report is malformed"
    elif ($record | capture("(?ms)^## Interactive testing[[:space:]]*\n(?<table>.*?)(?:^## |\\z)")? | .table) == null then "review record has no Interactive testing table"
    else
      ($record | capture("(?ms)^## Interactive testing[[:space:]]*\n(?<table>.*?)(?:^## |\\z)").table
        | split("\n") | map(select(test("^\\|"))) | map(cells)) as $table
      | if ($table | length) < 2 or $table[0] != ["Scenario", "Viewport", "Verdict", "Observation"] then "review record Interactive testing table is malformed"
        elif [$table[2:][] | select(length != 4)] | length > 0 then "review record Interactive testing table is malformed"
        elif [$table[2:][] | [.[0], .[2], .[3]]]
          != [($report | fromjson).scenarios[] | [.scenario, .verdict, visible_observation]] then
          "review record Interactive testing rows do not match the accepted scenario report"
        else "status=rendered\nscenarios=\(($report | fromjson).scenarios | length)" end
    end
  ')" || {
    printf '%s\n' 'status=blocked' 'reason=accepted scenario report or review record is malformed' >&2
    return 1
  }
  if [[ "$result" == $'status=rendered\nscenarios='* ]]; then
    printf '%s\n' "$result"
    return 0
  fi
  printf 'status=blocked\nreason=%s\n' "$result" >&2
  return 1
}

# Decide whether a named check can prove coverage. A nominal workflow SHA is
# insufficient: the caller verifies the exact job's actual checked-out commit.
coverage_ci() {
  local manifest="$1" pr="$2" pinned="$3" checkout="$4"
  jq -cn --slurpfile manifest "$manifest" --slurpfile pull "$pr" --arg head "$pinned" --arg checkout "$checkout" '
    def result($decision; $reason): {decision: $decision, reason: $reason};
    ($manifest[0].coverage | if type == "object" then .["ci-check"] else null end) as $name
    | $pull[0] as $pr
    | if ($name | type) != "string" or ($name | test("[^[:space:]]") | not) then result("local"; "no configured coverage check")
      elif ($head | test("^[0-9a-f]{40}$") | not) or $pr.kind != "pr" or $pr.headRefOid != $head
        then result("local"; "pull request head is unverified")
      elif ($pr.files | type) != "array" or ($pr.files | length) != $pr.changedFiles
        then result("local"; "pull request file inventory is incomplete")
      elif any($pr.files[]; .path | type != "string" or test("^\\.github/(workflows|actions)/"))
        then result("local"; "pull request changes CI definitions")
      else
        [($pr.statusCheckRollup // [])[] | select(.context == $name)] as $checks
        | if ($checks | length) != 1 then result("local"; "named coverage check is missing or ambiguous")
          elif ($checks[0].state | IN("SUCCESS", "FAILURE", "ERROR") | not)
            then result("local"; "named coverage check has no completed verdict")
          else
            ($pr.repo.nameWithOwner // "") as $repo
            | ("https://github.com/" + $repo + "/actions/runs/") as $prefix
            | $checks[0] as $check
            | if ($repo | test("^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$") | not)
                 or ($check.targetUrl | type) != "string"
                 or ($check.targetUrl | startswith($prefix) | not)
                 or ($check.targetUrl | ltrimstr($prefix) | test("^[0-9]+(/job/[0-9]+)?$") | not)
                then result("local"; "coverage check has no verified GitHub Actions job")
              elif $checkout == ""
                then result("verify"; "read the actual checkout from this job") + {check: $name, url: $check.targetUrl}
              elif $checkout != $head
                then result("local"; "coverage check ran on a different revision")
              elif $check.state == "SUCCESS"
                then result("ci"; "configured coverage check passed on the exact head") + {check: $name, url: $check.targetUrl, head: $head}
              else
                result("failed"; "configured coverage check failed on the exact head") + {check: $name, url: $check.targetUrl, head: $head}
              end
          end
      end'
}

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
if [[ $# == 5 && "$1" == --coverage-ci ]]; then shift; coverage_ci "$@"; exit 0; fi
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
