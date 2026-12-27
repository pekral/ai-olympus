#!/usr/bin/env bash
# memory-read.sh — the code-review memory search of one dispatch, as one command, with a record.
#
# Why this exists
#   `rules/compound-engineering/memory.md` *Read protocol* asks the orchestrator to search the code-review memory
#   before the initial implementation, before the first review round, and before the fix of a Critical finding.
#   Written as hand steps (query, request, pack, slice, offer, audit) the search was skipped without a trace and
#   could not run as one command: `ai-team pack-context pack` refuses the verdict of `ai-team gate-context`, which says that
#   no context is required. This script performs the whole read for one recipient, writes the slice file, and
#   records the search. `require` refuses a dispatch that has no record of its search.
#
# Usage (run in the project root)
#   memory-read.sh read    --phase <implementation|review|critical> --brief <brief> --role <role> [--role <role>]...
#                          [--key <key>] [--path <p>]... [--symbol <s>]... [--category <c> --cause-key <k>]
#                          [--limit <n>] [--binary <path> | --agent-memory-run <id>]
#   memory-read.sh require --phase <phase> --brief <brief> --role <role> [--role <role>]... [--key <key>]
#   memory-read.sh offer   --phase <phase> --brief <brief> --role <role> [--key <key>] [--binary <path> | --agent-memory-run <id>]
#   memory-read.sh report  --brief <brief>
#   memory-read.sh dispatched --phase <phase> --brief <brief> [--key <key>]
#   memory-read.sh --self-test
#
#   --brief   the relative path `.claude/run/<slug>.md` (`.codex/run/<slug>.md` under Codex). The run directory,
#             the record, and every file below come from it. Only the fallback database sits there.
#   By default, try ai-agent-memory on PATH. The read records the selected store so a later
#   offer cannot switch stores. An explicit --binary or --agent-memory-run pins the selection.
#   --phase   implementation: only `donatello`, only paths, limit 3. review: the recipients of the first full
#             review round, only paths, limit 3. critical: the role that fixes the finding, with the paths and
#             symbols of that finding and optionally its canonical category and cause key, limit 5 by default.
#   --key     one search per `{phase, role, key}`. `initial` for implementation and `round1` for review by
#             default; `critical` has no default, so a later Critical is a new search.
#
# What `read` does for each role
#   1. `composer olympus -- memory query` with the validated terms, as an argv: no shell, no tracker text.
#   2. `ai-team pack-context pack` with a request this script builds itself (classifier `llm`, `learnings` only).
#   3. The slice file `<brief>.memory-read-<role>-<phase>-<key>.md`, headed `## Project memory — <role>`.
#   4. One record line in `<brief>.memory-reads` and one audit line (`memory-read`, or `note` for a failure).
#   The record is `late` when the dispatch the search serves is already on this run's dispatch ledger: the search ran
#   after its dispatch, so its lessons reached no recipient. `offer` records nothing for a late record.
#   Memory stays advisory: an unavailable memory (exit 2), a usage error (exit 1), a failed pack, no terms, and no
#   match are each recorded as the `status` of the record and never stop the run. `read` exits 0 for all of them.
#
# Record (`<brief>.memory-reads`, one JSON object per line, append-only)
#   {"event":"read","phase","role","key","status","paths":[],"symbols":[],"slugs":[],"slice":null|path,"late":bool,"at"}
#   {"event":"offer","phase","role","key","slugs":[],"status":"recorded|failed","at"}
#   status: matched | none | unavailable | usage | pack-failed | no-terms
#
# `require` exits 3 and prints the reason when a role has no `read` record for the phase and key, or when a
# `matched` record has lost its slice file. Otherwise it prints one JSON line per role and exits 0.
# `offer` runs `composer olympus -- memory stats --offer <slugs>` once, only for a `matched` record of the dispatch that
# the caller reports accepted; a second call and a record with no match change nothing. Its exit is always 0.
# `report` prints one line for each search of the record, for the final report of the run: the phase and key, the
# role, the status, the paths and symbols, and the slugs offered, or `none matched`. An offer whose statistics write
# failed still reads `offered`, followed by `(offer statistics not recorded)`, and a late search ends with
# `late: searched after its dispatch`. It prints `no code-review memory search recorded` when the record holds no search.
#
# Dispatch ledger (`<brief>.dispatches`, `role|head|round|state|time`, the run's own record of what it dispatched)
#   The search of each dispatch maps to its ledger keys: implementation to `donatello:impl`, review `round<k>` to
#   `leonardo:collect`, `leonardo:cr`, and `raphael` round `k`, and critical `r<n>` to `donatello:fix` round `n`, the
#   `iteration` of the review round whose Critical finding the fix answers. Another key maps to no line. The ledger
#   outlives no run, so a loop state that an earlier run left behind never makes this run owe a search.
#   `dispatched` exits 0 when the ledger holds a `dispatched` line for the key, and 3 when it holds none.
#   `read` marks the record `late` when the last ledger line of one of those keys is neither `failed` nor `skipped`.
#
# Exit codes
#   0  done (read, offer) or every role has a record (require)
#   1  usage error
#   3  require: a role has no record of its search; dispatched: this run's ledger holds no dispatch for the key
#   4  self-test failure
set -euo pipefail

PROG="${0##*/}"
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROLE_RE='^[a-z][a-z0-9-]*$'
KEY_RE='^[A-Za-z0-9._-]{1,40}$'
BRIEF_RE='^\.(claude|codex)/run/[A-Za-z0-9._-]{1,64}\.md$'

