#!/usr/bin/env bash
# gate-lock.sh — read and repair the heavy-command locks of the machine.
#
# Why this exists
#   The heavy commands of the account (the gate, a dependency install, a full test suite, and the
#   targeted checks of run-validation.sh and run-fast-checks.sh) take one lock per resource in the
#   machine directory (gate-record.sh `gate_machine_dir`), so a command waits only for a command that
#   uses the same resource:
#     ai-olympus-gate.lock               machine-wide: the lock of a command that declares no resource.
#                                        It excludes every other lock, as the single lock did before.
#     ai-olympus-checkout-<id>.lock      the `vendor/` of one checkout or worktree (resource checkout)
#     ai-olympus-services-<id>.lock      the test services of one project (resource test-services)
#     ai-olympus-cpu-<n>.lock            slot n of the CPU-only semaphore (resource cpu); the manifest
#                                        key `lock.cpu-slots` sets the slot count, default 2
#   A run that declares several resources takes their locks in this order: checkout, then
#   test-services, then a cpu slot. A waiter reclaims the lock of a dead holder by itself. A holder
#   that is alive and stuck (a hung test, a process that waits on input) keeps its lock until every
#   waiter times out. This script finds that holder and repairs the lock, and `krang` runs it
#   (commands/_shared/orchestration/stale-lock-repair.inc). Every lock has its own holder file,
#   heartbeat, state, and repair, and every document names the resource of the lock it is about.
#
# Usage
#   gate-lock.sh status
#   gate-lock.sh repair --audit <abs .audit path> [--role <role>]
#   gate-lock.sh heartbeat <holder pid> <lock dir>...     (internal: started by the lock holder)
#   gate-lock.sh --self-test
#
# The state of a lock (`status`, and the `state` field of `repair`)
#   free      there is no lock
#   held      a live holder that shows progress, or a holder that still waits for the other locks of its
#             set (its lock carries an `acquiring` marker and is never stuck)
#   dead      the holder PID is confirmed dead or was recycled (a waiter reclaims it as well), or the lock
#             has had no readable holder for more than a minute (only repair removes it)
#   stuck     the holder is alive, a wrapper of this package started it, and its heartbeat records
#             no progress for longer than AI_OLYMPUS_GATE_STUCK_AFTER seconds (default 1800)
#   unproven  a lock directory with no readable holder for less than a minute; it counts as live and
#             is never touched
#
# Heartbeat and progress
#   The holder runs `heartbeat` beside the command, every AI_OLYMPUS_GATE_HEARTBEAT_INTERVAL
#   seconds (default 30). A sample is the CPU the holder's process tree has used and the set of
#   processes in the tree. The `heartbeat` file in the lock directory names the last time the
#   sample changed, so a hung command stops refreshing it while the reporter itself stays alive.
#
# Repair — what it may stop
#   A dead holder: repair removes the lock and stops nothing.
#   A stuck holder: repair stops one process tree, and only after it proves all of these:
#     1. the holder file names a wrapper of this package (run-gate.sh, run-validation.sh,
#        run-fast-checks.sh, or test-integrity.sh);
#     2. the live process at the recorded PID runs that wrapper, by its command line;
#     3. its start time equals the recorded PROCESS_START (a recycled PID fails here);
#     4. two samples, AI_OLYMPUS_GATE_PROBE seconds apart (default 5), show no progress, and
#        neither differs from the last sample the heartbeat recorded.
#   The tree is the verified wrapper and its descendants, found by walking parent PIDs in one `ps`
#   listing that also gives each descendant's elapsed time, so each start time belongs to the PID
#   it was listed with. Repair sends SIGTERM, waits AI_OLYMPUS_GATE_REPAIR_GRACE seconds (default
#   10), then sends SIGKILL, and each signal goes only to a process whose start time still equals
#   the recorded one. The wrapper's own start is checked again after the listing, so the children
#   of a PID that another process took before the listing are not signalled, and a PID that
#   another process took after the listing is never signalled. It stops no other process.
#   A holder it cannot prove (an older holder file, another program at that PID) is left running
#   and reported as refused.
#   Repair needs an audit ledger (--audit, or AUDIT_TRAIL_FILE) that it can append to, and refuses
#   before it reads the lock when it cannot. It writes one line there through audit-trail.sh: an
#   `external-write` line for a lock it released, a `note` line for a refusal. The line names the
#   holder PID, its wrapper, and whether the holder ran for this repository or another project; it
#   never carries another project's path or command, because a PR body transcribes the ledger.
#
# Output (stdout): one JSON document. Its top-level fields describe one lock: the worst one (stuck, then
# dead, then held), the first when they tie, and the machine-wide lock when none exists. `locks` lists
# every lock, each with the same fields.
#   status:  {state, lock, resource, pid, project, command, wrapper, started, heartbeat_age_seconds,
#             stuck_after_seconds, wrapper_verified, locks}
#   repair:  {action, state, reason, lock, resource, pid, project, command, stopped, released, audit, locks}
#            repair acts on every lock that is dead or stuck; a live holder that shows progress is left alone.
#   resource is machine, checkout, test-services, or `cpu slot <n>`.
#   action is one of none (free), none-live (a live holder shows progress), released-dead,
#   stopped-and-released, refused (exit 3 or 4), release-failed (exit 4: the lock directory is still
#   there after the reclaim; the audit ledger gets a `note` line).
#   audit is none (no line was due), written, or not written (the append failed).
#
# Exit codes (for several locks, the worst result of any lock)
#   0   status: free, held, or unproven. repair: nothing to repair, or repaired.
#   1   usage error, or repair without an audit ledger it can append to; nothing was changed
#   2   a required tool is missing
#   3   repair refused: the stuck holder is not a wrapper this package started; nothing was stopped
#   4   repair could not stop every process of the tree, or could not remove the lock directory
#   5   repair released the lock, but its audit line was not written
#   10  status: the holder is dead
#   11  status: the holder is stuck
set -euo pipefail

PROG="${0##*/}"
# shellcheck source=gate-record.sh
. "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/gate-record.sh"

usage() {
  cat >&2 <<'EOF'
Usage: gate-lock.sh status
       gate-lock.sh repair --audit <abs .audit path> [--role <role>]
       gate-lock.sh --self-test

status prints the state of every lock of the machine. repair releases a lock whose holder is dead,
and stops the process tree of a stuck holder only when a wrapper of this package started it.
EOF
}

