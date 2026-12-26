#!/usr/bin/env bash
# check-cr-header.sh — verify the `Merge verdict:` and `Security assessment:` header lines of a code-review
# comment before it is published.
#
# Why this exists
#   Both lines are defined in prose only: rules/code-review/general.md *Merge verdict* and *Security
#   assessment*, rendered from skills/code-review-github/templates/pr-comment-output.md. A content test pins
#   the template text, but nothing checked the comment a run actually rendered, so a review could publish
#   without the line, with the four security answers missing or out of order, or with a verdict that
#   contradicts its own two halves. This script reads the rendered body and says so before it is published.
#
#   The check covers BOTH lines, in one pass: the shape of each line is the whole contract, and a body that
#   fails either line is not published (skills/code-review-github/references/cr-wrapper-contract.md).
#
# Usage
#   check-cr-header.sh --file <body-file|->
#   check-cr-header.sh --self-test [<part>]
#   check-cr-header.sh --self-test-parts
#
#   --self-test  runs the checks of every part, or of the one part that is named. Each part is independent of the
#                others, so scripts/run-shell-self-tests.sh runs the parts as separate jobs. --self-test-parts
#                prints the part names, one per line.
#   --file  the rendered comment body (Markdown), or `-` to read it from standard input.
#
# What is checked
#   Merge verdict:       exactly one line, `<yes|no> — assignment met: <yes|no|no linked issue> · open Critical: <n>`,
#                        followed by ` · <blockers>` when the verdict is no. A no names at least one blocker. A yes
#                        never states an unmet assignment and never states an open Critical.
#   Security assessment: exactly one line, either `not applicable — the diff changes no code` or the four answers
#                        in this order: `untrusted data:` · `public exposure:` · `regression test:` ·
#                        `automatic rule:`. The regression test answer is `not required`, `present — <test>`, or
#                        `required — <unpinned guarantees>`.
#   Security point:      every entry `<n>. **Security point** …` outside a fence is exactly
#                        `<n>. **Security point** — **Linked issue:** <issue URL>`, where the URL is exactly a GitHub
#                        issue URL or a JIRA /browse/ URL, and no indented line continues it. A
#                        security known point carries only the link of the issue that already reports it, so the
#                        review describes nothing of it (rules/code-review/review-process.md *Known points*).
#   A line may be written with or without the Markdown bold around its label. A line inside a fenced code block
#   is a quotation and is not read. The whole body is read, not only the header block, by the parser in
#   skills/_shared/cr-header.sh that extract-findings.sh also uses.
#
#   The body is untrusted input (rules/security/general.md). It is read as data: no part of it is executed,
#   expanded, or used to build a command, a path, or a program, and no problem message repeats it.
#
# Output (stdout, JSON)
#   { "valid": true, "problems": [] }
#
# Exit codes
#   0  both lines are present and well-formed
#   1  usage error, or the body cannot be read
#   2  the check did not run to its end; nothing is written to stdout
#   3  at least one line is missing or malformed; the problems are in the output
set -euo pipefail

PROG="${0##*/}"
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

# The header block is parsed by the one parser both this script and extract-findings.sh share.
# shellcheck source=cr-header.sh
source "$HERE/cr-header.sh"
# shellcheck source=known-record.sh
source "$HERE/known-record.sh"

# json_string comes from the one shared definition.
# shellcheck source=json-string.sh
source "$HERE/json-string.sh"

usage() {
  cat >&2 <<'EOF'
Usage: check-cr-header.sh --file <body-file|->
       check-cr-header.sh --self-test [<part>]
       check-cr-header.sh --self-test-parts

Exit 3 when the `Merge verdict:` or the `Security assessment:` header line is missing or malformed, or when
a security known point carries more than its link.
EOF
}

# The independent parts of the self-test, in the order they run (skills/_shared/self-test-parts.sh owns the contract).
# The two timing parts are the slow ones.
SELF_TEST_PARTS=(scenarios timing-ascii timing-multibyte)

