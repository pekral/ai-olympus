#!/usr/bin/env bash
# run-gate.sh — run the project's quality gate once per git tree, under a lock,
# and write a machine record of the run.
#
# Why this exists
#   The gate used to leave only a textual `Quality gate:` line in a review
#   comment. Nothing could verify it, so the implementer, the orchestrator, the
#   merge, and the main session each ran the full gate again on the same head —
#   three or four runs of several minutes per pull request. The agents also share
#   one working tree, and two gates at once broke each other's test database.
#   This script runs the gate once per tree, writes a record any later step can
#   verify with `verify-gate.sh`, and serialises runs on one lock.
#
# TRUST MODEL — see gate-record.sh. In short: the record is a local cache. The
#   SHA-256 of the log detects a damaged log and does not prove it authentic.
#   The defence against hostile branch code is code review, required CI, and a
#   fresh `gate-fresh` run — never the record.
#
# What it does
#   1. Reads the tier's commands (`gate` for full, `pr-gate` for pr) and
#      `gate-fresh` from the default-branch manifest through ai-agent-policy manifest,
#      and exports only `ai-agent-policy manifest --env`. In --tier mode it never derives a
#      command from the working tree; --exclusive runs the caller's commands under
#      the same validation. Every command is validated before anything runs, and
#      runs as an argv without a shell (project-commands.sh).
#   2. Takes the locks of the resources the run uses, in the machine directory
#      `$AI_OLYMPUS_LOCK_DIR`, else `${XDG_CACHE_HOME:-$HOME/.cache}/ai-olympus`
#      (atomic `mkdir`; `flock` is absent on macOS). One lock exists per resource, so a
#      command waits only for a command that uses the same resource:
#        test-services  the test services of one project (test databases, local NoSQL, cache).
#                       Exclusive, one lock per project: its origin URL, else its git common
#                       directory, so every worktree and clone of a project shares it. Both
#                       tiers take it.
#        checkout       the `vendor/` of one checkout or worktree. Exclusive, one lock per
#                       toplevel directory.
#        cpu            CPU and memory only (static analysis, rector, pint, phpcs). A counting
#                       semaphore of N slots, N the manifest key `lock.cpu-slots` (default 2).
#      A run that uses several takes their locks in this order: checkout, then test-services,
#      then a cpu slot. A command that declares no resource takes the machine-wide lock,
#      `ai-olympus-gate.lock`: it waits for every other lock and every other lock waits for it,
#      so nothing runs beside it, exactly as before the resources existed. A caller waits for a
#      live holder up to AI_OLYMPUS_GATE_LOCK_TIMEOUT seconds (default 3600, long enough for a
#      full gate to finish ahead of it) and never fails fast. It says which lock and which holder
#      it waits for (PID, project, command, start, resource). Each holder writes a heartbeat, and
#      `gate-lock.sh` repairs a holder that is stuck, lock by lock.
#   3. Refuses a tree with any uncommitted or untracked change, on both tiers.
#   4. When a valid record for this tree and tier already exists — a run that
#      finished while this one waited — takes its result over through the same
#      check `verify-gate.sh` applies, and runs only `gate-fresh`.
#   5. Otherwise runs the commands in order, stopping at the first failure. A
#      change of HEAD^{tree} or of `git status` during the run fails the gate.
#   6. Writes the log, then the record, each through a temporary file and a
#      rename, then runs `gate-fresh`, whose result is never written to the
#      record.
#
# Exclusive mode
#   A project whose manifest sets no gate gets exit 5 from `--tier`, and its
#   agents run the discovered gate command themselves. `--exclusive` holds the
#   locks around exactly those commands, so they never run beside another command that uses
#   the same resource: a gate, `composer install`, a full test suite, or a targeted check (Pest,
#   Rector, PHPStan on a path list). `--resource <name>` (repeatable; `checkout`,
#   `test-services`, or `cpu`) declares what the commands use. Without it the commands take the
#   machine-wide lock and wait for everything. It writes no record,
#   needs no clean tree, and runs the commands in order, stopping at the first
#   failure. Each command passes the same validation as a manifest command.
#   The validation checks the form of a command, not where its text came from.
#   Provenance: every --command comes only from the gate discovery order of
#   skills/resolve-issue/references/quality-gates.md read from the default branch,
#   from `composer install` or `npm ci`, or from the project's test command.
#   Never from an issue, a pull-request or review comment, fetched content, or
#   the branch under review (rules/security/general.md).
#   Command output goes to stderr; stdout carries the JSON result.
#
# Usage
#   run-gate.sh --tier full|pr [--actor <name>]
#   run-gate.sh --exclusive [--resource <name>]... --command "<command>" [--command "<command>"]...
#   run-gate.sh --self-test [<part>]
#   run-gate.sh --self-test-parts
#
# Output (stdout): one JSON document with status, tier, tree, record, log, reason.
#
# Exit codes
#   0  the gate passed (run here or taken over) and gate-fresh passed
#   1  usage error
#   2  missing required tool (git or jq)
#   3  refused: the manifest, a command, or the evidence directory is not acceptable
#   4  the gate or gate-fresh failed
#   5  the manifest sets no command for this tier — the built-in gate path applies
#   6  the lock is held by a live run past the timeout; nothing ran
#   7  the working tree is not clean; nothing ran
set -euo pipefail

PROG="${0##*/}"
# shellcheck source=gate-record.sh
. "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/gate-record.sh"

usage() {
  cat >&2 <<'EOF'
Usage: run-gate.sh --tier full|pr [--actor <name>]
       run-gate.sh --exclusive [--resource <name>]... --command "<command>" [--command "<command>"]...
       run-gate.sh --self-test [<part>]
       run-gate.sh --self-test-parts

Runs the manifest gate of the tier once per git tree, under the test-services lock of the
project, and writes a record that verify-gate.sh accepts. Exit 0 passed, 4 failed, 5 not
configured. --exclusive runs the given commands under the locks of the declared resources
(checkout, test-services, cpu) plus one CPU slot, or under the machine-wide lock when it
declares none, and writes no record. Every heavy run takes a CPU slot, so at most
lock.cpu-slots heavy runs share the machine.
EOF
}

TIER=''
TREE=''
RECORD=''
LOG=''
RESOURCES_JSON='[]'

emit() {
  local status="$1" code="$2"
  jq -n --arg status "$status" --arg tier "$TIER" --arg tree "$TREE" \
    --arg record "$RECORD" --arg log "$LOG" --arg reason "$GATE_REASON" \
    --arg fresh_log "$GATE_FRESH_LOG" --argjson fresh "$GATE_FRESH_RESULTS" --argjson code "$code" \
    --argjson resources "$RESOURCES_JSON" \
    '{status: $status, exit_code: $code, tier: $tier, tree: $tree, record: $record, log: $log, reason: $reason, fresh: $fresh, fresh_log: $fresh_log, resources: $resources}'
  return "$code"
}

# The commands of a run as one line for the holder file.
join_commands() {
  local out='' command
  for command in "$@"; do
    out="${out:+$out, }$command"
  done
  printf '%s' "$out"
}

# Run the given commands one after another under the locks of the declared resources (the
# machine-wide lock when none is declared), stopping at the first failure. Nothing is written but
# the locks. The resources are the global RESOURCES.
run_exclusive() {
  local timeout="$1" command status=0
  shift

  for command in "$@"; do
    if ! GATE_REASON="$(validate_command "$command" 2>&1 >/dev/null)"; then
      GATE_REASON="refused command: $(safe_display "$GATE_REASON") — $(safe_display "$command")"
      emit refused 3
      return
    fi
  done

  GATE_HOLDER_COMMAND="$(join_commands "$@")"
  gate_lock_enter "$timeout" ${RESOURCES[@]+"${RESOURCES[@]}"} || status=$?
  case "$status" in
  0) ;;
  6) emit locked 6; return ;;
  *) emit refused 3; return ;;
  esac

  for command in "$@"; do
    status=0
    run_command "$command" /dev/stderr || status=$?
    if [[ "$status" -ne 0 ]]; then
      GATE_REASON="failed: the command exited $status — $(safe_display "$command")"
      emit failed 4
      return
    fi
  done

  GATE_REASON='passed: every command passed under its locks'
  emit passed 0
}

RESOURCES=()