# Progress reporter of a lock holder. Writes `heartbeat` in each lock directory the holder holds, until the
# holder or the locks are gone. One reporter serves every lock of the holder, so the work of a second
# reporter never counts as progress of the command.
cmd_heartbeat() {
  local parent="${1:-}" interval sleeper='' last='' progress now sample dir tmp live
  shift || true
  [[ "$parent" =~ ^[0-9]{1,7}$ && $# -gt 0 ]] || return 1
  for dir in "$@"; do
    [[ "$dir" == /* ]] || return 1
  done
  interval="$(gate_heartbeat_interval)"
  trap 'kill "$sleeper" 2>/dev/null; exit 0' TERM
  progress="$(date +%s)"
  while gate_pid_running "$parent"; do
    live=0
    sample="$(gate_progress_sample "$parent" "$$")"
    now="$(date +%s)"
    if [[ "$sample" != "$last" ]]; then
      last="$sample"
      progress="$now"
    fi
    for dir in "$@"; do
      [[ "$(gate_file_field "$dir/holder" PID)" == "$parent" ]] || continue
      live=1
      tmp="$dir/.heartbeat.$$"
      if printf 'HEARTBEAT_EPOCH=%s\nSAMPLED_EPOCH=%s\nPROGRESS_CPU=%s\nPROGRESS_SIG=%s\nHEARTBEAT_PID=%s\n' \
        "$progress" "$now" "${sample%% *}" "${sample##* }" "$$" >"$tmp" 2>/dev/null; then
        mv -f -- "$tmp" "$dir/heartbeat" 2>/dev/null || rm -f -- "$tmp"
      fi
    done
    [[ "$live" -eq 1 ]] || return 0
    sleep "$interval" &
    sleeper=$!
    wait "$sleeper" || true
  done
}

# The holder is a process a wrapper of this package started: the holder file names the wrapper,
# the live process at the recorded PID runs it, and the process start equals the recorded one.
gate_holder_verified() {
  local dir="${1:-$GATE_LOCK}" pid wrapper recorded command actual first second
  pid="$(gate_file_field "$dir/holder" PID)"
  wrapper="$(gate_file_field "$dir/holder" WRAPPER)"
  recorded="$(gate_file_field "$dir/holder" PROCESS_START)"
  [[ "$pid" =~ ^[0-9]{1,7}$ && "$recorded" =~ ^[0-9]{9,12}$ ]] || return 1
  [[ "$wrapper" == run-gate.sh || "$wrapper" == run-validation.sh || "$wrapper" == run-fast-checks.sh || "$wrapper" == test-integrity.sh ]] || return 1
  command="$(ps -o command= -p "$pid" 2>/dev/null || true)"
  # The wrapper is the script the interpreter runs (`bash <path>/run-gate.sh ...`) or the program
  # itself: its name is the first or second word, never a substring of another word.
  read -r first second _ <<<"$command"
  [[ "${first##*/}" == "$wrapper" || "${second##*/}" == "$wrapper" ]] || return 1
  actual="$(gate_process_start "$pid")" || return 1
  gate_same_start "$actual" "$recorded"
}

# One lock as a compact JSON document: its state, its resource, and the holder fields.
status_doc() {
  local state="$1" dir="$2" verified=false age
  if [[ "$state" == stuck || "$state" == held ]] && gate_holder_verified "$dir"; then
    verified=true
  fi
  age="$(gate_heartbeat_age "$dir" 2>/dev/null || true)"
  jq -nc --arg state "$state" --arg lock "$dir" --arg resource "$(gate_lock_resource "$dir")" \
    --arg pid "$(gate_file_field "$dir/holder" PID)" \
    --arg project "$(gate_file_field "$dir/holder" PROJECT)" --arg command "$(gate_file_field "$dir/holder" COMMAND)" \
    --arg wrapper "$(gate_file_field "$dir/holder" WRAPPER)" --arg started "$(gate_file_field "$dir/holder" STARTED)" \
    --arg age "$age" --argjson limit "$(gate_stuck_after)" --argjson verified "$verified" \
    '{state: $state, lock: $lock, resource: $resource, pid: $pid, project: $project, command: $command,
      wrapper: $wrapper, started: $started, heartbeat_age_seconds: ($age | tonumber? // null),
      stuck_after_seconds: $limit, wrapper_verified: $verified}'
}

# The rank that picks the lock a combined document reports at its top level.
status_rank() {
  case "$1" in
  stuck) printf 3 ;;
  dead) printf 2 ;;
  held | unproven) printf 1 ;;
  *) printf 0 ;;
  esac
}

cmd_status() {
  local dirs dir state doc top='' top_rank=-1 rank docs='[]' code=0
  dirs="$(gate_lock_dirs)" || { echo "$PROG: no usable machine lock directory" >&2; return 1; }
  while IFS= read -r dir; do
    [[ -n "$dir" ]] || continue
    state="$(gate_lock_state "$dir")"
    doc="$(status_doc "$state" "$dir")"
    docs="$(jq -c --argjson d "$doc" '. + [$d]' <<<"$docs")"
    rank="$(status_rank "$state")"
    if [[ "$rank" -gt "$top_rank" ]]; then
      top="$doc"
      top_rank="$rank"
    fi
    case "$state" in
    stuck) code=11 ;;
    dead) [[ "$code" -eq 11 ]] || code=10 ;;
    esac
  done <<<"$dirs"
  if [[ -z "$top" ]]; then
    GATE_LOCK="$(gate_lock_path)" || { echo "$PROG: no usable machine lock directory" >&2; return 1; }
    top="$(status_doc free "$GATE_LOCK")"
  fi
  jq -n --argjson top "$top" --argjson locks "$docs" '$top + {locks: $locks}'
  return "$code"
}

AUDIT_FILE=''
AUDIT_ROLE='krang'
AUDIT_RESULT='none'

# One audit line through the one owner of the line shape. A failed write is reported in the
# result document (audit "not written") and turns a successful repair into exit 5.
audit_line() {
  local class="$1" target="$2" result="$3"
  if "$GATE_LIB_DIR/audit-trail.sh" append --class "$class" --target "$target" --result "$result" \
    --role "$AUDIT_ROLE" --file "$AUDIT_FILE" >/dev/null 2>&1; then
    AUDIT_RESULT='written'
  else
    AUDIT_RESULT='not written'
  fi
}

# The ledger takes a line: the append lock is a directory beside it, and the file is either
# missing or a regular, writable file.
audit_ledger_writable() {
  local dir
  dir="$(dirname "$AUDIT_FILE")"
  [[ -d "$dir" && -w "$dir" ]] || return 1
  [[ ! -e "$AUDIT_FILE" && ! -L "$AUDIT_FILE" ]] && return 0
  [[ -f "$AUDIT_FILE" && ! -L "$AUDIT_FILE" && -w "$AUDIT_FILE" ]]
}

# The holder as the audit line names it: its wrapper when it is one of this package, and whether
# it ran for this repository or another project. Another project's path and command stay out of
# the ledger, which a public PR body transcribes.
holder_scope() {
  local wrapper="$1" project="$2" name='an unknown wrapper' where='another project'
  [[ "$wrapper" != run-gate.sh && "$wrapper" != run-validation.sh && "$wrapper" != run-fast-checks.sh && "$wrapper" != test-integrity.sh ]] || name="$wrapper"
  [[ -z "$project" || "$project" != "$(gate_project_path)" ]] || where='this repository'
  printf '%s, %s' "$name" "$where"
}

# One repair result, kept for the combined document. $GATE_LOCK is the lock the result is about.
REPAIR_DOC=''
REPAIR_CODE=0
NOUN='machine lock'

record_repair() {
  local action="$1" state="$2" reason="$3" code="$4" pid="$5" project="$6" command="$7" stopped="$8" released="$9"
  REPAIR_DOC="$(jq -nc --arg action "$action" --arg state "$state" --arg reason "$reason" --arg lock "$GATE_LOCK" \
    --arg resource "$(gate_lock_resource "$GATE_LOCK")" --arg pid "$pid" \
    --arg project "$project" --arg command "$command" --argjson stopped "$stopped" \
    --argjson released "$released" --arg audit "$AUDIT_RESULT" \
    '{action: $action, state: $state, reason: $reason, lock: $lock, resource: $resource, pid: $pid, project: $project,
      command: $command, stopped: $stopped, released: $released, audit: $audit}')"
  [[ "$code" -ne 0 || "$AUDIT_RESULT" != 'not written' ]] || code=5
  REPAIR_CODE="$code"
}

# True when every pid of the list is gone.
all_gone() {
  local pid
  for pid in "$@"; do
    ! gate_pid_running "$pid" || return 1
  done
}

# True when the live process at <pid> is the one whose start time <start> was recorded: a process
# that took the PID afterwards started later and fails here.
same_process() {
  local actual
  actual="$(gate_process_start "$1" 2>/dev/null || true)"
  [[ "$actual" =~ ^[0-9]+$ && "${2:-}" =~ ^[0-9]+$ ]] && gate_same_start "$actual" "$2"
}

# A tree member is `<pid>:<recorded start>`. It is alive when that process still runs.
tree_member_alive() {
  local pid="${1%%:*}"
  gate_pid_running "$pid" && same_process "$pid" "${1#*:}"
}

# True when at least one member of the tree is alive.
tree_alive() {
  local entry
  for entry in "$@"; do
    ! tree_member_alive "$entry" || return 0
  done
  return 1
}

