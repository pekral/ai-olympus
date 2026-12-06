#!/usr/bin/env bash
# select-next-issue.sh — choose one unclaimed GitHub issue for the unattended merge workflow.
#
# Usage:
#   select-next-issue.sh
#   select-next-issue.sh --self-test
#
# Output is one JSON object. `state` is `selected` with a canonical issue URL or
# `empty` when no issue can be claimed. API and authentication failures exit non-zero.
#
# The issue title and body become the assignment of an unattended merge, so an issue is
# eligible only when its author holds write or admin permission on the repository.
# Only the author and accounts with write access can edit an issue's title and body,
# so a later edit can never come from an account without write access. An issue of any
# other author is skipped with a note on standard error, whatever its labels say.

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

author_can_write() {
  local repository="$1" login="$2" permission error

  [[ "$login" =~ ^[A-Za-z0-9]([A-Za-z0-9-]{0,37}[A-Za-z0-9])?$ ]] || return 1

  error="$(mktemp)"
  if ! permission="$(gh api --hostname github.com "repos/$repository/collaborators/$login/permission" --jq '.permission' 2>"$error")"; then
    if grep -q 'HTTP 404' "$error"; then
      rm -f "$error"
      return 1
    fi
    rm -f "$error"
    printf 'select-next-issue.sh: permission of the issue author could not be read\n' >&2
    return 2
  fi
  rm -f "$error"

  [[ "$permission" == admin || "$permission" == write ]]
}

select_issue() {
  local repository issues candidates number login url status

  repository="$(repository_from_origin)" || return
  bash "$ASSERT_CURRENT_REPO" "$repository" >/dev/null

  issues="$(gh api --hostname github.com --paginate "repos/$repository/issues?state=open&labels=Resolve_by_AI&per_page=100")"
  if ! candidates="$(printf '%s\n' "$issues" | jq -sr '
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
      | .[]
      | "\(.number) \(.user.login // "")"
    else
      error("GitHub API page is not an array")
    end
  ')"; then
    printf 'select-next-issue.sh: GitHub issue response could not be parsed\n' >&2
    return 1
  fi

  while read -r number login; do
    [[ -n "$number" ]] || continue
    [[ "$number" =~ ^[1-9][0-9]*$ ]] || {
      printf 'select-next-issue.sh: GitHub returned an invalid issue number\n' >&2
      return 1
    }

    status=0
    author_can_write "$repository" "$login" || status=$?
    if [[ "$status" == 2 ]]; then
      return 1
    fi
    if [[ "$status" != 0 ]]; then
      printf 'select-next-issue.sh: skipped issue #%s: its author has no write access to %s\n' "$number" "$repository" >&2
      continue
    fi

    url="https://github.com/$repository/issues/$number"
    jq -cn --arg repository "$repository" --arg url "$url" --argjson number "$number" \
      '{state: "selected", repository: $repository, issue_url: $url, issue_number: $number}'
    return
  done <<<"$candidates"

  jq -cn --arg repository "$repository" '{state: "empty", repository: $repository}'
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
    printf '%s\n' '[{"number":29,"state":"open","created_at":"2026-01-03T00:00:00Z","user":{"login":"maintainer"},"labels":[{"name":"Resolve_by_AI"}]}]'
    printf '%s\n' '[{"number":10,"state":"open","created_at":"2026-01-01T00:00:00Z","user":{"login":"maintainer"},"labels":[{"name":"Resolve_by_AI"}]},{"number":9,"state":"open","created_at":"2025-12-31T00:00:00Z","user":{"login":"maintainer"},"labels":[{"name":"Resolve_by_AI"},{"name":"Resolve_by_AI:in-progress"}]},{"number":8,"state":"open","created_at":"2025-12-30T00:00:00Z","user":{"login":"maintainer"},"labels":[{"name":"Resolve_by_AI"}],"pull_request":{"url":"https://api.github.com/repos/pekral/ai-olympus/pulls/8"}},{"number":7,"state":"open","created_at":"2025-12-29T00:00:00Z","user":{"login":"outsider"},"labels":[{"name":"Resolve_by_AI"}]}]'
    ;;
  empty)
    printf '%s\n' '[{"number":9,"state":"open","created_at":"2025-12-31T00:00:00Z","user":{"login":"maintainer"},"labels":[{"name":"Resolve_by_AI"},{"name":"Resolve_by_AI:in-progress"}]}]'
    ;;
  untrusted)
    printf '%s\n' '[{"number":7,"state":"open","created_at":"2025-12-29T00:00:00Z","user":{"login":"outsider"},"labels":[{"name":"Resolve_by_AI"}]},{"number":6,"state":"open","created_at":"2025-12-28T00:00:00Z","user":{"login":"reader"},"labels":[{"name":"Resolve_by_AI"}]},{"number":5,"state":"open","created_at":"2025-12-27T00:00:00Z","user":{"login":"bad;login"},"labels":[{"name":"Resolve_by_AI"}]}]'
    ;;
  permission-failure)
    printf '%s\n' '[{"number":10,"state":"open","created_at":"2026-01-01T00:00:00Z","user":{"login":"broken"},"labels":[{"name":"Resolve_by_AI"}]}]'
    ;;
  malformed)
    printf '%s\n' '{not-json'
    ;;
  failure) exit 92 ;;
  *) exit 93 ;;
  esac
  exit 0
fi
if [[ "$1" == api && "$2" == --hostname && "$3" == github.com && "$4" == repos/pekral/ai-olympus/collaborators/*/permission ]]; then
  case "$4" in
  */maintainer/permission) printf '%s\n' write ;;
  */reader/permission) printf '%s\n' read ;;
  */outsider/permission)
    printf '%s\n' 'gh: Not Found (HTTP 404)' >&2
    exit 1
    ;;
  *)
    printf '%s\n' 'gh: Server Error (HTTP 500)' >&2
    exit 1
    ;;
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

  output="$(PATH="$temporary/bin:$PATH" SELECT_NEXT_FIXTURE=selected bash "$script" 2>"$temporary/stderr")" || failures=$((failures + 1))
  [[ "$output" == '{"state":"selected","repository":"pekral/ai-olympus","issue_url":"https://github.com/pekral/ai-olympus/issues/10","issue_number":10}' ]] || failures=$((failures + 1))
  grep -q 'skipped issue #7: its author has no write access' "$temporary/stderr" || failures=$((failures + 1))

  output="$(PATH="$temporary/bin:$PATH" SELECT_NEXT_FIXTURE=untrusted bash "$script" 2>"$temporary/stderr")" || failures=$((failures + 1))
  [[ "$output" == '{"state":"empty","repository":"pekral/ai-olympus"}' ]] || failures=$((failures + 1))
  [[ "$(grep -c 'its author has no write access' "$temporary/stderr")" == 3 ]] || failures=$((failures + 1))

  PATH="$temporary/bin:$PATH" SELECT_NEXT_FIXTURE=permission-failure bash "$script" >/dev/null 2>&1 && failures=$((failures + 1))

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