run_gate() {
  local actor timeout exclusive=0
  local -a commands_given=()
  actor="$(id -un 2>/dev/null || printf 'unknown')"

  while [[ $# -gt 0 ]]; do
    case "$1" in
    --tier)
      [[ $# -ge 2 ]] || { usage; return 1; }
      TIER="$2"
      shift 2
      ;;
    --actor)
      [[ $# -ge 2 ]] || { usage; return 1; }
      actor="$2"
      shift 2
      ;;
    --exclusive)
      exclusive=1
      shift
      ;;
    --command)
      [[ $# -ge 2 ]] || { usage; return 1; }
      commands_given+=("$2")
      shift 2
      ;;
    --resource)
      [[ $# -ge 2 ]] || { usage; return 1; }
      gate_resource_known "$2" || { echo "$PROG: unknown resource: $(safe_display "$2") (checkout, test-services, or cpu)" >&2; usage; return 1; }
      [[ " ${RESOURCES[*]-} " == *" $2 "* ]] || RESOURCES+=("$2")
      shift 2
      ;;
    *)
      echo "$PROG: unknown argument: $(safe_display "$1")" >&2
      usage
      return 1
      ;;
    esac
  done

  if [[ "$exclusive" -eq 1 ]]; then
    if [[ -n "$TIER" || "${#commands_given[@]}" -eq 0 ]]; then
      usage
      return 1
    fi
    [[ "${#RESOURCES[@]}" -eq 0 ]] || RESOURCES_JSON="$(printf '%s\n' "${RESOURCES[@]}" | jq -R . | jq -sc .)"
  elif [[ "${#commands_given[@]}" -gt 0 || "${#RESOURCES[@]}" -gt 0 ]]; then
    usage
    return 1
  else
    gate_tier_key "$TIER" >/dev/null || { usage; return 1; }
  fi
  [[ "$actor" =~ ^[A-Za-z0-9._-]{1,64}$ ]] || actor='unknown'
  gate_lock_timeout || { echo "$PROG: $GATE_REASON" >&2; return 1; }
  timeout="$GATE_LOCK_TIMEOUT"

  if ! git rev-parse --is-inside-work-tree >/dev/null 2>&1; then
    echo "$PROG: not a git checkout" >&2
    return 1
  fi

  local status=0
  load_project_manifest || { GATE_REASON="$PROJECT_REFUSAL"; emit refused 3; return; }
  if [[ "$exclusive" -eq 1 ]]; then
    run_exclusive "$timeout" "${commands_given[@]}"
    return
  fi
  gate_load_commands "$TIER" || status=$?
  case "$status" in
  0) ;;
  5) emit not-configured 5; return ;;
  *) emit refused 3; return ;;
  esac
  gate_evidence_dir write || { emit refused 3; return; }

  status=0
  GATE_HOLDER_COMMAND="tier $TIER: $(join_commands "${GATE_TIER_COMMANDS[@]}")"
  RESOURCES_JSON='["test-services"]'
  gate_lock_enter "$timeout" test-services || status=$?
  case "$status" in
  0) ;;
  6) emit locked 6; return ;;
  *) emit refused 3; return ;;
  esac

  local porcelain
  porcelain="$(git status --porcelain --untracked-files=all)"
  if [[ -n "$porcelain" ]]; then
    GATE_REASON='dirty: the working tree has uncommitted or untracked changes — commit them first'
    emit dirty 7
    return
  fi

  TREE="$(gate_tree_of HEAD)" || { GATE_REASON='refused: HEAD has no tree'; emit refused 3; return; }
  RECORD="$GATE_EVIDENCE/$TREE.$TIER.json"
  LOG="$GATE_EVIDENCE/$TREE.$TIER.log"
  gate_no_symlink "$RECORD" || { emit refused 3; return; }
  gate_no_symlink "$LOG" || { emit refused 3; return; }

  # A run that finished while this one waited for the lock already proved these
  # bytes. Take it over through the one acceptance test, never a second one.
  if gate_check_record "$TIER" "$TREE"; then
    if gate_run_fresh "$TIER" "$TREE"; then
      GATE_REASON='taken over: a valid record for this tree already exists'
      emit taken-over 0
      return
    fi
    emit failed 4
    return
  fi

  local head merge_base started started_epoch log_tmp record_tmp commands='[]' failed=0 command native_status=0 quality_marker='' cache_index=0
  head="$(git rev-parse --verify HEAD)"
  merge_base="$(git merge-base HEAD origin/HEAD 2>/dev/null || true)"
  gate_is_tree "$merge_base" || merge_base=''
  started="$(gate_now)"
  started_epoch="$(date +%s)"
  log_tmp="$(umask 077 && mktemp "$GATE_EVIDENCE/.log.XXXXXX")"
  GATE_TEMP_FILES+=("$log_tmp")

  if [[ "$GATE_QUALITY_USED" == 1 ]]; then emit failed 4; return; fi
  gate_quality run "$TIER" "$head" || native_status=$?
  if [[ "$native_status" -eq 0 || "$GATE_QUALITY_USED" -eq 1 ]]; then
    quality_marker='ai-quality-gate'
    printf '%s\n' "$GATE_QUALITY_REPORT" >"$log_tmp"
    for command in "${GATE_TIER_COMMANDS[@]}"; do
      local command_status command_duration
      command_status="$(printf '%s' "$GATE_QUALITY_REPORT" | jq -r --arg id "cache-$cache_index" '.data.steps[]? | select(.id == $id) | .exit // 1' 2>/dev/null | head -1)"
      command_duration="$(printf '%s' "$GATE_QUALITY_REPORT" | jq -r --arg id "cache-$cache_index" '.data.steps[]? | select(.id == $id) | (.elapsed_ms / 1000 | floor)' 2>/dev/null | head -1)"
      [[ "$command_status" =~ ^-?[0-9]+$ ]] || command_status=1
      [[ "$command_duration" =~ ^[0-9]+$ ]] || command_duration=0
      commands="$(printf '%s' "$commands" | jq -c --arg c "$command" --argjson e "$command_status" --argjson d "$command_duration" '. + [{command: $c, exit_code: $e, duration_seconds: $d}]')"
      cache_index=$((cache_index + 1))
      if [[ "$command_status" -ne 0 ]]; then
        failed="$command_status"
        GATE_REASON="failed: AI Quality Gate rejected $(safe_display "$command")"
        break
      fi
    done
    if [[ "$failed" -eq 0 && "$native_status" -ne 0 ]]; then
      GATE_REASON='failed: AI Quality Gate rejected a fresh check'
    fi
  elif [[ "$native_status" -eq 1 ]]; then
    for command in "${GATE_TIER_COMMANDS[@]}"; do
      local command_start command_status=0
      command_start="$(date +%s)"
      printf '### %s\n' "$command" >>"$log_tmp"
      run_command "$command" "$log_tmp" || command_status=$?
      printf '### exit %s after %ss\n' "$command_status" "$(($(date +%s) - command_start))" >>"$log_tmp"
      commands="$(printf '%s' "$commands" | jq -c --arg c "$command" --argjson e "$command_status" --argjson d "$(($(date +%s) - command_start))" \
        '. + [{command: $c, exit_code: $e, duration_seconds: $d}]')"
      if [[ "$command_status" -ne 0 ]]; then
        failed="$command_status"
        GATE_REASON="failed: the gate command exited $command_status — $(safe_display "$command")"
        break
      fi
    done
  else
    GATE_REASON='refused: AI Quality Gate is unavailable for a compatible manifest'
    emit refused 3
    return
  fi

  # The record may only claim the bytes the gate actually checked. A fixer that
  # rewrote a file, or another agent that touched the tree, voids the pass.
  if [[ "$(gate_tree_of HEAD || true)" != "$TREE" || "$(git status --porcelain --untracked-files=all)" != "$porcelain" ]]; then
    [[ "$failed" -ne 0 ]] || failed=1
    GATE_REASON='failed: the working tree changed during the run — commit the change and run the gate again'
    printf '### the working tree changed during the run\n' >>"$log_tmp"
  fi

  local finished log_sum
  finished="$(gate_now)"
  log_sum="$(gate_sha256 "$log_tmp")"
  record_tmp="$(umask 077 && mktemp "$GATE_EVIDENCE/.record.XXXXXX")"
  GATE_TEMP_FILES+=("$record_tmp")
  jq -n --arg tier "$TIER" --arg tree "$TREE" --arg head "$head" --arg merge_base "$merge_base" \
    --argjson commands "$commands" --argjson environment "$(gate_fingerprint)" --arg actor "$actor" \
    --arg started "$started" --arg finished "$finished" --argjson duration "$(($(date +%s) - started_epoch))" \
    --argjson code "$failed" --arg log_sha256 "$log_sum" --arg quality "$quality_marker" \
    '{schema: 1, tier: $tier, tree: $tree, head: $head, merge_base: $merge_base, commands: $commands,
      environment: $environment, actor: $actor, started_at: $started, finished_at: $finished,
      duration_seconds: $duration, exit_code: $code, log_sha256: $log_sha256} +
      (if $quality == "" then {} else {quality_gate: $quality} end)' >"$record_tmp"

  # The log first, then the record: a record never points at a log that is not
  # there yet.
  mv -f -- "$log_tmp" "$LOG"
  mv -f -- "$record_tmp" "$RECORD"

  if [[ "$failed" -ne 0 ]]; then
    emit failed 4
    return
  fi

  if ! gate_run_fresh "$TIER" "$TREE"; then
    emit failed 4
    return
  fi

  GATE_REASON="passed: the $TIER gate passed on tree $TREE"
  emit passed 0
}

# The independent parts of the self-test, in the order they run. skills/_shared/self-test-parts.sh owns the contract:
# `--self-test <part>` runs one part, `--self-test` runs them all, and `--self-test-parts` lists them.
SELF_TEST_PARTS=(records exclusive machine resources manifest)

SELF_TEST_TMP=""
# Reached only through `trap cleanup_self_test EXIT`; ShellCheck does not credit a trap as an
# invocation (SC2317, and SC2329 in 0.11), so both are suppressed.
# shellcheck disable=SC2317,SC2329
cleanup_self_test() {
  [[ -n "$SELF_TEST_TMP" ]] && rm -rf "$SELF_TEST_TMP"
  return 0
}