# Stop the process tree of the verified holder. $1 is the wrapper PID and $2 its recorded start.
# Each descendant's start comes from the same `ps` listing as its PID (gate_descendants). Both
# SIGTERM and SIGKILL go only to a process whose start still equals that start, and a PID that was
# reused after the listing counts as gone, and a wrapper PID that no longer holds the recorded
# start after the listing means its children are not the wrapper's: nothing is signalled and the
# result is `[]`. So a process the wrapper did not start is never signalled.
# Prints the pids it stopped as a JSON array; returns 1 when a process of the tree survived SIGKILL.
stop_holder_tree() {
  local root="$1" listing listed pid etime elapsed grace waited=0 entry survivors=0
  local -a tree=("$root:$2") sent=() gone=()
  listing="$(gate_descendants "$root")"
  listed="$(date +%s)"
  # A root that no longer holds the recorded start after the listing is not the wrapper, so the
  # listed children are not its own: nothing is signalled.
  if ! same_process "$root" "$2"; then
    printf '[]\n'
    return 0
  fi
  while read -r pid _ etime; do
    [[ "$pid" =~ ^[0-9]+$ ]] || continue
    elapsed="$(gate_etime_seconds "$etime")" || continue
    tree+=("$pid:$((listed - elapsed))")
  done <<<"$listing"

  for entry in "${tree[@]}"; do
    if tree_member_alive "$entry"; then
      sent+=("$entry")
      kill -TERM "${entry%%:*}" 2>/dev/null || true
    fi
  done
  grace="$(gate_seconds_setting AI_OLYMPUS_GATE_REPAIR_GRACE 10)"
  while tree_alive "${tree[@]}" && [[ "$waited" -lt "$grace" ]]; do
    sleep 1
    waited=$((waited + 1))
  done

  for entry in "${tree[@]}"; do
    if tree_member_alive "$entry"; then
      kill -KILL "${entry%%:*}" 2>/dev/null || true
    fi
  done
  sleep 1
  for entry in ${sent[@]+"${sent[@]}"}; do
    if tree_member_alive "$entry"; then
      survivors=$((survivors + 1))
    else
      gone+=("${entry%%:*}")
    fi
  done
  printf '%s\n' ${gone[@]+"${gone[@]}"} | jq -R 'select(length > 0) | tonumber' | jq -s -c .
  [[ "$survivors" -eq 0 ]]
}

# Remove the lock of the holder repair proved dead or stopped. Returns 1 when the lock is still
# there with that holder (a directory it could not remove), 0 when it is gone or another run took it.
release_lock() {
  local pid="$1" tries=0
  while [[ -d "$GATE_LOCK" && "$(gate_file_field "$GATE_LOCK/holder" PID)" == "$pid" && "$tries" -lt 3 ]]; do
    gate_lock_reclaim_stale headless || true
    tries=$((tries + 1))
    [[ ! -d "$GATE_LOCK" ]] || sleep 1
  done
  [[ ! -d "$GATE_LOCK" || "$(gate_file_field "$GATE_LOCK/holder" PID)" != "$pid" ]]
}

# The result when the lock is still there after the reclaim: a note in the ledger and a non-zero exit.
lock_not_released() {
  local pid="$1" wrapper="$2" project="$3" command="$4" stopped="$5"
  audit_line note "release of the $NOUN of holder pid ${pid:-unknown} failed ($(holder_scope "$wrapper" "$project"))" "the lock directory is still there after the reclaim; pids stopped: $stopped"
  record_repair release-failed "$(gate_lock_state "$GATE_LOCK")" 'the holder is gone or stopped, but the lock directory could not be removed; it is still there' 4 "$pid" "$project" "$command" "$stopped" false
}

# Repair the lock directory $1 and leave the result in REPAIR_DOC and REPAIR_CODE.
repair_one() {
  local state pid project command wrapper age probe recorded_cpu recorded_sig exclude s1 s2 stopped='[]'
  GATE_LOCK="$1"
  NOUN="$(gate_lock_noun "$GATE_LOCK")"
  AUDIT_RESULT='none'
  state="$(gate_lock_state "$GATE_LOCK")"
  pid="$(gate_file_field "$GATE_LOCK/holder" PID)"
  project="$(gate_file_field "$GATE_LOCK/holder" PROJECT)"
  command="$(gate_file_field "$GATE_LOCK/holder" COMMAND)"
  wrapper="$(gate_file_field "$GATE_LOCK/holder" WRAPPER)"

  case "$state" in
  free)
    record_repair none free "there is no $NOUN" 0 '' '' '' '[]' false
    return 0
    ;;
  held | unproven)
    record_repair none-live "$state" 'the holder is alive and the lock is not stale; nothing was changed' 0 "$pid" "$project" "$command" '[]' false
    return 0
    ;;
  dead)
    if ! release_lock "$pid"; then
      lock_not_released "$pid" "$wrapper" "$project" "$command" '[]'
      return 0
    fi
    audit_line external-write "release $NOUN of dead holder pid $pid ($(holder_scope "$wrapper" "$project"))" "removed the lock; the holder was confirmed dead"
    record_repair released-dead dead 'the holder is dead; the lock was removed and no process was stopped' 0 "$pid" "$project" "$command" '[]' true
    return 0
    ;;
  esac

  # stuck
  age="$(gate_heartbeat_age "$GATE_LOCK" 2>/dev/null || true)"
  if ! gate_holder_verified "$GATE_LOCK"; then
    audit_line note "refused to stop pid $pid, holder of the $NOUN ($(holder_scope "$wrapper" "$project"))" "the wrapper did not start it, so nothing was stopped"
    record_repair refused stuck 'the holder is not a process a wrapper of this package started (command line or start time differs); nothing was stopped' 3 "$pid" "$project" "$command" '[]' false
    return 0
  fi

  recorded_cpu="$(gate_file_field "$GATE_LOCK/heartbeat" PROGRESS_CPU)"
  recorded_sig="$(gate_file_field "$GATE_LOCK/heartbeat" PROGRESS_SIG)"
  exclude="$(gate_file_field "$GATE_LOCK/heartbeat" HEARTBEAT_PID)"
  [[ "$exclude" =~ ^[0-9]{1,7}$ ]] || exclude=0
  s1="$(gate_progress_sample "$pid" "$exclude")"
  if [[ -n "$recorded_cpu" && -n "$recorded_sig" && "$s1" != "$recorded_cpu $recorded_sig" ]]; then
    record_repair none-live held 'the holder made progress since its last heartbeat; nothing was changed' 0 "$pid" "$project" "$command" '[]' false
    return 0
  fi
  probe="$(gate_seconds_setting AI_OLYMPUS_GATE_PROBE 5)"
  sleep "$probe"
  s2="$(gate_progress_sample "$pid" "$exclude")"
  if [[ "$s1" != "$s2" ]]; then
    record_repair none-live held 'the holder made progress while repair probed it; nothing was changed' 0 "$pid" "$project" "$command" '[]' false
    return 0
  fi

  gate_holder_verified "$GATE_LOCK" || {
    record_repair none-live held 'the holder changed while repair probed it; nothing was changed' 0 "$pid" "$project" "$command" '[]' false
    return 0
  }
  if ! stopped="$(stop_holder_tree "$pid" "$(gate_file_field "$GATE_LOCK/holder" PROCESS_START)")"; then
    audit_line note "stop of stuck holder pid $pid of the $NOUN failed ($(holder_scope "$wrapper" "$project"))" "a process of the tree survived SIGKILL: $stopped stopped"
    record_repair refused stuck 'a process of the holder tree survived SIGKILL; the lock was kept' 4 "$pid" "$project" "$command" "$stopped" false
    return 0
  fi
  if ! release_lock "$pid"; then
    lock_not_released "$pid" "$wrapper" "$project" "$command" "$stopped"
    return 0
  fi
  audit_line external-write "stop process tree of stuck ${NOUN// /-} holder pid $pid ($(holder_scope "$wrapper" "$project"))" "stopped pids $stopped after ${age:-unknown}s without progress (limit $(gate_stuck_after)s) and released the lock"
  local effect='its process tree was stopped'
  [[ "$stopped" != '[]' ]] || effect='no process was stopped, because the holder was gone when its tree was listed'
  record_repair stopped-and-released stuck "the holder showed no progress for ${age:-unknown}s; $effect, and the lock was released" 0 "$pid" "$project" "$command" "$stopped" true
}

