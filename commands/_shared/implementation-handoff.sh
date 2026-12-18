#!/usr/bin/env bash
# Owns the initial implementation's PR creation and acceptance after dispatch.
set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

blocked() {
  printf 'implementation-handoff: %s\n' "$1" >&2
  exit 3
}

valid_repo() {
  [[ "$1" =~ ^[A-Za-z0-9][A-Za-z0-9-]*/[A-Za-z0-9_.-]+$ && "${1#*/}" != . && "${1#*/}" != .. ]]
}

lookup_pr() {
  local intent="$1" repo head_repo branch base response
  repo="$(jq -r .repo <<<"$intent")"
  head_repo="$(jq -r .head_repo <<<"$intent")"
  branch="$(jq -r .branch <<<"$intent")"
  base="$(jq -r .base <<<"$intent")"
  response="$(gh api --hostname github.com --method GET --paginate --slurp "repos/$repo/pulls" \
    -f state=all -f "head=${head_repo%/*}:$branch" -f "base=$base")" || blocked 'could not query the recorded pull request'
  jq -ec --arg repo "$repo" --arg head_repo "$head_repo" --arg branch "$branch" --arg base "$base" '
    if type != "array" or any(.[]; type != "array") then error("invalid pull request response") else . end
    | flatten(1)
    | map(select((.head.repo.full_name | ascii_downcase) == ($head_repo | ascii_downcase)
        and .head.ref == $branch and .base.ref == $base
        and (.base.repo.full_name | ascii_downcase) == ($repo | ascii_downcase)))
    | if length == 0 then {status: "missing"}
      elif length == 1 and .[0].state == "open" then
        .[0] | if (.number | type == "number" and . > 0 and . == floor)
          and (.head.sha | type == "string" and test("^[0-9a-f]{40}$"))
          and (.html_url == ("https://github.com/" + .base.repo.full_name + "/pull/" + (.number | tostring)))
          then {status: "recovered", pr: .html_url, sha: .head.sha}
          else error("invalid pull request identity") end
      else error("recorded branch does not identify one open pull request") end
  ' <<<"$response" || blocked 'could not identify one open pull request'
}

recover_pr() {
  local journal="$1" repo="$2" intent result
  valid_repo "$repo" || blocked 'invalid repository'
  if [[ ! -e "$journal" && ! -L "$journal" ]]; then
    printf '%s\n' '{"status":"fresh"}'
    return
  fi
  [[ -f "$journal" && ! -L "$journal" ]] || blocked 'invalid pull request journal'
  intent="$(jq -ces --arg repo "$repo" '
    if length == 1 then .[0] else empty end
    | select(.version == 1 and .repo == $repo and
        (.head_repo | type == "string") and (.branch | type == "string") and (.base | type == "string"))
  ' "$journal")" || blocked 'invalid pull request journal'
  valid_repo "$(jq -r .head_repo <<<"$intent")" || blocked 'invalid head repository'
  git check-ref-format "refs/heads/$(jq -r .branch <<<"$intent")" || blocked 'invalid journal head branch'
  git check-ref-format "refs/heads/$(jq -r .base <<<"$intent")" || blocked 'invalid journal base branch'
  result="$(lookup_pr "$intent")" || exit 3
  [[ "$(jq -r .status <<<"$result")" == recovered ]] ||
    blocked 'PR creation outcome is unresolved; keep the journal and retry recovery'
  printf '%s\n' "$result"
}

open_pr() (
  local journal="$1" repo="$2" head_repo="$3" branch="$4" base="$5" title="$6" body="$7"
  local intent known temp head_arg
  if [[ -e "$journal" || -L "$journal" ]]; then
    recover_pr "$journal" "$repo"
    return
  fi
  valid_repo "$repo" || blocked 'invalid base repository'
  valid_repo "$head_repo" || blocked 'invalid head repository'
  git check-ref-format "refs/heads/$branch" || blocked 'invalid pull request head branch'
  git check-ref-format "refs/heads/$base" || blocked 'invalid pull request base branch'
  [[ -n "$title" && -r "$body" ]] || blocked 'missing pull request title or body'
  intent="$(jq -cn --arg repo "$repo" --arg head_repo "$head_repo" --arg branch "$branch" --arg base "$base" \
    '{version: 1, repo: $repo, head_repo: $head_repo, branch: $branch, base: $base}')"
  known="$(lookup_pr "$intent")" || exit 3

  # Publish the entire intent before the only remote mutation. An existing intent, even
  # after an ambiguous error, can only be reconciled. A concurrent caller cannot create again.
  temp="$(umask 077; mktemp "$journal.XXXXXX")"
  trap 'rm -f -- "$temp"' EXIT
  printf '%s\n' "$intent" >"$temp"
  if ! ln -- "$temp" "$journal"; then
    [[ -f "$journal" && ! -L "$journal" ]] || blocked 'could not reserve the pull request journal'
    recover_pr "$journal" "$repo"
    return
  fi
  [[ -f "$journal" && ! -L "$journal" ]] || blocked 'invalid pull request journal'
  if [[ "$(jq -r .status <<<"$known")" == missing ]]; then
    head_arg="$branch"
    [[ "$head_repo" == "$repo" ]] || head_arg="${head_repo%/*}:$branch"
    "$HERE/audit-trail.sh" run -- gh pr create --draft --repo "$repo" --head "$head_arg" --base "$base" \
      --title "$title" --body-file "$body" >/dev/null ||
      blocked 'PR creation did not return success; keep the journal and retry recovery'
    recover_pr "$journal" "$repo"
  else
    printf '%s\n' "$known"
  fi
)

accept_result() {
  local result_file="$1" dispatch="$2" journal="$3" repo="$4" manifest="$5" result pr
  [[ -f "$result_file" && ! -L "$result_file" ]] || blocked 'missing implementation result'
  result="$(cat -- "$result_file")"
  if ! "$HERE/check-handoff.sh" --file - --role implementation --dispatch "$dispatch" <<<"$result" >/dev/null; then
    blocked 'invalid implementation result or dispatch mismatch'
  fi
  case "$(jq -r .status <<<"$result")" in
    completed)
      pr="$(recover_pr "$journal" "$repo")" || exit 3
      jq -e --arg manifest "$manifest" --argjson pr "$pr" '
        $pr.status == "recovered" and .pr == $pr.pr and .sha == $pr.sha and .validation == $manifest
      ' <<<"$result" >/dev/null || blocked 'implementation result does not match the current PR head or manifest'
      [[ -f "$manifest" && ! -L "$manifest" ]] || blocked 'missing implementation manifest'
      jq -es --arg sha "$(jq -r .sha <<<"$result")" 'length == 1 and .[0].head_sha == $sha' "$manifest" >/dev/null ||
        blocked 'implementation manifest does not match the current PR head'
      ;;
    already_implemented)
      [[ ! -e "$journal" && ! -L "$journal" ]] || blocked 'an existing PR intent still needs recovery'
      ;;
  esac
  jq -c . <<<"$result"
}

self_test() (
  local scratch script result dispatch sha newer code
  scratch="$(mktemp -d)"
  trap 'rm -rf -- "$scratch"' EXIT
  script="$HERE/implementation-handoff.sh"
  mkdir "$scratch/bin" "$scratch/.claude" "$scratch/.claude/run"
  cd "$scratch"
  export IMPLEMENTATION_FIXTURE="$scratch"
  export AUDIT_TRAIL_ROLE=donatello AUDIT_TRAIL_FILE="$scratch/fixture.audit"
  touch "$AUDIT_TRAIL_FILE"
  export PATH="$scratch/bin:$PATH"
  sha=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa
  newer=bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb
  jq -cn --arg sha "$sha" '{
    number: 42, state: "open", html_url: "https://github.com/acme/app/pull/42",
    head: {ref: "codex/issue-42", sha: $sha, repo: {full_name: "acme/app"}},
    base: {ref: "master", repo: {full_name: "acme/app"}}
  }' >"$scratch/pr.json"
  cat >"$scratch/bin/gh" <<'STUB'
#!/usr/bin/env bash
set -euo pipefail
fixture="${IMPLEMENTATION_FIXTURE:?}"
case "$1 $2" in
  'api --hostname')
    printf '%s\n' "$@" >>"$fixture/lookup"
    if [[ -f "$fixture/remote.json" ]]; then
      jq -c '[[.]]' "$fixture/remote.json"
    else
      printf '%s\n' '[[]]'
    fi
    ;;
  'pr create')
    printf '%s\n' create >>"$fixture/creates"
    cp "$fixture/pr.json" "$fixture/remote.json"
    # The server opened the PR. The caller lost the response before handoff.
    exit 1
    ;;
  *) exit 88 ;;
esac
STUB
  chmod +x "$scratch/bin/gh"
  printf '%s\n' 'Body' >"$scratch/body"
  code=0
  "$script" new-dispatch .claude/run/t.md >"$scratch/out" 2>"$scratch/error" || code=$?
  [[ "$code" == 3 && ! -s "$scratch/out" ]]
  grep -Fq 'no code-review memory search is recorded' "$scratch/error"
  printf '%s\n' '{"event":"read","phase":"implementation","role":"donatello","key":"initial","status":"none","slice":null}' \
    >.claude/run/t.memory-reads
  dispatch="$("$script" new-dispatch .claude/run/t.md)"
  [[ "$dispatch" =~ ^[0-9a-f]{32}$ ]]
  printf '%s\n' 'ok    a dispatch ID is issued only after the memory search is recorded'
  result="$("$script" recover-pr "$scratch/journal" acme/app)"
  jq -e '.status == "fresh"' <<<"$result" >/dev/null
  [[ ! -e "$scratch/lookup" ]]
  code=0
  "$script" open-pr "$scratch/journal" acme/app acme/app codex/issue-42 master Title "$scratch/body" \
    >"$scratch/out" 2>"$scratch/error" || code=$?
  [[ "$code" == 3 && -f "$scratch/remote.json" && -f "$scratch/journal" ]]
  result="$("$script" recover-pr "$scratch/journal" acme/app)"
  jq -e --arg sha "$sha" '.status == "recovered" and .pr == "https://github.com/acme/app/pull/42" and .sha == $sha' <<<"$result" >/dev/null
  result="$("$script" open-pr "$scratch/journal" acme/app acme/app codex/retry master Title "$scratch/body")"
  jq -e '.pr == "https://github.com/acme/app/pull/42"' <<<"$result" >/dev/null
  [[ "$(cat "$scratch/creates")" == create ]]
  grep -Fxq 'head=acme:codex/issue-42' "$scratch/lookup"
  printf '%s\n' 'ok    lost response and new branch reuse the first PR; one create'

  jq -cn --arg sha "$sha" '{head_sha: $sha}' >"$scratch/manifest"
  jq -cn --arg sha "$sha" --arg validation "$scratch/manifest" --arg dispatch "$dispatch" \
    '{version: 1, status: "completed", pr: "https://github.com/acme/app/pull/42", $sha, $validation, $dispatch}' >"$scratch/result"
  "$script" accept "$scratch/result" "$dispatch" "$scratch/journal" acme/app "$scratch/manifest" >"$scratch/out"
  jq -e '.status == "completed"' "$scratch/out" >/dev/null
  code=0
  "$script" accept "$scratch/result" "$("$script" new-dispatch .claude/run/t.md)" "$scratch/journal" acme/app "$scratch/manifest" \
    >"$scratch/out" 2>"$scratch/error" || code=$?
  [[ "$code" == 3 && ! -s "$scratch/out" ]]
  grep -Fq 'dispatch mismatch' "$scratch/error"
  jq --arg sha "$newer" '.head.sha = $sha' "$scratch/pr.json" >"$scratch/remote.json"
  code=0
  "$script" accept "$scratch/result" "$dispatch" "$scratch/journal" acme/app "$scratch/manifest" \
    >"$scratch/out" 2>"$scratch/error" || code=$?
  [[ "$code" == 3 && ! -s "$scratch/out" ]]
  grep -Fq 'does not match the current PR head' "$scratch/error"
  printf '%s\n' 'ok    prior dispatch and stale head cannot advance the run'

  rm "$scratch/remote.json"
  code=0
  "$script" open-pr "$scratch/journal" acme/app acme/app codex/retry master Title "$scratch/body" \
    >"$scratch/out" 2>"$scratch/error" || code=$?
  [[ "$code" == 3 && ! -s "$scratch/out" && "$(cat "$scratch/creates")" == create ]]
  grep -Fq 'PR creation outcome is unresolved' "$scratch/error"
  printf '%s\n' 'ok    unresolved create never writes again'
)

case "${1:-}" in
  --self-test) self_test ;;
  new-dispatch)
    [[ $# -eq 2 ]] || blocked 'expected new-dispatch BRIEF'
    "$HERE/memory-read.sh" require --phase implementation --brief "$2" --role donatello >/dev/null ||
      blocked 'no code-review memory search is recorded for the initial implementation; run memory-read.sh read first'
    od -An -N16 -tx1 /dev/urandom | tr -d '[:space:]'
    printf '\n'
    ;;
  open-pr)
    [[ $# -eq 8 ]] || blocked 'expected open-pr JOURNAL REPO HEAD_REPO BRANCH BASE TITLE BODY_FILE'
    shift
    open_pr "$@"
    ;;
  recover-pr)
    [[ $# -eq 3 ]] || blocked 'expected recover-pr JOURNAL REPO'
    recover_pr "$2" "$3"
    ;;
  accept)
    [[ $# -eq 6 ]] || blocked 'expected accept RESULT DISPATCH JOURNAL REPO MANIFEST'
    shift
    accept_result "$@"
    ;;
  *) blocked 'expected new-dispatch, open-pr, recover-pr, or accept' ;;
esac