# The helpers that self_test defines are called by the part functions below, which run in its scope.
# shellcheck disable=SC2329
self_test() {
  local failures=0 script only="${1:-}"
  self_test_check_part "$only" || return 2
  script="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/$PROG"
  SELF_TEST_TMP="$(mktemp -d)"
  trap cleanup_self_test EXIT
  local tmp="$SELF_TEST_TMP"
  export GATE_SELFTEST_CALLS="$tmp/calls"
  export AI_OLYMPUS_GATE_LOCK_TIMEOUT=2
  # The machine lock lives outside every repository; the self-test gets its own, so it never waits
  # for a real gate and never blocks one.
  export AI_OLYMPUS_LOCK_DIR="$tmp/machine"
  unset AI_OLYMPUS_LOCK_HELD_BY
  local MLOCK="$AI_OLYMPUS_LOCK_DIR/ai-olympus-gate.lock"

  local base='"validation": { "executables": ["vendor/bin/gate-ok", "vendor/bin/gate-fail", "vendor/bin/gate-dirty", "vendor/bin/gate-kill", "vendor/bin/gate-span", "vendor/bin/gate-barrier", "vendor/bin/gate-env", "vendor/bin/gate-hang", "vendor/bin/gate-busy", "vendor/bin/fresh-ok", "vendor/bin/fresh-fail", "vendor/bin/pwn"] }'
  # Any one of pr-gate, gate-fresh, gate-evidence opts a project into the record.
  local optin='"gate-evidence": ".claude/run/gates"'

  OUT=''
  run_in() {
    local dir="$1"
    shift
    local code
    set +e
    OUT="$(cd "$dir" && "$script" "$@" 2>/dev/null)"
    code=$?
    set -e
    return "$code"
  }

  # The condition is evaluated by the caller, `"$(<condition> && echo pass)"`, so
  # nothing here evaluates a string.
  check() {
    local label="$1" verdict="$2"
    if [[ "$verdict" == pass ]]; then
      printf 'ok    %s\n' "$label"
    else
      printf 'FAIL  %s\n' "$label" >&2
      failures=$((failures + 1))
    fi
  }

  local project="$tmp/project" code tree record
  gate_selftest_project "$project" "{ \"extra\": { \"ai-olympus\": { $base, \"gate\": [\"vendor/bin/gate-ok\"], \"gate-fresh\": [\"vendor/bin/fresh-ok\"] } } }"
  tree="$(git -C "$project" rev-parse 'HEAD^{tree}')"
  record="$project/.claude/run/gates/$tree.full.json"

  # The fixtures of the --exclusive and resource parts: a project with no gate, and a worktree of it.
  local plain="$tmp/plain" plain_worktree="$tmp/plain-worktree"
  gate_selftest_project "$plain" "{ \"extra\": { \"ai-olympus\": { $base } } }"
  git -C "$plain" worktree add -q --detach "$plain_worktree"

  # --- Helpers of the resource checks: a command waits only for a command that uses the same resource ---
  # No check below depends on how long a run takes to start. A run that must overlap another waits for a
  # file that only the other run writes, and a run that must wait is released only after it printed its wait
  # message, so a slow machine changes how long the self-test takes and never what it proves.
  #
  # A background run of the gate-barrier stub in <dir> with the resource flags after the four arguments. The
  # stub writes <signal> as it starts and waits up to 20 s for <wait_for>. `exec` makes the PID of the job
  # the PID of the wrapper, which the holder files record. The stderr of the wrapper goes to <err>.
  barrier_run() {
    local err="$1" dir="$2" signal="$3" wait_for="$4"
    shift 4
    (cd "$dir" && GATE_SELFTEST_SIGNAL="$signal" GATE_SELFTEST_WAIT_FOR="$wait_for" exec "$script" --exclusive "$@" --command 'vendor/bin/gate-barrier' >/dev/null 2>"$err") &
  }
  # Wait up to ten seconds until a file exists, or holds a text.
  wait_for_file() {
    local file="$1" text="${2:-}" tries=0
    until [[ -f "$file" && ( -z "$text" || "$(cat "$file")" == *"$text"* ) ]] || [[ "$tries" -ge 100 ]]; do
      sleep 0.1
      tries=$((tries + 1))
    done
    [[ -f "$file" && ( -z "$text" || "$(cat "$file")" == *"$text"* ) ]]
  }
  # The most stub runs that ran at the same time, from the start and end lines in the call log.
  max_running() {
    awk '/^span-start/ { n++; if (n > m) m = n } /^span-end/ { n-- } END { print m + 0 }' "$GATE_SELFTEST_CALLS"
  }
  # The lock directory a resource of the project in <dir> takes (a cpu lock takes its slot as the third argument).
  lock_of() {
    (cd "$1" && gate_resource_lock_path "$2" "${3:-1}")
  }
  # A lock directory that a live process holds: the self-test shell itself, or the process in the second argument.
  live_lock() {
    mkdir -p "$1"
    printf 'PID=%s\nSTARTED=%s\nSTARTED_EPOCH=%s\n' "${2:-$$}" "$(gate_now)" "$(date +%s)" >"$1/holder"
  }
  # Run A holds its locks and waits for a file that only run B writes. B starts after A holds, and finishes at
  # once. The check passes when A saw the file, so B ran while A held its locks. A run that B had to wait for
  # never writes it, and A ends after its 20 s wait without seeing it.
  #   overlap_of <dir A> "<flags A>" <dir B> "<flags B>"
  overlap_of() {
    local -a flags_a flags_b
    local pid_a pid_b
    read -r -a flags_a <<<"$2"
    read -r -a flags_b <<<"$4"
    rm -f "$tmp/barrier.a" "$tmp/barrier.b"
    : >"$GATE_SELFTEST_CALLS"
    barrier_run "$tmp/overlap-a.err" "$1" "$tmp/barrier.a" "$tmp/barrier.b" ${flags_a[@]+"${flags_a[@]}"}
    pid_a=$!
    wait_for_file "$tmp/barrier.a" || true
    barrier_run "$tmp/overlap-b.err" "$3" "$tmp/barrier.b" '' ${flags_b[@]+"${flags_b[@]}"}
    pid_b=$!
    wait "$pid_a" || true
    wait "$pid_b" || true
    [[ "$(gate_selftest_calls barrier-met)" -eq 1 && "$(gate_selftest_calls span-start)" -eq 2 && "$(sed -n '1,2p' "$GATE_SELFTEST_CALLS" | grep -c '^span-start')" -eq 2 ]]
  }
  # Run A holds its locks until the self-test releases it. B starts after A holds, and must wait: the self-test
  # releases A only after B printed its wait message. The check passes when B ran after A ended.
  #   serial_of <dir A> "<flags A>" <dir B> "<flags B>"
  serial_of() {
    local -a flags_a flags_b
    local pid_a pid_b waited=0
    read -r -a flags_a <<<"$2"
    read -r -a flags_b <<<"$4"
    rm -f "$tmp/barrier.a" "$tmp/barrier.release"
    : >"$GATE_SELFTEST_CALLS"
    barrier_run "$tmp/serial-a.err" "$1" "$tmp/barrier.a" "$tmp/barrier.release" ${flags_a[@]+"${flags_a[@]}"}
    pid_a=$!
    wait_for_file "$tmp/barrier.a" || true
    barrier_run "$tmp/serial-b.err" "$3" '' '' ${flags_b[@]+"${flags_b[@]}"}
    pid_b=$!
    wait_for_file "$tmp/serial-b.err" 'waiting for the' && waited=1
    : >"$tmp/barrier.release"
    wait "$pid_a" || true
    wait "$pid_b" || true
    [[ "$waited" -eq 1 && "$(grep '^span' "$GATE_SELFTEST_CALLS" | tr '\n' ' ')" == 'span-start span-end span-start span-end ' ]]
  }

  self_test_run_parts "$only"

  if [[ "$failures" -gt 0 ]]; then
    echo "run-gate self-test: $failures failure(s)" >&2
    return 4
  fi
  echo 'run-gate self-test: PASS'
  return 0
}

# The gate record, its take-over, one gate run per tree, the machine lock, and the lock across worktrees.
# Reads the helpers and counters of self_test, which calls it.
self_test_records() {
  # --- A passing run writes the record and the log ----------------------------
  code=0; run_in "$project" --tier full --actor donatello || code=$?
  check 'a passing gate writes a record and a log' \
    "$([[ "$code" -eq 0 && -f "$record" && -f "${record%.json}.log" ]] && echo pass)"
  check 'the record carries tier, tree, head, commands, environment, actor, times, exit, log hash' \
    "$(jq -e --arg t "$tree" --arg h "$(git -C "$project" rev-parse HEAD)" ".tier == \"full\" and .tree == \$t and .head == \$h and .commands[0].command == \"vendor/bin/gate-ok\" and .commands[0].exit_code == 0 and (.commands[0].duration_seconds | type == \"number\") and (.environment.php | type == \"string\") and .actor == \"donatello\" and (.started_at | length) == 20 and (.finished_at | length) == 20 and .exit_code == 0" "$record" >/dev/null && echo pass)"
  check 'the log hash in the record matches the log' \
    "$([[ "$(jq -r .log_sha256 "$record")" == "$(gate_sha256 "${record%.json}.log")" ]] && echo pass)"
  check 'the evidence directory is 0700 and its files are 0600' \
    "$([[ "$(gate_selftest_mode "$project/.claude/run/gates")" == 700 && "$(gate_selftest_mode "$record")" == 600 && "$(gate_selftest_mode "${record%.json}.log")" == 600 ]] && echo pass)"
  check 'gate-fresh runs after a passing gate and never enters the record' \
    "$([[ "$(gate_selftest_calls fresh-ok)" -eq 1 ]] && ! grep -q fresh "$record" && echo pass)"
  check 'the lock is released after the run' "$([[ ! -e "$MLOCK" ]] && echo pass)"

  # --- The record carries no environment value outside the fingerprint ---------
  local secret_record
  rm -f "$record"
  export GATE_SELFTEST_SECRET='hunter2-secret'
  run_in "$project" --tier full --actor 'bad actor;rm' || true
  unset GATE_SELFTEST_SECRET
  secret_record="$(cat "$record")"
  check 'the record carries no environment value and no unvalidated actor' \
    "$([[ "$secret_record" != *hunter2* && "$secret_record" != *"bad actor"* ]] && jq -e --arg re '^[A-Za-z0-9._-]{1,64}$' '.actor == "unknown" and (.actor | test($re))' "$record" >/dev/null && echo pass)"

  # --- A second run on the same tree takes the result over ---------------------
  : >"$GATE_SELFTEST_CALLS"
  code=0; run_in "$project" --tier full || code=$?
  check 'a second run on the same tree takes the result over' \
    "$([[ "$code" -eq 0 && "$(gate_selftest_calls gate-ok)" -eq 0 && "$(printf "%s" "$OUT" | jq -r .status)" == taken-over && "$(gate_selftest_calls fresh-ok)" -eq 1 ]] && echo pass)"

  gate_selftest_manifest "$project" "{ \"extra\": { \"ai-olympus\": { $base, \"gate\": [\"vendor/bin/gate-ok\", \"vendor/bin/gate-ok again\"], \"gate-fresh\": [\"vendor/bin/fresh-ok\"] } } }"
  : >"$GATE_SELFTEST_CALLS"
  code=0; run_in "$project" --tier full || code=$?
  check 'a record of other commands is not taken over' \
    "$([[ "$code" -eq 0 && "$(gate_selftest_calls gate-ok)" -eq 2 && "$(printf "%s" "$OUT" | jq -r .status)" == passed ]] && echo pass)"

  # --- Concurrency: one tree, one gate run --------------------------------------
  rm -f "$record"
  : >"$GATE_SELFTEST_CALLS"
  local first second first_code=0 second_code=0
  export AI_OLYMPUS_GATE_LOCK_TIMEOUT=30
  (cd "$project" && GATE_SELFTEST_SLEEP=2 "$script" --tier full >"$tmp/first.json" 2>/dev/null) &
  first=$!
  sleep 0.5
  (cd "$project" && GATE_SELFTEST_SLEEP=2 "$script" --tier full >"$tmp/second.json" 2>/dev/null) &
  second=$!
  wait "$first" || first_code=$?
  wait "$second" || second_code=$?
  export AI_OLYMPUS_GATE_LOCK_TIMEOUT=2
  check 'concurrent runs on one tree run the gate once' \
    "$([[ "$first_code" -eq 0 && "$second_code" -eq 0 && "$(gate_selftest_calls "gate-ok again")" -eq 1 && "$(jq -r .status "$tmp/second.json")" == taken-over ]] && echo pass)"

  # --- The lock -----------------------------------------------------------------
  rm -f "$record"
  : >"$GATE_SELFTEST_CALLS"
  mkdir -p "$MLOCK"
  printf 'PID=%s\nSTARTED=%s\nSTARTED_EPOCH=%s\n' "$$" "$(gate_now)" "$(date +%s)" >"$MLOCK/holder"
  code=0; run_in "$project" --tier full || code=$?
  check 'a live lock holder times out without running the gate' \
    "$([[ "$code" -eq 6 && "$(gate_selftest_calls gate-ok)" -eq 0 && -d "$MLOCK" ]] && echo pass)"

  local dead
  dead="$(gate_selftest_dead_pid)"
  printf 'PID=%s\nSTARTED=%s\nSTARTED_EPOCH=%s\n' "$dead" "$(gate_now)" "$(date +%s)" >"$MLOCK/holder"
  code=0; run_in "$project" --tier full || code=$?
  check 'a lock left by a dead holder is reclaimed' \
    "$([[ "$code" -eq 0 && "$(gate_selftest_calls gate-ok)" -eq 2 && ! -e "$MLOCK" ]] && echo pass)"

  # Release the fixture lock after a real EEXIST error, before the waiter can inspect its path.
  local race_attempt
  mkdir -p "$tmp/mkdir-race-bin"
  cat >"$tmp/mkdir-race-bin/mkdir" <<'SH'
