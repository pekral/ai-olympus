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

exec "$HOME/.local/bin/ai-team" queue select
