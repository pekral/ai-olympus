#!/usr/bin/env bash
# quiet-run-check.sh — prove that a quiet review run published nothing.
#
# Why this exists
#   A quiet review run must publish nothing: the loop iterations of skills/process-code-review/SKILL.md
#   *Quiet review runs* and every review a caller starts with "do not publish". The reviewer's own handoff was
#   the only record of that, and a render template can still print a header line such as
#   `Linked-tracker mirror: posted …` in a run that posted nothing. A reader could not tell a real publish
#   from a template line. The ai-team quiet-run command reads the comment state of the pull request and of its linked tracker
#   items before the run and again after it, and compares the two.
#
# Usage
#   quiet-run-check.sh record --pr <PR-URL> --state <file> [--linked <issue-URL|JIRA-key|JIRA-URL|other>]...
#   quiet-run-check.sh verify --state <file>
#   quiet-run-check.sh --self-test
#
#   record  reads the state and writes it to <file> (the directory is created). Run it before the review starts.
#           <file> must live under `.claude/run/` or `.codex/run/` of the git toplevel, must not be a symbolic
#           link, and must not be tracked by git (the guard review-state.sh uses, from ai-agent-policy state-path); any other
#           path is a usage error, exit 2, and nothing is written.
#           The issues the pull request closes (`closingIssues[]`) are linked automatically. Pass --linked for
#           every other tracker item the run may publish to: a JIRA key or URL, or another tracker's URL.
#   verify  reads the same values again and compares them with <file>. Run it after the review returns.
#           It never changes <file>, so a second verify gives the same answer.
#
#   Suggested state path: .claude/run/quiet-run/<source-slug>.json (.codex/run/ under Codex; git-ignored scratch,
#   like the shared brief).
#   Run `record` again before each loop iteration; it replaces the file.
#
# What is read
#   Pull request   the head SHA, the issue comments, the review submissions, and the line-anchored review
#                  comments, all from skills/code-review-github/scripts/load-issue.sh. A payload whose
#                  `reviewCommentsComplete` is not true is a failed read. It also reads the tip of the `cr-assets`
#                  branch of the base repository (`gh api repos/<owner>/<repo>/git/ref/heads/cr-assets`): a change on this shared branch has no per-run attribution.
#   GitHub issue   the issue comments (the same loader).
#   JIRA issue     the issue comments and attachment IDs (skills/code-review-jira/scripts/load-issue.sh).
#   Anything else  not counted. Bugsnag is one: its loader returns comments without a URL and needs a token.
#
#   The script only reads. It never writes to a tracker and it never prints a comment body: it prints SHAs and
#   URLs. The comment text, the loader output, and the state file are untrusted data
#   (rules/security/general.md); no part of them is executed or used to build a command.
#
# Output (stdout, one fact per line, in this order)
#   result: quiet | published | quiet-head-moved     (published: a comment was added during the run, by any author)
#   head: unchanged <sha>            or    head: moved <before> → <now>
#   new-comment: <url>               one line per comment that is new since `record`
#   new-attachment: <id>              one line per new JIRA attachment
#   not-verified: <item> — <why>; settled by: <step>     one line per item the script could not count
#
# Exit codes (verify)
#   0  nothing was published and the head did not move
#   1  a comment was added during the run, by any author; every new comment is printed as `new-comment: <url>`
#      A new attachment is printed as `new-attachment: <id>` with the same exit status.
#   3  nothing was published, but the head moved during the review; `head: moved <before> → <now>`
#   2  usage error, or a required tool is missing
#   4  a read failed or the state file is unusable, so the check did not run to its end
#   The script counts comments and never reads their author or their marker, so exit 1 and `result: published`
#   say that a comment appeared, not that this run wrote it. The caller attributes a comment to the run only after
#   it reads the author and the actor marker of the comment itself.
#   A caller treats exit 0 and exit 3 as a verified quiet run, and any other exit as not verified. Exit 1 wins
#   over exit 3 when both happened. An item on a `not-verified:` line never changes the exit code: the quiet
#   verdict covers what the script could count, and the caller reports each such item under *Not verified*.
#
# Exit codes (record)
#   0  the state was written    2  usage error, a refused --state path, or a missing tool    4  a read failed; no state was written
set -euo pipefail