# The rank that picks the result a combined document reports at its top level: the worst exit first.
repair_rank() {
  case "$1" in
  4) printf 3 ;;
  3) printf 2 ;;
  5) printf 1 ;;
  *) printf 0 ;;
  esac
}

cmd_repair() {
  local dirs dir top='' top_code=0 top_rank=-1 rank docs='[]'
  while [[ $# -gt 0 ]]; do
    case "$1" in
    --audit) [[ $# -ge 2 ]] || { usage; return 1; }; AUDIT_FILE="$2"; shift 2 ;;
    --role) [[ $# -ge 2 ]] || { usage; return 1; }; AUDIT_ROLE="$2"; shift 2 ;;
    *) usage; return 1 ;;
    esac
  done
  AUDIT_FILE="${AUDIT_FILE:-${AUDIT_TRAIL_FILE:-}}"
  if [[ "$AUDIT_FILE" != /*.audit || ! -d "$(dirname "$AUDIT_FILE")" || ! "$AUDIT_ROLE" =~ ^[a-z][a-z0-9-]*$ ]]; then
    echo "$PROG: repair needs an audit ledger: --audit <abs .audit path> (or AUDIT_TRAIL_FILE) and a role" >&2
    return 1
  fi
  if ! audit_ledger_writable; then
    echo "$PROG: repair cannot append to the audit ledger; nothing was changed" >&2
    return 1
  fi

  dirs="$(gate_lock_dirs)" || { echo "$PROG: no usable machine lock directory" >&2; return 1; }
  [[ -n "$dirs" ]] || dirs="$(gate_lock_path)" || { echo "$PROG: no usable machine lock directory" >&2; return 1; }
  while IFS= read -r dir; do
    [[ -n "$dir" ]] || continue
    repair_one "$dir"
    docs="$(jq -c --argjson d "$REPAIR_DOC" '. + [$d]' <<<"$docs")"
    rank="$(repair_rank "$REPAIR_CODE")"
    if [[ "$rank" -gt "$top_rank" ]]; then
      top="$REPAIR_DOC"
      top_code="$REPAIR_CODE"
      top_rank="$rank"
    fi
  done <<<"$dirs"
  jq -n --argjson top "$top" --argjson locks "$docs" '$top + {locks: $locks}'
  return "$top_code"
}

SELF_TEST_TMP=""
# Reached only through `trap cleanup_self_test EXIT`; ShellCheck does not credit a trap as an
# invocation (SC2317, and SC2329 in 0.11), so both are suppressed.
# shellcheck disable=SC2317,SC2329
cleanup_self_test() {
  local pid
  for pid in ${SELF_TEST_PIDS[@]+"${SELF_TEST_PIDS[@]}"}; do
    { kill "$pid" && wait "$pid"; } 2>/dev/null || true
  done
  [[ -n "$SELF_TEST_TMP" ]] && rm -rf "$SELF_TEST_TMP"
  return 0
}

SELF_TEST_PIDS=()

self_test() {
  local failures=0 script
  script="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/run-gate.sh"
  SELF_TEST_TMP="$(mktemp -d)"
  trap cleanup_self_test EXIT
  local tmp="$SELF_TEST_TMP" self
  self="$GATE_LIB_DIR/gate-lock.sh"
  export GATE_SELFTEST_CALLS="$tmp/calls"
  export AI_OLYMPUS_LOCK_DIR="$tmp/machine"
  export AI_OLYMPUS_GATE_LOCK_TIMEOUT=2
  export AI_OLYMPUS_GATE_HEARTBEAT_INTERVAL=1
  export AI_OLYMPUS_GATE_STUCK_AFTER=4
  export AI_OLYMPUS_GATE_PROBE=1
  export AI_OLYMPUS_GATE_REPAIR_GRACE=3
  # The ledger of a caller never receives a line of the self-test, and the no-ledger case stays one.
  unset AI_OLYMPUS_LOCK_HELD_BY AUDIT_TRAIL_FILE AUDIT_TRAIL_ROLE
  local lock="$AI_OLYMPUS_LOCK_DIR/ai-olympus-gate.lock" audit="$tmp/run.audit"
  : >"$audit"

  check() {
    local label="$1" verdict="$2"
    if [[ "$verdict" == pass ]]; then
      printf 'ok    %s\n' "$label"
    else
      printf 'FAIL  %s\n' "$label" >&2
      failures=$((failures + 1))
    fi
  }

  # Run the status command: the JSON goes to OUT, the exit status is returned.
  OUT=''
  status_of() {
    local code=0
    OUT="$("$self" status 2>/dev/null)" || code=$?
    return "$code"
  }

  # Wait up to ten seconds until a file exists.
  wait_for_file() {
    local file="$1" tries=0
    while [[ ! -f "$file" && "$tries" -lt 50 ]]; do
      sleep 0.2
      tries=$((tries + 1))
    done
    [[ -f "$file" ]]
  }

  local manifest='{ "extra": { "ai-olympus": { "validation": { "executables": ["vendor/bin/gate-ok", "vendor/bin/gate-hang", "vendor/bin/gate-busy", "vendor/bin/gate-span"] } } } }'
  local project="$tmp/project" other="$tmp/other" code wrapper_pid; local -a tree_before=()
  gate_selftest_project "$project" "$manifest"
  gate_selftest_project "$other" "$manifest"

  # --- No lock ------------------------------------------------------------------
  code=0; status_of || code=$?
  check 'status reports no lock as free' "$([[ "$code" -eq 0 && "$(jq -r .state <<<"$OUT")" == free ]] && echo pass)"
  code=0; "$self" repair --audit "$audit" >/dev/null 2>&1 || code=$?
  check 'repair of a free lock changes nothing and exits 0' "$([[ "$code" -eq 0 && ! -s "$audit" ]] && echo pass)"

  # --- A holder that makes progress is held --------------------------------------
  ( cd "$project" && GATE_SELFTEST_SLEEP=9 exec "$script" --exclusive --command 'vendor/bin/gate-busy' >/dev/null 2>&1 ) &
  wrapper_pid=$!
  SELF_TEST_PIDS+=("$wrapper_pid")
  wait_for_file "$lock/heartbeat" || true
  code=0; status_of || code=$?
  check 'status names the holder: PID, project, command, start' \
    "$([[ "$code" -eq 0 && "$(jq -r .state <<<"$OUT")" == held && "$(jq -r .pid <<<"$OUT")" == "$wrapper_pid" && "$(jq -r .project <<<"$OUT")" == *project && "$(jq -r .command <<<"$OUT")" == *gate-busy* && "$(jq -r .started <<<"$OUT")" == 20* && "$(jq -r .wrapper_verified <<<"$OUT")" == true ]] && echo pass)"
  sleep 6
  code=0; status_of || code=$?
  check 'a holder that keeps using CPU stays held past the stuck limit' \
    "$([[ "$code" -eq 0 && "$(jq -r .state <<<"$OUT")" == held ]] && echo pass)"
  code=0; "$self" repair --audit "$audit" >/dev/null 2>&1 || code=$?
  check 'repair leaves a holder that makes progress running' \
    "$([[ "$code" -eq 0 ]] && kill -0 "$wrapper_pid" 2>/dev/null && [[ ! -s "$audit" ]] && echo pass)"
  wait "$wrapper_pid" || true
  check 'the lock and the heartbeat reporter are gone after a normal run' "$([[ ! -e "$lock" ]] && echo pass)"

  # --- A stuck holder: stale heartbeat, process alive ------------------------------
  ( cd "$project" && exec "$script" --exclusive --command 'vendor/bin/gate-hang' >/dev/null 2>&1 ) &
  wrapper_pid=$!
  SELF_TEST_PIDS+=("$wrapper_pid")
  wait_for_file "$lock/heartbeat" || true
  sleep 1
  read -r -a tree_before <<<"$(gate_descendants "$wrapper_pid" | awk '{ print $1 }' | tr '\n' ' ')"
  code=0; status_of || code=$?
  check 'a quiet holder is held until the stuck limit passes' \
    "$([[ "$code" -eq 0 && "$(jq -r .state <<<"$OUT")" == held ]] && echo pass)"
  sleep 5
  code=0; status_of || code=$?
  check 'a holder with a stale heartbeat is stuck and status exits 11' \
    "$([[ "$code" -eq 11 && "$(jq -r .state <<<"$OUT")" == stuck && "$(jq -r .wrapper_verified <<<"$OUT")" == true ]] && echo pass)"

  : >"$tmp/waiter.err"
  code=0; (cd "$other" && "$script" --exclusive --command 'vendor/bin/gate-ok' 2>"$tmp/waiter.err" >"$tmp/waiter.json") || code=$?
  check 'a run of another project waits, names the holder, and exits 6 without running' \
    "$([[ "$code" -eq 6 && "$(gate_selftest_calls gate-ok)" -eq 0 && "$(jq -r .reason "$tmp/waiter.json")" == *"PID $wrapper_pid, project "*"/project, command "*"vendor/bin/gate-hang"*"no progress"* && "$(cat "$tmp/waiter.err")" == *"waiting for the machine lock"*"PID $wrapper_pid"* ]] && echo pass)"

  code=0; "$self" repair >/dev/null 2>&1 || code=$?
  check 'repair without an audit ledger refuses and stops nothing' \
    "$([[ "$code" -eq 1 ]] && kill -0 "$wrapper_pid" 2>/dev/null && echo pass)"

  code=0; OUT="$("$self" repair --audit "$audit" --role krang 2>/dev/null)" || code=$?
  check 'repair stops the process tree of a stuck holder and releases the lock' \
    "$([[ "$code" -eq 0 && "$(jq -r .action <<<"$OUT")" == stopped-and-released && "$(jq -r .released <<<"$OUT")" == true && ! -e "$lock" ]] && all_gone "$wrapper_pid" ${tree_before[@]+"${tree_before[@]}"} && [[ "${#tree_before[@]}" -gt 0 ]] && echo pass)"
  check 'repair records the stop in the audit ledger' \
    "$([[ "$(wc -l <"$audit" | tr -d ' ')" -eq 1 && "$(cat "$audit")" == krang\|20*\|external-write\|*"stuck machine-lock holder pid $wrapper_pid"*"released the lock"* ]] && echo pass)"
  code=0; (cd "$other" && "$script" --exclusive --command 'vendor/bin/gate-ok' >/dev/null 2>&1) || code=$?
  check 'the next run takes the released lock' "$([[ "$code" -eq 0 && "$(gate_selftest_calls gate-ok)" -eq 1 ]] && echo pass)"

  # --- A dead holder ----------------------------------------------------------------
  local dead
  mkdir -p "$lock"
  dead="$(gate_selftest_dead_pid)"
  printf 'PID=%s\nSTARTED=%s\nSTARTED_EPOCH=%s\nWRAPPER=run-gate.sh\nPROJECT=%s\nCOMMAND=x\n' "$dead" "$(gate_now)" "$(date +%s)" "$project" >"$lock/holder"
  code=0; status_of || code=$?
  check 'status reports a dead holder and exits 10' "$([[ "$code" -eq 10 && "$(jq -r .state <<<"$OUT")" == dead ]] && echo pass)"
  : >"$audit"
  code=0; OUT="$("$self" repair --audit "$audit" 2>/dev/null)" || code=$?
  check 'a dead holder is reclaimed, nothing is stopped, and the ledger names it' \
    "$([[ "$code" -eq 0 && "$(jq -r .action <<<"$OUT")" == released-dead && "$(jq -r .stopped <<<"$OUT")" == '[]' && ! -e "$lock" && "$(cat "$audit")" == *"dead holder pid $dead"* && "$(jq -r .audit <<<"$OUT")" == written ]] && echo pass)"

  # The ledger goes into a public PR body: it names another project, never its path or command.
  mkdir -p "$lock"
  dead="$(gate_selftest_dead_pid)"
  printf 'PID=%s\nSTARTED=%s\nSTARTED_EPOCH=%s\nWRAPPER=run-gate.sh\nPROJECT=%s\nCOMMAND=%s\n' "$dead" "$(gate_now)" "$(date +%s)" "$other" 'vendor/bin/pest tests/PrivateClientTest.php' >"$lock/holder"
  : >"$audit"
  code=0; "$self" repair --audit "$audit" >/dev/null 2>&1 || code=$?
  check 'the ledger line names another project without its path or its command' \
    "$([[ "$code" -eq 0 && "$(cat "$audit")" == *"(run-gate.sh, another project)"* && "$(cat "$audit")" != *"$other"* && "$(cat "$audit")" != *PrivateClientTest* ]] && echo pass)"

  # Repair refuses before it changes anything when its audit line could not be written.
  mkdir -p "$lock"
  dead="$(gate_selftest_dead_pid)"
  printf 'PID=%s\nSTARTED=%s\nSTARTED_EPOCH=%s\nWRAPPER=run-gate.sh\nPROJECT=%s\nCOMMAND=x\n' "$dead" "$(gate_now)" "$(date +%s)" "$project" >"$lock/holder"
  : >"$audit"
  chmod 444 "$audit"
  code=0; "$self" repair --audit "$audit" >/dev/null 2>&1 || code=$?
  chmod 644 "$audit"
  check 'repair with a read-only ledger exits 1 and leaves the lock in place' "$([[ "$code" -eq 1 && -d "$lock" && ! -s "$audit" ]] && echo pass)"
  mkdir -p "$tmp/sealed"
  chmod 555 "$tmp/sealed"
  code=0; "$self" repair --audit "$tmp/sealed/run.audit" >/dev/null 2>&1 || code=$?
  chmod 755 "$tmp/sealed"
  check 'repair with a ledger in a directory it cannot write exits 1 and leaves the lock in place' \
    "$([[ "$code" -eq 1 && -d "$lock" && ! -e "$tmp/sealed/run.audit" ]] && echo pass)"
  rm -rf "$lock"

  # The append can still fail after the writability pre-check (a race, a full disk): repair then
  # has released the lock with no audit line, and says so with exit 5.
  mkdir -p "$tmp/stub"
  cp "$GATE_LIB_DIR/gate-lock.sh" "$GATE_LIB_DIR/gate-record.sh" "$GATE_LIB_DIR/project-commands.sh" "$tmp/stub/"
  printf '#!/usr/bin/env bash\nexit 1\n' >"$tmp/stub/audit-trail.sh"
  chmod +x "$tmp/stub/"*.sh
  mkdir -p "$lock"
  dead="$(gate_selftest_dead_pid)"
  printf 'PID=%s\nSTARTED=%s\nSTARTED_EPOCH=%s\nWRAPPER=run-gate.sh\nPROJECT=%s\nCOMMAND=x\n' "$dead" "$(gate_now)" "$(date +%s)" "$project" >"$lock/holder"
  : >"$audit"
  code=0; OUT="$("$tmp/stub/gate-lock.sh" repair --audit "$audit" 2>/dev/null)" || code=$?
  check 'repair whose audit append fails after the pre-check exits 5 and reports audit not written' \
    "$([[ "$code" -eq 5 && "$(jq -r .action <<<"$OUT")" == released-dead && "$(jq -r .released <<<"$OUT")" == true && "$(jq -r .audit <<<"$OUT")" == 'not written' && ! -e "$lock" && ! -s "$audit" ]] && echo pass)"

  # A PID that another process took after the listing is never signalled: the recorded start differs.
  local reused reused_start
  sleep 300 &
  reused=$!
  SELF_TEST_PIDS+=("$reused")
  reused_start="$(gate_process_start "$reused")"
  code=0; OUT="$(stop_holder_tree "$reused" "$((reused_start - 3600))" 2>/dev/null)" || code=$?
  check 'a process whose start differs from the recorded one gets neither SIGTERM nor SIGKILL and is not reported stopped' \
    "$([[ "$code" -eq 0 && "$OUT" == '[]' ]] && kill -0 "$reused" 2>/dev/null && gate_pid_running "$reused" && echo pass)"
  code=0; OUT="$(stop_holder_tree "$reused" "$reused_start" 2>/dev/null)" || code=$?
  check 'a process whose start equals the recorded one is stopped and reported' \
    "$([[ "$code" -eq 0 && "$OUT" == "[$reused]" ]] && ! gate_pid_running "$reused" && echo pass)"
  { wait "$reused"; } 2>/dev/null || true
  # The children of a root PID that another process took before the listing are that process's own.
  local parent child parent_start
  sh -c 'sleep 300 & wait' &
  parent=$!
  SELF_TEST_PIDS+=("$parent")
  sleep 1
  child="$(gate_descendants "$parent" | awk 'NR == 1 { print $1 }')"
  parent_start="$(gate_process_start "$parent")"
  code=0; OUT="$(stop_holder_tree "$parent" "$((parent_start - 3600))" 2>/dev/null)" || code=$?
  check 'the children of a root whose start differs from the recorded one are not signalled' \
    "$([[ "$code" -eq 0 && "$OUT" == '[]' && "$child" =~ ^[0-9]+$ ]] && gate_pid_running "$parent" && gate_pid_running "$child" && echo pass)"
  code=0; OUT="$(stop_holder_tree "$parent" "$parent_start" 2>/dev/null)" || code=$?
  check 'the children of a root whose start equals the recorded one are stopped with it' \
    "$([[ "$code" -eq 0 && "$OUT" == *"$parent"* && "$OUT" == *"$child"* ]] && ! gate_pid_running "$parent" && ! gate_pid_running "$child" && echo pass)"
  { wait "$parent"; } 2>/dev/null || true
  rm -rf "$lock"

  # A holder that exited and was never reaped by its parent is a zombie: it holds nothing.
  local zombie
  sh -c 'sh -c "echo \$\$ >\"$1\"; exit 0" & exec sleep 4' _ "$tmp/zombie.pid" &
  SELF_TEST_PIDS+=("$!")
  wait_for_file "$tmp/zombie.pid" || true
  sleep 0.5
  zombie="$(cat "$tmp/zombie.pid")"
  mkdir -p "$lock"
  printf 'PID=%s\nSTARTED=%s\nSTARTED_EPOCH=%s\nWRAPPER=run-gate.sh\nPROJECT=%s\nCOMMAND=x\n' "$zombie" "$(gate_now)" "$(date +%s)" "$project" >"$lock/holder"
  code=0; status_of || code=$?
  check 'a holder that exited and was never reaped reads as dead' \
    "$([[ "$code" -eq 10 && "$(jq -r .state <<<"$OUT")" == dead ]] && echo pass)"
  rm -rf "$lock"

  # --- A process the wrapper did not start is never stopped -------------------------
  local stranger stranger2 now_epoch start
  sleep 300 &
  stranger=$!
  SELF_TEST_PIDS+=("$stranger")
  now_epoch="$(date +%s)"
  start="$(gate_process_start "$stranger")"
  mkdir -p "$lock"
  printf 'PID=%s\nSTARTED=%s\nSTARTED_EPOCH=%s\nPROCESS_START=%s\nWRAPPER=run-gate.sh\nPROJECT=%s\nCOMMAND=%s\n' \
    "$stranger" "$(gate_now)" "$now_epoch" "$start" "$project" 'vendor/bin/gate-hang' >"$lock/holder"
  printf 'HEARTBEAT_EPOCH=%s\nSAMPLED_EPOCH=%s\nPROGRESS_CPU=0\nPROGRESS_SIG=0\n' "$((now_epoch - 100))" "$((now_epoch - 100))" >"$lock/heartbeat"
  : >"$audit"
  code=0; status_of || code=$?
  check 'a stale heartbeat on a foreign PID reads as stuck but not as a wrapper' \
    "$([[ "$code" -eq 11 && "$(jq -r .wrapper_verified <<<"$OUT")" == false ]] && echo pass)"
  code=0; OUT="$("$self" repair --audit "$audit" 2>/dev/null)" || code=$?
  check 'repair refuses to stop a process the wrapper did not start and keeps the lock' \
    "$([[ "$code" -eq 3 && "$(jq -r .action <<<"$OUT")" == refused && "$(jq -r .released <<<"$OUT")" == false && -d "$lock" ]] && kill -0 "$stranger" 2>/dev/null && echo pass)"
  check 'the refusal is in the audit ledger as a note' "$([[ "$(cat "$audit")" == krang\|20*\|note\|*"pid $stranger"*"nothing was stopped"* ]] && echo pass)"

  # A wrapper name in the holder file is not proof: the command line and the start time must match.
  printf 'PID=%s\nSTARTED=%s\nSTARTED_EPOCH=%s\nPROCESS_START=%s\nWRAPPER=run-gate.sh\nPROJECT=%s\nCOMMAND=%s\n' \
    "$stranger" "$(gate_now)" "$now_epoch" "$((start - 3600))" "$project" 'vendor/bin/gate-hang' >"$lock/holder"
  code=0; "$self" repair --audit "$audit" >/dev/null 2>&1 || code=$?
  check 'a recorded start time that differs from the live process is refused' \
    "$([[ "$code" -eq 3 ]] && kill -0 "$stranger" 2>/dev/null && echo pass)"

  # The wrapper name must be the script the interpreter runs, not a substring of another word.
  bash -c 'sleep 300' xrun-gate.sh.old &
  stranger2=$!
  SELF_TEST_PIDS+=("$stranger2")
  sleep 0.3
  printf 'PID=%s\nSTARTED=%s\nSTARTED_EPOCH=%s\nPROCESS_START=%s\nWRAPPER=run-gate.sh\nPROJECT=%s\nCOMMAND=%s\n' \
    "$stranger2" "$(gate_now)" "$now_epoch" "$(gate_process_start "$stranger2")" "$project" 'vendor/bin/gate-hang' >"$lock/holder"
  code=0; "$self" repair --audit "$audit" >/dev/null 2>&1 || code=$?
  check 'a command line that holds the wrapper name only as a substring is refused' \
    "$([[ "$code" -eq 3 ]] && gate_pid_running "$stranger2" && echo pass)"
  { kill "$stranger2" && wait "$stranger2"; } 2>/dev/null || true

  # The fast checks are a wrapper of this package too, so a hung one can be repaired.
  local fast_checks
  printf 'sleep 300\n' >"$tmp/run-fast-checks.sh"
  bash "$tmp/run-fast-checks.sh" &
  fast_checks=$!
  SELF_TEST_PIDS+=("$fast_checks")
  sleep 0.3
  printf 'PID=%s\nSTARTED=%s\nSTARTED_EPOCH=%s\nPROCESS_START=%s\nWRAPPER=run-fast-checks.sh\nPROJECT=%s\nCOMMAND=%s\n' \
    "$fast_checks" "$(gate_now)" "$now_epoch" "$(gate_process_start "$fast_checks")" "$project" 'fast checks' >"$lock/holder"
  code=0; status_of || code=$?
  check 'a stale heartbeat of run-fast-checks.sh reads as a stuck wrapper of this package' \
    "$([[ "$code" -eq 11 && "$(jq -r .wrapper_verified <<<"$OUT")" == true ]] && echo pass)"
  { kill "$fast_checks" && wait "$fast_checks"; } 2>/dev/null || true

  # The regression prover holds the lock for its swap and both runs, so a hung one can be repaired too.
  local prover
  printf 'sleep 300\n' >"$tmp/test-integrity.sh"
  bash "$tmp/test-integrity.sh" &
  prover=$!
  SELF_TEST_PIDS+=("$prover")
  sleep 0.3
  printf 'PID=%s\nSTARTED=%s\nSTARTED_EPOCH=%s\nPROCESS_START=%s\nWRAPPER=test-integrity.sh\nPROJECT=%s\nCOMMAND=%s\n' \
    "$prover" "$(gate_now)" "$now_epoch" "$(gate_process_start "$prover")" "$project" 'test-integrity.sh prove' >"$lock/holder"
  code=0; status_of || code=$?
  check 'a stale heartbeat of test-integrity.sh reads as a stuck wrapper of this package' \
    "$([[ "$code" -eq 11 && "$(jq -r .wrapper_verified <<<"$OUT")" == true ]] && echo pass)"
  { kill "$prover" && wait "$prover"; } 2>/dev/null || true

  # A holder file of an older format carries no heartbeat and is never stuck.
  printf 'PID=%s\nSTARTED=%s\nSTARTED_EPOCH=%s\n' "$stranger" "$(gate_now)" "$now_epoch" >"$lock/holder"
  rm -f "$lock/heartbeat"
  code=0; status_of || code=$?
  check 'a holder file without a process start is held and never stuck' "$([[ "$code" -eq 0 && "$(jq -r .state <<<"$OUT")" == held ]] && echo pass)"
  code=0; "$self" repair --audit "$audit" >/dev/null 2>&1 || code=$?
  check 'repair leaves a holder of an older format alone' "$([[ "$code" -eq 0 ]] && kill -0 "$stranger" 2>/dev/null && [[ -d "$lock" ]] && echo pass)"
  rm -rf "$lock"
  { kill "$stranger" && wait "$stranger"; } 2>/dev/null || true

  # --- A lock with no holder file: a run killed between its mkdir and its holder file ------
  mkdir -p "$lock"
  code=0; status_of || code=$?
  check 'a fresh lock without a holder file is unproven and repair leaves it' \
    "$([[ "$code" -eq 0 && "$(jq -r .state <<<"$OUT")" == unproven ]] && "$self" repair --audit "$audit" >/dev/null 2>&1 && [[ -d "$lock" ]] && echo pass)"
  touch -t 200001010000 "$lock"
  code=0; status_of || code=$?
  check 'a lock without a holder file for over a minute is dead and status exits 10' \
    "$([[ "$code" -eq 10 && "$(jq -r .state <<<"$OUT")" == dead ]] && echo pass)"
  : >"$audit"
  code=0; OUT="$("$self" repair --audit "$audit" 2>/dev/null)" || code=$?
  check 'repair removes a lock that has had no holder file for over a minute' \
    "$([[ "$code" -eq 0 && "$(jq -r .action <<<"$OUT")" == released-dead && ! -e "$lock" ]] && echo pass)"

  # A waiter keeps the old behaviour: it never reclaims a lock without a holder file.
  mkdir -p "$lock"
  touch -t 200001010000 "$lock"
  : >"$GATE_SELFTEST_CALLS"
  code=0; (cd "$project" && "$script" --exclusive --command 'vendor/bin/gate-ok' >/dev/null 2>&1) || code=$?
  check 'a waiter does not reclaim a lock without a holder file' "$([[ "$code" -eq 6 && "$(gate_selftest_calls gate-ok)" -eq 0 ]] && echo pass)"
  rm -rf "$lock"

  # The holder file lands whole: no temporary file stays beside it.
  ( cd "$project" && exec "$script" --exclusive --command 'vendor/bin/gate-hang' >/dev/null 2>&1 ) &
  wrapper_pid=$!
  SELF_TEST_PIDS+=("$wrapper_pid")
  wait_for_file "$lock/heartbeat" || true
  check 'the holder file is written through a temporary file and a rename' \
    "$([[ -f "$lock/holder" && -z "$(find "$lock" -maxdepth 1 -name '.holder.*')" ]] && echo pass)"
  # shellcheck disable=SC2046
  { kill $(gate_descendants "$wrapper_pid" | awk '{ print $1 }') "$wrapper_pid" && wait "$wrapper_pid"; } 2>/dev/null || true
  rm -rf "$lock"

  # --- One lock per resource: status and repair work on each lock and name its resource -------------
  local kind kind_lock want locks_dir
  locks_dir="$AI_OLYMPUS_LOCK_DIR"
  lock_of() {
    (cd "$project" && gate_resource_lock_path "$1" 1)
  }
  for kind in checkout test-services cpu; do
    kind_lock="$(lock_of "$kind")"
    want="$kind"
    [[ "$kind" != cpu ]] || want='cpu slot 1'
    mkdir -p "$kind_lock"
    dead="$(gate_selftest_dead_pid)"
    printf 'PID=%s\nSTARTED=%s\nSTARTED_EPOCH=%s\nWRAPPER=run-gate.sh\nPROJECT=%s\nCOMMAND=x\n' "$dead" "$(gate_now)" "$(date +%s)" "$project" >"$kind_lock/holder"
    code=0; status_of || code=$?
    check "status reports a dead $kind holder, names its resource, and exits 10" \
      "$([[ "$code" -eq 10 && "$(jq -r .state <<<"$OUT")" == dead && "$(jq -r .resource <<<"$OUT")" == "$want" && "$(jq -r '.locks | length' <<<"$OUT")" -eq 1 ]] && echo pass)"
    : >"$audit"
    code=0; OUT="$("$self" repair --audit "$audit" 2>/dev/null)" || code=$?
    check "repair releases the lock of a dead $kind holder and the ledger names that lock" \
      "$([[ "$code" -eq 0 && "$(jq -r .action <<<"$OUT")" == released-dead && "$(jq -r .resource <<<"$OUT")" == "$want" && ! -e "$kind_lock" && "$(cat "$audit")" == *"release $want lock of dead holder pid $dead"* ]] && echo pass)"
  done

  # A repair acts on the locks that need it and leaves a live lock of another resource alone.
  mkdir -p "$(lock_of checkout)" "$(lock_of test-services)"
  dead="$(gate_selftest_dead_pid)"
  printf 'PID=%s\nSTARTED=%s\nSTARTED_EPOCH=%s\n' "$dead" "$(gate_now)" "$(date +%s)" >"$(lock_of checkout)/holder"
  printf 'PID=%s\nSTARTED=%s\nSTARTED_EPOCH=%s\n' "$$" "$(gate_now)" "$(date +%s)" >"$(lock_of test-services)/holder"
  code=0; status_of || code=$?
  check 'status lists every lock and reports the worst one at the top level' \
    "$([[ "$code" -eq 10 && "$(jq -r .resource <<<"$OUT")" == checkout && "$(jq -r '[.locks[].resource] | sort | join(",")' <<<"$OUT")" == checkout,test-services ]] && echo pass)"
  : >"$audit"
  code=0; OUT="$("$self" repair --audit "$audit" 2>/dev/null)" || code=$?
  check 'repair releases the dead lock and leaves the live lock of another resource running' \
    "$([[ "$code" -eq 0 && ! -e "$(lock_of checkout)" && -d "$(lock_of test-services)" && "$(jq -r '[.locks[].action] | sort | join(",")' <<<"$OUT")" == none-live,released-dead && "$(wc -l <"$audit" | tr -d ' ')" -eq 1 ]] && echo pass)"
  rm -rf "$(lock_of test-services)"

  # One holder of all three kinds of lock that hangs: each lock is stuck, repair stops the tree once, and the
  # stopped wrapper gives back its other two locks itself, so the same call finds them gone.
  : >"$audit"
  ( cd "$project" && exec "$script" --exclusive --resource checkout --resource test-services --resource cpu --command 'vendor/bin/gate-hang' >/dev/null 2>&1 ) &
  wrapper_pid=$!
  SELF_TEST_PIDS+=("$wrapper_pid")
  for kind in checkout test-services cpu; do
    wait_for_file "$(lock_of "$kind")/heartbeat" || true
  done
  sleep 1
  read -r -a tree_before <<<"$(gate_descendants "$wrapper_pid" | awk '{ print $1 }' | tr '\n' ' ')"
  sleep 5
  code=0; status_of || code=$?
  check 'a holder of three locks that hangs makes each lock stuck, and status exits 11 and lists all three' \
    "$([[ "$code" -eq 11 && "$(jq -r .state <<<"$OUT")" == stuck && "$(jq -r '[.locks[] | select(.state == "stuck" and .wrapper_verified == true)] | length' <<<"$OUT")" -eq 3 && "$(jq -r '[.locks[].resource] | sort | join(",")' <<<"$OUT")" == 'checkout,cpu slot 1,test-services' ]] && echo pass)"
  code=0; OUT="$("$self" repair --audit "$audit" --role krang 2>/dev/null)" || code=$?
  check 'repair stops the process tree of a stuck holder once and releases all three of its locks' \
    "$([[ "$code" -eq 0 && "$(jq -r '[.locks[] | select(.action == "stopped-and-released")] | length' <<<"$OUT")" -eq 1 && "$(jq -r '[.locks[] | select(.action == "refused" or .action == "release-failed")] | length' <<<"$OUT")" -eq 0 && "$(jq -r '.locks | length' <<<"$OUT")" -eq 3 && -z "$(find "$locks_dir" -maxdepth 1 -name 'ai-olympus-*.lock')" ]] && all_gone "$wrapper_pid" ${tree_before[@]+"${tree_before[@]}"} && [[ "${#tree_before[@]}" -gt 0 ]] && echo pass)"
  check 'the ledger names the lock whose holder repair stopped' \
    "$([[ "$(cat "$audit")" == *"stuck checkout-lock holder pid $wrapper_pid"* && "$(cat "$audit")" != *\|note\|* ]] && echo pass)"

  # A run that still waits for a later lock of its set reports no progress and is not stuck.
  local waiter waiter_start
  sleep 300 &
  waiter=$!
  SELF_TEST_PIDS+=("$waiter")
  waiter_start="$(gate_process_start "$waiter")"
  kind_lock="$(lock_of test-services)"
  mkdir -p "$kind_lock"
  printf 'PID=%s\nSTARTED=%s\nSTARTED_EPOCH=%s\nPROCESS_START=%s\nWRAPPER=run-gate.sh\nPROJECT=%s\nCOMMAND=x\n' \
    "$waiter" "$(gate_now)" "$(date +%s)" "$waiter_start" "$project" >"$kind_lock/holder"
  printf 'HEARTBEAT_EPOCH=%s\nSAMPLED_EPOCH=%s\nPROGRESS_CPU=0\nPROGRESS_SIG=0\n' "$(($(date +%s) - 100))" "$(($(date +%s) - 100))" >"$kind_lock/heartbeat"
  code=0; status_of || code=$?
  check 'a lock with a stale heartbeat is stuck' "$([[ "$code" -eq 11 && "$(jq -r .state <<<"$OUT")" == stuck ]] && echo pass)"
  : >"$kind_lock/acquiring"
  code=0; status_of || code=$?
  check 'a lock whose run still waits for the rest of its set is held and never stuck' \
    "$([[ "$code" -eq 0 && "$(jq -r .state <<<"$OUT")" == held ]] && echo pass)"
  : >"$audit"
  code=0; "$self" repair --audit "$audit" >/dev/null 2>&1 || code=$?
  check 'repair leaves a lock whose run still waits for the rest of its set alone' \
    "$([[ "$code" -eq 0 && -d "$kind_lock" && ! -s "$audit" ]] && kill -0 "$waiter" 2>/dev/null && echo pass)"
  rm -rf "$kind_lock"
  { kill "$waiter" && wait "$waiter"; } 2>/dev/null || true

  # --- A lock the repair cannot remove ---------------------------------------------------
  mkdir -p "$lock"
  dead="$(gate_selftest_dead_pid)"
  printf 'PID=%s\nSTARTED=%s\nSTARTED_EPOCH=%s\nWRAPPER=run-gate.sh\nPROJECT=%s\nCOMMAND=x\n' "$dead" "$(gate_now)" "$(date +%s)" "$project" >"$lock/holder"
  : >"$audit"
  chmod 555 "$AI_OLYMPUS_LOCK_DIR"
  code=0; OUT="$("$self" repair --audit "$audit" 2>/dev/null)" || code=$?
  chmod 755 "$AI_OLYMPUS_LOCK_DIR"
  check 'a lock that repair cannot remove is reported as release-failed with exit 4 and a note' \
    "$([[ "$code" -eq 4 && "$(jq -r .action <<<"$OUT")" == release-failed && "$(jq -r .lock <<<"$OUT")" == */machine/ai-olympus-gate.lock && "$(jq -r .released <<<"$OUT")" == false && -d "$lock" && "$(cat "$audit")" == *\|note\|*"failed"* ]] && echo pass)"
  rm -rf "$lock"

  # --- A command that a holder started runs under its lock ---------------------------
  mkdir -p "$lock"
  printf 'PID=%s\nSTARTED=%s\nSTARTED_EPOCH=%s\n' "$$" "$(gate_now)" "$(date +%s)" >"$lock/holder"
  : >"$GATE_SELFTEST_CALLS"
  code=0; (cd "$project" && AI_OLYMPUS_LOCK_HELD_BY="$$" "$script" --exclusive --command 'vendor/bin/gate-ok' >/dev/null 2>&1) || code=$?
  check 'a heavy command started by the holder runs under its lock and does not wait for it' \
    "$([[ "$code" -eq 0 && "$(gate_selftest_calls gate-ok)" -eq 1 && -d "$lock" ]] && echo pass)"
  code=0; (cd "$project" && AI_OLYMPUS_LOCK_HELD_BY=1 "$script" --exclusive --command 'vendor/bin/gate-ok' >/dev/null 2>&1) || code=$?
  check 'a held-by claim that names another process still waits for the lock' "$([[ "$code" -eq 6 ]] && echo pass)"
  rm -rf "$lock"

  # --- The machine directory: owned by the caller, never a symlink, closed to other accounts ----
  mkdir -p "$tmp/wide"
  chmod 777 "$tmp/wide"
  code=0; AI_OLYMPUS_LOCK_DIR="$tmp/wide" "$self" status >/dev/null 2>&1 || code=$?
  check 'a group- and other-writable machine directory loses those permissions' \
    "$([[ "$code" -eq 0 && "$(gate_selftest_mode "$tmp/wide")" == 700 ]] && echo pass)"
  ln -s "$tmp/wide" "$tmp/linked"
  code=0; AI_OLYMPUS_LOCK_DIR="$tmp/linked" "$self" status >/dev/null 2>&1 || code=$?
  check 'a symlinked machine directory is refused' "$([[ "$code" -eq 1 ]] && echo pass)"

  # --- Usage --------------------------------------------------------------------------
  code=0; "$self" nonsense >/dev/null 2>&1 || code=$?
  check 'an unknown command is a usage error' "$([[ "$code" -eq 1 ]] && echo pass)"

  if [[ "$failures" -gt 0 ]]; then
    echo "gate-lock self-test: $failures failure(s)" >&2
    return 4
  fi
  echo 'gate-lock self-test: PASS'
  return 0
}

for tool in git jq; do
  if ! command -v "$tool" >/dev/null 2>&1; then
    echo "$PROG: required tool not found: $tool" >&2
    exit 2
  fi
done

case "${1:-}" in
--self-test)
  self_test
  exit $?
  ;;
status)
  cmd_status
  exit $?
  ;;
repair)
  shift
  cmd_repair "$@"
  exit $?
  ;;
heartbeat)
  shift
  cmd_heartbeat "$@"
  exit $?
  ;;
*)
  usage
  exit 1
  ;;
esac