usage() {
  cat >&2 <<'EOF'
Usage: memory-read.sh read    --phase <implementation|review|critical> --brief <brief> --role <role> [--role <role>]...
                              [--key <key>] [--path <p>]... [--symbol <s>]... [--category <c> --cause-key <k>]
                              [--limit <n>] [--binary <path> | --agent-memory-run <id>]
       memory-read.sh require --phase <phase> --brief <brief> --role <role> [--role <role>]... [--key <key>]
       memory-read.sh offer   --phase <phase> --brief <brief> --role <role> [--key <key>] [--binary <path> | --agent-memory-run <id>]
       memory-read.sh report  --brief <brief>
       memory-read.sh dispatched --phase <phase> --brief <brief> [--key <key>]
       memory-read.sh --self-test
EOF
}

die() {
  printf '%s: %s\n' "$PROG" "$1" >&2
  exit 1
}

now_utc() { date -u +%Y-%m-%dT%H:%M:%SZ; }

PHASE='' BRIEF='' KEY='' CATEGORY='' CAUSE_KEY='' LIMIT='' BINARY=''
AGENT_RUN=''
ROLES=() PATHS=() SYMBOLS=()
RUN_DIR='' STEM='' LEDGER=''

parse() {
  while [[ $# -gt 0 ]]; do
    [[ $# -ge 2 ]] || { usage; exit 1; }
    case "$1" in
    --phase) PHASE="$2" ;;
    --brief) BRIEF="$2" ;;
    --role) ROLES+=("$2") ;;
    --key) KEY="$2" ;;
    --path) PATHS+=("$2") ;;
    --symbol) SYMBOLS+=("$2") ;;
    --category) CATEGORY="$2" ;;
    --cause-key) CAUSE_KEY="$2" ;;
    --limit) LIMIT="$2" ;;
    --binary) BINARY="$2" ;;
    --agent-memory-run)
      [[ "$2" =~ ^[A-Za-z0-9][A-Za-z0-9._-]{0,79}$ ]] || die "invalid agent memory run ID"
      AGENT_RUN="$2"
      ;;
    *) usage; exit 1 ;;
    esac
    shift 2
  done
}

