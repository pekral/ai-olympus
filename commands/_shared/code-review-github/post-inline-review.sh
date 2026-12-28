#!/usr/bin/env bash
# post-inline-review.sh — GitHub pull-request review publisher used by CR-track skills. It publishes one review round
# as one immutable artifact (legacy review only when unavailable): its body carries the visible layout of templates/review-body.md (a
# TL;DR of at most 500 characters, a collapsed Merge Risk block, a collapsed Walkthrough block, a collapsed Where to test
# block, and a collapsed Actionable comments block that lists every published finding) above the hidden machine record
# of the round. It also resolves an agent inline thread that an earlier release posted, once a later round found its
# finding fixed. A review carries no other code than the suggested code of a finding: the visible body holds no suggestion
# block and no fenced block but the mermaid sequence diagram of the Walkthrough and the suggested code of each entry.
# The file name keeps the word "inline" because the installed copies, the audit lines, and the callers name it.
#
# Usage:
#   post-inline-review.sh post    <NUMBER|URL> --commit-id <SHA> --round-context <FILE> --meta-file <RECORD_FILE> --walkthrough-file <FILE> [--scenario-plan <FILE> --scenario-report <FILE>] [--decision-state <STATE_FILE>] [--screenshots <MANIFEST> --slug <SLUG> --qa-sha256 <SHA> [--language cs|en]] <FINDINGS_FILE|->
#   post-inline-review.sh check-findings <SHA> <FINDINGS_FILE> [--reproducer-runs <FILE> <SHA256>]
#   post-inline-review.sh resolve <NUMBER|URL> --fixed <FINDING_ID>[,<FINDING_ID>...]
#   post-inline-review.sh --self-test [<part>]
#   post-inline-review.sh --self-test-parts
#
# check-findings
#   Runs the findings checks of `post` and nothing else: no network call and no write. The orchestrator runs it on the
#   consolidated findings before it dispatches the publisher, so a finding without evidence, or a behavioural claim
#   without an executed reproducer, goes back to the reviewer before the publish step. Exit 0 prints `findings ready`.
#
# post
#   FINDINGS_FILE  A JSON array, or `-` for stdin; `[]` for a round with no finding. One object per finding:
#                    finding_id            required, `r-` or `f-` and 16 hex digits (finding-records.md)
#                    severity              required, `Critical` or `Moderate`
#                    title                 required, 1 to 200 characters; the short name of the finding in the Actionable
#                                          comments block, and the name the withheld-finding check looks for in the record
#                    path, line            the file in the pull request and the (last) line, shown as the place of the
#                                          Actionable comments entry; both left out for a finding with no line (a
#                                          functional gap)
#                    start_line            optional, the first line of a multi-line finding, below `line`; never rendered
#                    side                  optional, `RIGHT` (default, the new file) or `LEFT` (the old file); never rendered
#                    problem               required, one or two plain sentences, 4000 characters at most
#                    impact                required except on a `dry` finding, one sentence; never rendered
#                    fix                   required except on a `dry` finding, a `question`, and an `on-default-branch`
#                                          finding, one plain sentence that says what to change and never holds code: no
#                                          fenced block; rendered as the `**How to fix:**` line
#                    suggestion            optional, the code that fixes the finding: the corrected code of the lines from
#                                          `start_line` (or `line`) to `line`, 1 to 4000 characters, with no agent marker.
#                                          Rendered as written under the Fix line, in a fence of the file's language that no
#                                          line of the code closes; left out for a fix that is no code change
#                    behavioral, reproducer   an observable defect requires a head-bound, assertion-failed test and its private run evidence
#                    kind                  optional, `dry`: a DRY / reuse finding, always Moderate
#                    existing              required on a `dry` finding, `<path>:<line>` of the existing implementation
#                    author                optional `@login` of the pull request author; rendered at the start of the
#                                          `**Fix in this PR:**` sentence of the finding and in the opening paragraph
#                    decision              optional, `fix` (default), `follow-up`, or `on-default-branch`: the decision line
#                                          of the entry. `follow-up` needs `follow_up_reason`; `on-default-branch` is a bug
#                                          that already exists on the default branch, rendered with no fix advice
#                    follow_up_reason      required with `follow-up` and only there, one sentence of 400 characters at most
#                                          that mentions nobody
#                    do_not_file_publicly  optional boolean; a security finding that must not reach a public repository
#                    type                  optional, `bug`, `tests`, `refactor`, `performance`, `documentation`, `security`, or
#                                          `question`; rendered as the bold prefix `(<type>):` of the entry (left out: `refactor`
#                                          for a `dry` finding, `security` for a typed security finding, `bug` otherwise). A
#                                          question has no fix, no decision, and no suggestion. A screenshot is shown only for a
#                                          finding whose type is set and is not `security`
#                    evidence              required except on a `question`, 4000 characters at most; opens with its kind
#                                          (`failing-test`, `static-analysis`, `runtime-failure`, `exploit-path`,
#                                          `logic-trace`, or `rule-violation`) and states the check; never rendered
#                    rule, provenance, expected_behavior, test_hint, answered
#                                          optional text (4000 characters at most); accepted and never rendered: the
#                                          full finding lives in the hidden record
#                    raised_by             optional, `splinter`, `leonardo`, `both`, or one or more view names (`bebop`,
#                                          `rocksteady`, `shredder`, `krang`, `baxter`, `splinter`, `leonardo`) joined with ` + `; never rendered
#                    level                 optional, `High`, `Medium`, or `Low`; a Moderate only; `Low` takes the 🟢 icon
#                  Keep runnable proof in reproducer only, so `faulty_example` and `faulty_example_lang` are refused, and so is
#                  a title, problem, impact, fix, or existing value that holds a fenced block.
#   --screenshots  Optional, with --slug and the independently authorized --qa-sha256. The screenshot manifest of skills/interactive-testing/references/defect-screenshots.md.
#                  After every check below has passed, the script uploads each screenshot that passes
#                  ai-agent-policy screenshot-guard and belongs to a listed finding that is no `security` finding, is not
#                  flagged `do_not_file_publicly`, and has the manifest's type (ai-team review-asset),
#                  checks the returned URL again, and renders under that finding, for each image, a bold caption line and the image
#                  whose alternative text is the same caption: the version prefix (`Before the change (BASE)` and `After the
#                  change (HEAD)` for a regression, base image first; `HEAD` for a defect of the change alone; the Czech forms
#                  with `--language cs`), ` – `, and the `observed_review` sentence of the capture. The finding text must name
#                  its area and versions once in a parenthesis, `(<area> · HEAD)` or `(<area> · BASE → HEAD)`
#                  (ai-agent-policy screenshot-guard), otherwise the finding stays text only. A
#                  screenshot that fails any check, or an upload the repository refuses, leaves the finding text only and
#                  names the reason on stderr; it never fails the review. A post that is refused (exit 1) or whose head moved
#                  (exit 4) before the upload uploads nothing. The publisher writes the only image of the review: `![` in a
#                  value stays inert.
#   --language     Optional, `cs` or `en` (default `en`): the language of the review, which selects the caption prefix of a screenshot.
#   --commit-id    The head SHA the round reviewed. The script refuses a head that is not the current one (exit 4).
#   --meta-file    The hidden machine record of the round: the text templates/pr-comment-output.md renders, which
#                  ai-review-engine check-header accepts. It lists every published finding in full and never a
#                  finding withheld on a public repository. Its `Merge risk:` line gives the grade and the sentence of the
#                  visible Merge Risk block: the record is the one owner of both. A record with no `Merge risk:` line, or
#                  with a suggestion block, is refused. So is a record whose `## Interactive testing` table holds a
#                  `Blocked` row: the round must follow up before it reports a browser-testable scenario.
#                  A result row is a data row of the table, never the header row or the separator row, and it
#                  counts as run when its verdict is anything but `Blocked` (`Met`, `Not met`, `Passed`, `Failed`,
#                  `Partial`).
#   --walkthrough-file
#                  A JSON object, the data of the TL;DR and of the Walkthrough block (templates/review-body.md):
#                    assignment_deferred  optional {source,tasks}: verified references only, one task per point
#                    tldr          required, what the pull request changes in plain sentences. At most 500 code points
#                                  once the text is normalised: a longer text is refused, never cut (exit 1), so the
#                                  author rewrites it shorter
#                    description   required, the change in one to three plain sentences, 1500 characters at most
#                    title         optional, the name of the change group, shown as `Changes: <title>`
#                    areas         required, 1 to 20 rows: {layer, files[], summary}; every file is a changed file of the
#                                  pull request, and the row shows at most four of them. A row that names a test
#                                  file is refused, unless the pull request changes only tests. A test file is what
#                                  TEST_RE of ai-team vocabulary matches, the one definition that
#                                  ai-agent-router olympus-risk reads for the `tests-only` signal too
#                    effort        required: {level 1-5, minutes 1-999}; the label (Trivial, Simple, Moderate, Complex,
#                                  Critical) comes from the level
#                    change_type   required: Feature, Bug fix, Refactor, Performance, Security, Tests, Documentation, Chore
#                    diagram       optional, a mermaid `sequenceDiagram` of 60 lines at most, for a change with a flow
#                    since         optional, the full SHA of the head the previous published review reviewed. Set, the
#                                  walkthrough covers the changes since that commit only: every file of an area is a file
#                                  that `compare/<since>...<head>` changes, the tests-only exception reads that file list,
#                                  and the Walkthrough summary shows `since <short SHA>`. A since that is not an earlier
#                                  commit of the head is refused (exit 1): leave it out and describe the whole pull request
#                    test_routes   optional, 1 to 30 rows {method, path, try}: each page or route the change touches, from
#                                  the route inventory of the security review (never from a running application), as an
#                                  HTTP method (GET, POST, PUT, PATCH, DELETE), a path that starts with `/`, and one short
#                                  line on what to try there. Left out, or empty, when the change touches no page or route
#                    known_points  optional, 1 to 30 rows {title, place, issue, covers}: each finding that a linked issue
#                                  already reports (rules/code-review/review-process.md *Known points*). `title` is the
#                                  short name of the finding, `place` the optional `path` or `path:line`, `issue` the URL
#                                  of the linked issue (a GitHub issue or a JIRA /browse/ link), and `covers` one sentence
#                                  on what the issue covers and why it is the same problem. A security known point is the
#                                  row {issue, security: true} instead: it carries no title, no place, and no sentence,
#                                  and the wrapper renders the link and one fixed neutral sentence, so the review
#                                  describes nothing that the linked issue does not. A row with any other key is refused.
#                                  A known point is no finding: one sentence of the opening paragraph names it with its
#                                  link, and no entry and no count includes it.
#                                  Left out when none exists
#                    tested        optional, one sentence of 1 to 400 characters on what the walkthrough clicked through
#                                  and what it did not try. It closes the opening paragraph, after 👍, and mentions nobody.
#                                  Left out when no walkthrough ran
#                    discussed     optional, at most 100 rows {item, url, date}: each finding or question of the previous
#                                  published report that a comment discussed afterwards (rules/code-review/review-rounds.md
#                                  *A finding discussed after the previous report is not reported again*). `item` is the
#                                  finding_id or the plain question, with no mention; `url` the comment URL that
#                                  ~/.local/bin/ai-review-engine carry-forward answer printed, or null when github_allowed was false; `date`
#                                  the comment date (YYYY-MM-DD); `result` the verification of the reply's claim on the
#                                  reviewed head: `holds`, `holds in part` (with `remainder`), `does not hold`, or
#                                  `decision` for a reply that states no fact. `holds in part` and `does not hold` require
#                                  `evidence` {ran, expected, actual, head, review_url}: what ran, the expected and the
#                                  actual result copied from the output, the reviewed head SHA, and optionally the review
#                                  that carries the **Reproducer** block. Rendered as a collapsed block outside every
#                                  finding and count. A row with any other key, a mention, or another URL shape is refused
#
# Behavior of post:
#   1. Validate the findings, the walkthrough, and the record. A bad document, a record that ai-review-engine check-header
#      refuses, a record with no `Merge risk:` line or with a suggestion block, a finding that holds code or an agent
#      marker after normalisation, and a rendered body that does not hold exactly its own markers publish nothing
#      (exit 1).
#   2. Read the pull request head and refuse a `--commit-id` that is not the current head (exit 4).
#   3. Read the visibility of the repository with `gh repo view --json isPrivate`. Only the value `true` is private:
#      anything else, a failed check included, is public. On a public repository a finding marked
#      `do_not_file_publicly` is withheld: it is in no line of the Actionable comments block and not in its count. The
#      flag holds for the finding id, so every entry that shares the id of a marked entry is withheld too, and it is set
#      on every such entry before a duplicate of one id, path, and line is dropped. A record, a walkthrough, or a
#      published finding that names a withheld finding (its finding id, or the title of any entry of it) is refused,
#      nothing is posted (exit 1): hidden HTML is public too. The check reads the decoded string values of the JSON
#      inputs and compares one scan key, the words a reader sees: control characters, every invisible character (Unicode
#      category Cf and every default ignorable code point), and the inline Markdown markup (backtick, `*`, `_`, `~`, the
#      brackets and the target of every link form, a link definition included) removed, every kind of whitespace
#      collapsed, and the Unicode case folded. So a JSON escape, an invisible character, or other markup hides no title.
#   4. Read the changed files of the pull request and the paths of the repository at the reviewed head
#      (`git/trees/<sha>?recursive=1`). The visible text (the TL;DR, the Merge Risk sentence, the Walkthrough, Where to
#      test, and the Actionable comments; never the hidden record) must name none of the package's own tooling;
#      ai-review-engine visible-text decides, and a name that the reviewed repository holds, or that an
#      added or removed line of the changed files carries, is the project's own. A refusal publishes nothing (exit 1), a
#      failed lookup exits 3.
#   5. Publish one fresh artifact per round. Only if unavailable POST one review (`event` COMMENT, `commit_id` the reviewed head, and no
#      `comments` key: the review carries no inline comment). Every published finding, on a changed line or not, is one
#      entry of the Actionable comments block. The body is the visible layout, the record wrapped by
#      `ai-review-engine review-meta wrap`, the `<!-- cr-comment:lines=… -->` fingerprint that
#      ai-team carry-lines writes, and `<!-- cr-comment:actor=<login> -->`.
#   An Actionable comments entry is `<icon> **(<type>):** <title> · <file:line>`, the problem, `**How to fix:** …`, and
#   one decision line (`**Fix in this PR:** …` or `**Follow-up task:** …`); a `dry` finding's fix names the existing
#   implementation when it sets no `fix`. The entries are ordered by severity, then by type, and a question comes last. A finding with `suggestion` adds
#   `**Suggested code** (replaces line(s) …):` and the code in a fence of the file's language, one backtick longer than
#   the longest backtick run of the code. When the body would pass 65536 characters, the code of the last entries is left
#   out (their How to fix line stays, stderr names the count); the code never fails the publish. The icon is 🔴 for
#   Critical, 🟡 for Moderate, 🟢 for a Moderate of level Low, and ℹ️ for a question.
#   Every value the body renders goes through one encoder (`inert` in JQ_DEFS). A closed code span on one line becomes a
#   `<code>` element whose content encodes every character Markdown or a GitHub autolink reads as syntax as an entity,
#   so it renders as written. Outside it, `&`, `<`, `>`, `|`, and `\` become HTML entities, `![` loses its image markup, a
#   backtick that closes no span on its line becomes an entity, and a line loses its indent, a leading `#`, and a run of
#   `-`, `=`, `*`, or `_`. The output holds no literal backtick, so GitHub pairs no code span another way, a backtick in a
#   link target included. No value renders as HTML, an image, a table cell break, a heading, or a code block. The checks
#   of the walkthrough and the findings (line starts, fences, the diagram comment marker) read the text after the control
#   characters are removed. The mermaid diagram and the suggested code are the values rendered as written, each inside
#   its own fence.
#   The body shows nothing but the layout of templates/review-body.md: the opening paragraph (what is left before the merge,
#   the known points, who must act), the TL;DR, the Merge Risk block, the Walkthrough block, the Where to test block (only
#   when `test_routes` is set), and (when a finding is published) the Actionable comments block. It carries no CI result, no pre-merge checks, no recent review information, no
#   button, no share link, and no `cr-inline` marker.
#
# resolve
#   Resolves every unresolved inline thread that this actor opened for one of the given finding ids. Only a review
#   published by an earlier release has such a thread: `post` opens none. A comment is the agent's own only when the
#   actor wrote it and it carries `<!-- cr-inline:actor=<actor> -->`. A thread that holds any other comment (a reply by
#   another author, a comment of the actor without the marker) is not resolved and is reported as `has_reply`: its
#   comments are reviewer comments. Every page of the thread comments is read. Give only the ids that the round found
#   fixed. A thread of a finding that is rejected, deferred, or still open stays unresolved.
#
# Output (stdout, one JSON document):
#   post     {"destination","review_url","review_id","listed":[{finding_id,path,line}],"withheld":[{finding_id}]}  Each `listed`
#            finding is one entry of the Actionable comments block. A withheld finding stays out of every public surface.
#   resolve  {"resolved":[{finding_id,thread_id}],"has_reply":[{finding_id,thread_id}],"not_open":[finding ids with no
#            open thread]}
#   stderr   `action=created id=<review id> listed=<n>` for post.
#
# Audit trail:
#   Each write appends its own line to the run's `.audit` file at the moment it happens, through
#   `~/.local/bin/ai-agent-policy audit-trail record`: an `external-write` line with the review URL (or the resolved thread), or a
#   `note` line for a failed attempt, both with the real exit status. The ledger comes from AUDIT_TRAIL_FILE and
#   AUDIT_TRAIL_ROLE. A missing ledger prints a hint on stderr and never changes the output or the exit code.
#
# Exit codes:
#   1  usage / argument / findings-document / walkthrough / record error
#   2  missing required tool (gh, jq, ai-team)
#   3  GitHub API call failed (nothing was published unless the output says so)
#   4  the commit id is not the current head of the pull request; nothing was published
# The jq programs, the GraphQL documents, and the check expressions are single-quoted on purpose.
# shellcheck disable=SC2016
set -euo pipefail

PROG="post-inline-review.sh"
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SKILL_ROOT="$("$HOME/.local/bin/ai-team" skill-root "${BASH_SOURCE[0]}")" || exit 3
AUDIT_TRAIL="$HOME/.local/bin/ai-agent-policy"
TEAM="$HOME/.local/bin/ai-team"
SCREENSHOT_GUARD="$HOME/.local/bin/ai-agent-policy"
UPLOAD_ASSET=("$HOME/.local/bin/ai-team" review-asset)
ENGINE="$HOME/.local/bin/ai-review-engine"
# The one definition of a test file (TEST_RE).
TEST_RE="$("$HOME/.local/bin/ai-team" vocabulary TEST_RE)" || exit 3

usage() {
  cat >&2 <<'EOF'
Usage: post-inline-review.sh post    <NUMBER|URL> --commit-id <SHA> --round-context <FILE> --meta-file <RECORD_FILE> --walkthrough-file <FILE> [--scenario-plan <FILE> --scenario-report <FILE>] [--screenshots <MANIFEST> --slug <SLUG> --qa-sha256 <SHA> [--language cs|en]] <FINDINGS_FILE|->
       post-inline-review.sh check-mirror <SHA> <FINDINGS_FILE> <MIRROR_FILE> [--reproducer-runs <FILE> <SHA256>]
       post-inline-review.sh check-findings <SHA> <FINDINGS_FILE> [--reproducer-runs <FILE> <SHA256>]
       post-inline-review.sh resolve <NUMBER|URL> --fixed <FINDING_ID>[,<FINDING_ID>...]
       post-inline-review.sh --self-test [<part>]
       post-inline-review.sh --self-test-parts

  NUMBER|URL    bare pull request number (resolved against the git remote) or a github.com /pull/<N> URL
  FINDINGS_FILE JSON array of findings (`[]` for a round with no finding), or `-` for stdin
  --commit-id   the head SHA the round reviewed; a head that moved is refused
  --meta-file   the hidden machine record of the round (templates/pr-comment-output.md)
  --walkthrough-file  the data of the visible Walkthrough block, a JSON object (templates/review-body.md)
  --scenario-plan and --scenario-report  the accepted browser-round pair; when supplied, the outgoing Interactive testing table must match it exactly
  --reproducer-runs <FILE> <SHA256>  private executor results and their independently supplied digest
  --round-context <file>  private output of ai-team review-context for this round
  --artifact-evidence <file> <sha256>  optional public criteria, plans and approved failed media
  --screenshots  the screenshot manifest of defect-screenshots.md, with --slug and --qa-sha256
  --language     the language of the review for the caption prefix of a screenshot: cs or en (default en)
  --fixed       finding ids whose inline threads are resolved
EOF
}

TMP_ROOT=""
cleanup() {
  if [[ -n "$TMP_ROOT" ]]; then
    rm -rf "$TMP_ROOT"
  fi
  return 0
}
trap cleanup EXIT

die() {
  local code="$1"
  shift
  echo "$PROG: $*" >&2
  exit "$code"
}

require_tools() {
  local bin
  for bin in gh jq "$TEAM" "$ENGINE"; do
    if ! command -v "$bin" >/dev/null 2>&1; then
      die 2 "required tool not found: $bin"
    fi
  done
}

# --- jq programs: program text this package ships, never built from input -------------------------------

# The definitions both normalisers share. A review carries no code, so `nocode` refuses a fenced block.
IFS= read -r -d '' JQ_DEFS <<'JQ' || true
def req($c; $m): if $c then . else error($m) end;
def isint: type == "number" and . == floor and . >= 1;
def isstr($max): type == "string" and length >= 1 and length <= $max;
def printable: explode | map(select((. >= 32 and . != 127) or . == 10 or . == 9)) | implode;
# inert: the one encoder of every value the visible body renders. It removes the control
# characters and works line by line. Outside a code span it encodes `&`, `<`, `>`, `|`, and `\` as HTML entities and `![`
# as `&#33;[`. A closed code span (a single backtick, its content, and the next single backtick of the same line) becomes
# a `<code>` element whose content encodes every character Markdown reads as inline syntax (`&`, `<`, `>`, `\`, `|`, a
# backtick, `*`, `_`, `~`, `[`, `]`, `(`, `)`) and the characters that start a GitHub autolink (`:`, and the dot of
# `www.`) as a numeric entity. A backtick that closes no span (an unpaired single backtick and every run of two or more)
# becomes `&#96;`. So the output holds no literal backtick: no code span is left for GitHub to pair another way, no link,
# emphasis, or autolink starts or ends inside a code element, and an entity renders as its character, so
# `$this->authorize()` and `Collection<int, Order>` read as written. Then it takes the markup off the start
# of the line: the indent, a heading `#`, and a line made only of `-`, `=`, `*`, or `_`. No value then renders as HTML, a
# comment marker, an image, a table cell break, a heading, a setext underline, or an indented code block.
def inert_text: gsub("&"; "&amp;") | gsub("<"; "&lt;") | gsub(">"; "&gt;") | gsub("\\|"; "&#124;") | gsub("\\\\"; "&#92;") | gsub("!\\["; "&#33;[");
def inert_code: gsub("(?<c>[&<>\\\\|`*_~\\[\\]():])"; "&#\(.c | explode[0]);") | gsub("(?<w>[Ww]{3})\\."; "\(.w)&#46;");
def inert_line:
  [scan("`+|[^`]+")] as $parts
  | ([$parts[] | select(. == "`")] | length) as $singles
  | reduce $parts[] as $p ({out: "", inside: false, seen: 0};
      if $p == "`" and .seen < ($singles - $singles % 2) then .out += (if .inside then "</code>" else "<code>" end) | .inside = (.inside | not) | .seen += 1
      elif .inside then .out += ($p | inert_code)
      elif ($p | startswith("`")) then .out += ($p | gsub("`"; "&#96;"))
      else .out += ($p | inert_text) end)
  | .out;
def inert: printable
  | split("\n")
  | map(sub("^[ \t]+"; "") | inert_line | if test("^#") or test("^[-=*_][-=*_ \t]*$") then "&#\(explode[0]);" + .[1:] else . end)
  | join("\n");
# scan_key: the text the withheld-finding check compares, the same for a title and for every scanned value: the words a
# reader sees. It removes the control characters, every invisible character (Unicode category Cf and every default
# ignorable code point), and the inline Markdown markup: an inline link and a full or collapsed reference link become
# their text (nested brackets in the text and balanced or escaped parentheses in the target included), every remaining
# bracket goes (a shortcut reference link and a link definition), and a backtick, `*`, `_`, and `~` go. Every kind of
# whitespace collapses. The comparison folds the Unicode case (`test(...; "i")`).
def scan_key: printable | gsub("[\\p{Cf}\\p{Default_Ignorable_Code_Point}]"; "")
  | gsub("\\[(?<t>(?:[^\\[\\]]|(?<b>\\[(?:[^\\[\\]]|\\g<b>)*\\]))*)\\](?<p>\\((?:\\\\.|[^()\\\\]|\\g<p>)*\\))"; .t)
  | gsub("\\[(?<t>(?:[^\\[\\]]|(?<b>\\[(?:[^\\[\\]]|\\g<b>)*\\]))*)\\]\\[[^\\]]*\\]"; .t)
  | gsub("[\\[\\]`*_~]"; "")
  | gsub("[\\s\\p{Z}]+"; " ");
# re_quote: a literal string as an Oniguruma pattern, every ASCII punctuation character escaped.
def re_quote: gsub("(?<c>[!-/:-@\\[-`{-~])"; "\\\(.c)");
def nocode: type == "string" and ((test("```|~~~")) | not);
def relpath: type == "string" and isstr(500) and (startswith("/") | not) and (explode | all(. >= 32 and . != 127)) and ((split("/") | index("..")) == null);
JQ