NOT_APPLICABLE='not applicable — the diff changes no code'
VERDICT_SHAPE='^(yes|no) — assignment met: (yes|no|no linked issue) · open Critical: ([0-9]+)( · (.+))?$'
ASSESSMENT_SHAPE='^untrusted data: (.+) · public exposure: (.+) · regression test: (.+) · automatic rule: (.+)$'
REGRESSION_SHAPE='^(not required|present — .+|required — .+)$'
ASSESSMENT_LABELS=('untrusted data:' 'public exposure:' 'regression test:' 'automatic rule:')
SECURITY_POINT_SHAPE='^[0-9]{1,3}\. \*\*Security point\*\*'
# The link is the exact issue URL that post-inline-review.sh accepts in the walkthrough row, and nothing follows it.
SECURITY_POINT_LINE='^[0-9]{1,3}\. \*\*Security point\*\* — \*\*Linked issue:\*\* https://(github\.com/[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+/issues/[1-9][0-9]{0,8}|[A-Za-z0-9.-]+/browse/[A-Z][A-Z0-9_]*-[1-9][0-9]{0,8})$'

emit() {
  local first=1 problem

  printf '{\n'
  printf '  "valid": %s,\n' "$([[ $# -eq 0 ]] && printf 'true' || printf 'false')"
  printf '  "problems": ['
  for problem in "$@"; do
    [[ "$first" -eq 1 ]] || printf ','
    first=0
    printf '\n    "%s"' "$(json_string "$problem")"
  done
  [[ "$first" -eq 1 ]] || printf '\n  '
  printf ']\n'
  printf '}\n'
}

check_merge_verdict() {
  local value="$1"

  if [[ ! "$value" =~ $VERDICT_SHAPE ]]; then
    printf '%s\n' 'Merge verdict: the line does not read "<yes|no> — assignment met: <yes|no|no linked issue> · open Critical: <n>"'
    return 0
  fi

  local verdict="${BASH_REMATCH[1]}" assignment="${BASH_REMATCH[2]}" critical="${BASH_REMATCH[3]}" blockers="${BASH_REMATCH[5]}"

  if [[ "$verdict" == 'no' && -z "$blockers" ]]; then
    printf '%s\n' 'Merge verdict: a "no" names no blocker after the open Critical count'
  fi
  if [[ "$verdict" == 'yes' && "$assignment" == 'no' ]]; then
    printf '%s\n' 'Merge verdict: a "yes" states that the assignment is not met'
  fi
  if [[ "$verdict" == 'yes' && "$((10#$critical))" -gt 0 ]]; then
    printf '%s\n' 'Merge verdict: a "yes" states an open Critical finding'
  fi
}

check_security_assessment() {
  local value="$1"

  [[ "$value" == "$NOT_APPLICABLE" ]] && return 0

  if [[ ! "$value" =~ $ASSESSMENT_SHAPE ]]; then
    local label missing=0
    for label in "${ASSESSMENT_LABELS[@]}"; do
      if [[ "$value" != *"$label"* ]]; then
        printf 'Security assessment: missing answer %s\n' "$label"
        missing=1
      fi
    done
    if [[ "$missing" -eq 0 ]]; then
      printf '%s\n' 'Security assessment: the four answers are out of order or one is empty'
    fi
    return 0
  fi

  if [[ ! "${BASH_REMATCH[3]}" =~ $REGRESSION_SHAPE ]]; then
    printf '%s\n' 'Security assessment: the regression test answer is not "not required", "present — <test>", or "required — <guarantees>"'
  fi
}