validate_brief() {
  [[ "$BRIEF" == "$PWD"/* ]] && BRIEF="${BRIEF#"$PWD"/}"
  [[ "$BRIEF" =~ $BRIEF_RE ]] || die "the brief must be a relative path that matches $BRIEF_RE"
  RUN_DIR="${BRIEF%/*}"
  STEM="${BRIEF%.md}"
  LEDGER="$STEM.memory-reads"
}

validate() {
  [[ -z "$AGENT_RUN" || -z "$BINARY" ]] || die "choose one memory backend"
  local role
  case "$PHASE" in
  implementation) KEY="${KEY:-initial}" ;;
  review) KEY="${KEY:-round1}" ;;
  critical) [[ -n "$KEY" ]] || die 'the critical phase needs --key, so each Critical finding round is its own search' ;;
  *) die 'the phase must be implementation, review, or critical' ;;
  esac
  [[ "$KEY" =~ $KEY_RE ]] || die "the key must match $KEY_RE"
  validate_brief
  [[ "${1:-}" != no-role ]] || return 0

  [[ ${#ROLES[@]} -gt 0 ]] || die 'at least one --role is required'
  for role in "${ROLES[@]}"; do
    [[ "$role" =~ $ROLE_RE ]] || die "a role must match $ROLE_RE"
  done
  if [[ "$PHASE" == implementation ]]; then
    [[ ${#ROLES[@]} -eq 1 && "${ROLES[0]}" == donatello ]] || die 'the implementation phase searches for donatello only'
  fi
  if [[ "$PHASE" != critical && ( ${#SYMBOLS[@]} -gt 0 || -n "$CATEGORY" || -n "$CAUSE_KEY" || -n "$LIMIT" ) ]]; then
    die 'only the critical phase takes a symbol, a defect kind, or a limit'
  fi
  if [[ "$PHASE" == critical ]]; then
    LIMIT="${LIMIT:-5}"
    [[ "$LIMIT" =~ ^([1-9]|1[0-9]|20)$ ]] || die 'the limit must be a number from 1 to 20'
    [[ -z "$CATEGORY" && -z "$CAUSE_KEY" ]] || [[ -n "$CATEGORY" && -n "$CAUSE_KEY" ]] || die 'the category and the cause key come as a pair'
  else
    LIMIT=3
  fi
}

agent_binary() {
  BINARY="$(type -P ai-agent-memory)" || return 1
  [[ "$BINARY" == /* && -f "$BINARY" && -x "$BINARY" ]] || return 1
  if [[ "${automatic:-false}" == true ]]; then
    BINARY="$(realpath "$BINARY")" || return 1
    [[ "$BINARY" != "$(pwd -P)/"* ]]
  fi
}

resolve_binary() {
  if [[ -n "$AGENT_RUN" ]]; then
    agent_binary
    return
  fi
  if [[ -n "$BINARY" ]]; then
    [[ -f "$BINARY" && -x "$BINARY" ]] || { BINARY=''; return 1; }
  else
    [[ -f composer.json ]] && command -v composer >/dev/null
  fi
}

run_memory() {
  if [[ -n "$BINARY" ]]; then
    "$BINARY" "$@"
  else
    composer olympus -- "$@"
  fi
}

# A brief can be reused after cleanup. Keep the random ID for the lifetime
# of its ledger, across roles, rounds and retries, without another state file.
automatic_run() {
  local id=''
  if [[ -s "$LEDGER" ]]; then
    id="$(jq -rs 'first(.[] | select(.automatic == true) | .agent_run) // empty' "$LEDGER")" || return 1
  fi
  if [[ -z "$id" ]]; then
    id="olympus-$(od -An -N16 -tx1 /dev/urandom | tr -d '[:space:]')"
  fi
  [[ "$id" =~ ^olympus-[0-9a-f]{32}$ ]] || return 1
  printf '%s\n' "$id"
}

# audit <class> <target> <result> — a missing ledger configuration never stops the read.
audit() {
  "$HERE/audit-trail.sh" append --class "$1" --target "$2" --result "$3" >/dev/null 2>&1 || true
}

json_list() {
  if [[ $# -eq 0 ]]; then
    printf '[]'
  else
    printf '%s\n' "$@" | jq -R . | jq -cs .
  fi
}

# dispatch_states — `<role>|<state>` of each line of this run's dispatch ledger for the dispatch of the search.
dispatch_states() {
  local ledger="$STEM.dispatches" roles round=''
  [[ -f "$ledger" ]] || return 0
  case "$PHASE" in
  implementation) roles=donatello:impl ;;
  review) [[ "$KEY" =~ ^round([1-9][0-9]{0,2})$ ]] || return 0; roles='leonardo:collect leonardo:cr raphael' round="${BASH_REMATCH[1]}" ;;
  critical) [[ "$KEY" =~ ^r([1-9][0-9]{0,2})$ ]] || return 0; roles=donatello:fix round="${BASH_REMATCH[1]}" ;;
  esac
  awk -F'|' -v roles=" $roles " -v round="$round" 'index(roles, " " $1 " ") && (round == "" || $3 == round) { print $1 "|" $4 }' "$ledger"
}

# is_late — true when a dispatch of the search is already in flight or done, so the search comes after it.
is_late() {
  dispatch_states | awk -F'|' '{ last[$1] = $2 } END { for (role in last) if (last[role] != "failed" && last[role] !~ /^skipped/) exit 0; exit 1 }'
}

# record_read <role> <status> <slugs csv> <slice or empty> — appends the record and prints it.
record_read() {
  local role="$1" status="$2" slugs="$3" slice="$4" line slug_list=() late=false
  local store="$RUN_DIR/code-review-memory.sqlite"
  [[ -z "$AGENT_RUN" ]] || store="ai-agent-memory"
  [[ -z "$slugs" ]] || IFS=',' read -r -a slug_list <<<"$slugs"
  ! is_late || late=true
  line="$(jq -cn --arg phase "$PHASE" --arg role "$role" --arg key "$KEY" --arg status "$status" --arg slice "$slice" \
    --arg agent_run "$AGENT_RUN" --argjson automatic "$automatic" --argjson late "$late" --arg at "$(now_utc)" --argjson paths "$(json_list "${PATHS[@]+"${PATHS[@]}"}")" \
    --argjson symbols "$(json_list "${SYMBOLS[@]+"${SYMBOLS[@]}"}")" --argjson slugs "$(json_list "${slug_list[@]+"${slug_list[@]}"}")" \
    '{event: "read", phase: $phase, role: $role, key: $key, status: $status, paths: $paths, symbols: $symbols,
      slugs: $slugs, slice: (if $slice == "" then null else $slice end), late: $late, at: $at}
      + (if $agent_run == "" then {} else {agent_run: $agent_run, automatic: $automatic} end)')"
  printf '%s\n' "$line" >>"$LEDGER"
  printf '%s\n' "$line"
  [[ "$late" == false ]] || audit note "code-review memory read for $role ($PHASE, $KEY)" "late: searched after its dispatch; no lesson reached it"
  case "$status" in
  matched | none) audit memory-read "$store ($PHASE read for $role)" "${slugs:-none matched}" ;;
  *) audit note "code-review memory read for $role ($PHASE)" "no lessons offered: $status; the dispatch continues without memory" ;;
  esac
}

read_role() {
  local role="$1" name candidates request package slice query=() code=0 count slugs term
  local BINARY="$BINARY" AGENT_RUN="$AGENT_RUN" automatic=false
  name="$STEM.memory-read-$role-$PHASE-$KEY"
  candidates="$name.candidates.json"
  request="$name.request.json"
  package="$name.package.json"
  slice="$name.md"
  # shellcheck disable=SC2064
  trap "rm -f -- '$candidates' '$request' '$package'" RETURN

  if [[ ${#PATHS[@]} -eq 0 && ${#SYMBOLS[@]} -eq 0 && -z "$CATEGORY" ]]; then
    record_read "$role" no-terms '' ''
    return
  fi
  query=(memory query --role "$role")
  for term in "${PATHS[@]+"${PATHS[@]}"}"; do query+=(--path "$term"); done
  for term in "${SYMBOLS[@]+"${SYMBOLS[@]}"}"; do query+=(--symbol "$term"); done
  [[ -z "$CATEGORY" ]] || query+=(--category "$CATEGORY" --cause-key "$CAUSE_KEY")
  query+=(--limit "$LIMIT" --run-dir "$RUN_DIR")
  if [[ -z "$BINARY" && -z "$AGENT_RUN" ]]; then
    if automatic=true agent_binary && "$BINARY" init >/dev/null 2>&1 \
      && "$BINARY" "${query[@]}" >"$candidates" 2>/dev/null \
      && jq -se 'length == 1 and (.[0].items | type == "array")' "$candidates" >/dev/null 2>&1 \
      && AGENT_RUN="$(automatic_run)"; then
      automatic=true
    else
      BINARY='' AGENT_RUN=''
    fi
  fi
  if [[ "$automatic" == false ]]; then
    if ! resolve_binary; then
      record_read "$role" unavailable '' ''
      return
    fi
    run_memory "${query[@]}" >"$candidates" 2>/dev/null || code=$?
  fi
  if [[ "$code" -eq 1 ]]; then
    record_read "$role" usage '' ''
    return
  elif [[ "$code" -ne 0 ]] || ! count="$(jq -e '.items | if type == "array" then length else empty end' "$candidates" 2>/dev/null)"; then
    record_read "$role" unavailable '' ''
    return
  elif [[ "$count" -eq 0 ]]; then
    record_read "$role" none '' ''
    return
  fi

  jq -cn --argjson limit "$LIMIT" --argjson paths "$(json_list "${PATHS[@]+"${PATHS[@]}"}")" \
    --argjson symbols "$(json_list "${SYMBOLS[@]+"${SYMBOLS[@]}"}")" '{
      gate: {context_required: true, classifier: "llm", confidence: 1,
        sources: {rules: false, architecture: false, learnings: true, memory: false},
        budget: {max_items: $limit, max_tokens: 1500}, domains: [], reason: ["code-review memory read"]},
      task: {type: "memory-read", description: "", domains: [], symbols: $symbols, paths: $paths}}' >"$request"
  code=0
  "$HOME/.local/bin/ai-team" pack-context pack --request "$request" --candidates "$candidates" --output "$package" >/dev/null 2>&1 || code=$?
  if [[ "$code" -ne 0 ]]; then
    record_read "$role" pack-failed '' ''
    return
  fi

  jq -r --arg role "$role" --arg lead "$([[ "$PHASE" == critical ]] && echo 'Earlier solutions of matching findings:' || echo 'Known pitfalls to check:')" '
    .context.learnings as $items
    | if ($items | length) == 0 then empty else
        "## Project memory — \($role)\n\($lead)\n"
        + ($items | map("- " + .text) | join("\n"))
        + "\nSource slugs: "
        + ([$items[].sources[] | select(.type == "learnings") | .id] | reduce .[] as $id ([]; if index([$id]) then . else . + [$id] end) | join(", "))
      end' "$package" >"$slice"
  if [[ ! -s "$slice" ]]; then
    rm -f -- "$slice"
    record_read "$role" none '' ''
    return
  fi
  slugs="$(sed -n 's/^Source slugs: //p' "$slice" | tr -d ' ')"
  record_read "$role" matched "$slugs" "$slice"
}

cmd_read() {
  local role
  parse "$@"
  validate
  mkdir -p -- "$RUN_DIR"
  for role in "${ROLES[@]}"; do
    read_role "$role"
  done
}

# latest <role> <event> [slugs] — the newest record of the dispatch, or nothing.
latest() {
  [[ -f "$LEDGER" ]] || return 0
  jq -cs --arg phase "$PHASE" --arg role "$1" --arg key "$KEY" --arg event "$2" --arg run "$AGENT_RUN" --argjson slugs "${3:-[]}" \
    'map(select(.event == $event and .phase == $phase and .role == $role and .key == $key
      and ($event != "offer" or ((.agent_run // "") == $run and ($run == "" or (.status == "recorded" and .slugs == $slugs)))))) | last // empty' "$LEDGER"
}

cmd_require() {
  local role record status slice refused=0
  parse "$@"
  validate
  for role in "${ROLES[@]}"; do
    record="$(latest "$role" read)"
    if [[ -z "$record" ]]; then
      printf 'refused: no code-review memory search is recorded for %s (%s, %s); run memory-read.sh read first\n' "$role" "$PHASE" "$KEY" >&2
      refused=1
      continue
    fi
    status="$(jq -r .status <<<"$record")"
    slice="$(jq -r '.slice // empty' <<<"$record")"
    if [[ "$status" == matched && ! -s "$slice" ]]; then
      printf 'refused: the slice file of %s (%s, %s) is missing; run memory-read.sh read again\n' "$role" "$PHASE" "$KEY" >&2
      refused=1
      continue
    fi
    printf '%s\n' "$record"
  done
  [[ "$refused" -eq 0 ]] || exit 3
}

cmd_offer() {
  local record offer=() slug code=0 status=recorded automatic=false
  parse "$@"
  validate
  [[ ${#ROLES[@]} -eq 1 ]] || die 'offer takes one role'
  record="$(latest "${ROLES[0]}" read)"
  [[ -n "$record" && "$(jq -r '.status + " " + (.late // false | tostring)' <<<"$record")" == 'matched false' ]] || return 0
  if [[ -z "$AGENT_RUN" && -z "$BINARY" ]] && jq -e '.automatic == true' <<<"$record" >/dev/null; then
    automatic=true
    AGENT_RUN="$(jq -r .agent_run <<<"$record")"
    [[ "$AGENT_RUN" =~ ^olympus-[0-9a-f]{32}$ ]] || return 0
  fi
  if [[ "$(jq -r '.agent_run // ""' <<<"$record")" != "$AGENT_RUN" ]]; then
    audit note "code-review memory offer" "memory run differs from the read"
    return 0
  fi
  [[ -z "$(latest "${ROLES[0]}" offer "$(jq -c .slugs <<<"$record")")" ]] || return 0
  while IFS= read -r slug; do offer+=(--offer "$slug"); done < <(jq -r '.slugs[]' <<<"$record")
  if resolve_binary; then
    if [[ -n "$AGENT_RUN" ]]; then
      AI_AGENT_MEMORY_RUN="$AGENT_RUN" "$BINARY" memory stats "${offer[@]}" --run-dir "$RUN_DIR" >/dev/null 2>&1 || code=$?
    else
      run_memory memory stats "${offer[@]}" --run-dir "$RUN_DIR" >/dev/null 2>&1 || code=$?
    fi
  else
    code=2
  fi
  if [[ "$code" -ne 0 ]]; then
    status=failed
    audit note "code-review memory offer for ${ROLES[0]} ($PHASE)" "memory stats --offer failed (exit $code); the dispatch is unchanged"
  fi
  jq -cn --arg phase "$PHASE" --arg role "${ROLES[0]}" --arg key "$KEY" --arg status "$status" --arg run "$AGENT_RUN" --arg at "$(now_utc)" \
    --argjson slugs "$(jq -c .slugs <<<"$record")" \
    '{event: "offer", phase: $phase, role: $role, key: $key, slugs: $slugs, status: $status, at: $at}
     + (if $run == "" then {} else {agent_run: $run} end)' >>"$LEDGER"
}

cmd_dispatched() {
  local states
  parse "$@"
  validate no-role
  states="$(dispatch_states)"
  grep -q '|dispatched$' <<<"$states" || exit 3
}

cmd_report() {
  [[ $# -eq 2 && "$1" == --brief ]] || { usage; exit 1; }
  BRIEF="$2"
  validate_brief
  if [[ ! -s "$LEDGER" ]]; then
    printf '%s\n' 'no code-review memory search recorded'
    return 0
  fi
  jq -rs '
    def list: if length == 0 then "none" else join(", ") end;
    . as $all
    | [.[] | select(.event == "read")]
    | if length == 0 then "no code-review memory search recorded" else .[]
      | . as $read
      | ([$all[] | select(.event == "offer" and .phase == $read.phase and .role == $read.role and .key == $read.key
          and .agent_run == $read.agent_run and $read.status == "matched" and $read.late != true and .slugs == $read.slugs)]
          | last) as $offer
      | "\(.phase)/\(.key) \(.role): \(.status); paths \(.paths | length) (\(.paths | list))"
        + (if (.symbols | length) > 0 then "; symbols \(.symbols | list)" else "" end)
        + "; " + (if $offer != null then "offered \($offer.slugs | list)"
            + (if $offer.status != "recorded" then " (offer statistics not recorded)" else "" end)
          elif .status == "matched" then "matched \(.slugs | list), not offered"
          elif .status == "none" then "none matched"
          else "no lessons offered" end)
        + (if .late == true then "; late: searched after its dispatch" else "" end)
      end' "$LEDGER"
}

self_test() (
  local scratch fails=0 out code
  scratch="$(mktemp -d)"
  trap 'rm -rf -- "$scratch"' EXIT
  cd "$scratch"
  git init -q .
  printf '%s\n' '.claude/run/' '.codex/run/' >.gitignore
  mkdir -p .claude/run .codex/run
  local script="$HERE/memory-read.sh"

  cat >fake-binary <<'FAKE'
#!/usr/bin/env bash
printf '%s\n' "$*" >>"$FAKE_LOG"
if [[ "$1" == init ]]; then [[ "$FAKE_MODE" != init-fails ]]; exit; fi
if [[ "$0" == */composer ]]; then
  [[ "$1 $2" == "olympus --" ]] || exit 1
  shift 2
  printf 'fallback %s\n' "$2" >>"$FAKE_LOG"
  FAKE_MODE=match
fi
if [[ "$2" == stats && -n "${AI_AGENT_MEMORY_RUN:-}" ]]; then printf "receipt %s\n" "$AI_AGENT_MEMORY_RUN" >>"$FAKE_LOG"; fi
case "$2" in
query)
  case "$FAKE_MODE" in
  match) printf '%s\n' '{"queried":["learnings"],"items":[{"kind":"learnings","text":"Pin the adapter line.","source":{"type":"learnings","id":"adapter-pin"},"paths":["src/A.php"]},{"kind":"learnings","text":"Check the run path.","source":{"type":"learnings","id":"run-path"},"paths":["src/A.php"]}]}' ;;
  none) printf '%s\n' '{"queried":["learnings"],"items":[]}' ;;
  usage) exit 1 ;;
  *) exit 2 ;;
  esac ;;
