#!/usr/bin/env bash
# run-shell-self-tests.sh — run every shell script's --self-test and print one aligned line per job.
#
# Why this exists
#   Each script prints its own self-test output in its own format: different
#   column widths, different PASS lines, and temporary paths. Read in a row,
#   the output is hard to scan. This runner captures each job's output and
#   prints one row per job with its status, check count, and duration.
#   The full output is printed, indented, only for a job that failed.
#   Every self-test builds its fixtures in its own mktemp directory, so the
#   jobs run in parallel, one per CPU, and the rows keep the input order.
#
# Jobs
#   A script is one job. A script that splits its self-test into independent parts
#   answers `--self-test-parts` with one part name per line, and each part is its own
#   job (`<script> --self-test <part>`), so a long self-test no longer sets the wait.
#   A part holds the checks of one slice and no other part repeats them, so the parts
#   of a script together run every check exactly once.
#
# Order and shards
#   scripts/shell-self-test-durations.txt records one `<seconds> <script> [<part>]`
#   line per job. The runner starts the longest job first. A shard is a set of jobs that
#   a greedy longest-processing-time pass picks: each job, longest first, goes to the
#   shard with the least recorded time so far, and a tie goes to the lower shard. The
#   pass depends only on the job list and the durations file, so every shard computes
#   the same split and the n shards together run every job exactly once. A job that the
#   file does not list counts for 5 seconds. Refresh the file with SHELL_SELF_TESTS_RECORD.
#
# Usage
#   run-shell-self-tests.sh <script.sh>...
#   SHELL_SELF_TESTS_SHARD=<k>/<n> run-shell-self-tests.sh <script.sh>...
#   SHELL_SELF_TESTS_RECORD=<file> run-shell-self-tests.sh <script.sh>...
#
#   SHELL_SELF_TESTS_SHARD runs only shard <k> of <n>. Unset or empty, the runner runs
#   every job. SHELL_SELF_TESTS_RECORD writes the measured `<seconds> <script> [<part>]`
#   lines of this run to <file>. SHELL_SELF_TESTS_DURATIONS names another durations file.
#
# Exit codes
#   0  every job passed
#   1  at least one job failed, no script was given, the shard value is invalid,
#      the shard holds no job, or a script lists its parts in a way the runner cannot read

set -uo pipefail

