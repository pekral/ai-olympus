#!/usr/bin/env bash
# Select the inline database lens and optional runtime acceptance for a single-reviewer round.
set -euo pipefail

usage() {
  printf '%s\n' 'Usage: review-dispatch.sh --files <path|-> [--interactive-testing-off]' >&2
  printf '%s\n' '       review-dispatch.sh --verify-heads <pinned> <live> <reviewed> <run|skip> <tested>' >&2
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

verify_heads() {
  local pinned="$1" live="$2" reviewed="$3" qa_mode="$4" tested="$5" reason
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
    printf 'verified-head=%s\n' "$pinned"
    return 0
  fi
  printf 'blocked=%s\n' "$reason" >&2
  return 1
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

  local head=1111111111111111111111111111111111111111 stale=2222222222222222222222222222222222222222
  output="$(bash "$script" --verify-heads "$head" "$head" "$head" run "$head")"
  [[ "$output" == "verified-head=$head" ]]
  output="$(bash "$script" --verify-heads "$head" "$head" "$head" skip '')"
  [[ "$output" == "verified-head=$head" ]]
  assert_stale() {
    local reason="$1"
    shift
    if output="$(bash "$script" --verify-heads "$head" "$@" 2>&1)"; then return 1; fi
    [[ "$output" == "blocked=$reason" ]]
  }
  assert_stale 'pull request head changed or unreadable' "$stale" "$head" run "$head"
  assert_stale 'Leonardo result missing or stale' "$head" "$stale" run "$head"
  assert_stale 'Raphael result missing or stale' "$head" "$head" run "$stale"
  assert_stale 'Raphael result missing or stale' "$head" "$head" run ''
  assert_stale 'invalid Raphael selection or unexpected result' "$head" "$head" skip "$head"
  assert_stale 'invalid Raphael selection or unexpected result' "$head" "$head" off ''
  if output="$(bash "$script" --verify-heads '' '' '' run '' 2>&1)"; then return 1; fi
  [[ "$output" == 'blocked=pinned head missing or invalid' ]]
  printf '%s\n' 'ok    selected review evidence must match the pinned and live heads'
)

if [[ $# == 1 && "$1" == --self-test ]]; then self_test; exit 0; fi
if [[ $# == 6 && "$1" == --verify-heads ]]; then shift; verify_heads "$@"; exit 0; fi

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
