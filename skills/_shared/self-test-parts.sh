#!/usr/bin/env bash
# self-test-parts.sh — the one contract of a self-test that is split into independent parts. Sourced, never run.
#
# Why this exists
#   A long self-test sets the wait of the CI step that runs it. scripts/run-shell-self-tests.sh runs each part of a
#   split self-test as its own job, so the parts of one script run beside each other. Every split script follows the
#   same contract, so the contract is written here once and each script only names its parts.
#
# The contract
#   - The script sets SELF_TEST_PARTS to its part names, in run order: lower-case letters, digits, and dashes.
#   - `<script> --self-test-parts` prints the part names, one per line (self_test_list_parts).
#   - `<script> --self-test <part>` runs one part, and `<script> --self-test` runs every part, in order.
#   - An unknown part name is refused with exit 2 before any fixture is built (self_test_check_part).
#   - Every selected part runs, also after a part that failed, and a failure ends the self-test with a non-zero exit.
#   - A part holds the checks of one slice and no other part repeats them, so the parts run every check exactly once.
#
# Functions
#   self_test_list_parts           print SELF_TEST_PARTS, one name per line.
#   self_test_check_part [<part>]  succeed for no name or a listed name; otherwise print the refusal and return 2.
#   self_test_run_parts [<part>] [<runner>]
#                                  run the named part, or every part in order. Without <runner>, a part is the
#                                  function self_test_<part> (each dash read as an underscore), called in the scope of
#                                  the caller, so it shares the helpers and the failure counter of the caller. With
#                                  <runner>, the call is `<runner> <part>`. A part records its failures in the caller
#                                  and returns 0, so the next part still runs; a part that returns non-zero stops the
#                                  self-test like any other error under `set -e`.

self_test_list_parts() {
  printf '%s\n' "${SELF_TEST_PARTS[@]}"
}

self_test_check_part() {
  local part
  [[ -n "${1:-}" ]] || return 0
  for part in "${SELF_TEST_PARTS[@]}"; do
    [[ "$part" != "$1" ]] || return 0
  done
  printf "%s: unknown self-test part '%s'\n" "${0##*/}" "$1" >&2
  return 2
}

self_test_run_parts() {
  local only="${1:-}" runner="${2:-}" part
  self_test_check_part "$only" || return 2
  for part in "${SELF_TEST_PARTS[@]}"; do
    [[ -z "$only" || "$only" == "$part" ]] || continue
    if [[ -n "$runner" ]]; then
      "$runner" "$part"
    else
      "self_test_${part//-/_}"
    fi
  done
}