#!/usr/bin/env bash
expected_lock_dir="$(cd "$AI_OLYMPUS_LOCK_DIR" && pwd -P)" || exit 1
if [[ "$#" -eq 2 && "$1" == -- && "$2" == "$expected_lock_dir/ai-olympus-gate.lock" ]]; then
  attempt=0
  [[ ! -f "$AI_OLYMPUS_LOCK_DIR/mkdir-race-attempts" ]] || read -r attempt <"$AI_OLYMPUS_LOCK_DIR/mkdir-race-attempts"
  attempt=$((attempt + 1))
  printf '%s\n' "$attempt" >"$AI_OLYMPUS_LOCK_DIR/mkdir-race-attempts"
  if [[ "$attempt" -eq "$GATE_SELFTEST_MKDIR_RACE_AT" ]]; then
    [[ -d "$2" ]] || /bin/mkdir -- "$2" || exit 1
    code=0
    /bin/mkdir "$@" || code=$?
    rmdir -- "$2" || exit 1
    : >"$AI_OLYMPUS_LOCK_DIR/mkdir-race-released"
    exit "$code"
  fi
fi
exec /bin/mkdir "$@"
SH
  chmod +x "$tmp/mkdir-race-bin/mkdir"
  for race_attempt in 1 2; do
    rm -f "$AI_OLYMPUS_LOCK_DIR/mkdir-race-attempts" "$AI_OLYMPUS_LOCK_DIR/mkdir-race-released"
    mkdir -p "$MLOCK"
    if [[ "$race_attempt" -eq 2 ]]; then
      dead="$(gate_selftest_dead_pid)"
      printf 'PID=%s\nSTARTED_EPOCH=%s\n' "$dead" "$(date +%s)" >"$MLOCK/holder"
    fi
    : >"$GATE_SELFTEST_CALLS"
    code=0
    PATH="$tmp/mkdir-race-bin:$PATH" GATE_SELFTEST_MKDIR_RACE_AT="$race_attempt" run_in "$project" --exclusive --command 'vendor/bin/gate-ok' || code=$?
    check "a lock released after EEXIST on mkdir attempt $race_attempt is acquired without a false refusal" \
      "$([[ "$code" -eq 0 && "$(jq -r .status <<<"$OUT")" == passed && -f "$AI_OLYMPUS_LOCK_DIR/mkdir-race-released" && ! -e "$MLOCK" && "$(gate_selftest_calls gate-ok)" -eq 1 ]] && echo pass)"
  done

  # A usable machine directory can still deny creating a resource lock in it. That is not a busy slot.
  local refused_lock
  refused_lock="$(gate_resource_lock_path cpu 1)"
  : >"$GATE_SELFTEST_CALLS"
  chmod 500 "$AI_OLYMPUS_LOCK_DIR"
  code=0; run_in "$project" --exclusive --resource cpu --command 'vendor/bin/gate-ok' || code=$?
  chmod 700 "$AI_OLYMPUS_LOCK_DIR"
  check 'a failed lock mkdir with no lock directory is refused without running the command' \
    "$([[ "$code" -eq 3 && "$(jq -r .status <<<"$OUT")" == refused && "$(jq -r .reason <<<"$OUT")" == *'cannot create lock directory'* && ! -e "$refused_lock" && "$(gate_selftest_calls gate-ok)" -eq 0 ]] && echo pass)"

  # The probe reads a holder silently: a holder that cannot be read is inconclusive, and the probe prints nothing.
  local probe_dir="$tmp/probe-unread" probe_err probe_code
  mkdir -p "$probe_dir"
  printf 'PID=%s\nSTARTED_EPOCH=%s\n' "$dead" "$(date +%s)" >"$probe_dir/holder"
  chmod 000 "$probe_dir/holder"
  probe_code=0
  probe_err="$(gate_lock_is_stale "$probe_dir" 2>&1)" || probe_code=$?
  chmod 600 "$probe_dir/holder"
  check 'a holder that cannot be read counts as live and the probe prints nothing' \
    "$([[ "$probe_code" -ne 0 && -z "$probe_err" ]] && echo pass)"

  # --- One gate on the whole machine: the lock is shared by every worktree ------
  local worktree="$tmp/worktree" spans
  git -C "$project" worktree add -q --detach "$worktree"
  gate_selftest_manifest "$project" "{ \"extra\": { \"ai-olympus\": { $base, $optin, \"gate\": [\"vendor/bin/gate-span\"] } } }"

  mkdir -p "$MLOCK"
  printf 'PID=%s\nSTARTED=%s\nSTARTED_EPOCH=%s\n' "$$" "$(gate_now)" "$(date +%s)" >"$MLOCK/holder"
  : >"$GATE_SELFTEST_CALLS"
  code=0; run_in "$worktree" --tier full || code=$?
  check 'a live holder in one worktree blocks the gate of another worktree' \
    "$([[ "$code" -eq 6 && "$(gate_selftest_calls span-start)" -eq 0 ]] && echo pass)"
  rm -rf "$MLOCK"

  : >"$GATE_SELFTEST_CALLS"
  export AI_OLYMPUS_GATE_LOCK_TIMEOUT=30
  first_code=0; second_code=0
  (cd "$project" && GATE_SELFTEST_SLEEP=2 "$script" --tier full >/dev/null 2>&1) &
  first=$!
  sleep 0.5
  (cd "$worktree" && GATE_SELFTEST_SLEEP=2 "$script" --tier full >/dev/null 2>&1) &
  second=$!
  wait "$first" || first_code=$?
  wait "$second" || second_code=$?
  export AI_OLYMPUS_GATE_LOCK_TIMEOUT=2
  spans="$(grep '^span' "$GATE_SELFTEST_CALLS" | tr '\n' ' ')"
  check 'two worktrees of one repository never run the gate at the same time' \
    "$([[ "$first_code" -eq 0 && "$second_code" -eq 0 && "$spans" == 'span-start span-end span-start span-end ' ]] && echo pass)"

  mkdir -p "$MLOCK"
  dead="$(gate_selftest_dead_pid)"
  printf 'PID=%s\nSTARTED=%s\nSTARTED_EPOCH=%s\n' "$dead" "$(gate_now)" "$(date +%s)" >"$MLOCK/holder"
  : >"$GATE_SELFTEST_CALLS"
  rm -rf "$worktree/.claude/run/gates"
  code=0; run_in "$worktree" --tier full || code=$?
  check 'a lock left by a dead holder in another worktree is reclaimed' \
    "$([[ "$code" -eq 0 && "$(gate_selftest_calls span-start)" -eq 1 && ! -e "$MLOCK" ]] && echo pass)"
}