IFS= read -r -d '' JQ_NORMALIZE <<'JQ' || true
def optstr: . == null or (type == "string" and length >= 1 and length <= 4000);
def marker_free: . == null or ((type == "string") and ((test("<!--\\s*[a-z][a-z0-9-]*:(actor|finding|lines)=")) | not));
def codespan: gsub("`"; "");
def security_signal: .type == "security"
  or (.security_assessment | IN("met", "unknown"))
  or ([.s1,.s2,.s3] | any(.result | IN("met", "unknown")))
  or ((.rule // "") | contains("rules/security/"))
  or ((.raised_by // "") | test("splinter|leonardo-security|both"))
  or (.splinter_provenance | IN("splinter", "leonardo-security"));
req(type == "array"; "the findings document must be a JSON array")
| req(length <= 100; "at most 100 findings per review")
| map(
    req(type == "object"; "every finding must be an object")
    | req((has("faulty_example") or has("faulty_example_lang")) | not; "a review carries no faulty example code: leave out faulty_example and faulty_example_lang")
    | req(((keys - ["finding_id", "severity", "title", "path", "line", "start_line", "side", "problem", "fix", "suggestion", "do_not_file_publicly", "type", "rule", "provenance", "impact", "evidence", "expected_behavior", "test_hint", "raised_by", "answered", "author", "level", "kind", "existing", "splinter_provenance", "security_assessment", "s1", "s2", "s3", "disposition", "decision", "follow_up_reason", "behavioral", "reproducer"]) | length) == 0; "a finding holds an unknown key")
    | req((.finding_id | type) == "string" and (.finding_id | test("^[rf]-[0-9a-f]{16}$")); "finding_id must be r- or f- and 16 hex digits")
    | req(.severity == "Critical" or .severity == "Moderate"; "severity must be Critical or Moderate")
    | req(.title | isstr(200); "title must be 1 to 200 characters")
    | req(.kind == null or .kind == "dry"; "kind must be dry when it is set")
    | req(.kind == null or .severity == "Moderate"; "a dry finding is Moderate; a duplicated security control keeps its severity and the Problem shape")
    | req((.path == null) == (.line == null); "path and line are set together, or both left out for a finding with no line")
    | req(.path == null or (.path | relpath); "path must be a relative repository path")
    | req(.line == null or (.line | isint); "line must be a positive integer")
    | req(.start_line == null or (.line != null and (.start_line | isint) and .start_line < .line); "start_line must be a positive integer below line")
    | req(.side == null or .side == "RIGHT" or .side == "LEFT"; "side must be RIGHT or LEFT")
    | req(.problem | isstr(4000); "problem must be 1 to 4000 characters")
    | req(.kind == "dry" or (.impact | isstr(4000)); "impact must be 1 to 4000 characters")
    | req(.kind != "dry" or ((.existing | type) == "string" and (.existing | test("^[^\\s`]+:[1-9][0-9]*$")) and (.existing | sub(":[0-9]+$"; "") | relpath)); "existing must be the <path>:<line> of the existing implementation")
    | req(.kind == "dry" or .existing == null; "existing belongs to a dry finding")
    | req(.kind == "dry" or .type == "question" or .decision == "on-default-branch" or (.fix | isstr(4000)); "fix must be 1 to 4000 characters: one plain sentence on what to change")
    | req(.fix | optstr; "fix must be 1 to 4000 characters when set")
    | req(.decision == null or (.decision | IN("fix", "follow-up", "on-default-branch")); "decision must be fix, follow-up, or on-default-branch when set")
    | req(.type != "question" or (.decision == null and .suggestion == null and .kind == null); "a question carries no decision, no suggestion, and no kind")
    | req(.decision != "on-default-branch" or .suggestion == null; "a bug already on the default branch gets no fix advice: leave out suggestion")
    | req((.decision == "follow-up") == (.follow_up_reason != null); "follow_up_reason is set exactly when decision is follow-up")
    | req(.decision != "follow-up" or (.severity != "Critical" and .type != "security" and .security_assessment == null); "a Critical or security finding is fixed in this pull request: it never becomes a follow-up task")
    | req(.follow_up_reason == null or (.follow_up_reason | isstr(400) and (test("@[A-Za-z0-9]") | not)); "follow_up_reason must be 1 to 400 characters and mention nobody")
    | req(.suggestion == null or (.suggestion | isstr(4000) and (printable | test("\\S"))); "suggestion must be 1 to 4000 characters of code when set")
    | req(.suggestion == null or (.suggestion | printable | test("<!--\\s*cr-") | not); "suggestion must not contain an agent marker")
    | req(.suggestion == null or (.suggestion | test("[\\x{061C}\\x{200E}\\x{200F}\\x{202A}-\\x{202E}\\x{2066}-\\x{2069}]") | not); "suggestion must not hold a bidirectional control character")
    | req(.do_not_file_publicly == null or (.do_not_file_publicly | type) == "boolean"; "do_not_file_publicly must be a boolean")
    | req((.behavioral | type) == "boolean"; "classify each finding as behavioral true or false")
    | req((.behavioral == true or .type == "bug") == (.reproducer != null);
        "finding \(.finding_id // .title // "without an id"): " + (if .reproducer == null
          then "a behavioral claim requires an executed reproducer; run it on the reviewed head before publishing and copy the failing assertion verbatim from its output into reproducer.assertion, or put the unproven claim under Not verified"
          else "carries a reproducer although it is neither a bug nor a behavioral claim" end))
    | req(.reproducer == null or (.reproducer |
        type == "object" and keys == ["assertion", "code", "command", "head", "language", "outcome"]
        and .head == $head and .outcome == "assertion-failed"
        and (.language | type == "string" and test("^[a-zA-Z0-9_+-]{1,20}$") and . != "suggestion")
        and (.code | isstr(4000) and test("\\S") and (. == printable) and (split("\n") | length <= 60))
        and ([.code,.command,.assertion] | all(type == "string" and (test("<!--|-->|--!>|[\\p{Cf}]") | not)))
        and (.command | isstr(500)) and (.assertion | isstr(1000)));
        "finding \(.finding_id // .title // "without an id"): the reproducer needs bounded code and the observed failing assertion on the reviewed head; put an unverified claim under Not verified")
    | req(.type == null or (.type | IN("bug", "tests", "refactor", "performance", "documentation", "security", "question")); "type must be bug, tests, refactor, performance, documentation, security, or question when set")
    | req((.rule | optstr) and (.provenance | optstr) and (.impact | optstr) and (.evidence | optstr) and (.expected_behavior | optstr) and (.test_hint | optstr) and (.answered | optstr); "rule, provenance, impact, evidence, expected_behavior, test_hint, and answered must be 1 to 4000 characters when set")
    | req([.title, .problem, .impact, .fix, .existing, .follow_up_reason] | map(select(. != null) | printable) | all(nocode); "a review carries no code: title, problem, impact, fix, existing, and follow_up_reason hold no fenced block")
    | req((.rule | if . == null then null else codespan | printable end) | marker_free; "rule must not contain an agent marker")
    | req(.raised_by == null or (.raised_by | IN("both", "leonardo-security")) or ((.raised_by | type) == "string" and (.raised_by | test("^(bebop|rocksteady|shredder|krang|baxter|splinter|leonardo)( [+] (bebop|rocksteady|shredder|krang|baxter|splinter|leonardo))*$"))); "raised_by must be leonardo-security, both, or view names joined with +: bebop, rocksteady, shredder, krang, baxter, splinter, leonardo")
    | req(.level == null or (.severity == "Moderate" and (.level == "High" or .level == "Medium" or .level == "Low")); "level must be High, Medium, or Low and belongs to a Moderate")
    | req(.author == null or ((.author | type) == "string" and (.author | test("^@[A-Za-z0-9][A-Za-z0-9-]{0,38}$"))); "author must be an @login")
    | req(.splinter_provenance == null or (.splinter_provenance | IN("splinter", "leonardo-security", "not-splinter")); "splinter_provenance must be splinter, leonardo-security or not-splinter")
    | req(.security_assessment == null or .security_assessment == "met" or .security_assessment == "unknown" or .security_assessment == "not-met"; "security_assessment is invalid")
    | req([.s1,.s2,.s3] | all(. == null or (type == "object" and ((keys - ["result","evidence"])|length) == 0 and (.result == "met" or .result == "unknown" or .result == "not-met") and ((.evidence|isstr(4000)) or (.result == "unknown" and .evidence == null)))); "S1-S3 must be typed evidence")
    | req(.type == "question" or (.evidence | type == "string" and test("^\\W*(failing-test|static-analysis|runtime-failure|exploit-path|logic-trace|rule-violation)\\b"));
        "finding \(.finding_id // .title // "without an id"): evidence must open with its kind (failing-test, static-analysis, runtime-failure, exploit-path, logic-trace, or rule-violation) and state the check; put a point without evidence under Needs verification")
    | req((security_signal | not) or .reproducer != null or (.evidence | type == "string" and test("\\S"));
        "a security finding requires evidence of the affected control or an executed defensive check")
    | req(.security_assessment != "unknown"; "an unresolved security candidate belongs in private verification evidence")
    | req(.type != "security" or .security_assessment != "not-met";
        "the security label requires a confirmed authorization or trust boundary violation")
    | {
        finding_id,
        reproducer,
        severity,
        title: (.title | inert),
        path,
        line,
        start_line,
        side: (.side // "RIGHT"),
        kind,
        existing: (.existing | if . == null then null else "`" + codespan + "`" | inert end),
        problem: (.problem | inert),
        impact: (.impact | if . == null then null else inert end),
        fix: (.fix | if . == null then null else inert end),
        suggestion: (.suggestion | if . == null then null else printable | split("\n") | map(sub("[ \t]+$"; "")) | join("\n") | sub("^\n+"; "") | sub("\\s+$"; "") end),
        lang: (.path | if . == null then "" else split("/") | last
          | if test("\\.blade\\.php$"; "i") then "blade" else (capture("\\.(?<e>[A-Za-z0-9+_-]{1,15})$") | .e | ascii_downcase) // "" end | if . == "suggestion" then "" else . end end),
        withhold: (.do_not_file_publicly == true or (.reproducer != null and security_signal)),
        type,
        label: (.type // (if .kind == "dry" then "refactor" elif .security_assessment == "met" then "security" else "bug" end)),
        low: (.level == "Low"),
        decision: (if .type == "question" then null else .decision // "fix" end),
        follow_up_reason: (.follow_up_reason | if . == null then null else inert | if test("[.!?]$") then . else . + "." end end),
        author,
        splinter_provenance,
        security_assessment,
        s1, s2, s3,
        disposition
      }
    | req([.problem, .impact, .fix, .existing, .follow_up_reason] | all(marker_free); "a text field must not contain an agent marker")
  )
# The flag holds for the finding id, and no merge drops it: every entry of a marked id carries it before the dedup below
# keeps one entry per id, path, and line.
| ([.[] | select(.withhold) | .finding_id] | unique) as $withheld_ids
| map(.withhold = (.finding_id | IN($withheld_ids[])))
| reduce .[] as $f ({seen: {}, out: []};
    ("\($f.finding_id) \($f.path) \($f.line)") as $k
    | if .seen[$k] then . else .seen[$k] = true | .out += [$f] end)
| .out
JQ

# A thread comment is the agent's own only when the current actor wrote it and it carries the actor's marker.
# The marker alone grants nothing: any other author, and a comment of the actor without the marker, is a
# reviewer comment.
IFS= read -r -d '' JQ_AGENT <<'JQ' || true
def agent_comment($actor):
  ((.author.login // "") == $actor) and ((.body // "") | contains("<!-- cr-inline:actor=\($actor) -->"));
JQ

# Every finding is listed in the Actionable comments block, except a withheld one. The flag holds for the finding id:
# every entry that shares the id of a withheld entry is withheld too.
IFS= read -r -d '' JQ_CLASSIFY <<'JQ' || true
[.[] | select(.withhold) | .finding_id] as $withheld_ids
| map(if (.finding_id | IN($withheld_ids[])) and ($private | not) then {class: "withheld", f: .} else {class: "listed", f: .} end)
JQ

# The Merge Risk block reads its grade and its sentence from the `Merge risk:` line of the hidden record, the one owner
# of both. The line is `**Merge risk:** <low|medium|high> — <one sentence> · impact: … · up to <short SHA>`. The sentence
# ends where the next ` · ` segment of the line starts. The one allowed `Review independence:` line of the record, the
# line of a review that the session which wrote the change ran itself, is shown under the summary; any other value of
# that line is refused.
IFS= read -r -d '' JQ_RISK <<'JQ' || true
"**Review independence:** not independent — helper agents are forbidden for this project" as $self_review
| ($meta | split("\n") | map(sub("\\s+$"; "")) | map(select(startswith("**Review independence:**")))) as $independence_lines
| (if ($independence_lines | length) == 0 then null
   elif $independence_lines == [$self_review] then $self_review
   else error("the record carries a Review independence line other than `\($self_review)`") end) as $independence
| ($meta | split("\n") | map(select(startswith("**Merge risk:** "))) | first // "") as $line
| ($line | capture("^\\*\\*Merge risk:\\*\\* (?<grade>low|medium|high) — (?<rest>.+)$")? // null)
| if . == null then error("the record has no Merge risk line of the form `**Merge risk:** low|medium|high — <sentence>`")
  else
    (.rest | split(" · ") | .[0] | printable | gsub("\\s+"; " ") | ltrimstr(" ") | rtrimstr(" ")) as $sentence
    | if ($sentence | length) < 1 then error("the Merge risk line of the record holds no sentence")
      else {grade, sentence: ($sentence | inert), icon: (if .grade == "low" then "🟢" elif .grade == "medium" then "🟡" else "🔴" end), independence: $independence}
      end
  end
JQ

# The data of the Walkthrough block, checked against the files of the pull request: a row names changed files only.
IFS= read -r -d '' JQ_WALK <<'JQ' || true
def oneline: printable | gsub("\\s+"; " ") | ltrimstr(" ") | rtrimstr(" ");
def cell: oneline | inert;
def level_name: ["Trivial", "Simple", "Moderate", "Complex", "Critical"][. - 1];
def testfile: ascii_downcase | test($test_re);
($files[0] | map(.filename, (.previous_filename // empty)) | map({key: ., value: true}) | from_entries) as $changed
| req(type == "object"; "the walkthrough must be a JSON object")
| req(((keys - ["tldr", "title", "description", "areas", "effort", "change_type", "diagram", "test_routes", "known_points", "tracked_security_gaps", "assignment_deferred", "since", "tested", "refuted_moderates", "discussed"]) | length) == 0; "the walkthrough holds an unknown key")
| req(.refuted_moderates == null or (.refuted_moderates | type == "array" and length <= 100
    and all(.[]; isstr(250) and (printable | nocode and (test("@[A-Za-z0-9]") | not))));
    "refuted_moderates holds at most 100 plain reasons without mentions")
| req(.discussed == null or (.discussed | type == "array" and length <= 100
    and all(.[]; type == "object" and ((keys - ["item", "url", "date", "result", "remainder", "evidence"]) | length) == 0
      and (.result | IN("holds", "holds in part", "does not hold", "decision"))
      and ((.result == "holds in part") == (.remainder != null))
      and (.remainder == null or (.remainder | isstr(400) and (printable | nocode and (test("@[A-Za-z0-9]") | not))))
      and ((.result | IN("holds in part", "does not hold")) == (.evidence != null))
      and (.evidence == null or (.evidence | type == "object" and ((keys - ["ran", "expected", "actual", "head", "review_url"]) | length) == 0
        and all(.ran, .expected, .actual; isstr(400) and (printable | nocode))
        and (.head | type == "string" and test("^([0-9a-f]{40}|[0-9a-f]{64})$"))
        and (.review_url == null or (.review_url | type == "string" and test("^https://github\\.com/[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+/pull/[0-9]+(#pullrequestreview-[0-9]+)?$")))))
      and (.item | isstr(250) and (printable | nocode and (test("@[A-Za-z0-9]") | not)))
      and (.date | type == "string" and test("^[0-9]{4}-[0-9]{2}-[0-9]{2}$"))
      and (.url == null or (.url | type == "string" and test("^https://(github\\.com/[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+/(pull|issues)/[0-9]+#(issuecomment-|discussion_r|pullrequestreview-)[0-9]+|[A-Za-z0-9-]+\\.atlassian\\.net/browse/[A-Z][A-Z0-9_]*-[0-9]+\\?focusedCommentId=[0-9]+)$")))));
    "discussed holds at most 100 rows {item, url, date, result, remainder, evidence}: a finding_id or a plain question without mentions, the verified comment URL or null, the comment date, and the verification result; holds in part names its remainder, and a claim that does not hold or holds in part carries its evidence {ran, expected, actual, head, review_url}")
| req(.tested == null or (.tested | isstr(400) and (test("@[A-Za-z0-9]") | not)); "walkthrough tested must be 1 to 400 characters and mention nobody when set")
| req(.since == null or (.since | type == "string" and test("^[0-9a-f]{40}$")); "walkthrough since must be a full 40-character commit SHA when set")
| req(.tldr | isstr(1000); "walkthrough tldr must be 1 to 500 characters")
| req(.tldr | printable | split("\n") | all(test("^\\s*[#>|<]") | not); "the walkthrough tldr is plain sentences: no line starts with #, >, |, or <")
| req(.description | isstr(1500); "walkthrough description must be 1 to 1500 characters")
| req(.title == null or (.title | isstr(100)); "walkthrough title must be 1 to 100 characters when set")
| req(.test_routes == null or ((.test_routes | type) == "array" and (.test_routes | length) <= 30
    and (.test_routes | all(type == "object" and ((keys - ["method", "path", "try"]) | length) == 0
      and (.method | IN("GET", "POST", "PUT", "PATCH", "DELETE")) and (.path | isstr(200) and test("^/[^\\s`<>|]*$")) and (.try | isstr(200))))); "test_routes must hold at most 30 rows of a method (GET, POST, PUT, PATCH, DELETE), a path that starts with /, and a line on what to try")
| req(.known_points == null or ((.known_points | type) == "array" and (.known_points | length) >= 1 and (.known_points | length) <= 30
    and (.known_points | all(type == "object"
      and (.issue | isstr(300) and test("^https://(github\\.com/[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+/issues/[1-9][0-9]{0,8}|[A-Za-z0-9.-]+/browse/[A-Z][A-Z0-9_]*-[1-9][0-9]{0,8})$"))
      and (if has("security")
           then .security == true and (keys == ["issue", "security"]
             or (keys == ["fix", "issue", "merge_pending", "missing_native_link", "security"]
               and (.fix | isstr(300) and test("^https://github\\.com/[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+/pull/[1-9][0-9]{0,8}$"))
               and (.merge_pending | type) == "boolean" and (.missing_native_link | type) == "boolean"))
           else ((keys - ["title", "place", "issue", "covers"]) | length) == 0
             and (.title | isstr(200)) and (.place == null or (.place | isstr(200) and test("^[^\\s`<>|]+$")))
             and (.covers | isstr(400)) end)))); "known_points must hold 1 to 30 rows of a title, an optional place, the https URL of a GitHub issue or a JIRA issue, and one sentence on what the issue covers; a security row holds the issue URL and security true, plus verified external-fix metadata when available")
| req(.assignment_deferred == null or (.assignment_deferred | type == "object" and keys == ["source","tasks"]
    and (.source | isstr(300)) and (.tasks | type == "array" and length > 0 and length <= 30)
    and ([.source,.tasks[]] | all(type == "string" and test("^(https://github\\.com/[a-zA-Z0-9_.-]+/[a-zA-Z0-9_.-]+/issues/[1-9][0-9]{0,8}|[A-Z][A-Z0-9_]*-[1-9][0-9]{0,8})$"))));
    "assignment_deferred requires a source and one task reference per deferred point")
| req(.tracked_security_gaps == null or (
    (.tracked_security_gaps | type) == "array" and (.tracked_security_gaps | length) > 0 and (.tracked_security_gaps | length) <= 30
    and all(.tracked_security_gaps[]; type == "object" and keys == ["fix", "severity"]
      and (.severity | IN("High", "Moderate", "Low"))
      and (.fix | isstr(300) and test("^https://(github\\.com/[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+/(issues|pull)/[1-9][0-9]{0,8}|[a-z0-9][a-z0-9-]*\\.atlassian\\.net/browse/[A-Z][A-Z0-9_]*-[1-9][0-9]{0,8})$"))));
    "tracked_security_gaps takes only original severity and a verified fix URL")
| req([.tldr, .description, .title, (.areas | if type == "array" then .[] | objects | .layer, .summary, (.files | arrays | .[]) else empty end), (.test_routes // [] | .[] | .path, .try), (.known_points // [] | .[] | .title, .covers), .tested] | map(select(type == "string") | printable) | all(nocode); "the walkthrough carries no code: no fenced block in the tldr, the description, the title, a layer, a summary, a file, or a line to try")
| req((.areas | type) == "array" and (.areas | length) >= 1 and (.areas | length) <= 20; "walkthrough areas must hold 1 to 20 rows")
| req(.areas | all(type == "object" and ((keys - ["layer", "files", "summary"]) | length) == 0 and (.layer | isstr(100)) and (.summary | isstr(300))
    and ((.files | type) == "array") and (.files | length) >= 1 and (.files | length) <= 500 and (.files | all(relpath))); "every walkthrough area needs a layer, a summary, and 1 to 500 relative file paths")
| req([.areas[].files[]] | all(. as $f | $changed[$f] == true); "a walkthrough area names a file that the reviewed changes do not touch")
| req(($changed | keys | all(testfile)) or ([.areas[].files[]] | all(testfile | not)); "a walkthrough area names a test file: the walkthrough lists no test file unless the pull request changes only tests")
| req(.effort | type == "object" and ((keys - ["level", "minutes"]) | length) == 0 and (.level | isint) and .level <= 5 and (.minutes | isint) and .minutes <= 999; "walkthrough effort needs a level of 1 to 5 and minutes of 1 to 999")
| req(.change_type as $c | ["Feature", "Bug fix", "Refactor", "Performance", "Security", "Tests", "Documentation", "Chore"] | any(. == $c); "walkthrough change_type must be Feature, Bug fix, Refactor, Performance, Security, Tests, Documentation, or Chore")
| req(.diagram == null or (.diagram | type == "string" and length <= 4000 and (printable | test("^sequenceDiagram") and nocode and (test("<!--") | not) and ((split("\n") | length) <= 60))); "the walkthrough diagram must be a mermaid sequenceDiagram of 60 lines at most, with no fenced block and no comment marker")
| {
    tldr: ((.tldr | printable | gsub("^\\s+|\\s+$"; "") | inert) as $summary | (if .assignment_deferred == null then $summary else ($summary | sub("[.]$"; "")) end) + (if .assignment_deferred == null then "" else
      .assignment_deferred.tasks | length as $n | (unique | map(if startswith("https://") then "#" + (split("/") | last) else . end) | join(", ")) as $keys |
      ", and \($n) deferred \(if $n == 1 then "point is" else "points are" end) linked to related tasks (\($keys))." end)),
    since: (.since | if . == null then null else .[0:7] end),
    title: (.title | if . == null then null else oneline | inert end),
    description: (.description | oneline | inert),
    tested: (.tested | if . == null then null else oneline | inert end),
    areas: [.areas[] | {paths: .files, layer: (.layer | cell), summary: (.summary | cell),
        files: ((.files | length) as $n | (.files[0:4] | map("`" + gsub("`"; "") + "`" | inert) | join(", ")) + (if $n > 4 then " and \($n - 4) more" else "" end))}],
    effort: "\(.effort.level) (\(.effort.level | level_name)) | ~\(.effort.minutes) minutes",
    change_type,
    diagram: (.diagram | if . == null then null else printable | rtrimstr("\n") end),
    routes: [(.test_routes // [])[] | "| \("`\(.method) \(.path | gsub("`"; ""))`" | inert) | \(.try | cell) |"],
    tracked: [(.tracked_security_gaps // [])[]
      | "- **\(.severity)** — Already on the default branch. [Fix tracked here](\(.fix))."],
    refuted: [(.refuted_moderates // [])[] | "- \(. | cell)"],
    discussed: [(.discussed // [])[] | "- \(.item | cell) — \(if .url == null then "" else "[comment](\(.url)), " end)\(.date) — **\(.result)**"
      + (if .remainder == null then "" else ": \(.remainder | cell)" end)
      + (if .evidence == null then "" else
          "\n  Evidence on `\(.evidence.head[0:12])`: ran \(.evidence.ran | cell); expected: \(.evidence.expected | cell); actual: \(.evidence.actual | cell)"
          + (if .evidence.review_url == null then "" else " — [Reproducer](\(.evidence.review_url))" end) end)],
    pending_fix: any((.known_points // [])[]; .merge_pending == true),
    external_fixes: [(.known_points // [])[] | select(.fix != null)
      | (.issue | split("/") | if .[-2] == "issues" then "#" + last else last end) as $issue
      | (.fix | split("/") | last) as $pr
      | "- Tracked in another task. [\($issue)](\(.issue)) [PR #\($pr)](\(.fix))"
        + (if .merge_pending then " This PR can merge once the fix has merged." else "" end)
        + (if .missing_native_link then " The Jira issue link is missing. The task owner can add it under Linked work items." else "" end)],
    known: [(.known_points // [])[] | select(.fix == null) | (.issue | capture("(?:/issues/(?<n>[0-9]+)|/browse/(?<k>[A-Z][A-Z0-9_]*-[0-9]+))$")) as $ref
        | "[\(if $ref.n != null then "#" + $ref.n else $ref.k end)](\(.issue))" as $link
        | if .security == true
          then "A security point is covered by the already created task \($link)."
          else "The already created task \($link) covers **\(.title | cell)**\(if .place == null then "" else " (" + ("`\(.place | gsub("`"; ""))`" | inert) + ")" end): \(.covers | cell)" end]
  }
| req((.tldr | length) >= 1 and (.tldr | length) <= 500; "the walkthrough tldr is \(.tldr | length) characters once normalised; it must hold 1 to 500, so write it shorter")
JQ

# The draft body of the review. It ends with the actor marker; the fingerprint marker is added by
# ai-team carry-lines before JQ_REVIEW builds the request. Every finding that is not withheld is one Actionable
# comments entry, on a changed line or not: the review carries no inline comment.
IFS= read -r -d '' JQ_PAYLOAD <<'JQ' || true
def icon: if .label == "question" then "ℹ️" elif .severity == "Critical" then "🔴" elif .low then "🟢" else "🟡" end;
def rank: .label as $label | (if .label == "question" then 3 elif .severity == "Critical" then 0 elif .low then 2 else 1 end) * 10
  + (["security", "bug", "tests", "refactor", "performance", "documentation"] | index($label) // 9);
def words: if . <= 10 then ["zero", "one", "two", "three", "four", "five", "six", "seven", "eight", "nine", "ten"][.] else tostring end;
def count_of($one; $many): "\(words) \(if . == 1 then $one else $many end)";
def oneline: gsub("\\s+"; " ") | ltrimstr(" ") | rtrimstr(" ");
def place: if .line == null then "" else " · " + ("`\(.path | gsub("`"; "")):\(.line)`" | inert) end;
def fix_text: if .kind == "dry" then (.fix // "Use the existing implementation in \(.existing) instead of repeating the logic.") else .fix end;
def fix_part: if .label == "question" or .decision == "on-default-branch" then "" else "\n**How to fix:** \(fix_text | oneline)" end;
def later: " I am not creating the task yet, I will create it when it is needed.";
def decision_line:
  if .label == "question" then ""
  elif .decision == "follow-up" then "\n**Follow-up task:** \(.follow_up_reason | oneline)\(later)"
  elif .decision == "on-default-branch" then "\n**Follow-up task:** the bug already exists on the default branch, I propose to handle it separately.\(later)"
  elif .author == null then "\n**Fix in this PR:** The fix is quick and no follow-up task is proposed."
  else "\n**Fix in this PR:** \(.author) please fix this in this PR, the fix is quick and no follow-up task is proposed." end;
def condition_text($name; $value):
  "\n**\($name) result:** \($value.result)\n**\($name) evidence:** \(($value.evidence // "Unknown") | oneline | inert_code)";
def typed_security:
  if .security_assessment == null then "" else
    "\n**Security assessment:** \(.security_assessment)\(condition_text("S1"; .s1))\(condition_text("S2"; .s2))\(condition_text("S3"; .s3))"
    + (if .disposition == null then "" else "\n**Filed follow-up:** \(.disposition.url | oneline | inert_code) — \(.disposition.reason | oneline | inert_code)" end)
  end;
# The one image of the review: the caption and the URL come from the screenshot step of this script, which checks the
# caption against the allowed characters and the URL against the one allowed shape, never from a finding. The bold
# caption sits directly above its image and is the alternative text of the image.
def shot_lines: .finding_id as $id | [$shots[] | select(.finding_id == $id) | "\n\n**\(.caption)**\n![\(.caption)](\(.url))"] | join("");
# The suggested code of a finding: a fence one backtick longer than the longest backtick run of the code (three at
# least), so no line of the code closes it, and the language of the finding's file. The code renders as written.
def fence($s): ((([$s | match("`+"; "g") | .length] | max) // 0) as $m | [$m, 2] | max + 1) as $n | ("`" * $n);
def code_block: fence(.suggestion) as $f | "\($f)\(.lang)\n\(.suggestion)\n\($f)";
def proof_block: .reproducer | fence(.code) as $f | "\($f)\(.language)\n\(.code)\n\($f)";
def proof_part: if .reproducer == null then "" else "\n\n**Reproducer**\n\(proof_block)\n" end;
def replaces: if .line == null or .side == "LEFT" then "" elif .start_line != null then " (replaces lines \(.start_line)–\(.line))" else " (replaces line \(.line))" end;
def code_part: if .suggestion == null then "" else "\n**Suggested code**\(replaces):\n\(code_block)" end;
def entry: "\(icon) **(\(.label)):** \(.title | oneline)\(place)\n\(.problem | oneline)\(proof_part)\(fix_part)\(typed_security)\(if .show then code_part else "" end)\(decision_line)\(shot_lines)";
# The opening paragraph: what is left before the merge, the already created tasks that cover a finding, who must act
# (each mention starts its sentence), the proposed follow-up tasks, and the closing thumbs-up.
def summary($entries; $known; $withheld; $tested; $pending_fix):
  [$entries[] | select(.label != "question" and .decision == "fix")] as $fixes
  | ([$entries[] | select(.label == "question")] | length) as $questions
  | ([$entries[] | select(.label != "question" and .decision != "fix")] | length) as $follow
  | ([($fixes | length | select(. > 0) | count_of("point to fix"; "points to fix")), ($questions | select(. > 0) | count_of("question to confirm"; "questions to confirm"))]) as $left
  | ([$fixes[] | .author | select(. != null)] | unique) as $authors
  | [if $withheld > 0 and $left == [] then "The review lists no point to fix here."
     elif $left == [] and $pending_fix then "The merge waits for the fix tracked in another task."
     elif $left == [] then "Nothing is left to fix before the merge."
     elif $withheld > 0 then "The review lists \($left | join(" and "))."
     else "Before the merge, \($left | join(" and ")) \(if ($fixes | length) + $questions == 1 then "remains" else "remain" end)." end]
  + (if $left != [] and $pending_fix then ["The merge also waits for the fix tracked in another task."] else [] end)
  + $known
  + (if ($authors | length) == 1 then [$fixes | length | "\($authors[0]) please fix \(if . == 1 then "the point" else "the " + words + " points" end) marked “Fix in this PR”."]
     else [$authors[] as $a | [$fixes[] | select(.author == $a)] | length | "\($a) please fix \(if . == 1 then "the point" else "the " + words + " points" end) marked “Fix in this PR”."]
       + ([$fixes[] | select(.author == null)] | length | if . == 0 then [] else ["The pull-request author should fix \(if . == 1 then "the point" else "the " + words + " points" end) marked “Fix in this PR”."] end) end)
  + (if $questions == 0 then [] elif $questions == 1 then ["The question below needs a human decision."] else ["The \($questions | words) questions below need a human decision."] end)
  + (if $follow == 0 then [] elif $follow == 1 then ["I propose one point as a follow-up task."] else ["I propose \($follow | words) points as follow-up tasks."] end)
  | join(" ") + (if $withheld > 0 then "" else " 👍" end) + (if $tested == null then "" else " " + $tested end);
def collapsed($summary; $content): "<details>\n<summary>\($summary)</summary>\n<dl>\n<dd>\n<br>\n\n\($content)\n\n</dd>\n</dl>\n</details>";
[.[] | select(.class == "listed") | .f] as $listed
| ([.[] | select(.class == "withheld")] | length) as $withheld_count
# The suggested code fits the budget of the body: it is shown in entry order, Critical first, while the code parts
# shown so far fit `$budget` characters; from the first code part past the budget on, every code part is left out, and
# each entry keeps its Fix sentence.
| ($listed | sort_by(rank)
   | reduce .[] as $f ({used: 0, full: false, out: []};
       ($f | code_part | length) as $c
       | if $c > 0 and (.full | not) and .used + $c <= $budget then .used += $c | .out += [$f + {show: true}]
         else (if $c > 0 then .full = true else . end) | .out += [$f + {show: false}] end)) as $coded
| [$coded.out[] | entry] as $entries
| summary($coded.out; $walk.known; $withheld_count; $walk.tested; $walk.pending_fix) as $summary
| ([ $scenarios[] | select(.verdict == "Not verified")
     | "Interactive testing has a local exception: \(.scenario | oneline | inert) — \(.local_reason | oneline | inert)" ] | .[0] // null) as $scenario_exception
| $walk.tldr as $tldr_block
| collapsed("<strong>Merge Risk:</strong> <strong>\($risk.icon) \($risk.grade | .[0:1] | ascii_upcase)\($risk.grade | .[1:])</strong> · up to <code>\($short)</code>"; $risk.sentence) as $risk_block
| (([$walk.description]
    + (if $walk.title == null then [] else ["**Changes: \($walk.title)**"] end)
    + [(["|Layer / File(s)|Summary|", "|:---|:---|"] + [$walk.areas[] | "|**\(.layer)** <br> \(.files)|\(.summary)|"] | join("\n"))]
    + ["**Estimated code review effort:** \($walk.effort)\n**Change:** \($walk.change_type)"]
    + (if $walk.diagram == null then [] else ["### Sequence Diagram(s)", "```mermaid\n\($walk.diagram)\n```"] end))
   | join("\n\n")) as $walk_content
| collapsed("<strong>Walkthrough</strong>" + (if $walk.since == null then "" else " · since <code>\($walk.since)</code>" end); $walk_content) as $walk_block
| (if ($walk.routes | length) == 0 then null else collapsed("<strong>Where to test</strong>"; (["| Method and path | What to try |", "| :--- | :--- |"] + $walk.routes) | join("\n")) end) as $test_block
| (if ($scenarios | length) == 0 then null
   else collapsed("<strong>Interactive testing</strong>";
     (["| Scenario | Verdict | Observation |", "| :--- | :--- | :--- |"]
       + [$scenarios[] | "| \(.scenario | oneline | inert) | \(.verdict | oneline | inert) | \(.observation | oneline | inert) |"])
       | join("\n")) end) as $interactive_block
| (if ($entries | length) == 0 then null
   else collapsed("<strong>Actionable comments (\($entries | length))</strong>"; $entries | join("\n\n")) end) as $actionable_block
| (if ($walk.external_fixes | length) == 0 then null
   else collapsed("<strong>Review findings</strong>"; $walk.external_fixes | join("\n")) end) as $external_fixes_block
| (if ($walk.tracked | length) == 0 then null
   else collapsed("<strong>Tracked security gaps (\($walk.tracked | length))</strong>"; $walk.tracked | join("\n")) end) as $tracked_block
| (if ($walk.discussed | length) == 0 then null
   else collapsed("<strong>Discussed after the previous report (\($walk.discussed | length))</strong>"; $walk.discussed | join("\n")) end) as $discussed_block
| (if ($walk.refuted | length) == 0 then null
   else collapsed("<strong>Refuted Moderate candidates (\($walk.refuted | length))</strong>"; $walk.refuted | join("\n")) end) as $refuted_block
| {
    listed: ($entries | length),
    finding_headers: [$entries[] | split("\n")[0]],
    code_used: $coded.used,
    code_shown: ([$coded.out[] | select(.show)] | length),
    code_omitted: ([$coded.out[] | select(.show | not) | select(.suggestion != null)] | length),
    blocks: ((if $walk.diagram == null then [] else ["```mermaid\n\($walk.diagram)\n```"] end) + [$coded.out[] | select(.show) | code_block] + [$listed[] | select(.reproducer != null) | proof_block]),
    body: ([$summary, $scenario_exception, $tldr_block, $risk.independence, $risk_block, $walk_block, $test_block, $interactive_block, $actionable_block, $external_fixes_block, $tracked_block, $discussed_block, $refuted_block, ($meta | rtrimstr("\n")), "<!-- cr-comment:actor=\($actor) -->"] | map(select(. != null)) | join("\n\n")),
    visible_text: ([$summary, $scenario_exception, $walk.tldr, $risk.independence, $risk.sentence, $walk_content, $interactive_block] + $walk.routes + $entries + $walk.external_fixes + $walk.tracked + $walk.discussed + $walk.refuted | map(select(. != null)) | join("\n\n"))
  }
JQ

# The request: the review carries no inline comment, so it has no `comments` key. The final body must hold exactly one
# hidden record, one fingerprint marker, and one actor marker, no inline marker, and no fenced block in the visible part
# but the diagram of the Walkthrough, and it must fit the 65536 characters GitHub accepts.
IFS= read -r -d '' JQ_REVIEW <<'JQ' || true
def count($re): [match($re; "g")] | length;
{commit_id: $commit, event: "COMMENT", body: $body} as $r
| ($body | split("\n<!-- cr-review-meta\n")[0]) as $visible
| if ($body | count("<!--\\s*cr-inline:")) == 0
     and ($body | count("<!--\\s*cr-review-meta")) == 1 and ($body | count("<!--\\s*cr-comment:lines=")) == 1
     and ($body | count("<!--\\s*cr-comment:actor=")) == 1 and ($body | count("<!--\\s*cr-comment:")) == 2
  then . else error("the review body does not hold exactly its own markers") end
# The body lines lose their trailing blanks on the way (the line fingerprint trims them), so each allowed block is
# trimmed the same way, and the longest block is removed first, so a block that holds another one is removed whole.
| if (reduce (.blocks | map(split("\n") | map(sub("[ \t]+$"; "")) | join("\n")) | sort_by(-length) | .[]) as $b ($visible; split($b) | join("")) | count("```|~~~")) == 0
  then . else error("the visible review body holds a fenced block other than the sequence diagram, verified reproducers and suggested code") end
| if ($body | length) <= 65536 then $r else error("the review body is longer than the 65536 characters GitHub accepts") end
JQ

THREADS_QUERY='query($owner:String!,$repo:String!,$number:Int!,$cursor:String){repository(owner:$owner,name:$repo){pullRequest(number:$number){reviewThreads(first:100,after:$cursor){pageInfo{hasNextPage endCursor} nodes{id isResolved path line originalLine comments(first:100){pageInfo{hasNextPage endCursor} nodes{author{login} body}}}}}}}'
COMMENTS_QUERY='query($threadId:ID!,$cursor:String){node(id:$threadId){... on PullRequestReviewThread{comments(first:100,after:$cursor){pageInfo{hasNextPage endCursor} nodes{author{login} body}}}}}'
RESOLVE_MUTATION='mutation($threadId:ID!){resolveReviewThread(input:{threadId:$threadId}){thread{isResolved}}}'

# Writes the review threads of the pull request, every page, to the file given as $1 as one JSON array.
fetch_threads() {
  local out="$1" cursor="" page=0 resp
  printf '[]' >"$out"
  while :; do
    page=$((page + 1))
    if [[ $page -gt 50 ]]; then
      die 3 "more than 50 pages of review threads on ${NWO}#${NUMBER}; nothing was published"
    fi
    if [[ -n "$cursor" ]]; then
      resp="$(gh api --hostname github.com graphql -f query="$THREADS_QUERY" -f owner="$OWNER" -f repo="$REPO" -F number="$NUMBER" -f cursor="$cursor" 2>"$TMP_ROOT/threads.err")" \
        || die 3 "review thread lookup failed on ${NWO}#${NUMBER}, nothing was published: $(cat "$TMP_ROOT/threads.err")"
    else
      resp="$(gh api --hostname github.com graphql -f query="$THREADS_QUERY" -f owner="$OWNER" -f repo="$REPO" -F number="$NUMBER" 2>"$TMP_ROOT/threads.err")" \
        || die 3 "review thread lookup failed on ${NWO}#${NUMBER}, nothing was published: $(cat "$TMP_ROOT/threads.err")"
    fi
    printf '%s' "$resp" >"$TMP_ROOT/page.json"
    jq -e '.data.repository.pullRequest.reviewThreads.nodes | type == "array"' "$TMP_ROOT/page.json" >/dev/null 2>&1 \
      || die 3 "review thread lookup on ${NWO}#${NUMBER} returned no thread list, nothing was published"
    jq -s '.[0] + .[1].data.repository.pullRequest.reviewThreads.nodes' "$out" "$TMP_ROOT/page.json" >"$out.next"
    mv "$out.next" "$out"
    if [[ "$(jq -r '.data.repository.pullRequest.reviewThreads.pageInfo.hasNextPage' "$TMP_ROOT/page.json")" != "true" ]]; then
      extend_thread_comments "$out"
      return 0
    fi
    cursor="$(jq -r '.data.repository.pullRequest.reviewThreads.pageInfo.endCursor // empty' "$TMP_ROOT/page.json")"
    [[ -n "$cursor" ]] || die 3 "review thread lookup on ${NWO}#${NUMBER} returned a next page without a cursor, nothing was published"
  done
}

# Pages the comments of every thread whose comment list has a next page, so a reply past the first 100 is seen.
extend_thread_comments() {
  local file="$1" thread_id cursor page resp
  while IFS= read -r thread_id; do
    cursor="$(jq -r --arg id "$thread_id" '.[] | select(.id == $id) | .comments.pageInfo.endCursor // empty' "$file")"
    page=0
    while [[ -n "$cursor" ]]; do
      page=$((page + 1))
      if [[ $page -gt 50 ]]; then
        die 3 "more than 50 pages of comments in one review thread on ${NWO}#${NUMBER}; nothing was published"
      fi
      resp="$(gh api --hostname github.com graphql -f query="$COMMENTS_QUERY" -f threadId="$thread_id" -f cursor="$cursor" 2>"$TMP_ROOT/comments.err")" \
        || die 3 "review thread comment lookup failed on ${NWO}#${NUMBER}, nothing was published: $(cat "$TMP_ROOT/comments.err")"
      printf '%s' "$resp" >"$TMP_ROOT/page.json"
      jq -e '.data.node.comments.nodes | type == "array"' "$TMP_ROOT/page.json" >/dev/null 2>&1 \
        || die 3 "review thread comment lookup on ${NWO}#${NUMBER} returned no comment list, nothing was published"
      jq --arg id "$thread_id" --slurpfile page "$TMP_ROOT/page.json" '
        map(if .id == $id
            then .comments.nodes += $page[0].data.node.comments.nodes | .comments.pageInfo = $page[0].data.node.comments.pageInfo
            else . end)' "$file" >"$file.next"
      mv "$file.next" "$file"
      if [[ "$(jq -r '.data.node.comments.pageInfo.hasNextPage' "$TMP_ROOT/page.json")" == "true" ]]; then
        cursor="$(jq -r '.data.node.comments.pageInfo.endCursor // empty' "$TMP_ROOT/page.json")"
      else
        cursor=""
      fi
    done
  done < <(jq -r '.[] | select(.comments.pageInfo.hasNextPage == true) | .id' "$file")
}

read_head() {
  local resp sha
  resp="$(gh api --hostname github.com "repos/${NWO}/pulls/${NUMBER}" 2>"$TMP_ROOT/head.err")" \
    || die 3 "pull request lookup failed on ${NWO}#${NUMBER}, nothing was published: $(cat "$TMP_ROOT/head.err")"
  sha="$(printf '%s' "$resp" | jq -r '.head.sha // empty' 2>/dev/null || true)"
  [[ "$sha" =~ ^[0-9a-f]{40}$ ]] || die 3 "pull request ${NWO}#${NUMBER} returned no head SHA, nothing was published"
  HEAD_SHA="$sha"
}

# Renders the draft body for one code budget, checks its visible text for the package's own tooling, and adds the line
# fingerprint: writes draft.json, visible.md, and body.md.
render_review_body() {
  local commit="$1" budget="$2"
  jq --arg actor "$ACTOR" --rawfile meta "$TMP_ROOT/meta.wrapped" --slurpfile risk_doc "$TMP_ROOT/risk.json" --slurpfile walk_doc "$TMP_ROOT/walk.json" --slurpfile shots_doc "$TMP_ROOT/shots.json" --slurpfile scenarios_doc "$TMP_ROOT/scenarios.visible.json" \
    --arg short "${commit:0:7}" --argjson budget "$budget" \
    "$JQ_DEFS"$'\n''$risk_doc[0] as $risk | $walk_doc[0] as $walk | $shots_doc[0] as $shots | ($scenarios_doc[0] // []) as $scenarios | '"$JQ_PAYLOAD" "$TMP_ROOT/classified.json" >"$TMP_ROOT/draft.json" 2>"$TMP_ROOT/payload.err" \
    || die 1 "the rendered review was refused, nothing was published: $(sed -E 's/^jq: error \(at [^)]*\): //' "$TMP_ROOT/payload.err" | head -n 1)"
  jq -j '.visible_text' "$TMP_ROOT/draft.json" >"$TMP_ROOT/visible.md"
  local visible_rc=0
  "$ENGINE" visible-text --skills-root "$SKILL_ROOT" --commands-root "$HERE/../.." --text "$TMP_ROOT/visible.md" --repo-paths "$TMP_ROOT/repo-paths.txt" --diff-text "$TMP_ROOT/diff-text.txt" >"$TMP_ROOT/visible-check.json" 2>"$TMP_ROOT/visible.err" || visible_rc=$?
  if [[ "$visible_rc" -eq 3 ]]; then
    die 1 "the visible review text names the package tooling $(jq -r '.names | join(", ")' "$TMP_ROOT/visible-check.json" | head -c 300); describe the step in plain words (rules/code-review/general.md *Visible review text names none of the package's own tooling*), nothing was published"
  fi
  [[ "$visible_rc" -eq 0 ]] || die 1 "the check of the visible review text did not pass, nothing was published: $(head -c 300 "$TMP_ROOT/visible.err")"
  jq -j '.body' "$TMP_ROOT/draft.json" >"$TMP_ROOT/body.draft"
  "$TEAM" carry-lines markdown cr-comment "$TMP_ROOT/body.draft" >"$TMP_ROOT/body.md" 2>"$TMP_ROOT/carry.err" \
    || die 1 "the line fingerprint of the review body failed, nothing was published: $(head -c 300 "$TMP_ROOT/carry.err")"
}

# Renders the body for the largest code budget that fits the 65536 characters GitHub accepts: the suggested code never
# fails the publish. When the body is too long, it is rendered again with a code budget smaller by the excess, so code
# parts are left out until it fits, and the last pass shows no code at all. Writes draft.json and body.md.
render_passes() {
  local commit="$1" budget=65536 pass body_len code_used
  for pass in 1 2 3 4; do
    [[ "$pass" -lt 4 ]] || budget=0
    render_review_body "$commit" "$budget"
    body_len="$(jq -R -s 'length' "$TMP_ROOT/body.md")"
    code_used="$(jq '.code_used' "$TMP_ROOT/draft.json")"
    if [[ "$body_len" -le 65536 || "$code_used" -eq 0 ]]; then
      break
    fi
    budget=$((code_used - (body_len - 65536) - 256))
    [[ "$budget" -gt 0 ]] || budget=0
  done
}

# Uploads the screenshots of the manifest that every check lets through, and writes the data the body renders to shots.json
# (one {finding_id, caption, url, state} per image, the base image of a finding first). It runs only after the record, the
# withheld-finding, and the head checks passed. Every refusal leaves the finding text only and names the reason on stderr;
# none fails the review. The screenshot guard owns the manifest conditions, ai-team review-asset the write, and the
# `verify` call below the URL: the caption must hold only the allowed characters and the URL must have the one allowed
# shape of this pull request, on a commit that `cr-assets` holds. The caption is the version prefix of the guard in the
# language of the review, ` – `, and the `observed_review` sentence of the capture.
publish_screenshots() {
  local manifest="$1" slug="$2" commit="$3" approval="$4" language="$5" pr_url guard_out ok entry fid state file url n i
  pr_url="https://github.com/${NWO}/pull/${NUMBER}"
  [[ -r "$manifest" ]] || { echo "$PROG: screenshots skipped: the manifest cannot be read; the findings stay text only" >&2; return 0; }
  guard_out="$("$SCREENSHOT_GUARD" screenshot-guard manifest "$manifest" "$slug" 2>"$TMP_ROOT/guard.err")" \
    || { echo "$PROG: screenshots skipped: the manifest is not a valid screenshot manifest ($(head -c 300 "$TMP_ROOT/guard.err")); the findings stay text only" >&2; return 0; }
  jq -r '.skipped[] | "screenshot skipped for \(.finding_id): \(.reason); the finding stays text only"' <<<"$guard_out" | sed "s/^/$PROG: /" >&2
  # A screenshot belongs to a published finding of the same type that is not withheld.
  local evidence regressions
  evidence="$(dirname -- "$manifest")/$slug.screenshot-evidence.json"
  if ! "$SCREENSHOT_GUARD" screenshot-guard evidence "$evidence" "$slug" "$approval" >"$TMP_ROOT/evidence.json" 2>"$TMP_ROOT/guard.err"; then
    echo "$PROG: screenshots skipped: independent QA evidence does not match the authorized digest ($(head -c 300 "$TMP_ROOT/guard.err")); text only" >&2
    return 0
  fi
  if ! grep -Fxq "**Reviewed revision:** $commit" "$TMP_ROOT/meta.md"; then
    echo "$PROG: screenshots skipped: the record of the review has no line \"**Reviewed revision:** $commit\"; text only" >&2
    return 0
  fi
  if ! "$HOME/.local/bin/ai-review-engine" extract-findings --round --repo "$NWO" --pr "$NUMBER" --input "$TMP_ROOT/meta.md" >"$TMP_ROOT/review-findings.jsonl" 2>/dev/null; then
    echo "$PROG: the verified finding record is unavailable; text only" >&2
    return 0
  fi
  awk -F'|' '/^## / {section=($0=="## Interactive testing")} section && NF>=5 {
    for (i=2; i<=4; i++) gsub(/^[[:space:]]+|[[:space:]]+$/, "", $i)
    if ($4=="Failed" || $4=="Not met") print $2 "\t" $3
  }' "$TMP_ROOT/meta.md" >"$TMP_ROOT/failed-steps"
  # The guard approves the captures of the finding group from this record of the reviewed findings and failed steps.
  jq -n --slurpfile cls "$TMP_ROOT/classified.json" --slurpfile reviewed "$TMP_ROOT/review-findings.jsonl" --rawfile failed "$TMP_ROOT/failed-steps" '
    {findings: [$reviewed[] | . as $r | {finding_id: $r.finding_id, file: $r.file, line: $r.line,
        text: ([$cls[0][] | select(.f.finding_id == $r.finding_id) | .f.title + " " + .f.problem] | first // "")}],
     failed_steps: [$failed | split("\n")[] | select(length > 0) | split("\t") | {step: .[0], viewport: .[1]}]}' >"$TMP_ROOT/review.json"
  if ! "$SCREENSHOT_GUARD" screenshot-guard evidence "$evidence" "$slug" "$approval" --review "$TMP_ROOT/review.json" >"$TMP_ROOT/evidence.json" 2>"$TMP_ROOT/guard.err"; then
    echo "$PROG: the capture record is invalid ($(head -c 300 "$TMP_ROOT/guard.err")); text only" >&2
    return 0
  fi
  jq -r '.refused[] | "screenshot skipped for \(.finding_id): \(.reason); the finding stays text only"' "$TMP_ROOT/evidence.json" | sed "s/^/$PROG: /" >&2
  ok="$(jq -ce --arg pr "$pr_url" --arg head "$commit" --arg lang "$language" --slurpfile cls "$TMP_ROOT/classified.json" --slurpfile raw "$TMP_ROOT/findings.raw" \
    --slurpfile reviewed "$TMP_ROOT/review-findings.jsonl" --slurpfile qa "$TMP_ROOT/evidence.json" '
    [.accepted[] | . as $e
      | select([$reviewed[] | select(.finding_id == $e.finding_id)] as $records |
          ($records|length) == 1 and ($records | all(.revision == $head and .status == "new" and .security == false and .splinter_provenance == "not-splinter")))
      | select([$cls[0][] | select(.f.finding_id == $e.finding_id)] as $found |
          ($found|length) == 1 and ($found | all(.class == "listed" and .f.withhold == false and .f.type == $e.finding_type)))
      | select([$raw[0][] | select(.finding_id == $e.finding_id)] | all(.type == $e.finding_type and .do_not_file_publicly != true
          and ((.raised_by // "") | test("splinter|leonardo-security|both") | not) and ((.rule // "") | contains("rules/security/") | not)))
      | select(($qa | length) == 1 and $qa[0].target == $pr and $qa[0].reviewed_head == $head)
      | [$qa[0].approved[] | select(.finding_id == $e.finding_id and .state == $e.state)] as $captures
      | select(($captures|length) == 1)
      | $captures[0] as $capture
      | select($capture.finding_type == $e.finding_type and $capture.file == $e.file
          and $capture.observed == $e.observed and $capture.observed_review == $e.observed_review)
      | . + {step:$capture.step, viewport:$capture.viewport, revision:$capture.revision, regression:$capture.regression,
             caption: ($capture.prefix[$lang] + " – " + $capture.observed_review)}]
      | group_by(.finding_id)
      | map(select(if .[0].regression then (map(.state) | sort) == ["base","head"] else map(.state) == ["head"] end))
      | add // []
      | sort_by(.state == "head")' <<<"$guard_out")" || { echo "$PROG: the capture record is invalid; text only" >&2; return 0; }
  regressions="$(jq -c '[.[] | select(.regression == true) | .finding_id] | unique' <<<"$ok")"
  # The first condition an entry fails is its reason; the guard prints the refusal of a whole capture group above.
  jq -r --argjson ok "$ok" --arg pr "$pr_url" --arg head "$commit" --slurpfile cls "$TMP_ROOT/classified.json" --slurpfile raw "$TMP_ROOT/findings.raw" \
    --slurpfile reviewed "$TMP_ROOT/review-findings.jsonl" --slurpfile qa "$TMP_ROOT/evidence.json" '
    def why($e):
      [$reviewed[] | select(.finding_id == $e.finding_id)] as $records
      | [$cls[0][] | select(.f.finding_id == $e.finding_id)] as $found
      | [$raw[0][] | select(.finding_id == $e.finding_id)] as $source
      | [$qa[0].approved[] | select(.finding_id == $e.finding_id and .state == $e.state)] as $captures
      | if ($records | length) != 1 then "the finding_id is not in the published review record (record ids: \([$reviewed[].finding_id] | join(", "))); a capture carries the r- id that the record gives its finding\(if ($e.finding_id | type == "string" and startswith("f-")) then "; an f- id is made up by the tester and never matches the record" else "" end)"
        elif ($records | all(.revision == $head and .status == "new" and .security == false and .splinter_provenance == "not-splinter") | not) then "the published finding is not a new, non-security finding of the reviewed head"
        elif ($source | any(.type != $e.finding_type)) then "the manifest type \($e.finding_type) differs from the published finding type \($source[0].type)"
        elif ($found | length) != 1 or ($found | all(.class == "listed" and .f.withhold == false) | not) then "the finding is withheld from the public review"
        elif ($source | all(.type == $e.finding_type and .do_not_file_publicly != true and ((.raised_by // "") | test("splinter|leonardo-security|both") | not) and ((.rule // "") | contains("rules/security/") | not)) | not) then "the finding is a security finding or is marked do_not_file_publicly"
        elif $qa[0].target != $pr or $qa[0].reviewed_head != $head then "the independent QA evidence is of another pull request or head"
        elif ($captures | length) != 1 then "the independent QA evidence approves \($captures | length) captures of the \($e.state) state, one is required (a refusal of the guard above names the rule)"
        elif ($captures[0].finding_type != $e.finding_type or $captures[0].file != $e.file) then "the finding_type or file of the manifest differs from the independent capture"
        elif ($captures[0].observed != $e.observed or $captures[0].observed_review != $e.observed_review) then "the state sentence of the manifest differs from the independent capture"
        else "the regression pair is incomplete: an approved base and an approved head capture of the same step are both required" end;
    .accepted[] | select(.finding_id | IN($ok[].finding_id) | not)
    | "screenshot skipped for \(.finding_id) (\(.state)): \(why(.)); the finding stays text only"' <<<"$guard_out" | sed "s/^/$PROG: /" >&2
  printf '[]' >"$TMP_ROOT/shots.new"
  # Dry-render the maximum-size URLs for this set before making any asset write.
  jq -c --arg prefix "https://github.com/${NWO}/blob/0000000000000000000000000000000000000000/pr-${NUMBER}/${commit:0:12}-" \
    'map(. + {url:($prefix + .finding_id + "-" + .state + ".png?raw=true")})' <<<"$ok" >"$TMP_ROOT/shots.json"
  render_passes "$commit"
  if ! jq --arg commit "$commit" --rawfile body "$TMP_ROOT/body.md" "$JQ_REVIEW" "$TMP_ROOT/draft.json" >/dev/null 2>&1; then
    die 1 "the review with its images exceeds the body limit; nothing was uploaded"
  fi
  jq '[.[].caption]' "$TMP_ROOT/shots.json" >"$TMP_ROOT/captions.json"
  check_public_text "$TMP_ROOT/captions.json"
  n="$(jq 'length' <<<"$ok")"
  for ((i = 0; i < n; i++)); do
    entry="$(jq -c ".[$i]" <<<"$ok")"
    fid="$(jq -r '.finding_id' <<<"$entry")"
    state="$(jq -r '.state' <<<"$entry")"
    file="$(jq -r '.file' <<<"$entry")"
    if [[ "$state" == base ]]; then
      local branch
      branch="$(jq -r '.default_branch' <<<"$entry")"
      if [[ "$(gh api --hostname github.com "repos/$NWO" --jq '.default_branch' 2>/dev/null)" != "$branch" ]]; then
        echo "$PROG: screenshot of $fid skipped: default branch changed; text only" >&2
        continue
      fi
    fi
    if [[ "$state" == head && "$(jq -r '.regression' <<<"$entry")" == true ]]; then
      if ! jq -e --arg id "$fid" 'any(.[]; .finding_id == $id and .state == "base")' "$TMP_ROOT/shots.new" >/dev/null; then
        echo "$PROG: screenshot of $fid skipped: default branch capture was not confirmed; text only" >&2
        continue
      fi
    fi
    read_head
    [[ "$HEAD_SHA" == "$commit" ]] || die 4 "the reviewed head moved; confirmed asset URLs, if any, were printed above"
    if ! url="$("${UPLOAD_ASSET[@]}" upload "$pr_url" --head-sha "$commit" --slug "$slug" --finding "$fid" --state "$state" --evidence "$evidence" --qa-sha256 "$approval" "$file" 2>"$TMP_ROOT/upload.err")"; then
      echo "$PROG: screenshot of ${fid} (${state}) not published: $(head -c 300 "$TMP_ROOT/upload.err"); the finding stays text only" >&2
      continue
    fi
    echo "$PROG: confirmed screenshot asset $url" >&2
    if ! "${UPLOAD_ASSET[@]}" verify "$pr_url" "$url" >/dev/null 2>"$TMP_ROOT/upload.err"; then
      echo "$PROG: screenshot of ${fid} (${state}) not published: the URL did not verify: $(head -c 300 "$TMP_ROOT/upload.err"); the finding stays text only" >&2
      continue
    fi
    jq -c --argjson e "$entry" --arg url "$url" '. + [{finding_id: $e.finding_id, caption: $e.caption, url: $url, state: $e.state, step: $e.step, viewport: $e.viewport}]' "$TMP_ROOT/shots.new" >"$TMP_ROOT/shots.tmp"
    mv "$TMP_ROOT/shots.tmp" "$TMP_ROOT/shots.new"
  done
  jq -c --arg prefix "https://github.com/${NWO}/blob/" --arg number "$NUMBER" --argjson regressions "$regressions" '
    map(select((.caption | test("\\A[\\p{L}\\p{N} ().,;:\u0027\"%–-]{1,220}\\z"))
      and (.url | startswith($prefix))
      and (.url[($prefix | length):] | test("^[0-9a-f]{40}/pr-\($number)/[a-z0-9-]+\\.png\\?raw=true$"))))
    | group_by(.finding_id)
    | map(.[0].finding_id as $id | select(($regressions | index($id)) == null or (map(.state) | sort) == ["base","head"]))
    | add // []
    | sort_by(.state == "head")' "$TMP_ROOT/shots.new" >"$TMP_ROOT/shots.json"
}

load_findings() {
  local commit="$1" findings_src="$2" proof_runs="$3" proof_digest="$4"
  if [[ "$findings_src" == "-" ]]; then
    cat >"$TMP_ROOT/findings.raw"
  else
    [[ -r "$findings_src" ]] || die 1 "cannot read the findings file: $findings_src"
    cat "$findings_src" >"$TMP_ROOT/findings.raw"
  fi
  jq --arg head "$commit" "$JQ_DEFS"$'\n'"$JQ_NORMALIZE" "$TMP_ROOT/findings.raw" >"$TMP_ROOT/findings.json" 2>"$TMP_ROOT/normalize.err" \
    || die 1 "invalid findings document: $(sed -E 's/^jq: error \(at [^)]*\): //' "$TMP_ROOT/normalize.err" | head -n 1)"

  # Independent test executor supplies its digest through the run handoff. Snapshot once
  # so classification and rendering cannot consume different results during publication.
  printf '[]' >"$TMP_ROOT/proof-runs.json"
  if jq -e 'any(.[]; .reproducer != null)' "$TMP_ROOT/findings.raw" >/dev/null; then
    [[ -n "$proof_runs" && -f "$proof_runs" && ! -L "$proof_runs" ]] || die 1 "missing private reproducer results for $(jq -r '[.[] | select(.reproducer != null) | .finding_id // .title] | join(", ")' "$TMP_ROOT/findings.raw"); pass --reproducer-runs <file> <sha256> of the executor run, or report the claim under Not verified"
    cat "$proof_runs" >"$TMP_ROOT/proof-runs.json"
    [[ "$(shasum -a 256 <"$TMP_ROOT/proof-runs.json" | cut -d' ' -f1)" == "$proof_digest" ]] || die 1 'reproducer results changed after execution'
    local mismatch
    mismatch="$(jq -r --slurpfile runs "$TMP_ROOT/proof-runs.json" '
      .[] | select(.reproducer != null) | . as $finding
      | [$runs[0][] | select(.finding_id == $finding.finding_id)] as $match
      | "finding \($finding.finding_id // $finding.title): "
        + if ($match | length) != 1 then "the executor results hold \($match | length) runs of this finding, one is required"
          elif $match[0].reproducer != $finding.reproducer then "the executed reproducer differs from the reproducer of the finding"
          elif $match[0].exit_code != 1 then "the run exited with \($match[0].exit_code | tostring), a failing assertion exits with 1"
          elif ($match[0].output | type == "string" and length > 0 and length <= 16000) | not then "the run output is missing or longer than 16000 characters"
          elif ($match[0].output | contains($finding.reproducer.assertion)) | not then "reproducer.assertion is not a verbatim substring of the run output; copy the failing assertion text from the output unchanged"
          else empty end' "$TMP_ROOT/findings.raw")"
    [[ -z "$mismatch" ]] || die 1 "reproducer does not match the observed failing assertion; report the claim under Not verified. ${mismatch//$'\n'/; }"
  fi
}

# Compare both the literal source (including link destinations) and the words Markdown displays.
# Head, language, result status and generic test launchers are shared public vocabulary.
check_public_text() {
  local projection="$1" leaked
  leaked="$(jq -nr --slurpfile text "$projection" --slurpfile raw "$TMP_ROOT/findings.raw" \
    --slurpfile runs "$TMP_ROOT/proof-runs.json" --slurpfile classified "$TMP_ROOT/classified.json" "$JQ_DEFS"$'\n''
    def keys_for_scan: ., scan_key | gsub("^\\s+|\\s+$"; "") | select(length > 0);
    def command_details:
      select(. != null)
      | . as $command
      | [splits("\\s+") | select(length > 0) | sub("^--[^=]+="; "")
         | select(test("^(?:-+|-[a-zA-Z]|--(?:filter|group|verbose|quiet|colors?|no-colors?|stop-on-failure|coverage))$") | not)
         | select(test("^(?:(?:vendor/bin/)?(?:pest|phpunit)|php|artisan|composer|npm|npx|pnpm|yarn|pytest|python[23]?|go|cargo|bundle|rspec|make|test|tests|run|exec|[.]/[.][.][.])$") | not)] as $details
      | if $details == [] then empty else $command, $details[] end;
    ([$classified[0][] | select(.class == "withheld") | .f.finding_id] | unique) as $ids
    | if $ids == [] then "" else
      ([$text[0][] | keys_for_scan] | join("\n")) as $public
      | [$raw[0][] | select(.finding_id | IN($ids[])) | .finding_id as $id
         | [.finding_id, .title, (.reproducer.code // empty), (.reproducer.assertion // empty),
            (.reproducer.command | command_details), ($runs[0][] | select(.finding_id == $id) | .reproducer.command as $cmd
              | .output | split("\n")[] | select(. != $cmd or ([$cmd | command_details] | length > 0)))]
         | map(keys_for_scan) | unique
         | select(any(.[]; . as $needle | $public | test($needle | re_quote; "i"))) | $id]
      | unique | join(",") end')" || die 1 "could not check withheld findings in public text"
  [[ -z "$leaked" ]] || die 1 "the public text names the withheld finding(s) ${leaked}; nothing was published"
}

cmd_check_mirror() {
  [[ $# == 3 || ($# == 6 && "$4" == --reproducer-runs && "$6" =~ ^[0-9a-f]{64}$) ]] || { usage; exit 1; }
  [[ "$1" =~ ^[0-9a-f]{40}$ && -f "$3" && -s "$3" ]] || die 1 "expected the reviewed head and a non-empty mirror"
  load_findings "$1" "$2" "${5:-}" "${6:-}"
  jq --argjson private false "$JQ_CLASSIFY" "$TMP_ROOT/findings.json" >"$TMP_ROOT/classified.json"
  jq -Rs '[.]' "$3" >"$TMP_ROOT/projections.json"
  check_public_text "$TMP_ROOT/projections.json"
}

# The findings checks of `post`, run before the publisher is dispatched: no network call, no write.
cmd_check_findings() {
  [[ $# == 2 || ($# == 5 && "$3" == --reproducer-runs && "$5" =~ ^[0-9a-f]{64}$) ]] || { usage; exit 1; }
  [[ "$1" =~ ^[0-9a-f]{40}$ ]] || die 1 "expected the reviewed head as a full SHA"
  load_findings "$1" "$2" "${4:-}" "${5:-}"
  echo "findings ready: $(jq 'length' "$TMP_ROOT/findings.json") finding(s) carry evidence and every behavioral claim an executed reproducer on $1"
}

# This is the primary destination. Exit 20 means the artifact service refused access.
publish_review_artifact() {
  local revision="$1" evidence="$2" approval="$3"
  jq -n --arg repo "$NWO" --arg pr "$NUMBER" --arg sha "$revision" --slurpfile round "$TMP_ROOT/round.json" --arg test_re "$TEST_RE" \
    --slurpfile draft "$TMP_ROOT/draft.json" --slurpfile payload "$TMP_ROOT/payload.json" --slurpfile walk "$TMP_ROOT/walk.json" \
    --slurpfile scenarios "$TMP_ROOT/scenarios.visible.json" --slurpfile files "$TMP_ROOT/files.json" \
    --slurpfile shots "$TMP_ROOT/shots.json" --slurpfile classes "$TMP_ROOT/classified.json" '
    {findings:$draft[0].finding_headers,shots:$shots[0],repo:$repo, pr:$pr, sha:$sha, roundId:$round[0].roundId,version:$round[0].version,historyHash:$round[0].historyHash,body:$payload[0].body,
     withheld:($classes[0] | any(.class == "withheld")), scenarios:$scenarios[0],
     areas:[$walk[0].areas[] | {layer, files:.paths}],
     changes:[$files[0][] | {filename,status,additions,deletions,test:(.filename | ascii_downcase | test($test_re))}]}
    ' >"$TMP_ROOT/artifact.json" || return 1
  "$TEAM" review-artifact -- "$HERE/.." "$TMP_ROOT/artifact.json" "$evidence" "$approval"
}

cmd_post() {
  local artifact_evidence="" artifact_approval="" round_context="" publication=legacy
  local proof_runs="" proof_digest=""
  local commit="" findings_src="" meta_file="" walk_file="" scenario_plan="" scenario_report="" decision_state="" shots_manifest="" shots_slug="" shots_approval="" shots_language="en" arg
  while [[ $# -gt 0 ]]; do
    arg="$1"
    case "$arg" in
      --commit-id)
        [[ $# -ge 2 ]] || die 1 "--commit-id needs a value"
        commit="$2"
        shift 2
        ;;
      --meta-file)
        [[ $# -ge 2 ]] || die 1 "--meta-file needs a value"
        meta_file="$2"
        shift 2
        ;;
      --reproducer-runs)
        [[ $# -ge 3 && "$3" =~ ^[0-9a-f]{64}$ ]] || die 1 "--reproducer-runs needs the private run file and the executor's SHA-256"
        proof_runs="$2"
        proof_digest="$3"
        shift 3
        ;;
      --decision-state)
        [[ $# -ge 2 ]] || die 1 "--decision-state needs a value"
        decision_state="$2"
        shift 2
        ;;
      --walkthrough-file)
        [[ $# -ge 2 ]] || die 1 "--walkthrough-file needs a value"
        walk_file="$2"
        shift 2
        ;;
      --round-context)
        [[ $# -ge 2 && -z "$round_context" ]] || die 1 "--round-context needs a snapshot"
        round_context="$2"
        shift 2
        ;;
      --artifact-evidence)
        [[ $# -ge 3 && -z "$artifact_evidence" ]] || die 1 "--artifact-evidence needs one file and digest"
        artifact_evidence="$2"
        artifact_approval="$3"
        shift 3
        ;;
      --scenario-plan)
        [[ $# -ge 2 && -z "$scenario_plan" ]] || die 1 "--scenario-plan needs one value"
        scenario_plan="$2"
        shift 2
        ;;
      --scenario-report)
        [[ $# -ge 2 && -z "$scenario_report" ]] || die 1 "--scenario-report needs one value"
        scenario_report="$2"
        shift 2
        ;;
      --screenshots)
        [[ $# -ge 2 ]] || die 1 "--screenshots needs a value"
        shots_manifest="$2"
        shift 2
        ;;
      --qa-sha256)
        [[ $# -ge 2 && -z "$shots_approval" ]] || die 1 "--qa-sha256 needs a single value"
        shots_approval="$2"
        shift 2
        ;;
      --slug)
        [[ $# -ge 2 ]] || die 1 "--slug needs a value"
        shots_slug="$2"
        shift 2
        ;;
      --language)
        [[ $# -ge 2 && "$2" =~ ^(cs|en)$ ]] || die 1 "--language needs cs or en"
        shots_language="$2"
        shift 2
        ;;
      *)
        [[ -z "$findings_src" ]] || die 1 "unexpected argument: $arg"
        findings_src="$arg"
        shift
        ;;
    esac
  done
  [[ -n "$commit" && -n "$findings_src" && -n "$meta_file" && -n "$walk_file" ]] || { usage; exit 1; }
  [[ -z "$scenario_plan" && -z "$scenario_report" ]] ||
    [[ -n "$scenario_plan" && -n "$scenario_report" ]] || die 1 "--scenario-plan and --scenario-report are required together"
  [[ -z "$shots_manifest" && -z "$shots_slug" && -z "$shots_approval" ]] ||
    [[ -n "$shots_manifest" && -n "$shots_slug" && "$shots_approval" =~ ^[0-9a-f]{64}$ ]] ||
    die 1 "--screenshots requires --slug and an independently authorized --qa-sha256"
  [[ "$commit" =~ ^[0-9a-f]{40}$ ]] || die 1 "--commit-id must be a full lowercase 40-digit SHA"
  [[ -r "$meta_file" && -s "$meta_file" ]] || die 1 "cannot read the review record: $meta_file"
  cat "$meta_file" >"$TMP_ROOT/meta.md"
  "$ENGINE" check-header --file "$TMP_ROOT/meta.md" >"$TMP_ROOT/meta-check.json" 2>/dev/null \
    || die 1 "the review record was refused by ai-review-engine check-header, nothing was published: $(jq -r '.problems // [] | join("; ")' "$TMP_ROOT/meta-check.json" 2>/dev/null | head -c 300)"
  # The merge gate reads a record as focused when the strict header view rejects a line of its header block. A full review
  # that a rendering slip made look focused counts as absent at the merge, so only the canonical focused-scope record
  # (a focused tooling merge run) may carry what the strict view rejects, and every other record is refused here.
  local scope
  scope="$("$ENGINE" header-lines focused <"$TMP_ROOT/meta.md")" || die 1 "cannot verify the review scope"
  case "$scope" in
    $'focused-marker=no\nfocused-marker-canonical=no'|$'focused-marker=yes\nfocused-marker-canonical=yes') ;;
    *) die 1 "the review record reads as a focused record (focused-marker=yes) but is not the canonical focused-scope record, nothing was published" ;;
  esac
  if grep -Eq '^[[:space:]]*(```|~~~)[[:space:]]*suggestion' "$TMP_ROOT/meta.md"; then
    die 1 "the review record holds a suggestion block: a review carries no code, nothing was published"
  fi
  if ! awk '
    /^## / { inside = ($0 ~ /^## Interactive testing[[:space:]]*$/); header = 0; next }
    inside && /^\|/ {
      if (!header) { header = 1; next }
      n = split($0, cell, "|")
      verdict = cell[4]
      gsub(/^[[:space:]]+|[[:space:]]+$/, "", verdict)
      if (verdict ~ /^:?-+:?$/) next
      if (verdict == "Blocked") exit 1
    }
  ' "$TMP_ROOT/meta.md"; then
    die 1 "the review record has an interactive testing scenario that is Blocked; run the required follow-up before publishing, or retain a concrete local limitation as Not verified; nothing was published"
  fi
  if [[ -n "$scenario_plan" ]]; then
    "$ENGINE" scenarios verify --head="$commit" -- "$scenario_plan" "$scenario_report" >"$TMP_ROOT/scenarios.checked" 2>"$TMP_ROOT/scenarios.err" \
      || die 1 "the accepted scenario pair needs follow-up or is invalid: $(tr '\n' ';' <"$TMP_ROOT/scenarios.err" | head -c 300); nothing was published"
    "$ENGINE" scenarios rendered -- "$scenario_report" "$TMP_ROOT/meta.md" >"$TMP_ROOT/scenarios.rendered" 2>"$TMP_ROOT/scenarios-rendered.err" \
      || die 1 "the review record does not match the accepted scenario report: $(tr '\n' ';' <"$TMP_ROOT/scenarios-rendered.err" | head -c 300); nothing was published"
    jq -ce '[.scenarios[] | {scenario, verdict, observation: (if .verdict == "Not verified" then .observation + " Local limitation: " + .exception.reason + ". Unavailable prerequisite: " + .exception.unavailable_prerequisite + "." else .observation end), local_reason: (if .verdict == "Not verified" then .exception.reason else null end)}]' "$scenario_report" >"$TMP_ROOT/scenarios.visible.json" \
      || die 1 "the accepted scenario report cannot be rendered, nothing was published"
  fi
  [[ -s "$TMP_ROOT/scenarios.visible.json" ]] || printf '[]' >"$TMP_ROOT/scenarios.visible.json"
  jq -n -c --rawfile meta "$TMP_ROOT/meta.md" "$JQ_DEFS"$'\n'"$JQ_RISK" >"$TMP_ROOT/risk.json" 2>"$TMP_ROOT/risk.err" \
    || die 1 "the Merge Risk block could not be read from the review record, nothing was published: $(sed -E 's/^jq: error \(at [^)]*\): //' "$TMP_ROOT/risk.err" | head -n 1)"
  [[ -r "$walk_file" && -s "$walk_file" ]] || die 1 "cannot read the walkthrough file: $walk_file"

  load_findings "$commit" "$findings_src" "$proof_runs" "$proof_digest"

  ACTOR="$("$HOME/.local/bin/ai-team" github actor github.com)" || exit 3
  read_head
  if [[ "$HEAD_SHA" != "$commit" ]]; then
    echo "$PROG: the commit id ${commit} is not the current head ${HEAD_SHA} of ${NWO}#${NUMBER}; nothing was published" >&2
    exit 4
  fi

  if [[ "${AI_OLYMPUS_PR_ARTIFACTS:-1}" != 0 ]]; then
    [[ -s "$round_context" ]] || die 1 "prepare --round-context before reviewing this PR"
    jq -ce --arg repo "$NWO" --arg pr "$NUMBER" --arg sha "$commit" '
      select(.repo==$repo and .pr==$pr and .sha==$sha and (.mode=="artifact" or .mode=="legacy"))
      | {mode,version,roundId,historyHash}' "$round_context" >"$TMP_ROOT/round.json" ||
      die 1 "review context does not match this pull request and revision"
    publication="$(jq -r '.mode' "$TMP_ROOT/round.json")"
  fi

  local private_value="" private=false
  private_value="$(gh repo view "https://github.com/$NWO" --json isPrivate --jq .isPrivate 2>/dev/null || true)"
  if [[ "$private_value" == "true" ]]; then
    private=true
  fi

  gh api --hostname github.com "repos/${NWO}/pulls/${NUMBER}/files" --paginate >"$TMP_ROOT/files.raw" 2>"$TMP_ROOT/files.err" \
    || die 3 "changed file lookup failed on ${NWO}#${NUMBER}, nothing was published: $(cat "$TMP_ROOT/files.err")"
  jq -s 'add // []' "$TMP_ROOT/files.raw" >"$TMP_ROOT/files.json" 2>/dev/null \
    || die 3 "changed file lookup on ${NWO}#${NUMBER} returned no file list, nothing was published"
  gh api --hostname github.com "repos/${NWO}/git/trees/${commit}?recursive=1" >"$TMP_ROOT/tree.json" 2>"$TMP_ROOT/tree.err" \
    || die 3 "repository tree lookup failed on ${NWO}@${commit}, nothing was published: $(cat "$TMP_ROOT/tree.err")"
  jq -r -s '(.[0].tree // [])[].path, (.[1][] | .filename, (.previous_filename // empty))' "$TMP_ROOT/tree.json" "$TMP_ROOT/files.json" >"$TMP_ROOT/repo-paths.txt" 2>/dev/null \
    || die 3 "repository tree lookup on ${NWO}@${commit} returned no path list, nothing was published"
  jq -r '.[] | (.patch // "") | split("\n")[] | select(test("^[+-]")) | .[1:]' "$TMP_ROOT/files.json" >"$TMP_ROOT/diff-text.txt" 2>/dev/null \
    || die 3 "changed file lookup on ${NWO}#${NUMBER} returned no patch text, nothing was published"
  # A walkthrough with `since` covers the changes since the previous published review: its areas are checked against
  # the files the compare of that commit and the head changes, never against the whole pull request. A compare file that
  # is no file of the pull request (a merge of the default branch brought it in) stays out of the scope.
  cp "$TMP_ROOT/files.json" "$TMP_ROOT/scope.json"
  local since="" compare_status=""
  since="$(jq -r 'if type == "object" then .since // empty | strings else empty end' "$walk_file" 2>/dev/null || true)"
  if [[ -n "$since" ]]; then
    [[ "$since" =~ ^[0-9a-f]{40}$ ]] || die 1 "the walkthrough was refused, nothing was published: walkthrough since must be a full 40-character commit SHA when set"
    gh api --hostname github.com "repos/${NWO}/compare/${since}...${commit}" >"$TMP_ROOT/compare.json" 2>"$TMP_ROOT/compare.err" \
      || die 3 "compare lookup of ${since}...${commit} failed on ${NWO}, nothing was published: $(cat "$TMP_ROOT/compare.err")"
    compare_status="$(jq -r '.status // empty' "$TMP_ROOT/compare.json" 2>/dev/null || true)"
    [[ "$compare_status" == "ahead" ]] \
      || die 1 "the walkthrough was refused, nothing was published: since ${since} is not an earlier commit of the head ${commit} (compare status: ${compare_status:-none}); leave since out and describe the whole pull request"
    jq --slurpfile pr "$TMP_ROOT/files.json" '($pr[0] | map(.filename, (.previous_filename // empty))) as $names
      | [(.files // [])[] | select((.filename | IN($names[])) or (.previous_filename | IN($names[])))]' "$TMP_ROOT/compare.json" >"$TMP_ROOT/scope.json" 2>/dev/null \
      || die 3 "compare lookup of ${since}...${commit} on ${NWO} returned no file list, nothing was published"
  fi
  jq --arg test_re "$TEST_RE" --slurpfile files "$TMP_ROOT/scope.json" "$JQ_DEFS"$'\n'"$JQ_WALK" "$walk_file" >"$TMP_ROOT/walk.json" 2>"$TMP_ROOT/walk.err" \
    || die 1 "the walkthrough was refused, nothing was published: $(sed -E 's/^jq: error \(at [^)]*\): //' "$TMP_ROOT/walk.err" | head -n 1)"

  # Validate task references before the tracker receives a request. One task may own several points.
  if jq -e '.assignment_deferred != null' "$walk_file" >/dev/null; then
    local source_task related_task
    local -a related_tasks=()
    source_task="$(jq -r '.assignment_deferred.source' "$walk_file")"
    if [[ "$source_task" == https://* && "$source_task" != "https://github.com/$NWO/issues/"* ]]; then
      die 1 'the assignment-deferred source belongs to another repository'
    fi
    while IFS= read -r related_task; do
      related_tasks+=("$related_task")
    done < <(jq -r '.assignment_deferred.tasks | unique[]' "$walk_file")
    "$HOME/.local/bin/ai-team" file-deferred-moderate "$SKILL_ROOT/process-code-review/SKILL.md" -- --verify-related \
      "https://github.com/$NWO/pull/$NUMBER" "$commit" "$source_task" "${related_tasks[@]}" >/dev/null ||
      die 1 'the deferred task relation could not be verified; nothing was published'
  fi

  jq --argjson private "$private" "$JQ_CLASSIFY" "$TMP_ROOT/findings.json" >"$TMP_ROOT/classified.json"

  jq --slurpfile classes "$TMP_ROOT/classified.json" '
    ([$classes[0][] | select(.class == "listed") | .f.finding_id]) as $listed
    | map(select(.finding_id | IN($listed[])))' "$TMP_ROOT/findings.raw" >"$TMP_ROOT/public-findings.json"
  # The unwrapped Markdown is the canonical machine record. The optional typed
  # presentation packet must describe exactly the same finding on the current head.
  if grep -Eiq '^[[:space:]]*-[[:space:]]+\*\*(Filed disposition|Security assessment|S[123] (result|evidence( JSON)?)):\*\*' "$TMP_ROOT/meta.md" ||
     jq -e 'any(.[]; .security_assessment != null or .disposition != null or .s1 != null or .s2 != null or .s3 != null)' "$TMP_ROOT/public-findings.json" >/dev/null; then
    "$HOME/.local/bin/ai-review-engine" extract-findings --round --repo "$NWO" --pr "$NUMBER" --input "$TMP_ROOT/meta.md" >"$TMP_ROOT/typed.jsonl" ||
      die 1 'the canonical finding record could not be extracted'
    "$HOME/.local/bin/ai-review-engine" validate-records -- "$TMP_ROOT/typed.jsonl" >/dev/null ||
      die 1 'the canonical finding record failed schema validation'
    jq -e --slurpfile records "$TMP_ROOT/typed.jsonl" --arg head "$commit" '
      def fields: {finding_id,splinter_provenance,security_assessment,s1,s2,s3,disposition};
      . as $packets |
      all($records[] | select(.disposition != null); . as $r | any($packets[]; .finding_id == $r.finding_id and fields == ($r | fields)))
      and all(.[] | select(.security_assessment != null or .disposition != null or .s1 != null or .s2 != null or .s3 != null);
        . as $packet | (if .severity == "Critical" then "critical" else (.level // "Medium" | ascii_downcase) end) as $severity
        | [$records[] | select(.finding_id == $packet.finding_id)] as $found
        | ($found | length) == 1 and $found[0].revision == $head and $found[0].severity == $severity
          and ($packet | fields) == ($found[0] | fields))
    ' "$TMP_ROOT/public-findings.json" >/dev/null || die 1 'the published and canonical assessment or filing differ'
  fi

  if jq -e 'any(.[]; .disposition != null)' "$TMP_ROOT/public-findings.json" >/dev/null; then
    [[ -n "$decision_state" ]] || die 1 'a filed finding requires the verified private decision state'
  fi

  # The decision rows in the hidden record must agree with what this publisher displays.
  if [[ -n "$decision_state" ]] || jq -e '((.tracked_security_gaps // []) | length > 0) or any((.known_points // [])[]; .fix != null)' "$walk_file" >/dev/null; then
    local actual_decisions expected_decisions
    [[ -n "$decision_state" ]] || die 1 'verified external fixes and tracked security gaps require the private review state'
    actual_decisions="$("$ENGINE" known-record rows "$TMP_ROOT/meta.md" | LC_ALL=C sort)" || die 1 'invalid review decision rows'
    expected_decisions="$(jq -r '((.known_points // [])[] | [(if .security then "owned-security" else "linked" end), .issue] | @tsv),
      ((.tracked_security_gaps // [])[] | ["tracked-old:" + .severity, .fix] | @tsv)' "$walk_file" | LC_ALL=C sort)" \
      || die 1 'invalid walkthrough decision rows'
    [[ "$actual_decisions" == "$expected_decisions" ]] || die 1 'the displayed review decisions differ from the hidden record'
    "$ENGINE" review-state known --skills "$SKILL_ROOT" --state "$decision_state" --verify \
      --pr "https://github.com/$NWO/pull/$NUMBER" --head "$commit" --record "$TMP_ROOT/meta.md" >"$TMP_ROOT/verified-decisions.json" \
      || die 1 'the review decisions could not be verified against the current pulled head'
    jq -e --slurpfile verified "$TMP_ROOT/verified-decisions.json" '
      ([ (.known_points // [])[] | select(.fix != null) ] | sort_by(.issue, .fix))
      == (($verified[0].verified_known_fixes // []) | sort_by(.issue, .fix))
    ' "$walk_file" >/dev/null || die 1 'the displayed external fix differs from the verified review decision'
    jq -ne --slurpfile packets "$TMP_ROOT/public-findings.json" --slurpfile classes "$TMP_ROOT/classified.json" --slurpfile verified "$TMP_ROOT/verified-decisions.json" '
      ([$classes[0][] | select(.class == "withheld") | .f.finding_id]) as $withheld
      | ([$packets[0][] | .disposition | select(. != null)] | unique | sort_by(.finding_id))
      == (($verified[0].verified_dispositions // []) | map(select(.finding_id | IN($withheld[]) | not)) | sort_by(.finding_id))
    ' >/dev/null || die 1 'the filed finding differs from the verified tracker decision'
  fi

  # Scan the unwrapped record and decoded public fields, including fields omitted by rendering.
  jq -n --rawfile meta "$TMP_ROOT/meta.md" --slurpfile walk "$walk_file" --slurpfile listed "$TMP_ROOT/public-findings.json" \
    --slurpfile scenarios "$TMP_ROOT/scenarios.visible.json" '
    [$meta, ($walk[0] | .. | strings), ($scenarios[0][] | .[] | strings),
     ($listed[0][] | (.reproducer.code // empty), (del(.reproducer) | .. | strings))]' >"$TMP_ROOT/projections.json"
  check_public_text "$TMP_ROOT/projections.json"

  "$ENGINE" review-meta wrap <"$TMP_ROOT/meta.md" >"$TMP_ROOT/meta.wrapped"
  printf '[]' >"$TMP_ROOT/shots.json"
  render_passes "$commit"
  jq --arg commit "$commit" --rawfile body "$TMP_ROOT/body.md" "$JQ_REVIEW" "$TMP_ROOT/draft.json" >"$TMP_ROOT/payload.json" 2>"$TMP_ROOT/payload.err" \
    || die 1 "the rendered review was refused, nothing was published: $(sed -E 's/^jq: error \(at [^)]*\): //' "$TMP_ROOT/payload.err" | head -n 1)"
  if [[ "$(jq '.code_omitted' "$TMP_ROOT/draft.json")" -gt 0 ]]; then
    echo "$PROG: the suggested code of $(jq '.code_omitted' "$TMP_ROOT/draft.json") finding(s) was left out to keep the review body within 65536 characters" >&2
  fi

  if [[ -n "$shots_manifest" ]]; then
    # Every refusal of the post happened above. The upload happens only now, after a fresh head check, and the body is
    # rendered again with the images, so a refused post and a moved head upload nothing.
    read_head
    if [[ "$HEAD_SHA" != "$commit" ]]; then
      echo "$PROG: the head of ${NWO}#${NUMBER} moved to ${HEAD_SHA} before the screenshots were uploaded; nothing was published" >&2
      exit 4
    fi
    publish_screenshots "$shots_manifest" "$shots_slug" "$commit" "$shots_approval" "$shots_language"
    if [[ "$(jq 'length' "$TMP_ROOT/shots.json")" -gt 0 ]]; then
      render_passes "$commit"
      jq --arg commit "$commit" --rawfile body "$TMP_ROOT/body.md" "$JQ_REVIEW" "$TMP_ROOT/draft.json" >"$TMP_ROOT/payload.json" 2>"$TMP_ROOT/payload.err" \
        || die 1 "the rendered review was refused, nothing was published: $(sed -E 's/^jq: error \(at [^)]*\): //' "$TMP_ROOT/payload.err" | head -n 1)"
    fi
  fi

  local listed
  listed="$(jq '.listed' "$TMP_ROOT/draft.json")"

  read_head
  if [[ "$HEAD_SHA" != "$commit" ]]; then
    echo "$PROG: the head of ${NWO}#${NUMBER} moved to ${HEAD_SHA} while the review was prepared; no review was submitted. Confirmed asset URLs, if any, were printed above" >&2
    exit 4
  fi
  local review_url="" review_id="" write_rc=0 response=""
  if [[ "$publication" == artifact ]]; then
    review_url="$(publish_review_artifact "$commit" "$artifact_evidence" "$artifact_approval")" || write_rc=$?
    if [[ "$write_rc" == 20 ]]; then
      publication=legacy
      write_rc=0
      read_head
      [[ "$HEAD_SHA" == "$commit" ]] || exit 4
    elif [[ "$write_rc" != 0 || ! "$review_url" =~ /artifacts/[1-9][0-9]*$ ]]; then
      "$AUDIT_TRAIL" audit-trail record --target "review artifact on ${NWO}#${NUMBER}" --status 1 || true
      die 3 "artifact not confirmed; reconcile the round before retrying"
    else
      review_id="${review_url##*/}"
      "$AUDIT_TRAIL" audit-trail record --target "$review_url" --status 0 --detail "created review artifact for $commit" || true
    fi
  fi
  if [[ "$publication" == legacy ]]; then
    response="$(gh api --hostname github.com "repos/${NWO}/pulls/${NUMBER}/reviews" -X POST --input - <"$TMP_ROOT/payload.json" 2>"$TMP_ROOT/post.err")" || write_rc=$?
    review_url="$(printf '%s' "$response" | jq -r '.html_url // empty' 2>/dev/null || true)"
    if [[ -z "$review_url" ]]; then
      [[ "$write_rc" -ne 0 ]] || write_rc=1
      "$AUDIT_TRAIL" audit-trail record --target "pull request review on ${NWO}#${NUMBER}" --status "$write_rc" || true
      die 3 "review creation on ${NWO}#${NUMBER} was not confirmed; reconcile existing reviews before retrying: $(printf '%s' "$response" | jq -r '.message // empty' 2>/dev/null || true) $(head -c 300 "$TMP_ROOT/post.err")"
    fi
    review_id="$(printf '%s' "$response" | jq -r '.id // empty')"
    "$AUDIT_TRAIL" audit-trail record --target "$review_url" --status 0 --detail "created review with ${listed} listed findings and no inline comment" || true
    if jq -e 'length > 0' "$TMP_ROOT/shots.json" >/dev/null; then
      if ! [[ "$review_id" =~ ^[1-9][0-9]*$ ]] ||
         ! gh api --hostname github.com "repos/${NWO}/pulls/${NUMBER}/reviews/${review_id}" >"$TMP_ROOT/readback.json" ||
         ! jq -e --slurpfile sent "$TMP_ROOT/payload.json" --arg id "$review_id" \
           '(.id | tostring) == $id and .commit_id == $sent[0].commit_id and .body == $sent[0].body' "$TMP_ROOT/readback.json" >/dev/null; then
        die 3 "review ${review_url} was created but its screenshot placement could not be confirmed. Inspect the existing review before retrying."
      fi
    fi
  fi
  echo "action=created id=${review_id} listed=${listed}" >&2

  jq --arg url "$review_url" --arg id "$review_id" --arg destination "$publication" '
    def pick($c): [.[] | select(.class == $c) | .f | {finding_id, path, line}];
    {
      destination: $destination, review_url: $url,
      review_id: $id,
      listed: pick("listed"),
      withheld: [.[] | select(.class == "withheld") | .f | {finding_id}]
    }' "$TMP_ROOT/classified.json"
}

cmd_resolve() {
  local fixed="" arg
  while [[ $# -gt 0 ]]; do
    arg="$1"
    case "$arg" in
      --fixed)
        [[ $# -ge 2 ]] || die 1 "--fixed needs a value"
        fixed="$2"
        shift 2
        ;;
      *) die 1 "unexpected argument: $arg" ;;
    esac
  done
  [[ -n "$fixed" ]] || { usage; exit 1; }
  printf '%s' "$fixed" | grep -E >/dev/null '^[rf]-[0-9a-f]{16}(,[rf]-[0-9a-f]{16})*$' || die 1 "--fixed must be a comma-separated list of finding ids"

  ACTOR="$("$HOME/.local/bin/ai-team" github actor github.com)" || exit 3
  fetch_threads "$TMP_ROOT/threads.json"

  jq -n --arg ids "$fixed" '$ids | split(",")' >"$TMP_ROOT/fixed.json"
  jq --slurpfile fixed "$TMP_ROOT/fixed.json" --arg actor "$ACTOR" "$JQ_AGENT"'
    [.[]
      | select(.isResolved | not)
      | select(.comments.nodes[0] | agent_comment($actor))
      | (.comments.nodes[0].body // "") as $body
      | ($body | capture("<!-- cr-inline:finding=(?<id>[rf]-[0-9a-f]{16}) -->")? // null) as $m
      | select($m != null and ($fixed[0] | index($m.id)) != null)
      | {finding_id: $m.id, thread_id: .id,
         reply: ((.comments.pageInfo.hasNextPage // false) or any(.comments.nodes[]; agent_comment($actor) | not))}]' \
    "$TMP_ROOT/threads.json" >"$TMP_ROOT/matched.json"
  jq '[.[] | select(.reply | not) | {finding_id, thread_id}]' "$TMP_ROOT/matched.json" >"$TMP_ROOT/targets.json"
  jq '[.[] | select(.reply) | {finding_id, thread_id}]' "$TMP_ROOT/matched.json" >"$TMP_ROOT/replies.json"

  local count i thread_id finding_id rc failed=0
  count="$(jq 'length' "$TMP_ROOT/targets.json")"
  : >"$TMP_ROOT/resolved.ids"
  i=0
  while [[ "$i" -lt "$count" ]]; do
    thread_id="$(jq -r ".[$i].thread_id" "$TMP_ROOT/targets.json")"
    finding_id="$(jq -r ".[$i].finding_id" "$TMP_ROOT/targets.json")"
    rc=0
    gh api --hostname github.com graphql -f query="$RESOLVE_MUTATION" -f threadId="$thread_id" >"$TMP_ROOT/resolve.out" 2>"$TMP_ROOT/resolve.err" || rc=$?
    if [[ "$rc" -eq 0 ]] && jq -e '.data.resolveReviewThread.thread.isResolved == true' "$TMP_ROOT/resolve.out" >/dev/null 2>&1; then
      "$AUDIT_TRAIL" audit-trail record --target "resolve review thread ${finding_id} on ${NWO}#${NUMBER}" --status 0 || true
      printf '%s\n' "$i" >>"$TMP_ROOT/resolved.ids"
    else
      [[ "$rc" -ne 0 ]] || rc=1
      "$AUDIT_TRAIL" audit-trail record --target "resolve review thread ${finding_id} on ${NWO}#${NUMBER}" --status "$rc" || true
      echo "$PROG: resolving the thread of ${finding_id} failed on ${NWO}#${NUMBER}: $(head -c 300 "$TMP_ROOT/resolve.err")" >&2
      failed=$((failed + 1))
    fi
    i=$((i + 1))
  done

  jq -n --slurpfile targets "$TMP_ROOT/targets.json" --slurpfile replies "$TMP_ROOT/replies.json" --slurpfile fixed "$TMP_ROOT/fixed.json" \
    --rawfile closed "$TMP_ROOT/resolved.ids" '
    ($closed | split("\n") | map(select(. != "") | tonumber)) as $idx
    | [$idx[] as $i | $targets[0][$i]] as $resolved
    | {resolved: $resolved,
       has_reply: $replies[0],
       not_open: [$fixed[0][] | select(. as $id | ([$targets[0][], $replies[0][] | .finding_id] | index($id)) == null)]}'
  if [[ "$failed" -gt 0 ]]; then
    exit 3
  fi
}

# --- self-test ------------------------------------------------------------------------------------------

# The independent parts of the self-test, in the order they run. ai-team self-tests --parts owns the contract:
# `--self-test <part>` runs one part, `--self-test` runs them all, and `--self-test-parts` lists them.
SELF_TEST_PARTS=(posting failures screenshots)

# The helpers that self_test defines are called by the part functions below, which run in its scope.
# shellcheck disable=SC2329
self_test() {
  local script tmp bin failures=0 checks=0 only="${1:-}"
  local selected part
  selected="$("$HOME/.local/bin/ai-team" self-tests --parts "${0##*/}" "$only" "${SELF_TEST_PARTS[@]}")" || return 2
  script="$HERE/$(basename "${BASH_SOURCE[0]}")"
  tmp="$(mktemp -d)"
  TMP_ROOT="$tmp"
  bin="$tmp/bin"
  mkdir -p "$bin"

  local sha="aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa" other="bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb"
  local GH_MARKER_TEXT
  GH_MARKER_TEXT="ai-olympus review screenshots: this branch holds images of code review findings and belongs to no pull request."
  printf '%s' "$sha" >"$tmp/head"

  cat >"$bin/gh" <<'STUB'
#!/usr/bin/env bash
# Stand-in for gh: every answer comes from a fixture file, every write is recorded.
# The jq programs, the GraphQL documents, and the check expressions are single-quoted on purpose.
# shellcheck disable=SC2016
set -euo pipefail
if [[ "${1:-}" == api ]]; then
  [[ "${2:-} ${3:-}" == "--hostname github.com" ]] || exit 98
  set -- "$1" "${@:4}"
fi
case "$*" in
  "pr view 7 --repo o/r --json "*)
    printf '{"url":"https://github.com/o/r/pull/7","number":7,"headRefOid":"%s","title":"Review %s","body":"https://example.atlassian.net/browse/%s","closingIssuesReferences":[{"url":"https://github.com/o/r/issues/3","number":3}]}' \
      "$GH_ASSIGNMENT_HEAD" "${GH_ASSIGNMENT_KEY:-DEMO-3}" "${GH_ASSIGNMENT_KEY:-DEMO-3}" ;;
  "issue view 8 --repo o/r --json "*) echo '{"number":8,"url":"https://github.com/o/r/issues/8","title":"Duplicate lookup","state":"OPEN","body":"Track the second lookup."}' ;;
  "api user --jq .login") printf '%s\n' "$GH_ACTOR" ;;
  "repo view "*)
    if [[ "${GH_VISIBILITY_FAILS:-0}" == "1" ]]; then echo 'gh: Not Found' >&2; exit 1; fi
    printf '%s\n' "$GH_PRIVATE"
    ;;
  "api graphql "*'source:issue('*)
    if [[ -f "$GH_DEFER_LINK" ]]; then parent='{"id":"SOURCE"}'; else parent=null; fi
    printf '{"data":{"repository":{"source":{"id":"SOURCE","parent":null},"task":{"id":"TASK","parent":%s}}}}\n' "$parent"
    ;;
  "api graphql "*addSubIssue*)
    printf 'write\n' >>"$GH_DEFER_WRITES"
    if [[ "${GH_DEFER_IGNORE:-0}" == 0 ]]; then touch "$GH_DEFER_LINK"; fi
    echo '{"data":{}}'
    ;;
  "api graphql "*resolveReviewThread*)
    printf '%s\n' "$*" >>"$GH_RESOLVES"
    if [[ "${GH_RESOLVE_FAILS:-0}" == "1" ]]; then echo 'gh: boom' >&2; exit 1; fi
    echo '{"data":{"resolveReviewThread":{"thread":{"isResolved":true}}}}'
    ;;
  "api graphql "*"node(id"*) cat "$GH_NODE_PAGE" ;;
  "api graphql "*)
    printf 'x\n' >>"${GH_GRAPHQL_CALLS:-/dev/null}"
    if [[ "$*" == *"cursor="* ]]; then cat "$GH_THREADS_2"; else cat "$GH_THREADS_1"; fi
    ;;
  "api repos/o/r/pulls/7/files"*) cat "$GH_FILES" ;;
  "api repos/o/r --jq .default_branch") echo master ;;
  "api repos/o/r/commits/master") echo '{"sha":"1111111111111111111111111111111111111111"}' ;;
  "api repos/o/r") echo '{"permissions":{"push":true},"default_branch":"master"}' ;;
  "api repos/o/r/git/ref/heads/cr-assets") printf '{"object":{"sha":"%040d"}}\n' 5 ;;
  "api repos/o/r/contents/.ai-olympus-cr-assets?ref=cr-assets") printf '{"type":"file","content":"%s\\n"}\n' "$(printf '%s' "$GH_MARKER" | base64 | tr -d '\n')" ;;
  "api repos/o/r/contents/pr-7/"*"?ref=cr-assets") echo '{"message":"Not Found"}'; echo 'gh: Not Found (HTTP 404)' >&2; exit 1 ;;
  "api repos/o/r/contents/pr-7/"*"?ref="*) printf '{"type":"file","sha":"%s"}\n' "$GH_EXPECTED_BLOB" ;;
  "api -X PUT repos/o/r/contents/pr-7/"*)
    printf 'x\n' >>"$GH_SHOT_PUTS"
    if [[ "${GH_SHOT_FORBIDDEN:-0}" == 1 || ("${GH_BASE_FORBIDDEN:-0}" == 1 && "$*" == *-base.png*) ]]; then
      echo '{"message":"Repository rule violations found"}'
      echo 'gh: Repository rule violations found (HTTP 403)' >&2
      exit 1
    fi
    printf '{"commit":{"sha":"%040d"},"content":{"path":"pr-7/x"}}\n' 99 ;;
  "api repos/o/r/compare/"*"...cr-assets") echo '{"status":"identical"}' ;;
  "api repos/o/r/compare/"*)
    if [[ "${GH_COMPARE_FAILS:-0}" == "1" ]]; then echo 'gh: Not Found' >&2; exit 1; fi
    cat "$GH_COMPARE"
    ;;
  "api repos/o/r/git/trees/"*)
    if [[ "${GH_TREE_FAILS:-0}" == "1" ]]; then echo 'gh: Not Found' >&2; exit 1; fi
    cat "$GH_TREE"
    ;;
  "api repos/o/r/pulls/7/artifacts?"*) echo '[]' ;;
  "api repos/o/r/pulls/7/artifacts/Code-review-"*)
    if [[ "${GH_ARTIFACT_DENIED:-0}" == 1 ]]; then echo 'gh: Forbidden (HTTP 403)' >&2; exit 1; fi
    if [[ "${GH_ARTIFACT_TIMEOUT:-0}" == 1 ]]; then exit 1; fi
    jq --arg name "${2##*/}" '. + {name:$name,number:17}' >"$GH_REVIEW.artifact"
    echo '{"number":17}' ;;
  "api repos/o/r/pulls/7/artifacts/17")
    jq '{artifact:.,versions:[{version:1}],has_next_page:false}' "$GH_REVIEW.artifact" ;;
  "api repos/o/r/pulls/7/reviews/99")
    if [[ "${GH_READBACK_CHANGED:-0}" == 1 ]]; then jq '. + {id:99, body:"changed"}' "$GH_REVIEW"; else jq '. + {id:99}' "$GH_REVIEW"; fi ;;
  "api repos/o/r/pulls/7/reviews"*)
    cat >"$GH_REVIEW"
    printf 'x\n' >>"$GH_REVIEW_CALLS"
    if [[ "${GH_POST_FAILS:-0}" == "1" ]]; then echo '{"message":"Unprocessable Entity"}'; exit 1; fi
    echo '{"id":99,"html_url":"https://github.com/o/r/pull/7#pullrequestreview-99"}'
    ;;
  "api repos/o/r/pulls/7 --jq .head.sha") cat "$GH_HEAD" ;;
  "api repos/o/r/pulls/7") printf '{"head":{"sha":"%s"}}\n' "$(cat "$GH_HEAD")" ;;
  *) echo "gh stub: unexpected call: $*" >&2; exit 1 ;;
esac
STUB
  chmod +x "$bin/gh"

  # One file: new lines 10-12 are added (RIGHT 10-12), old line 11 is context in the second hunk, old line 30 is removed.
  cat >"$tmp/files.json" <<'JSON'
[{"filename":"src/A.php","patch":"@@ -9,2 +9,5 @@ class A\n ctx9\n+add10\n+add11\n+add12\n ctx13\n@@ -29,3 +32,2 @@\n ctx32\n-gone30\n ctx33\n\\ No newline at end of file"}]
JSON
  printf '[]' >"$tmp/pages.empty"
  printf '{"tree":[{"path":"src","type":"tree"},{"path":"src/A.php","type":"blob"}],"truncated":false}' >"$tmp/tree.json"
  printf '{"tree":[{"path":"src/A.php","type":"blob"},{"path":"commands/_shared/code-review-github/post-inline-review.sh","type":"blob"}],"truncated":false}' >"$tmp/tree.package"
  printf '{"data":{"repository":{"pullRequest":{"reviewThreads":{"pageInfo":{"hasNextPage":false,"endCursor":null},"nodes":[]}}}}}' >"$tmp/threads.empty"
  cp "$tmp/threads.empty" "$tmp/threads.1"
  cp "$tmp/threads.empty" "$tmp/threads.2"

  local id1="r-1111111111111111" id2="r-2222222222222222" id3="r-3333333333333333" id4="r-4444444444444444"
  local id5="r-5555555555555555" id6="r-6666666666666666" id7="r-7777777777777777"
  local out rc

  # The hidden record of the round: a header block ai-review-engine check-header accepts, and values that hold `-->`, `--!>`,
  # `&lt;`, and `<!--`, which the wrap must neutralise and the unwrap must give back byte for byte.
  cat >"$tmp/meta.md" <<'MD'
# Code Review

**Status:** needs-fix
**Counts:** Critical 1 · Moderate 1
**Merge verdict:** no — assignment met: yes · open Critical: 1 · one open Critical finding
**Security assessment:** untrusted data: none · public exposure: none · regression test: not required · automatic rule: not applicable
**Merge risk:** medium — The change adds a sign-in path over workspace membership. · impact: STANDARD (production-code-changed) · up to aaaaaaa
**Reviewed revision:** aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa
**Last updated:** 2026-11-15T10:00:00Z
**Not verified:** a value with --> and --!> and &lt; and <!-- inside

## Findings

### 🔴 Critical 1. Unescaped output

- **Location:** `src/A.php:11`
- **Faulty Example:** The value of the request reaches the page without escaping.
MD
  printf '**Status:** clean\n' >"$tmp/meta-bad.md"
  grep -v '^\*\*Merge risk:' "$tmp/meta.md" >"$tmp/meta-norisk.md"
  awk '/^\*\*Last updated:\*\*/ { print "**Review independence:** not independent — helper agents are forbidden for this project" } { print }' "$tmp/meta.md" >"$tmp/meta-self-review.md"
  awk '/^\*\*Last updated:\*\*/ { print "**Review independence:** independent" } { print }' "$tmp/meta.md" >"$tmp/meta-self-review-forged.md"
  { cat "$tmp/meta.md"; printf '\n- **Suggested fix:**\n  ```suggestion\n  echo e($v);\n  ```\n'; } >"$tmp/meta-suggestion.md"
  awk '/^\*\*Last updated:\*\*/ { print "History exposure: not run — the repository is private." } { print }' "$tmp/meta.md" >"$tmp/meta-history-in-header.md"
  { cat "$tmp/meta.md"; printf '\n## Functional Review\n\nHistory exposure: not run — the repository is private.\n\nAll stated assignment requirements are satisfied.\n'; } >"$tmp/meta-history-in-body.md"
  awk '/^\*\*Last updated:\*\*/ { print "**Focused scope:** dependency/configuration/security" } { print }' "$tmp/meta.md" >"$tmp/meta-focused.md"
  awk '/^\*\*Last updated:\*\*/ { print "**Focused scope:** everything" } { print }' "$tmp/meta.md" >"$tmp/meta-focused-other.md"
  local walk_head=$'\n## Interactive testing\n\n| Scenario | Viewport | Verdict | Observation |\n|---|---|---|---|\n'
  { cat "$tmp/meta.md"; printf '%s' "$walk_head"; printf '| Open the page | desktop | Blocked | No browser was available. |\n| Open the page | mobile | Blocked | No browser was available. |\n'; } >"$tmp/meta-walk-blocked.md"
  { cat "$tmp/meta.md"; printf '%s' "$walk_head"; printf '| Open the page | desktop | Met | The page opens. |\n| Save the form | desktop | Met | The form saves. |\n'; } >"$tmp/meta-walk-ran.md"
  { cat "$tmp/meta.md"; printf '%s' "$walk_head"; printf '| Open the page | desktop | Failed | The page shows an error. |\n| Save the form | desktop | Met | The form saves. |\n'; } >"$tmp/meta-walk-failed.md"
  { cat "$tmp/meta.md"; printf '%s' "$walk_head"; printf '| Open the page | desktop | Met | The page opens. |\n| Save the form | desktop | Blocked | No test account. |\n'; } >"$tmp/meta-walk-met-blocked.md"
  { cat "$tmp/meta.md"; printf '%s' "$walk_head"; printf '| Open the page | desktop | Failed | The page shows an error. |\n| Save the form | desktop | Blocked | No test account. |\n'; } >"$tmp/meta-walk-failed-blocked.md"
  { cat "$tmp/meta.md"; printf '%s' "$walk_head"; printf '| Open the page | desktop | Passed | The page opens. |\n| Save the form | desktop | Passed | The form saves. |\n'; } >"$tmp/meta-walk-passed.md"
  { cat "$tmp/meta.md"; printf '%s' "$walk_head"; printf '| Open the page | desktop | Passed | The page opens. |\n| Save the form | desktop | Blocked | No test account. |\n'; } >"$tmp/meta-walk-passed-blocked.md"
  jq -n --arg head "$sha" '{head: $head, round: "round-1", scenarios: [
    {id: "open-page", scenario: "Open the page", channel: "browser", input: "page link", verdict: "Passed", observation: "The page opens.", exception: null},
    {id: "save-form", scenario: "Save the form", channel: "browser", input: "save button", verdict: "Passed", observation: "The form saves.", exception: null}
  ]}' >"$tmp/scenario-report.json"
  jq '{head, round, scenarios: [.scenarios[] | {id, scenario, channel, input}]}' "$tmp/scenario-report.json" >"$tmp/scenario-plan.json"
  jq '(.scenarios[1].verdict) = "Not verified" | (.scenarios[1].observation) = "The form remains visibly unverified." | (.scenarios[1].exception) = {scope: "local", reason: "The local provider callback cannot start.", unavailable_prerequisite: "provider callback service", evidence: "curl -sS http://localhost:9300/health exited 7: connection refused"}' "$tmp/scenario-report.json" >"$tmp/scenario-report-exception.json"
  sed 's/| Save the form | desktop | Passed | The form saves. |/| Save the form | desktop | Not verified | The form remains visibly unverified. Local limitation: The local provider callback cannot start.. Unavailable prerequisite: provider callback service. |/' "$tmp/meta-walk-passed.md" >"$tmp/meta-walk-exception.md"

  # The data of the Walkthrough block: one area over the one file of the pull request, and a diagram.
  local diagram='sequenceDiagram\n  participant Owner\n  participant Colleague\n  Owner->>Colleague: Send invitation'
  printf '{"tldr":"Workspace owners can now invite a colleague by e-mail. The colleague joins the workspace through a one-time link.","title":"Workspace invitations","description":"The change lets a workspace owner invite a colleague by e-mail.","areas":[{"layer":"Controllers","files":["src/A.php"],"summary":"Send and accept an invitation."}],"effort":{"level":3,"minutes":25},"change_type":"Feature","diagram":"%s","test_routes":[{"method":"GET","path":"/invitations/{token}","try":"Open the link and set a password."},{"method":"POST","path":"/workspace/invitations","try":"Send an invitation from the settings."}]}' "$diagram" >"$tmp/walk.json"
  printf '{"tldr":"A small fix.","description":"The change lets a workspace owner invite a colleague by e-mail.","areas":[{"layer":"Controllers","files":["src/A.php"],"summary":"Send and accept an invitation."}],"effort":{"level":1,"minutes":5},"change_type":"Bug fix"}' >"$tmp/walk-nodiagram.json"

  # run_post <findings json> [env assignments...]: runs `post` against the stub, sets $out, $rc.
  run_post() {
    local findings="$1"
    shift
    # Every current packet classifies its claim and names its evidence. The older layout fixtures
    # exercise structural findings unless they explicitly supply a behavioural case or evidence.
    if [[ "${POST_RAW_FINDINGS:-0}" != 1 ]] && jq -e 'type == "array" and all(.[]; type == "object")' <<<"$findings" >/dev/null 2>&1; then
      findings="$(jq -c 'map(if has("behavioral") then . else .behavioral = (.type == "bug") end
        | if has("evidence") or .type == "question" then . else .evidence = "rule-violation — the fixture line breaks the rule." end)' <<<"$findings")"
    fi
    : >"$tmp/review.calls"
    : >"$tmp/graphql.calls"
    : >"$tmp/ledger.audit"
    : >"$tmp/shot.puts"
    rm -f "$tmp/review.json" "$tmp/review.json.artifact"
    local -a extra=()
    if [[ -n "${POST_SHOTS:-}" ]]; then
      local proof_digest
      proof_digest="${POST_QA_SHA:-$(shasum -a 256 <"$(dirname -- "$POST_SHOTS")/demo.screenshot-evidence.json" | cut -d' ' -f1)}"
      extra=(--screenshots "$POST_SHOTS" --slug demo --qa-sha256 "$proof_digest" --language "${POST_LANG:-en}")
    fi
    if [[ -n "${POST_RUNS:-}" ]]; then extra+=(--reproducer-runs "$POST_RUNS" "$(shasum -a 256 <"$POST_RUNS" | cut -d' ' -f1)"); fi
    if [[ -n "${POST_CONTEXT:-}" ]]; then extra+=(--round-context "$POST_CONTEXT"); fi
    if [[ -n "${POST_STATE:-}" ]]; then extra+=(--decision-state "$POST_STATE"); fi
    if [[ -n "${POST_SCENARIO_PLAN:-}" || -n "${POST_SCENARIO_REPORT:-}" ]]; then
      extra+=(--scenario-plan "${POST_SCENARIO_PLAN:-}" --scenario-report "${POST_SCENARIO_REPORT:-}")
    fi
    set +e
    out="$(cd "${POST_CWD:-$PWD}" && env AI_OLYMPUS_PR_ARTIFACTS=0 "$@" PATH="$bin:$PATH" GH_MARKER="$GH_MARKER_TEXT" GH_SHOT_PUTS="$tmp/shot.puts" GH_ACTOR=bot GH_PRIVATE="${GH_PRIVATE_VALUE:-true}" GH_FILES="${GH_FILES_FILE:-$tmp/files.json}" GH_COMPARE="${GH_COMPARE_FILE:-$tmp/compare.ahead}" GH_TREE="${GH_TREE_FILE:-$tmp/tree.json}" \
      GH_THREADS_1="$tmp/threads.1" GH_THREADS_2="$tmp/threads.2" GH_HEAD="$tmp/head" GH_REVIEW="$tmp/review.json" \
      GH_REVIEW_CALLS="$tmp/review.calls" GH_GRAPHQL_CALLS="$tmp/graphql.calls" GH_RESOLVES="$tmp/resolves" GH_NODE_PAGE="$tmp/node.page" AUDIT_TRAIL_FILE="$tmp/ledger.audit" AUDIT_TRAIL_ROLE=leonardo \
      bash "$script" post https://github.com/o/r/pull/7 --commit-id "${COMMIT_ID:-$sha}" --meta-file "${META_FILE:-$tmp/meta.md}" --walkthrough-file "${WALK_FILE:-$tmp/walk.json}" "${extra[@]+"${extra[@]}"}" - <<<"$findings" 2>"$tmp/stderr")"
    rc=$?
    set -e
  }

  check() {
    local label="$1" cond="$2"
    checks=$((checks + 1))
    if [[ "$cond" != "yes" ]]; then
      echo "self-test FAIL: $label" >&2
      failures=$((failures + 1))
    fi
  }
  yes_if() { if "$@" >/dev/null 2>&1; then echo yes; else echo no; fi; }
  local bt='```'
  review_has() { jq -e --arg bt "$bt" "$1" "$tmp/review.json" >/dev/null 2>&1; }
  out_has() { printf '%s' "$out" | jq -e "$1" >/dev/null 2>&1; }
  record_of() { jq -j '.body' "$tmp/review.json" | "$ENGINE" review-meta review; }
  # The visible part of the review body: everything above the hidden record.
  visible_of() { jq -j '.body | split("\n\n<!-- cr-review-meta\n")[0]' "$tmp/review.json"; }

  local f_in f_out f_mod
  f_in="{\"finding_id\":\"$id1\",\"severity\":\"Critical\",\"title\":\"Unescaped output\",\"path\":\"src/A.php\",\"line\":11,\"problem\":\"The value reaches the page unescaped.\",\"impact\":\"An attacker runs a script in the page.\",\"fix\":\"Escape the value before it is printed.\",\"rule\":\"@rules/security/backend.md#xss\",\"provenance\":\"regression — introduced in this revision\",\"evidence\":\"logic-trace — line 11\",\"expected_behavior\":\"The value is escaped.\",\"test_hint\":\"Feature test.\",\"raised_by\":\"splinter\",\"answered\":\"https://github.com/o/r/pull/7#issuecomment-1\"}"
  f_out="{\"finding_id\":\"$id2\",\"severity\":\"Moderate\",\"title\":\"Duplicate query\",\"path\":\"src/A.php\",\"line\":100,\"problem\":\"Outside the diff.\",\"impact\":\"Two queries per page.\",\"fix\":\"Reuse the existing query.\"}"
  f_mod="{\"finding_id\":\"$id6\",\"severity\":\"Moderate\",\"title\":\"Query in a loop\",\"path\":\"src/A.php\",\"line\":10,\"problem\":\"One query per row.\",\"impact\":\"The page slows down with the row count.\",\"fix\":\"Load the rows with one query.\",\"author\":\"@octocat\",\"level\":\"High\"}"
  local entry_in='🔴 **(bug):** Unescaped output · <code>src/A.php&#58;11</code>
The value reaches the page unescaped.
**How to fix:** Escape the value before it is printed.
**Fix in this PR:** The fix is quick and no follow-up task is proposed.'


  while IFS= read -r part <&9; do "self_test_${part//-/_}"; done 9<<<"$selected"

  if [[ "$failures" -gt 0 ]]; then
    echo "self-test: $failures of $checks checks failed" >&2
    exit 1
  fi
  echo "self-test: $checks checks passed"
}

# The posting checks: an entry, the layout, the verdicts, the known points, visibility, and the walkthrough markup.
# Reads the helpers and counters of self_test, which calls it.
self_test_posting() {
  # 1. a finding on a changed line is an Actionable comments entry of one review that carries no inline comment, and
  typed_origin_roundtrip() {
    local origin="$1" typed_id f_typed typed_disposition evidence_text
    evidence_text=$'S1 line\n### Fenced claim\n```text\nliteral\n```'
    sed '/^## Findings/,$d' "$tmp/meta.md" | sed -e 's/Critical 1 · Moderate 1/Critical 0 · Moderate 1/' -e 's/open Critical: 1 · one open Critical finding/open Critical: 0 · one Moderate finding/' >"$tmp/typed-meta.md"
    {
      cat <<'MD'
## Findings

### 🟠 Moderate 1. Copied step

- **Location:** `src/A.php:10`
- **Rule:** `@rules/php/core-standards.md#structure`
- **Impact:** The same lookup runs twice.
- **Evidence:** logic-trace — the step is copied.
- **Faulty Example:** Two identical lookups.
- **Expected behavior:** One lookup.
- **Test hint:** Count the lookups.
- **Suggested fix:** Reuse the existing value.
- **Security assessment:** not-met
- **S1 result:** not-met
- **S2 result:** not-met
- **S2 evidence:** No protected resource is read.
- **S3 result:** not-met
- **S3 evidence:** No external input reaches the lookup.
MD
      printf -- '- **Raised by:** %s\n' "$origin"
      printf -- '- **S1 evidence JSON:** %s\n' "$(jq -cn --arg e "$evidence_text" '$e')"
    } >>"$tmp/typed-meta.md"
    typed_id="$("$HOME/.local/bin/ai-review-engine" extract-findings --round --repo o/r --pr 7 --input "$tmp/typed-meta.md" | jq -ers 'select(length == 1) | .[0].finding_id')"
    typed_disposition="$(jq -cn --arg id "$typed_id" --arg revision "$sha" '{kind:"follow-up",finding_id:$id,source_revision:$revision,url:"https://github.com/o/r/issues/8",reason:"The filed issue tracks the second lookup."}')"
    printf -- '- **Filed disposition:** %s\n\n## Deferred to sub-issues\n\n- Copied step — https://github.com/o/r/issues/8\n' "$typed_disposition" >>"$tmp/typed-meta.md"
    f_typed="$(jq -cn --arg origin "$origin" --arg id "$typed_id" --arg e "$evidence_text" --argjson filed "$typed_disposition" '
      {finding_id:$id,severity:"Moderate",title:"Copied step",path:"src/A.php",line:10,problem:"Two lookups.",impact:"The lookup repeats.",fix:"Reuse the value.",evidence:"logic-trace — the step is copied.",
       raised_by:$origin,splinter_provenance:$origin,security_assessment:"not-met",s1:{result:"not-met",evidence:$e},
       s2:{result:"not-met",evidence:"No protected resource is read."},s3:{result:"not-met",evidence:"No external input reaches the lookup."},disposition:$filed}')"
    local typed_repo="$tmp/typed-repo-$origin" typed_state='.claude/run/typed.json'
    mkdir -p "$typed_repo/.claude/run"
    git -C "$typed_repo" init -q
    printf '%s\n' '{"name":"o/r","extra":{"ai-olympus":{"review":{"max-iterations":1}}}}' >"$typed_repo/composer.json"
    git -C "$typed_repo" add composer.json
    git -C "$typed_repo" -c user.email=fixture@example.invalid -c user.name=fixture commit -qm manifest
    git -C "$typed_repo" update-ref refs/remotes/origin/main HEAD
    git -C "$typed_repo" symbolic-ref refs/remotes/origin/HEAD refs/remotes/origin/main
    (
      cd "$typed_repo"
      local -a typed_command=(env "PATH=$bin:$PATH" GH_PRIVATE=true "$ENGINE" review-state)
      "${typed_command[@]}" init --state "$typed_state" --repo o/r --pr 7 >/dev/null
      sed '/^- \*\*Filed disposition:/,$d' "$tmp/typed-meta.md" >"$tmp/before-filing.md"
      "${typed_command[@]}" record --skills "$SKILL_ROOT" --state "$typed_state" --input "$tmp/before-filing.md" >/dev/null
      "${typed_command[@]}" defer --state "$typed_state" --finding "$typed_id" --url https://github.com/o/r/issues/8 --reason 'The filed issue tracks the second lookup.' >/dev/null
      "${typed_command[@]}" known --skills "$SKILL_ROOT" --state "$typed_state" --verify --pr https://github.com/o/r/pull/7 --head "$sha" >"$tmp/typed-verified.json"
    )
    POST_CWD="$typed_repo" POST_STATE="$typed_state" META_FILE="$tmp/typed-meta.md" run_post "[$f_typed]"
    [[ "$rc" == 0 ]]
    record_of >"$tmp/typed-captured.md"
    visible_of >"$tmp/typed-visible.md"
    grep -Fq '**(bug):** Copied step' "$tmp/typed-visible.md"
    if grep -Fq '**(security):** Copied step' "$tmp/typed-visible.md"; then return 1; fi
    if grep -Eq '^### Fenced claim|^```text' "$tmp/typed-visible.md"; then return 1; fi
    "$HOME/.local/bin/ai-review-engine" extract-findings --round --repo o/r --pr 7 --input "$tmp/typed-captured.md" >"$tmp/typed-records.jsonl"
    "$HOME/.local/bin/ai-review-engine" validate-records -- "$tmp/typed-records.jsonl" >/dev/null
    jq -es --argjson expected "$f_typed" --arg rev "$sha" '
      def fields: {finding_id,splinter_provenance,security_assessment,s1,s2,s3,disposition};
      length == 1 and (.[0] | .schema == 2 and .severity == "medium" and .security == false and .revision == $rev and fields == ($expected | fields))
    ' "$tmp/typed-records.jsonl" >/dev/null
    jq -n --arg rev "$sha" --slurpfile verified "$tmp/typed-verified.json" --slurpfile findings "$tmp/typed-records.jsonl" '
      {summary:"security: owned by leonardo",head_sha:$rev,delivered_sha:$rev,findings:$findings,verified_dispositions:$verified[0].verified_dispositions}' >"$tmp/delivery.json"
    if [[ "$origin" == leonardo-security ]]; then
      jq '.summary = "0 Critical · 1 Moderate" | del(.delivered_sha)' "$tmp/delivery.json" >"$tmp/inline-delivery.json"
      mv "$tmp/inline-delivery.json" "$tmp/delivery.json"
    fi
    "$HOME/.local/bin/ai-review-engine" security-delivery <"$tmp/delivery.json"
    for alteration in '.findings[0].disposition.reason = "changed"' '.verified_dispositions = []' '.findings[0].severity = "critical"' '.findings[0].s2.result = "unknown"' '.findings[0].s3.result = "met"'; do
      jq "$alteration" "$tmp/delivery.json" >"$tmp/delivery-refused.json"
      if "$HOME/.local/bin/ai-review-engine" security-delivery <"$tmp/delivery-refused.json"; then return 1; else [[ $? == 3 ]]; fi
    done
    POST_CWD="$typed_repo" POST_STATE="$typed_state" META_FILE="$tmp/typed-meta.md" run_post "[$(jq '.type = "security"' <<<"$f_typed")]"
    [[ "$rc" == 1 && ! -s "$tmp/review.calls" ]]
    grep -q 'the security label requires a confirmed' "$tmp/stderr"
    POST_CWD="$typed_repo" POST_STATE="$typed_state" META_FILE="$tmp/typed-meta.md" run_post "[$(jq '.s1.evidence = "changed"' <<<"$f_typed")]"
    [[ "$rc" == 1 && ! -s "$tmp/review.calls" ]]
    GH_PRIVATE_VALUE=false run_post "[$(jq '.do_not_file_publicly = true' <<<"$f_typed")]"
    [[ "$rc" == 0 ]]
    jq -e --arg id "$typed_id" '.body | (contains($id) or contains("Copied step") or contains("Fenced claim")) | not' "$tmp/review.json" >/dev/null
    if [[ "$origin" == splinter ]]; then
      for alteration in 'del(.findings)' '.findings = null' '.findings = []'; do
        jq "$alteration" "$tmp/delivery.json" >"$tmp/delivery-empty.json"
        "$HOME/.local/bin/ai-review-engine" security-delivery <"$tmp/delivery-empty.json"
        jq '.delivered_sha = "bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb"' "$tmp/delivery-empty.json" >"$tmp/delivery-refused.json"
        if "$HOME/.local/bin/ai-review-engine" security-delivery <"$tmp/delivery-refused.json"; then return 1; else [[ $? == 3 ]]; fi
      done
    fi
  }
  typed_origin_roundtrip splinter
  typed_origin_roundtrip leonardo-security
  # the body holds the hidden record
  run_post "[$f_in]"
  check 'post exits 0' "$([[ $rc -eq 0 ]] && echo yes || echo no)"
  check 'one review request' "$([[ "$(wc -l <"$tmp/review.calls" | tr -d ' ')" == "1" ]] && echo yes || echo no)"
  check 'event is COMMENT' "$(yes_if review_has '.event == "COMMENT"')"
  check 'commit_id is the reviewed head' "$(yes_if review_has ".commit_id == \"$sha\"")"
  check 'the review request carries no inline comment: it has no comments key' "$(yes_if review_has 'has("comments") | not')"
  check 'post reads no review thread' "$([[ ! -s "$tmp/graphql.calls" ]] && echo yes || echo no)"
  check 'a finding on a changed line is an entry of the Actionable comments block, byte for byte' \
    "$(yes_if jq -e --arg want "$entry_in" '.body | contains("<strong>Actionable comments (1)</strong>") and contains($want)' "$tmp/review.json")"
  check 'the entry renders no Rule, Provenance, Raised by, Level, Evidence, Expected behavior, Test hint, Impact, Suggested fix, or suggestion block' \
    "$(visible_of | grep -E >/dev/null '\*\*(Rule|Provenance|Raised by|Level|Evidence|Expected behavior|Test hint|Impact|Suggested fix|Answered|Author):|suggestion' && echo no || echo yes)"
  check 'the review body holds no cr-inline marker' "$(yes_if review_has '[.body | match("<!--\\s*cr-inline:"; "g")] | length == 0')"
  check 'the review body holds one hidden record, one fingerprint marker, and the cr-comment actor marker' \
    "$(yes_if review_has '([.body | match("(?m)^<!-- cr-review-meta$"; "g")] | length == 1) and (.body | test("(?m)^<!-- cr-comment:lines=[0-9a-f,]* -->\n<!-- cr-comment:actor=bot -->$"))')"
  check 'the hidden record comes back byte for byte, --> and --!> and &lt; and <!-- included' \
    "$([[ "$(record_of)" == "$(cat "$tmp/meta.md")"$'\n\n<!-- cr-comment:lines='*$'\n<!-- cr-comment:actor=bot -->' ]] && echo yes || echo no)"
  check 'the hidden block holds no raw --> of the record' "$(yes_if review_has '[.body | match("-->"; "g")] | length == 3')"
  check 'output lists the finding' "$(yes_if out_has ".listed[0].finding_id == \"$id1\" and (.listed | length) == 1 and .review_url != null")"
  check 'the review is one external-write audit line' "$([[ "$(grep -c '|external-write|https://github.com/o/r/pull/7#pullrequestreview-99|' "$tmp/ledger.audit")" == "1" ]] && echo yes || echo no)"

  local original_visible
  original_visible="$(visible_of)"
  jq -n --arg sha "$sha" '{repo:"o/r",pr:"7",sha:$sha,mode:"artifact",version:1,
    roundId:"12345678-1234-1234-1234-123456789012",historyHash:"4f53cda18c2baa0c0354bb5f9a3ecbe5ed12ab4d8e11ba873c2f11161202b945"}' >"$tmp/context.json"
  POST_CONTEXT="$tmp/context.json" run_post "[$f_in]" AI_OLYMPUS_PR_ARTIFACTS=1
  check 'artifact only, with the public review and no conversation write' \
    "$([[ "$rc" == 0 && ! -s "$tmp/review.calls" ]] && yes_if jq -e --arg visible "$original_visible" --arg sha "$sha" ' .commit_oid == $sha and (.body | contains($visible) and contains("<summary><strong>🗺️ Change map</strong>") and (contains("<!-- cr-") | not))' "$tmp/review.json.artifact" || echo no)"
  POST_CONTEXT="$tmp/context.json" run_post "[$f_in]" AI_OLYMPUS_PR_ARTIFACTS=1 GH_ARTIFACT_DENIED=1
  check 'confirmed artifact denial uses one legacy review' "$([[ "$rc" == 0 && "$(wc -l <"$tmp/review.calls" | tr -d ' ')" == 1 ]] && echo yes || echo no)"
  POST_CONTEXT="$tmp/context.json" run_post "[$f_in]" AI_OLYMPUS_PR_ARTIFACTS=1 GH_ARTIFACT_TIMEOUT=1
  check 'ambiguous write never duplicates a report in conversation' "$([[ "$rc" == 3 && ! -s "$tmp/review.calls" ]] && echo yes || echo no)"

  # 2. a stale commit id is refused and nothing is posted
  COMMIT_ID="$other" run_post "[$f_in]"
  check 'a stale commit id exits 4' "$([[ $rc -eq 4 ]] && echo yes || echo no)"
  check 'a stale commit id posts nothing' "$([[ ! -s "$tmp/review.calls" ]] && echo yes || echo no)"

  # 3. the visible body is the approved layout, byte for byte: the findings count, Merge Risk, Walkthrough, and the
  # Actionable comments of every published finding, Critical first, on a changed line or not.
  local want_visible
  want_visible="Before the merge, three points to fix remain. @octocat please fix the three points marked "'“Fix in this PR”'". 👍

Workspace owners can now invite a colleague by e-mail. The colleague joins the workspace through a one-time link.

<details>
<summary><strong>Merge Risk:</strong> <strong>🟡 Medium</strong> · up to <code>aaaaaaa</code></summary>
<dl>
<dd>
<br>

The change adds a sign-in path over workspace membership.

</dd>
</dl>
</details>

<details>
<summary><strong>Walkthrough</strong></summary>
<dl>
<dd>
<br>

The change lets a workspace owner invite a colleague by e-mail.

**Changes: Workspace invitations**

|Layer / File(s)|Summary|
|:---|:---|
|**Controllers** <br> <code>src/A.php</code>|Send and accept an invitation.|

**Estimated code review effort:** 3 (Moderate) | ~25 minutes
**Change:** Feature

### Sequence Diagram(s)

${bt}mermaid
sequenceDiagram
  participant Owner
  participant Colleague
  Owner->>Colleague: Send invitation
${bt}

</dd>
</dl>
</details>

<details>
<summary><strong>Where to test</strong></summary>
<dl>
<dd>
<br>

| Method and path | What to try |
| :--- | :--- |
| <code>GET /invitations/{token}</code> | Open the link and set a password. |
| <code>POST /workspace/invitations</code> | Send an invitation from the settings. |

</dd>
</dl>
</details>

<details>
<summary><strong>Actionable comments (3)</strong></summary>
<dl>
<dd>
<br>

🔴 **(bug):** Unescaped output · <code>src/A.php&#58;11</code>
The value reaches the page unescaped.
**How to fix:** Escape the value before it is printed.
**Fix in this PR:** The fix is quick and no follow-up task is proposed.

🟡 **(bug):** Query in a loop · <code>src/A.php&#58;10</code>
One query per row.
**How to fix:** Load the rows with one query.
**Fix in this PR:** @octocat please fix this in this PR, the fix is quick and no follow-up task is proposed.

🟡 **(bug):** Duplicate query · <code>src/A.php&#58;100</code>
Outside the diff.
**How to fix:** Reuse the existing query.
**Fix in this PR:** The fix is quick and no follow-up task is proposed.

</dd>
</dl>
</details>"
  run_post "[$f_mod,$f_in,$f_out]"
  check 'the visible body is the approved layout, byte for byte' "$([[ $rc -eq 0 ]] && [[ "$(visible_of)" == "$want_visible" ]] && echo yes || echo no)"
  check 'the summary paragraph opens the review body, with no label and no findings count line' "$(yes_if review_has '(.body | startswith("Before the merge, three points to fix remain. @octocat please fix the three points marked “Fix in this PR”. 👍\n\nWorkspace owners can now invite")) and (.body | contains("Actionable comments posted") | not)')"
  check 'the visible order is the summary, Merge Risk, Walkthrough, Where to test, Actionable comments' \
    "$(yes_if review_has '.body | (index("Workspace owners can now") < index("Merge Risk:</strong>")) and (index("Merge Risk:</strong>") < index("<strong>Walkthrough</strong>")) and (index("<strong>Walkthrough</strong>") < index("<strong>Where to test</strong>")) and (index("<strong>Where to test</strong>") < index("<strong>Actionable comments"))')"
  check 'the Where to test block lists the method and the path of each route with one line to try' \
    "$(yes_if review_has '.body | contains("| Method and path | What to try |\n| :--- | :--- |\n| <code>GET /invitations/{token}</code> | Open the link and set a password. |\n| <code>POST /workspace/invitations</code> | Send an invitation from the settings. |\n")')"
  check 'the visible body shows no CI line, pre-merge checks, recent review info, button, or share link' \
    "$(yes_if review_has '.body | split("\n\n<!-- cr-review-meta\n")[0] | test("(?i)CI\\*\\*|pre-merge|recent review|explain change|share|re-?run|\\*\\*TL;DR") | not')"
  check 'the only fenced block of the visible body is the sequence diagram' \
    "$(yes_if review_has '.body | split("\n\n<!-- cr-review-meta\n")[0] | ([match("```|~~~"; "g")] | length == 2) and contains("```mermaid\nsequenceDiagram")')"
  check 'the Actionable comments hold no fenced block and no suggestion block' \
    "$(yes_if review_has '.body | split("\n\n<!-- cr-review-meta\n")[0] | split("<strong>Actionable comments")[1] | (test("```|~~~|suggestion") | not)')"
  check 'every actionable comment has a How to fix sentence and a decision line' "$(yes_if review_has '.body | ([match("\\*\\*How to fix:\\*\\* [^\n]+"; "g")] | length == 3) and ([match("\\*\\*Fix in this PR:\\*\\* [^\n]+"; "g")] | length == 3)')"
  check 'output lists every finding, on a changed line or not' "$(yes_if out_has "[.listed[].finding_id] == [\"$id6\", \"$id1\", \"$id2\"]")"
  check 'a review with three findings carries no inline comment' "$(yes_if review_has 'has("comments") | not')"
  check 'the review stderr names the listed count and no inline count' "$(grep -q 'listed=3$' "$tmp/stderr" && ! grep -q 'comments=' "$tmp/stderr" && echo yes || echo no)"

  # 4. a round with no finding, or with no anchored finding, still posts exactly one review
  run_post '[]'
  check 'a round with no finding posts one review with no inline comment' "$([[ $rc -eq 0 && "$(wc -l <"$tmp/review.calls" | tr -d ' ')" == "1" ]] && yes_if review_has '(has("comments") | not) and (.body | contains("\n\n<!-- cr-review-meta\n"))' || echo no)"
  check 'a round with no finding shows the summary, Merge Risk, and Walkthrough, and no Actionable comments block' \
    "$(yes_if review_has '.body | startswith("Nothing is left to fix before the merge. 👍\n\nWorkspace owners") and contains("<summary><strong>Merge Risk:</strong>") and contains("<strong>Walkthrough</strong>") and (contains("Actionable comments") | not)')"
  local proof_head=0123456789abcdef0123456789abcdef01234567
  jq --arg head "$proof_head" '.discussed = [
      {item: "r-0123456789abcdef", url: "https://github.com/o/r/pull/7#issuecomment-42", date: "2026-12-03", result: "holds in part",
       remainder: "a DynamoDB error still stops the steps after the account write",
       evidence: {ran: "tests/Feature/SaveAccountTest.php", expected: "the later steps run", actual: "Failed asserting that false is true.", head: $head,
         review_url: "https://github.com/o/r/pull/7#pullrequestreview-9"}},
      {item: "Keep the old export?", url: null, date: "2026-12-04", result: "decision"}]' "$tmp/walk.json" >"$tmp/walk-discussed.json"
  WALK_FILE="$tmp/walk-discussed.json" run_post '[]'
  check 'a discussed finding and question show outside the findings, with the link, the date, the result, and the evidence' \
    "$([[ $rc -eq 0 ]] && review_has '.body | contains("Discussed after the previous report (2)") and contains("- r-0123456789abcdef — [comment](https://github.com/o/r/pull/7#issuecomment-42), 2026-12-03 — **holds in part**: a DynamoDB error still stops the steps after the account write") and contains("Evidence on `0123456789ab`") and contains("actual: Failed asserting that false is true.") and contains("[Reproducer](https://github.com/o/r/pull/7#pullrequestreview-9)") and contains("- Keep the old export? — 2026-12-04 — **decision**") and (contains("Actionable comments") | not)' && echo yes || echo no)"
  local bad_row
  for bad_row in '{item: "Ask @someone", url: "https://evil.example/x", date: "2026-12-03", result: "holds"}' \
    '{item: "r-0123456789abcdef", url: null, date: "2026-12-03"}' \
    '{item: "r-0123456789abcdef", url: null, date: "2026-12-03", result: "does not hold"}' \
    '{item: "r-0123456789abcdef", url: null, date: "2026-12-03", result: "holds in part", evidence: {ran: "t", expected: "e", actual: "a", head: "0123456789abcdef0123456789abcdef01234567"}}'; do
    jq ".discussed = [$bad_row]" "$tmp/walk.json" >"$tmp/walk-discussed-bad.json"
    WALK_FILE="$tmp/walk-discussed-bad.json" run_post '[]'
    check "a discussed row without a result, without evidence for a failed claim, or with a mention is refused: $bad_row" \
      "$([[ $rc -ne 0 && ! -s "$tmp/review.calls" ]] && grep -q 'discussed holds at most 100 rows' "$tmp/stderr" && echo yes || echo no)"
  done
  jq '.refuted_moderates = ["The query already scopes results to the account.", "The success path closes the pending request."]' "$tmp/walk.json" >"$tmp/walk-refuted.json"
  WALK_FILE="$tmp/walk-refuted.json" run_post '[]'
  check 'refuted Moderate candidates show their count and reasons outside the findings' \
    "$([[ $rc -eq 0 ]] && review_has '.body | contains("Refuted Moderate candidates (2)") and contains("The query already scopes results to the account.") and contains("The success path closes the pending request.") and (contains("Actionable comments") | not)' && echo yes || echo no)"
  POST_RAW_FINDINGS=1 run_post "[$(jq -c 'del(.evidence) | .behavioral = false' <<<"$f_in")]"
  check 'security without evidence is refused before a review is posted' \
    "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q "finding $id1: evidence must open with its kind" "$tmp/stderr" && echo yes || echo no)"
  POST_RAW_FINDINGS=1 run_post "[$(jq -c '.behavioral = false' <<<"$f_mod")]"
  check 'a Moderate without evidence is refused before a review is posted' \
    "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q "finding $id6: evidence must open with its kind" "$tmp/stderr" && echo yes || echo no)"
  POST_RAW_FINDINGS=1 run_post "[$(jq -c '.behavioral = false | .evidence = "The query runs once per row."' <<<"$f_mod")]"
  check 'evidence that names no kind is refused before a review is posted' \
    "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q "finding $id6: evidence must open with its kind" "$tmp/stderr" && echo yes || echo no)"
  printf '[%s]' "$(jq -c '.behavioral = false | .evidence = "logic-trace — src/A.php:10 runs the query inside the loop."' <<<"$f_mod")" >"$tmp/ready-findings.json"
  check 'check-findings accepts findings that carry evidence, and posts nothing' \
    "$(grep -q '^findings ready: 1 finding' <<<"$(bash "$script" check-findings "$sha" "$tmp/ready-findings.json" 2>/dev/null)" && [[ ! -s "$tmp/review.calls" ]] && echo yes || echo no)"
  printf '[%s]' "$(jq -c '.behavioral = true' <<<"$f_mod")" >"$tmp/unproven-findings.json"
  check 'check-findings refuses a behavioural claim without an executed reproducer' \
    "$(if bash "$script" check-findings "$sha" "$tmp/unproven-findings.json" 2>"$tmp/ready.err"; then echo no; else grep -q 'a behavioral claim requires an executed reproducer' "$tmp/ready.err" && echo yes || echo no; fi)"
  run_post "[$(jq -c '.security_assessment = "unknown"' <<<"$f_in")]"
  check 'an unresolved security candidate is refused even when the candidate has evidence of the underlying behavior' \
    "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q 'an unresolved security candidate belongs in private' "$tmp/stderr" && echo yes || echo no)"
  run_post "[$f_out]"
  check 'a finding outside the diff posts one review with no inline comment' "$([[ $rc -eq 0 && "$(wc -l <"$tmp/review.calls" | tr -d ' ')" == "1" ]] && review_has 'has("comments") | not' && yes_if out_has '.review_url != null and (.listed | length) == 1' || echo no)"
  check 'an outside-diff finding is a line of the Actionable comments block' "$(yes_if review_has '.body | contains("🟡 **(bug):** Duplicate query · <code>src/A.php&#58;100</code>\nOutside the diff.\n**How to fix:** Reuse the existing query.\n**Fix in this PR:** The fix is quick and no follow-up task is proposed.")')"
  local f_gap_noline
  f_gap_noline="{\"finding_id\":\"$id4\",\"severity\":\"Critical\",\"title\":\"Criterion 2 unmet\",\"problem\":\"The export ignores the selection.\",\"impact\":\"Every order is exported.\",\"fix\":\"Export only the selected orders.\"}"
  run_post "[$f_gap_noline]"
  check 'a finding with no line is an Actionable comments entry without a place' \
    "$(yes_if review_has '.body | contains("🔴 **(bug):** Criterion 2 unmet\nThe export ignores the selection.\n**How to fix:** Export only the selected orders.")')"
  WALK_FILE="$tmp/walk-nodiagram.json" run_post '[]'
  WALK_FILE="$tmp/walk-nodiagram.json" run_post '[]'
  check 'a change that touches no page or route has no Where to test block' "$(yes_if review_has '.body | contains("Where to test") | not')"
  check 'a walkthrough with no diagram renders no sequence diagram and no fenced block in the body' \
    "$(yes_if review_has '(.body | split("\n\n<!-- cr-review-meta\n")[0] | test("```|~~~|Sequence Diagram") | not) and (.body | contains("**Estimated code review effort:** 1 (Trivial) | ~5 minutes\n**Change:** Bug fix"))')"

  # 4b. a known point is named in the opening paragraph with its link and never listed or counted as a finding
  jq -c '. + {known_points: [{title: "Copied step", place: "src/A.php:11", issue: "https://github.com/o/r/issues/12", covers: "Issue 12 describes the copied step in the same invitation flow."},
    {title: "Slow export", issue: "https://acme.atlassian.net/browse/ACME-7", covers: "ACME-7 reports the same slow export."}]}' "$tmp/walk.json" >"$tmp/walk-known.json"
  WALK_FILE="$tmp/walk-known.json" run_post "[$f_in]"
  check 'a walkthrough with known points posts one review' "$([[ $rc -eq 0 && "$(wc -l <"$tmp/review.calls" | tr -d ' ')" == "1" ]] && echo yes || echo no)"
  check 'the opening paragraph names each known point with its link and its sentence' \
    "$(yes_if review_has '.body | startswith("Before the merge, one point to fix remains. The already created task [#12](https://github.com/o/r/issues/12) covers **Copied step** (<code>src/A.php&#58;11</code>): Issue 12 describes the copied step in the same invitation flow. The already created task [ACME-7](https://acme.atlassian.net/browse/ACME-7) covers **Slow export**: ACME-7 reports the same slow export. The pull-request author should fix the point marked “Fix in this PR”. 👍\n\n")')"
  check 'a known point has no block and no entry of its own' \
    "$(yes_if review_has '.body | split("\n\n<!-- cr-review-meta\n")[0] | (contains("Known points") | not) and ([match("Copied step"; "g")] | length == 1)')"
  check 'a known point is in no Actionable comments count' "$(yes_if review_has '.body | contains("<strong>Actionable comments (1)</strong>")')"
  WALK_FILE="$tmp/walk-known.json" run_post '[]'
  check 'a round with known points and no finding names them in the opening paragraph and shows no Actionable comments block' \
    "$(yes_if review_has '.body | startswith("Nothing is left to fix before the merge. The already created task [#12]") and (contains("Actionable comments") | not)')"
  check 'a round with no known point shows no Known points block' "$(WALK_FILE="$tmp/walk.json" run_post '[]'; yes_if review_has '.body | contains("Known points") | not')"
  jq -c '.known_points = [{issue: "https://github.com/o/r/issues/12", security: true,
    fix: "https://github.com/o/r/pull/42", merge_pending: true, missing_native_link: false}]' "$tmp/walk-known.json" >"$tmp/walk-external-fix.json"
  jq --arg test_re "$TEST_RE" --slurpfile files "$tmp/files.json" "$JQ_DEFS"$'\n'"$JQ_WALK" \
    "$tmp/walk-external-fix.json" >"$tmp/external-walk.json"
  jq -n --arg actor bot --arg meta '' --arg short "${sha:0:7}" --argjson budget 0 \
    --argjson risk '{"icon":"🟡","grade":"medium","sentence":"Review requires the related fix."}' \
    --argjson shots '[]' --argjson scenarios '[]' --slurpfile walk_doc "$tmp/external-walk.json" \
    "$JQ_DEFS"$'\n''$walk_doc[0] as $walk | [] | '"$JQ_PAYLOAD" >"$tmp/external-render.json"
  check 'a pending external fix is a neutral findings row outside the actionable count' \
    "$(yes_if jq -e '(.listed == 0) and (.body | startswith("The merge waits for the fix tracked in another task.")
      and contains("<strong>Review findings</strong>")
      and contains("[#12](https://github.com/o/r/issues/12) [PR #42](https://github.com/o/r/pull/42) This PR can merge once the fix has merged.")
      and (contains("Actionable comments") or contains("**(security):**") or contains("How to fix") | not))' "$tmp/external-render.json")"
  WALK_FILE="$tmp/walk-external-fix.json" run_post '[]'
  check 'the review refuses an external fix without the verified decision state' \
    "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q 'require the private review state' "$tmp/stderr" && echo yes || echo no)"
  jq -c '.known_points[0].covers = "Issue 12 covers <details open> | here"' "$tmp/walk-known.json" >"$tmp/walk-known-markup.json"
  WALK_FILE="$tmp/walk-known-markup.json" run_post '[]'
  check 'the sentence of a known point renders as text, never as markup' "$([[ $rc -eq 0 ]] && yes_if review_has '.body | split("\n\n<!-- cr-review-meta\n")[0] | contains("<details open>") | not' || echo no)"
  local kbad
  for kbad in \
    '[]' \
    '"https://github.com/o/r/issues/12"' \
    '[{"title":"t","issue":"http://github.com/o/r/issues/12","covers":"c"}]' \
    '[{"title":"t","issue":"https://evil.example/o/r/issues/12","covers":"c"}]' \
    '[{"title":"t","issue":"https://github.com/o/r/pull/12","covers":"c"}]' \
    '[{"title":"t","issue":"https://github.com/o/r/issues/12"}]' \
    '[{"issue":"https://github.com/o/r/issues/12","covers":"c"}]' \
    '[{"title":"t","issue":"https://github.com/o/r/issues/12","covers":"c","severity":"Critical"}]' \
    '[{"title":"t","place":"a b","issue":"https://github.com/o/r/issues/12","covers":"c"}]' \
    '[{"title":"t","issue":"https://github.com/o/r/issues/12","covers":"```php\necho 1;\n```"}]'; do
    jq -c --argjson k "$kbad" '. + {known_points: $k}' "$tmp/walk.json" >"$tmp/walk-bad.json"
    WALK_FILE="$tmp/walk-bad.json" run_post "[$f_in]"
    check "invalid known points are refused: ${kbad:0:60}" "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q 'known_points\|walkthrough' "$tmp/stderr" && echo yes || echo no)"
  done
  # A security known point shows only its link and the wrapper's own neutral sentence; a row that carries anything else
  # is refused and nothing is posted.
  jq -c '.known_points += [{issue: "https://github.com/o/r/issues/13", security: true}]' "$tmp/walk-known.json" >"$tmp/walk-known-sec.json"
  WALK_FILE="$tmp/walk-known-sec.json" run_post '[]'
  check 'a security known point shows only its link and a neutral sentence' \
    "$([[ $rc -eq 0 ]] && yes_if review_has '.body | split("\n\n<!-- cr-review-meta\n")[0] | contains("ACME-7 reports the same slow export. A security point is covered by the already created task [#13](https://github.com/o/r/issues/13). 👍")' || echo no)"
  for kbad in \
    '{"issue":"https://github.com/o/r/issues/13","security":true,"title":"SQL injection"}' \
    '{"issue":"https://github.com/o/r/issues/13","security":true,"place":"src/A.php:11"}' \
    '{"issue":"https://github.com/o/r/issues/13","security":true,"covers":"The query concatenates input."}' \
    '{"issue":"https://github.com/o/r/issues/13","security":true,"owner":"maintainer"}' \
    '{"issue":"https://evil.example/o/r/issues/13","security":true}' \
    '{"title":"t","issue":"https://github.com/o/r/issues/13","covers":"c","owner":"maintainer"}' \
    '{"title":"t","issue":"https://github.com/o/r/issues/13","covers":"c","security":"yes"}' \
    '{"title":"t","issue":"https://github.com/o/r/issues/13","covers":"c","security":true}' \
    '{"title":"t","issue":"https://github.com/o/r/issues/13","covers":"c","security":false}'; do
    jq -c --argjson k "$kbad" '.known_points = [$k]' "$tmp/walk.json" >"$tmp/walk-bad.json"
    WALK_FILE="$tmp/walk-bad.json" run_post "[$f_in]"
    check "an invalid security known point is refused: ${kbad:0:70}" "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q 'known_points' "$tmp/stderr" && echo yes || echo no)"
  done
  jq -c '.known_points[0].covers = "The public-files-scan.sh script marks it as known."' "$tmp/walk-known.json" >"$tmp/walk-known-tool.json"
  WALK_FILE="$tmp/walk-known-tool.json" run_post '[]'
  check 'a known point that names the package tooling is refused' "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q 'package tooling' "$tmp/stderr" && echo yes || echo no)"

  # 4a. the TL;DR holds 500 code points at most, counted once the text is normalised, and is never cut
  local tl_under tl_at tl_over tl_wide tl_marker
  tl_under="$(printf 'a%.0s' $(seq 1 499))"
  tl_at="$(printf 'a%.0s' $(seq 1 500))"
  tl_over="$(printf 'a%.0s' $(seq 1 501))"
  tl_wide="$(printf 'é%.0s' $(seq 1 500))"
  tl_marker="$(printf 'a%.0s' $(seq 1 495))"
  walk_with_tldr() {
    jq -c --arg t "$1" '.tldr = $t' "$tmp/walk.json" >"$tmp/walk-tldr.json"
  }
  walk_with_tldr "$tl_under"
  WALK_FILE="$tmp/walk-tldr.json" run_post '[]'
  check 'a TL;DR of 499 characters is published whole' "$([[ $rc -eq 0 ]] && yes_if jq -e --arg t "$tl_under" '.body | contains("👍\n\n" + $t + "\n\n<details>")' "$tmp/review.json" || echo no)"
  walk_with_tldr "$tl_at"
  WALK_FILE="$tmp/walk-tldr.json" run_post '[]'
  check 'a TL;DR of exactly 500 characters is published whole' "$([[ $rc -eq 0 ]] && yes_if jq -e --arg t "$tl_at" '.body | contains("👍\n\n" + $t + "\n\n<details>")' "$tmp/review.json" || echo no)"
  walk_with_tldr "$tl_over"
  WALK_FILE="$tmp/walk-tldr.json" run_post '[]'
  check 'a TL;DR of 501 characters is refused, not cut, and nothing is posted' "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q 'tldr is 501 characters once normalised' "$tmp/stderr" && echo yes || echo no)"
  walk_with_tldr "$tl_wide"
  WALK_FILE="$tmp/walk-tldr.json" run_post '[]'
  check 'the TL;DR limit counts characters, not bytes: 500 two-byte characters pass' "$([[ $rc -eq 0 ]] && echo yes || echo no)"
  walk_with_tldr "${tl_marker}-->"
  WALK_FILE="$tmp/walk-tldr.json" run_post '[]'
  check 'the TL;DR limit counts the neutralised text: a marker closer that grows to 501 characters is refused' "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q 'tldr is 501 characters' "$tmp/stderr" && echo yes || echo no)"
  walk_with_tldr "  $tl_under  "
  WALK_FILE="$tmp/walk-tldr.json" run_post '[]'
  check 'the TL;DR limit counts the trimmed text: padding around 499 characters passes' "$([[ $rc -eq 0 ]] && echo yes || echo no)"
  walk_with_tldr ""
  WALK_FILE="$tmp/walk-tldr.json" run_post '[]'
  check 'an empty TL;DR is refused' "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && echo yes || echo no)"
  walk_with_tldr "The change adds a thing."$'\n\n'"\`\`\`php"$'\n'"echo 1;"$'\n'"\`\`\`"
  WALK_FILE="$tmp/walk-tldr.json" run_post '[]'
  check 'a TL;DR with a fenced block is refused' "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q 'the walkthrough carries no code' "$tmp/stderr" && echo yes || echo no)"

  walk_with_tldr "The change adds a thing."$'\n'"# A heading"
  WALK_FILE="$tmp/walk-tldr.json" run_post '[]'
  check 'a TL;DR with a heading, a quote, a table, or a tag line is refused: it holds plain sentences' "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q 'tldr is plain sentences' "$tmp/stderr" && echo yes || echo no)"

  # 5. a multi-line finding, a removed line on the LEFT side, and a range that crosses a hunk gap are each one entry at
  # their last line
  local f_multi f_left f_gap
  f_multi="{\"finding_id\":\"$id3\",\"severity\":\"Moderate\",\"title\":\"Range\",\"path\":\"src/A.php\",\"line\":12,\"start_line\":10,\"problem\":\"p\",\"impact\":\"i\",\"fix\":\"f\"}"
  f_left="{\"finding_id\":\"$id4\",\"severity\":\"Critical\",\"title\":\"Removed guard\",\"path\":\"src/A.php\",\"line\":30,\"side\":\"LEFT\",\"problem\":\"p\",\"impact\":\"i\",\"fix\":\"f\"}"
  f_gap="{\"finding_id\":\"$id2\",\"severity\":\"Moderate\",\"title\":\"Gap\",\"path\":\"src/A.php\",\"line\":33,\"start_line\":12,\"problem\":\"p\",\"impact\":\"i\",\"fix\":\"f\"}"
  run_post "[$f_multi,$f_left,$f_gap]"
  check 'a multi-line finding, a removed line, and a range across a hunk gap are entries at their last line, with no inline comment' \
    "$([[ $rc -eq 0 ]] && review_has '(has("comments") | not) and (.body | contains("🔴 **(bug):** Removed guard · <code>src/A.php&#58;30</code>") and contains("🟡 **(bug):** Range · <code>src/A.php&#58;12</code>") and contains("🟡 **(bug):** Gap · <code>src/A.php&#58;33</code>") and (index("Removed guard") < index("Range")) and (index("Range") < index("Gap")))' && echo yes || echo no)"

  # 8. visibility: public withholds a do_not_file_publicly finding everywhere, private posts it, a failed check is public
  local f_sec
  f_sec="{\"finding_id\":\"$id3\",\"severity\":\"Critical\",\"title\":\"Hard-coded token\",\"path\":\"src/A.php\",\"line\":10,\"problem\":\"p\",\"impact\":\"i\",\"fix\":\"f\",\"do_not_file_publicly\":true}"
  GH_PRIVATE_VALUE=true run_post "[$f_sec]"
  check 'a private repository posts a security finding with no inline comment' "$([[ $rc -eq 0 ]] && yes_if review_has 'has("comments") | not' || echo no)"
  check 'a private repository lists the security finding in the Actionable comments' "$(yes_if review_has '.body | contains("<strong>Actionable comments (1)</strong>") and contains("Hard-coded token")')"
  GH_PRIVATE_VALUE=false run_post "[$f_sec,$f_in]"
  check 'a public repository withholds the marked finding' "$(yes_if out_has ".withheld[0].finding_id == \"$id3\" and (.listed | length) == 1")"
  check 'a withheld finding is in no visible line, not in the count, and not in the hidden record' \
    "$(yes_if review_has ".body | ((contains(\"$id3\") or contains(\"Hard-coded token\")) | not) and contains(\"<strong>Actionable comments (1)</strong>\")")"
  run_post "[$f_sec]" GH_VISIBILITY_FAILS=1
  check 'a failed visibility check counts as public' "$([[ $rc -eq 0 ]] && review_has "(has(\"comments\") | not) and (.body | contains(\"$id3\") | not) and (.body | contains(\"Actionable comments\") | not)" && out_has ".withheld[0].finding_id == \"$id3\"" && echo yes || echo no)"
  { cat "$tmp/meta.md"; printf '\n### 🔴 Critical 2. Hard-coded token\n'; } >"$tmp/meta-leak.md"
  META_FILE="$tmp/meta-leak.md" GH_PRIVATE_VALUE=false run_post "[$f_sec,$f_in]"
  check 'a record that names a withheld finding by its title is refused and nothing is posted' "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q "names the withheld finding(s) $id3" "$tmp/stderr" && echo yes || echo no)"
  { cat "$tmp/meta.md"; printf '\n<!-- finding %s -->\n' "$id3"; } >"$tmp/meta-leak.md"
  META_FILE="$tmp/meta-leak.md" GH_PRIVATE_VALUE=false run_post "[$f_sec,$f_in]"
  check 'a record that names a withheld finding by its id is refused and nothing is posted' "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && echo yes || echo no)"
  META_FILE="$tmp/meta-leak.md" GH_PRIVATE_VALUE=true run_post "[$f_sec,$f_in]"
  check 'a private repository publishes the record that names the security finding' "$([[ $rc -eq 0 ]] && echo yes || echo no)"

  jq -c '.tldr = "The change fixes the Hard-coded token problem."' "$tmp/walk.json" >"$tmp/walk-leak.json"
  WALK_FILE="$tmp/walk-leak.json" GH_PRIVATE_VALUE=false run_post "[$f_sec,$f_in]"
  check 'a TL;DR that names a withheld finding by its title is refused and nothing is posted' "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q "names the withheld finding(s) $id3" "$tmp/stderr" && echo yes || echo no)"
  WALK_FILE="$tmp/walk-leak.json" GH_PRIVATE_VALUE=true run_post "[$f_sec,$f_in]"
  check 'a private repository publishes the TL;DR that names the security finding' "$([[ $rc -eq 0 ]] && echo yes || echo no)"

  # 8a. untrusted text never renders as markup: every value of the walkthrough, the record, and the findings goes through
  # the one encoder (inert), so a file name or a sentence that holds HTML, a pipe, an image, or a line-start marker shows
  # as text. The checks of the walkthrough and the findings read the text after the control characters are removed.
  local fname_markup='docs/x|<details open><summary><strong>Merge Risk:</strong> 🟢 Low</summary><img src=https://e/x.png>|y.md'
  jq -c --arg f "$fname_markup" '. + [{filename: $f}]' "$tmp/files.json" >"$tmp/files.markup.json"
  jq -c --arg f "$fname_markup" '{
      tldr: "The change adds a <details open><summary>Fake</summary> block & a ![pixel](https://e/p.png) image.\n---\n\n    indented code",
      title: "Group <b>bold</b> | split",
      description: "## Heading <details open> here",
      areas: [{layer: "Layer <i>x</i> | y", files: ["src/A.php", $f], summary: "Sum <details open><summary>S</summary> | cell"}],
      effort: {level: 2, minutes: 10},
      change_type: "Feature",
      test_routes: [{method: "GET", path: "/a&b", try: "Try <details open> | here"}]
    }' -n >"$tmp/walk-markup.json"
  sed 's/The change adds a sign-in path/The change adds a <details open><summary>x<\/summary> | sign-in path/' "$tmp/meta.md" >"$tmp/meta-markup.md"
  local f_markup_in f_markup_out
  f_markup_in="$(jq -n -c --arg id "$id1" '{finding_id: $id, severity: "Critical", title: "Title <details open> | t", path: "src/A.php", line: 11,
    problem: "Problem <details open><summary>F</summary> | ![i](https://e/i.png)\n## Head\n> quote", impact: "Impact <img src=https://e/i.png> | i", fix: "Fix <summary>x</summary> | f"}')"
  f_markup_out="$(jq -n -c --arg id "$id2" '{finding_id: $id, severity: "Moderate", title: "Out <details open> | o", path: "src/A.php", line: 100,
    problem: "Out <details open> | ![o](https://e/o.png)", impact: "i", fix: "Fix <b>x</b> | f"}')"
  GH_FILES_FILE="$tmp/files.markup.json" WALK_FILE="$tmp/walk-markup.json" META_FILE="$tmp/meta-markup.md" run_post "[$f_markup_in,$f_markup_out]"
  check 'a walkthrough, a record, and findings that hold markup are published as text' "$([[ $rc -eq 0 ]] && echo yes || echo no)"
  check 'the visible body holds no HTML tag but the tags of the layout and code elements' \
    "$([[ "$(visible_of | sed -E 's#</?(details|summary|strong|code|dl|dd)>|<br>##g' | grep -c '<')" == "0" ]] && echo yes || echo no)"
  check 'the visible body holds no literal backtick' \
    "$([[ "$(visible_of | grep -c '`')" == "0" ]] && echo yes || echo no)"
  check 'a finding that holds markup is an entry, never an inline comment' \
    "$(yes_if review_has '(has("comments") | not) and (.body | contains("<strong>Actionable comments (2)</strong>"))')"
  check 'every table row of the visible body keeps its own cells: a pipe in a value is encoded or escaped' \
    "$([[ "$(visible_of | grep -E '^\|' | sed 's/\\|//g' | awk -F'|' 'NF != 4' | wc -l | tr -d ' ')" == "0" ]] && echo yes || echo no)"
  check 'the file name shows its markup as text in a code element, each pipe encoded' \
    "$(visible_of | grep -F >/dev/null '<code>docs/x&#124;&#60;details open&#62;&#60;summary&#62;&#60;strong&#62;Merge Risk&#58;&#60;/strong&#62; 🟢 Low&#60;/summary&#62;&#60;img src=https&#58;//e/x.png&#62;&#124;y.md</code>' && echo yes || echo no)"
  check 'no visible line starts a heading, a quote, a setext underline, or an indented code block' \
    "$([[ "$(visible_of | grep -cE '^(#|>|    |-{3,}$|={3,}$)')" == "0" ]] && echo yes || echo no)"
  check 'a heading, an underline, and an indent in a value are text' \
    "$(visible_of | grep -F >/dev/null '&#35;# Heading &lt;details open&gt; here' && visible_of | grep -xF >/dev/null '&#45;--' && visible_of | grep -xF >/dev/null 'indented code' && echo yes || echo no)"
  check 'no value renders an image' "$([[ "$(jq -j '.body' "$tmp/review.json" | grep -cF '![')" == "0" ]] && echo yes || echo no)"
  check 'an ampersand is encoded, so an entity in a value stays text' "$(visible_of | grep -F >/dev/null 'block &amp; a &#33;[pixel]' && visible_of | grep -F >/dev/null '<code>GET /a&#38;b</code>' && echo yes || echo no)"
  check 'the Merge Risk sentence from the record is encoded too' "$(visible_of | grep -F >/dev/null 'The change adds a &lt;details open&gt;&lt;summary&gt;x&lt;/summary&gt; &#124; sign-in path' && echo yes || echo no)"
  local ctl
  for ctl in '{"tldr":"\u0001<details open>Fake"}' '{"tldr":"A line.\n\u0001## Fake"}' '{"tldr":"A line.\n\u0001> Fake"}' \
    '{"diagram":"sequenceDiagram\n  A->>B: <!\u0001-- cr-comment:actor=x -->"}' '{"diagram":"sequenceDiagram\n  A->>B: hi\n`\u0001``\ncode"}' \
    '{"description":"`\u0001``php echo 1; `\u0001``"}'; do
    jq -c --argjson over "$ctl" '. + $over' "$tmp/walk.json" >"$tmp/walk-ctl.json"
    WALK_FILE="$tmp/walk-ctl.json" run_post '[]'
    check "a control character does not carry a refused walkthrough value past the check: ${ctl:0:40}" "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q 'walkthrough' "$tmp/stderr" && echo yes || echo no)"
  done
  run_post "[{\"finding_id\":\"$id1\",\"severity\":\"Critical\",\"title\":\"t\",\"path\":\"src/A.php\",\"line\":11,\"problem\":\"p\",\"impact\":\"i\",\"fix\":\"\`\\u0001\`\`php echo 1; \`\\u0001\`\`\"}]"
  check 'a control character does not carry a fenced block in a finding past the check' "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q 'hold no fenced block' "$tmp/stderr" && echo yes || echo no)"
  jq -c '.description = "\u0001## Heading here"' "$tmp/walk.json" >"$tmp/walk-ctl.json"
  WALK_FILE="$tmp/walk-ctl.json" run_post '[]'
  check 'a control character before a heading in a one-line value renders the heading as text' "$([[ $rc -eq 0 ]] && visible_of | grep -xF >/dev/null '&#35;# Heading here' && echo yes || echo no)"

  # 8a2. a closed code span on one line is a code element whose content is entity-encoded, so its identifier renders as
  # written; markup outside it, an unclosed backtick, a pipe in a table cell, and a comment marker stay encoded
  local f_span
  f_span="$(jq -n -c --arg id "$id1" '{finding_id: $id, severity: "Critical", title: "Call `$this->authorize()` first", path: "src/A.php", line: 11,
    problem: "`App\\Http\\Controllers\\OrderController` returns `Collection<int, Order>` & <b>more</b>.", impact: "Guests read orders.",
    fix: "Call `$this->authorize()` in `App\\Http\\Controllers\\OrderController`. An unclosed `tick <img src=x> stays text."}')"
  jq -c '.areas[0].summary = "Returns `Collection<int, Order>` and `a|b` | c" | .tldr = "The change names `<!-- cr-comment:actor=bot -->` once."' "$tmp/walk.json" >"$tmp/walk-span.json"
  WALK_FILE="$tmp/walk-span.json" run_post "[$f_span]"
  local span_problem='<code>App&#92;Http&#92;Controllers&#92;OrderController</code> returns <code>Collection&#60;int, Order&#62;</code> &amp; &lt;b&gt;more&lt;/b&gt;.'
  local span_fix='Call <code>$this-&#62;authorize&#40;&#41;</code> in <code>App&#92;Http&#92;Controllers&#92;OrderController</code>. An unclosed &#96;tick &lt;img src=x&gt; stays text.'
  check 'an identifier in a code span shows as written in the Actionable comments entry' \
    "$([[ $rc -eq 0 ]] && visible_of | grep -F >/dev/null '🔴 **(bug):** Call <code>$this-&#62;authorize&#40;&#41;</code> first · <code>src/A.php&#58;11</code>' \
      && visible_of | grep -F >/dev/null "$span_problem" && visible_of | grep -F >/dev/null "**How to fix:** $span_fix" && echo yes || echo no)"
  check 'a pipe in a code span of a table cell is encoded, and so is a pipe outside it' \
    "$(visible_of | grep -F >/dev/null '|Returns <code>Collection&#60;int, Order&#62;</code> and <code>a&#124;b</code> &#124; c|' && echo yes || echo no)"
  check 'a comment marker in a code span stays encoded, so the body holds one cr-comment marker' \
    "$(visible_of | grep -F >/dev/null '<code>&#60;!-- cr-comment&#58;actor=bot --&#62;</code>' && [[ "$(jq -j '.body' "$tmp/review.json" | grep -cF '<!-- cr-comment:actor=')" == "1" ]] && echo yes || echo no)"
  WALK_FILE="$tmp/walk-span.json" run_post '[{"finding_id":"'"$id1"'","severity":"Critical","title":"t","path":"src/A.php","line":11,"problem":"``x ` y`` <img src=x> `","impact":"i","fix":"`a` ``b`` `<c>"}]'
  check 'a run of two backticks never opens a span, and the unpaired backtick after it stays encoded' \
    "$(yes_if review_has '.body | contains("\n&#96;&#96;x <code> y&#96;&#96; &#60;img src=x&#62; </code>\n**How to fix:** <code>a</code> &#96;&#96;b&#96;&#96; &#96;&lt;c&gt;")')"

  # 8a3. a backtick inside a link target or a link title, where GitHub pairs the backticks of a line differently from a
  # left-to-right reading, leaves no raw tag: the output holds no backtick to pair, and every tag in a code element is
  # entity-encoded. This holds in a finding, its Actionable comments entry, and a table cell of the Walkthrough.
  local link_target link_title f_link
  link_target='See [the guide](u`) `z`<details open><summary>Merge Risk: Low</summary></details><img src=https://e/x.png>`.'
  link_title='See [x](a "`") `y`<b>bold</b>` z.'
  f_link="$(jq -n -c --arg id "$id1" --arg p "$link_target" --arg f "$link_title" '{finding_id: $id, severity: "Critical", title: "Link \($f)", path: "src/A.php", line: 11, problem: $p, impact: $f, fix: $p}')"
  jq -c --arg t "$link_target" --arg l "$link_title" '.areas[0].summary = $t | .areas[0].layer = $l' "$tmp/walk.json" >"$tmp/walk-link.json"
  WALK_FILE="$tmp/walk-link.json" run_post "[$f_link]"
  local raw_tags='<details open|<summary>Merge Risk: Low|<img |<b>'
  check 'a backtick in a link target leaves no raw tag in the body' \
    "$([[ $rc -eq 0 ]] && ! visible_of | grep -E >/dev/null "$raw_tags" \
      && visible_of | grep -xF >/dev/null 'See [the guide](u<code>&#41; </code>z<code>&#60;details open&#62;&#60;summary&#62;Merge Risk&#58; Low&#60;/summary&#62;&#60;/details&#62;&#60;img src=https&#58;//e/x.png&#62;</code>.' && echo yes || echo no)"
  check 'a backtick in a link title leaves no raw tag in the body' \
    "$(visible_of | grep -F >/dev/null '🔴 **(bug):** Link See [x](a "<code>"&#41; </code>y<code>&#60;b&#62;bold&#60;/b&#62;</code> z.' && echo yes || echo no)"
  check 'a backtick in a link target of a table cell leaves no raw tag and keeps the cells' \
    "$(visible_of | grep -E '^\|' | grep -F >/dev/null 'See [the guide](u<code>&#41; </code>z<code>&#60;details open&#62;' \
      && [[ "$(visible_of | grep -E '^\|' | awk -F'|' 'NF != 4' | wc -l | tr -d ' ')" == "0" ]] \
      && [[ "$(visible_of | grep -v '^```' | grep -c '`')" == "0" ]] && echo yes || echo no)"

  # 8b. every finding with an author mentions it at the start of its Fix in this PR sentence, on a changed line or not
  local f_test_gap f_dry_out
  f_test_gap="{\"finding_id\":\"$id2\",\"severity\":\"Moderate\",\"title\":\"Missing test\",\"path\":\"src/A.php\",\"line\":100,\"problem\":\"No test covers the export.\",\"impact\":\"A regression ships unseen.\",\"fix\":\"Add a feature test for the export.\",\"author\":\"@octocat\",\"type\":\"tests\"}"
  f_dry_out="{\"finding_id\":\"$id5\",\"severity\":\"Moderate\",\"title\":\"Repeated total\",\"problem\":\"The total is computed again.\",\"kind\":\"dry\",\"existing\":\"app/Totals.php:42\",\"author\":\"@octocat\"}"
  run_post "[$f_mod,$f_test_gap,$f_dry_out]"
  check 'an outside-diff finding with an author mentions it at the start of its decision sentence' \
    "$(yes_if review_has '.body | contains("🟡 **(tests):** Missing test · <code>src/A.php&#58;100</code>\nNo test covers the export.\n**How to fix:** Add a feature test for the export.\n**Fix in this PR:** @octocat please fix this in this PR, the fix is quick and no follow-up task is proposed.\n")')"
  check 'a DRY finding with no line is a refactor finding whose fix names the existing implementation' \
    "$(yes_if review_has '.body | contains("🟡 **(refactor):** Repeated total\nThe total is computed again.\n**How to fix:** Use the existing implementation in <code>app/Totals.php&#58;42</code> instead of repeating the logic.\n**Fix in this PR:** @octocat please fix this in this PR, the fix is quick and no follow-up task is proposed.\n")')"
  check 'the findings follow the order of their type inside one severity' \
    "$(yes_if review_has '.body | (index("Query in a loop") < index("Missing test")) and (index("Missing test") < index("Repeated total"))')"
  check 'the visible body mentions the author once for each finding and once in the opening paragraph' \
    "$([[ "$(visible_of | grep -o '@octocat' | wc -l | tr -d ' ')" == "4" ]] && visible_of | grep -F >/dev/null '@octocat please fix the three points marked “Fix in this PR”.' && echo yes || echo no)"

  # 8c. the withheld-finding check reads the decoded string values: a JSON escape hides no title, in any field of the
  # walkthrough or in another published finding
  local f_wh wfield
  f_wh="$(jq -n -c --arg id "$id3" '{finding_id: $id, severity: "Critical", title: "Guest reaches the \"export\" page at /admin\\export", path: "src/A.php", line: 10, problem: "p", impact: "i", fix: "f", do_not_file_publicly: true}')"
  local esc='Guest reaches the \"export\" page at \/admin\\export'
  for wfield in tldr description title summary try; do
    case "$wfield" in
      tldr) printf '{"tldr":"Note: %s.","description":"d","areas":[{"layer":"L","files":["src/A.php"],"summary":"s"}],"effort":{"level":2,"minutes":10},"change_type":"Feature"}' "$esc" ;;
      description) printf '{"tldr":"t","description":"%s","areas":[{"layer":"L","files":["src/A.php"],"summary":"s"}],"effort":{"level":2,"minutes":10},"change_type":"Feature"}' "$esc" ;;
      title) printf '{"tldr":"t","title":"%s","description":"d","areas":[{"layer":"L","files":["src/A.php"],"summary":"s"}],"effort":{"level":2,"minutes":10},"change_type":"Feature"}' "$esc" ;;
      summary) printf '{"tldr":"t","description":"d","areas":[{"layer":"L","files":["src/A.php"],"summary":"%s"}],"effort":{"level":2,"minutes":10},"change_type":"Feature"}' "$esc" ;;
      try) printf '{"tldr":"t","description":"d","areas":[{"layer":"L","files":["src/A.php"],"summary":"s"}],"effort":{"level":2,"minutes":10},"change_type":"Feature","test_routes":[{"method":"GET","path":"/x","try":"%s"}]}' "$esc" ;;
    esac >"$tmp/walk-escaped.json"
    WALK_FILE="$tmp/walk-escaped.json" GH_PRIVATE_VALUE=false run_post "[$f_wh,$f_in]"
    check "a walkthrough $wfield that names a withheld title through JSON escapes is refused and nothing is posted" \
      "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q "names the withheld finding(s) $id3" "$tmp/stderr" && echo yes || echo no)"
  done
  printf '{"tldr":"Note: %s.","description":"d","areas":[{"layer":"L","files":["src/A.php"],"summary":"s"}],"effort":{"level":2,"minutes":10},"change_type":"Feature"}' "$esc" >"$tmp/walk-escaped.json"
  WALK_FILE="$tmp/walk-escaped.json" GH_PRIVATE_VALUE=true run_post "[$f_wh,$f_in]"
  check 'a private repository publishes the escaped walkthrough that names the security finding' "$([[ $rc -eq 0 ]] && echo yes || echo no)"
  printf '{"tldr":"Note: Guest\\u200b reaches the \\"export\\" page at /admin\\\\export.","description":"d","areas":[{"layer":"L","files":["src/A.php"],"summary":"s"}],"effort":{"level":2,"minutes":10},"change_type":"Feature"}' >"$tmp/walk-escaped.json"
  WALK_FILE="$tmp/walk-escaped.json" GH_PRIVATE_VALUE=false run_post "[$f_wh,$f_in]"
  check 'a zero-width character inside a withheld title does not hide it' "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q "names the withheld finding(s) $id3" "$tmp/stderr" && echo yes || echo no)"
  local f_names_wh
  f_names_wh="$(jq -n -c --arg id "$id2" '{finding_id: $id, severity: "Moderate", title: "Related", path: "src/A.php", line: 100, problem: "See GUEST reaches  the \"export\" page at /admin\\export.", impact: "i", fix: "f"}')"
  GH_PRIVATE_VALUE=false run_post "[$f_wh,$f_names_wh]"
  check 'a published finding that names a withheld title is refused and nothing is posted' "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q "names the withheld finding(s) $id3" "$tmp/stderr" && echo yes || echo no)"
  GH_PRIVATE_VALUE=false run_post "[$f_wh,$f_in]"
  check 'a walkthrough and findings that do not name the withheld finding are published' "$([[ $rc -eq 0 ]] && out_has ".withheld[0].finding_id == \"$id3\"" && echo yes || echo no)"

  # 8c2. the check compares the words a reader sees: Markdown inline markup (a code span, bold, emphasis, strikethrough,
  # an inline link with parentheses in its target, a shortcut reference link and its definition), every invisible
  # character (Unicode category Cf, a default ignorable code point, a no-break space), and a Unicode case difference hide
  # no title, on either side
  local f_wh_span f_wh_plain f_wh_accent wh_walk
  f_wh_span="$(jq -n -c --arg id "$id3" '{finding_id: $id, severity: "Critical", title: "Guest reaches the export page at `/admin/export`", path: "src/A.php", line: 10, problem: "p", impact: "i", fix: "f", do_not_file_publicly: true}')"
  f_wh_plain="$(jq -n -c --arg id "$id3" '{finding_id: $id, severity: "Critical", title: "Guest reaches the export page at /admin/export", path: "src/A.php", line: 10, problem: "p", impact: "i", fix: "f", do_not_file_publicly: true}')"
  f_wh_accent="$(jq -n -c --arg id "$id3" '{finding_id: $id, severity: "Critical", title: "Guest reaches the éxport page", path: "src/A.php", line: 10, problem: "p", impact: "i", fix: "f", do_not_file_publicly: true}')"
  # Each case is the title kind and the TL;DR as a JSON string, so an invisible character is written as its escape.
  for wh_walk in \
    'span|"Note: Guest reaches the export page at /admin/export."' \
    'plain|"Note: Guest reaches the **export** page at `/admin/export`."' \
    'plain|"Note: ~~Guest~~ reaches the _export_ page at [/admin/export](https://e/x)."' \
    'plain|"Note: Guest reaches the export⁢ page at /admin/export."' \
    'plain|"Note: Guest reaches the ex͏port page at /admin/export."' \
    'plain|"Note: Guest reaches the export page at /admin/export."' \
    'plain|"Note: [Guest reaches](https://e/(a)) the export page at /admin/export."' \
    'plain|"Note: [Guest reaches] the export page at /admin/export.\n\n[guest reaches]: https://e/x"' \
    'accent|"Note: GUEST REACHES THE ÉXPORT PAGE."'; do
    jq -c --argjson t "${wh_walk#*|}" '.tldr = $t' "$tmp/walk.json" >"$tmp/walk-markup-leak.json"
    case "${wh_walk%%|*}" in
      span) WALK_FILE="$tmp/walk-markup-leak.json" GH_PRIVATE_VALUE=false run_post "[$f_wh_span,$f_in]" ;;
      accent) WALK_FILE="$tmp/walk-markup-leak.json" GH_PRIVATE_VALUE=false run_post "[$f_wh_accent,$f_in]" ;;
      *) WALK_FILE="$tmp/walk-markup-leak.json" GH_PRIVATE_VALUE=false run_post "[$f_wh_plain,$f_in]" ;;
    esac
    check "a walkthrough that names a withheld title in other markup or with an invisible character is refused: ${wh_walk#*|}" \
      "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q "names the withheld finding(s) $id3" "$tmp/stderr" && echo yes || echo no)"
  done

  # 8c3. the flag holds for the finding id: an entry that shares the id of a withheld entry, on another line, is withheld
  # too, and every entry whose id is not withheld is scanned
  local f_wh_a f_wh_b f_names_span
  f_wh_a="$(jq -n -c --arg id "$id3" '{finding_id: $id, severity: "Critical", title: "Guest reads the export", path: "src/A.php", line: 10, problem: "p", impact: "i", fix: "f", do_not_file_publicly: true}')"
  f_wh_b="$(jq -n -c --arg id "$id3" '{finding_id: $id, severity: "Critical", title: "Guest reads the export", path: "src/A.php", line: 11, problem: "p2", impact: "i2", fix: "f2"}')"
  GH_PRIVATE_VALUE=false run_post "[$f_wh_a,$f_wh_b,$f_mod]"
  check 'an entry that shares the id of a withheld entry is withheld too, in no visible line' \
    "$([[ $rc -eq 0 ]] && out_has "(.withheld | length) == 2 and all(.withheld[]; .finding_id == \"$id3\") and (.listed | length) == 1" \
      && review_has "(has(\"comments\") | not) and (.body | contains(\"$id3\") | not)" \
      && review_has '.body | (contains("Guest reads the export") | not) and contains("<strong>Actionable comments (1)</strong>")' && echo yes || echo no)"
  GH_PRIVATE_VALUE=true run_post "[$f_wh_a,$f_wh_b]"
  check 'a private repository lists both entries of the id' "$([[ $rc -eq 0 ]] && out_has '(.listed | length) == 2 and (.withheld | length) == 0' && echo yes || echo no)"
  f_names_span="$(jq -n -c --arg id "$id2" '{finding_id: $id, severity: "Moderate", title: "Related", path: "src/A.php", line: 100, problem: "See **guest reads** the `export`.", impact: "i", fix: "f"}')"
  GH_PRIVATE_VALUE=false run_post "[$f_wh_a,$f_wh_b,$f_names_span]"
  check 'a published entry beside two entries of a withheld id that names the title in markup is refused' \
    "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q "names the withheld finding(s) $id3" "$tmp/stderr" && echo yes || echo no)"

  # 8c4. no dedup drops the flag: two entries of one id on one path and line are withheld whichever of them carries the
  # flag, and the title of the duplicate the dedup dropped is scanned too
  local f_dup_plain f_dup_flag f_dup_other dup_order
  f_dup_plain="$(jq -n -c --arg id "$id3" '{finding_id: $id, severity: "Critical", title: "Guest reads the export", path: "src/A.php", line: 10, problem: "p", impact: "i", fix: "f"}')"
  f_dup_flag="$(jq -n -c --arg id "$id3" '{finding_id: $id, severity: "Critical", title: "Guest reads the export", path: "src/A.php", line: 10, problem: "p2", impact: "i2", fix: "f2", do_not_file_publicly: true}')"
  for dup_order in "$f_dup_plain,$f_dup_flag" "$f_dup_flag,$f_dup_plain"; do
    GH_PRIVATE_VALUE=false run_post "[$dup_order,$f_mod]"
    check "two entries of one id on one path and line are withheld whichever of them carries the flag: ${dup_order:0:60}" \
      "$([[ $rc -eq 0 ]] && out_has "(.withheld | length) == 1 and .withheld[0].finding_id == \"$id3\" and (.listed | length) == 1" \
        && review_has "(has(\"comments\") | not) and (.body | contains(\"$id3\") | not)" \
        && review_has '.body | (contains("Guest reads the export") | not) and contains("<strong>Actionable comments (1)</strong>")' && echo yes || echo no)"
  done
  f_dup_other="$(jq -n -c --arg id "$id3" '{finding_id: $id, severity: "Critical", title: "Admin token leaks", path: "src/A.php", line: 10, problem: "p2", impact: "i2", fix: "f2", do_not_file_publicly: true}')"
  jq -c '.tldr = "The change stops the admin token leaks."' "$tmp/walk.json" >"$tmp/walk-dup.json"
  WALK_FILE="$tmp/walk-dup.json" GH_PRIVATE_VALUE=false run_post "[$f_dup_plain,$f_dup_other]"
  check 'the title of a dropped duplicate of a withheld id is scanned too' \
    "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q "names the withheld finding(s) $id3" "$tmp/stderr" && echo yes || echo no)"
}

# A failed write, an invalid input, a forged marker, suggested code, and resolve.
# Reads the helpers and counters of self_test, which calls it.
self_test_failures() {
  # 9. a failed write exits 3 and leaves a note line, never an external-write line
  run_post "[$f_in]" GH_POST_FAILS=1
  check 'a failed review request exits 3' "$([[ $rc -eq 3 ]] && echo yes || echo no)"
  check 'a failed review request leaves a note line' "$([[ "$(grep -c '|note|' "$tmp/ledger.audit")" == "1" && "$(grep -c '|external-write|' "$tmp/ledger.audit")" == "0" ]] && echo yes || echo no)"

  # 10. an invalid document, walkthrough, or record publishes nothing
  META_FILE="$tmp/meta-bad.md" run_post "[$f_in]"
  check 'a record that ai-review-engine check-header refuses publishes nothing' "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q 'refused by ai-review-engine check-header' "$tmp/stderr" && echo yes || echo no)"
  META_FILE="$tmp/does-not-exist.md" run_post "[$f_in]"
  check 'a missing record publishes nothing' "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && echo yes || echo no)"
  META_FILE="$tmp/meta-norisk.md" run_post "[$f_in]"
  check 'a record with no Merge risk line publishes nothing' "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q 'Merge Risk block could not be read' "$tmp/stderr" && echo yes || echo no)"
  META_FILE="$tmp/meta-self-review.md" run_post "[$f_in]"
  check 'a review the session wrote itself says so in the visible body, under the summary' \
    "$([[ $rc -eq 0 ]] && visible_of | grep -xF >/dev/null '**Review independence:** not independent — helper agents are forbidden for this project' && yes_if review_has '.body | index("**Review independence:** not independent") < index("Merge Risk:</strong>")' || echo no)"
  META_FILE="$tmp/meta-self-review-forged.md" run_post "[$f_in]"
  check 'a record with another Review independence line publishes nothing' "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q 'Review independence line' "$tmp/stderr" && echo yes || echo no)"
  run_post "[$f_in]"
  check 'a review with no Review independence line shows none' "$([[ $rc -eq 0 ]] && ! visible_of | grep -F >/dev/null 'Review independence' && echo yes || echo no)"
  META_FILE="$tmp/meta-history-in-header.md" run_post "[$f_in]"
  check 'a full-review record with the history-exposure line in the header block publishes nothing' "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q 'reads as a focused record' "$tmp/stderr" && echo yes || echo no)"
  META_FILE="$tmp/meta-history-in-body.md" run_post "[$f_in]"
  check 'a full-review record with the history-exposure line in the body publishes' "$([[ $rc -eq 0 && -s "$tmp/review.calls" ]] && echo yes || echo no)"
  META_FILE="$tmp/meta-focused.md" run_post "[$f_in]"
  check 'the canonical focused-scope record of a focused tooling merge run publishes' "$([[ $rc -eq 0 && -s "$tmp/review.calls" ]] && echo yes || echo no)"
  META_FILE="$tmp/meta-focused-other.md" run_post "[$f_in]"
  check 'a focused-scope line with another value publishes nothing' "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q 'reads as a focused record' "$tmp/stderr" && echo yes || echo no)"
  META_FILE="$tmp/meta-suggestion.md" run_post "[$f_in]"
  check 'a record that holds a suggestion block publishes nothing' "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q 'holds a suggestion block' "$tmp/stderr" && echo yes || echo no)"
  META_FILE="$tmp/meta-walk-blocked.md" run_post "[$f_in]"
  check 'a record whose interactive testing rows are all Blocked publishes nothing' "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q 'interactive testing scenario that is Blocked' "$tmp/stderr" && echo yes || echo no)"
  META_FILE="$tmp/meta-walk-ran.md" run_post "[$f_in]"
  check 'a record whose interactive testing ran every scenario is published' "$([[ $rc -eq 0 && "$(wc -l <"$tmp/review.calls" | tr -d ' ')" == "1" ]] && echo yes || echo no)"
  META_FILE="$tmp/meta-walk-met-blocked.md" run_post "[$f_in]"
  check 'a record whose interactive testing has a Met row beside a Blocked row publishes nothing' "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q 'interactive testing scenario that is Blocked' "$tmp/stderr" && echo yes || echo no)"
  META_FILE="$tmp/meta-walk-failed-blocked.md" run_post "[$f_in]"
  check 'a record whose interactive testing has a Failed row beside a Blocked row publishes nothing' "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q 'interactive testing scenario that is Blocked' "$tmp/stderr" && echo yes || echo no)"
  META_FILE="$tmp/meta-walk-passed-blocked.md" run_post "[$f_in]"
  check 'a record whose interactive testing has a Passed row beside a Blocked row publishes nothing' "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q 'interactive testing scenario that is Blocked' "$tmp/stderr" && echo yes || echo no)"
  META_FILE="$tmp/meta-walk-passed.md" POST_SCENARIO_PLAN="$tmp/scenario-plan.json" POST_SCENARIO_REPORT="$tmp/scenario-report.json" run_post "[$f_in]"
  check 'a complete accepted scenario report is visibly rendered before the hidden record' "$(yes_if jq -e '(.body | split("<!-- cr-review-meta")[0] | contains("<strong>Interactive testing</strong>") and contains("| Open the page | Passed | The page opens. |"))' "$tmp/review.json")"
  local real_jq
  real_jq="$(command -v jq)"
  mkdir "$tmp/projection-bin"
  cat >"$tmp/projection-bin/jq" <<'STUB'
#!/usr/bin/env bash
set -euo pipefail
if [[ "${1:-}" == -nr && "${2:-}" == --slurpfile && "${3:-}" == text ]]; then
  cp "$4" "$SCENARIO_PROJECTION"
fi
exec "$REAL_JQ" "$@"
STUB
  chmod +x "$tmp/projection-bin/jq"
  PATH="$tmp/projection-bin:$PATH" REAL_JQ="$real_jq" SCENARIO_PROJECTION="$tmp/scenario-projection.json" \
    META_FILE="$tmp/meta-walk-exception.md" POST_SCENARIO_PLAN="$tmp/scenario-plan.json" POST_SCENARIO_REPORT="$tmp/scenario-report-exception.json" run_post "[$f_in]"
  check 'a concrete accepted local limitation is visible in the verdict and the scenario rows before the hidden record' "$(yes_if jq -e '(.body | split("<!-- cr-review-meta")[0] | contains("Interactive testing has a local exception: Save the form — The local provider callback cannot start.") and contains("Not verified") and contains("Local limitation: The local provider callback cannot start.") and contains("Unavailable prerequisite: provider callback service."))' "$tmp/review.json")"
  check 'the publication check receives the scenario text, verdict, observation and local reason' "$([[ $rc -eq 0 ]] && yes_if jq -e '
    index("Save the form") != null and index("Not verified") != null
    and index("The local provider callback cannot start.") != null
    and any(.[]; startswith("The form remains visibly unverified. Local limitation: "))
  ' "$tmp/scenario-projection.json" || echo no)"
  jq --arg stale 2222222222222222222222222222222222222222 '.head = $stale' "$tmp/scenario-plan.json" >"$tmp/scenario-stale-plan.json"
  jq --arg stale 2222222222222222222222222222222222222222 '.head = $stale' "$tmp/scenario-report.json" >"$tmp/scenario-stale-report.json"
  META_FILE="$tmp/meta-walk-passed.md" POST_SCENARIO_PLAN="$tmp/scenario-stale-plan.json" POST_SCENARIO_REPORT="$tmp/scenario-stale-report.json" run_post "[$f_in]"
  check 'a mutually consistent scenario pair for a different commit publishes nothing' "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q 'accepted scenario head does not match the publication head' "$tmp/stderr" && echo yes || echo no)"
  sed '/| Save the form |/d' "$tmp/meta-walk-passed.md" >"$tmp/meta-walk-omitted.md"
  META_FILE="$tmp/meta-walk-omitted.md" POST_SCENARIO_PLAN="$tmp/scenario-plan.json" POST_SCENARIO_REPORT="$tmp/scenario-report.json" run_post "[$f_in]"
  check 'an outgoing record that omits an accepted scenario publishes nothing' "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q 'does not match the accepted scenario report' "$tmp/stderr" && echo yes || echo no)"
  sed 's/The form saves./The form has changed./' "$tmp/meta-walk-passed.md" >"$tmp/meta-walk-mutated.md"
  META_FILE="$tmp/meta-walk-mutated.md" POST_SCENARIO_PLAN="$tmp/scenario-plan.json" POST_SCENARIO_REPORT="$tmp/scenario-report.json" run_post "[$f_in]"
  check 'an outgoing record that mutates an accepted scenario publishes nothing' "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q 'does not match the accepted scenario report' "$tmp/stderr" && echo yes || echo no)"
  META_FILE="$tmp/meta.md" POST_SCENARIO_PLAN='' POST_SCENARIO_REPORT=''
  jq -c '. + [{filename: "tests/Feature/ATest.php"}]' "$tmp/files.json" >"$tmp/files.with-test.json"
  jq -c '.areas += [{layer: "Tests", files: ["tests/Feature/ATest.php"], summary: "The happy path."}]' "$tmp/walk.json" >"$tmp/walk-test-row.json"
  GH_FILES_FILE="$tmp/files.with-test.json" WALK_FILE="$tmp/walk-test-row.json" run_post "[$f_in]"
  check 'a walkthrough row that names a test file is refused and nothing is posted' "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q 'names a test file' "$tmp/stderr" && echo yes || echo no)"
  GH_FILES_FILE="$tmp/files.with-test.json" run_post "[$f_in]"
  check 'a walkthrough with no test file is published for a pull request that changes a test too' "$([[ $rc -eq 0 ]] && echo yes || echo no)"
  printf '[{"filename":"tests/Feature/ATest.php","patch":"@@ -1 +1 @@\\n+x"}]' >"$tmp/files.only-test.json"
  jq -c '.areas = [{layer: "Tests", files: ["tests/Feature/ATest.php"], summary: "The happy path."}]' "$tmp/walk.json" >"$tmp/walk-only-test.json"
  GH_FILES_FILE="$tmp/files.only-test.json" WALK_FILE="$tmp/walk-only-test.json" run_post "[]"
  check 'a pull request that changes only tests may list its test files' "$([[ $rc -eq 0 ]] && echo yes || echo no)"
  printf '[{"filename":"tests/Feature/ATest.php","patch":"@@ -1 +1 @@\\n+x"},{"filename":"phpunit.xml","patch":"@@ -1 +1 @@\\n+x"}]' >"$tmp/files.tests-and-config.json"
  GH_FILES_FILE="$tmp/files.tests-and-config.json" WALK_FILE="$tmp/walk-only-test.json" run_post "[]"
  check 'a pull request that changes tests and phpunit.xml only is a tests-only pull request, as ai-agent-router grades it' "$([[ $rc -eq 0 ]] && echo yes || echo no)"
  # 10b. a walkthrough with since covers the changes since the previous published review only
  local since_sha="cccccccccccccccccccccccccccccccccccccccc"
  printf '{"status":"ahead","files":[{"filename":"src/A.php"}]}' >"$tmp/compare.ahead"
  printf '{"status":"diverged","files":[{"filename":"src/A.php"}]}' >"$tmp/compare.diverged"
  printf '{"status":"ahead","files":[{"filename":"tests/Feature/ATest.php"}]}' >"$tmp/compare.only-test"
  jq -c --arg s "$since_sha" '.since = $s' "$tmp/walk.json" >"$tmp/walk-since.json"
  WALK_FILE="$tmp/walk-since.json" run_post "[]"
  check 'a walkthrough with since is published and its summary names the earlier commit' "$([[ $rc -eq 0 ]] && yes_if jq -e '.body | contains("<summary><strong>Walkthrough</strong> · since <code>ccccccc</code></summary>")' "$tmp/review.json" || echo no)"
  WALK_FILE="$tmp/walk.json" run_post "[]"
  check 'a walkthrough without since shows no since in its summary' "$([[ $rc -eq 0 ]] && yes_if jq -e '.body | contains("<summary><strong>Walkthrough</strong></summary>")' "$tmp/review.json" || echo no)"
  GH_FILES_FILE="$tmp/files.with-test.json" GH_COMPARE_FILE="$tmp/compare.ahead" WALK_FILE="$(jq -c --arg s "$since_sha" '.since = $s | .areas = [{layer: "Tests", files: ["tests/Feature/ATest.php"], summary: "s"}]' "$tmp/walk.json" >"$tmp/walk-since-test.json" && echo "$tmp/walk-since-test.json")" run_post "[]"
  check 'a walkthrough with since may not name a file the changes since that commit do not touch' "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q 'reviewed changes do not touch' "$tmp/stderr" && echo yes || echo no)"
  GH_FILES_FILE="$tmp/files.with-test.json" GH_COMPARE_FILE="$tmp/compare.only-test" WALK_FILE="$tmp/walk-since-test.json" run_post "[]"
  check 'changes since the earlier commit that touch only tests may list their test files' "$([[ $rc -eq 0 ]] && echo yes || echo no)"
  printf '{"status":"ahead","files":[{"filename":"src/A.php"},{"filename":"src/Merged.php"}]}' >"$tmp/compare.merged-in"
  jq -c --arg s "$since_sha" '.since = $s | .areas = [{layer: "Source", files: ["src/Merged.php"], summary: "s"}]' "$tmp/walk.json" >"$tmp/walk-since-merged.json"
  GH_COMPARE_FILE="$tmp/compare.merged-in" WALK_FILE="$tmp/walk-since-merged.json" run_post "[]"
  check 'a walkthrough with since may not name a file of the compare that is no file of the pull request' "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q 'reviewed changes do not touch' "$tmp/stderr" && echo yes || echo no)"
  GH_COMPARE_FILE="$tmp/compare.diverged" WALK_FILE="$tmp/walk-since.json" run_post "[]"
  check 'a since that is not an earlier commit of the head is refused and nothing is posted' "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q 'is not an earlier commit of the head' "$tmp/stderr" && echo yes || echo no)"
  WALK_FILE="$tmp/walk-since.json" run_post "[]" GH_COMPARE_FAILS=1
  check 'a failed compare lookup exits 3 and posts nothing' "$([[ $rc -eq 3 && ! -s "$tmp/review.calls" ]] && echo yes || echo no)"
  jq -c '.since = "abc"' "$tmp/walk.json" >"$tmp/walk-since-bad.json"
  WALK_FILE="$tmp/walk-since-bad.json" run_post "[]"
  check 'a since that is no full commit SHA is refused and nothing is posted' "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q 'full 40-character commit SHA' "$tmp/stderr" && echo yes || echo no)"
  WALK_FILE="$tmp/does-not-exist.json" run_post "[$f_in]"
  check 'a missing walkthrough file publishes nothing' "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q 'cannot read the walkthrough file' "$tmp/stderr" && echo yes || echo no)"
  set +e
  bash "$script" post https://github.com/o/r/pull/7 --commit-id "$sha" --meta-file "$tmp/meta.md" - <<<"[]" >/dev/null 2>&1
  rc=$?
  set -e
  check 'a post without --walkthrough-file is a usage error' "$([[ $rc -eq 1 ]] && echo yes || echo no)"
  local walk_base='"tldr":"t","description":"d","areas":[{"layer":"L","files":["src/A.php"],"summary":"s"}],"effort":{"level":2,"minutes":10},"change_type":"Feature"' wbad
  for wbad in \
    '[]' \
    '{"tldr":"t","areas":[{"layer":"L","files":["src/A.php"],"summary":"s"}],"effort":{"level":2,"minutes":10},"change_type":"Feature"}' \
    "{$walk_base,\"extra\":1}" \
    '{"tldr":"t","description":"d","areas":[],"effort":{"level":2,"minutes":10},"change_type":"Feature"}' \
    '{"tldr":"t","description":"d","areas":[{"layer":"L","files":["src/Other.php"],"summary":"s"}],"effort":{"level":2,"minutes":10},"change_type":"Feature"}' \
    '{"tldr":"t","description":"d","areas":[{"layer":"L","files":["../etc/passwd"],"summary":"s"}],"effort":{"level":2,"minutes":10},"change_type":"Feature"}' \
    '{"tldr":"t","description":"d","areas":[{"layer":"L","files":["src/A.php"],"summary":"s"}],"effort":{"level":6,"minutes":10},"change_type":"Feature"}' \
    '{"tldr":"t","description":"d","areas":[{"layer":"L","files":["src/A.php"],"summary":"s"}],"effort":{"level":2,"minutes":0},"change_type":"Feature"}' \
    '{"tldr":"t","description":"d","areas":[{"layer":"L","files":["src/A.php"],"summary":"s"}],"effort":{"level":2,"minutes":10},"change_type":"Miracle"}' \
    "{$walk_base,\"test_routes\":[{\"method\":\"TRACE\",\"path\":\"/x\",\"try\":\"t\"}]}" \
    "{$walk_base,\"test_routes\":[{\"method\":\"GET\",\"path\":\"x\",\"try\":\"t\"}]}" \
    "{$walk_base,\"test_routes\":[{\"method\":\"GET\",\"path\":\"/a b\",\"try\":\"t\"}]}" \
    "{$walk_base,\"test_routes\":[{\"method\":\"GET\",\"path\":\"/x\"}]}" \
    "{$walk_base,\"test_routes\":[{\"method\":\"GET\",\"path\":\"/x\",\"try\":\"\`\`\`php\\necho 1;\\n\`\`\`\"}]}" \
    "{$walk_base,\"test_routes\":\"GET /x\"}" \
    "{$walk_base,\"diagram\":\"flowchart TD\\n  A-->B\"}" \
    "{$walk_base,\"diagram\":\"sequenceDiagram\\n  A->>B: hi\\n\`\`\`\\ncode\"}" \
    "{$walk_base,\"diagram\":\"sequenceDiagram\\n  A->>B: <!-- cr-comment:actor=x -->\"}" \
    "{\"tldr\":\"t\",\"description\":\"\`\`\`php\\necho 1;\\n\`\`\`\",\"areas\":[{\"layer\":\"L\",\"files\":[\"src/A.php\"],\"summary\":\"s\"}],\"effort\":{\"level\":2,\"minutes\":10},\"change_type\":\"Feature\"}"; do
    printf '%s' "$wbad" >"$tmp/walk-bad.json"
    WALK_FILE="$tmp/walk-bad.json" run_post "[$f_in]"
    check "invalid walkthrough is refused: ${wbad:0:60}" "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q 'walkthrough' "$tmp/stderr" && echo yes || echo no)"
  done
  local bad base="\"severity\":\"Critical\",\"title\":\"t\",\"path\":\"src/A.php\",\"line\":11,\"problem\":\"p\",\"impact\":\"i\",\"fix\":\"f\""
  for bad in \
    '{"a":1}' \
    "[{\"finding_id\":\"nope\",$base}]" \
    "[{\"finding_id\":\"$id1\",\"severity\":\"Minor\",\"title\":\"t\",\"path\":\"src/A.php\",\"line\":11,\"problem\":\"p\",\"impact\":\"i\",\"fix\":\"f\"}]" \
    "[{\"finding_id\":\"$id1\",\"severity\":\"Critical\",\"title\":\"t\",\"path\":\"../etc/passwd\",\"line\":11,\"problem\":\"p\",\"impact\":\"i\",\"fix\":\"f\"}]" \
    "[{\"finding_id\":\"$id1\",$base,\"start_line\":11}]" \
    "[{\"finding_id\":\"$id1\",$base,\"extra\":1}]" \
    "[{\"finding_id\":\"$id1\",\"severity\":\"Critical\",\"title\":\"t\",\"path\":\"src/A.php\",\"line\":11,\"problem\":\"p\",\"fix\":\"f\"}]" \
    "[{\"finding_id\":\"$id1\",\"severity\":\"Critical\",\"title\":\"t\",\"path\":\"src/A.php\",\"line\":11,\"problem\":\"p\",\"impact\":\"i\"}]" \
    "[{\"finding_id\":\"$id1\",\"severity\":\"Critical\",\"title\":\"t\",\"path\":\"src/A.php\",\"problem\":\"p\",\"impact\":\"i\",\"fix\":\"f\"}]" \
    "[{\"finding_id\":\"$id1\",$base,\"kind\":\"dry\",\"existing\":\"src/B.php:4\"}]" \
    "[{\"finding_id\":\"$id1\",\"severity\":\"Moderate\",\"title\":\"t\",\"path\":\"src/A.php\",\"line\":11,\"problem\":\"p\",\"kind\":\"dry\"}]" \
    "[{\"finding_id\":\"$id1\",\"severity\":\"Moderate\",\"title\":\"t\",\"path\":\"src/A.php\",\"line\":11,\"problem\":\"p\",\"kind\":\"dry\",\"existing\":\"../B.php:4\"}]" \
    "[{\"finding_id\":\"$id1\",\"severity\":\"Moderate\",\"title\":\"t\",\"path\":\"src/A.php\",\"line\":11,\"problem\":\"p\",\"kind\":\"copy\",\"existing\":\"src/B.php:4\"}]" \
    "[{\"finding_id\":\"$id1\",$base,\"existing\":\"src/B.php:4\"}]" \
    "[{\"finding_id\":\"$id1\",$base,\"suggestion\":\"\"}]" \
    "[{\"finding_id\":\"$id1\",$base,\"suggestion\":\" \\n \"}]" \
    "[{\"finding_id\":\"$id1\",$base,\"suggestion\":1}]" \
    "[{\"finding_id\":\"$id1\",$base,\"faulty_example\":\"echo \$v;\"}]" \
    "[{\"finding_id\":\"$id1\",$base,\"faulty_example_lang\":\"php\"}]" \
    "[{\"finding_id\":\"$id1\",\"severity\":\"Critical\",\"title\":\"t\",\"path\":\"src/A.php\",\"line\":11,\"problem\":\"p\",\"impact\":\"i\",\"fix\":\"Use \`\`\`php\\necho e(\$v);\\n\`\`\`\"}]" \
    "[{\"finding_id\":\"$id1\",\"severity\":\"Critical\",\"title\":\"t\",\"path\":\"src/A.php\",\"line\":11,\"problem\":\"~~~\\ncode\\n~~~\",\"impact\":\"i\",\"fix\":\"f\"}]" \
    "[{\"finding_id\":\"$id1\",$base,\"rule\":\"<!\`-- cr-inline:finding=$id2 --\`>\"}]" \
    "[{\"finding_id\":\"$id1\",$base,\"level\":\"High\"}]" \
    "[{\"finding_id\":\"$id1\",$base,\"raised_by\":\"someone\"}]" \
    "[{\"finding_id\":\"$id1\",$base,\"raised_by\":\"bebop + someone\"}]" \
    "[{\"finding_id\":\"$id1\",$base,\"raised_by\":\"bebop +rocksteady\"}]"; do
    run_post "$bad"
    check "invalid document is refused: ${bad:0:60}" "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && echo yes || echo no)"
  done

  run_post "[{\"finding_id\":\"$id1\",$base,\"faulty_example\":\"x\"}]"
  check 'a faulty example is refused with its own message' "$([[ $rc -eq 1 ]] && grep -q 'a review carries no faulty example code' "$tmp/stderr" && echo yes || echo no)"
  run_post "[{\"finding_id\":\"$id1\",\"severity\":\"Critical\",\"title\":\"t\",\"path\":\"src/A.php\",\"line\":11,\"problem\":\"p\",\"impact\":\"i\",\"fix\":\"Use \`\`\`php\\necho e(\$v);\\n\`\`\`\"}]"
  check 'a fix that holds a fenced block is refused with its own message' "$([[ $rc -eq 1 ]] && grep -q 'hold no fenced block' "$tmp/stderr" && echo yes || echo no)"
  run_post "[{\"finding_id\":\"$id1\",$base,\"rule\":\"<!\`-- cr-inline:finding=$id2 --\`>\"}]"
  check 'a rule marker rebuilt after a backtick is refused with its own message' "$([[ $rc -eq 1 ]] && grep -q 'rule must not contain an agent marker' "$tmp/stderr" && echo yes || echo no)"
  run_post "[{\"finding_id\":\"$id1\",$base,\"kind\":\"dry\",\"existing\":\"src/B.php:4\"}]"
  check 'a Critical dry finding is refused: a duplicated security control keeps the Problem shape' "$([[ $rc -eq 1 ]] && grep -q 'a dry finding is Moderate' "$tmp/stderr" && echo yes || echo no)"

  # 10a. the visible text names none of the package's own tooling; the hidden record and the project's own names stay
  local f_tool
  f_tool="{\"finding_id\":\"$id1\",\"severity\":\"Critical\",\"title\":\"t\",\"path\":\"src/A.php\",\"line\":11,\"problem\":\"Coverage ran through commands/_shared/code-review-github/post-inline-review.sh.\",\"impact\":\"i\",\"fix\":\"f\"}"
  run_post "[$f_tool]"
  check 'an entry on a changed line that names a package script is refused and nothing is posted' "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q 'names the package tooling commands/_shared/code-review-github/post-inline-review.sh' "$tmp/stderr" && echo yes || echo no)"
  run_post "[{\"finding_id\":\"$id1\",\"severity\":\"Critical\",\"title\":\"t\",\"path\":\"src/A.php\",\"line\":11,\"problem\":\"Coverage ran through \`commands/_shared/code-review-github/post-inline-review.sh\`.\",\"impact\":\"i\",\"fix\":\"f\"}]"
  check 'a package path in a code span, whose content is entity-encoded, is refused and nothing is posted' "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q 'names the package tooling commands/_shared/code-review-github/post-inline-review.sh' "$tmp/stderr" && echo yes || echo no)"
  run_post "[{\"finding_id\":\"$id2\",\"severity\":\"Moderate\",\"title\":\"t\",\"path\":\"src/A.php\",\"line\":100,\"problem\":\"The state of public-files-scan.sh is wrong.\",\"impact\":\"i\",\"fix\":\"f\"}]"
  check 'an Actionable comments entry that names a package script is refused and nothing is posted' "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q 'names the package tooling public-files-scan.sh' "$tmp/stderr" && echo yes || echo no)"
  run_post "[{\"finding_id\":\"$id2\",\"severity\":\"Moderate\",\"title\":\"t\",\"path\":\"src/A.php\",\"line\":100,\"problem\":\"p\",\"impact\":\"i\",\"fix\":\"Run post-inline-review.sh again.\"}]"
  check 'a Fix sentence that names a package script is refused and nothing is posted' "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q 'names the package tooling post-inline-review.sh' "$tmp/stderr" && echo yes || echo no)"
  printf '{"tldr":"t","description":"The change reruns public-files-scan.sh.","areas":[{"layer":"L","files":["src/A.php"],"summary":"s"}],"effort":{"level":2,"minutes":10},"change_type":"Chore"}' >"$tmp/walk-tool.json"
  WALK_FILE="$tmp/walk-tool.json" run_post '[]'
  check 'a Walkthrough that names a package script is refused and nothing is posted' "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q 'names the package tooling public-files-scan.sh' "$tmp/stderr" && echo yes || echo no)"
  sed 's/The change adds a sign-in path/The change reruns post-inline-review.sh and adds a sign-in path/' "$tmp/meta.md" >"$tmp/meta-risk-tool.md"
  META_FILE="$tmp/meta-risk-tool.md" run_post '[]'
  check 'a Merge Risk sentence that names a package script is refused and nothing is posted' "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q 'names the package tooling post-inline-review.sh' "$tmp/stderr" && echo yes || echo no)"
  GH_TREE_FILE="$tmp/tree.package" run_post "[$f_tool]"
  check 'a script name that the reviewed repository holds is the project own and is posted' "$([[ $rc -eq 0 ]] && review_has '.body | contains("commands/_shared/code-review-github/post-inline-review.sh")' && echo yes || echo no)"
  printf '[{"filename":"src/A.php","patch":"@@ -9,2 +9,4 @@ class A\\n ctx9\\n+$p = \x27.claude/run/state.json\x27;\\n+add11\\n ctx12"}]' >"$tmp/files.diff-name"
  run_post "[{\"finding_id\":\"$id1\",\"severity\":\"Critical\",\"title\":\"t\",\"path\":\"src/A.php\",\"line\":10,\"problem\":\"The line writes .claude/run/state.json.\",\"impact\":\"i\",\"fix\":\"f\"}]"
  check 'an installed-directory name of the package is refused when no changed line carries it' "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q 'names the package tooling .claude/run/state.json' "$tmp/stderr" && echo yes || echo no)"
  GH_FILES_FILE="$tmp/files.diff-name" run_post "[{\"finding_id\":\"$id1\",\"severity\":\"Critical\",\"title\":\"t\",\"path\":\"src/A.php\",\"line\":10,\"problem\":\"The line writes .claude/run/state.json.\",\"impact\":\"i\",\"fix\":\"f\"}]"
  check 'a name that a changed line carries is the project own text and is posted' "$([[ $rc -eq 0 ]] && review_has '.body | contains(".claude/run/state.json")' && echo yes || echo no)"
  run_post "[{\"finding_id\":\"$id1\",\"severity\":\"Critical\",\"title\":\"t\",\"path\":\"src/A.php\",\"line\":11,\"problem\":\"The project test suite (vendor/bin/pest) misses src/A.php:11.\",\"impact\":\"i\",\"fix\":\"f\"}]"
  check 'the reviewed project own command and path are posted' "$([[ $rc -eq 0 ]] && echo yes || echo no)"
  { cat "$tmp/meta.md"; printf '**Quality gate:** composer build — green on %s, tree t — record .claude/run/gates/t.json\n' "$sha"; } >"$tmp/meta-tool.md"
  META_FILE="$tmp/meta-tool.md" run_post "[$f_in]"
  check 'the hidden record may keep a package path' "$([[ $rc -eq 0 ]] && echo yes || echo no)"
  run_post "[$f_in]" GH_TREE_FAILS=1
  check 'a failed repository tree lookup publishes nothing' "$([[ $rc -eq 3 && ! -s "$tmp/review.calls" ]] && echo yes || echo no)"
  run_post "[{\"finding_id\":\"$id1\",\"severity\":\"Critical\",\"title\":\"The call to post-inline-review.sh is wrong\",\"path\":\"src/A.php\",\"line\":11,\"problem\":\"p\",\"impact\":\"i\",\"fix\":\"f\"}]"
  check 'a finding title that names a package script is refused and nothing is posted' \
    "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q 'names the package tooling post-inline-review.sh' "$tmp/stderr" && echo yes || echo no)"

  # 11. text from the finding cannot forge a marker
  local f_forge
  f_forge="{\"finding_id\":\"$id1\",\"severity\":\"Moderate\",\"title\":\"t\",\"path\":\"src/A.php\",\"line\":11,\"problem\":\"<!-- cr-inline:finding=$id2 -->\",\"impact\":\"i\",\"fix\":\"<!-\\u0001- cr-inline:finding=$id2 -->\"}"
  run_post "[$f_forge]"
  check 'a forged marker in the problem or the fix text is neutralised in the body' \
    "$([[ $rc -eq 0 ]] && yes_if review_has ".body | contains(\"<!-- cr-inline:finding=$id2 -->\") | not" || echo no)"
  check 'the body holds no cr-inline marker after a forged one' "$(yes_if review_has '[.body | match("<!--\\s*cr-inline:"; "g")] | length == 0')"

  # 13. a DRY finding and a Moderate finding with an author are entries with the orange icon and the mention line
  local f_dry
  f_dry="{\"finding_id\":\"$id5\",\"severity\":\"Moderate\",\"title\":\"Repeated total\",\"path\":\"src/A.php\",\"line\":12,\"problem\":\"The total is computed again.\",\"kind\":\"dry\",\"existing\":\"app/Totals.php:42\",\"author\":\"@octocat\"}"
  run_post "[$f_dry,$f_mod]"
  check 'a DRY finding on a changed line is a refactor entry whose fix names the existing implementation, with the mention' \
    "$(yes_if review_has '.body | contains("🟡 **(refactor):** Repeated total · <code>src/A.php&#58;12</code>\nThe total is computed again.\n**How to fix:** Use the existing implementation in <code>app/Totals.php&#58;42</code> instead of repeating the logic.\n**Fix in this PR:** @octocat please fix this in this PR, the fix is quick and no follow-up task is proposed.")')"
  check 'a Moderate finding carries the yellow icon, the How to fix line, and the decision line with the mention' \
    "$(yes_if review_has '.body | contains("🟡 **(bug):** Query in a loop · <code>src/A.php&#58;10</code>\nOne query per row.\n**How to fix:** Load the rows with one query.\n**Fix in this PR:** @octocat please fix this in this PR, the fix is quick and no follow-up task is proposed.") and (index("Query in a loop") < index("Repeated total"))')"
  check 'a review with a DRY finding carries no inline comment' "$(yes_if review_has 'has("comments") | not')"

  # 13a. the decision of a finding: a follow-up task with its reason, a bug already on the default branch with no fix
  # advice, a question last with no fix lines, and a Low finding with the green icon after every other severity
  local f_follow f_master f_question f_low
  f_follow="{\"finding_id\":\"$id2\",\"severity\":\"Moderate\",\"title\":\"Slow import\",\"path\":\"src/A.php\",\"line\":20,\"problem\":\"The import reads every row.\",\"impact\":\"i\",\"fix\":\"Read the rows in chunks.\",\"type\":\"performance\",\"author\":\"@octocat\",\"decision\":\"follow-up\",\"follow_up_reason\":\"The rewrite of the import takes longer\"}"
  f_master="{\"finding_id\":\"$id3\",\"severity\":\"Critical\",\"title\":\"Old rounding\",\"path\":\"src/A.php\",\"line\":5,\"problem\":\"The total is rounded twice.\",\"impact\":\"i\",\"decision\":\"on-default-branch\",\"author\":\"@octocat\"}"
  f_question="{\"finding_id\":\"$id4\",\"severity\":\"Moderate\",\"title\":\"Keep the old export?\",\"problem\":\"The assignment does not say whether the old export stays.\",\"impact\":\"i\",\"type\":\"question\",\"author\":\"@octocat\"}"
  f_low="{\"finding_id\":\"$id5\",\"severity\":\"Moderate\",\"level\":\"Low\",\"title\":\"Long name\",\"path\":\"src/A.php\",\"line\":7,\"problem\":\"The name repeats its class.\",\"impact\":\"i\",\"fix\":\"Shorten the name.\",\"type\":\"refactor\",\"author\":\"@octocat\"}"
  run_post "[$f_question,$f_low,$f_follow,$f_master,$f_mod]"
  check 'a follow-up finding carries its reason, mentions nobody, and keeps its How to fix line' \
    "$([[ $rc -eq 0 ]] && yes_if review_has '.body | contains("🟡 **(performance):** Slow import · <code>src/A.php&#58;20</code>\nThe import reads every row.\n**How to fix:** Read the rows in chunks.\n**Follow-up task:** The rewrite of the import takes longer. I am not creating the task yet, I will create it when it is needed.\n")' || echo no)"
  check 'a bug already on the default branch has only the follow-up line, with no fix advice and no mention' \
    "$(yes_if review_has '.body | contains("🔴 **(bug):** Old rounding · <code>src/A.php&#58;5</code>\nThe total is rounded twice.\n**Follow-up task:** the bug already exists on the default branch, I propose to handle it separately. I am not creating the task yet, I will create it when it is needed.\n")')"
  check 'a question has the info icon and no fix or decision line' \
    "$(yes_if review_has '.body | contains("ℹ️ **(question):** Keep the old export?\nThe assignment does not say whether the old export stays.\n\n</dd>")')"
  check 'a Low finding has the green icon' "$(yes_if review_has '.body | contains("🟢 **(refactor):** Long name · <code>src/A.php&#58;7</code>")')"
  check 'the entries follow the severity order, Low after Moderate, and the question last' \
    "$(yes_if review_has '.body | (index("Old rounding") < index("Query in a loop")) and (index("Query in a loop") < index("Slow import")) and (index("Slow import") < index("Long name")) and (index("Long name") < index("Keep the old export?"))')"
  check 'the opening paragraph counts the points to fix, the question, and the follow-up tasks' \
    "$(yes_if review_has '.body | startswith("Before the merge, two points to fix and one question to confirm remain. @octocat please fix the two points marked “Fix in this PR”. The question below needs a human decision. I propose two points as follow-up tasks. 👍\n\n")')"
  check 'the Actionable comments count every listed finding, the question included' "$(yes_if review_has '.body | contains("<strong>Actionable comments (5)</strong>")')"
  local dbad
  for dbad in '.decision = "later"' '.decision = "follow-up"' '.follow_up_reason = "x"' '.decision = "follow-up" | .follow_up_reason = "@octocat takes it"' \
    '.type = "question" | .decision = "fix"' '.type = "question" | .suggestion = "x();"' '.decision = "on-default-branch" | .suggestion = "x();"' '.type = "chore"'; do
    run_post "[$(jq -c "$dbad" <<<"$f_mod")]"
    check "an invalid decision is refused: $dbad" "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && echo yes || echo no)"
  done
  local fbad
  for fbad in '.severity = "Critical"' '.type = "security"' '.security_assessment = "Untrusted data: the token."'; do
    run_post "[$(jq -c "$fbad | .decision = \"follow-up\" | .follow_up_reason = \"It takes longer.\"" <<<"$f_mod")]"
    check "a Critical or security finding never becomes a follow-up task: $fbad" \
      "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q 'never becomes a follow-up task' "$tmp/stderr" && echo yes || echo no)"
  done

  # 13b. a withheld finding never lets the opening paragraph say that nothing is left, and the tested sentence closes it
  local f_wh_only
  f_wh_only="{\"finding_id\":\"$id3\",\"severity\":\"Critical\",\"title\":\"Hard-coded token\",\"path\":\"src/A.php\",\"line\":10,\"problem\":\"p\",\"impact\":\"i\",\"fix\":\"f\",\"do_not_file_publicly\":true}"
  GH_PRIVATE_VALUE=false run_post "[$f_wh_only]"
  check 'a round whose only finding is withheld claims no status and has no thumbs-up' \
    "$([[ $rc -eq 0 ]] && yes_if review_has '.body | startswith("The review lists no point to fix here.\n\n") and (contains("Nothing is left to fix") | not)' || echo no)"
  local f_listed_beside
  f_listed_beside="{\"finding_id\":\"$id1\",\"severity\":\"Moderate\",\"title\":\"Missing guard\",\"path\":\"src/A.php\",\"line\":11,\"problem\":\"p\",\"impact\":\"i\",\"fix\":\"f\"}"
  GH_PRIVATE_VALUE=false run_post "[$f_wh_only,$f_listed_beside]"
  check 'a withheld finding beside a listed one counts the listed points only and claims nothing about the merge' \
    "$([[ $rc -eq 0 ]] && yes_if review_has '.body | startswith("The review lists one point to fix.") and (contains("Before the merge") | not) and (contains("👍") | not)' || echo no)"
  jq -c '.tested = "I clicked through the invitation form; I did not try the API."' "$tmp/walk.json" >"$tmp/walk-tested.json"
  WALK_FILE="$tmp/walk-tested.json" run_post '[]'
  check 'the tested sentence closes the opening paragraph after the thumbs-up' \
    "$([[ $rc -eq 0 ]] && yes_if review_has '.body | startswith("Nothing is left to fix before the merge. 👍 I clicked through the invitation form; I did not try the API.\n\n")' || echo no)"
  jq -c '.tested = "@octocat clicked it."' "$tmp/walk.json" >"$tmp/walk-tested-bad.json"
  WALK_FILE="$tmp/walk-tested-bad.json" run_post '[]'
  check 'a tested sentence that mentions someone is refused' "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && echo yes || echo no)"

  # 14. suggested code: a finding's code renders as a fenced block under its Fix sentence, in the language of its file,
  # with a fence no line of the code closes; the body never fails on its length, a withheld finding shows no code, and
  # the code is part of the visible text the tooling check reads
  local f_code f_tick f_left f_gap_code f_wh_code code_entry
  f_code="$(jq -n -c --arg id "$id1" '{finding_id: $id, severity: "Critical", title: "Unescaped output", path: "src/A.php", line: 11, start_line: 10,
    problem: "The value reaches the page unescaped.", impact: "i", fix: "Escape the value before it is printed.", suggestion: "\n    echo e($v); // <b>|x|</b> **y**\n\n"}')"
  code_entry="🔴 **(bug):** Unescaped output · <code>src/A.php&#58;11</code>
The value reaches the page unescaped.
**How to fix:** Escape the value before it is printed.
**Suggested code** (replaces lines 10–11):
${bt}php
    echo e(\$v); // <b>|x|</b> **y**
${bt}
**Fix in this PR:** The fix is quick and no follow-up task is proposed."
  run_post "[$f_code]"
  check 'a suggestion renders as a fenced block in the language of the file, as written, under the How to fix line' \
    "$([[ $rc -eq 0 ]] && jq -e --arg want "$code_entry" '.body | contains($want + "\n\n</dd>")' "$tmp/review.json" >/dev/null && echo yes || echo no)"
  f_tick="$(jq -n -c --arg id "$id1" '{finding_id: $id, severity: "Critical", title: "t", path: "docs/A.md", line: 11, problem: "p", impact: "i", fix: "f",
    suggestion: "Run:\n```bash\nmake\n```\nand ````x````"}')"
  run_post "[$f_tick]"
  check 'code that holds fences gets a longer fence and is posted' \
    "$([[ $rc -eq 0 ]] && review_has '.body | contains("**Suggested code** (replaces line 11):\n`````md\nRun:\n```bash\nmake\n```\nand ````x````\n`````\n")' && echo yes || echo no)"
  f_left="$(jq -n -c --arg id "$id4" '{finding_id: $id, severity: "Moderate", title: "Removed guard", path: "src/A.php", line: 30, side: "LEFT", problem: "p", impact: "i", fix: "f", suggestion: "guard();"}')"
  f_gap_code="$(jq -n -c --arg id "$id2" '{finding_id: $id, severity: "Moderate", title: "Gap", problem: "p", impact: "i", fix: "f", suggestion: "export();"}')"
  run_post "[$f_left,$f_gap_code]"
  check 'a removed line and a finding with no line show the code with no line note, and no line has no language' \
    "$([[ $rc -eq 0 ]] && review_has '(.body | contains("**Suggested code**:\n```php\nguard();\n```")) and (.body | contains("**Suggested code**:\n```\nexport();\n```"))' && echo yes || echo no)"
  f_wh_code="$(jq -n -c --arg id "$id3" '{finding_id: $id, severity: "Critical", title: "Hard-coded token", path: "src/A.php", line: 10, problem: "p", impact: "i", fix: "f",
    suggestion: "$token = config(\"services.key\");", do_not_file_publicly: true}')"
  GH_PRIVATE_VALUE=false run_post "[$f_wh_code,$f_out]"
  check 'a withheld finding shows no code on a public repository' \
    "$([[ $rc -eq 0 ]] && review_has '(.body | contains("services.key") | not) and ([.body | match("```"; "g")] | length) == 2' && echo yes || echo no)"
  run_post "[$(jq -n -c --arg id "$id1" '{finding_id: $id, severity: "Critical", title: "t", path: "src/A.php", line: 11, problem: "p", impact: "i", fix: "f", suggestion: "x <!-\u0001- cr-comment:actor=x -->"}')]"
  check 'a suggestion with an agent marker is refused and nothing is posted' "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q 'suggestion must not contain an agent marker' "$tmp/stderr" && echo yes || echo no)"
  run_post "[$(jq -n -c --arg id "$id1" '{finding_id: $id, severity: "Critical", title: "t", path: "src/A.php", line: 11, problem: "p", impact: "i", fix: "f", suggestion: "bash post-inline-review.sh"}')]"
  check 'a suggestion that names the package tooling is refused and nothing is posted' "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q 'names the package tooling post-inline-review.sh' "$tmp/stderr" && echo yes || echo no)"
  local big
  big="$(jq -n -c --arg code "$(printf 'x%.0s' $(seq 1 3990))" '[range(0; 30) | {finding_id: ("r-" + ("0000000000000000" + (. + 1 | tostring))[-16:]),
    severity: "Moderate", title: "t\(.)", path: "src/A.php", line: 10, problem: "p", impact: "i", fix: "f", suggestion: $code}]')"
  run_post "$big"
  check 'code past the body limit is left out, the body fits 65536 characters, and the review is posted' \
    "$([[ $rc -eq 0 ]] && review_has '(.body | length) <= 65536 and ([.body | match("```src|```php"; "g")] | length) >= 10 and ([.body | match("```php"; "g")] | length) < 30 and ([.body | match("\\*\\*How to fix:\\*\\* f"; "g")] | length) == 30' && grep -q 'was left out to keep the review body within 65536 characters' "$tmp/stderr" && echo yes || echo no)"
  local tail_last
  tail_last="$(printf '%s' "$big" | jq -c '.[29].suggestion = "short();"')"
  run_post "$tail_last"
  check 'from the first code left out on, no later code is shown, a short one included' \
    "$([[ $rc -eq 0 ]] && review_has '(.body | contains("short();") | not)' && echo yes || echo no)"
  run_post "[$(jq -n -c --arg id "$id1" '{finding_id: $id, severity: "Critical", title: "t", path: "src/A.php", line: 11, problem: "p", impact: "i", fix: "f", suggestion: "if (x) {\n    \n    y();  \n}"}')]"
  check 'code with blank-indented and trailing-blank lines is posted with those blanks trimmed' \
    "$([[ $rc -eq 0 ]] && review_has '.body | contains("```php\nif (x) {\n\n    y();\n}\n```")' && echo yes || echo no)"
  jq -c '.diagram = "sequenceDiagram\n  participant Owner \n  Owner->>Owner: hi"' "$tmp/walk.json" >"$tmp/walk-trail.json"
  WALK_FILE="$tmp/walk-trail.json" run_post "[$f_in]"
  check 'a diagram line with a trailing blank is posted' "$([[ $rc -eq 0 ]] && echo yes || echo no)"
  run_post "[$(jq -n -c --arg id "$id1" --arg d "$(jq -r .diagram "$tmp/walk.json")" '{finding_id: $id, severity: "Critical", title: "t", path: "docs/A.md", line: 11, problem: "p", impact: "i", fix: "f", suggestion: ("```mermaid\n" + $d + "\n```")}')]"
  check 'code that holds the Walkthrough diagram block word for word is posted' "$([[ $rc -eq 0 ]] && echo yes || echo no)"
  run_post "[$(jq -n -c --arg id "$id1" '{finding_id: $id, severity: "Critical", title: "t", path: "src/A.php", line: 11, problem: "p", impact: "i", fix: "f", suggestion: "if ($a ‮) {}"}')]"
  check 'a suggestion with a bidirectional control character is refused and nothing is posted' \
    "$([[ $rc -eq 1 && ! -s "$tmp/review.calls" ]] && grep -q 'bidirectional control character' "$tmp/stderr" && echo yes || echo no)"
  run_post "[$(jq -n -c --arg id "$id1" '{finding_id: $id, severity: "Critical", title: "t", path: "src/A.suggestion", line: 11, problem: "p", impact: "i", fix: "f", suggestion: "x"}')]"
  check 'a file named .suggestion gives the fence no suggestion language' \
    "$([[ $rc -eq 0 ]] && review_has '(.body | test("```suggestion") | not) and (.body | contains("```\nx\n```"))' && echo yes || echo no)"

  # 12. resolve: only the threads of this actor for the given ids (an earlier release opened them), and a failed
  # mutation is a failure
  cat >"$tmp/threads.1" <<JSON
{"data":{"repository":{"pullRequest":{"reviewThreads":{"pageInfo":{"hasNextPage":false,"endCursor":null},"nodes":[
 {"id":"TA","isResolved":false,"path":"src/A.php","line":11,"originalLine":11,"comments":{"nodes":[{"author":{"login":"bot"},"body":"<!-- cr-inline:actor=bot -->\n<!-- cr-inline:finding=$id1 -->"}]}},
 {"id":"TB","isResolved":false,"path":"src/A.php","line":12,"originalLine":12,"comments":{"nodes":[{"author":{"login":"bot"},"body":"<!-- cr-inline:actor=bot -->\n<!-- cr-inline:finding=$id2 -->"}]}},
 {"id":"TC","isResolved":false,"path":"src/A.php","line":13,"originalLine":13,"comments":{"nodes":[{"author":{"login":"stranger"},"body":"<!-- cr-inline:actor=bot -->\n<!-- cr-inline:finding=$id1 -->"}]}},
 {"id":"TD","isResolved":true,"path":"src/A.php","line":14,"originalLine":14,"comments":{"nodes":[{"author":{"login":"bot"},"body":"<!-- cr-inline:actor=bot -->\n<!-- cr-inline:finding=$id1 -->"}]}},
 {"id":"TE","isResolved":false,"path":"src/A.php","line":15,"originalLine":15,"comments":{"nodes":[{"author":{"login":"human"},"body":"please rename"}]}},
 {"id":"TF","isResolved":false,"path":"src/A.php","line":16,"originalLine":16,"comments":{"nodes":[{"author":{"login":"bot"},"body":"<!-- cr-inline:actor=bot -->\n<!-- cr-inline:finding=$id5 -->"},{"author":{"login":"human"},"body":"this is incomplete, also validate X"}]}},
 {"id":"TG","isResolved":false,"path":"src/A.php","line":17,"originalLine":17,"comments":{"nodes":[{"author":{"login":"bot"},"body":"<!-- cr-inline:actor=bot -->\n<!-- cr-inline:finding=$id6 -->"},{"author":{"login":"bot"},"body":"operator reply under the shared account, no marker"}]}},
 {"id":"TH","isResolved":false,"path":"src/A.php","line":18,"originalLine":18,"comments":{"pageInfo":{"hasNextPage":true,"endCursor":"k1"},"nodes":[{"author":{"login":"bot"},"body":"<!-- cr-inline:actor=bot -->\n<!-- cr-inline:finding=$id7 -->"}]}}]}}}}}
JSON
  cat >"$tmp/node.page" <<'JSON'
{"data":{"node":{"comments":{"pageInfo":{"hasNextPage":false,"endCursor":null},"nodes":[{"author":{"login":"human"},"body":"a late reply on page two"}]}}}}
JSON
  : >"$tmp/resolves"
  : >"$tmp/ledger.audit"
  set +e
  out="$(PATH="$bin:$PATH" GH_ACTOR=bot GH_THREADS_1="$tmp/threads.1" GH_THREADS_2="$tmp/threads.2" GH_RESOLVES="$tmp/resolves" GH_NODE_PAGE="$tmp/node.page" \
    AUDIT_TRAIL_FILE="$tmp/ledger.audit" AUDIT_TRAIL_ROLE=leonardo bash "$script" resolve https://github.com/o/r/pull/7 --fixed "$id1,$id4,$id5,$id6,$id7" 2>"$tmp/stderr")"
  rc=$?
  set -e
  check 'resolve exits 0' "$([[ $rc -eq 0 ]] && echo yes || echo no)"
  check 'resolve closes only the open thread of this actor for a fixed id' "$([[ "$(wc -l <"$tmp/resolves" | tr -d ' ')" == "1" ]] && grep -q 'threadId=TA' "$tmp/resolves" && echo yes || echo no)"
  check 'resolve reports the resolved thread and the id with no open thread' "$(yes_if out_has ".resolved[0].thread_id == \"TA\" and .not_open == [\"$id4\"]")"
  check 'a thread with a reply by another author is reported as has_reply and not resolved' "$(yes_if out_has ".has_reply | map(.thread_id) | contains([\"TF\"])")"
  check 'a reply of the actor without its marker counts as a reviewer comment' "$(yes_if out_has ".has_reply | map(.thread_id) | contains([\"TG\"])")"
  check 'a reply on a later page of the thread comments is found' "$(yes_if out_has ".has_reply | map(.thread_id) | contains([\"TH\"]) and length == 3")"
  check 'a thread with a reply is not an unopened finding' "$(yes_if out_has ".not_open == [\"$id4\"]")"
  check 'resolve leaves one external-write audit line' "$([[ "$(grep -c '|external-write|resolve review thread' "$tmp/ledger.audit")" == "1" ]] && echo yes || echo no)"
  : >"$tmp/resolves"
  : >"$tmp/ledger.audit"
  set +e
  out="$(PATH="$bin:$PATH" GH_ACTOR=bot GH_RESOLVE_FAILS=1 GH_THREADS_1="$tmp/threads.1" GH_THREADS_2="$tmp/threads.2" GH_RESOLVES="$tmp/resolves" GH_NODE_PAGE="$tmp/node.page" \
    AUDIT_TRAIL_FILE="$tmp/ledger.audit" AUDIT_TRAIL_ROLE=leonardo bash "$script" resolve https://github.com/o/r/pull/7 --fixed "$id1" 2>"$tmp/stderr")"
  rc=$?
  set -e
  check 'a failed resolve exits 3 and leaves a note line' "$([[ $rc -eq 3 && "$(grep -c '|note|' "$tmp/ledger.audit")" == "1" ]] && echo yes || echo no)"
  set +e
  bash "$script" resolve https://github.com/o/r/pull/7 --fixed "not-an-id" >/dev/null 2>&1
  rc=$?
  set -e
  check 'resolve refuses a malformed id list' "$([[ $rc -eq 1 ]] && echo yes || echo no)"
}

# Defect screenshots, the origin of a proof, and the relation of a deferred follow-up.
# Reads the helpers and counters of self_test, which calls it.
self_test_screenshots() {
  # 14. defect screenshots: the publisher writes the only image of the review, after every check, for a listed finding that
  # is no security finding, and every other `![` stays inert
  local shotrepo="$tmp/shotrepo" shot_png shot_manifest f_shot_a f_shot_sec f_shot_priv
  mkdir -p "$shotrepo/.claude/run/demo.artifacts"
  git -C "$shotrepo" init -q
  shotrepo="$(cd "$shotrepo" && pwd -P)"
  shot_png="$shotrepo/.claude/run/demo.artifacts/step-head.png"
  # shellcheck disable=SC2016
  php -r '
    function chunk(string $t, string $d): string { return pack("N", strlen($d)) . $t . $d . pack("N", crc32($t . $d)); }
    file_put_contents($argv[1], "\x89PNG\r\n\x1a\n" . chunk("IHDR", pack("NNCCCCC", 1, 1, 8, 2, 0, 0, 0)) . chunk("IDAT", gzcompress("\x00\xff\x00\x00")) . chunk("IEND", ""));
  ' "$shot_png"
  cp "$shot_png" "$shotrepo/.claude/run/demo.artifacts/step-base.png"
  local shot_record="$tmp/shot-review.md" shot_id
  sed '/^## Findings/,$d' "$tmp/meta.md" >"$shot_record"
  cat >>"$shot_record" <<'REPORT'
## Findings

### 🔴 Critical 1. Cannot save form

- **Location:** `src/A.php:11`
- **Rule:** `@rules/php/core-standards.md#structure`
- **Provenance:** `regression — introduced in this revision`
- **Impact:** The customer cannot save an order.
- **Evidence:** runtime-failure — Saving the form fails on the tested page.
- **Faulty Example:** Save an order.
- **Expected behavior:** The form saves.
- **Test hint:** Submit the form.
- **Suggested fix:** Save the entered value.
REPORT
  sed -n '/^## Interactive testing/,$p' "$tmp/meta-walk-failed.md" >>"$shot_record"
  shot_id="$("$HOME/.local/bin/ai-review-engine" extract-findings --round --repo o/r --pr 7 --input "$shot_record" | jq -er '.finding_id')"
  f_shot_a="$(jq -c --arg id "$shot_id" '. + {finding_id:$id, type: "bug", title:"Cannot save form", problem:"(Order form · HEAD) Saving the form fails.", impact:"The customer cannot save an order.", fix:"Save the entered value."} | del(.rule,.raised_by)' <<<"$f_in")"
  f_shot_a="$(jq -c --arg head "$sha" '. + {reproducer:{head:$head,language:"php",code:"expect($saved)->toBeTrue();",command:"pest SaveFormTest.php",assertion:"Expected true, got false",outcome:"assertion-failed"}}' <<<"$f_shot_a")"
  f_shot_sec="$(jq -n -c --arg id "$id3" '{finding_id: $id, severity: "Critical", title: "Hard-coded token", path: "src/A.php", line: 11, problem: "A token is in the code.", impact: "Anyone reads it.", fix: "Move it to the environment.", type: "security", evidence: "logic-trace — src/A.php:11 stores the fixture token as a literal."}')"
  f_shot_priv="$(jq -n -c --arg id "$id3" '{finding_id: $id, severity: "Critical", title: "Hard-coded token", path: "src/A.php", line: 11, problem: "A token is in the code.", impact: "Anyone reads it.", fix: "Move it to the environment.", type: "bug", do_not_file_publicly: true}')"
  shot_entry() {
    jq -n -c --arg id "$1" --arg type "$2" --arg state "$3" --arg file "$shotrepo/.claude/run/demo.artifacts/step-$3.png" \
      '{finding_id: $id, finding_type: $type, do_not_file_publicly: false, state: $state, default_branch: (if $state == "base" then "master" else null end), file: $file,
        masking: "none", crop: "page", own_data_only: true, not_error_page: true, masked_in_capture_session: false,
        observed: (if $state == "head" then "Uložení selhalo." else "Formulář se uložil." end),
        observed_review: (if $state == "head" then "The save failed." else "The form was saved." end)}'
  }
  shot_manifest="$shotrepo/.claude/run/demo.screenshots.json"
  local canonical="$tmp/shot-canonical.png" shot_digest shot_evidence f_shot_reg approval
  f_shot_priv="$(jq -c --argjson sample "$f_shot_a" '.reproducer = ($sample.reproducer + {code: "expect($privateCheck)->toBeTrue();"})' <<<"$f_shot_priv")"
  local POST_RUNS="$tmp/reproducer-runs.json"
  jq -n --argjson public "$f_shot_a" --argjson withheld "$f_shot_priv" '[$public,$withheld | {finding_id,reproducer,exit_code:1,output:"Expected true, got false"}]' >"$POST_RUNS"
  shot_evidence="$shotrepo/.claude/run/demo.screenshot-evidence.json"
  "$HOME/.local/bin/ai-agent-policy" sanitize-png "$shot_png" "$canonical" 2>/dev/null
  shot_digest="$(shasum -a 256 <"$canonical" | cut -d' ' -f1)"
  jq -n --arg head "$sha" --arg id "$shot_id" --arg digest "$shot_digest" --arg dir "$shotrepo/.claude/run/demo.artifacts" '
    {target:"https://github.com/o/r/pull/7",reviewed_head:$head,captures: [
      ("head","base") as $s | {finding_id:$id,finding_type:"bug",do_not_file_publicly:false,state:$s,kind:"ui",
      observed:(if $s=="head" then "Uložení selhalo." else "Formulář se uložil." end),
      observed_review:(if $s=="head" then "The save failed." else "The form was saved." end),
      step:"Open the page",viewport:"desktop",regression:true,verdict:(if $s=="head" then "failed" else "passed" end),visually_verified:true,own_pixels:true,secret_free:true,
      revision:(if $s=="head" then $head else "1111111111111111111111111111111111111111" end),sha256:$digest,file:($dir+"/step-"+$s+".png")} ]}'  >"$tmp/paired-evidence.json"
  jq '.captures |= map(select(.state == "head") | .regression = false)' "$tmp/paired-evidence.json" >"$shot_evidence"
  export GH_EXPECTED_BLOB
  GH_EXPECTED_BLOB="$(git hash-object "$canonical")"
  local shot_url shot_base_url shot_commit
  shot_commit="$(printf '%040d' 99)"
  shot_url="https://github.com/o/r/blob/${shot_commit}/pr-7/aaaaaaaaaaaa-${shot_id}-head.png?raw=true"
  shot_base_url="https://github.com/o/r/blob/${shot_commit}/pr-7/aaaaaaaaaaaa-${shot_id}-base.png?raw=true"

  printf '[%s]' "$(shot_entry "$shot_id" bug head)" >"$shot_manifest"
  POST_CWD="$shotrepo" POST_SHOTS="$shot_manifest" META_FILE="$shot_record" run_post "[$f_shot_a]"
  check 'a screenshot of a defect of the change alone is rendered under its decision line with the bold caption HEAD – sentence, equal to its alt text' \
    "$([[ $rc -eq 0 ]] && jq -e --arg want "**Fix in this PR:** The fix is quick and no follow-up task is proposed.

**HEAD – The save failed.**
![HEAD – The save failed.]($shot_url)" '.body | contains($want)' "$tmp/review.json" >/dev/null && echo yes || echo no)"
  check 'one upload wrote one file, and the audit trail names it' "$([[ "$(wc -l <"$tmp/shot.puts" | tr -d ' ')" == 1 ]] && grep -q "|external-write|${shot_url}|" "$tmp/ledger.audit" && echo yes || echo no)"
  check 'the review carries exactly one image' "$([[ "$(jq -j '.body' "$tmp/review.json" | grep -oF '![' | wc -l | tr -d ' ')" == 1 ]] && echo yes || echo no)"

  POST_CWD="$shotrepo" POST_SHOTS="$shot_manifest" META_FILE="$shot_record" run_post "[$f_shot_a]" GH_READBACK_CHANGED=1
  check 'a changed review readback reports the one created review and stops' "$([[ $rc -eq 3 && "$(wc -l <"$tmp/review.calls" | tr -d ' ')" == 1 ]] && grep -q 'placement could not be confirmed' "$tmp/stderr" && echo yes || echo no)"
  POST_CWD="$shotrepo" POST_SHOTS="$shot_manifest" META_FILE="$tmp/meta-walk-passed.md" run_post "[$f_shot_a]"
  check 'a passed or uncorroborated scenario publishes only the text finding' "$([[ $rc -eq 0 && ! -s "$tmp/shot.puts" ]] && echo yes || echo no)"
  printf '[%s,%s]' "$(shot_entry "$shot_id" bug head)" "$(shot_entry "$shot_id" bug base)" >"$shot_manifest"
  cp "$tmp/paired-evidence.json" "$shot_evidence"
  f_shot_reg="$(jq -c '.problem = "(Order form · BASE → HEAD) Regression against the default branch: saving the form fails."' <<<"$f_shot_a")"
  POST_CWD="$shotrepo" POST_SHOTS="$shot_manifest" META_FILE="$shot_record" run_post "[$f_shot_reg]"
  check 'a regression shows the BASE image first and the HEAD image second, each under a bold caption equal to its alt text' \
    "$([[ $rc -eq 0 ]] && jq -e --arg want "**Before the change (BASE) – The form was saved.**
![Before the change (BASE) – The form was saved.]($shot_base_url)

**After the change (HEAD) – The save failed.**
![After the change (HEAD) – The save failed.]($shot_url)" '.body | contains($want)' "$tmp/review.json" >/dev/null && echo yes || echo no)"
  check 'the review carries no label of the retired form' "$([[ $rc -eq 0 ]] && ! jq -j '.body' "$tmp/review.json" | grep >/dev/null 'This change\|Default branch (' && echo yes || echo no)"

  jq '.captures |= map(.observed_review = .observed)' "$shot_evidence" >"$tmp/cs-evidence.json"
  cp "$tmp/cs-evidence.json" "$shot_evidence"
  printf '[%s,%s]' "$(jq -c '.observed_review = .observed' <<<"$(shot_entry "$shot_id" bug head)")" "$(jq -c '.observed_review = .observed' <<<"$(shot_entry "$shot_id" bug base)")" >"$shot_manifest"
  POST_LANG=cs POST_CWD="$shotrepo" POST_SHOTS="$shot_manifest" META_FILE="$shot_record" run_post "[$f_shot_reg]"
  check 'a Czech review shows the Czech captions, BASE first, each equal to its alt text' \
    "$([[ $rc -eq 0 ]] && jq -e --arg want "**Před změnou (BASE) – Formulář se uložil.**
![Před změnou (BASE) – Formulář se uložil.]($shot_base_url)

**Po změně (HEAD) – Uložení selhalo.**
![Po změně (HEAD) – Uložení selhalo.]($shot_url)" '.body | contains($want)' "$tmp/review.json" >/dev/null && echo yes || echo no)"
  cp "$tmp/paired-evidence.json" "$shot_evidence"
  printf '[%s,%s]' "$(shot_entry "$shot_id" bug head)" "$(shot_entry "$shot_id" bug base)" >"$shot_manifest"

  jq '.captures[0].observed_review = "Markup *bold* here."' "$tmp/paired-evidence.json" >"$shot_evidence"
  POST_CWD="$shotrepo" POST_SHOTS="$shot_manifest" META_FILE="$shot_record" run_post "[$f_shot_reg]"
  check 'a capture with an invalid state sentence stays text only and says why' \
    "$([[ $rc -eq 0 && ! -s "$tmp/shot.puts" ]] && ! jq -jr '.body' "$tmp/review.json" | grep -F >/dev/null '![' && grep -q 'state sentence' "$tmp/stderr" && echo yes || echo no)"
  cp "$tmp/paired-evidence.json" "$shot_evidence"
  printf '[%s,%s]' "$(jq -c '.observed = "Two lines\nsecond."' <<<"$(shot_entry "$shot_id" bug head)")" "$(shot_entry "$shot_id" bug base)" >"$shot_manifest"
  POST_CWD="$shotrepo" POST_SHOTS="$shot_manifest" META_FILE="$shot_record" run_post "[$f_shot_reg]"
  check 'a manifest row with an invalid state sentence stays text only and says why' \
    "$([[ $rc -eq 0 && ! -s "$tmp/shot.puts" ]] && ! jq -jr '.body' "$tmp/review.json" | grep -F >/dev/null '![' && grep -q 'state sentence' "$tmp/stderr" && echo yes || echo no)"
  printf '[%s,%s]' "$(shot_entry "$shot_id" bug head)" "$(jq -c '.observed_review = "Another sentence."' <<<"$(shot_entry "$shot_id" bug base)")" >"$shot_manifest"
  POST_CWD="$shotrepo" POST_SHOTS="$shot_manifest" META_FILE="$shot_record" run_post "[$f_shot_reg]"
  check 'a manifest sentence that differs from the independent capture leaves the finding text only' \
    "$([[ $rc -eq 0 && ! -s "$tmp/shot.puts" ]] && ! jq -jr '.body' "$tmp/review.json" | grep -F >/dev/null '![' && echo yes || echo no)"
  printf '[%s,%s]' "$(shot_entry "$shot_id" bug head)" "$(shot_entry "$shot_id" bug base)" >"$shot_manifest"
  local f_no_area f_wrong_area f_bad_area
  f_no_area="$(jq -c '.problem = "Regression against the default branch: saving the form fails."' <<<"$f_shot_a")"
  f_wrong_area="$(jq -c '.problem = "(Order form · HEAD) Regression against the default branch: saving the form fails."' <<<"$f_shot_a")"
  f_bad_area="$(jq -c '.problem = "(Order form · BASE → HEAD) (Other · HEAD) Regression: saving the form fails."' <<<"$f_shot_a")"
  POST_CWD="$shotrepo" POST_SHOTS="$shot_manifest" META_FILE="$shot_record" run_post "[$f_no_area]"
  check 'a finding without the area and versions parenthesis stays text only and says why' \
    "$([[ $rc -eq 0 && ! -s "$tmp/shot.puts" ]] && ! jq -jr '.body' "$tmp/review.json" | grep -F >/dev/null '![' && grep -q 'does not name its area and versions' "$tmp/stderr" && echo yes || echo no)"
  POST_CWD="$shotrepo" POST_SHOTS="$shot_manifest" META_FILE="$shot_record" run_post "[$f_wrong_area]"
  check 'a regression whose parenthesis names only HEAD stays text only and says why' \
    "$([[ $rc -eq 0 && ! -s "$tmp/shot.puts" ]] && ! jq -jr '.body' "$tmp/review.json" | grep -F >/dev/null '![' && grep -q 'do not match the captures' "$tmp/stderr" && echo yes || echo no)"
  POST_CWD="$shotrepo" POST_SHOTS="$shot_manifest" META_FILE="$shot_record" run_post "[$f_bad_area]"
  check 'a finding with two parentheses stays text only' \
    "$([[ $rc -eq 0 && ! -s "$tmp/shot.puts" ]] && ! jq -jr '.body' "$tmp/review.json" | grep -F >/dev/null '![' && grep -q 'does not name its area and versions' "$tmp/stderr" && echo yes || echo no)"

  POST_CWD="$shotrepo" POST_SHOTS="$shot_manifest" META_FILE="$shot_record" run_post "[$f_shot_reg]" GH_BASE_FORBIDDEN=1
  check 'a refused BASE write never uploads or renders its HEAD partner' \
    "$([[ $rc -eq 0 && "$(wc -l <"$tmp/shot.puts" | tr -d ' ')" == 1 ]] && ! jq -jr '.body' "$tmp/review.json" | grep -F >/dev/null '![' && echo yes || echo no)"
  printf '[%s]' "$(shot_entry "$shot_id" bug head)" >"$shot_manifest"
  POST_CWD="$shotrepo" POST_SHOTS="$shot_manifest" META_FILE="$shot_record" run_post "[$f_shot_reg]"
  check 'a known regression with no BASE manifest stays text and uploads nothing' \
    "$([[ $rc -eq 0 && ! -s "$tmp/shot.puts" ]] && ! jq -jr '.body' "$tmp/review.json" | grep -F >/dev/null '![' && echo yes || echo no)"

  jq '.captures |= map(select(.state == "head") | .regression = false)' "$tmp/paired-evidence.json" >"$shot_evidence"
  approval="$(shasum -a 256 <"$shot_evidence" | cut -d' ' -f1)"
  printf '\n' >>"$shot_evidence"
  POST_CWD="$shotrepo" POST_SHOTS="$shot_manifest" POST_QA_SHA="$approval" META_FILE="$shot_record" run_post "[$f_shot_a]"
  check 'the same capture under a modified QA record does not authorize any asset write' \
    "$([[ $rc -eq 0 && ! -s "$tmp/shot.puts" ]] && grep -q 'authorized digest' "$tmp/stderr" && echo yes || echo no)"
  printf '[%s]' "$(shot_entry "$shot_id" bug head)" >"$shot_manifest"
  f_md="$(jq -c '.problem = "(Order form · HEAD) Look ![x](https://evil.example/p.png) here"' <<<"$f_shot_a")"
  POST_CWD="$shotrepo" POST_SHOTS="$shot_manifest" META_FILE="$shot_record" run_post "[$f_md]"
  check 'an image form in a finding stays inert while the publisher image renders' \
    "$([[ $rc -eq 0 ]] && jq -j '.body' "$tmp/review.json" | grep -F >/dev/null 'Look &#33;[x]' && [[ "$(jq -j '.body' "$tmp/review.json" | grep -oF '![' | wc -l | tr -d ' ')" == 1 ]] && echo yes || echo no)"

  printf '[%s]' "$(shot_entry "$id3" security head)" >"$shot_manifest"
  POST_CWD="$shotrepo" POST_SHOTS="$shot_manifest" META_FILE="$shot_record" run_post "[$f_shot_sec]"
  check 'a security finding gets no screenshot and nothing is uploaded' "$([[ $rc -eq 0 && ! -s "$tmp/shot.puts" && "$(jq -j '.body' "$tmp/review.json" | grep -cF '![')" == 0 ]] && grep -q 'a security finding never gets a screenshot' "$tmp/stderr" && echo yes || echo no)"
  printf '[%s]' "$(shot_entry "$id3" bug head)" >"$shot_manifest"
  POST_CWD="$shotrepo" POST_SHOTS="$shot_manifest" META_FILE="$shot_record" run_post "[$f_shot_sec]"
  check 'a security finding whose manifest claims another type gets no screenshot' \
    "$([[ $rc -eq 0 && ! -s "$tmp/shot.puts" ]] && grep -qxF "$PROG: screenshot skipped for $id3 (head): the finding_id is not in the published review record (record ids: $shot_id); a capture carries the r- id that the record gives its finding; the finding stays text only" "$tmp/stderr" && echo yes || echo no)"
  printf '[%s]' "$(shot_entry f-0123456789abcdef bug head)" >"$shot_manifest"
  POST_CWD="$shotrepo" POST_SHOTS="$shot_manifest" META_FILE="$shot_record" run_post "[$f_shot_a]"
  check 'a capture keyed by a made-up f- id is refused with the reason that names the tester' \
    "$([[ $rc -eq 0 && ! -s "$tmp/shot.puts" ]] && grep -qxF "$PROG: screenshot skipped for f-0123456789abcdef (head): the finding_id is not in the published review record (record ids: $shot_id); a capture carries the r- id that the record gives its finding; an f- id is made up by the tester and never matches the record; the finding stays text only" "$tmp/stderr" && echo yes || echo no)"
  GH_PRIVATE_VALUE=false POST_CWD="$shotrepo" POST_SHOTS="$shot_manifest" META_FILE="$shot_record" run_post "[$f_shot_priv,$f_shot_a]"
  check 'a withheld finding gets no screenshot on a public repository' "$([[ $rc -eq 0 && ! -s "$tmp/shot.puts" ]] && echo yes || echo no)"
  GH_PRIVATE_VALUE=true POST_CWD="$shotrepo" POST_SHOTS="$shot_manifest" META_FILE="$shot_record" run_post "[$f_shot_priv]"
  check 'a finding flagged do_not_file_publicly gets no screenshot on a private repository either' "$([[ $rc -eq 0 && ! -s "$tmp/shot.puts" ]] && echo yes || echo no)"

  # the independent security view never gets a screenshot, whatever its capture shows: the finding carries it in
  # `raised_by`, or the review record of the finding carries it in `Raised by`
  printf '[%s]' "$(shot_entry "$shot_id" bug head)" >"$shot_manifest"
  local view_by shot_view_record="$tmp/shot-view-review.md"
  for view_by in splinter both leonardo-security; do
    POST_CWD="$shotrepo" POST_SHOTS="$shot_manifest" META_FILE="$shot_record" run_post "[$(jq -c --arg by "$view_by" '. + {raised_by: $by}' <<<"$f_shot_a")]"
    check "a finding raised by the independent security view ($view_by) publishes text only although its capture is approved" \
      "$([[ $rc -eq 0 && ! -s "$tmp/shot.puts" && "$(jq -j '.body' "$tmp/review.json" | grep -cF '![')" == 0 ]] && jq -e '.body | contains("Cannot save form")' "$tmp/review.json" >/dev/null && echo yes || echo no)"
  done
  # a finding that several views raised names each of them, joined with ` + `; the security view in the list is enough
  for view_by in 'rocksteady + splinter' 'splinter + leonardo'; do
    POST_CWD="$shotrepo" POST_SHOTS="$shot_manifest" META_FILE="$shot_record" run_post "[$(jq -c --arg by "$view_by" '. + {raised_by: $by}' <<<"$f_shot_a")]"
    check "a finding raised by several views including the security view ($view_by) publishes text only" \
      "$([[ $rc -eq 0 && ! -s "$tmp/shot.puts" && "$(jq -j '.body' "$tmp/review.json" | grep -cF '![')" == 0 ]] && echo yes || echo no)"
  done
  for view_by in 'bebop' 'bebop + rocksteady' 'rocksteady + baxter'; do
    POST_CWD="$shotrepo" POST_SHOTS="$shot_manifest" META_FILE="$shot_record" run_post "[$(jq -c --arg by "$view_by" '. + {raised_by: $by}' <<<"$f_shot_a")]"
    check "a finding raised by views without the security view ($view_by) is accepted and keeps its approved screenshot" \
      "$([[ $rc -eq 0 && "$(wc -l <"$tmp/shot.puts" | tr -d ' ')" == 1 ]] && echo yes || echo no)"
  done
  POST_CWD="$shotrepo" POST_SHOTS="$shot_manifest" META_FILE="$shot_record" run_post "[$(jq -c '. + {raised_by: "leonardo"}' <<<"$f_shot_a")]"
  check 'a finding raised by the other view keeps its approved screenshot' \
    "$([[ $rc -eq 0 && "$(wc -l <"$tmp/shot.puts" | tr -d ' ')" == 1 && "$(jq -j '.body' "$tmp/review.json" | grep -cF '![')" == 1 ]] && echo yes || echo no)"
  awk '/^- \*\*Impact:\*\*/ && !done { print "- **Raised by:** both"; done = 1 } { print }' "$shot_record" >"$shot_view_record"
  check 'the review record of the finding raised by the security view keeps the identity of the finding' \
    "$([[ "$("$HOME/.local/bin/ai-review-engine" extract-findings --round --repo o/r --pr 7 --input "$shot_view_record" | jq -er 'select(.splinter_provenance == "splinter") | .finding_id')" == "$shot_id" ]] && echo yes || echo no)"
  POST_CWD="$shotrepo" POST_SHOTS="$shot_manifest" META_FILE="$shot_view_record" run_post "[$f_shot_a]"
  check 'a finding whose review record names the security view publishes text only although its capture is approved' \
    "$([[ $rc -eq 0 && ! -s "$tmp/shot.puts" && "$(jq -j '.body' "$tmp/review.json" | grep -cF '![')" == 0 ]] && echo yes || echo no)"

  printf '[%s]' "$(jq -c '.masking = "verified"' <<<"$(shot_entry "$shot_id" bug head)")" >"$shot_manifest"
  POST_CWD="$shotrepo" POST_SHOTS="$shot_manifest" META_FILE="$shot_record" run_post "[$f_shot_a]"
  check 'a masked screenshot leaves the finding text only, and the review is published' \
    "$([[ $rc -eq 0 && ! -s "$tmp/shot.puts" ]] && grep -q 'capture must use unmodified pixels' "$tmp/stderr" && echo yes || echo no)"
  printf '[%s]' "$(shot_entry "$id2" bug head)" >"$shot_manifest"
  POST_CWD="$shotrepo" POST_SHOTS="$shot_manifest" META_FILE="$shot_record" run_post "[$f_shot_a]"
  check 'a screenshot of a finding that is not in the review is not uploaded' "$([[ $rc -eq 0 && ! -s "$tmp/shot.puts" ]] && echo yes || echo no)"

  printf '[%s]' "$(shot_entry "$shot_id" bug head)" >"$shot_manifest"
  POST_CWD="$shotrepo" POST_SHOTS="$shot_manifest" META_FILE="$shot_record" run_post "[$f_shot_a]" GH_SHOT_FORBIDDEN=1
  check 'a refused write leaves the finding text only and the review is published' \
    "$([[ $rc -eq 0 && "$(jq -j '.body' "$tmp/review.json" | grep -cF '![')" == 0 ]] && grep -q 'stays text only' "$tmp/stderr" && grep -q '|note|' "$tmp/ledger.audit" && echo yes || echo no)"

  # A refused post and a moved head upload nothing.
  jq --arg head "$other" 'map(.reproducer.head = $head)' "$POST_RUNS" >"$tmp/moved-runs.json"
  COMMIT_ID="$other" POST_RUNS="$tmp/moved-runs.json" POST_CWD="$shotrepo" POST_SHOTS="$shot_manifest" META_FILE="$shot_record" run_post "[$(jq -c --arg head "$other" '.reproducer.head = $head' <<<"$f_shot_a")]"
  check 'a head that moved (exit 4) uploads nothing' "$([[ $rc -eq 4 && ! -s "$tmp/shot.puts" && ! -s "$tmp/review.calls" ]] && echo yes || echo no)"
  # An assertion that the run output does not hold verbatim, and a behavioural finding without a reproducer, name the finding.
  jq 'map(.output = "Expected true, got false (descriptive text)" | .output |= sub("true, got"; "TRUE got"))' "$POST_RUNS" >"$tmp/paraphrased-runs.json"
  COMMIT_ID="$sha" POST_RUNS="$tmp/paraphrased-runs.json" POST_CWD="$shotrepo" POST_SHOTS="$shot_manifest" META_FILE="$shot_record" run_post "[$f_shot_a]"
  check 'an assertion that is no verbatim substring of the run output is refused and names the finding and the rule' \
    "$([[ $rc -eq 1 && ! -s "$tmp/shot.puts" ]] && grep -q "finding $shot_id: reproducer.assertion is not a verbatim substring of the run output" "$tmp/stderr" && echo yes || echo no)"
  POST_CWD="$shotrepo" POST_SHOTS="$shot_manifest" META_FILE="$shot_record" run_post "[$(jq -c 'del(.reproducer)' <<<"$f_shot_a")]"
  check 'a bug finding without a reproducer is refused and names the finding' \
    "$([[ $rc -eq 1 && ! -s "$tmp/shot.puts" ]] && grep -q "finding $shot_id: a behavioral claim requires an executed reproducer" "$tmp/stderr" && echo yes || echo no)"
  META_FILE="$tmp/meta-bad.md" POST_CWD="$shotrepo" POST_SHOTS="$shot_manifest" run_post "[$f_shot_a]"
  check 'a refused record (exit 1) uploads nothing' "$([[ $rc -eq 1 && ! -s "$tmp/shot.puts" ]] && echo yes || echo no)"
  META_FILE="$tmp/meta-markup.md" GH_TREE_FILE="$tmp/tree.package" POST_CWD="$shotrepo" POST_SHOTS="$shot_manifest" run_post "[$(jq -c '.title = "Uses public-files-scan.sh"' <<<"$f_shot_a")]"
  check 'a refused visible text (exit 1) uploads nothing' "$([[ $rc -eq 1 && ! -s "$tmp/shot.puts" ]] && echo yes || echo no)"
  POST_CWD="$shotrepo" run_post "[$f_shot_a]"
  check 'a review without a manifest makes no upload call' "$([[ $rc -eq 0 && ! -s "$tmp/shot.puts" ]] && echo yes || echo no)"

  local authored_proof
  authored_proof="$(jq -c '.author = "@octocat"' <<<"$f_shot_a")"
  run_post "[$authored_proof]"
  check 'a proven behavioural finding keeps its executed bytes, fix sentence, and author decision together' "$([[ $rc == 0 ]] && yes_if review_has '.body | contains("Saving the form fails.\n\n**Reproducer**\n```php\nexpect($saved)->toBeTrue();\n```\n\n**How to fix:** Save the entered value.\n**Fix in this PR:** @octocat please fix this in this PR")' || echo no)"
  jq --argjson f "$f_shot_priv" '.tldr = $f.reproducer.code' "$tmp/walk.json" >"$tmp/withheld-code-walk.json"
  GH_PRIVATE_VALUE=false WALK_FILE="$tmp/withheld-code-walk.json" run_post "[$f_shot_priv]"
  check 'withheld proof code cannot leak through the summary without a finding title' "$([[ $rc == 1 && ! -s "$tmp/review.calls" ]] && echo yes || echo no)"
  # Only neutral fixture data enters these public projection checks.
  local private_sample private_runs private_digest diagnostic
  diagnostic='Neutral ledger fixture detail'
  private_sample="$(jq -c '.behavioral = true | .evidence = "failing-test — the reproducer fails on the reviewed head." | .reproducer.command = "pest LedgerSampleTest.php" |
    .reproducer.assertion = "Ledger sample did not match"' <<<"$f_shot_priv")"
  private_runs="$tmp/sample-runs.json"
  jq -n --argjson f "$private_sample" --arg detail "$diagnostic" '[$f | {finding_id,reproducer,exit_code:1,
    output:(.reproducer.assertion + "\n" + $detail)}]' >"$private_runs"
  private_digest="$(shasum -a 256 <"$private_runs" | cut -d' ' -f1)"
  printf '[%s]' "$private_sample" >"$tmp/sample-findings.json"
  for detail in 'Ledger sample did not match' 'LedgerSampleTest.php' "$diagnostic"; do
    { cat "$tmp/meta.md"; printf '\n<!-- %s -->\n' "$detail"; } >"$tmp/sample-record.md"
    GH_PRIVATE_VALUE=false META_FILE="$tmp/sample-record.md" POST_RUNS="$private_runs" run_post "[$private_sample]"
    check "private fixture detail is refused in a hidden record: $detail" "$([[ $rc == 1 && ! -s "$tmp/review.calls" ]] && echo yes || echo no)"
    jq --arg detail "$detail" '.tldr = $detail' "$tmp/walk.json" >"$tmp/sample-walk.json"
    GH_PRIVATE_VALUE=false WALK_FILE="$tmp/sample-walk.json" POST_RUNS="$private_runs" run_post "[$private_sample]"
    check "private fixture detail is refused in the visible summary: $detail" "$([[ $rc == 1 && ! -s "$tmp/review.calls" ]] && echo yes || echo no)"
    printf 'A summary.\n<!-- %s -->\n' "$detail" >"$tmp/mirror.md"
    if bash "$script" check-mirror "$sha" "$tmp/sample-findings.json" "$tmp/mirror.md" --reproducer-runs "$private_runs" "$private_digest" 2>"$tmp/mirror.err"; then rc=0; else rc=$?; fi
    check "a mirror with private fixture detail is refused: $detail" "$([[ $rc == 1 ]] && grep -q 'withheld finding' "$tmp/mirror.err" && echo yes || echo no)"
  done
  printf 'The form saves after the fix.' >"$tmp/mirror.md"
  check 'a clean public mirror passes the projection check' "$(yes_if bash "$script" check-mirror "$sha" "$tmp/sample-findings.json" "$tmp/mirror.md" --reproducer-runs "$private_runs" "$private_digest")"
  jq 'map(.reproducer.command = "composer test")' "$tmp/sample-findings.json" >"$tmp/common-command-findings.json"
  jq 'map(.reproducer.command = "composer test" | .output = ("composer test\n" + .output))' "$private_runs" >"$tmp/common-command-runs.json"
  printf 'The project runs composer test.' >"$tmp/mirror.md"
  check 'a common test command remains available to other public findings' "$(yes_if bash "$script" check-mirror "$sha" "$tmp/common-command-findings.json" "$tmp/mirror.md" --reproducer-runs "$tmp/common-command-runs.json" "$(shasum -a 256 <"$tmp/common-command-runs.json" | cut -d' ' -f1)")"
  local safe_control
  safe_control="$(jq -c '.type="security" | .behavioral=true' <<<"$f_shot_a")"
  run_post "[$safe_control]"
  check 'a safe defensive control assertion carries its proof in a private technical report' "$([[ $rc == 0 ]] && yes_if review_has '.body | contains("expect($saved)->toBeTrue();")' || echo no)"
  GH_PRIVATE_VALUE=false run_post "[$safe_control]"
  check 'a security control proof stays private on a public repository' "$([[ $rc == 0 ]] && yes_if review_has '.body | contains("expect($saved)->toBeTrue();") | not' || echo no)"
  local origin_proof origin
  for origin in 'raised_by:"leonardo-security"' 'raised_by:"splinter"' 'raised_by:"both"' 'splinter_provenance:"leonardo-security"' 'splinter_provenance:"splinter"'; do
    origin_proof="$(jq -c ". + {$origin}" <<<"$f_shot_a")"
    GH_PRIVATE_VALUE=false run_post "[$origin_proof]"
    check "a proof from a security review view stays private on a public repository: $origin" "$([[ $rc == 0 ]] && yes_if review_has '.body | contains("expect($saved)->toBeTrue();") | not' || echo no)"
  done
  printf 'A summary.\n%s\n' "$(jq -r .reproducer.code <<<"$f_shot_a")" >"$tmp/origin-mirror.md"
  jq -n --argjson f "$f_shot_a" '[$f | {finding_id,reproducer,exit_code:1,output:.reproducer.assertion}]' >"$tmp/origin-runs.json"
  for origin in '{}' '{raised_by:"both"}'; do
    jq -c "[. + {behavioral: true} + $origin]" <<<"$f_shot_a" >"$tmp/origin-findings.json"
    if bash "$script" check-mirror "$sha" "$tmp/origin-findings.json" "$tmp/origin-mirror.md" --reproducer-runs "$tmp/origin-runs.json" "$(shasum -a 256 <"$tmp/origin-runs.json" | cut -d' ' -f1)" 2>"$tmp/mirror.err"; then rc=0; else rc=$?; fi
    if [[ "$origin" == '{}' ]]; then
      check 'a mirror may hold the proof code of a finding from no security review view' "$([[ $rc == 0 ]] && echo yes || echo no)"
    else
      check 'a mirror that holds the proof code of a finding from a security review view is refused' "$([[ $rc == 1 ]] && grep -q 'withheld finding' "$tmp/mirror.err" && echo yes || echo no)"
    fi
  done
  POST_RAW_FINDINGS=1 run_post "[$f_out]"
  check 'an unclassified claim cannot be published without a proof decision' "$([[ $rc == 1 && ! -s "$tmp/review.calls" ]] && echo yes || echo no)"
  POST_RUNS='' run_post "[$f_shot_a]"
  check 'no receipt cannot publish a behavioural claim' "$([[ $rc == 1 && ! -s "$tmp/review.calls" ]] && echo yes || echo no)"
  jq 'map(.output = "A different assertion failed")' "$POST_RUNS" >"$tmp/wrong-assertion.json"
  POST_RUNS="$tmp/wrong-assertion.json" run_post "[$f_shot_a]"
  check 'an unrelated runner failure cannot publish the claim' "$([[ $rc == 1 && ! -s "$tmp/review.calls" ]] && echo yes || echo no)"

  local relation_helper=("$HOME/.local/bin/ai-team" file-deferred-moderate "$SKILL_ROOT/process-code-review/SKILL.md" --)
  local parent_task='https://github.com/o/r/issues/3' child_task='https://github.com/o/r/issues/8'
  local reviewed_pr='https://github.com/o/r/pull/7'
  export GH_ASSIGNMENT_HEAD="$sha"
  export GH_DEFER_LINK="$tmp/defer.link" GH_DEFER_WRITES="$tmp/defer.writes"
  local relation_env=("PATH=$bin:$PATH" "AUDIT_TRAIL_FILE=$tmp/ledger.audit" "AUDIT_TRAIL_ROLE=krang")
  jq --arg p "$parent_task" --arg c "$child_task" '.assignment_deferred={source:$p,tasks:[$c,$c]}' "$tmp/walk.json" >"$tmp/deferred-walk.json"
  WALK_FILE="$tmp/deferred-walk.json" run_post '[]'
  check 'an unverified deferred task cannot enter the summary' "$([[ $rc == 1 && ! -s "$tmp/review.calls" ]] && echo yes || echo no)"
  if env "${relation_env[@]}" GH_DEFER_IGNORE=1 "${relation_helper[@]}" --link-existing "$reviewed_pr" "$sha" "$parent_task" "$child_task" >/dev/null 2>&1; then
    check 'a successful write without a native relation fails its read-back' no
  else
    check 'a successful write without a native relation fails its read-back' "$([[ $? == 4 ]] && echo yes || echo no)"
  fi
  env "${relation_env[@]}" "${relation_helper[@]}" --link-existing "$reviewed_pr" "$sha" "$parent_task" "$child_task" >/dev/null
  env "${relation_env[@]}" "${relation_helper[@]}" --link-existing "$reviewed_pr" "$sha" "$parent_task" "$child_task" >/dev/null
  WALK_FILE="$tmp/deferred-walk.json" run_post '[]'
  check 'two points in one related task add one summary clause and no finding or repeat write' "$([[ $rc == 0 && $(wc -l <"$GH_DEFER_WRITES") -eq 2 ]] &&
    yes_if review_has '(.body | split("\n\n")[1] | endswith("2 deferred points are linked to related tasks (#8).")) and (.body | contains("Actionable comments (") | not)' || echo no)"

  jq '.assignment_deferred.source = "https://github.com/o/r/issues/4"' "$tmp/deferred-walk.json" >"$tmp/other-assignment.json"
  WALK_FILE="$tmp/other-assignment.json" run_post '[]'
  check 'a related task of a different assignment in the same repository is refused' "$([[ $rc == 1 && ! -s "$tmp/review.calls" ]] && echo yes || echo no)"

  local unrelated='https://github.com/o/r/issues/4'
  if env "${relation_env[@]}" "${relation_helper[@]}" --link-existing "$reviewed_pr" "$sha" "$unrelated" "$child_task" >/dev/null 2>&1; then rc=0; else rc=$?; fi
  check 'an unrelated source is refused before a link write' "$([[ $rc == 4 && $(wc -l <"$GH_DEFER_WRITES") -eq 2 ]] && echo yes || echo no)"
  if env "${relation_env[@]}" "${relation_helper[@]}" --file-for-assignment "$reviewed_pr" "$sha" "$unrelated" "Sample task" "$tmp/meta.md" >/dev/null 2>&1; then rc=0; else rc=$?; fi
  check 'an unrelated source is refused before filing a task' "$([[ $rc == 4 ]] && echo yes || echo no)"

  cat >"$bin/acli" <<'STUB'
#!/usr/bin/env bash
set -eu
case "$*" in
  'jira workitem view DEMO-3 --fields *all --json')
    echo '{"key":"DEMO-3","id":"3","fields":{}}' ;;
  'jira workitem view DEMO-3 --fields issuelinks --json')
    if [[ -f "$JIRA_TEST_LINK" ]]; then
      echo '{"key":"DEMO-3","fields":{"issuelinks":[{"type":{"name":"Relates"},"inwardIssue":{"key":"DEMO-8"}}]}}'
    else
      echo '{"key":"DEMO-3","fields":{"issuelinks":[{"type":{"name":"Blocks"},"outwardIssue":{"key":"DEMO-8"}}]}}'
    fi
    ;;
  'jira workitem link create --out DEMO-3 --in DEMO-8 --type relates to --yes')
    echo create >>"$JIRA_TEST_LINK"
    ;;
  *) exit 98 ;;
esac
STUB
  chmod +x "$bin/acli"
  export JIRA_SITE=example.atlassian.net
  export JIRA_TEST_LINK="$tmp/jira-relation"
  env "${relation_env[@]}" "${relation_helper[@]}" --link-existing "$reviewed_pr" "$sha" DEMO-3 DEMO-8 >/dev/null
  env "${relation_env[@]}" "${relation_helper[@]}" --link-existing "$reviewed_pr" "$sha" DEMO-3 DEMO-8 >/dev/null
  jq '.assignment_deferred = {source:"DEMO-3",tasks:["DEMO-8"]}' "$tmp/walk.json" >"$tmp/jira-walk.json"
  WALK_FILE="$tmp/jira-walk.json" run_post '[]'
  check 'the verified JIRA assignment contributes its related task' "$([[ $rc == 0 ]] && yes_if review_has '.body | contains("1 deferred point is linked to related tasks (DEMO-8).")' || echo no)"
  GH_ASSIGNMENT_KEY=DEMO-4 WALK_FILE="$tmp/jira-walk.json" run_post '[]'
  check 'a relation on a different JIRA assignment is refused' "$([[ $rc == 1 && ! -s "$tmp/review.calls" ]] && echo yes || echo no)"
  JIRA_SITE=wrong-tracker.example.invalid WALK_FILE="$tmp/jira-walk.json" run_post '[]'
  check 'a JIRA key on a different tracker site is refused' "$([[ $rc == 1 && ! -s "$tmp/review.calls" ]] && echo yes || echo no)"
  check 'JIRA requires Relates, reads the inverse direction, and creates the link once' "$([[ $(wc -l <"$JIRA_TEST_LINK") -eq 1 ]] && echo yes || echo no)"
}

main() {
  case "${1:-}" in
    --self-test)
      self_test "${2:-}"
      return 0
      ;;
    --self-test-parts)
      exec "$HOME/.local/bin/ai-team" self-tests --parts "${0##*/}" "" "${SELF_TEST_PARTS[@]}"
      ;;
    check-mirror)
      shift
      TMP_ROOT="$(mktemp -d)"
      cmd_check_mirror "$@"
      return
      ;;
    check-findings)
      shift
      TMP_ROOT="$(mktemp -d)"
      cmd_check_findings "$@"
      return
      ;;
    post | resolve) ;;
    *)
      usage
      exit 1
      ;;
  esac
  local sub="$1"
  shift
  if [[ $# -lt 1 ]]; then
    usage
    exit 1
  fi
  require_tools
  TMP_ROOT="$(mktemp -d)"
  IFS=$'\t' read -r OWNER REPO NUMBER NWO < <("$HOME/.local/bin/ai-team" github target pull "$1") || exit 1
  shift
  if [[ "$sub" == "post" ]]; then
    cmd_post "$@"
  else
    cmd_resolve "$@"
  fi
}

main "$@"
