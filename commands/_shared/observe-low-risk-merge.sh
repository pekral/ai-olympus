#!/usr/bin/env bash
# observe-low-risk-merge.sh — local, observe-only records for low-risk merge candidates.
#
# The records intentionally contain no diff or finding text. They let an operator
# compare the low-risk candidate decision with the outcome of normal review before
# enabling the low-risk merge path.
set -euo pipefail

PROGRAM="${0##*/}"
DEFAULT_STATE_DIR="${AI_OLYMPUS_STATE_DIR:-${XDG_STATE_HOME:-${HOME}/.local/state}/ai-olympus/low-risk-merge}"

usage() {
  cat >&2 <<'EOF'
Usage:
  observe-low-risk-merge.sh record --repository <owner/repo> --pr <number> [--head <sha>] [--base <sha>]
      [--candidate eligible|ineligible|unknown] [--outcome pending|review-blocked|merged]
      [--if-present]
      [--state-dir <directory>]
  observe-low-risk-merge.sh summary [--state-dir <directory>]
  observe-low-risk-merge.sh --self-test
EOF
}

fail() {
  echo "$PROGRAM: $*" >&2
  exit 1
}

is_sha() {
  [[ "$1" =~ ^[0-9a-fA-F]{40,64}$ ]]
}

is_repository() {
  [[ "$1" =~ ^[A-Za-z0-9._-]+/[A-Za-z0-9._-]+$ ]]
}

is_candidate() {
  [[ "$1" == eligible || "$1" == ineligible || "$1" == unknown ]]
}

is_outcome() {
  [[ "$1" == pending || "$1" == review-blocked || "$1" == merged ]]
}

ensure_state_dir() {
  local state_dir="$1"
  [[ ! -L "$state_dir" ]] || fail 'state directory must not be a symbolic link'
  mkdir -p -- "$state_dir"
  [[ -d "$state_dir" && ! -L "$state_dir" ]] || fail 'cannot create state directory'
  local records="$state_dir/records"
  [[ ! -L "$records" ]] || fail 'records directory must not be a symbolic link'
  mkdir -p -- "$records"
  [[ -d "$records" && ! -L "$records" ]] || fail 'cannot create records directory'
}

lock_state_dir() {
  local state_dir="$1" attempts=0
  local lock="$state_dir/.lock"
  while ! mkdir -- "$lock" 2>/dev/null; do
    attempts=$((attempts + 1))
    (( attempts < 100 )) || fail 'timed out waiting for the local observation lock'
    sleep 0.05
  done
  OBSERVATION_LOCK="$lock"
}

unlock_state_dir() {
  [[ -n "${OBSERVATION_LOCK:-}" ]] && rmdir -- "$OBSERVATION_LOCK" 2>/dev/null || true
}

record() {
  local state_dir="$DEFAULT_STATE_DIR" repository="" pr="" head="" base="" candidate="" outcome="" if_present=no
  while [[ $# -gt 0 ]]; do
    case "$1" in
    --state-dir | --repository | --pr | --head | --base | --candidate | --outcome)
      [[ $# -ge 2 ]] || { usage; return 1; }
      case "$1" in
      --state-dir) state_dir="$2" ;;
      --repository) repository="$2" ;;
      --pr) pr="$2" ;;
      --head) head="$2" ;;
      --base) base="$2" ;;
      --candidate) candidate="$2" ;;
      --outcome) outcome="$2" ;;
      esac
      shift 2
      ;;
    --if-present) if_present=yes; shift ;;
    *) usage; return 1 ;;
    esac
  done

  is_repository "$repository" || fail '--repository must be owner/repository'
  [[ "$pr" =~ ^[1-9][0-9]*$ ]] || fail '--pr must be a positive number'
  [[ -z "$candidate" ]] || is_candidate "$candidate" || fail '--candidate is invalid'
  [[ -z "$outcome" ]] || is_outcome "$outcome" || fail '--outcome is invalid'
  [[ -n "$candidate" || -n "$outcome" ]] || fail 'record needs --candidate or --outcome'
  if [[ "$candidate" != unknown ]]; then
    is_sha "$head" || fail '--head must be a full commit id'
    is_sha "$base" || fail '--base must be a full commit id'
  fi
  if [[ "$candidate" == unknown && -z "$head" && -z "$base" ]]; then
    fail 'unknown observations need a known head or base commit id'
  fi
  if [[ -n "$outcome" ]]; then
    is_sha "$head" || fail '--head must be a full commit id'
    is_sha "$base" || fail '--base must be a full commit id'
  fi

  repository="$(printf '%s' "$repository" | tr '[:upper:]' '[:lower:]')"

  ensure_state_dir "$state_dir"
  lock_state_dir "$state_dir"
  trap unlock_state_dir EXIT

  local normalized_head="" normalized_base="" record_path stored_candidate="" stored_outcome=""
  local stored_repository="" stored_base=""
  normalized_head="$(printf '%s' "$head" | tr '[:upper:]' '[:lower:]')"
  normalized_base="$(printf '%s' "$base" | tr '[:upper:]' '[:lower:]')"
  record_path="$state_dir/records/$(printf '%s\0%s\0%s\0%s' "$repository" "$pr" "$normalized_head" "$normalized_base" | shasum -a 256 | awk '{print $1}').json"
  if [[ -e "$record_path" ]]; then
    [[ ! -L "$record_path" ]] || fail 'record must not be a symbolic link'
    stored_repository="$(jq -r '.repository // empty' -- "$record_path")" || fail 'existing record is invalid'
    stored_candidate="$(jq -r '.candidate // empty' -- "$record_path")" || fail 'existing record is invalid'
    stored_outcome="$(jq -r '.outcome // empty' -- "$record_path")" || fail 'existing record is invalid'
    stored_base="$(jq -r '.base // empty' -- "$record_path")" || fail 'existing record is invalid'
    if ! is_repository "$stored_repository" || ! is_candidate "$stored_candidate" || ! is_outcome "$stored_outcome"; then
      fail 'existing record is invalid'
    fi
    if [[ "$stored_candidate" != unknown ]] && { ! is_sha "$stored_base" || ! is_sha "$(jq -r '.head // empty' -- "$record_path")"; }; then
      fail 'existing record is invalid'
    fi
    [[ "$stored_repository" == "$repository" ]] || fail 'repository differs from the existing record'
    if [[ -n "$candidate" && "$candidate" != "$stored_candidate" ]]; then
      fail 'candidate differs from the existing record'
    fi
    candidate="$stored_candidate"
    outcome="${outcome:-$stored_outcome}"
  else
    if [[ "$if_present" == yes ]]; then
      jq -n '{recorded: false}'
      return 0
    fi
    [[ -n "$candidate" ]] || fail 'the first record needs --candidate'
    outcome="${outcome:-pending}"
  fi

  local temporary updated_at
  updated_at="$(date -u '+%Y-%m-%dT%H:%M:%SZ')"
  temporary="$(mktemp "$state_dir/records/.record.XXXXXX")"
  jq -n \
    --arg repository "$repository" \
    --argjson pr "$pr" \
    --arg head "$normalized_head" \
    --arg base "$normalized_base" \
    --arg candidate "$candidate" \
    --arg outcome "$outcome" \
    --arg updated_at "$updated_at" \
    '{version: 1, repository: $repository, pr: $pr, head: $head, base: $base, candidate: $candidate, outcome: $outcome, updated_at: $updated_at}' \
    > "$temporary"
  mv -f -- "$temporary" "$record_path"
  jq -c '{recorded: true, repository, pr, head, base, candidate, outcome}' -- "$record_path"
}