# --exclusive: a command the manifest does not name, the reclaim of a dead holder, and the usage errors.
# Reads the helpers and counters of self_test, which calls it.
self_test_exclusive() {
  local first second first_code=0 second_code=0 spans dead
  # --- --exclusive serialises a command the manifest does not name ---------------
  : >"$GATE_SELFTEST_CALLS"
  code=0; run_in "$plain" --tier full || code=$?
  check 'a manifest without a gate exits 5 and --exclusive is the route that still serialises' "$([[ "$code" -eq 5 ]] && echo pass)"

  local hint_err="$tmp/hint.err" hint_code=0
  git -C "$plain" symbolic-ref --delete refs/remotes/origin/HEAD
  (cd "$plain" && "$script" --tier full >/dev/null 2>"$hint_err") || hint_code=$?
  check 'an unresolved default branch exits 5 and names the repair command once on stderr' \
    "$([[ "$hint_code" -eq 5 && "$(grep -c 'run: git remote set-head origin --auto' "$hint_err")" -eq 1 ]] && echo pass)"
  git -C "$plain" symbolic-ref refs/remotes/origin/HEAD refs/remotes/origin/master
  hint_code=0
  (cd "$plain" && "$script" --tier full >/dev/null 2>"$hint_err") || hint_code=$?
  check 'a resolved default branch prints no repair hint' \
    "$([[ "$hint_code" -eq 5 && ! -s "$hint_err" ]] && echo pass)"

  code=0; run_in "$plain" --exclusive --command 'vendor/bin/gate-ok one' --command 'vendor/bin/gate-ok two' || code=$?
  check '--exclusive runs every command in order and releases the lock' \
    "$([[ "$code" -eq 0 && "$(gate_selftest_calls gate-ok)" -eq 2 && "$(printf '%s' "$OUT" | jq -r .status)" == passed && ! -e "$MLOCK" ]] && echo pass)"

  : >"$GATE_SELFTEST_CALLS"
  export AI_OLYMPUS_GATE_LOCK_TIMEOUT=30
  first_code=0; second_code=0
  (cd "$plain" && GATE_SELFTEST_SLEEP=2 "$script" --exclusive --command 'vendor/bin/gate-span' >/dev/null 2>&1) &
  first=$!
  sleep 0.5
  (cd "$plain_worktree" && GATE_SELFTEST_SLEEP=2 "$script" --exclusive --command 'vendor/bin/gate-span' >/dev/null 2>&1) &
  second=$!
  wait "$first" || first_code=$?
  wait "$second" || second_code=$?
  export AI_OLYMPUS_GATE_LOCK_TIMEOUT=2
  spans="$(grep '^span' "$GATE_SELFTEST_CALLS" | tr '\n' ' ')"
  check '--exclusive in two worktrees never overlaps' \
    "$([[ "$first_code" -eq 0 && "$second_code" -eq 0 && "$spans" == 'span-start span-end span-start span-end ' ]] && echo pass)"

  : >"$GATE_SELFTEST_CALLS"
  # Two waiters meet one dead holder: exactly one of them may reclaim the lock, or two gates
  # run at once. The race window is a few microseconds wide, so the test widens it. The slow
  # waiter reads the dead holder and then stalls one second before it removes the lock. The
  # fast waiter starts half a second later, reads the same dead holder, reclaims the lock, and
  # takes it. Without a guard the slow waiter then removes the fast waiter's live lock.
  mkdir -p "$MLOCK"
  dead="$(gate_selftest_dead_pid)"
  printf 'PID=%s\nSTARTED=%s\nSTARTED_EPOCH=%s\n' "$dead" "$(gate_now)" "$(date +%s)" >"$MLOCK/holder"
  : >"$GATE_SELFTEST_CALLS"
  cat >"$tmp/reclaimer.sh" <<'RECLAIMER'
#!/usr/bin/env bash
set -euo pipefail
dir="$1" role="$2" lib="$3"
# shellcheck source=/dev/null
. "$lib"
if [[ "$role" == slow ]]; then
  rm() {
    sleep 1
    command rm "$@"
  }
else
  sleep 0.5
fi
cd "$dir"
gate_lock_acquire 30 || exit 1
echo 'held-start' >>"$GATE_SELFTEST_CALLS"
sleep 2
echo 'held-end' >>"$GATE_SELFTEST_CALLS"
gate_cleanup
RECLAIMER
  bash "$tmp/reclaimer.sh" "$plain" slow "$(dirname "$script")/gate-record.sh" 2>/dev/null &
  first=$!
  bash "$tmp/reclaimer.sh" "$plain_worktree" fast "$(dirname "$script")/gate-record.sh" 2>/dev/null &
  second=$!
  wait "$first" || true
  wait "$second" || true
  spans="$(grep '^held' "$GATE_SELFTEST_CALLS" | tr '\n' ' ')"
  check 'two waiters after a dead holder never hold the gate lock at once' \
    "$([[ "$spans" == 'held-start held-end held-start held-end ' ]] && echo pass)"
  check 'the reclaim sub-lock is gone after the waiters finish' \
    "$([[ ! -e "$MLOCK.reclaim" && ! -e "$MLOCK" ]] && echo pass)"

  # A waiter killed inside the reclaim must not block every later reclaim. Its reclaim
  # directory is cleared because its holder is dead, and the directory is brand new: the
  # clear-out is a death check, not an age check.
  local reclaim="$MLOCK.reclaim" main_lock="$MLOCK"
  mkdir -p "$main_lock" "$reclaim"
  dead="$(gate_selftest_dead_pid)"
  printf 'PID=%s\nSTARTED=%s\nSTARTED_EPOCH=%s\n' "$dead" "$(gate_now)" "$(date +%s)" >"$main_lock/holder"
  printf 'PID=%s\nSTARTED=%s\nSTARTED_EPOCH=%s\n' "$dead" "$(gate_now)" "$(date +%s)" >"$reclaim/holder"
  : >"$GATE_SELFTEST_CALLS"
  code=0; run_in "$plain" --exclusive --command 'vendor/bin/gate-ok' || code=$?
  check 'a reclaim lock left by a killed waiter is cleared and the dead holder is reclaimed' \
    "$([[ "$code" -eq 0 && "$(gate_selftest_calls gate-ok)" -eq 1 && ! -e "$reclaim" ]] && echo pass)"

  # A waiter that is stopped, not dead, keeps its reclaim lock however old the directory is.
  mkdir -p "$main_lock" "$reclaim"
  dead="$(gate_selftest_dead_pid)"
  printf 'PID=%s\nSTARTED=%s\nSTARTED_EPOCH=%s\n' "$dead" "$(gate_now)" "$(date +%s)" >"$main_lock/holder"
  gate_holder_text >"$reclaim/holder"
  touch -t 200001010000 "$reclaim" "$reclaim/holder"
  : >"$GATE_SELFTEST_CALLS"
  code=0; run_in "$plain" --exclusive --command 'vendor/bin/gate-ok' || code=$?
  check 'a reclaim lock with a live holder survives however old it is and the gate times out' \
    "$([[ "$code" -eq 6 && "$(gate_selftest_calls gate-ok)" -eq 0 && -f "$reclaim/holder" && -d "$main_lock" ]] && echo pass)"
  rm -rf "$reclaim"

  # The window between the mkdir and the holder file: a fresh empty directory is live.
  mkdir -p "$reclaim"
  : >"$GATE_SELFTEST_CALLS"
  code=0; run_in "$plain" --exclusive --command 'vendor/bin/gate-ok' || code=$?
  check 'a fresh reclaim directory without a holder file is live and the gate times out' \
    "$([[ "$code" -eq 6 && "$(gate_selftest_calls gate-ok)" -eq 0 && -d "$reclaim" ]] && echo pass)"

  # The same directory past the grace belongs to a waiter killed in that window.
  touch -t 200001010000 "$reclaim"
  code=0; run_in "$plain" --exclusive --command 'vendor/bin/gate-ok' || code=$?
  check 'a reclaim directory without a holder file past the grace is cleared and the dead holder is reclaimed' \
    "$([[ "$code" -eq 0 && "$(gate_selftest_calls gate-ok)" -eq 1 && ! -e "$reclaim" && ! -e "$main_lock" ]] && echo pass)"

  : >"$GATE_SELFTEST_CALLS"
  code=0; run_in "$plain" --exclusive --command 'vendor/bin/gate-fail' --command 'vendor/bin/gate-ok' || code=$?
  check '--exclusive stops at the first failing command with exit 4' \
    "$([[ "$code" -eq 4 && "$(gate_selftest_calls gate-ok)" -eq 0 && ! -e "$MLOCK" ]] && echo pass)"

  code=0; run_in "$plain" --exclusive --command 'composer build; touch pwned' || code=$?
  check '--exclusive refuses a chained command and never runs it' "$([[ "$code" -eq 3 && ! -e "$plain/pwned" ]] && echo pass)"

  mkdir -p "$MLOCK"
  printf 'PID=%s\nSTARTED=%s\nSTARTED_EPOCH=%s\n' "$$" "$(gate_now)" "$(date +%s)" >"$MLOCK/holder"
  : >"$GATE_SELFTEST_CALLS"
  code=0; run_in "$plain_worktree" --exclusive --command 'vendor/bin/gate-ok' || code=$?
  check '--exclusive waits for a live holder and exits 6 past the timeout without running' \
    "$([[ "$code" -eq 6 && "$(gate_selftest_calls gate-ok)" -eq 0 ]] && echo pass)"
  rm -rf "$MLOCK"

  code=0; run_in "$plain" --exclusive || code=$?
  check '--exclusive without a command is a usage error' "$([[ "$code" -eq 1 ]] && echo pass)"
  code=0; run_in "$plain" --exclusive --tier full --command 'vendor/bin/gate-ok' || code=$?
  check '--exclusive together with --tier is a usage error' "$([[ "$code" -eq 1 ]] && echo pass)"
}

# One lock for the whole machine across projects, the targeted checks, and the lock of each resource and the CPU
# slots. Reads the helpers and counters of self_test, which calls it.
self_test_machine() {
  local first second first_code=0 second_code=0 spans
  # --- One lock for the whole machine: two projects, and the targeted checks ------------
  : >"$GATE_SELFTEST_CALLS"
  export AI_OLYMPUS_GATE_LOCK_TIMEOUT=30
  first_code=0; second_code=0
  (cd "$plain" && GATE_SELFTEST_SLEEP=2 "$script" --exclusive --command 'vendor/bin/gate-span' >/dev/null 2>&1) &
  first=$!
  sleep 0.5
  (cd "$project" && GATE_SELFTEST_SLEEP=2 "$script" --exclusive --command 'vendor/bin/gate-span' >/dev/null 2>&1) &
  second=$!
  wait "$first" || first_code=$?
  wait "$second" || second_code=$?
  export AI_OLYMPUS_GATE_LOCK_TIMEOUT=2
  spans="$(grep '^span' "$GATE_SELFTEST_CALLS" | tr '\n' ' ')"
  check 'two different projects share one lock and never overlap' \
    "$([[ "$first_code" -eq 0 && "$second_code" -eq 0 && "$spans" == 'span-start span-end span-start span-end ' && ! -e "$plain/.git/ai-olympus-gate.lock" && ! -e "$project/.git/ai-olympus-gate.lock" ]] && echo pass)"

  # A targeted check is a heavy command too: run-validation.sh waits for a running gate.
  local validator manifest_file="$tmp/targeted.json"
  validator="$(dirname "$script")/run-validation.sh"
  printf '{"head_sha":"%s","tests":["vendor/bin/gate-span"]}\n' "$(git -C "$project" rev-parse HEAD)" >"$manifest_file"
  : >"$GATE_SELFTEST_CALLS"
  export AI_OLYMPUS_GATE_LOCK_TIMEOUT=30
  first_code=0; second_code=0
  (cd "$plain" && GATE_SELFTEST_SLEEP=2 "$script" --exclusive --command 'vendor/bin/gate-span' >/dev/null 2>&1) &
  first=$!
  sleep 0.5
  (cd "$project" && GATE_SELFTEST_SLEEP=2 "$validator" --manifest "$manifest_file" --logs "$tmp/targeted-logs" >/dev/null 2>&1) &
  second=$!
  wait "$first" || first_code=$?
  wait "$second" || second_code=$?
  export AI_OLYMPUS_GATE_LOCK_TIMEOUT=2
  spans="$(grep '^span' "$GATE_SELFTEST_CALLS" | tr '\n' ' ')"
  check 'a targeted check waits for a running gate of another project' \
    "$([[ "$first_code" -eq 0 && "$second_code" -eq 0 && "$spans" == 'span-start span-end span-start span-end ' ]] && echo pass)"

  mkdir -p "$MLOCK"
  printf 'PID=%s\nSTARTED=%s\nSTARTED_EPOCH=%s\n' "$$" "$(gate_now)" "$(date +%s)" >"$MLOCK/holder"
  : >"$GATE_SELFTEST_CALLS"
  code=0; (cd "$project" && "$validator" --manifest "$manifest_file" --logs "$tmp/targeted-logs" >"$tmp/targeted.out" 2>/dev/null) || code=$?
  check 'a targeted check behind a live holder exits 6 as locked and runs nothing' \
    "$([[ "$code" -eq 6 && "$(gate_selftest_calls span-start)" -eq 0 && "$(jq -r .status "$tmp/targeted.out")" == locked ]] && echo pass)"
  rm -rf "$MLOCK"

  local fresh="$tmp/fresh-clone" one_slot="$tmp/one-slot"
  git clone -q "$plain" "$fresh"
  gate_selftest_project "$one_slot" "{ \"extra\": { \"ai-olympus\": { $base, \"lock\": { \"cpu-slots\": 1 } } } }"
  export AI_OLYMPUS_GATE_LOCK_TIMEOUT=30

  check 'two test runs of different projects run at the same time' \
    "$(overlap_of "$plain" '--resource test-services' "$project" '--resource test-services' && echo pass)"
  check 'two test runs of one project never run at the same time, whatever the worktree' \
    "$(serial_of "$plain" '--resource test-services' "$plain_worktree" '--resource test-services' && echo pass)"
  check 'a dependency install in a fresh clone does not wait for a test run in another checkout' \
    "$(overlap_of "$plain" '--resource test-services' "$fresh" '--resource checkout' && echo pass)"
  check 'two installs in one checkout never run at the same time' \
    "$(serial_of "$plain" '--resource checkout' "$plain" '--resource checkout' && echo pass)"
  check 'the manifest key lock.cpu-slots sets the size of the semaphore' \
    "$(serial_of "$one_slot" '--resource cpu' "$one_slot" '--resource cpu' && echo pass)"
  local one_slot_other="$tmp/one-slot-other"
  gate_selftest_project "$one_slot_other" "{ \"extra\": { \"ai-olympus\": { $base, \"lock\": { \"cpu-slots\": 1 } } } }"
  check 'every heavy command takes a CPU slot: with one slot, test runs of two projects never run at the same time' \
    "$(serial_of "$one_slot" '--resource test-services' "$one_slot_other" '--resource test-services' && echo pass)"
  check 'every heavy command takes a CPU slot: with one slot, an install waits for a CPU-only tool of another project' \
    "$(serial_of "$one_slot" '--resource cpu' "$one_slot_other" '--resource checkout' && echo pass)"
  check 'a CPU-only tool does not wait for a test run' \
    "$(overlap_of "$plain" '--resource test-services' "$project" '--resource cpu' && echo pass)"
  check 'an undeclared command waits for a declared one of any project' \
    "$(serial_of "$plain" '--resource test-services' "$project" '' && echo pass)"
  check 'a declared command waits for an undeclared one and the machine-wide lock stays exclusive' \
    "$(serial_of "$project" '' "$plain" '--resource cpu' && echo pass)"

  # Two CPU runs hold both slots; the third waits for a slot and runs after they end.
  local pid_c1 pid_c2 pid_c3 cpu_waited=0 cpu_running_at_wait
  rm -f "$tmp/barrier.c1" "$tmp/barrier.c2" "$tmp/barrier.release"
  : >"$GATE_SELFTEST_CALLS"
  barrier_run "$tmp/c1.err" "$plain" "$tmp/barrier.c1" "$tmp/barrier.release" --resource cpu
  pid_c1=$!
  barrier_run "$tmp/c2.err" "$project" "$tmp/barrier.c2" "$tmp/barrier.release" --resource cpu
  pid_c2=$!
  wait_for_file "$tmp/barrier.c1" || true
  wait_for_file "$tmp/barrier.c2" || true
  barrier_run "$tmp/c3.err" "$plain_worktree" '' '' --resource cpu
  pid_c3=$!
  wait_for_file "$tmp/c3.err" 'waiting for the cpu slot 1 lock' && cpu_waited=1
  cpu_running_at_wait="$(max_running)"
  : >"$tmp/barrier.release"
  wait "$pid_c1" || true
  wait "$pid_c2" || true
  wait "$pid_c3" || true
  check 'at most two CPU-only tools run at once and the second slot is used' \
    "$([[ "$cpu_waited" -eq 1 && "$cpu_running_at_wait" -eq 2 && "$(max_running)" -eq 2 && "$(gate_selftest_calls span-end)" -eq 3 ]] && echo pass)"
}