PROG="${0##*/}"
tmp=''
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

TEAM="$HOME/.local/bin/ai-team"
SKILLS_ROOT="$(cd "$HERE/.." && pwd)"

cmd_record() { "$TEAM" quiet-run "$SKILLS_ROOT" record "$@"; }
cmd_verify() { "$TEAM" quiet-run "$SKILLS_ROOT" verify "$@"; }

self_test() {
  local failures=0 checks=0 script="$HERE/$PROG"
  local sha_a="aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa" sha_b="bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb"
  local pr='https://github.com/acme/widgets/pull/7' issue='https://github.com/acme/widgets/issues/3'
  local out rc state

  command -v jq >/dev/null 2>&1 || { echo "quiet-run-check self-test: jq is required" >&2; return 2; }
  tmp="$(mktemp -d)"
  trap 'rm -rf "$tmp"' EXIT

  mkdir -p "$tmp/fx"
  # The state file must live under .claude/run/ of a git toplevel, so the tests run in a throw-away repository.
  git init -q "$tmp/repo"
  state="$tmp/repo/.claude/run/quiet-run/state.json"

  # Stub loaders: each serves the fixture file for its input, so a test rewrites the fixture between steps.
  cat >"$tmp/github-loader.sh" <<EOF
#!/usr/bin/env bash
case "\$1" in
  "$pr") cat "$tmp/fx/pr.json" ;;
  "$issue") cat "$tmp/fx/issue.json" ;;
  *) exit 3 ;;
esac
EOF
  cat >"$tmp/jira-loader.sh" <<EOF
#!/usr/bin/env bash
[[ -f "$tmp/fx/jira.fail" ]] && exit 3
cat "$tmp/fx/jira.json"
EOF
  chmod +x "$tmp/github-loader.sh" "$tmp/jira-loader.sh"
  SKILLS_ROOT="$tmp/skills"
  mkdir -p "$SKILLS_ROOT/code-review-github/scripts" "$SKILLS_ROOT/code-review-jira/scripts" "$tmp/bin"
  mv "$tmp/github-loader.sh" "$SKILLS_ROOT/code-review-github/scripts/load-issue.sh"
  mv "$tmp/jira-loader.sh" "$SKILLS_ROOT/code-review-jira/scripts/load-issue.sh"
  cat >"$tmp/bin/gh" <<'STUB'