stats) [[ "$FAKE_MODE" != stats-fails ]] || exit 2 ;;
esac
FAKE
  chmod +x fake-binary
  export FAKE_LOG="$scratch/log"
  export AUDIT_TRAIL_FILE="$scratch/.claude/run/t.audit" AUDIT_TRAIL_ROLE=krang
  : >"$AUDIT_TRAIL_FILE"

  check() {
    if [[ "$1" -eq 0 ]]; then printf 'ok    %s\n' "$CHECK_NAME"; else printf 'FAIL  %s\n' "$CHECK_NAME" >&2; fails=$((fails + 1)); fi
  }
  run() { FAKE_MODE="$1" "$script" "${@:2}" --binary ./fake-binary; }
  local brief=.claude/run/t.md

  CHECK_NAME='an unrecorded dispatch is refused until the search ran'
  code=0
  "$script" require --phase implementation --brief "$brief" --role donatello 2>"$scratch/err" || code=$?
  if test "$code" -eq 3 && grep -q 'no code-review memory search is recorded' "$scratch/err"; then check 0; else check 1; fi

  CHECK_NAME='a match writes the slice, the record, and one memory-read audit line'
  out="$(run match read --phase implementation --brief "$brief" --role donatello --path src/A.php)"
  if test "$(jq -r '.status + " " + (.slugs | join(","))' <<<"$out")" == 'matched run-path,adapter-pin' \
    && grep -q '^## Project memory — donatello$' .claude/run/t.memory-read-donatello-implementation-initial.md \
    && grep -q '^Known pitfalls to check:$' .claude/run/t.memory-read-donatello-implementation-initial.md \
    && grep -q '^Source slugs: run-path, adapter-pin$' .claude/run/t.memory-read-donatello-implementation-initial.md \
    && grep -q '|memory-read|' "$AUDIT_TRAIL_FILE" && grep -q 'run-path,adapter-pin' "$AUDIT_TRAIL_FILE"; then check 0; else check 1; fi

  CHECK_NAME='the query is an argv with the run directory, the paths, and the limit 3'
  if grep -q 'memory query --role donatello --path src/A.php --limit 3 --run-dir .claude/run' "$FAKE_LOG"; then check 0; else check 1; fi

  CHECK_NAME='the intermediate request, candidates, and package files are removed'
  if test ! -e .claude/run/t.memory-read-donatello-implementation-initial.request.json \
    && test ! -e .claude/run/t.memory-read-donatello-implementation-initial.candidates.json \
    && test ! -e .claude/run/t.memory-read-donatello-implementation-initial.package.json; then check 0; else check 1; fi

  CHECK_NAME='the recorded dispatch passes require'
  if "$script" require --phase implementation --brief "$brief" --role donatello >/dev/null; then check 0; else check 1; fi

  CHECK_NAME='an offer records the displayed slugs once and a second call changes nothing'
  : >"$FAKE_LOG"
  run match offer --phase implementation --brief "$brief" --role donatello
  run match offer --phase implementation --brief "$brief" --role donatello
  if test "$(grep -c 'memory stats' "$FAKE_LOG")" -eq 1 && grep -q 'memory stats --offer run-path --offer adapter-pin --run-dir .claude/run' "$FAKE_LOG" \
    && test "$(grep -c '"event":"offer"' .claude/run/t.memory-reads)" -eq 1; then check 0; else check 1; fi

  CHECK_NAME='a record with no match is never offered'
  run none read --phase review --brief "$brief" --role leonardo --path src/A.php >/dev/null
  : >"$FAKE_LOG"
  run none offer --phase review --brief "$brief" --role leonardo
  if test ! -s "$FAKE_LOG" && test "$(run none require --phase review --brief "$brief" --role leonardo | jq -r .status)" == none; then check 0; else check 1; fi

  CHECK_NAME='an unavailable memory is recorded, fails open, and leaves a note'
  out="$(run unavailable read --phase review --brief "$brief" --role raphael --path src/A.php)"
  if test "$(jq -r .status <<<"$out")" == unavailable && grep -q '|note|code-review memory read for raphael' "$AUDIT_TRAIL_FILE" \
    && run unavailable require --phase review --brief "$brief" --role raphael >/dev/null; then check 0; else check 1; fi

  CHECK_NAME='a usage error of the query is recorded and fails open'
  out="$(run usage read --phase review --brief "$brief" --role baxter --path src/A.php)"
  if test "$(jq -r .status <<<"$out")" == usage; then check 0; else check 1; fi

  CHECK_NAME='a missing binary is recorded as unavailable'
  out="$("$script" read --phase review --brief "$brief" --role casey --path src/A.php --binary ./missing)"
  if test "$(jq -r .status <<<"$out")" == unavailable; then check 0; else check 1; fi

  CHECK_NAME='a read with no path is recorded and runs no query'
  : >"$FAKE_LOG"
  out="$(run match read --phase review --brief "$brief" --role splinter)"
  if test "$(jq -r .status <<<"$out")" == no-terms && test ! -s "$FAKE_LOG"; then check 0; else check 1; fi

  CHECK_NAME='the review phase reads several roles in one call'
  out="$(run match read --phase review --key round2 --brief "$brief" --role leonardo --role raphael --path src/A.php)"
  if test "$(wc -l <<<"$out" | tr -d ' ')" -eq 2; then check 0; else check 1; fi

  CHECK_NAME='a record of round one does not satisfy round two'
  code=0
  "$script" require --phase review --key round3 --brief "$brief" --role leonardo 2>/dev/null || code=$?
  if test "$code" -eq 3; then check 0; else check 1; fi

  CHECK_NAME='a lost slice file refuses the dispatch'
  rm -f .claude/run/t.memory-read-donatello-implementation-initial.md
  code=0
  "$script" require --phase implementation --brief "$brief" --role donatello 2>/dev/null || code=$?
  if test "$code" -eq 3; then check 0; else check 1; fi

  CHECK_NAME='the critical phase needs a key, takes symbols and a defect kind, and uses limit 5'
  code=0
  "$script" read --phase critical --brief "$brief" --role donatello --path src/A.php 2>/dev/null || code=$?
  : >"$FAKE_LOG"
  out="$(run match read --phase critical --key r2 --brief "$brief" --role donatello --path src/A.php --symbol Foo::bar --category logic --cause-key null-guard)"
  if test "$code" -eq 1 && grep -q 'memory query --role donatello --path src/A.php --symbol Foo::bar --category logic --cause-key null-guard --limit 5 --run-dir .claude/run' "$FAKE_LOG" \
    && grep -q '^Earlier solutions of matching findings:$' .claude/run/t.memory-read-donatello-critical-r2.md; then check 0; else check 1; fi

  CHECK_NAME='the preventive phases refuse a symbol and a limit'
  code=0
  "$script" read --phase review --brief "$brief" --role leonardo --path src/A.php --symbol Foo 2>/dev/null || code=$?
  if test "$code" -eq 1; then check 0; else check 1; fi

  CHECK_NAME='the implementation phase searches for donatello only'
  code=0
  "$script" read --phase implementation --brief "$brief" --role leonardo --path src/A.php 2>/dev/null || code=$?
  if test "$code" -eq 1; then check 0; else check 1; fi

  CHECK_NAME='a brief outside the run directory is refused'
  code=0
  "$script" read --phase review --brief ../x.md --role leonardo --path src/A.php 2>/dev/null || code=$?
  if test "$code" -eq 1; then check 0; else check 1; fi

  CHECK_NAME='under Codex the run directory is .codex/run'
  : >"$FAKE_LOG"
  run match read --phase implementation --brief .codex/run/t.md --role donatello --path src/A.php >/dev/null
  if grep -q -- '--run-dir .codex/run' "$FAKE_LOG" && test -f .codex/run/t.memory-reads; then check 0; else check 1; fi

  CHECK_NAME='a failed offer is a note and the dispatch is unchanged'
  run match read --phase review --key round9 --brief "$brief" --role leonardo --path src/A.php >/dev/null
  run stats-fails offer --phase review --key round9 --brief "$brief" --role leonardo
  if grep -q 'memory stats --offer failed' "$AUDIT_TRAIL_FILE"; then check 0; else check 1; fi

  CHECK_NAME='a search before its dispatch is on time and the dispatch check sees no dispatch yet'
  local dispatches=.claude/run/t.dispatches
  code=0
  "$script" dispatched --phase critical --key r4 --brief "$brief" || code=$?
  out="$(run match read --phase critical --key r4 --brief "$brief" --role donatello --path src/A.php)"
  if test "$code" -eq 3 && test "$(jq -r .late <<<"$out")" == false; then check 0; else check 1; fi

  CHECK_NAME='a search after its dispatch is recorded late, noted, and never offered'
  printf '%s\n' 'leonardo:cr|abc|4|delivered|2026-12-18T10:00:00Z' 'donatello:fix|abc|4|dispatched|2026-12-18T10:01:00Z' >"$dispatches"
  out="$(run match read --phase critical --key r4 --brief "$brief" --role donatello --path src/A.php)"
  : >"$FAKE_LOG"
  run match offer --phase critical --key r4 --brief "$brief" --role donatello
  if test "$(jq -r .late <<<"$out")" == true && test ! -s "$FAKE_LOG" \
    && grep -q '|note|code-review memory read for donatello (critical, r4)|late: searched after its dispatch' "$AUDIT_TRAIL_FILE" \
    && test "$(jq -cs '[.[] | select(.event == "offer" and .key == "r4")] | length' .claude/run/t.memory-reads)" -eq 0; then check 0; else check 1; fi

  CHECK_NAME='the dispatch check finds this run'"'"'s fix of the round and no other round'
  code=0
  "$script" dispatched --phase critical --key r3 --brief "$brief" || code=$?
  if "$script" dispatched --phase critical --key r4 --brief "$brief" && test "$code" -eq 3; then check 0; else check 1; fi

  CHECK_NAME='a search after a failed dispatch is on time for the next dispatch'
  printf '%s\n' 'donatello:fix|abc|4|failed|2026-12-18T10:02:00Z' >>"$dispatches"
  out="$(run none read --phase critical --key r4 --brief "$brief" --role donatello --path src/A.php)"
  if test "$(jq -r .late <<<"$out")" == false; then check 0; else check 1; fi

  CHECK_NAME='a first-round search after the review dispatch is late, and the implementation search maps to its dispatch'
  printf '%s\n' 'donatello:impl|-|1|dispatched|2026-12-18T09:00:00Z' \
    'donatello:impl|-|1|delivered|2026-12-18T09:30:00Z' 'leonardo:cr|abc|1|dispatched|2026-12-18T10:03:00Z' >>"$dispatches"
  out="$(run none read --phase review --key round1 --brief .claude/run/t.md --role raphael --path src/A.php)"
  if test "$(jq -r .late <<<"$out")" == true && "$script" dispatched --phase implementation --brief "$brief" \
    && test "$(run none read --phase review --key round2 --brief "$brief" --role leonardo --path src/A.php | jq -r .late)" == false; then check 0; else check 1; fi

  CHECK_NAME='a first-round search after the collect dispatch is late and never offered, whatever the walkthrough did'
  printf '%s\n' 'leonardo:collect|abc|1|dispatched|2026-12-18T10:00:00Z' 'raphael|abc|1|failed|2026-12-18T10:01:00Z' >"$dispatches"
  out="$(run match read --phase review --key round1 --brief "$brief" --role leonardo --path src/A.php)"
  : >"$FAKE_LOG"
  run match offer --phase review --key round1 --brief "$brief" --role leonardo
  if test "$(jq -r .late <<<"$out")" == true && test ! -s "$FAKE_LOG"; then check 0; else check 1; fi
  rm -f "$dispatches"

  CHECK_NAME='the report names each search with its role, paths, and offered slugs or none matched'
  out="$("$script" report --brief "$brief")"
  if grep -qx 'implementation/initial donatello: matched; paths 1 (src/A.php); offered run-path, adapter-pin' <<<"$out" \
    && grep -qx 'review/round1 leonardo: none; paths 1 (src/A.php); none matched' <<<"$out" \
    && grep -qx 'review/round1 splinter: no-terms; paths 0 (none); no lessons offered' <<<"$out" \
    && grep -qx 'critical/r2 donatello: matched; paths 1 (src/A.php); symbols Foo::bar; matched run-path, adapter-pin, not offered' <<<"$out" \
    && grep -qx 'review/round9 leonardo: matched; paths 1 (src/A.php); offered run-path, adapter-pin (offer statistics not recorded)' <<<"$out" \
    && grep -qx 'critical/r4 donatello: matched; paths 1 (src/A.php); matched run-path, adapter-pin, not offered; late: searched after its dispatch' <<<"$out" \
    && grep -qx 'review/round1 raphael: none; paths 1 (src/A.php); none matched; late: searched after its dispatch' <<<"$out"; then check 0; else check 1; fi

  # Agent memory adapter
  CHECK_NAME='the beta sends receipts only to the same agent memory run'
  cp fake-binary ai-agent-memory
  : >"$FAKE_LOG"
  local beta=(--phase critical --key r5 --role donatello --brief .codex/run/beta.md)
  out="$(PATH="$scratch:$PATH" FAKE_MODE=match "$script" read "${beta[@]}" --path src/A.php --agent-memory-run trial-1)"
  PATH="$scratch:$PATH" "$script" offer "${beta[@]}" --agent-memory-run trial-2
  PATH="$scratch:$PATH" "$script" offer "${beta[@]}" --agent-memory-run trial-1
  if jq -e '.status == "matched" and .agent_run == "trial-1"' <<<"$out" >/dev/null \
    && grep -qx 'receipt trial-1' "$FAKE_LOG" && test "$(grep -c 'memory stats' "$FAKE_LOG")" -eq 1; then check 0; else check 1; fi

  CHECK_NAME='two runs on the same brief have separate receipts and reports'
  out="$(PATH="$scratch:$PATH" FAKE_MODE=match "$script" read "${beta[@]}" --path src/A.php --agent-memory-run trial-2)"
  if test "$(jq -r .agent_run <<<"$out")" == trial-2 \
    && test "$(PATH="$scratch:$PATH" "$script" report --brief .codex/run/beta.md | grep -c 'not offered')" -eq 1; then check 0; else check 1; fi

  CHECK_NAME='retry a failed beta offer and suppress a repeated success'
  PATH="$scratch:$PATH" FAKE_MODE=stats-fails "$script" offer "${beta[@]}" --agent-memory-run trial-2
  PATH="$scratch:$PATH" "$script" offer "${beta[@]}" --agent-memory-run trial-2
  PATH="$scratch:$PATH" "$script" offer "${beta[@]}" --agent-memory-run trial-2
  if test "$(grep -c '^receipt trial-2$' "$FAKE_LOG")" -eq 2 \
    && jq -se '[.[] | select(.event=="offer") | [.agent_run,.status]] == [["trial-1","recorded"],["trial-2","failed"],["trial-2","recorded"]]' .codex/run/beta.memory-reads >/dev/null; then check 0; else check 1; fi

  CHECK_NAME='a late read never inherits a receipt from an earlier dispatch'
  printf '%s\n' 'donatello:fix|abc|5|dispatched|2026-12-18T10:01:00Z' >.codex/run/beta.dispatches
  PATH="$scratch:$PATH" FAKE_MODE=match "$script" read "${beta[@]}" --path src/A.php --agent-memory-run trial-1 >/dev/null
  if grep -q 'not offered; late:' <<<"$("$script" report --brief .codex/run/beta.md | tail -1)"; then check 0; else check 1; fi

  CHECK_NAME='the report of a run with no search says so'
  if test "$("$script" report --brief .claude/run/empty.md)" == 'no code-review memory search recorded'; then check 0; else check 1; fi

  mkdir -p consumer
  echo '{}' >consumer/composer.json
  cp fake-binary composer
  cd consumer
  git init -q .
  cp ../.gitignore .
  export PATH="$scratch:$PATH"
  local auto=(--phase review --role leonardo --brief .codex/run/auto.md) id
  : >"$FAKE_LOG"
  CHECK_NAME='automatic reads initialize the primary and reuse a run across roles and retries'
  out="$(FAKE_MODE=match "$script" read "${auto[@]}" --role raphael --path src/A.php)"
  id="$(jq -sr '.[0].agent_run' <<<"$out")"
  "$script" offer "${auto[@]}"
  "$script" offer "${auto[@]}"
  if [[ "$id" =~ ^olympus-[0-9a-f]{32}$ ]] && jq -se --arg id "$id" 'length == 2 and all(.automatic and .agent_run==$id)' <<<"$out" >/dev/null \
    && grep -qx init "$FAKE_LOG" && test "$(grep -cx "receipt $id" "$FAKE_LOG")" -eq 1 && ! grep -q '^fallback' "$FAKE_LOG"; then check 0; else check 1; fi

  CHECK_NAME='an empty primary result does not expose a legacy lesson'
  out="$(FAKE_MODE=none "$script" read "${auto[@]}" --key empty --path src/A.php)"
  if jq -e --arg id "$id" '.status=="none" and .agent_run==$id' <<<"$out" >/dev/null && ! grep -q '^fallback' "$FAKE_LOG"; then check 0; else check 1; fi

  CHECK_NAME='a failed primary query falls back and its receipt stays local after recovery'
  out="$(FAKE_MODE=unavailable "$script" read "${auto[@]}" --key fallback --path src/A.php)"
  FAKE_MODE=match "$script" offer "${auto[@]}" --key fallback
  if jq -e '.status=="matched" and .agent_run==null' <<<"$out" >/dev/null && grep -qx 'fallback stats' "$FAKE_LOG"; then check 0; else check 1; fi

  CHECK_NAME='initialization failure falls back to the original store'
  out="$(FAKE_MODE=init-fails "$script" read "${auto[@]}" --key init --path src/A.php)"
  if jq -e '.status=="matched" and .agent_run==null' <<<"$out" >/dev/null; then check 0; else check 1; fi
  CHECK_NAME='an automatic receipt refuses a PATH symlink into the project and allows a trusted retry'
  out="$(FAKE_MODE=match "$script" read "${auto[@]}" --key trust --path src/A.php)"
  cp ../fake-binary local-tool
  ln -s "$PWD/local-tool" ../untrusted-link-target
  mkdir ../shadow
  ln -s "$scratch/untrusted-link-target" ../shadow/ai-agent-memory
  : >"$FAKE_LOG"
  PATH="$scratch/shadow:$PATH" "$script" offer "${auto[@]}" --key trust
  if [[ ! -s "$FAKE_LOG" ]] && "$script" offer "${auto[@]}" --key trust && grep -qx "receipt $id" "$FAKE_LOG"; then check 0; else check 1; fi


  [[ "$fails" -eq 0 ]] || { printf '%s: %d check(s) failed\n' "$PROG" "$fails" >&2; return 4; }
)

case "${1:-}" in
--self-test) self_test ;;
read) shift; cmd_read "$@" ;;
require) shift; cmd_require "$@" ;;
offer) shift; cmd_offer "$@" ;;
report) shift; cmd_report "$@" ;;
dispatched) shift; cmd_dispatched "$@" ;;
*) usage; exit 1 ;;
esac
