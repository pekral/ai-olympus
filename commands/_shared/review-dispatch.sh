#!/usr/bin/env bash
# Select the optional Parallel CR views and emit the exact view names for the publication barrier.
set -euo pipefail

usage() {
  printf '%s\n' 'Usage: review-dispatch.sh --files <path|-> [--interactive-testing-off]' >&2
}

DB_RE='(^|/)(database|migrations|models|repositories|modelmanagers)/|(^|/)config/(database|cache)\.php$|\.sql$'
UI_RE='(^|/)(resources/|public/|routes/|app/(http|livewire|filament|console|jobs|notifications)/)'
SAFE_RE='(^|/)(agents|commands|rules|skills|codex|docs|tests|\.github|assets)/|(^|/)(readme|changelog|license|contributing|code_of_conduct)(\.[a-z0-9]+)?$|(^|/)(composer|package)(\.lock|\.json)$|(^|/)phpunit\.xml$|(^|/)(pint|rector)\.php$'
SAFE_NON_DB_RE="$SAFE_RE|(^|/)(resources/|public/)"
SAFE_NON_UI_RE="$SAFE_RE|$DB_RE"

emit() {
  local casey="$1" casey_reason="$2" raphael="$3" raphael_reason="$4"
  local views='bebop rocksteady baxter splinter'
  if [[ "$interactive_off" == true ]]; then
    raphael=skip
    raphael_reason='interactive testing switched off for this project'
  fi
  if [[ "$casey" == run ]]; then views+=' casey'; fi
  if [[ "$raphael" == run ]]; then views+=' raphael'; fi
  printf 'casey=%s\ncasey-reason=%s\nraphael=%s\nraphael-reason=%s\nround-views=%s\n' \
    "$casey" "$casey_reason" "$raphael" "$raphael_reason" "$views"
}

self_test() (
  local fixture script output mandatory='bebop rocksteady baxter splinter'
  fixture="$(mktemp -d)"
  trap 'rm -rf -- "$fixture"' EXIT
  script="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/review-dispatch.sh"
  assert_row() { grep -Fxq -- "$1=$2" <<<"$output" || { printf 'FAIL %s expected %s\n' "$1" "$2" >&2; return 1; }; }
  assert_views() {
    assert_row casey "$1"
    assert_row raphael "$2"
    assert_row round-views "$3"
  }
  output="$(printf '%s\n' commands/_shared/krang-workflow.inc | bash "$script" --files -)"
  assert_views skip skip "$mandatory"
  assert_row casey-reason 'no database path in complete known-non-database file list'
  assert_row raphael-reason 'no user-visible path in complete known-non-UI file list'
  printf '%s\n' 'ok    known non-product change omits both optional reviewers and records both reasons'
  output="$(printf '%s\n' database/migrations/2026_01_01_create_items.php | bash "$script" --files -)"
  assert_views run skip "$mandatory casey"
  output="$(printf '%s\n' resources/views/items/index.blade.php | bash "$script" --files -)"
  assert_views skip run "$mandatory raphael"
  printf '%s\n' 'ok    database and user-visible changes select their respective reviewers'
  output="$(printf '%s\n' src/NewArea.php | bash "$script" --files -)"
  assert_views run run "$mandatory casey raphael"
  output="$(bash "$script" --files - </dev/null)"
  assert_views run run "$mandatory casey raphael"
  output="$(bash "$script" --files "$fixture/missing")"
  assert_views run run "$mandatory casey raphael"
  output="$(printf '\n' | bash "$script" --files -)"
  assert_views run run "$mandatory casey raphael"
  output="$(printf '%s\n' src/NewArea.php | bash "$script" --files - --interactive-testing-off)"
  assert_views run skip "$mandatory casey"
  assert_row raphael-reason 'interactive testing switched off for this project'
  printf '%s\n' 'ok    unknown and incomplete inputs select both reviewers unless interactive testing is off'
)

if [[ $# == 1 && "$1" == --self-test ]]; then self_test; exit 0; fi

interactive_off=false
if [[ "$#" -eq 3 && "$3" == '--interactive-testing-off' ]]; then interactive_off=true
elif [[ "$#" -ne 2 ]]; then usage; exit 1; fi
[[ "$1" == '--files' ]] || { usage; exit 1; }
list="$2"
[[ "$list" == '-' ]] && list=/dev/stdin
[[ -r "$list" ]] || { emit run 'fail-open — changed-file list is unreadable' run 'fail-open — changed-file list is unreadable'; exit 0; }

casey=skip; casey_reason='no database path in complete known-non-database file list'
raphael=skip; raphael_reason='no user-visible path in complete known-non-UI file list'
count=0
shopt -s nocasematch
while IFS= read -r path || [[ -n "$path" ]]; do
  [[ -n "$path" && "$path" != *$'\r'* ]] || { emit run 'fail-open — changed-file list is malformed' run 'fail-open — changed-file list is malformed'; exit 0; }
  count=$((count + 1))
  if [[ "$path" =~ $DB_RE ]]; then casey=run; casey_reason="database-relevant path: $path"
  elif [[ ! "$path" =~ $SAFE_NON_DB_RE ]]; then casey=run; casey_reason="fail-open — unclassified path: $path"; fi
  if [[ "$path" =~ $UI_RE ]]; then raphael=run; raphael_reason="user-visible path: $path"
  elif [[ ! "$path" =~ $SAFE_NON_UI_RE ]]; then raphael=run; raphael_reason="fail-open — unclassified path: $path"; fi
done <"$list"
[[ "$count" -gt 0 ]] || { emit run 'fail-open — changed-file list is empty' run 'fail-open — changed-file list is empty'; exit 0; }
emit "$casey" "$casey_reason" "$raphael" "$raphael_reason"
