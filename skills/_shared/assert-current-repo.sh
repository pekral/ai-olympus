#!/usr/bin/env bash
# assert-current-repo.sh — verify GitHub API access and write permission for a repository.
# The historical filename is kept for callers. No checkout or remote comparison is required.
# Usage: assert-current-repo.sh <GitHub URL|owner/repo> | --self-test
# Success: canonical owner/repo on stdout, exit 0.
# Exits: 1 invalid input; 2 missing gh; 4 no write permission; 5 API verification failed.
# Every non-zero exit stops the operation. No clone, export, install, or file hash is required.
set -euo pipefail

reference_nwo() {
  local ref="$1" path owner repo segment
  case "$ref" in
    *$'\n'* | *$'\r'* | *%* | *\\*) return 1 ;;
  esac
  if [[ "$ref" == *://* ]]; then
    [[ "$ref" =~ ^https?://([Ww][Ww][Ww]\.)?[Gg][Ii][Tt][Hh][Uu][Bb]\.[Cc][Oo][Mm]/ ]] || return 1
    path="${ref#*://}"
    path="${path#*/}"
    path="${path%%\?*}"
    path="${path%%#*}"
    path="${path%/}"
  else
    path="$ref"
    [[ "$path" == */* && "${path#*/}" != */* ]] || return 1
  fi
  local segments=()
  IFS='/' read -r -a segments <<<"$path"
  for segment in "${segments[@]}"; do
    [[ "$segment" != . && "$segment" != .. ]] || return 1
  done
  owner="${segments[0]-}"
  repo="${segments[1]-}"
  repo="${repo%.git}"
  [[ "$owner" =~ ^[A-Za-z0-9_.-]+$ && "$repo" =~ ^[A-Za-z0-9_.-]+$ ]] || return 1
  [[ "$owner" != . && "$owner" != .. && "$repo" != . && "$repo" != .. ]] || return 1
  printf '%s/%s' "$owner" "$repo"
}

self_test() {
  local tmp script failures=0
  script="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/${0##*/}"
  SELF_TEST_TMP="$(mktemp -d)"
  trap 'rm -rf -- "$SELF_TEST_TMP"' EXIT
  tmp="$SELF_TEST_TMP"
  mkdir "$tmp/bin" "$tmp/no-checkout"
  cat > "$tmp/bin/gh" <<'STUB'
#!/usr/bin/env bash
[[ "$1" == api && "$2" == --hostname && "$3" == github.com && "$4" == repos/pekral/ai-olympus && "$5" == --jq ]] || exit 91
printf '%s\n' "$*" >> "$API_CALLS"
case "$API_MODE" in
  write) reply='{"full_name":"pekral/ai-olympus","permissions":{"push":true}}' ;;
  read) reply='{"full_name":"pekral/ai-olympus","permissions":{"pull":true,"push":false}}' ;;
  missing) reply='{"full_name":"pekral/ai-olympus"}' ;;
  malformed) printf 'null\n'; exit 0 ;;
  failure) exit 1 ;;
esac
printf '%s\n' "$reply" | jq -r "$6"
STUB
  cat > "$tmp/bin/git" <<'STUB'
#!/usr/bin/env bash
printf 'unexpected git invocation\n' >> "$API_CALLS"
exit 92
STUB
  cp "$tmp/bin/git" "$tmp/bin/ssh"
  chmod +x "$tmp/bin/gh" "$tmp/bin/git" "$tmp/bin/ssh"

  check() {
    local label="$1" mode="$2" expected="$3" reference="$4" status=0 output
    : > "$tmp/calls"
    output="$(cd "$tmp/no-checkout" && API_MODE="$mode" API_CALLS="$tmp/calls" PATH="$tmp/bin:$PATH" bash "$script" "$reference" 2>&1)" || status=$?
    if [[ "$status" == "$expected" ]] && ! grep -q 'unexpected' "$tmp/calls"; then
      if [[ "$expected" != 0 || "$output" == pekral/ai-olympus ]]; then
        printf 'ok: %s\n' "$label"
        return
      fi
    fi
    printf 'FAIL: %s (exit %s, expected %s): %s\n' "$label" "$status" "$expected" "$output" >&2
    failures=$((failures + 1))
  }

  check 'write access is verified without a checkout or git command' write 0 pekral/ai-olympus
  check 'an issue URL uses the repository API' write 0 https://github.com/pekral/ai-olympus/issues/1
  check 'a pull request URL uses the repository API' write 0 https://github.com/pekral/ai-olympus/pull/1
  check 'a trailing .git and slash are accepted' write 0 https://github.com/pekral/ai-olympus.git/
  check 'read-only access is refused' read 4 pekral/ai-olympus
  check 'missing permissions are refused' missing 4 pekral/ai-olympus
  check 'a failed API call never verifies access' failure 5 pekral/ai-olympus
  check 'a malformed API result never verifies access' malformed 5 pekral/ai-olympus
  local ref
  for ref in https://github.com.evil.example/pekral/ai-olympus https://github.com/pekral/ai-olympus/../../other/repo https://github.com/pekral%2fother/ai-olympus 'https://github.com/*/*' 'https://github.com/pekral/ai-olympus\foo' 'pekral/../other' $'pekral/ai-olympus\nother/repo'; do
    check "invalid reference: $ref" write 1 "$ref"
    if [[ -s "$tmp/calls" ]]; then
      printf 'FAIL: invalid input reached the API\n' >&2
      failures=$((failures + 1))
    fi
  done
  [[ "$failures" == 0 ]]
}

if [[ "${1:-}" == --self-test ]]; then
  self_test
  exit $?
fi
if [[ $# != 1 ]] || ! repository="$(reference_nwo "$1")"; then
  printf 'Usage: assert-current-repo.sh <GitHub URL|owner/repo>\n' >&2
  exit 1
fi
if ! command -v gh >/dev/null 2>&1; then
  printf 'assert-current-repo.sh: required tool not found: gh\n' >&2
  exit 2
fi
if ! verified="$(gh api --hostname github.com "repos/$repository" --jq 'if .permissions.push == true then .full_name else empty end' 2>/dev/null)"; then
  printf 'assert-current-repo.sh: GitHub API access could not be verified for %s\n' "$repository" >&2
  exit 5
fi
if [[ -z "$verified" ]]; then
  printf 'assert-current-repo.sh: write permission is required for %s\n' "$repository" >&2
  exit 4
fi
if [[ ! "$verified" =~ ^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$ ]] || ! reference_nwo "$verified" >/dev/null; then
  printf 'assert-current-repo.sh: invalid repository in GitHub API response\n' >&2
  exit 5
fi
printf '%s\n' "$verified"