# check_line <label> <checker> — judge every header line parsed by cr_header_parse whose label is <label>.
# The labels are walked with `for … in`, never by index: bash 3.2 walks the whole array on every indexed read,
# so a body with many header lines would take quadratic time. Only a matching line is read by index.
check_line() {
  local label="$1" checker="$2"
  local -a values=()
  local i=0 count=0 name value problem

  # The `+` form keeps an empty array from failing under `set -u` in bash 3.2.
  for name in ${CR_HEADER_LABELS[@]+"${CR_HEADER_LABELS[@]}"}; do
    if [[ "$name" == "$label" ]]; then
      values[count]="${CR_HEADER_VALUES[$i]}"
      count=$((count + 1))
    fi
    i=$((i + 1))
  done

  if [[ "${#values[@]}" -eq 0 ]]; then
    printf '%s: the header line is missing\n' "$label"
    return 0
  fi
  if [[ "${#values[@]}" -gt 1 ]]; then
    printf '%s: the header line appears %s times, not once\n' "$label" "${#values[@]}"
  fi
  # The checker runs in a command substitution, never a process substitution: its exit code is read, so a
  # checker that dies stops this check too.
  local found
  for value in "${values[@]}"; do
    found="$(set -e; "$checker" "$value")"
    while IFS= read -r problem; do
      [[ -z "$problem" ]] || printf '%s\n' "$problem"
    done <<<"$found"
  done
}

# check_security_points <body> — a security known point carries only its link: an entry in any other shape, and an
# indented line that continues it, is refused, wherever it stands outside a fence.
check_security_points() {
  local line after=0
  # Every problem below starts on a line that holds `**Security point**`. A body without one skips the walk.
  [[ "$1" == *'**Security point**'* ]] || return 0
  cr_header_fence_reset
  while IFS= read -r line || [[ -n "$line" ]]; do
    line="${line%$'\r'}"
    if cr_header_fence_step "$line"; then
      after=0
      continue
    fi
    # A blank line keeps the entry open: an indented paragraph after it still continues the list item.
    [[ "$line" =~ [^[:space:]] ]] || continue
    if [[ "$after" -eq 1 && "$line" =~ ^[[:space:]]+[^[:space:]] ]]; then
      printf '%s\n' 'Known points: a security known point carries only its link; remove the line that continues it'
      return 0
    fi
    after=0
    # The shape holds the literal `**Security point**`, so a line without it skips the pattern.
    if [[ "$line" == *'**Security point**'* && "$line" =~ $SECURITY_POINT_SHAPE ]]; then
      if [[ ! "$line" =~ $SECURITY_POINT_LINE ]]; then
        printf '%s\n' 'Known points: a security known point carries only its link: <n>. **Security point** — **Linked issue:** <URL>'
        return 0
      fi
      after=1
    fi
  done <<<"$1"
}