summary() {
  local state_dir="$DEFAULT_STATE_DIR"
  while [[ $# -gt 0 ]]; do
    case "$1" in
    --state-dir) [[ $# -ge 2 ]] || { usage; return 1; }; state_dir="$2"; shift 2 ;;
    *) usage; return 1 ;;
    esac
  done

  ensure_state_dir "$state_dir"
  lock_state_dir "$state_dir"
  trap unlock_state_dir EXIT

  local -a records=()
  local record
  shopt -s nullglob
  for record in "$state_dir"/records/*.json; do
    [[ ! -L "$record" ]] || fail 'record must not be a symbolic link'
    records+=("$record")
  done
  shopt -u nullglob

  if [[ ${#records[@]} -eq 0 ]]; then
    jq -n '{records: 0, candidates: 0, misses: 0, unknown: 0, pending: 0}'
    return 0
  fi

  jq -s '
    def valid: .version == 1 and (.repository | test("^[A-Za-z0-9._-]+/[A-Za-z0-9._-]+$"))
      and (.pr | type == "number")
      and (.candidate as $candidate | ["eligible", "ineligible", "unknown"] | index($candidate))
      and (.outcome as $outcome | ["pending", "review-blocked", "merged"] | index($outcome))
      and (if .candidate == "unknown" then (.head | test("^$|^[0-9a-f]{40,64}$")) and (.base | test("^$|^[0-9a-f]{40,64}$"))
        else (.head | test("^[0-9a-f]{40,64}$")) and (.base | test("^[0-9a-f]{40,64}$")) end);
    def pr_count(condition): ([.[] | select(condition) | [.repository, .pr]] | unique | length);
    if all(.[]; valid) then
      {
        records: length,
        candidates: pr_count(.candidate == "eligible"),
        misses: pr_count(.candidate == "eligible" and .outcome == "review-blocked"),
        unknown: pr_count(.candidate == "unknown"),
        pending: pr_count(.outcome == "pending")
      }
    else error("invalid observation record") end
  ' "${records[@]}"
}

self_test() {
  local temporary
  temporary="$(mktemp -d)"
  SELF_TEST_TMP="$temporary"
  trap 'rm -rf -- "$SELF_TEST_TMP"' EXIT
  local head='1111111111111111111111111111111111111111' base='2222222222222222222222222222222222222222'
  "$0" record --state-dir "$temporary" --repository acme/one --pr 7 --head "$head" --base "$base" --candidate eligible >/dev/null
  "$0" record --state-dir "$temporary" --repository acme/one --pr 7 --head "$head" --base "$base" --outcome review-blocked >/dev/null
  "$0" record --state-dir "$temporary" --repository acme/one --pr 7 --head "${head/1/3}" --base "$base" --candidate eligible --outcome merged >/dev/null
  "$0" summary --state-dir "$temporary" | jq -e '.records == 2 and .candidates == 1 and .misses == 1 and .unknown == 0 and .pending == 0' >/dev/null
  "$0" record --state-dir "$temporary" --repository acme/two --pr 7 --head "$head" --candidate unknown >/dev/null
  "$0" summary --state-dir "$temporary" | jq -e '.unknown == 1 and .candidates == 1' >/dev/null
  if "$0" record --state-dir "$temporary" --repository acme/one --pr 7 --head "$head" --base "$base" --candidate ineligible >/dev/null 2>&1; then
    fail 'conflicting candidate unexpectedly succeeded'
  fi
}

case "${1:-}" in
record) shift; record "$@" ;;
summary) shift; summary "$@" ;;
--self-test) self_test ;;
*) usage; exit 1 ;;
esac