# The fixed order of the resource locks, the locks a parent holds for its command, the test-services lock of a
# project, and the reclaim of each kind of lock. Reads the helpers and counters of self_test, which calls it.
self_test_resources() {
  local holder_pid dead
  export AI_OLYMPUS_GATE_LOCK_TIMEOUT=30
  # The fixed order: checkout, then test-services, then a CPU slot, whatever the order of the flags. Each case
  # waits for the wait message of the run before it reads the locks it holds.
  local svc chk cpu1
  svc="$(lock_of "$plain" test-services)"
  chk="$(lock_of "$plain" checkout)"
  cpu1="$(lock_of "$plain" cpu 1)"
  live_lock "$svc"
  : >"$GATE_SELFTEST_CALLS"
  barrier_run "$tmp/order-1.err" "$plain" '' '' --resource cpu --resource test-services --resource checkout
  holder_pid=$!
  wait_for_file "$tmp/order-1.err" 'waiting for the test-services lock' || true
  check 'a run takes checkout first, then waits for the test services, and holds no CPU slot yet' \
    "$([[ -d "$chk" && "$(gate_file_field "$chk/holder" PID)" == "$holder_pid" && ! -e "$cpu1" && "$(gate_selftest_calls span-start)" -eq 0 ]] && echo pass)"
  rm -rf "$svc"
  code=0; wait "$holder_pid" || code=$?
  check 'the run finishes once the test services are free and releases all three locks' \
    "$([[ "$code" -eq 0 && "$(gate_selftest_calls span-end)" -eq 1 && ! -e "$chk" && ! -e "$svc" && ! -e "$cpu1" ]] && echo pass)"

  live_lock "$chk"
  : >"$GATE_SELFTEST_CALLS"
  barrier_run "$tmp/order-2.err" "$plain" '' '' --resource cpu --resource test-services --resource checkout
  holder_pid=$!
  wait_for_file "$tmp/order-2.err" 'waiting for the checkout lock' || true
  check 'a run that waits for the checkout holds neither the test services nor a CPU slot' \
    "$([[ ! -e "$svc" && ! -e "$cpu1" ]] && echo pass)"
  rm -rf "$chk"
  wait "$holder_pid" || true
  rm -rf "$svc" "$chk"

  # A declared run never keeps a lock a machine-wide run would have to wait for.
  live_lock "$MLOCK"
  : >"$GATE_SELFTEST_CALLS"
  barrier_run "$tmp/order-3.err" "$plain" '' '' --resource checkout --resource test-services
  holder_pid=$!
  wait_for_file "$tmp/order-3.err" 'waiting for the machine lock' || true
  check 'a declared run waits for a machine-wide holder without holding any of its own locks' \
    "$([[ ! -e "$chk" && ! -e "$svc" && "$(gate_selftest_calls span-start)" -eq 0 ]] && echo pass)"
  rm -rf "$MLOCK"
  wait "$holder_pid" || true

  export AI_OLYMPUS_GATE_LOCK_TIMEOUT=2
  live_lock "$svc"
  : >"$GATE_SELFTEST_CALLS"
  code=0; (cd "$plain" && "$script" --exclusive --resource test-services --command 'vendor/bin/gate-ok' >"$tmp/res.json" 2>"$tmp/res.err") || code=$?
  check 'a run behind a live holder of its resource exits 6 and names the resource in the reason and the wait message' \
    "$([[ "$code" -eq 6 && "$(gate_selftest_calls gate-ok)" -eq 0 && "$(jq -r .reason "$tmp/res.json")" == *"the test-services lock is held by PID "* && "$(cat "$tmp/res.err")" == *"waiting for the test-services lock, held by PID "* && "$(jq -c .resources "$tmp/res.json")" == '["test-services"]' ]] && echo pass)"
  code=0; (cd "$plain" && "$script" --exclusive --command 'vendor/bin/gate-ok' >"$tmp/res.json" 2>/dev/null) || code=$?
  check 'an undeclared command behind a declared holder exits 6, names its resource, and gives its own lock back' \
    "$([[ "$code" -eq 6 && "$(gate_selftest_calls gate-ok)" -eq 0 && "$(jq -r .reason "$tmp/res.json")" == *"the test-services lock is held by PID "* && ! -e "$MLOCK" ]] && echo pass)"
  code=0; (cd "$project" && "$script" --exclusive --resource cpu --command 'vendor/bin/gate-ok' >/dev/null 2>&1) || code=$?
  check 'a run of another resource does not wait for a lock it does not use' "$([[ "$code" -eq 0 && "$(gate_selftest_calls gate-ok)" -eq 1 ]] && echo pass)"
  : >"$GATE_SELFTEST_CALLS"
  code=0; (cd "$plain" && AI_OLYMPUS_LOCK_HELD_BY="$$" "$script" --exclusive --resource test-services --command 'vendor/bin/gate-ok' >/dev/null 2>&1) || code=$?
  check 'a command a holder started runs under the locks of that holder' "$([[ "$code" -eq 0 && "$(gate_selftest_calls gate-ok)" -eq 1 ]] && echo pass)"
  rm -rf "$svc"
  live_lock "$MLOCK"
  : >"$GATE_SELFTEST_CALLS"
  code=0; (cd "$plain" && "$script" --exclusive --resource checkout --command 'vendor/bin/gate-ok' >"$tmp/res.json" 2>/dev/null) || code=$?
  check 'a declared run behind a machine-wide holder exits 6 and names the machine lock' \
    "$([[ "$code" -eq 6 && "$(gate_selftest_calls gate-ok)" -eq 0 && "$(jq -r .reason "$tmp/res.json")" == *"the machine lock is held by PID "* && ! -e "$chk" ]] && echo pass)"
  rm -rf "$MLOCK"

  # A command that a holder started runs under the locks that holder holds, and takes the others after them.
  live_lock "$svc"
  : >"$GATE_SELFTEST_CALLS"
  code=0; (cd "$plain" && AI_OLYMPUS_LOCK_HELD_BY="$$" "$script" --exclusive --resource test-services --resource cpu --command 'vendor/bin/gate-env' >/dev/null 2>&1) || code=$?
  check 'a command takes the lock its parent does not hold, after the parent locks, and passes the chain on' \
    "$([[ "$code" -eq 0 && "$(gate_selftest_calls gate-ok)" -eq 1 && "$(grep -c "^held-by [0-9]*:$$\$" "$GATE_SELFTEST_CALLS")" -eq 1 && -d "$svc" && ! -e "$cpu1" ]] && echo pass)"
  local stranger
  sleep 300 &
  stranger=$!
  live_lock "$cpu1" "$stranger"
  live_lock "$(lock_of "$plain" cpu 2)" "$stranger"
  : >"$GATE_SELFTEST_CALLS"
  export AI_OLYMPUS_GATE_LOCK_TIMEOUT=2
  code=0; (cd "$plain" && AI_OLYMPUS_LOCK_HELD_BY="$$" "$script" --exclusive --resource cpu --command 'vendor/bin/gate-ok' >"$tmp/res.json" 2>/dev/null) || code=$?
  check 'a command whose parent holds only the test services still waits for a CPU slot' \
    "$([[ "$code" -eq 6 && "$(gate_selftest_calls gate-ok)" -eq 0 && "$(jq -r .reason "$tmp/res.json")" == *"the cpu slot 1 lock is held by PID "* ]] && echo pass)"
  rm -rf "$cpu1" "$(lock_of "$plain" cpu 2)"
  { kill "$stranger" && wait "$stranger"; } 2>/dev/null || true
  : >"$GATE_SELFTEST_CALLS"
  code=0; (cd "$plain" && AI_OLYMPUS_LOCK_HELD_BY="$$" "$script" --exclusive --resource checkout --command 'vendor/bin/gate-ok' >"$tmp/res.json" 2>/dev/null) || code=$?
  check 'a lock that comes before a lock of the parent in the fixed order is refused with exit 3 and nothing runs' \
    "$([[ "$code" -eq 3 && "$(gate_selftest_calls gate-ok)" -eq 0 && "$(jq -r .reason "$tmp/res.json")" == *"the checkout lock would be taken after a lock of the command that started this one"* && ! -e "$chk" ]] && echo pass)"
  code=0; (cd "$plain" && AI_OLYMPUS_LOCK_HELD_BY="$$" "$script" --exclusive --command 'vendor/bin/gate-ok' >"$tmp/res.json" 2>/dev/null) || code=$?
  check 'a command that declares nothing is refused under a parent that holds only a resource lock' \
    "$([[ "$code" -eq 3 && "$(gate_selftest_calls gate-ok)" -eq 0 && "$(jq -r .reason "$tmp/res.json")" == *"needs the machine-wide lock"* && ! -e "$MLOCK" ]] && echo pass)"
  rm -rf "$svc"
  live_lock "$cpu1"
  code=0; (cd "$plain" && AI_OLYMPUS_LOCK_HELD_BY="$$" "$script" --exclusive --resource test-services --command 'vendor/bin/gate-ok' >/dev/null 2>&1) || code=$?
  check 'a parent that holds a CPU slot gives no test services to its command' "$([[ "$code" -eq 3 && "$(gate_selftest_calls gate-ok)" -eq 0 ]] && echo pass)"
  rm -rf "$cpu1"
  live_lock "$MLOCK"
  : >"$GATE_SELFTEST_CALLS"
  code=0; (cd "$plain" && AI_OLYMPUS_LOCK_HELD_BY="$$" "$script" --exclusive --resource checkout --resource test-services --resource cpu --command 'vendor/bin/gate-ok' >/dev/null 2>&1) || code=$?
  check 'a parent that holds the machine-wide lock covers every resource of its command' \
    "$([[ "$code" -eq 0 && "$(gate_selftest_calls gate-ok)" -eq 1 && ! -e "$chk" ]] && echo pass)"
  rm -rf "$MLOCK"
  : >"$GATE_SELFTEST_CALLS"
  code=0; (cd "$plain" && AI_OLYMPUS_LOCK_HELD_BY="$$" "$script" --exclusive --resource checkout --command 'vendor/bin/gate-ok' >/dev/null 2>&1) || code=$?
  check 'a parent that holds no lock changes nothing: the command takes its own locks' "$([[ "$code" -eq 0 && "$(gate_selftest_calls gate-ok)" -eq 1 && ! -e "$chk" ]] && echo pass)"

  # A parent covers a lock by its path: the test services of another project and the checkout of another
  # worktree are locks the parent does not hold, so the command takes them and waits for their holder.
  local other_svc other_chk other_holder
  sleep 300 &
  other_holder=$!
  other_svc="$(lock_of "$project" test-services)"
  other_chk="$(lock_of "$plain_worktree" checkout)"
  live_lock "$svc"
  live_lock "$other_svc" "$other_holder"
  : >"$GATE_SELFTEST_CALLS"
  code=0; (cd "$project" && AI_OLYMPUS_LOCK_HELD_BY="$$" "$script" --exclusive --resource test-services --command 'vendor/bin/gate-ok' >"$tmp/res.json" 2>/dev/null) || code=$?
  check 'a parent that holds the test services of one project does not cover the test services of another' \
    "$([[ "$code" -eq 6 && "$(gate_selftest_calls gate-ok)" -eq 0 && "$(jq -r .reason "$tmp/res.json")" == *"the test-services lock is held by PID $other_holder"* ]] && echo pass)"
  rm -rf "$other_svc"
  : >"$GATE_SELFTEST_CALLS"
  code=0; (cd "$project" && AI_OLYMPUS_LOCK_HELD_BY="$$" "$script" --exclusive --resource test-services --command 'vendor/bin/gate-env' >/dev/null 2>&1) || code=$?
  check 'the command of that parent takes the lock of its own project when it is free and passes the chain on' \
    "$([[ "$code" -eq 0 && "$(gate_selftest_calls gate-ok)" -eq 1 && "$(grep -c "^held-by [0-9]*:$$\$" "$GATE_SELFTEST_CALLS")" -eq 1 && ! -e "$other_svc" ]] && echo pass)"
  rm -rf "$svc"
  live_lock "$chk"
  live_lock "$other_chk" "$other_holder"
  : >"$GATE_SELFTEST_CALLS"
  code=0; (cd "$plain_worktree" && AI_OLYMPUS_LOCK_HELD_BY="$$" "$script" --exclusive --resource checkout --command 'vendor/bin/gate-ok' >"$tmp/res.json" 2>/dev/null) || code=$?
  check 'a parent that holds the checkout of one worktree does not cover the checkout of another' \
    "$([[ "$code" -eq 6 && "$(gate_selftest_calls gate-ok)" -eq 0 && "$(jq -r .reason "$tmp/res.json")" == *"the checkout lock is held by PID $other_holder"* ]] && echo pass)"
  rm -rf "$chk" "$other_chk"

  # Every holder takes a CPU slot, the last kind of the fixed order. Its command runs under the locks it holds and
  # takes no slot of its own, even when every slot is taken, and a test-services lock the holder lacks is refused.
  local slot
  live_lock "$svc"
  live_lock "$cpu1"
  for slot in 2 3 4 5 6 7 8; do live_lock "$(lock_of "$plain" cpu "$slot")" "$other_holder"; done
  : >"$GATE_SELFTEST_CALLS"
  code=0; (cd "$plain" && AI_OLYMPUS_LOCK_HELD_BY="$$" "$script" --exclusive --resource test-services --command 'vendor/bin/gate-ok' >/dev/null 2>&1) || code=$?
  check 'a parent that holds the test services and a CPU slot runs its command for the same resources while every slot is taken' \
    "$([[ "$code" -eq 0 && "$(gate_selftest_calls gate-ok)" -eq 1 ]] && echo pass)"
  : >"$GATE_SELFTEST_CALLS"
  code=0; (cd "$project" && AI_OLYMPUS_LOCK_HELD_BY="$$" "$script" --exclusive --resource test-services --command 'vendor/bin/gate-ok' >"$tmp/res.json" 2>/dev/null) || code=$?
  check 'the command of that parent is refused with exit 3 for the test services of another project' \
    "$([[ "$code" -eq 3 && "$(gate_selftest_calls gate-ok)" -eq 0 && "$(jq -r .reason "$tmp/res.json")" == *"the test-services lock would be taken after a lock of the command that started this one"* && ! -e "$other_svc" ]] && echo pass)"
  rm -rf "$svc" "$cpu1"
  for slot in 2 3 4 5 6 7 8; do rm -rf "$(lock_of "$plain" cpu "$slot")"; done
  { kill "$other_holder" && wait "$other_holder"; } 2>/dev/null || true

  # A machine-wide run that waits behind the parent's locks must not hold up the command of that parent:
  # the command takes the lock it lacks at once, and the machine-wide run starts after the parent ended.
  local machine_wide
  live_lock "$svc"
  : >"$GATE_SELFTEST_CALLS"
  export AI_OLYMPUS_GATE_LOCK_TIMEOUT=30
  barrier_run "$tmp/machine-wide.err" "$project" '' ''
  machine_wide=$!
  wait_for_file "$tmp/machine-wide.err" 'waiting for the test-services lock' || true
  export AI_OLYMPUS_GATE_LOCK_TIMEOUT=3
  code=0; (cd "$plain" && AI_OLYMPUS_LOCK_HELD_BY="$$" "$script" --exclusive --resource test-services --resource cpu --command 'vendor/bin/gate-ok' >/dev/null 2>&1) || code=$?
  check 'a command that takes the lock its parent lacks does not wait for a machine-wide run that waits for the parent' \
    "$([[ "$code" -eq 0 && "$(gate_selftest_calls gate-ok)" -eq 1 && "$(gate_selftest_calls span-start)" -eq 0 ]] && echo pass)"
  rm -rf "$svc"
  wait "$machine_wide" || true
  check 'the machine-wide run starts once the parent released its locks' \
    "$([[ "$(gate_selftest_calls span-start)" -eq 1 && "$(gate_selftest_calls span-end)" -eq 1 ]] && echo pass)"
  export AI_OLYMPUS_GATE_LOCK_TIMEOUT=2

  # The test services belong to the project, so every checkout of it shares one lock, whatever the form of its GitHub remote.
  local remote_dir reference_lock distinct_lock
  remote_lock() {
    remote_dir="$(mktemp -d "$tmp/remote.XXXXXX")"
    git init -q "$remote_dir"
    git -C "$remote_dir" remote add origin "$1"
    lock_of "$remote_dir" test-services
  }
  reference_lock="$(remote_lock 'git@github.com:Acme/Shop.git')"
  check 'an SSH checkout and an HTTPS clone of one GitHub project share one test-services lock' \
    "$([[ "$(remote_lock 'https://github.com/acme/shop')" == "$reference_lock" && "$(remote_lock 'https://deploy@github.com/ACME/shop.git')" == "$reference_lock" && "$(remote_lock 'ssh://git@github.com/Acme/Shop')" == "$reference_lock" ]] && echo pass)"
  distinct_lock="$(remote_lock 'git@github.com:acme/other.git')"
  check 'two GitHub projects keep two test-services locks' "$([[ "$distinct_lock" != "$reference_lock" && "$distinct_lock" == "$(remote_lock 'https://github.com/acme/other')" ]] && echo pass)"
  reference_lock="$(remote_lock 'git@example.com:acme/shop.git')"
  check 'a remote that is not a GitHub one keeps its raw form' \
    "$([[ "$reference_lock" == "$(remote_lock 'git@example.com:acme/shop.git')" && "$reference_lock" != "$(remote_lock 'https://example.com/acme/shop.git')" && "$reference_lock" != "$(remote_lock 'git@github.com:acme/shop.git')" ]] && echo pass)"

  # A lock left by a dead holder is reclaimed by the waiter, for each kind of lock.
  local kind kind_lock
  for kind in checkout test-services cpu; do
    kind_lock="$(lock_of "$plain" "$kind")"
    mkdir -p "$kind_lock"
    dead="$(gate_selftest_dead_pid)"
    printf 'PID=%s\nSTARTED=%s\nSTARTED_EPOCH=%s\n' "$dead" "$(gate_now)" "$(date +%s)" >"$kind_lock/holder"
    : >"$GATE_SELFTEST_CALLS"
    code=0; (cd "$plain" && "$script" --exclusive --resource "$kind" --command 'vendor/bin/gate-ok' >/dev/null 2>&1) || code=$?
    check "a $kind lock left by a dead holder is reclaimed by the next run" \
      "$([[ "$code" -eq 0 && "$(gate_selftest_calls gate-ok)" -eq 1 && ! -e "$kind_lock" ]] && echo pass)"
  done

  code=0; run_in "$plain" --exclusive --resource nonsense --command 'vendor/bin/gate-ok' || code=$?
  check 'an unknown resource is a usage error' "$([[ "$code" -eq 1 ]] && echo pass)"
  code=0; run_in "$plain" --tier full --resource cpu || code=$?
  check '--resource without --exclusive is a usage error' "$([[ "$code" -eq 1 ]] && echo pass)"
  export AI_OLYMPUS_GATE_LOCK_TIMEOUT=2
}