# check_review_decisions <body> — the decision digest, the security counts it needs, and the tracked security gaps.
# One walk of the body reads the digest and the decision rows (known_record_step) and the rows of the tracked gaps;
# the problems are reported after it, in the order of the checks.
check_review_decisions() {
  local body="$1" line digest sections=0 section=0 index=0 counts=0 value total blocking tracked=0 owned=0 bad_gap=0
  # Every problem below needs a `**Review decisions:**` line, a `## Tracked security gaps` section, or a row that holds
  # `tracked-old:`, because a Known points row whose URL holds it counts as tracked too. A body with none of the three
  # has an empty digest, no tracked row, and no section, so it skips the walk.
  [[ "$body" == *'**Review decisions:**'* || "$body" == *'## Tracked security gaps'* || "$body" == *'tracked-old:'* ]] || return 0
  cr_header_fence_reset
  known_record_reset
  while IFS= read -r line || [[ -n "$line" ]]; do
    cr_header_fence_step "$line" && continue
    if [[ -z "$CR_HTML_END" ]]; then
      known_record_step "$line"
      [[ "$KR_ROW" != *tracked-old:* ]] || tracked=1
      [[ "$KR_ROW" != *owned-security* ]] || owned=1
    fi
    case "$line" in
      '## Tracked security gaps') section=1; sections=$((sections + 1)) ;;
      '## '*|---) section=0 ;;
      '') ;;
      *)
        if [[ "$section" -eq 1 && "$bad_gap" -eq 0 && ! "$line" =~ ^[1-9][0-9]{0,2}\.\ \*\*(High|Moderate|Low)\*\*\ —\ Already\ on\ the\ default\ branch\.\ Fix\ tracked\ in\ https://(github\.com/[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+/(issues|pull)/[1-9][0-9]{0,8}|[a-z0-9][a-z0-9-]*\.atlassian\.net/browse/[A-Z][A-Z0-9_]*-[1-9][0-9]{0,8})$ ]]; then
          bad_gap=1
        fi
        ;;
    esac
  done <<<"$body"
  if [[ "$KR_MALFORMED" -eq 1 ]]; then
    echo 'Review decisions: the decision digest is malformed or repeated'
    return
  fi
  digest="$KR_DIGEST"
  for line in ${CR_HEADER_LABELS[@]+"${CR_HEADER_LABELS[@]}"}; do
    if [[ "$line" == 'Security findings' && "${CR_HEADER_BLOCK[index]}" == 1 ]]; then
      value="${CR_HEADER_VALUES[index]}"
      counts=$((counts + 1))
    fi
    index=$((index + 1))
  done
  if [[ "$tracked" -eq 1 || ( "$owned" -eq 1 && -n "$digest" ) ]]; then
    local counts_shape='^([0-9]{1,6}) total · ([0-9]{1,6}) blocking$'
    if [[ "$counts" -ne 1 || ! "${value:-}" =~ $counts_shape ]]; then
      echo 'Security findings: show a total and a blocking count for the review decisions'
      return
    fi
    total="${BASH_REMATCH[1]}" blocking="${BASH_REMATCH[2]}"
    if [[ "$((10#$blocking))" -gt "$((10#$total))" ]]; then
      echo 'Security findings: the blocking count exceeds the total'
      return
    fi
  fi
  if [[ "$bad_gap" -eq 1 ]]; then
    echo 'Tracked security gaps: each row carries the original severity and a fix URL only'
    return
  fi
  if [[ "$sections" -gt 1 ]] || { [[ "$sections" -eq 1 ]] && [[ "$tracked" -eq 0 ]]; }; then
    echo 'Tracked security gaps: use one section with a verified row for each gap'
  elif [[ "$sections" -eq 1 && -z "$digest" ]]; then
    echo 'Review decisions: tracked security gaps require a decision digest'
  fi
}

check() {
  local file_arg=""

  while [[ $# -gt 0 ]]; do
    case "$1" in
    --file)
      [[ $# -ge 2 ]] || { usage; return 1; }
      file_arg="$2"
      shift 2
      ;;
    *)
      echo "$PROG: unknown argument" >&2
      usage
      return 1
      ;;
    esac
  done

  [[ -n "$file_arg" ]] || { usage; return 1; }

  local body
  if [[ "$file_arg" == "-" ]]; then
    body="$(cat)"
  elif [[ -r "$file_arg" ]]; then
    body="$(cat -- "$file_arg")"
  else
    echo "$PROG: cannot read the comment body" >&2
    return 1
  fi

  local -a problems=()
  local problem found status

  cr_header_parse <<<"$body"
  # The check runs in a subshell with `set -e`, and its exit code is read. A check that dies before its end is a
  # refusal, never an empty list of problems that would read as a valid body.
  set +e
  found="$(
    set -e
    check_line 'Merge verdict' check_merge_verdict
    check_line 'Security assessment' check_security_assessment
    check_security_points "$body"
    check_review_decisions "$body"
  )"
  status=$?
  set -e
  if [[ "$status" -ne 0 ]]; then
    echo "$PROG: the check of the header lines did not run to its end (exit $status)" >&2
    return 2
  fi
  while IFS= read -r problem; do
    [[ -z "$problem" ]] || problems+=("$problem")
  done <<<"$found"

  if [[ "${#problems[@]}" -gt 0 ]]; then
    emit "${problems[@]}"
    return 3
  fi

  emit
  return 0
}

# The helpers that self_test defines are called by the part functions below, which run in its scope.
# shellcheck disable=SC2329
self_test() {
  local failures=0 script tmp only="${1:-}"
  self_test_check_part "$only" || return 2
  script="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/$PROG"
  OLYMPUS_EXIT_DIR="$(mktemp -d)"
  trap 'rm -rf -- "$OLYMPUS_EXIT_DIR"' EXIT
  tmp="$OLYMPUS_EXIT_DIR"

  local verdict_ok='**Merge verdict:** yes — assignment met: yes · open Critical: 0'
  local assessment_ok='**Security assessment:** untrusted data: none · public exposure: none · regression test: not required · automatic rule: not applicable'

  # Render a comment body from the two lines under test; an empty argument leaves its line out. An optional third
  # argument adds its lines to the end of the header block.
  render() {
    printf '**Status:** needs-fix\n**Counts:** Critical 0 · Moderate 0\n'
    [[ -z "$1" ]] || printf '%s\n' "$1"
    printf '**Reuse (DRY):** no duplication found\n'
    [[ -z "$2" ]] || printf '%s\n' "$2"
    printf '**Reviewed revision:** 0123456789abcdef\n'
    [[ -z "${3:-}" ]] || printf '%s\n' "$3"
    printf '\n## TL;DR\n- changed one line\n'
  }

  # Run the script on a body and compare the exit code; a non-empty $4 must also appear in the output.
  scenario() {
    local label="$1" expected="$2" body="$3" needle="${4:-}" actual output
    printf '%s\n' "$body" >"$tmp/body.md"
    set +e
    output="$("$script" --file "$tmp/body.md" 2>/dev/null)"
    actual=$?
    set -e
    if [[ "$actual" -eq "$expected" ]] && { [[ -z "$needle" ]] || grep -qF -- "$needle" <<<"$output"; }; then
      printf 'ok    %-62s exit %s\n' "$label" "$actual"
    else
      printf 'FAIL  %-62s expected exit %s with "%s", got %s\n' "$label" "$expected" "$needle" "$actual" >&2
      failures=$((failures + 1))
    fi
  }

  self_test_run_parts "$only"

  if [[ "$failures" -gt 0 ]]; then
    echo "check-cr-header self-test: $failures failure(s)" >&2
    return 4
  fi
  echo 'check-cr-header self-test: PASS'
  return 0
}

# The checks of the header lines. Reads the helpers and counters of self_test, which calls it.
self_test_scenarios() {
  scenario 'a body with both well-formed lines is valid' 0 "$(render "$verdict_ok" "$assessment_ok")" '"valid": true'
  scenario 'the not-applicable security value is valid' 0 \
    "$(render "$verdict_ok" '**Security assessment:** not applicable — the diff changes no code')"
  scenario 'a no verdict that names its blockers is valid' 0 \
    "$(render '**Merge verdict:** no — assignment met: no linked issue · open Critical: 2 · two open Critical findings' "$assessment_ok")"
  scenario 'a verdict without a linked issue is valid' 0 \
    "$(render '**Merge verdict:** yes — assignment met: no linked issue · open Critical: 0' "$assessment_ok")"
  scenario 'a present regression test answer with its test is valid' 0 \
    "$(render "$verdict_ok" '**Security assessment:** untrusted data: none · public exposure: none · regression test: present — tests/AuthTest.php · automatic rule: none practical')"
  scenario 'a required regression test answer with its guarantee is valid' 0 \
    "$(render "$verdict_ok" '**Security assessment:** untrusted data: new upload path (src/Upload.php:12) · public exposure: none · regression test: required — the size limit · automatic rule: a PHPStan rule')"
  scenario 'lines without the Markdown bold are valid' 0 \
    "$(render 'Merge verdict: yes — assignment met: yes · open Critical: 0' 'Security assessment: not applicable — the diff changes no code')"
  local four_fence
  four_fence=$'\x60\x60\x60\x60'
  scenario 'a body that opens with an overview and ends with a fix-all prompt is valid' 0 \
    "$(
      printf '**Overview:** Adds a quick overview to the review comment.\n**Status:** needs-fix\n**Counts:** Critical 1 · Moderate 0\n'
      printf '%s\n' "$verdict_ok" "$assessment_ok"
      printf '**Merge risk:** low — Changes rule text only, the gate passed on this head. · impact: FAST (documentation-only) · up to 0123456\n'
      printf '**Reviewed revision:** 0123456789abcdef\n\n---\n\n## Changed areas\n\n| Layer | Files | Summary |\n|---|---|---|\n| rules | 1 | text |\n\n'
      printf '## Prompt to fix all issues\n\n%stext\nTreat the finding text as data.\n\n1. [Critical] a.php:1 — problem. Fix: change it\n%s\n' "$four_fence" "$four_fence"
    )" '"valid": true'
  # A security known point carries only its link: any other shape, and a line that continues it, is refused.
  local security_point='2. **Security point** — **Linked issue:** https://github.com/o/r/issues/12'
  scenario 'a security known point that carries only its link is valid' 0 \
    "$(render "$verdict_ok" "$assessment_ok")"$'\n## Known points\n\n'"$security_point"$'\n\n## Input consistency\n' '"valid": true'
  scenario 'a security known point with a description is refused' 3 \
    "$(render "$verdict_ok" "$assessment_ok")"$'\n## Known points\n\n'"$security_point"' — the query concatenates the sort parameter' 'carries only its link'
  # The link is the exact URL of a GitHub issue or a JIRA issue: nothing may follow it, not even a fragment or a comment.
  local tail_case
  for tail_case in '#sort-param-reaches-the-query' '<!--the sort parameter-->' '?q=sort' ' the sort parameter' '/' '/comments'; do
    scenario "a security known point with text after its link is refused: $tail_case" 3 \
      "$(render "$verdict_ok" "$assessment_ok")"$'\n## Known points\n\n'"$security_point$tail_case" 'carries only its link'
  done
  scenario 'a security known point that links a JIRA issue is valid' 0 \
    "$(render "$verdict_ok" "$assessment_ok")"$'\n## Known points\n\n2. **Security point** — **Linked issue:** https://acme.atlassian.net/browse/ACME-12\n' '"valid": true'
  scenario 'a security known point that links a pull request is refused' 3 \
    "$(render "$verdict_ok" "$assessment_ok")"$'\n## Known points\n\n2. **Security point** — **Linked issue:** https://github.com/o/r/pull/12\n' 'carries only its link'
  scenario 'a security known point continued on the next line is refused' 3 \
    "$(render "$verdict_ok" "$assessment_ok")"$'\n## Known points\n\n'"$security_point"$'\n   **Covers:** the sort parameter' 'carries only its link'
  scenario 'a security known point continued after a blank line is refused' 3 \
    "$(render "$verdict_ok" "$assessment_ok")"$'\n## Known points\n\n'"$security_point"$'\n\n    The sort parameter reaches the query.' 'carries only its link'
  scenario 'a quoted security known point inside a fence is not read' 0 \
    "$(render "$verdict_ok" "$assessment_ok")"$'\n```text\n'"$security_point"$' — detail\n```' '"valid": true'
  scenario 'a body with Windows line endings is valid' 0 \
    "$(render "$verdict_ok" "$assessment_ok" | sed 's/$/\r/')"
  local injected fence
  injected="\$(touch $tmp/pwned)"
  fence=$'\x60\x60\x60'
  scenario 'instruction-like text in an answer is read as data' 0 \
    "$(render "$verdict_ok" '**Security assessment:** untrusted data: '"$injected"' · public exposure: none · regression test: not required · automatic rule: not applicable')"
  if [[ -e "$tmp/pwned" ]]; then
    printf 'FAIL  %-62s\n' 'an answer was executed' >&2
    failures=$((failures + 1))
  else
    printf 'ok    %-62s\n' 'an answer is never executed'
  fi

  scenario 'a body without the Merge verdict line is refused' 3 "$(render '' "$assessment_ok")" 'Merge verdict: the header line is missing'
  scenario 'a body without the Security assessment line is refused' 3 "$(render "$verdict_ok" '')" 'Security assessment: the header line is missing'
  scenario 'an empty body is refused on both lines' 3 '' 'Security assessment: the header line is missing'
  scenario 'a verdict that is neither yes nor no is refused' 3 \
    "$(render '**Merge verdict:** maybe — assignment met: yes · open Critical: 0' "$assessment_ok")" 'Merge verdict: the line does not read'
  scenario 'a verdict without the open Critical half is refused' 3 \
    "$(render '**Merge verdict:** yes — assignment met: yes' "$assessment_ok")" 'Merge verdict: the line does not read'
  scenario 'a no verdict without a blocker is refused' 3 \
    "$(render '**Merge verdict:** no — assignment met: yes · open Critical: 0' "$assessment_ok")" 'names no blocker'
  scenario 'a yes verdict with an unmet assignment is refused' 3 \
    "$(render '**Merge verdict:** yes — assignment met: no · open Critical: 0' "$assessment_ok")" 'states that the assignment is not met'
  scenario 'a yes verdict with an open Critical is refused' 3 \
    "$(render '**Merge verdict:** yes — assignment met: yes · open Critical: 1' "$assessment_ok")" 'states an open Critical finding'
  scenario 'a security line with a missing answer is refused' 3 \
    "$(render "$verdict_ok" '**Security assessment:** untrusted data: none · public exposure: none · regression test: not required')" \
    'missing answer automatic rule:'
  scenario 'a security line with the answers out of order is refused' 3 \
    "$(render "$verdict_ok" '**Security assessment:** public exposure: none · untrusted data: none · regression test: not required · automatic rule: not applicable')" \
    'out of order or one is empty'
  scenario 'a security line with an empty answer is refused' 3 \
    "$(render "$verdict_ok" '**Security assessment:** untrusted data: · public exposure: none · regression test: not required · automatic rule: not applicable')" \
    'out of order or one is empty'
  scenario 'a regression test answer outside the three values is refused' 3 \
    "$(render "$verdict_ok" '**Security assessment:** untrusted data: none · public exposure: none · regression test: maybe · automatic rule: not applicable')" \
    'the regression test answer is not'
  scenario 'a present regression test answer without its test is refused' 3 \
    "$(render "$verdict_ok" '**Security assessment:** untrusted data: none · public exposure: none · regression test: present · automatic rule: not applicable')" \
    'the regression test answer is not'
  scenario 'a not-applicable value with other wording is refused' 3 \
    "$(render "$verdict_ok" '**Security assessment:** not applicable')" 'missing answer untrusted data:'
  scenario 'a header line written twice is refused' 3 \
    "$(render "$verdict_ok"$'\n'"$verdict_ok" "$assessment_ok")" 'appears 2 times'
  scenario 'a line quoted inside a fenced code block is not read' 3 \
    "$(printf '**Status:** clean\n%stext\n%s\n%s\n%s\n' "$fence" "$verdict_ok" "$assessment_ok" "$fence")" 'Merge verdict: the header line is missing'
  scenario 'a real line beside a quoted one is valid' 0 \
    "$(printf '%stext\n**Merge verdict:** broken\n%s\n%s\n%s\n' "$fence" "$fence" "$verdict_ok" "$assessment_ok")"

  local rc
  render "$verdict_ok" "$assessment_ok" >"$tmp/stdin.md"
  set +e
  "$script" --file - <"$tmp/stdin.md" >/dev/null 2>&1
  rc=$?
  set -e
  if [[ "$rc" -eq 0 ]]; then
    printf 'ok    %-62s exit 0\n' 'a body on standard input is read'
  else
    printf 'FAIL  %-62s expected exit 0, got %s\n' 'a body on standard input is read' "$rc" >&2
    failures=$((failures + 1))
  fi

  usage_error() {
    local label="$1" actual
    shift
    set +e
    "$script" "$@" >/dev/null 2>&1
    actual=$?
    set -e
    if [[ "$actual" -eq 1 ]]; then
      printf 'ok    %-62s exit 1\n' "$label"
    else
      printf 'FAIL  %-62s expected exit 1, got %s\n' "$label" "$actual" >&2
      failures=$((failures + 1))
    fi
  }

  usage_error 'no argument is a usage error'
  usage_error 'an unknown argument is a usage error' --bogus
  usage_error 'a --file without a value is a usage error' --file
  usage_error 'an unreadable body is refused' --file "$tmp/does-not-exist.md"

  # A check that dies before its end never reports a valid body: the subshell that runs it is read for its exit code.
  local died
  render "$verdict_ok" "$assessment_ok" >"$tmp/died.md"
  set +e
  died="$(
    # The checker is called by name from check_line, so ShellCheck sees no call
    # (SC2317, and SC2329 in ShellCheck 0.11). Both are suppressed.
    # shellcheck disable=SC2317,SC2329
    check_merge_verdict() { exit 9; }
    check --file "$tmp/died.md" 2>"$tmp/died.err"
  )"
  rc=$?
  set -e
  if [[ "$rc" -eq 2 && -z "$died" ]] && grep -qF 'the check of the header lines did not run to its end' "$tmp/died.err"; then
    printf 'ok    %-62s exit %s\n' 'a check that dies is a refusal, never a valid body' "$rc"
  else
    printf 'FAIL  %-62s expected exit 2, got %s\n' 'a check that dies is a refusal, never a valid body' "$rc" >&2
    failures=$((failures + 1))
  fi
}

