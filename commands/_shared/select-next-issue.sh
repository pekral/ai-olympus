#!/usr/bin/env bash
# select-next-issue.sh — choose one unclaimed GitHub issue for the unattended merge workflow.
#
# Usage:
#   select-next-issue.sh
#   select-next-issue.sh --self-test
#
# Output is one JSON object. `state` is `selected` with a canonical issue URL or
# `empty` when no issue can be claimed. API and authentication failures exit non-zero.

set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
source "$HERE/skill-path.sh" || exit 3
SKILL_ROOT="$(command_skill_root)" || exit 3
ASSERT_CURRENT_REPO="$SKILL_ROOT/_shared/assert-current-repo.sh"

repository_from_origin() {
  local remote owner repository

  remote="$(git config --get remote.origin.url)" || {
    printf 'select-next-issue.sh: origin remote is required\n' >&2
    return 1
  }

  case "$remote" in
  git@github.com:*)
    remote="${remote#git@github.com:}"
    ;;
  https://github.com/*)
    remote="${remote#https://github.com/}"
    ;;
  *)
    printf 'select-next-issue.sh: origin must point to github.com\n' >&2
    return 1
    ;;
  esac

  remote="${remote%.git}"
  [[ "$remote" =~ ^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$ ]] || {
    printf 'select-next-issue.sh: invalid GitHub origin\n' >&2
    return 1
  }

  owner="${remote%%/*}"
  repository="${remote#*/}"
  printf '%s/%s\n' "$owner" "$repository"
}

select_issue() {
  local repository issues issue number url

  repository="$(repository_from_origin)" || return
  bash "$ASSERT_CURRENT_REPO" "$repository" >/dev/null

  issues="$(gh api --hostname github.com --paginate "repos/$repository/issues?state=open&labels=Resolve_by_AI&per_page=100")"
  if ! issue="$(printf '%s\n' "$issues" | jq -sc '
    if all(.[]; type == "array") then
      [
        .[]
        | .[]
        | select(.pull_request == null)
        | select(.state == "open")
        | select(any(.labels[]?; .name == "Resolve_by_AI"))
        | select(any(.labels[]?; .name == "Resolve_by_AI:in-progress") | not)
      ]
      | sort_by(.created_at, .number)
      | first
    else
      error("GitHub API page is not an array")
    end
  ')"; then
    printf 'select-next-issue.sh: GitHub issue response could not be parsed\n' >&2
    return 1
  fi

  if [[ "$issue" == null ]]; then
    jq -cn --arg repository "$repository" '{state: "empty", repository: $repository}'
    return
  fi

  number="$(jq -r '.number' <<<"$issue")"
  [[ "$number" =~ ^[1-9][0-9]*$ ]] || {
    printf 'select-next-issue.sh: GitHub returned an invalid issue number\n' >&2
    return 1
  }

  url="https://github.com/$repository/issues/$number"
  jq -cn --arg repository "$repository" --arg url "$url" --argjson number "$number" \
    '{state: "selected", repository: $repository, issue_url: $url, issue_number: $number}'
}

self_test() {
  local temporary script output failures=0

  script="$HERE/${0##*/}"
  temporary="$(mktemp -d)"
  trap 'rm -rf "$temporary"' EXIT
  mkdir "$temporary/bin"

  cat > "$temporary/bin/git" <<'BASH'
#!/usr/bin/env bash
[[ "$1" == config && "$2" == --get && "$3" == remote.origin.url ]] || exit 91
printf '%s\n' 'git@github.com:pekral/ai-olympus.git'
BASH

  cat > "$temporary/bin/gh" <<'BASH'
#!/usr/bin/env bash
set -euo pipefail
if [[ "$1" == api && "$2" == --hostname && "$3" == github.com && "$4" == --paginate ]]; then
  case "${SELECT_NEXT_FIXTURE:-}" in
  selected)
    printf '%s\n' '[{"number":29,"state":"open","created_at":"2026-01-03T00:00:00Z","labels":[{"name":"Resolve_by_AI"}]}]'
    printf '%s\n' '[{"number":10,"state":"open","created_at":"2026-01-01T00:00:00Z","labels":[{"name":"Resolve_by_AI"}]},{"number":9,"state":"open","created_at":"2025-12-31T00:00:00Z","labels":[{"name":"Resolve_by_AI"},{"name":"Resolve_by_AI:in-progress"}]},{"number":8,"state":"open","created_at":"2025-12-30T00:00:00Z","labels":[{"name":"Resolve_by_AI"}],"pull_request":{"url":"https://api.github.com/repos/pekral/ai-olympus/pulls/8"}}]'
    ;;
  empty)
    printf '%s\n' '[{"number":9,"state":"open","created_at":"2025-12-31T00:00:00Z","labels":[{"name":"Resolve_by_AI"},{"name":"Resolve_by_AI:in-progress"}]}]'
    ;;
  malformed)
    printf '%s\n' '{not-json'
    ;;
  failure) exit 92 ;;
  *) exit 93 ;;
  esac
  exit 0
fi
if [[ "$1" == api && "$2" == --hostname ]]; then
  printf '%s\n' 'pekral/ai-olympus'
  exit 0
fi
exit 93
BASH

  chmod +x "$temporary/bin/git" "$temporary/bin/gh"

  output="$(PATH="$temporary/bin:$PATH" SELECT_NEXT_FIXTURE=selected bash "$script")" || failures=$((failures + 1))
  [[ "$output" == '{"state":"selected","repository":"pekral/ai-olympus","issue_url":"https://github.com/pekral/ai-olympus/issues/10","issue_number":10}' ]] || failures=$((failures + 1))

  output="$(PATH="$temporary/bin:$PATH" SELECT_NEXT_FIXTURE=empty bash "$script")" || failures=$((failures + 1))
  [[ "$output" == '{"state":"empty","repository":"pekral/ai-olympus"}' ]] || failures=$((failures + 1))

  PATH="$temporary/bin:$PATH" SELECT_NEXT_FIXTURE=malformed bash "$script" >/dev/null 2>&1 && failures=$((failures + 1))
  PATH="$temporary/bin:$PATH" SELECT_NEXT_FIXTURE=failure bash "$script" >/dev/null 2>&1 && failures=$((failures + 1))

  if [[ "$failures" != 0 ]]; then
    trap - EXIT
    rm -rf "$temporary"
    printf 'select-next-issue.sh: self-test failed\n' >&2
    return 1
  fi

  trap - EXIT
  rm -rf "$temporary"
  printf 'ok: selected oldest unclaimed issue and reported empty queue\n'
}

if [[ "${1:-}" == --self-test ]]; then
  [[ $# == 1 ]] || exit 1
  self_test
  exit $?
fi

[[ $# == 0 ]] || {
  printf 'Usage: select-next-issue.sh\n' >&2
  exit 1
}

select_issue
