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