# A failing, dirty, or interrupted gate, what the manifest decides, the evidence directory, and the usage.
# Reads the helpers and counters of self_test, which calls it.
self_test_manifest() {
  # --- Failures never record a pass -----------------------------------------------
  local failing="$tmp/failing"
  gate_selftest_project "$failing" "{ \"extra\": { \"ai-olympus\": { $base, $optin, \"gate\": [\"vendor/bin/gate-fail\", \"vendor/bin/gate-ok\"] } } }"
  tree="$(git -C "$failing" rev-parse 'HEAD^{tree}')"
  : >"$GATE_SELFTEST_CALLS"
  code=0; run_in "$failing" --tier full || code=$?
  check 'a failing command fails the gate and records the failure' \
    "$([[ "$code" -eq 4 && "$(gate_selftest_calls gate-ok)" -eq 0 ]] && jq -e ".exit_code == 3 and .commands[0].exit_code == 3" "$failing/.claude/run/gates/$tree.full.json" >/dev/null && echo pass)"

  local dirty="$tmp/dirty"
  gate_selftest_project "$dirty" "{ \"extra\": { \"ai-olympus\": { $base, $optin, \"gate\": [\"vendor/bin/gate-dirty\"] } } }"
  tree="$(git -C "$dirty" rev-parse 'HEAD^{tree}')"
  code=0; run_in "$dirty" --tier full || code=$?
  check 'a gate that changes the tree during the run never records a pass' \
    "$([[ "$code" -eq 4 ]] && jq -e ".exit_code != 0" "$dirty/.claude/run/gates/$tree.full.json" >/dev/null && echo pass)"

  local unclean="$tmp/unclean"
  gate_selftest_project "$unclean" "{ \"extra\": { \"ai-olympus\": { $base, \"gate\": [\"vendor/bin/gate-ok\"], \"pr-gate\": [\"vendor/bin/gate-ok\"] } } }"
  printf 'new\n' >"$unclean/untracked.txt"
  : >"$GATE_SELFTEST_CALLS"
  local full_code=0 pr_code=0
  run_in "$unclean" --tier full || full_code=$?
  run_in "$unclean" --tier pr || pr_code=$?
  check 'a dirty tree at the start refuses both tiers and writes nothing' \
    "$([[ "$full_code" -eq 7 && "$pr_code" -eq 7 && "$(gate_selftest_calls gate-ok)" -eq 0 && -z "$(ls -A "$unclean/.claude/run/gates" 2>/dev/null)" ]] && echo pass)"

  local interrupted="$tmp/interrupted"
  gate_selftest_project "$interrupted" "{ \"extra\": { \"ai-olympus\": { $base, $optin, \"gate\": [\"vendor/bin/gate-kill\"] } } }"
  code=0; run_in "$interrupted" --tier full || code=$?
  check 'an interrupted run leaves no record, no temporary file, and no lock' \
    "$([[ "$code" -ne 0 && -z "$(ls -A "$interrupted/.claude/run/gates" 2>/dev/null)" ]] && echo pass)"

  # --- What the manifest decides -------------------------------------------------
  code=0; run_in "$project" --tier pr || code=$?
  check 'a missing pr-gate runs nothing' "$([[ "$code" -eq 5 ]] && echo pass)"
  local bare="$tmp/bare"
  gate_selftest_project "$bare" '{ "require": {} }'
  : >"$GATE_SELFTEST_CALLS"
  code=0; run_in "$bare" --tier full || code=$?
  check 'a missing gate runs nothing' "$([[ "$code" -eq 5 && "$(gate_selftest_calls gate-ok)" -eq 0 && ! -e "$bare/.claude/run/gates" ]] && echo pass)"

  local legacy="$tmp/legacy"
  gate_selftest_project "$legacy" "{ \"extra\": { \"ai-olympus\": { $base, \"gate\": [\"vendor/bin/gate-ok\"] } } }"
  : >"$GATE_SELFTEST_CALLS"
  code=0; run_in "$legacy" --tier full || code=$?
  check 'a manifest with gate alone keeps the built-in path' \
    "$([[ "$code" -eq 5 && "$(gate_selftest_calls gate-ok)" -eq 0 && ! -e "$legacy/.claude/run/gates" ]] && echo pass)"

  local chained="$tmp/chained"
  gate_selftest_project "$chained" "{ \"extra\": { \"ai-olympus\": { $base, $optin, \"gate\": [\"composer build; touch pwned\"] } } }"
  code=0; run_in "$chained" --tier full || code=$?
  check 'a chained gate command is refused and never runs' "$([[ "$code" -eq 3 && ! -e "$chained/pwned" ]] && echo pass)"

  local branch="$tmp/branch"
  gate_selftest_project "$branch" "{ \"extra\": { \"ai-olympus\": { $base, $optin, \"gate\": [\"vendor/bin/gate-ok\"] } } }"
  printf '%s\n' "{ \"extra\": { \"ai-olympus\": { $base, \"gate\": [\"vendor/bin/pwn\"], \"gate-fresh\": [\"vendor/bin/pwn\"], \"gate-evidence\": \"elsewhere\" } } }" >"$branch/composer.json"
  git -C "$branch" -c user.name=t -c user.email=t@t commit -q -am 'branch proposes a manifest'
  code=0; run_in "$branch" --tier full || code=$?
  check 'a manifest only the branch carries changes nothing' \
    "$([[ "$code" -eq 0 && ! -e "$branch/pwned" && ! -e "$branch/elsewhere" && -n "$(ls "$branch/.claude/run/gates"/*.full.json)" ]] && echo pass)"

  local preload="$tmp/preload"
  gate_selftest_project "$preload" "{ \"extra\": { \"ai-olympus\": { $base, $optin, \"gate\": [\"vendor/bin/gate-ok\"], \"env\": { \"LD_PRELOAD\": \"evil.so\" } } } }"
  : >"$GATE_SELFTEST_CALLS"
  code=0; run_in "$preload" --tier full || code=$?
  check 'a manifest env that preloads a library runs nothing' "$([[ "$code" -eq 3 && "$(gate_selftest_calls gate-ok)" -eq 0 ]] && echo pass)"

  local evidence value
  # The tilde is a literal payload, never a home directory to expand.
  # shellcheck disable=SC2088
  for value in '../x' '/tmp/x' 'a/../../x' '~/x'; do
    evidence="$tmp/evidence-$RANDOM"
    gate_selftest_project "$evidence" "{ \"extra\": { \"ai-olympus\": { $base, \"gate\": [\"vendor/bin/gate-ok\"], \"gate-evidence\": \"$value\" } } }"
    code=0; run_in "$evidence" --tier full || code=$?
    check "an evidence directory of $value is refused and the refusal names the gate-evidence key" \
      "$([[ "$code" -eq 3 && "$(printf '%s' "$OUT" | jq -r .reason)" == 'refused: gate-evidence must be a relative path inside the project — '* ]] && echo pass)"
  done

  local unignored="$tmp/unignored"
  gate_selftest_project "$unignored" "{ \"extra\": { \"ai-olympus\": { $base, \"gate\": [\"vendor/bin/gate-ok\"], \"gate-evidence\": \"records\" } } }"
  code=0; run_in "$unignored" --tier full || code=$?
  check 'an evidence directory outside gitignore is refused' "$([[ "$code" -eq 3 && ! -e "$unignored/records" ]] && echo pass)"

  local linked="$tmp/linked"
  gate_selftest_project "$linked" "{ \"extra\": { \"ai-olympus\": { $base, $optin, \"gate\": [\"vendor/bin/gate-ok\"] } } }"
  mkdir -p "$linked/.claude" "$tmp/outside"
  ln -s "$tmp/outside" "$linked/.claude/run"
  code=0; run_in "$linked" --tier full || code=$?
  check 'a symlinked evidence directory is refused' "$([[ "$code" -eq 3 && -z "$(ls -A "$tmp/outside")" ]] && echo pass)"

  local physical
  physical="$(cd "$tmp" && pwd -P)"
  ln -s "$physical/outside" "$physical/absolute-link"
  check 'an absolute path with a symbolic link in a component is refused' \
    "$(gate_no_symlink "$physical/absolute-link/record.json" >/dev/null 2>&1 || echo pass)"
  check 'an absolute path without a symbolic link is accepted' "$(gate_no_symlink "$physical/outside/record.json" && echo pass)"

  # --- Usage ----------------------------------------------------------------------
  code=0; run_in "$project" --tier nightly || code=$?
  check 'an unknown tier is a usage error' "$([[ "$code" -eq 1 ]] && echo pass)"
}

for tool in git jq; do
  if ! command -v "$tool" >/dev/null 2>&1; then
    echo "$PROG: required tool not found: $tool" >&2
    exit 2
  fi
done

# The part contract of the self-test is loaded for a self-test run only.
case "${1:-}" in
--self-test | --self-test-parts)
  # shellcheck source=skill-path.sh
  . "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/skill-path.sh"
  SKILL_ROOT="$(command_skill_root)" || exit 3
  # shellcheck source=../../skills/_shared/self-test-parts.sh
  . "$SKILL_ROOT/_shared/self-test-parts.sh"
  ;;
esac

if [[ "${1:-}" == "--self-test-parts" ]]; then
  self_test_list_parts
  exit 0
fi

if [[ "${1:-}" == "--self-test" ]]; then
  self_test "${2:-}"
  exit $?
fi

run_gate "$@"