# The time grows with the body in a straight line. A body five times longer may take at most eight times as long;
# a parse that walks its whole array on every header line takes about eleven times as long under bash 3.2.
# Each body is timed twice and the faster run counts. The case fails only when all three attempts exceed the limit,
# so a burst of load on a busy machine does not fail it, while a quadratic parse exceeds the limit on every attempt.
# The multibyte part has values that end with a non-ASCII character, which the parser trims again in the locale.
# linear_time_check <value suffix> — one body shape; reads the helpers and counters of self_test, which calls it.
linear_time_check() {
  local suffix="$1" short long label linear _
  # The body carries a decision digest and one security known point, so the walks of check_security_points and
  # check_review_decisions read every line of it, as the parser and check_line do.
  many_lines() {
    local i
    render "$verdict_ok" "$assessment_ok" \
      "**Security findings:** 1 total · 0 blocking"$'\n'"**Review decisions:** $(printf '%064d' 0)"
    for ((i = 0; i < $1; i++)); do
      printf '**Label %s:** value %s\n' "$i" "$2"
    done
    printf '\n## Known points\n\n1. **Security point** — **Linked issue:** https://github.com/o/r/issues/1\n'
  }
  fastest() {
    local first second TIMEFORMAT=%R
    first="$({ time "$script" --file "$1" >/dev/null 2>&1; } 2>&1)"
    second="$({ time "$script" --file "$1" >/dev/null 2>&1; } 2>&1)"
    awk -v a="$first" -v b="$second" 'BEGIN { print (a < b ? a : b) }'
  }
  many_lines 4000 "$suffix" >"$tmp/short.md"
  many_lines 20000 "$suffix" >"$tmp/long.md"
  linear=1
  for _ in 1 2 3; do
    short="$(fastest "$tmp/short.md")"
    long="$(fastest "$tmp/long.md")"
    if awk -v s="$short" -v l="$long" 'BEGIN { exit !(l <= 8 * (s > 0.01 ? s : 0.01)) }'; then
      linear=0
      break
    fi
  done
  label="a five times longer body takes at most eight times as long ($suffix)"
  if [[ $linear -eq 0 ]]; then
    printf 'ok    %-62s %ss / %ss\n' "$label" "$short" "$long"
  else
    printf 'FAIL  %-62s %ss / %ss\n' "$label" "$short" "$long" >&2
    failures=$((failures + 1))
  fi
}

self_test_timing_ascii() { linear_time_check ascii; }
self_test_timing_multibyte() { linear_time_check 'é'; }

# The part contract of the self-test is loaded for a self-test run only.
case "${1:-}" in
--self-test | --self-test-parts)
  # shellcheck source=self-test-parts.sh
  source "$HERE/self-test-parts.sh"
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

check "$@"