#!/usr/bin/env bash
[[ "$*" == "api repos/acme/widgets/git/ref/heads/cr-assets" ]] || exit 1
[[ ! -f "$FX_DIR/assets.unread" ]] || exit 1
[[ -f "$FX_DIR/assets" ]] || { echo 'HTTP 404' >&2; exit 1; }
jq -Rn --arg sha "$(cat "$FX_DIR/assets")" '{object:{sha:$sha}}'
STUB
  chmod +x "$tmp/bin/gh"
  export FX_DIR="$tmp/fx" PATH="$tmp/bin:$PATH"

  # fixtures <head-sha> <issue-comment-ids> <review-ids> <review-comment-ids> — rewrite the fixtures
  # A comment id n is the URL https://github.com/acme/widgets/pull/7#issuecomment-n.
  fixtures() {
    local head="$1" ids="$2" reviews="$3" inline="$4" id
    {
      printf '{"kind":"pr","number":7,"repo":{"nameWithOwner":"acme/widgets"},"headRefOid":"%s",' "$head"
      printf '"comments":['
      local first=1
      for id in $ids; do
        [[ $first -eq 1 ]] || printf ','
        first=0
        printf '{"url":"https://github.com/acme/widgets/pull/7#issuecomment-%s"}' "$id"
      done
      printf '],"reviews":['
      first=1
      for id in $reviews; do
        [[ $first -eq 1 ]] || printf ','
        first=0
        printf '{"url":"https://github.com/acme/widgets/pull/7#pullrequestreview-%s"}' "$id"
      done
      printf '],"reviewComments":['
      first=1
      for id in $inline; do
        [[ $first -eq 1 ]] || printf ','
        first=0
        printf '{"url":"https://github.com/acme/widgets/pull/7#discussion_r%s"}' "$id"
      done
      printf '],"reviewCommentsComplete":true,"closingIssues":[{"url":"%s"}]}' "$issue"
    } >"$tmp/fx/pr.json"
  }
  issue_fixture() {
    local ids="$1" id first=1
    {
      printf '{"kind":"issue","number":3,"repo":{"nameWithOwner":"acme/widgets"},"comments":['
      for id in $ids; do
        [[ $first -eq 1 ]] || printf ','
        first=0
        printf '{"url":"https://github.com/acme/widgets/issues/3#issuecomment-%s"}' "$id"
      done
      printf ']}'
    } >"$tmp/fx/issue.json"
  }
  jira_fixture() {
    local ids="$1" id first=1
    {
      printf '{"key":"ACME-9","url":"https://acme.atlassian.net/browse/ACME-9","comments":['
      for id in $ids; do
        [[ $first -eq 1 ]] || printf ','
        first=0
        printf '{"id":"%s"}' "$id"
      done
      printf ']}'
    } >"$tmp/fx/jira.json"
  }

  expect() {
    local label="$1" want_rc="$2" want_text="${3:-}" got_rc="$4" output="$5"
    checks=$((checks + 1))
    if [[ "$got_rc" -eq "$want_rc" && ( -z "$want_text" || "$output" == *"$want_text"* ) ]]; then
      printf 'ok    %-70s exit %s\n' "$label" "$got_rc"
    else
      printf 'FAIL  %-70s expected exit %s with [%s], got exit %s: %s\n' "$label" "$want_rc" "$want_text" "$got_rc" "$output" >&2
      failures=$((failures + 1))
    fi
  }
  # run_verify <label> <want_rc> <want_text> — verify in the current process, so the stubs stay in force.
  run_verify() {
    set +e
    out="$(cmd_verify --state "$state" 2>&1)"
    rc=$?
    set -e
    expect "$1" "$2" "$3" "$rc" "$out"
  }
  record() {
    set +e
    out="$(cmd_record --state "$state" --pr "$pr" "$@" 2>&1)"
    rc=$?
    set -e
    [[ $rc -eq 0 ]] || { expect 'record writes the state' 0 '' "$rc" "$out"; failures=$((failures + 1)); }
  }

  # 1. nothing changed
  fixtures "$sha_a" "1 2" "10" "20"
  issue_fixture "1"
  record
  run_verify 'an unchanged state is a quiet run' 0 'result: quiet'
  run_verify 'an unchanged head is named' 0 "head: unchanged $sha_a"
  run_verify 'a second verify gives the same answer' 0 'result: quiet'

  # 2. publications
  fixtures "$sha_a" "1 2 3" "10" "20"
  run_verify 'a new pull request comment is a publish' 1 'new-comment: https://github.com/acme/widgets/pull/7#issuecomment-3'
  fixtures "$sha_a" "1 2" "10 11" "20"
  run_verify 'a new review submission is a publish' 1 'new-comment: https://github.com/acme/widgets/pull/7#pullrequestreview-11'
  fixtures "$sha_a" "1 2" "10" "20 21"
  run_verify 'a new line-anchored review comment is a publish' 1 'new-comment: https://github.com/acme/widgets/pull/7#discussion_r21'
  fixtures "$sha_a" "1 2" "10" "20"
  issue_fixture "1 2"
  run_verify 'a new comment on the closing issue is a publish' 1 'new-comment: https://github.com/acme/widgets/issues/3#issuecomment-2'

  # 2b. a review screenshot: the tip of cr-assets moved
  fixtures "$sha_a" "1 2" "10" "20"
  issue_fixture "1"
  printf '%s' "$sha_b" >"$tmp/fx/assets"
  run_verify 'a new shared tip alone cannot attribute a publish to this run' 0 "not-verified: shared cr-assets moved none → $sha_b"
  rm -f "$tmp/fx/assets"
  run_verify 'an unchanged cr-assets keeps the run quiet' 0 'result: quiet'
  touch "$tmp/fx/assets.unread"
  run_verify 'an unreadable cr-assets is not verified and never a publish' 0 'not-verified: cr-assets'
  rm -f "$tmp/fx/assets.unread"

  # 3. the head moved
  issue_fixture "1"
  fixtures "$sha_b" "1 2" "10" "20"
  run_verify 'a moved head without a publish is exit 3' 3 "head: moved $sha_a → $sha_b"
  run_verify 'a moved head names its result' 3 'result: quiet-head-moved'
  fixtures "$sha_b" "1 2 3" "10" "20"
  run_verify 'a publish with a moved head is exit 1' 1 "head: moved $sha_a → $sha_b"

  # 4. a deleted comment is not a publish
  fixtures "$sha_a" "1" "10" "20"
  run_verify 'a removed comment is not a publish' 0 'result: quiet'

  # 4a. a line-anchored review comment list the loader could not read is a failed read, never a quiet run
  fixtures "$sha_a" "1 2" "10" "20"
  jq -c '.reviewComments = [] | .reviewCommentsComplete = false' "$tmp/fx/pr.json" >"$tmp/fx/pr.partial" && mv "$tmp/fx/pr.partial" "$tmp/fx/pr.json"
  run_verify 'an unread line-anchored comment list is exit 4' 4 'a read failed'

  # 5. a count that grew without a URL
  fixtures "$sha_a" "1 2" "10" "20"
  printf '%s' '{"kind":"pr","number":7,"repo":{"nameWithOwner":"acme/widgets"},"headRefOid":"'"$sha_a"'","comments":[{"url":"https://github.com/acme/widgets/pull/7#issuecomment-1"},{"url":"https://github.com/acme/widgets/pull/7#issuecomment-2"},{"url":null}],"reviews":[{"url":"https://github.com/acme/widgets/pull/7#pullrequestreview-10"}],"reviewComments":[{"url":"https://github.com/acme/widgets/pull/7#discussion_r20"}],"reviewCommentsComplete":true,"closingIssues":[{"url":"'"$issue"'"}]}' >"$tmp/fx/pr.json"
  run_verify 'a comment without a URL is still counted' 1 'the comment count grew from 4 to 5'

  # 6. a linked JIRA issue
  fixtures "$sha_a" "1 2" "10" "20"
  issue_fixture "1"
  jira_fixture "100 101"
  record --linked ACME-9
  run_verify 'an unchanged JIRA issue is quiet' 0 'result: quiet'
  jq '.attachments = [{id:"88"}]' "$tmp/fx/jira.json" >"$tmp/fx/attached.json"
  cp "$tmp/fx/attached.json" "$tmp/fx/jira.json"
  run_verify 'a JIRA attachment with no new comment is visible in the quiet check' 1 'new-attachment:'
  jira_fixture "100 101 102"
  run_verify 'a new JIRA comment is a publish with its URL' 1 'new-comment: https://acme.atlassian.net/browse/ACME-9?focusedCommentId=102'
  jira_fixture ""
  run_verify 'an empty JIRA list is not verified, never quiet' 0 'not-verified: ACME-9'
  run_verify 'a JIRA gap explains how to settle it' 0 'settled by: list the comments of the JIRA issue with acli'
  jira_fixture "100 101"
  : >"$tmp/fx/jira.fail"
  run_verify 'a failed JIRA read is exit 4' 4 'a read failed'
  rm -f "$tmp/fx/jira.fail"
  jira_fixture ""
  record --linked ACME-9
  jira_fixture "100 101"
  run_verify 'an empty JIRA list recorded before the run is not verified' 0 'not-verified: ACME-9'
  checks=$((checks + 1))
  if [[ "$out" != *'new-comment:'* ]]; then
    printf 'ok    %-70s\n' 'an empty JIRA list recorded before the run reports no new comment'
  else
    printf 'FAIL  %-70s %s\n' 'an empty JIRA list recorded before the run reports no new comment' "$out" >&2
    failures=$((failures + 1))
  fi

  # 7. an item the script cannot count
  record --linked 'https://app.bugsnag.com/acme/web/errors/0123456789abcdef01234567'
  run_verify 'a Bugsnag item goes under not-verified with its step' 0 'settled by: open the error in the Bugsnag dashboard and check that its comment list has no entry newer than the start of the run'
  run_verify 'a Bugsnag item does not change the quiet verdict' 0 'result: quiet'

  # 8. refusals
  set +e
  out="$("$script" 2>&1)"; rc=$?
  set -e
  expect 'no argument is a usage error' 2 'Usage' "$rc" "$out"
  set +e
  out="$("$script" verify 2>&1)"; rc=$?
  set -e
  expect 'verify without --state is a usage error' 2 'Usage' "$rc" "$out"
  set +e
  out="$("$script" record --state "$tmp/x.json" --pr 'https://github.com/acme/widgets/issues/3' 2>&1)"; rc=$?
  set -e
  expect 'an issue URL as --pr is refused' 2 'pull request URL' "$rc" "$out"
  set +e
  out="$("$script" verify --state "$tmp/does-not-exist.json" 2>&1)"; rc=$?
  set -e
  expect 'a missing state file is exit 4' 4 'does not exist' "$rc" "$out"
  printf 'not json' >"$tmp/bad.json"
  set +e
  out="$("$script" verify --state "$tmp/bad.json" 2>&1)"; rc=$?
  set -e
  expect 'an unusable state file is exit 4' 4 'not a recorded state' "$rc" "$out"
  rm -f "$tmp/fx/pr.json"
  set +e
  out="$(cmd_record --state "$tmp/repo/.claude/run/quiet-run/y.json" --pr "$pr" 2>&1)"; rc=$?
  set -e
  expect 'a failed read at record is exit 4 and writes no state' 4 'a read failed' "$rc" "$out"
  checks=$((checks + 1))
  if [[ ! -e "$tmp/repo/.claude/run/quiet-run/y.json" ]]; then
    printf 'ok    %-70s\n' 'a failed record leaves no state file'
  else
    printf 'FAIL  %-70s\n' 'a failed record leaves no state file' >&2
    failures=$((failures + 1))
  fi

  # 9. the state path guard: record refuses a path outside the run directory, a symbolic link, a tracked file,
  # and a ".." component, and writes nothing.
  fixtures "$sha_a" "1 2" "10" "20"
  issue_fixture "1"
  refuse_state() {
    local label="$1" want_text="$2" path="$3" forbidden="$4"
    set +e
    out="$(cmd_record --state "$path" --pr "$pr" 2>&1)"
    rc=$?
    set -e
    expect "$label" 2 "$want_text" "$rc" "$out"
    [[ -n "$forbidden" ]] || return 0
    checks=$((checks + 1))
    if [[ ! -e "$forbidden" ]]; then
      printf 'ok    %-70s\n' "$label: nothing is written"
    else
      printf 'FAIL  %-70s\n' "$label: nothing is written" >&2
      failures=$((failures + 1))
    fi
  }
  refuse_state 'a state path outside any git checkout is refused' 'not inside a git checkout' \
    "$tmp/outside.json" "$tmp/outside.json"
  refuse_state 'a state path inside the repository but outside the run directory is refused' 'must live under .claude/run/' \
    "$tmp/repo/state.json" "$tmp/repo/state.json"
  refuse_state 'a ".." component in a missing directory is refused' '".." component' \
    "$tmp/repo/.claude/run/missing/../../../escape.json" "$tmp/repo/escape.json"
  ln -s "$tmp/target.json" "$tmp/repo/.claude/run/quiet-run/link.json"
  refuse_state 'a state path that is a symbolic link is refused' 'symbolic link' \
    "$tmp/repo/.claude/run/quiet-run/link.json" "$tmp/target.json"
  printf '{}\n' >"$tmp/repo/.claude/run/quiet-run/tracked.json"
  git -C "$tmp/repo" add -f .claude/run/quiet-run/tracked.json
  refuse_state 'a state path that git tracks is refused' 'tracked by git' \
    "$tmp/repo/.claude/run/quiet-run/tracked.json" ""

  if [[ "$failures" -gt 0 ]]; then
    echo "quiet-run-check self-test: $failures failure(s) of $checks" >&2
    return 4
  fi
  echo "quiet-run-check self-test: PASS ($checks checks)"
  return 0
}

main() {
  local sub="${1:-}"
  case "$sub" in
    --self-test) self_test; return $? ;;
    record) shift; cmd_record "$@" ;;
    verify) shift; cmd_verify "$@" ;;
    *) echo "Usage: $PROG record|verify|--self-test" >&2; return 2 ;;
  esac
}

main "$@"