if [[ $# -eq 0 ]]; then
  echo 'usage: run-shell-self-tests.sh <script.sh>...' >&2
  exit 1
fi

durations="${SHELL_SELF_TESTS_DURATIONS:-$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/shell-self-test-durations.txt}"
results="$(mktemp -d)"
trap 'rm -rf "$results"' EXIT

# The job list: "<index>\t<script>\t<part>" per job, in input order, with "-" for a script that has no parts.
index=0
for script in "$@"; do
  parts=-
  # A script that lists its parts says so in its own text; every other script is one job.
  if grep -q -e '--self-test-parts' "$script" 2>/dev/null; then
    parts="$(bash "$script" --self-test-parts 2>/dev/null)" || parts=''
    if [[ -z "$parts" ]] || grep -q -v -e '^[a-z0-9][a-z0-9-]*$' <<<"$parts"; then
      echo "run-shell-self-tests.sh: $script lists no readable self-test parts" >&2
      exit 1
    fi
  fi
  while IFS= read -r part; do
    printf '%s\t%s\t%s\n' "$index" "$script" "$part"
    index=$((index + 1))
  done <<<"$parts"
done >"$results/jobs"
job_count=$index

# Weigh each job by its recorded seconds, then give each job, longest first, to the least loaded shard.
shard="${SHELL_SELF_TESTS_SHARD:-}"
shard_index=0
shard_count=1
if [[ -n "$shard" ]]; then
  if [[ ! "$shard" =~ ^([1-9][0-9]*)/([1-9][0-9]*)$ ]] || ((BASH_REMATCH[1] > BASH_REMATCH[2])); then
    echo "run-shell-self-tests.sh: SHELL_SELF_TESTS_SHARD must be <k>/<n> with 1 <= k <= n, got '$shard'" >&2
    exit 1
  fi
  shard_index=$((BASH_REMATCH[1] - 1))
  shard_count=${BASH_REMATCH[2]}
fi

# Output: "<index>\t<script>\t<part>\t<shard>" per job, longest recorded job first.
awk -F'\t' -v durations="$durations" '
  BEGIN {
    while ((getline line < durations) > 0) {
      split(line, field, " ")
      if (field[1] ~ /^[0-9]+$/) seconds[field[2] "\t" (field[3] == "" ? "-" : field[3])] = field[1]
    }
  }
  { key = $2 "\t" $3; print ((key in seconds) ? seconds[key] : 5) "\t" $0 }
' "$results/jobs" | sort -t "$(printf '\t')" -k1,1nr -k2,2n | awk -F'\t' -v shards="$shard_count" '
  BEGIN { for (s = 0; s < shards; s++) load[s] = 0 }
  {
    pick = 0
    for (s = 1; s < shards; s++) if (load[s] < load[pick]) pick = s
    load[pick] += $1
    print $2 "\t" $3 "\t" $4 "\t" pick
  }
' >"$results/plan"

# This shard's jobs, longest first; the rows below keep the input order.
awk -F'\t' -v mine="$shard_index" '$4 == mine' "$results/plan" >"$results/mine"
selected="$(wc -l <"$results/mine" | tr -d ' ')"
if [[ "$selected" -eq 0 ]]; then
  echo "run-shell-self-tests.sh: shard $shard holds no job of the $job_count given" >&2
  exit 1
fi
[[ -z "$shard" ]] || printf '  shard %s: %s of %s jobs\n\n' "$shard" "$selected" "$job_count"

label_of() { [[ "$2" == - ]] && printf '%s' "$1" || printf '%s %s' "$1" "$2"; }

width=0
while IFS=$'\t' read -r _ script part _; do
  label="$(label_of "$script" "$part")"
  [[ ${#label} -gt $width ]] && width=${#label}
done <"$results/mine"

jobs="$(getconf _NPROCESSORS_ONLN 2>/dev/null || echo 4)"
start_all=$SECONDS

# Each job writes <index>.log and <index>.rc ("<exit code> <seconds>").
# The job body is single-quoted on purpose: it expands inside each job, not here.
# shellcheck disable=SC2016
tr '\t\n' '\0\0' <"$results/mine" | xargs -0 -n 4 -P "$jobs" bash -c '
  results="$1"; index="$2"; script="$3"; part="$4"
  [[ "$part" == - ]] && part=""
  start=$SECONDS
  bash "$script" --self-test ${part:+"$part"} >"$results/$index.log" 2>&1
  echo "$? $((SECONDS - start))" >"$results/$index.rc"
' _ "$results"
xargs_rc=$?

failed=0
checks_total=0
[[ -z "${SHELL_SELF_TESTS_RECORD:-}" ]] || : >"$SHELL_SELF_TESTS_RECORD"

while IFS=$'\t' read -r index script part _; do
  log="$results/$index.log"
  label="$(label_of "$script" "$part")"
  # A job killed before it wrote its .rc file (a signal, the OOM killer) counts as failed.
  rc='not run'
  elapsed='-'
  [[ -f "$results/$index.rc" ]] && read -r rc elapsed <"$results/$index.rc"

  # A script reports its checks either as one "ok    <label>" line each
  # or as a "(N checks)" summary.
  checks="$(grep -c '^ok ' "$log" 2>/dev/null)"
  if [[ "$checks" -eq 0 ]]; then
    checks="$(sed -n 's/.*(\([0-9][0-9]*\) checks).*/\1/p' "$log" 2>/dev/null | tail -n 1)"
  fi
  if [[ -n "$checks" && "$checks" -gt 0 ]]; then
    checks_total=$((checks_total + checks))
    checks_label="${checks} checks"
  else
    checks_label='-'
  fi

  if [[ "$rc" == 0 ]]; then
    printf '  ✅ PASS  %-*s  %10s  %4ss\n' "$width" "$label" "$checks_label" "$elapsed"
    [[ -z "${SHELL_SELF_TESTS_RECORD:-}" ]] || printf '%s %s%s\n' "$elapsed" "$script" "$([[ "$part" == - ]] || printf ' %s' "$part")" >>"$SHELL_SELF_TESTS_RECORD"
  else
    failed=$((failed + 1))
    printf '  ❌ FAIL  %-*s  %10s  %4ss  exit %s\n' "$width" "$label" "$checks_label" "$elapsed" "$rc"
    [[ -f "$log" ]] && sed 's/^/         │ /' "$log"
  fi
done < <(sort -t "$(printf '\t')" -k1,1n "$results/mine")

printf '\n  %s jobs, %s passed, %s failed, %s checks, %ss\n' \
  "$selected" "$((selected - failed))" "$failed" "$checks_total" "$((SECONDS - start_all))"

if [[ $xargs_rc -ne 0 ]]; then
  echo "run-shell-self-tests.sh: xargs exited $xargs_rc, so a job did not finish" >&2
fi

[[ $failed -eq 0 && $xargs_rc -eq 0 ]]
