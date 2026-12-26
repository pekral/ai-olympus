#!/usr/bin/env bash
# review-state.sh — the state of one review-and-fix loop: its rounds, the status of every finding, the round
# cap, and the convergence verdict.
#
# Why this exists
#   The review loop of skills/process-code-review/SKILL.md counted findings in prose, round by round. The same
#   finding came back as new, a finding without evidence blocked like a proven defect, a resolved finding was
#   reported again, and nothing outside the loop could tell why it stopped. This script keeps that state as
#   data, under the git-ignored run directory, and computes the verdict the same way every time.
#
#   The loop contract (what a round is, the statuses, who may change them, the cap, and the escalation) is
#   written once, in commands/_shared/orchestration/review-review-state.inc. The finding statuses and the
#   evidence rules are also in skills/process-code-review/references/review-state.md. The record schema it
#   stores is written in skills/code-review/references/finding-records.md *Review-loop records (schema 2)*.
#   This header only documents the command line.
#
# Usage
#   review-state.sh init     --state <file> --repo <owner/name> --pr <number> [--no-ci]
#   review-state.sh record   --state <file> --input <report|-> [--changed-files <file|->] [--operator-round]
#   review-state.sh late     --state <file> --input <report|->
#   review-state.sh evaluate --state <file> [--final]
#   review-state.sh scope    --state <file> --changed-files <file|-> [--numstat <file|->]
#   review-state.sh dismiss  --state <file> --finding <id> --comment <comment-url>
#   review-state.sh discussed --state <file> --finding <id> --comment <comment-url|jira-id> --after <utc> [--source <ref>]
#   review-state.sh defer    --state <file> --finding <id> (--url <https-url> | --outside-assignment) --reason <text>
#   review-state.sh owner-drop --state <file> --finding <id> --comment <trusted-owner-comment>
#   review-state.sh known    --state <file> --finding <id> --source <task> --issue <url> --covers <text> --snapshot <digest>
#   review-state.sh known    --state <file> --finding <id> --source <task> --issue <url> --referenced-owner --owner-comment <id> --fix-pr <url> --fix-path <path> --base-entry <id> --head-entry <id> --base-impact <list> --head-impact <list> --inspect
#   review-state.sh known    --state <file> --finding <id> --reopen
#   review-state.sh known    --state <file> --verify --pr <url> [--head <sha>] [--record <file>] [--require-converged]
#   review-state.sh --self-test
#
#   --state          the state file. Every command that writes it refuses a path outside the `.claude/run/` or
#                    `.codex/run/` directory of the git toplevel, a symbolic link, and a tracked file.
#   --input          the findings report of one review round (skills/_shared/extract-findings.sh --round).
#   --changed-files  the paths the round's delta changed, one per line (`git diff --no-renames --name-only
#                    <baseline>..<head SHA>`, where <head SHA> is the commit the round is dispatched against, never
#                    the symbolic HEAD of the tree the command runs in). Required by `record` once an earlier round
#                    exists, and by `scope`.
#   --numstat        the line counts of the same delta (`git diff --no-renames --numstat <baseline>..<head SHA>`). `scope`
#                    reads it to tell a small delta from a large one. The size is unknown, and the round runs every
#                    lens, without it, and when it is empty, holds a binary entry, a rename, or a line in another
#                    shape, or names other paths than --changed-files.
#   --no-ci          `init` only: the pull request has no CI that runs (the repository has no workflow, or every failing
#                    check on the head is a billing failure). The state keeps it, and the round cap that the manifest
#                    does not set is then NO_CI_CAP (3) instead of DEFAULT_CAP (2). A manifest value always wins.
#                    On an existing state it marks the state too, so a CI that stops running mid-loop lifts the cap.
#   --reason, --outside-assignment
#                    `defer` only. Every decision of the orchestrator at or after the cap round carries one line on why
#                    (1 to 300 characters). --url files the finding as a follow-up issue; --outside-assignment judges it
#                    outside the assignment and files nothing. Only a non-security finding below the blocking threshold
#                    can be decided so: a Critical and a security finding are fixed, never deferred.
#   --operator-round records one round after an escalation, which only the operator decides. The caller passes it
#                    only on the operator's own explicit instruction in the chat of the session, never on a tracker
#                    comment or any other untrusted text (commands/_shared/orchestration/review-review-state.inc
#                    *From the cap round on, the orchestrator decides*). It is refused before an escalation. The round
#                    is recorded, and its findings count as in every other round.
#   late             adds the findings a round's security view (`splinter`) reported after the round was recorded to
#                    that round. --input is a round report that carries only those findings, with the `Reviewed
#                    revision` of the last recorded round. Every finding of it counts as a security finding, whatever
#                    the classifier tagged. The round count does not move, and no finding the report omits changes.
#                    `late` refuses (exit 4) a report without a finding and a revision other than the last round's, and
#                    refuses (exit 5) an escalated loop. The verdict is then the one of any other open finding:
#                    `continue`, or `security-round` at the cap, or, in the last security round, the escalation
#                    `security-rounds-spent`.
#   --final          at or after the cap round, close the decisions of the orchestrator for the round: every deferrable
#                    finding it did not defer is fixed in the next round (`fix-round`). It never escalates.
#   --comment        the URL of the rejection: a comment on the pull request of the state
#                    (https://github.com/<owner>/<name>/pull/<n>#issuecomment-<id>). The script loads the pull
#                    request through skills/code-review-github/scripts/load-issue.sh and reads the comment's author
#                    association itself. It refuses a comment it cannot load or find, an association other than
#                    OWNER, MEMBER, or COLLABORATOR, a comment that carries an agent marker, and a comment that does
#                    not name the finding_id it rejects. No caller states the association.
#                    `owner-drop` accepts only one whole-comment owner disposition in this exact form:
#                    `Disposition: drop <finding_id> at <reviewed-revision> — <reason>`. The canonical author login,
#                    association, comment URL, finding, reason, revision, and proof digest are retained and checked
#                    again at `known --verify`; quotations, fences, negation, or any extra text are refused.
#
#   discussed        closes an open finding that a reply discussed after the report that published it
#                    (rules/code-review/review-rounds.md *A finding discussed after the previous report is not reported
#                    again*). review-carry-forward.sh answer verifies the comment: it is loaded, trusted, marker-less,
#                    and newer than --after. The finding becomes `dismissed` with the actor `discussed`, at any severity;
#                    a later report of the same finding_id keeps it closed. A security finding, and a finding without a
#                    complete non-security assessment, is refused (exit 4), as is a comment the check refuses.
#
#   known            marks an open finding as a known point: a linked issue already reports the same problem
#                    (rules/code-review/review-process.md *Known points*). Only the orchestrator runs it, after its
#                    own comparison of the finding with the linked issues. --covers is one line (1 to 300 characters)
#                    on what the issue covers. The script checks the link itself, through the loaders, and never takes
#                    it from the caller. --source is the task: an issue URL of the pull request's own repository, or a
#                    JIRA key. --issue is the linked issue, which must be in the task's own link list (GitHub
#                    `linkedIssues[]`; JIRA `parent`, `subtasks`, `issueLinks`, and `mentionedKeys`), must be open, and
#                    must live where the task lives: the repository of the pull request on GitHub, the site and the
#                    project of the task on JIRA. Its author must pass the trust test: a GitHub `authorAssociation` of
#                    OWNER, MEMBER, or COLLABORATOR, and on JIRA a description that the operator's account wrote and
#                    that no other account changed (`descriptionTrusted`). On GitHub the pull request of the state
#                    must close the task (`closingIssues[]`) and must not close the linked issue: neither through
#                    `closingIssues[]` nor through a closing keyword that reaches a reference to it in the
#                    full message of one of its commits, in its title, in its body, or in its branch name, and the
#                    commit list is shorter than the 100 entries that the loader returns at most. A pull request that cannot be loaded is a refusal.
#                    Inspect the current evidence with --inspect before marking it with --snapshot <digest>.
#                    A security finding also requires an active assignee with confirmed human identity.
#                    It also requires the provenance `pre-existing` in the report: a finding that this revision
#                    introduced, or one whose report states no provenance, always blocks. The state keeps
#                    `regression` once any round reported it, and the script itself refuses a finding whose
#                    file:line lies in `git diff <PR base>..<head>` (or that has no bounded reach): the label
#                    `pre-existing — carried from round N` is relative to one round's delta and proves nothing.
#                    Critical security findings always block. Every refusal exits 4 and
#                    leaves the state unchanged. A known point is not blocking, so it never counts in a verdict. The state
#                    stores the finding as it was marked (`marked`: severity, security, file, line, title, impact, and
#                    evidence), and `known` refuses a finding whose record merges more than one reported finding. A
#                    reviewer that reports the same finding again, unchanged, keeps it known, in every round and at the
#                    cap round too. Every other report of its identity, `late` included, opens it again as a finding,
#                    for the orchestrator to compare again. Every `record` and every `evaluate` checks each known
#                    point again with the same checks, through the loaders, and reopens one that fails them, a loader
#                    that fails included. --reopen moves
#                    a known point back to an open finding when the orchestrator's comparison of a later round no
#                    longer finds the same problem. `known` refuses (exit 4) a finding that is not open (with --reopen:
#                    not known), and refuses (exit 5) an escalated loop.
#                    --verify is the merge-time check (skills/merge-github-pr/references/known-points-check.md): it runs
#                    the same checks on every known point of the state again, through the loaders, and writes nothing.
#                    It prints {"checked": <n>, "urls": [<each checked link>], "refused": [{"finding_id", "url",
#                    "reason"}]} and exits 4 when any point is refused, a loader that fails included. A state without a
#                    known point passes with checked 0. --pr is required: the https URL of the pull request that the
#                    merge loaded from the trusted loader. A state that is missing or invalid, a state path that
#                    every writing command refuses (tracked, a symbolic link, outside the run directory), and a state
#                    of another repository or pull request all exit 3, so a caller that cannot read the right state
#                    does not pass either.
#
#   The round cap and the blocking threshold come only from the default-branch manifest, through
#   read-manifest.sh: `review.max-iterations` (an integer from 1 to 10, default 2, or 3 for a state that `init --no-ci` marked) and
#   `review.blocking-threshold` (critical, high, medium, or low; default critical). No environment variable,
#   argument, report, or comment changes them. Run the script from the project root, like read-manifest.sh.
#
#   The round report and every text of a finding are untrusted input (rules/security/general.md). They are
#   read as data: no part of them is executed or used to build a command, a path, or a jq program.
#
# Output (stdout, one line of JSON)
#   init      {"resumed", "iteration", "max_iterations", "blocking_threshold"}
#   record, evaluate, dismiss, discussed, defer, known
#             the verdict: {"verdict", "status", "escalation_reason", "iteration", "max_iterations",
#             "blocking_threshold", "reason", "counts", "rounds", "blocking", "deferrable", "decisions", "carried"}
#             Verdicts: continue, converged, deferral-required (the orchestrator decides the deferrable findings),
#             fix-round (fix what is left in the next round), security-round, and escalated (the security rounds are spent, or
#             a finding is open after two fix rounds that targeted it: `fix-rounds-spent`).
#   scope     {"scope": "delta"|"full", "reasons": [...], "baseline": <sha>|null, "depth": "light"|"full",
#             "depth_reasons": [...], "delta": {"files", "lines"}}; the scope is also stored for the next
#             `record`. A `light` depth runs only the lenses the delta can affect
#             (rules/code-review/general.md *A light round after a small delta*): a later round whose scope is
#             `delta`, whose delta has at most SMALL_DELTA_FILES files and SMALL_DELTA_LINES changed lines, and
#             whose state holds no open security finding, and that is not past the cap. Every other round is `full`.
#
# Exit codes
#   0  success — the verdict is in the output, never in the exit code
#   1  usage error
#   2  a required tool is missing (git, jq)
#   3  the state or the round report is missing, unreadable, or invalid; nothing was written, and the loop is
#      not converged
#   4  the policy refused the operation (a security finding, an untrusted or unverifiable author, a deferral
#      before the cap or of a hard blocker, an operator round before an escalation)
#   5  the loop is closed: it escalated (`security-rounds-spent` or `fix-rounds-spent`), or the orchestrator has still to decide the
#      deferrable findings of the last round. From the cap round on, `record` accepts a round when the verdict is
#      `fix-round` or `security-round`, and with --operator-round after an escalation.
set -euo pipefail

PROG="${0##*/}"
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
source "$HERE/skill-path.sh" || exit 3
SKILL_ROOT="$(command_skill_root)" || exit 3
# shellcheck source=state-path.sh
. "$HERE/state-path.sh"
# shellcheck source=../../skills/_shared/review-owner-proof.sh
. "$SKILL_ROOT/_shared/review-owner-proof.sh"
# shellcheck source=../../skills/_shared/whole-project-proof.sh
. "$SKILL_ROOT/_shared/whole-project-proof.sh"
LOADER="$SKILL_ROOT/code-review-github/scripts/load-issue.sh"
JIRA_LOADER="$SKILL_ROOT/code-review-jira/scripts/load-issue.sh"

# The round cap of a project whose CI runs on the pull request, and of one whose CI does not run (`init --no-ci`).
DEFAULT_CAP=2
NO_CI_CAP=3
MAX_CAP=10
MAX_CHANGED_FILES=20000
# A small delta: at most this many changed files and changed lines (added plus deleted), both inclusive.
SMALL_DELTA_FILES=5
SMALL_DELTA_LINES=100
# A comment on a pull request: the shape of a rejection.
COMMENT_URL_RE='^https://github\.com/[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+/pull/[1-9][0-9]{0,8}#issuecomment-[1-9][0-9]{0,19}$'
# A reply that discusses a finding: a GitHub comment of the pull request or its issue, or a JIRA comment id.
DISCUSSION_COMMENT_RE='^(https://github\.com/[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+/(pull|issues)/[1-9][0-9]{0,8}#(issuecomment-|pullrequestreview-|discussion_r)[1-9][0-9]{0,19}|[1-9][0-9]{0,19})$'

usage() {
  cat >&2 <<'EOF'
Usage: review-state.sh init     --state <file> --repo <owner/name> --pr <number> [--no-ci]
       review-state.sh record   --state <file> --input <report|-> [--changed-files <file|->] [--operator-round]
       review-state.sh late     --state <file> --input <report|->
       review-state.sh evaluate --state <file> [--final]
       review-state.sh scope    --state <file> --changed-files <file|-> [--numstat <file|->]
       review-state.sh dismiss  --state <file> --finding <id> --comment <comment-url>
       review-state.sh discussed --state <file> --finding <id> --comment <comment-url|jira-id> --after <utc> [--source <ref>]
       review-state.sh defer    --state <file> --finding <id> (--url <https-url> | --outside-assignment) --reason <text>
       review-state.sh known    --state <file> --finding <id> --source <task> --issue <url> --covers <text> --snapshot <digest>
       review-state.sh known    --state <file> --finding <id> --source <task> --issue <url> --inspect
       review-state.sh known    --state <file> --finding <id> --tracked-old --issue <fix-url> --inspect
       review-state.sh known    --state <file> --finding <id> --reopen
       review-state.sh known    --state <file> --verify --pr <url> [--head <sha>] [--record <file>] [--require-converged]
       review-state.sh --self-test [<part>]
       review-state.sh --self-test-parts
EOF
}

die_usage() {
  echo "$PROG: $1" >&2
  usage
  exit 1
}

fail() {
  echo "$PROG: $2" >&2
  exit "$1"
}

require_tools() {
  local tool
  for tool in git jq; do
    command -v "$tool" >/dev/null 2>&1 || fail 2 "required tool not found: $tool"
  done
}

# The jq definitions every command shares. They are program text this script ships; no input contributes to them.
# finding-defs.jq holds the ones extract-findings.sh shares.
JQ_STATE=''
IFS= read -r -d '' JQ_STATE <<'EOF' || true
include "finding-defs";

def isint($v; $min): ($v | type) == "number" and ($v | floor) == $v and $v >= $min;
# The rounds after the cap round for a security finding: they fix only the security findings.
def security_rounds: 2;
# A finding that two fix rounds targeted and that is still open: the orchestrator found no path, so the operator decides.
def fix_rounds_limit: 2;
# The escalation reasons a version before the judge wrote. They stay loadable as history: `load_state` reopens such a
# loop, because nothing asks the operator for them any more.
def retired_escalation_reasons: ["cap-reached-hard-blockers", "cap-reached-undeferred-blockers", "cap-spent-after-convergence"];
def escalation_reasons: ["security-rounds-spent", "fix-rounds-spent"] + retired_escalation_reasons;
def is_open: .status == "new" or .status == "confirmed" or .status == "needs-verification";
# Typed S1-S3 evidence is complete only when every current field agrees. A legacy record remains readable, but it
# cannot use a transition that removes it from the blocker set until a current assessment replaces it.
def assessment_text: type == "string" and test("\\S") and length <= 4000 and (test("[\\x00-\\x08\\x0b-\\x1f\\x7f]") | not);
def assessment_condition_ok:
  type == "object" and keys == ["evidence", "result"] and (.result | IN("met", "unknown", "not-met"))
  and (if .result == "unknown" then .evidence == null or (.evidence | assessment_text) else (.evidence | assessment_text) end);
def assessment_fields: ["splinter_provenance", "security_assessment", "s1", "s2", "s3"];
def has_assessment_fields: . as $f | all(assessment_fields[]; . as $k | $f | has($k));
def no_assessment_fields: . as $f | all(assessment_fields[]; . as $k | $f | has($k) | not);
def valid_assessment_fields:
  has_assessment_fields
  and (.splinter_provenance | IN("splinter", "leonardo-security", "not-splinter"))
  and (.security_assessment | IN("met", "unknown", "not-met"))
  and (.s1 | assessment_condition_ok) and (.s2 | assessment_condition_ok) and (.s3 | assessment_condition_ok);
def any_s_met: .s1.result == "met" or .s2.result == "met" or .s3.result == "met";
def all_s_not_met: .s1.result == "not-met" and .s2.result == "not-met" and .s3.result == "not-met";
# `eligible` is the only result that can leave a non-security finding through an autonomous transition. `block`
# is a proven S1-S3 finding. `reassess` is fail-closed for absent, malformed, contradictory, or unknown evidence.
def ordinary_finding:
  .splinter_provenance == "not-splinter" and .security == false
  and ([keys[] | select(. == "security_assessment" or . == "s1" or . == "s2" or . == "s3")] | length == 0);
def eligibility:
  if .severity == "critical" then "block"
  elif ordinary_finding then "eligible"
  elif no_assessment_fields or (has_assessment_fields | not) or (valid_assessment_fields | not) then "reassess"
  elif any_s_met then (if .security and .security_assessment == "met" then "block" else "reassess" end)
  elif all_s_not_met then (if (.security | not) and .severity != "critical" and .security_assessment == "not-met" then "eligible" else "reassess" end)
  elif .security_assessment == "unknown" then "reassess"
  else "reassess" end;
# This admits a request for the pre-existing independent proof. It grants no disposition.
def can_check_known:
  (eligibility == "eligible" and (.splinter_provenance | IN("splinter", "leonardo-security") | not)) or
  (.severity != "critical" and .security == true and valid_assessment_fields
   and .security_assessment == "met" and any_s_met and all(.s1,.s2,.s3; .result != "unknown"));
def security_blocker:
  .security or ((.splinter_provenance | IN("splinter", "leonardo-security")) and eligibility == "reassess");
# A finding a discussion can close (rules/code-review/review-rounds.md *A finding discussed after the previous report is
# not reported again*): any severity, never a security finding, and never one without a complete non-security assessment.
def discussable:
  (.security | not) and (ordinary_finding or (valid_assessment_fields and all_s_not_met and .security_assessment == "not-met"));
# The findings a verified discussion closed: dismissed, and the last transition of each was written by `discussed`.
def discussed_ids:
  . as $s | [$s.findings[] | select(.status == "dismissed") | .finding_id as $id
    | select(([$s.transitions[] | select(.finding_id == $id)] | last | .actor) == "discussed") | $id];
# Every open finding blocks. The eligibility result decides whether it may be deferred, dismissed, or known.
def is_blocking:
  .status == "new" or .status == "confirmed" or (.status == "needs-verification" and (.severity == "critical" or (ordinary_finding | not)));
def is_hard($threshold): eligibility != "eligible" or ((.severity | severity_rank) >= ($threshold | severity_rank));
def condition_or_unknown: if assessment_condition_ok then . else {result: "unknown", evidence: null} end;
def reassess_condition($current; $prior; $trusted):
  if $prior.result == "met" then $prior
  elif $current.result == "not-met" and $prior.result == "unknown" and ($trusted | not) then $prior
  else $current end;
def assessment_from_conditions($security; $conditions):
  if $security or any($conditions[]; .result == "met") then "met"
  elif all($conditions[]; .result == "not-met") then "not-met"
  else "unknown" end;
# A blocking finding in a file the delta did not change: a delta review cannot show whether it is gone. A finding
# whose location names no file (".") is outside every delta.
def outside_delta($changed): . as $f | ($f | is_blocking) and ($changed | index([$f.file])) == null;

# The fields of a finding that a known point stores when it is marked, and that a later report must repeat to keep it
# known: a report that differs in any of them is another finding of the same identity, or the same one changed.
def oid: isstr(.; "^[0-9a-f]{40}$");
def proof_digest: isstr(.; "^[0-9a-f]{64}$");
def drop_source_ok:
  isstr(.actor; "^[A-Za-z0-9-]{1,39}$") and
  (if .association == "SESSION" then isstr(.url; "^chat:[A-Za-z0-9_-]{1,100}:[A-Za-z0-9_-]{1,100}$")
   else (.association | IN("OWNER","MEMBER","COLLABORATOR")) and isstr(.url; "^https://github\\.com/\\S+#issuecomment-[1-9][0-9]{0,19}$") end);
def whole_project:
  .category | test("^skills/(git-history-exposure-audit|laravel-public-files-audit)(/|$)");
def marked_view:
  . as $f | {category, cause_key, severity, security, file, line, description, impact, evidence, provenance}
  + (if $f | has("security_assessment") then $f | {splinter_provenance,security_assessment,s1,s2,s3} else {} end);
def marked_ok: type == "object"
  and (keys == ["category", "cause_key", "description", "evidence", "file", "impact", "line", "provenance", "security", "severity"]
       or keys == ["category", "cause_key", "description", "evidence", "file", "impact", "line", "provenance", "s1", "s2", "s3", "security", "security_assessment", "severity", "splinter_provenance"])
  and (.provenance | IN(null, "regression", "pre-existing")) and (.severity | severity_rank) > 0 and (.security | type) == "boolean" and (.file | type) == "string"
  and (.line == null or (.line | type) == "number") and (.description | type) == "string" and (.impact | type) == "string"
  and (.evidence == null or (.evidence | type) == "string");

# Every problem the state has; an empty array means the state is valid.
def state_errors:
  . as $s
  | if ($s | type) != "object" then ["the state is not a JSON object"] else
    ["schema", "repo", "pr", "iteration", "max_iterations", "blocking_threshold", "status", "escalation_reason",
     "revision", "scope", "findings", "deferrals", "transitions", "rounds"] as $keys
    | (($s.findings // []) | if type == "array" then map(.finding_id) else [] end) as $ids
    | [
        (($s | keys) - $keys - ["operator_rounds", "known_points", "judged", "ci", "fix_targets"] | .[] | "unknown key \(.)"),
        (if ($s | has("judged") | not) or isint($s.judged; 1) then empty else "judged must be a positive integer" end),
        (if ($s | has("ci") | not) or $s.ci == false then empty else "ci must be false when it is set" end),
        (if ($s | has("fix_targets") | not) or (($s.fix_targets | type) == "object" and all($s.fix_targets | to_entries[]; (.key as $k | $ids | index([$k])) != null and isint(.value; 1)))
         then empty else "fix_targets must count fix rounds for known findings" end),
        ($keys - ($s | keys) | .[] | "missing key \(.)"),
        (if $s.schema == 1 then empty else "schema must be 1" end),
        (if isstr($s.repo; "^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$") then empty else "repo must be owner/name" end),
        (if isint($s.pr; 1) then empty else "pr must be a positive integer" end),
        (if isint($s.iteration; 0) then empty else "iteration must be a non-negative integer" end),
        (if ($s.rounds | type) == "array" and ($s.rounds | length) == $s.iteration
            and ([range(0; $s.rounds | length)] | all(. as $i | $s.rounds[$i].iteration == $i + 1))
         then empty else "rounds must list every iteration once, in order, up to the iteration count" end),
        (if ($s.rounds | type) == "array" and all($s.rounds[];
              type == "object" and (keys == (["confirmed", "dismissed", "iteration", "needs_verification", "new", "remaining_blocking",
                "reopened", "resolved", "revision", "verdict"]))
              and all(.new, .confirmed, .resolved, .dismissed, .reopened, .needs_verification, .remaining_blocking; isint(.; 0))
              and isstr(.revision; "^[0-9a-f]{7,64}$")
              and (.verdict as $v | ["continue", "converged", "deferral-required", "fix-round", "security-round", "escalated"] | index([$v])) != null)
         then empty else "a round entry is malformed" end),
        (if isint($s.max_iterations; 1) and $s.max_iterations <= 10 then empty else "max_iterations must be an integer from 1 to 10" end),
        (if (["critical", "high", "medium", "low"] | index([$s.blocking_threshold])) != null then empty
         else "blocking_threshold must be critical, high, medium, or low" end),
        (if (["open", "converged", "escalated"] | index([$s.status])) != null then empty else "status must be open, converged, or escalated" end),
        (if ($s.status == "escalated") == ($s.escalation_reason != null) then empty
         else "escalation_reason must be set exactly when the status is escalated" end),
        (if $s.escalation_reason == null or (escalation_reasons | index([$s.escalation_reason])) != null
         then empty else "escalation_reason is not a known reason" end),
        (if $s.status == "converged" and $s.iteration == 0 then "a state without a review round is never converged" else empty end),
        # The rounds the operator decided after an escalation; an older state has none, and an entry an older version
        # wrote still carries the comment and the association it was verified with.
        (if ($s | has("operator_rounds") | not) or (($s.operator_rounds | type) == "array"
              and ($s.operator_rounds | map(.iteration?) | unique | length) == ($s.operator_rounds | length)
              and all($s.operator_rounds[];
                type == "object" and (keys == ["actor", "after", "iteration"]
                  or (keys == ["actor", "after", "association", "comment", "iteration"]
                    and isstr(.association; "^(OWNER|MEMBER|COLLABORATOR)$")
                    and isstr(.comment; "^\\S+#issuecomment-[1-9][0-9]{0,19}$")
                    and (.comment | startswith("https://github.com/\($s.repo)/pull/\($s.pr)#"))))
                and .actor == "operator"
                and (.after as $a | escalation_reasons | index([$a])) != null
                and isint(.iteration; 2) and .iteration <= $s.iteration))
         then empty else "an operator round is malformed" end),
        (if $s.revision == null or isstr($s.revision; "^[0-9a-f]{7,64}$") then empty else "revision must be null or a commit SHA" end),
        (if $s.scope == null or $s.scope == "delta" or $s.scope == "full" then empty else "scope must be null, delta, or full" end),
        (if ($s.findings | type) == "array" and all($s.findings[]; type == "object" and .repo == $s.repo and .pr == $s.pr)
         then empty else "every finding must belong to the pull request of the state" end),
        (if ($s.deferrals | type) == "array" and all($s.deferrals[];
              type == "object" and (.finding_id as $id | $ids | index([$id])) != null
              and (if keys == ["finding_id", "url"] then isstr(.url; "^https://\\S+$") and (.url | length) <= 500
                   else (keys == ["decision", "finding_id", "reason", "url"]
                         or (keys == ["decision", "finding_id", "reason", "revision", "url"] and .decision == "follow-up" and (.revision | oid))
                         or (keys == ["actor", "association", "decision", "finding_id", "proof_digest", "reason", "revision", "url"]
                             and .decision == "drop" and drop_source_ok
                             and isstr(.revision; "^[0-9a-f]{40}$") and .revision == $s.revision
                             and (.proof_digest | proof_digest))
                         or keys == ["actor", "decision", "finding_id", "reason", "url"])
                     and isstr(.reason; "^[^\\x00-\\x1f\\x7f]{1,300}$")
                     and (if .decision == "follow-up" then isstr(.url; "^https://\\S+$") and (.url | length) <= 500
                          elif .decision == "outside-assignment" then .url == null
                          elif .decision == "drop" then drop_source_ok
                            and isstr(.revision; "^[0-9a-f]{40}$") and .revision == $s.revision
                            and (.proof_digest | proof_digest)
                          else false end) end))
         then empty else "a deferral is malformed or names an unknown finding" end),
        # The known points the orchestrator marked; an older state has none. Each names one finding of the state and
        # the task whose link list holds the issue, so every later round checks the link again. `marked` is the finding
        # as it was marked; an entry an older version wrote has none, and the next report of its identity opens it.
        (if ($s | has("known_points") | not) or (($s.known_points | type) == "array"
              and ($s.known_points | map(.finding_id?) | unique | length) == ($s.known_points | length)
              and all($s.known_points[];
                . as $p | type == "object" and (keys == ["base", "category", "covers", "digest", "finding_id", "head", "iteration", "marked", "owner", "scan", "source", "url"]
                  or keys == ["base", "category", "covers", "digest", "finding_id", "fix", "fix_path", "fix_pr", "head", "iteration", "marked", "missing_native_link", "owner", "owner_comment", "owner_content_digest", "reach", "scan", "source", "url"])
                and (.category | IN("linked", "owned-security", "tracked-old"))
                and (.marked | marked_ok)
                and (.digest | proof_digest) and (.head | oid) and (.base | oid)
                and .head == $s.revision and .iteration == $s.iteration
                and (if .category == "tracked-old" then .marked.security and (.marked | whole_project)
                      and .marked.severity != "critical" and .source == "" and .owner == null
                      and (.scan | type) == "object" and (.scan | keys) == ["base_tree", "head_tree"]
                      and all(.scan[]; type == "string")
                     elif .category == "owned-security" then .marked.security and .marked.severity != "critical"
                      and .marked.provenance == "pre-existing"
                      and (.marked | whole_project | not) and isstr(.owner; "^[A-Za-z0-9:_-]{1,100}$") and .scan == null
                      and (if has("fix_pr") then
                        (.owner_comment | type) == "object" and (.owner_comment | keys) == ["author", "body", "id", "updated"]
                        and isstr(.owner_comment.id; "^[1-9][0-9]{0,19}$") and isstr(.owner_comment.author; "^.+$")
                        and (.owner_comment.updated == null or (.owner_comment.updated | type) == "string") and (.owner_comment.body | type) == "string"
                        and isstr(.owner_content_digest; "^[0-9a-f]{64}$")
                        and isstr(.fix_pr; "^https://github\\.com/[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+/pull/[1-9][0-9]{0,8}$")
                        and isstr(.fix_path; "^[A-Za-z0-9_.@/-]{1,500}$") and (.fix_path | contains("..") | not)
                        and (.missing_native_link | type) == "boolean"
                        and (.reach | type) == "object" and (.reach | keys) == ["base_entry", "base_impact", "head_entry", "head_impact"]
                        and isstr(.reach.base_entry; "^[A-Za-z0-9_.:/-]{1,160}$") and .reach.head_entry == .reach.base_entry
                        and isstr(.reach.base_impact; "^[A-Za-z0-9_.:/,-]{1,500}$") and isstr(.reach.head_impact; "^[A-Za-z0-9_.:/,-]{1,500}$")
                        and (((.reach.head_impact | split(",")) - (.reach.base_impact | split(","))) | length == 0)
                        and (.fix | type) == "object" and (.fix | keys) == ["base", "commit", "head", "state"]
                        and (.fix.head | oid) and (.fix.commit | oid) and (.fix.base | oid) and (.fix.state | IN("OPEN", "MERGED"))
                      else true end)
                     else (.marked.security | not) and .owner == null and .scan == null end)
                and any($s.findings[]; .finding_id == $p.finding_id and .status == "known" and (marked_view == $p.marked))
                and isstr(.url; "^https://\\S+$") and (.url | length) <= 500
                and (.category == "tracked-old" or isstr(.source; "^(https://github\\.com/[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+/issues/[1-9][0-9]{0,8}|[A-Z][A-Z0-9_]*-[1-9][0-9]{0,8})$"))
                and isstr(.covers; "^[^\\x00-\\x1f\\x7f]{1,300}$")))
         then empty else "a known point is malformed or names an unknown finding" end),
        # A finding with the status `known` has exactly one known point, which `known --verify` and every evaluation
        # check again. A `known` finding with none would pass both without a check.
        (if ($s.findings | type) == "array" and ($s.known_points // [] | type) == "array" and all($s.findings[];
              . as $f | .status != "known" or ([($s.known_points // [])[] | select(type == "object" and .finding_id == $f.finding_id)] | length) == 1)
         then empty else "a known finding has no known point, or more than one" end),
        (if ($s.transitions | type) == "array" and all($s.transitions[];
              . as $t | type == "object" and (keys == ["actor", "finding_id", "from", "iteration", "to"]
                or keys == ["actor", "association", "decision", "finding_id", "from", "iteration", "proof_digest", "reason", "revision", "to", "url"])
              and (.finding_id as $id | $ids | index([$id])) != null and isint(.iteration; 1) and .iteration <= $s.iteration
              and (.from == null or (.from | status_rank) > 0) and (.to | status_rank) > 0
              and (if .decision == "drop" then .from == .to and drop_source_ok
                    and isstr(.revision; "^[0-9a-f]{40}$") and .revision == $s.rounds[$t.iteration - 1].revision
                    and (.proof_digest | proof_digest) and isstr(.reason; "^[^\\x00-\\x1f\\x7f]{1,300}$")
                    and ($t.revision != $s.revision or any($s.deferrals[]; .decision == "drop" and .finding_id == $t.finding_id and .actor == $t.actor
                      and .association == $t.association and .reason == $t.reason and .url == $t.url
                      and .revision == $t.revision and .proof_digest == $t.proof_digest))
                   elif .to == "dismissed" then isstr(.actor; "^(trusted:(OWNER|MEMBER|COLLABORATOR)|discussed)$")
                   elif .to == "known" then .actor == "orchestrator"
                   elif .to == "needs-verification" and .actor == "orchestrator" then true
                   elif .from == "known" then (.actor == "orchestrator" or .actor == "reviewer")
                   else .actor == "reviewer" end))
         then empty else "a transition is malformed" end),
        # Every status is the end of the finding's own history: no status changes without a recorded transition.
        (if ($s.findings | type) == "array" and ($s.transitions | type) == "array" and all($s.findings[];
              . as $f | ([$s.transitions[] | select(.finding_id == $f.finding_id)] | last | .to?) == $f.status)
         then empty else "a finding status has no matching transition" end)
      ]
    end;

# The verdict of the state under the effective configuration. A state without a review round never converges.
# From the cap round on, the orchestrator judges every blocking finding. A hard blocker that is not security-relevant
# (a Critical, or a severity at or above the threshold) is never deferred: it is fixed (`fix-round`). No fixed round
# limit applies, but a finding still open after `fix_rounds_limit` fix rounds that targeted it escalates to the operator
# (`fix-rounds-spent`) and keeps blocking. A security finding gets up to `security_rounds` more rounds, whose fix is limited to the
# security findings and whose review runs at full depth, and escalates to the operator when they are spent. Every
# other blocking finding is deferrable: the orchestrator decides each one first (`deferral-required`), and what it
# leaves open is fixed in the next round (`fix-round`). `judged` is the round whose decisions are complete.
def verdict($cap; $threshold):
  . as $s
  | ([$s.deferrals[] | . as $d | select(.decision == "drop" or
       (any($s.findings[]; .finding_id == $d.finding_id and (.splinter_provenance | IN("splinter", "leonardo-security"))) | not) or
       (.decision == "follow-up" and .revision == $s.revision)) | .finding_id]) as $deferred
  | [ $s.findings[] | select(is_blocking)
      | select(is_hard($threshold) or (.finding_id as $id | $deferred | index([$id])) == null) ] as $open
  | ($open | map(select(is_hard($threshold) and (security_blocker | not)))) as $hard
  | ($open | map(select(security_blocker))) as $sec
  | ($open | map(select(is_hard($threshold) | not))) as $deferrable
  | ($open | any(($s.fix_targets // {})[.finding_id] // 0 | . >= fix_rounds_limit)) as $spent_fix
  | (if $s.status == "escalated" then "escalated"
     elif $s.iteration == 0 then "continue"
     elif ($open | length) == 0 then "converged"
     elif $s.iteration < $cap then "continue"
     elif ($sec | length) > 0 and $s.iteration >= $cap + security_rounds then "escalated"
     elif $spent_fix then "escalated"
     elif ($deferrable | length) > 0 and ($s.judged // 0) != $s.iteration then "deferral-required"
     elif ($hard | length) > 0 or ($deferrable | length) > 0 then "fix-round"
     else "security-round" end) as $v
  | {
      verdict: $v,
      escalation_reason: (if $s.status == "escalated" then $s.escalation_reason
                          elif $v == "escalated" and ($sec | length) > 0 and $s.iteration >= $cap + security_rounds then "security-rounds-spent"
                          elif $v == "escalated" then "fix-rounds-spent" else null end),
      open: $open,
      security: $sec,
      deferrable: $deferrable
    };

def brief: {finding_id, severity, security, splinter_provenance: (.splinter_provenance // "unknown"), security_assessment: (.security_assessment // "unknown"), eligibility, status, file, line};

def output($cap; $threshold; $carried):
  . as $s
  | verdict($cap; $threshold) as $v
  | ($v.open | map(select(($s.fix_targets // {})[.finding_id] // 0 | . >= fix_rounds_limit))) as $fix_open
  | {
      verdict: $v.verdict,
      status: $s.status,
      escalation_reason: $s.escalation_reason,
      iteration: $s.iteration,
      max_iterations: $cap,
      blocking_threshold: $threshold,
      reason: (if $v.verdict == "converged" then "no blocking finding is left"
               elif $v.verdict == "continue" and $s.iteration == 0 then "no review round is recorded yet"
               elif $v.verdict == "continue" then "\($v.open | length) blocking finding(s) are left after round \($s.iteration) of \($cap)"
               elif $v.verdict == "deferral-required" then "the round cap of \($cap) is reached; \($v.deferrable | length) blocking finding(s) are left that are neither security-relevant nor at or above the blocking threshold: the orchestrator decides each one (defer it as a follow-up, judge it outside the assignment, or leave it to be fixed), then evaluates with --final"
               elif $v.verdict == "fix-round" then "the round cap of \($cap) is reached and \($v.open | length) blocking finding(s) are left: round \($s.iteration + 1) fixes them and is reviewed at full depth"
               elif $v.verdict == "security-round" then "the round cap of \($cap) is reached and \($v.security | length) security finding(s) are left: round \($s.iteration + 1) of at most \($cap + security_rounds) fixes only them and is reviewed at full depth"
               elif $s.escalation_reason == "security-rounds-spent" then "the round cap of \($cap) and the \(security_rounds) security rounds after it are spent, and \($v.security | length) security finding(s) are left: the operator decides"
               elif $s.escalation_reason == "fix-rounds-spent" then "\($fix_open | length) blocking finding(s) are still open after \(fix_rounds_limit) fix rounds that targeted them: the orchestrator found no path, so the operator decides"
               else "the loop is escalated" end),
      counts: {
        new: ($s.rounds | map(.new) | add // 0),
        confirmed: ($s.findings | map(select(.status == "confirmed")) | length),
        resolved: ($s.findings | map(select(.status == "resolved")) | length),
        dismissed: ($s.findings | map(select(.status == "dismissed")) | length),
        reopened: ($s.rounds | map(.reopened) | add // 0),
        needs_verification: ($s.findings | map(select(.status == "needs-verification")) | length),
        deferred: ($s.deferrals | length),
        known: ([($s.known_points // [])[] | select(.category != "tracked-old")] | length),
        tracked_old: ([($s.known_points // [])[] | select(.category == "tracked-old")] | length),
        security_reported: ([$s.findings[] | select(.security and (.status == "known" or is_open))] | length),
        security_blocking: ($v.security | length),
        remaining_blocking: ($v.open | length)
      },
      rounds: ($s.rounds | map({iteration, new, resolved, reopened, remaining_blocking, verdict})),
      blocking: ($v.open | map(brief)),
      deferrable: ($v.deferrable | map(brief)),
      decisions: ($s.deferrals | map(if .decision == "drop" then {finding_id, decision, actor, association, reason, url, revision, proof_digest} else {finding_id, decision, reason, url} end)),
      carried: $carried
    };

# Apply a verdict to the state's own status. Escalation is terminal; nothing reopens an escalated loop. The final
# evaluation of a round closes the decisions of the orchestrator: what it left open is fixed in the next round.
def settle($cap; $threshold; $final):
  (if $final and .status != "escalated" and verdict($cap; $threshold).verdict == "deferral-required" then .judged = .iteration else . end)
  | verdict($cap; $threshold) as $v
  | if .status == "escalated" then .
    elif $v.verdict == "converged" then .status = "converged" | .escalation_reason = null
    elif $v.verdict == "escalated" then .status = "escalated" | .escalation_reason = $v.escalation_reason
    else .status = "open" | .escalation_reason = null end;

# A first report of a finding is a new finding, and a second report with evidence confirms it.
def lift: if . == "new" then "confirmed" else . end;

# An open finding $p merged with a report $c of its identity: the stronger status and severity, and either security flag.
def merge_open($c; $p; $fresh):
  ([($c.status | lift), ($p.status | lift)] | max_by(status_rank)) as $st
  | $c
  | .status = $st
  | .severity = ([$c.severity, $p.severity] | max_by(severity_rank))
  | if ($c | ordinary_finding) and ($p | ordinary_finding) then .
    else ($fresh and ($c.splinter_provenance | IN("splinter", "leonardo-security")) and ($c | valid_assessment_fields)
          and ($p.security_assessment != "met" or ($p | any_s_met))) as $trusted
      | .s1 = reassess_condition(($c.s1 | condition_or_unknown); ($p.s1 | condition_or_unknown); $trusted)
      | .s2 = reassess_condition(($c.s2 | condition_or_unknown); ($p.s2 | condition_or_unknown); $trusted)
      | .s3 = reassess_condition(($c.s3 | condition_or_unknown); ($p.s3 | condition_or_unknown); $trusted)
      | .security = ($c.security or ($p.security and (($trusted and ($c.security | not) and $c.security_assessment == "not-met"
                         and ($c | all_s_not_met) and ($p.security_assessment // "unknown") == "unknown") | not))
                     or any([.s1, .s2, .s3][]; .result == "met"))
      | .splinter_provenance = (if ($c.splinter_provenance | IN("splinter", "leonardo-security")) then $c.splinter_provenance
                                else ($p.splinter_provenance // "not-splinter") end)
      | .security_assessment = assessment_from_conditions(.security; [.s1, .s2, .s3])
    end
  | .evidence = (if $st == "confirmed" then ($c.evidence // $p.evidence) else $c.evidence end);

# The provenance a finding has once the state knows it: `regression` is never lost. The label of a later report is
# relative to the delta of its own round (`pre-existing — carried from round N`), so it never shows that this pull
# request did not introduce the defect; the first round that called it a regression stays the proof.
def keep_regression($p):
  if $p != null and $p.provenance == "regression" then .provenance = "regression" else . end;

# One finding a round report carries, merged with the state's finding of the same identity ($prev maps the
# identity to the stored finding, $marks maps it to the finding as its known point was marked). A closed finding
# reopens, an open one keeps the stronger status and severity. A known point stays known only when the report is one
# finding that repeats the marked one: any other report of the identity (a second defect merged into it, another line
# or text, a higher severity, another security flag) opens it as the finding it was, merged with the report.
def merge_reported($prev; $marks; $fresh; $discussed):
  . as $c0 | $prev[$c0.finding_id] as $p
  | ($c0 | keep_regression($p)) as $c
  | if $p == null then {rec: $c, from: null, carried: false}
    # The same identity as a discussed finding is the discussed point: it stays closed while it is no security finding.
    elif $p.status == "dismissed" and ($discussed | index([$p.finding_id])) != null and ($c | discussable) then
      {rec: $p, from: $p.status, carried: false}
    elif $p.status == "known" and $c.reports == 1 and ($c | marked_view) == $marks[$c.finding_id] then
      {rec: ($c | .status = "known"), from: $p.status, carried: false}
    elif $p.status == "known" then
      {rec: merge_open($c; ($p | .status = (if .evidence == null then "needs-verification" else "confirmed" end)); $fresh), from: $p.status, carried: false}
    elif ($p.status == "resolved" or $p.status == "dismissed") then
      {rec: merge_open($c; ($p | .status = $c.status); $fresh), from: $p.status, carried: false}
    else
      {rec: merge_open($c; $p; $fresh), from: $p.status, carried: false}
    end
  | .rec |= (if is_open and .status != "confirmed" and eligibility == "reassess" then .status = "needs-verification" else . end);

# The counters of one round: what its moves did, and the status mix of the findings after them.
def round_counts($moves; $next):
  {
    new: ($moves | map(select(.from == null)) | length),
    confirmed: ($next.findings | map(select(.status == "confirmed")) | length),
    resolved: ($moves | map(select(.to == "resolved")) | length),
    dismissed: ($next.findings | map(select(.status == "dismissed")) | length),
    reopened: ($moves | map(select((.from == "resolved" or .from == "dismissed") and (.to | . == "confirmed" or . == "needs-verification"))) | length),
    needs_verification: ($next.findings | map(select(.status == "needs-verification")) | length)
  };

# The known points a merge of round records keeps: an entry leaves the list when its finding leaves the status known.
def keep_known_points($merged; $n):
  ([$merged[] | select(.rec.status == "known") | .rec.finding_id]) as $kept
  | if has("known_points") then .known_points |= map(select(.finding_id as $id | $kept | index([$id]) != null)
    | .iteration = $n) else . end;

# Move the known points $ids back to an open finding, as the orchestrator: the comparison no longer matches, or the
# link no longer passes the checks of `known`. A finding with evidence blocks again, one without needs verification.
def reopen_known($ids):
  .iteration as $n
  | reduce $ids[] as $id (.;
      ((.findings[] | select(.finding_id == $id)) | if eligibility != "reassess" and .evidence != null then "confirmed" else "needs-verification" end) as $to
      | .transitions += [{iteration: $n, finding_id: $id, from: "known", to: $to, actor: "orchestrator"}]
      | .findings = (.findings | map(if .finding_id == $id then .status = $to else . end))
      | .known_points = ((.known_points // []) | map(select(.finding_id != $id))));

# The entry of the last round shows its verdict after the orchestrator's comparison of that round.
def refresh_round($cap; $threshold):
  verdict($cap; $threshold) as $v
  | if (.rounds | length) > 0 then .rounds[-1] |= (.remaining_blocking = ($v.open | length) | .verdict = $v.verdict) else . end;
EOF

# Merge one round into the state. Reads the state; $cur is the round's records, $changed the delta's paths or
# null. A finding the round carries keeps its identity; one it no longer carries is resolved by the reviewer's
# re-read. The one exception is a delta round and a blocking finding whose file is outside the delta: that round
# never read the file, so the finding stays open. A round counts as a delta round unless `scope` recorded
# `full` for it, and round 1 is always full. A non-security point that only needed verification may leave on any
# round: the reviewer's own check settled it.
JQ_RECORD=''
IFS= read -r -d '' JQ_RECORD <<'EOF' || true
. as $s
| ($s.iteration + 1) as $n
| ($s.findings | map({key: .finding_id, value: .}) | from_entries) as $prev
| ($cur | map({key: .finding_id, value: .}) | from_entries) as $now
| (($s.known_points // []) | map({key: .finding_id, value: .marked}) | from_entries) as $marks
| (if $s.iteration == 0 then "full" else ($s.scope // "delta") end) as $scope
| ($s | verdict($cap; $threshold)) as $before
| (reduce (if $before.verdict == "fix-round" then $before.open[] else empty end) as $f
    (($s.fix_targets // {}); .[$f.finding_id] = ((.[$f.finding_id] // 0) + 1))) as $targets
| ($s | discussed_ids) as $discussed
| [ $cur[] | merge_reported($prev; $marks; true; $discussed) ]
  + [ $s.findings[] | select($now[.finding_id] == null) | . as $f
      | if ($f | is_open | not) then {rec: $f, from: $f.status, carried: false}
        elif $scope == "delta" and $changed != null and ($f | outside_delta($changed)) then {rec: $f, from: $f.status, carried: true}
        else {rec: ($f | .status = "resolved" | .revision = $rev | .time = $time), from: $f.status, carried: false} end ]
  | . as $merged
  | [ $merged[] | select(.from != .rec.status)
      | {iteration: $n, finding_id: .rec.finding_id, from, to: .rec.status, actor: "reviewer"} ] as $moves
  | $s
  | .iteration = $n
  | .deferrals |= map(select(.revision == null or .revision == $rev))
  | .revision = $rev
  | .scope = null
  | .findings = ($merged | map(.rec) | sort_by(.finding_id))
  | (if ($targets | length) > 0 then .fix_targets = $targets else . end)
  | keep_known_points($merged; .iteration)
  | .transitions += $moves
  | . as $next
  | verdict($cap; $threshold) as $v
  | .rounds += [{iteration: $n, revision: $rev} + round_counts($moves; $next) + {remaining_blocking: ($v.open | length), verdict: $v.verdict}]
  | settle($cap; $threshold; false)
  | {state: ., carried: ($merged | map(select(.carried) | .rec.finding_id))}
EOF

# Add the findings of a late report to the last recorded round. Reads the state; $cur is the late report's records.
# The round count does not move, and no finding the report omits changes: a late view reads only what it
# reports. A new finding counts as new in the last round, a closed finding it reports again reopens, and the
# round's own counters and verdict are computed again from the findings, as `record` computes them.
JQ_LATE=''
IFS= read -r -d '' JQ_LATE <<'EOF' || true
. as $s
| $s.iteration as $n
| ($s.findings | map({key: .finding_id, value: .}) | from_entries) as $prev
| ($cur | map({key: .finding_id, value: .}) | from_entries) as $now
| (($s.known_points // []) | map({key: .finding_id, value: .marked}) | from_entries) as $marks
| ($s | discussed_ids) as $discussed
| ([ $cur[] | merge_reported($prev; $marks; false; $discussed) ]
   + [ $s.findings[] | select($now[.finding_id] == null) | {rec: ., from: .status, carried: false} ]) as $merged
| [ $merged[] | select(.from != .rec.status)
    | {iteration: $n, finding_id: .rec.finding_id, from, to: .rec.status, actor: "reviewer"} ] as $moves
| $s
| .findings = ($merged | map(.rec) | sort_by(.finding_id))
| keep_known_points($merged; .iteration)
| .transitions += $moves
| . as $next
| verdict($cap; $threshold) as $v
| round_counts($moves; $next) as $c
| .rounds[-1] |= (
    .new += $c.new
    | .reopened += $c.reopened
    | .confirmed = $c.confirmed
    | .dismissed = $c.dismissed
    | .needs_verification = $c.needs_verification
    | .remaining_blocking = ($v.open | length)
    | .verdict = $v.verdict)
| settle($cap; $threshold; false)
EOF

# effective_config [<state file>] — the round cap and the blocking threshold of the default-branch manifest, as
# `<cap> <threshold>`. A value outside its range falls back to the default and is named on stderr. A cap that
# the manifest does not set is the default of a project whose CI runs, or `NO_CI_CAP` for a state that `init --no-ci`
# marked: the manifest value always wins.
effective_config() {
  local config default="$DEFAULT_CAP"
  if [[ -n "${1:-}" ]] && jq -e '.ci == false' "$1" >/dev/null 2>&1; then
    default="$NO_CI_CAP"
  fi
  config="$(manifest_config "$default")"
  [[ "$config" =~ ^[0-9]+\ (critical|high|medium|low)$ ]] || config="$default critical"
  printf '%s\n' "$config"
}

manifest_config() {
  local manifest default_cap="$1"
  manifest="$("$HERE/read-manifest.sh" 2>/dev/null)" || { [[ $? -ne 3 ]] || "$HERE/read-manifest.sh" >/dev/null || true; manifest='{}'; }
  printf '%s' "$manifest" | jq -r --argjson def "$default_cap" --argjson max "$MAX_CAP" '
    (if type == "object" and (.review | type) == "object" then .review else {} end) as $r
    | $r["max-iterations"] as $c
    | $r["blocking-threshold"] as $t
    | ($c | type == "number" and floor == . and . >= 1 and . <= $max) as $cok
    | ($t | type == "string" and (. as $x | ["critical", "high", "medium", "low"] | index([$x])) != null) as $tok
    | (if $c != null and ($cok | not) then "refused: review.max-iterations must be an integer from 1 to \($max); using \($def)" else empty end),
      (if $t != null and ($tok | not) then "refused: review.blocking-threshold must be critical, high, medium, or low; using critical" else empty end),
      "config \(if $cok then $c else $def end) \(if $tok then $t else "critical" end)"' 2>/dev/null \
    | while IFS= read -r line; do
      case "$line" in
      config\ *) printf '%s\n' "${line#config }" ;;
      *) echo "$PROG: $line" >&2 ;;
      esac
    done
}

# check_writable <file> — refuse a state path outside the git-ignored run directory of the git toplevel
# (the guard `state-path.sh` shares with `quiet-run-check.sh`).
check_writable() {
  local problem
  problem="$(state_path_problem "$1")" || fail 3 "$problem"
}

# Validate persisted state and a proposed replacement against the same state and finding schemas.
validate_state() {
  local file="$1" findings="$TMP/validate-findings.jsonl" problems
  [[ -f "$file" && -r "$file" ]] || fail 3 "the review state is missing or unreadable; the loop is not converged: $(state_path_display "$file")"
  if ! jq -e -s 'length == 1' "$file" >/dev/null 2>&1; then
    fail 3 "the review state is not one JSON document; the loop is not converged"
  fi
  if ! problems="$(jq -r -L "$SKILL_ROOT/_shared" "$JQ_STATE"' state_errors[]' "$file" 2>&1)"; then
    fail 3 "the state validator failed: $(state_path_display "$problems")"
  fi
  if [[ -z "$problems" ]]; then
    jq -c '.findings[]' "$file" >"$findings"
    if [[ -s "$findings" ]] && ! problems="$("$SKILL_ROOT/_shared/extract-findings.sh" --validate "$findings" 2>&1 >/dev/null)"; then
      fail 3 "the finding validator refused the state: $(state_path_display "$problems")"
    fi
  fi
  if [[ -n "$problems" ]]; then
    while IFS= read -r line; do
      echo "$PROG: invalid review state: $(state_path_display "$line")" >&2
    done <<<"$problems"
    fail 3 "the review state is invalid; the loop is not converged"
  fi
}

# Load a valid state and normalize historical decisions for a new review.
load_state() {
  local file="$1" out="$2"
  validate_state "$file"
  # A state that an earlier version wrote loads as history only: a retired escalation reason no longer closes the loop,
  # and a deferral without a decision reads as a follow-up. A closed decision with incomplete S1-S3 evidence becomes
  # an auditable needs-verification transition; its finding is retained but can no longer bypass the filing bar.
  jq -c -L "$SKILL_ROOT/_shared" "$JQ_STATE"'
    (if .status == "escalated" and (.escalation_reason as $r | retired_escalation_reasons | index([$r])) != null
     then .status = "open" | .escalation_reason = null else . end)
    | .deferrals |= map(if has("decision") then . else {decision: "follow-up", finding_id, reason: "recorded before decisions carried a reason", url} end)
    | discussed_ids as $discussed
    | [.findings[] | select((.status == "known" and (can_check_known | not))
         or (.status == "dismissed" and eligibility != "eligible" and ((.finding_id as $id | $discussed | index([$id])) == null or (discussable | not))))
       | {finding_id, from: .status}] as $reassess
    | reduce $reassess[] as $r (.;
        .transitions += [{iteration: .iteration, finding_id: $r.finding_id, from: $r.from, to: "needs-verification", actor: "orchestrator"}]
        | .findings |= map(if .finding_id == $r.finding_id then .status = "needs-verification" else . end)
        | .known_points = ((.known_points // []) | map(select(.finding_id != $r.finding_id))))' "$file" >"$out"
}

# write_state <json-file> <file> — replace the state atomically.
write_state() {
  local json="$1" file="$2" out
  check_writable "$file"
  validate_state "$json"
  out="$(mktemp "$file.XXXXXX")"
  jq -c . "$json" >"$out"
  mv -f "$out" "$file"
}

# read_paths <file|-> <out> — the changed paths as a JSON array of strings. Paths are data only.
read_paths() {
  local input="$1" out="$2"
  if [[ "$input" == '-' ]]; then
    head -n "$MAX_CHANGED_FILES" >"$out.raw"
  else
    [[ -f "$input" ]] || fail 3 "changed-files list not found: $(state_path_display "$input")"
    head -n "$MAX_CHANGED_FILES" <"$input" >"$out.raw"
  fi
  jq -R -s -c 'split("\n") | map(gsub("[\\x00-\\x1f\\x7f]"; "") | sub("^(\\./)+"; "") | .[0:300]) | map(select(. != "" and . != ".")) | unique' "$out.raw" >"$out"
}

new_tmp() {
  TMP="$(mktemp -d)"
  trap 'rm -rf -- "$TMP"' EXIT
}

cmd_init() {
  local state='' repo='' pr='' no_ci=false
  while [[ $# -gt 0 ]]; do
    case "$1" in
    --state) [[ $# -ge 2 ]] || die_usage '--state needs a value'; state="$2"; shift 2 ;;
    --repo) [[ $# -ge 2 ]] || die_usage '--repo needs a value'; repo="$2"; shift 2 ;;
    --pr) [[ $# -ge 2 ]] || die_usage '--pr needs a value'; pr="$2"; shift 2 ;;
    --no-ci) no_ci=true; shift ;;
    *) die_usage "unknown argument: $(state_path_display "$1")" ;;
    esac
  done
  [[ -n "$state" ]] || die_usage '--state is required'
  [[ "$repo" =~ ^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$ ]] || die_usage "--repo must be owner/name, got: $(state_path_display "$repo")"
  [[ "$pr" =~ ^[1-9][0-9]{0,8}$ ]] || die_usage "--pr must be a positive integer, got: $(state_path_display "$pr")"
  check_writable "$state"

  local config cap threshold
  new_tmp

  # An existing state is resumed, never replaced: a fresh state would reset the round count. An invalid one
  # stops the loop instead of being overwritten. `--no-ci` on a resume marks the state too, so a CI that stopped
  # running after the first round (a billing failure) lifts the cap to the one of a project without CI.
  if [[ -e "$state" ]]; then
    load_state "$state" "$TMP/state.json"
    jq -e --arg repo "$repo" --argjson pr "$pr" '.repo == $repo and .pr == $pr' "$TMP/state.json" >/dev/null \
      || fail 3 "the review state belongs to another pull request; refusing to replace it"
    if [[ "$no_ci" == true ]] && ! jq -e '.ci == false' "$TMP/state.json" >/dev/null; then
      jq -c '.ci = false' "$TMP/state.json" >"$TMP/marked.json"
      write_state "$TMP/marked.json" "$state"
      cp "$TMP/marked.json" "$TMP/state.json"
    fi
    config="$(effective_config "$TMP/state.json")"
    cap="${config%% *}"
    threshold="${config#* }"
    jq -c --argjson cap "$cap" --arg t "$threshold" \
      '{resumed: true, iteration, status, max_iterations: $cap, blocking_threshold: $t}' "$TMP/state.json"
    return 0
  fi

  jq -n -c --argjson no_ci "$no_ci" '{schema: 1, iteration: 0, ci: (if $no_ci then false else null end)}' >"$TMP/mark.json"
  config="$(effective_config "$TMP/mark.json")"
  cap="${config%% *}"
  threshold="${config#* }"
  jq -n -c --arg repo "$repo" --argjson pr "$pr" --argjson cap "$cap" --arg t "$threshold" --argjson no_ci "$no_ci" \
    '{schema: 1, repo: $repo, pr: $pr, iteration: 0, max_iterations: $cap, blocking_threshold: $t, status: "open",
      escalation_reason: null, revision: null, scope: null, findings: [], deferrals: [], transitions: [], rounds: []}
      | if $no_ci then .ci = false else . end' >"$TMP/new.json"
  write_state "$TMP/new.json" "$state"
  jq -c '{resumed: false, iteration, status, max_iterations, blocking_threshold}' "$TMP/new.json"
}

cmd_record() {
  local state='' input='' changed='' operator_round=false
  while [[ $# -gt 0 ]]; do
    case "$1" in
    --state) [[ $# -ge 2 ]] || die_usage '--state needs a value'; state="$2"; shift 2 ;;
    --input) [[ $# -ge 2 ]] || die_usage '--input needs a value'; input="$2"; shift 2 ;;
    --changed-files) [[ $# -ge 2 ]] || die_usage '--changed-files needs a value'; changed="$2"; shift 2 ;;
    --operator-round) operator_round=true; shift ;;
    *) die_usage "unknown argument: $(state_path_display "$1")" ;;
    esac
  done
  [[ -n "$state" ]] || die_usage '--state is required'
  [[ -n "$input" ]] || die_usage '--input is required'
  [[ "$input" != '-' || "$changed" != '-' ]] || die_usage '--input and --changed-files cannot both read standard input'
  check_writable "$state"
  new_tmp
  load_state "$state" "$TMP/state.json"

  local config cap threshold iteration status
  config="$(effective_config "$TMP/state.json")"
  cap="${config%% *}"
  threshold="${config#* }"
  iteration="$(jq -r '.iteration' "$TMP/state.json")"
  status="$(jq -r '.status' "$TMP/state.json")"
  if [[ "$status" == 'escalated' ]]; then
    [[ "$operator_round" == true ]] || fail 5 "the loop escalated; no further automatic review round starts"
  elif [[ "$operator_round" == true ]]; then
    fail 4 "an operator round is recorded only after the loop escalated; the state is unchanged"
  elif [[ "$status" != 'converged' && "$iteration" -ge "$cap" ]]; then
    # From the cap on, a round starts only as a round of the orchestrator's judgment: a fix round, a security
    # round, or the round of a loop that converged and then changed. While the orchestrator has still to decide the
    # deferrable findings of the last round, no round starts. The verdict decides it, never the caller.
    local current
    current="$(jq -r -L "$SKILL_ROOT/_shared" --argjson cap "$cap" --arg threshold "$threshold" "$JQ_STATE"' verdict($cap; $threshold).verdict' "$TMP/state.json")"
    [[ "$current" == 'security-round' || "$current" == 'fix-round' ]] \
      || fail 5 "the round cap of $cap is reached and the verdict is $current, not fix-round or security-round; decide the deferrable findings and run evaluate --final first"
  fi
  if [[ "$iteration" -gt 0 && -z "$changed" ]]; then
    die_usage '--changed-files is required once an earlier round exists'
  fi
  # An escalated loop takes one more round only on the operator's own instruction in the chat of the session. The
  # round reopens the loop and changes no finding: every finding it reports counts as in every other round.
  if [[ "$operator_round" == true ]]; then
    jq -c --argjson n "$((iteration + 1))" \
      '.operator_rounds = ((.operator_rounds // []) + [{iteration: $n, actor: "operator", after: .escalation_reason}])
        | .status = "open" | .escalation_reason = null' "$TMP/state.json" >"$TMP/operator.json"
    mv "$TMP/operator.json" "$TMP/state.json"
  fi
  # Every round checks each known point again before it merges its own findings: a point whose link no longer passes
  # the checks of `known` is an open finding of this round.
  reverify_known "$TMP/state.json" "$cap" "$threshold" false


  local repo pr
  repo="$(jq -r '.repo' "$TMP/state.json")"
  pr="$(jq -r '.pr' "$TMP/state.json")"
  if [[ "$input" == '-' ]]; then
    cat >"$TMP/report.md"
    input="$TMP/report.md"
  fi
  "$SKILL_ROOT/_shared/extract-findings.sh" --header --input "$input" >"$TMP/header.json" \
    || fail 3 "the round report could not be read; nothing was recorded"
  "$SKILL_ROOT/_shared/extract-findings.sh" --round --repo "$repo" --pr "$pr" --input "$input" >"$TMP/round.jsonl" \
    || fail 3 "the round report could not be read; nothing was recorded"

  if [[ "$(jq -r '.revision' "$TMP/state.json")" != "$(jq -r '.revision' "$TMP/header.json")" ]]; then
    jq -c -L "$SKILL_ROOT/_shared" "$JQ_STATE"' reopen_known([(.known_points // [])[].finding_id])' \
      "$TMP/state.json" >"$TMP/reopened.json"
    mv -f "$TMP/reopened.json" "$TMP/state.json"
  fi

  local paths='null'
  if [[ -n "$changed" ]]; then
    read_paths "$changed" "$TMP/changed.json"
    paths="$(cat "$TMP/changed.json")"
  fi

  jq -c -s -L "$SKILL_ROOT/_shared" --slurpfile s "$TMP/state.json" --argjson changed "$paths" \
    --arg rev "$(jq -r '.revision' "$TMP/header.json")" --arg time "$(jq -r '.time' "$TMP/header.json")" \
    --argjson cap "$cap" --arg threshold "$threshold" \
    "$JQ_STATE"$'\n'". as \$cur | \$s[0] | $JQ_RECORD" "$TMP/round.jsonl" >"$TMP/merged.json"
  jq -c --argjson cap "$cap" '.state | .max_iterations = $cap' "$TMP/merged.json" \
    | jq -c --arg t "$threshold" '.blocking_threshold = $t' >"$TMP/next.json"
  write_state "$TMP/next.json" "$state"
  jq -c -L "$SKILL_ROOT/_shared" --argjson cap "$cap" --arg threshold "$threshold" --argjson carried "$(jq -c '.carried' "$TMP/merged.json")" \
    "$JQ_STATE"' output($cap; $threshold; $carried)' "$TMP/next.json"
}

cmd_late() {
  local state='' input=''
  while [[ $# -gt 0 ]]; do
    case "$1" in
    --state) [[ $# -ge 2 ]] || die_usage '--state needs a value'; state="$2"; shift 2 ;;
    --input) [[ $# -ge 2 ]] || die_usage '--input needs a value'; input="$2"; shift 2 ;;
    *) die_usage "unknown argument: $(state_path_display "$1")" ;;
    esac
  done
  [[ -n "$state" ]] || die_usage '--state is required'
  [[ -n "$input" ]] || die_usage '--input is required'
  check_writable "$state"
  new_tmp
  load_state "$state" "$TMP/state.json"

  local iteration
  iteration="$(jq -r '.iteration' "$TMP/state.json")"
  [[ "$iteration" -gt 0 ]] || fail 4 "no review round is recorded yet; a late finding has no round to count for"
  [[ "$(jq -r '.status' "$TMP/state.json")" != 'escalated' ]] \
    || fail 5 "the loop escalated; a late finding opens no further automatic review round"

  local repo pr
  repo="$(jq -r '.repo' "$TMP/state.json")"
  pr="$(jq -r '.pr' "$TMP/state.json")"
  if [[ "$input" == '-' ]]; then
    cat >"$TMP/report.md"
    input="$TMP/report.md"
  fi
  "$SKILL_ROOT/_shared/extract-findings.sh" --header --input "$input" >"$TMP/header.json" \
    || fail 3 "the round report could not be read; nothing was recorded"
  "$SKILL_ROOT/_shared/extract-findings.sh" --round --repo "$repo" --pr "$pr" --input "$input" >"$TMP/round.jsonl" \
    || fail 3 "the round report could not be read; nothing was recorded"

  # A late view belongs to the last recorded round only: the report names that round's revision and carries a
  # A late view establishes Splinter provenance. Missing assessments stay unknown.
  jq -e -s --slurpfile s "$TMP/state.json" --slurpfile h "$TMP/header.json" \
    'length > 0 and $h[0].revision == $s[0].rounds[-1].revision' "$TMP/round.jsonl" >/dev/null \
    || fail 4 "a late report must carry at least one finding and the revision of the last recorded round; nothing was recorded"
  jq -c '.splinter_provenance = "splinter"
    | if has("security_assessment") then . else
       .security_assessment = "unknown" | .s1 = {result:"unknown",evidence:null} | .s2 = .s1 | .s3 = .s1 end' "$TMP/round.jsonl" >"$TMP/round-security.jsonl"
  mv "$TMP/round-security.jsonl" "$TMP/round.jsonl"

  local config cap threshold
  config="$(effective_config "$TMP/state.json")"
  cap="${config%% *}"
  threshold="${config#* }"
  jq -c -s -L "$SKILL_ROOT/_shared" --slurpfile s "$TMP/state.json" --argjson cap "$cap" --arg threshold "$threshold" \
    "$JQ_STATE"$'\n'". as \$cur | \$s[0] | $JQ_LATE" "$TMP/round.jsonl" >"$TMP/next.json"
  jq -c --argjson cap "$cap" --arg t "$threshold" '.max_iterations = $cap | .blocking_threshold = $t' "$TMP/next.json" >"$TMP/next2.json"
  write_state "$TMP/next2.json" "$state"
  jq -c -L "$SKILL_ROOT/_shared" --argjson cap "$cap" --arg threshold "$threshold" "$JQ_STATE"' output($cap; $threshold; [])' "$TMP/next2.json"
}

cmd_evaluate() {
  local state='' final=false
  while [[ $# -gt 0 ]]; do
    case "$1" in
    --state) [[ $# -ge 2 ]] || die_usage '--state needs a value'; state="$2"; shift 2 ;;
    --final) final=true; shift ;;
    *) die_usage "unknown argument: $(state_path_display "$1")" ;;
    esac
  done
  [[ -n "$state" ]] || die_usage '--state is required'
  new_tmp
  load_state "$state" "$TMP/state.json"

  local config cap threshold
  config="$(effective_config "$TMP/state.json")"
  cap="${config%% *}"
  threshold="${config#* }"
  # Every evaluation checks each known point again, so the verdict never counts a link that no longer holds. A point
  # that is open again is written to the state.
  jq -c . "$state" >"$TMP/before.json"
  reverify_known "$TMP/state.json" "$cap" "$threshold" true
  if ! cmp -s "$TMP/before.json" "$TMP/state.json"; then
    check_writable "$state"
    write_state "$TMP/state.json" "$state"
  fi
  if [[ "$final" == true ]]; then
    check_writable "$state"
    jq -c -L "$SKILL_ROOT/_shared" --argjson cap "$cap" --arg threshold "$threshold" "$JQ_STATE"' settle($cap; $threshold; true)' \
      "$TMP/state.json" >"$TMP/next.json"
    if ! cmp -s <(jq -c . "$TMP/state.json") "$TMP/next.json"; then
      write_state "$TMP/next.json" "$state"
    fi
    cp "$TMP/next.json" "$TMP/state.json"
  fi
  jq -c -L "$SKILL_ROOT/_shared" --argjson cap "$cap" --arg threshold "$threshold" "$JQ_STATE"' output($cap; $threshold; [])' "$TMP/state.json"
}

cmd_scope() {
  local state='' changed='' numstat=''
  while [[ $# -gt 0 ]]; do
    case "$1" in
    --state) [[ $# -ge 2 ]] || die_usage '--state needs a value'; state="$2"; shift 2 ;;
    --changed-files) [[ $# -ge 2 ]] || die_usage '--changed-files needs a value'; changed="$2"; shift 2 ;;
    --numstat) [[ $# -ge 2 ]] || die_usage '--numstat needs a value'; numstat="$2"; shift 2 ;;
    *) die_usage "unknown argument: $(state_path_display "$1")" ;;
    esac
  done
  [[ -n "$state" ]] || die_usage '--state is required'
  [[ -n "$changed" ]] || die_usage '--changed-files is required'
  [[ "$changed" != '-' || "$numstat" != '-' ]] || die_usage '--changed-files and --numstat cannot both read standard input'
  check_writable "$state"
  new_tmp
  load_state "$state" "$TMP/state.json"
  read_paths "$changed" "$TMP/changed.json"
  local config cap
  config="$(effective_config "$TMP/state.json")"
  cap="${config%% *}"

  # The size of the delta: its changed lines (added plus deleted) from `git diff --no-renames --numstat`. The size
  # is known only when every line is a well-formed text entry and the entries name exactly the changed paths. An
  # empty or partial list, a binary entry, a rename (`old => new`), and a line in another shape make it unknown,
  # because a failed or mismatched diff must never read as small.
  local lines='null'
  if [[ -n "$numstat" ]]; then
    if [[ "$numstat" == '-' ]]; then
      head -n "$MAX_CHANGED_FILES" >"$TMP/numstat.raw"
    else
      [[ -f "$numstat" ]] || fail 3 "numstat list not found: $(state_path_display "$numstat")"
      head -n "$MAX_CHANGED_FILES" <"$numstat" >"$TMP/numstat.raw"
    fi
    lines="$(jq -R -s --slurpfile changed "$TMP/changed.json" '[split("\n")[] | select(test("\\S")) | split("\t")] as $rows
      | if ($rows | length) > 0
           and all($rows[]; length == 3 and (.[0] | test("^[0-9]{1,9}$")) and (.[1] | test("^[0-9]{1,9}$"))
             and (.[2] | contains(" => ") | not))
           and ($rows | map(.[2] | gsub("[\\x00-\\x1f\\x7f]"; "") | sub("^(\\./)+"; "") | .[0:300]) | unique) == $changed[0]
        then $rows | map((.[0] | tonumber) + (.[1] | tonumber)) | add else null end' "$TMP/numstat.raw")"
  fi

  # A narrow delta is not enough when it touches a surface whose regressions sit outside the changed lines.
  # The surfaces are the risk classifier's own, so the two never disagree on what is sensitive.
  local signals=''
  if [[ "$(jq 'length' "$TMP/changed.json")" -gt 0 ]]; then
    jq -r '.[]' "$TMP/changed.json" >"$TMP/changed.txt"
    signals="$("$HERE/classify-risk.sh" --files "$TMP/changed.txt" 2>/dev/null | sed -n 's/^signal=[^|]*|\([a-z-]*\)|.*/\1/p' || true)"
  fi
  # The next `record` reads the scope stored here: a blocking finding outside a delta round stays open.
  jq -c -L "$SKILL_ROOT/_shared" --arg signals "$signals" --slurpfile changed "$TMP/changed.json" --argjson lines "$lines" \
    --argjson max_files "$SMALL_DELTA_FILES" --argjson max_lines "$SMALL_DELTA_LINES" --argjson cap "$cap" "$JQ_STATE"'
    ($signals | split("\n") | map(select(. != ""))) as $sig
    | [ (if .iteration == 0 then "first-round" else empty end),
        (if (.rounds | last | .reopened? // 0) > 0 then "regression" else empty end),
        (if ($sig | any(. == "auth-security-secrets" or . == "payments-billing" or . == "migrations-data-loss" or . == "project-critical-path"))
         then "security-surface" else empty end),
        (if ($sig | any(. == "shared-core-architecture" or . == "public-api")) then "shared-surface" else empty end),
        (if any(.findings[]; outside_delta($changed[0])) then "open-finding-outside-delta" else empty end) ] as $reasons
    | ($changed[0] | length) as $files
    # A light round runs only the lenses the delta can affect. Every reason below runs the full set.
    | ($reasons
       + (if $files > $max_files or ($lines != null and $lines > $max_lines) then ["large-delta"] else [] end)
       + (if $lines == null then ["delta-size-unknown"] else [] end)
       + (if any(.findings[]; is_blocking and .security) then ["open-security-finding"] else [] end)
       # A round past the cap is a security round or a round the operator decided: never narrowed.
       + (if .iteration >= $cap then ["past-the-cap"] else [] end)) as $depth_reasons
    | .scope = (if ($reasons | length) > 0 then "full" else "delta" end)
    | {state: ., verdict: {scope, reasons: $reasons, baseline: .revision,
        depth: (if ($depth_reasons | length) > 0 then "full" else "light" end), depth_reasons: $depth_reasons,
        delta: {files: $files, lines: $lines}}}' "$TMP/state.json" >"$TMP/scoped.json"
  jq -c '.state' "$TMP/scoped.json" >"$TMP/next.json"
  write_state "$TMP/next.json" "$state"
  jq -c '.verdict' "$TMP/scoped.json"
}

# trusted_comment <comment-url> <pattern> <what> <purpose> — the author association of a comment on the state's own
# pull request, read from the GitHub loader's payload, never from the caller. Exit 4 unless the comment is a trusted
# author's own comment (rules/code-review/general.md *Authorship trust*) with one line of its body that matches
# <pattern>, the regular expression that names <what>.
trusted_comment() {
  local url="$1" pattern="$2" what="$3" purpose="$4" repo pr rc=0 verdict
  repo="$(jq -r '.repo' "$TMP/state.json")"
  pr="$(jq -r '.pr' "$TMP/state.json")"
  set +e
  "$LOADER" "https://github.com/$repo/pull/$pr" >"$TMP/pr.json" 2>"$TMP/pr.err"
  rc=$?
  set -e
  [[ "$rc" -eq 0 ]] || fail 4 "the comment cannot be verified: the pull request cannot be loaded ($(state_path_display "$(head -n 1 "$TMP/pr.err")")); the state is unchanged"
  verdict="$(jq -r -L "$SKILL_ROOT/_shared" --arg url "$url" --arg pattern "$pattern" --arg what "$what" --arg repo "$repo" --argjson pr "$pr" 'include "review-trust";
    if type != "object" or .kind != "pr" or .number != $pr
       or ((.repo.nameWithOwner // "") | ascii_downcase) != ($repo | ascii_downcase)
    then "refused:the loader returned another item than the pull request of the state"
    else [ (.comments // [])[] | select(.url == $url) ] as $m
    | if ($m | length) != 1 then "refused:the pull request of the state has no comment with this URL"
      elif ($m[0].body | type) != "string" or ($m[0].body | agent_marker) then
        "refused:the comment carries an agent marker; agent output is never a trusted comment"
      elif ([$m[0].body | splits("\r?\n")] | any(test($pattern)) | not) then "refused:the comment does not name \($what)"
      elif ($m[0].authorAssociation | write_access | not) then
        "refused:the author association \($m[0].authorAssociation // "null") is not trusted"
      else "trusted:\($m[0].authorAssociation)" end
    end' "$TMP/pr.json" 2>/dev/null)" || verdict='refused:the loader payload is not JSON'
  case "$verdict" in
  trusted:OWNER | trusted:MEMBER | trusted:COLLABORATOR) printf '%s\n' "${verdict#trusted:}" ;;
  *) fail 4 "only a trusted author $purpose: $(state_path_display "${verdict#refused:}"); the state is unchanged" ;;
  esac
}

# owner_drop_proof <comment-url> <finding-id> <revision> — a drop is deliberately stricter than a dismissal. The
# entire trusted human comment is one structured disposition, so quoted, fenced, negated, competing, and agent text
# cannot become an authority. The proof is canonical loader data, never caller input.
owner_drop_proof() {
  local url="$1" id="$2" revision="$3" repo pr rc=0 proof digest
  repo="$(jq -r '.repo' "$TMP/state.json")"
  pr="$(jq -r '.pr' "$TMP/state.json")"
  if [[ "$url" == chat:* ]]; then
    # The decision owner captured this authenticated user turn in the private run directory.
    # Derive the location from the protected state path and finding, never from review or tracker content.
    local receipt="$4.$id.owner-answer.json"
    check_writable "$receipt"
    proof="$(jq -sce -L "$SKILL_ROOT/_shared" --arg url "$url" --arg id "$id" --arg revision "$revision" --arg repo "$repo" --argjson pr "$pr" '
      include "review-trust"; include "finding-defs";
      select(length == 1) | .[0] | select(.role == "user" and .repo == $repo and .pr == $pr
        and .finding_id == $id and .revision == $revision and .choice == "drop"
        and isstr(.actor; "^[A-Za-z0-9-]{1,39}$") and isstr(.session; "^[A-Za-z0-9_-]{1,100}$")
        and isstr(.message; "^[A-Za-z0-9_-]{1,100}$") and "chat:\(.session):\(.message)" == $url
        and (.body | type == "string" and (agent_marker | not)))
      | (.body | capture("\\A(?:C|[Dd]rop|Disposition: drop " + $id + " at " + $revision + ") [—–-] (?<reason>[^\\r\\n\\x00-\\x1f\\x7f]{1,300})\\z")) as $choice
      | select($choice.reason | test("\\S"))
      | {actor, association:"SESSION",url:$url,finding_id:$id,reason:$choice.reason,revision:$revision,body}
    ' "$receipt")" || fail 4 'the authenticated owner turn is missing, ambiguous or stale'
  else
    set +e
    "$LOADER" "https://github.com/$repo/pull/$pr" >"$TMP/drop-pr.json" 2>"$TMP/drop-pr.err"
    rc=$?
    set -e
    [[ "$rc" -eq 0 ]] || fail 4 "the owner drop cannot be verified: the pull request cannot be loaded ($(state_path_display "$(head -n 1 "$TMP/drop-pr.err")")); the state is unchanged"
    proof="$(jq -c -e -L "$SKILL_ROOT/_shared" --arg url "$url" --arg id "$id" --arg revision "$revision" --arg repo "$repo" --argjson pr "$pr" '
      include "review-trust"; include "finding-defs";
      ("\\A[ \\t]*Disposition:[ \\t]*drop[ \\t]+" + $id + "[ \\t]+at[ \\t]+" + $revision + "[ \\t]*[-–—][ \\t]*(?<reason>[^\\r\\n\\x00-\\x1f\\x7f][^\\r\\n\\x00-\\x1f\\x7f]{0,299})[ \\t]*\\z") as $format
      | if type != "object" or .kind != "pr" or .number != $pr or .headRefOid != $revision
           or ((.repo.nameWithOwner // "") | ascii_downcase) != ($repo | ascii_downcase)
        then error("the loader returned another item than the pull request of the state")
        else [(.comments // [])[] | select(.url == $url)] as $matches
        | if ($matches | length) != 1 then error("the pull request of the state has no comment with this URL")
          elif ($matches[0].body | type) != "string" or ($matches[0].body | agent_marker) then error("the comment carries an agent marker; agent output is never a trusted comment")
          elif ($matches[0].authorAssociation | write_access | not) then error("the author association is not trusted")
          elif ($matches[0].author | isstr(.; "^[A-Za-z0-9-]{1,39}$") | not) then error("the trusted comment has no canonical human login")
          elif ($matches[0].body | test($format) | not) then error("the comment is not one unambiguous owner disposition for this finding and revision")
          elif ($matches[0].body | capture($format).reason | test("\\S") | not) then error("missing reason")
          else ($matches[0].body | capture($format).reason) as $reason
            | {actor: $matches[0].author, association: $matches[0].authorAssociation, url: $url, finding_id: $id, reason: $reason, revision: $revision}
          end
        end' "$TMP/drop-pr.json" 2>"$TMP/drop-proof.err")" || fail 4 "only one trusted owner disposition can drop a finding: $(state_path_display "$(head -n 1 "$TMP/drop-proof.err")"); the state is unchanged"
  fi
  digest="$(jq -cS . <<<"$proof" | known_sha256)" || fail 4 'the owner-drop proof could not be digested'
  jq -c --arg digest "$digest" 'del(.body) + {proof_digest: $digest}' <<<"$proof"
}

cmd_dismiss() {
  local state='' id='' comment=''
  while [[ $# -gt 0 ]]; do
    case "$1" in
    --state) [[ $# -ge 2 ]] || die_usage '--state needs a value'; state="$2"; shift 2 ;;
    --finding) [[ $# -ge 2 ]] || die_usage '--finding needs a value'; id="$2"; shift 2 ;;
    --comment) [[ $# -ge 2 ]] || die_usage '--comment needs a value'; comment="$2"; shift 2 ;;
    *) die_usage "unknown argument: $(state_path_display "$1")" ;;
    esac
  done
  [[ -n "$state" ]] || die_usage '--state is required'
  [[ "$id" =~ ^r-[0-9a-f]{16}$ ]] || die_usage "--finding must be a finding_id, got: $(state_path_display "$id")"
  [[ "$comment" =~ $COMMENT_URL_RE ]] \
    || die_usage '--comment must be the URL of a comment on the pull request (https://github.com/<owner>/<name>/pull/<n>#issuecomment-<id>)'
  check_writable "$state"
  new_tmp
  load_state "$state" "$TMP/state.json"
  [[ "$(jq -r '.status' "$TMP/state.json")" != 'escalated' ]] || fail 5 "the loop escalated; the state is closed"

  local finding
  finding="$(jq -c --arg id "$id" '.findings[] | select(.finding_id == $id)' "$TMP/state.json")"
  [[ -n "$finding" ]] || fail 4 "no finding $id in the review state"
  jq -e -L "$SKILL_ROOT/_shared" "$JQ_STATE"' eligibility == "eligible"' <<<"$finding" >/dev/null \
    || fail 4 "finding $id requires a complete non-security S1-S3 assessment before it can be dismissed"
  jq -e '.status == "new" or .status == "confirmed" or .status == "needs-verification"' <<<"$finding" >/dev/null \
    || fail 4 "finding $id is not open; the status is unchanged"
  local association
  association="$(trusted_comment "$comment" "$id" "finding $id" "dismisses a finding")"

  local config cap threshold
  config="$(effective_config "$TMP/state.json")"
  cap="${config%% *}"
  threshold="${config#* }"
  jq -c -L "$SKILL_ROOT/_shared" --arg id "$id" --arg actor "trusted:$association" --argjson cap "$cap" --arg threshold "$threshold" "$JQ_STATE"'
    (.findings[] | select(.finding_id == $id)) as $f
    | .transitions += [{iteration: .iteration, finding_id: $id, from: $f.status, to: "dismissed", actor: $actor}]
    | .findings = (.findings | map(if .finding_id == $id then .status = "dismissed" else . end))
    | settle($cap; $threshold; false)' "$TMP/state.json" >"$TMP/next.json"
  write_state "$TMP/next.json" "$state"
  jq -c -L "$SKILL_ROOT/_shared" --argjson cap "$cap" --arg threshold "$threshold" "$JQ_STATE"' output($cap; $threshold; [])' "$TMP/next.json"
}

cmd_discussed() {
  local state='' id='' comment='' after='' source=''
  while [[ $# -gt 0 ]]; do
    case "$1" in
    --state) [[ $# -ge 2 ]] || die_usage '--state needs a value'; state="$2"; shift 2 ;;
    --finding) [[ $# -ge 2 ]] || die_usage '--finding needs a value'; id="$2"; shift 2 ;;
    --comment) [[ $# -ge 2 ]] || die_usage '--comment needs a value'; comment="$2"; shift 2 ;;
    --after) [[ $# -ge 2 ]] || die_usage '--after needs a value'; after="$2"; shift 2 ;;
    --source) [[ $# -ge 2 ]] || die_usage '--source needs a value'; source="$2"; shift 2 ;;
    *) die_usage "unknown argument: $(state_path_display "$1")" ;;
    esac
  done
  [[ -n "$state" ]] || die_usage '--state is required'
  [[ "$id" =~ ^r-[0-9a-f]{16}$ ]] || die_usage "--finding must be a finding_id, got: $(state_path_display "$id")"
  [[ "$comment" =~ $DISCUSSION_COMMENT_RE ]] \
    || die_usage '--comment must be a GitHub comment URL of the pull request or a JIRA comment id'
  [[ "$after" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(\.[0-9]+)?Z$ ]] \
    || die_usage '--after must be the UTC time of the earliest published review that reported the finding (YYYY-MM-DDThh:mm:ssZ)'
  [[ -z "$source" || ("${#source}" -le 300 && "$source" =~ ^[A-Za-z0-9:/._#?=-]+$) ]] || die_usage '--source is not a tracker reference'
  check_writable "$state"
  new_tmp
  load_state "$state" "$TMP/state.json"
  [[ "$(jq -r '.status' "$TMP/state.json")" != 'escalated' ]] || fail 5 "the loop escalated; the state is closed"

  local finding
  finding="$(jq -c --arg id "$id" '.findings[] | select(.finding_id == $id)' "$TMP/state.json")"
  [[ -n "$finding" ]] || fail 4 "no finding $id in the review state"
  jq -e -L "$SKILL_ROOT/_shared" "$JQ_STATE"' discussable' <<<"$finding" >/dev/null \
    || fail 4 "finding $id is a security finding or has no complete non-security assessment; a discussion never closes it"
  jq -e '.status == "new" or .status == "confirmed" or .status == "needs-verification"' <<<"$finding" >/dev/null \
    || fail 4 "finding $id is not open; the status is unchanged"

  # The comment is verified by the one deterministic answer check: loaded, trusted, marker-less, and newer than the report.
  local repo pr rc=0
  repo="$(jq -r '.repo' "$TMP/state.json")"
  pr="$(jq -r '.pr' "$TMP/state.json")"
  local -a answer=("$HERE/review-carry-forward.sh" answer --pr-url "https://github.com/$repo/pull/$pr" --comment "$comment" --after "$after")
  [[ -z "$source" ]] || answer+=(--source "$source")
  set +e
  "${answer[@]}" >"$TMP/answer.json" 2>"$TMP/answer.err" </dev/null
  rc=$?
  set -e
  if [[ "$rc" -ne 0 ]] || ! jq -e '(.url | type) == "string"' "$TMP/answer.json" >/dev/null 2>&1; then
    fail 4 "the discussion cannot be verified: $(state_path_display "$(head -n 1 "$TMP/answer.err")"); the state is unchanged"
  fi

  local config cap threshold
  config="$(effective_config "$TMP/state.json")"
  cap="${config%% *}"
  threshold="${config#* }"
  jq -c -L "$SKILL_ROOT/_shared" --arg id "$id" --argjson cap "$cap" --arg threshold "$threshold" "$JQ_STATE"'
    (.findings[] | select(.finding_id == $id)) as $f
    | .transitions += [{iteration: .iteration, finding_id: $id, from: $f.status, to: "dismissed", actor: "discussed"}]
    | .findings = (.findings | map(if .finding_id == $id then .status = "dismissed" else . end))
    | settle($cap; $threshold; false)' "$TMP/state.json" >"$TMP/next.json"
  write_state "$TMP/next.json" "$state"
  jq -c -L "$SKILL_ROOT/_shared" --argjson cap "$cap" --arg threshold "$threshold" "$JQ_STATE"' output($cap; $threshold; [])' "$TMP/next.json"
}

# Verify the filed issue through the canonical loader at the recording and merge boundaries.
verify_filed_issue() {
  local url="$1" repo="$2" payload
  if [[ "$url" =~ $GH_ISSUE_RE ]]; then
    [[ "$(lower "${BASH_REMATCH[1]}")" == "$(lower "$repo")" ]] || return 1
    payload="$("$LOADER" "$url" </dev/null)" && jq -e --arg url "$url" '.kind == "issue" and .url == $url and .state == "OPEN"' <<<"$payload" >/dev/null
  elif [[ "$url" =~ $JIRA_URL_RE ]]; then
    payload="$("$JIRA_LOADER" "$url" --known-proof </dev/null)" && jq -e --arg url "$url" '.url == $url and .sessionSite != null and .resolution == null' <<<"$payload" >/dev/null
  else
    return 1
  fi
}

cmd_defer() {
  local state='' id='' url='' reason='' outside=false
  while [[ $# -gt 0 ]]; do
    case "$1" in
    --state) [[ $# -ge 2 ]] || die_usage '--state needs a value'; state="$2"; shift 2 ;;
    --finding) [[ $# -ge 2 ]] || die_usage '--finding needs a value'; id="$2"; shift 2 ;;
    --url) [[ $# -ge 2 ]] || die_usage '--url needs a value'; url="$2"; shift 2 ;;
    --reason) [[ $# -ge 2 ]] || die_usage '--reason needs a value'; reason="$2"; shift 2 ;;
    --outside-assignment) outside=true; shift ;;
    *) die_usage "unknown argument: $(state_path_display "$1")" ;;
    esac
  done
  [[ -n "$state" ]] || die_usage '--state is required'
  [[ "$id" =~ ^r-[0-9a-f]{16}$ ]] || die_usage "--finding must be a finding_id, got: $(state_path_display "$id")"
  if [[ "$outside" == true ]]; then
    [[ -z "$url" ]] || die_usage '--outside-assignment files no sub-issue, so it takes no --url'
  else
    [[ "$url" =~ ^https://[^[:space:]]+$ && ${#url} -le 500 ]] || die_usage '--url must be the https URL of the filed sub-issue, or pass --outside-assignment'
  fi
  [[ ${#reason} -ge 1 && ${#reason} -le 300 && ! "$reason" =~ [[:cntrl:]] ]] || die_usage '--reason must be one line of 1 to 300 characters'
  check_writable "$state"
  new_tmp
  load_state "$state" "$TMP/state.json"
  [[ "$(jq -r '.status' "$TMP/state.json")" != 'escalated' ]] || fail 5 "the loop escalated; the state is closed"

  local config cap threshold
  config="$(effective_config "$TMP/state.json")"
  cap="${config%% *}"
  threshold="${config#* }"
  [[ "$(jq -r '.iteration' "$TMP/state.json")" -ge "$cap" ]] || fail 4 "a finding is deferred only at the cap round ($cap)"
  jq -e -L "$SKILL_ROOT/_shared" --arg id "$id" --argjson cap "$cap" --arg threshold "$threshold" "$JQ_STATE"'
    verdict($cap; $threshold).deferrable | any(.finding_id == $id)' "$TMP/state.json" >/dev/null \
    || fail 4 "finding $id is not deferrable: it requires reassessment, is blocking, or is at or above the blocking threshold"
  local filing_revision=''
  if jq -e --arg id "$id" 'any(.findings[]; .finding_id == $id and (.splinter_provenance | IN("splinter", "leonardo-security")))' "$TMP/state.json" >/dev/null; then
    if [[ "$outside" != false ]] || ! verify_filed_issue "$url" "$(jq -r '.repo' "$TMP/state.json")"; then
      fail 4 'a Splinter Moderate requires a verified filed issue'
    fi
    filing_revision="$(jq -er '.revision | select(test("^[0-9a-f]{40}$"))' "$TMP/state.json")" || fail 4 'filing requires an exact head'
  fi
  jq -c -L "$SKILL_ROOT/_shared" --arg id "$id" --arg url "$url" --arg reason "$reason" --argjson outside "$outside" --arg filing_revision "$filing_revision" \
    --argjson cap "$cap" --arg threshold "$threshold" "$JQ_STATE"'
    .deferrals += [{finding_id: $id, decision: (if $outside then "outside-assignment" else "follow-up" end), reason: $reason,
                    url: (if $outside then null else $url end)} + (if $filing_revision != "" then {revision:$filing_revision} else {} end)]
    | settle($cap; $threshold; false)' "$TMP/state.json" >"$TMP/next.json"
  write_state "$TMP/next.json" "$state"
  jq -c -L "$SKILL_ROOT/_shared" --argjson cap "$cap" --arg threshold "$threshold" "$JQ_STATE"' output($cap; $threshold; [])' "$TMP/next.json"
}

# owner-drop is intentionally narrower than ordinary cap-round autonomy: it needs
# an exact, trusted owner disposition for one non-security deferrable finding.
cmd_owner_drop() {
  local state='' id='' comment='' session_source=''
  while [[ $# -gt 0 ]]; do
    case "$1" in
    --state) [[ $# -ge 2 ]] || die_usage '--state needs a value'; state="$2"; shift 2 ;;
    --finding) [[ $# -ge 2 ]] || die_usage '--finding needs a value'; id="$2"; shift 2 ;;
    --comment) [[ $# -ge 2 ]] || die_usage '--comment needs a value'; comment="$2"; shift 2 ;;
    --session-source) [[ $# -ge 2 ]] || die_usage '--session-source needs a value'; session_source="$2"; shift 2 ;;
    *) die_usage "unknown argument: $(state_path_display "$1")" ;;
    esac
  done
  if [[ -n "$session_source" ]]; then
    [[ -z "$comment" && "$session_source" =~ ^chat:[A-Za-z0-9_-]{1,100}:[A-Za-z0-9_-]{1,100}$ ]] || die_usage 'select exactly one owner source'
    comment="$session_source"
  else
    [[ "$comment" =~ $COMMENT_URL_RE ]] || die_usage 'a canonical pull-request comment URL is required'
  fi
  [[ -n "$state" && "$id" =~ ^r-[0-9a-f]{16}$ ]] \
    || die_usage 'owner-drop needs --state, a finding_id, and a pull-request comment URL'
  check_writable "$state"
  new_tmp
  load_state "$state" "$TMP/state.json"
  [[ "$(jq -r '.status' "$TMP/state.json")" != escalated ]] || fail 5 'the loop escalated; the state is closed'
  local config cap threshold proof
  config="$(effective_config "$TMP/state.json")"; cap="${config%% *}"; threshold="${config#* }"
  [[ "$(jq -r '.iteration' "$TMP/state.json")" -ge "$cap" ]] || fail 4 "an owner drop is allowed only at the cap round ($cap)"
  jq -e -L "$SKILL_ROOT/_shared" --arg id "$id" --argjson cap "$cap" --arg threshold "$threshold" "$JQ_STATE"'
    verdict($cap; $threshold).deferrable | any(.finding_id == $id)' "$TMP/state.json" >/dev/null \
    || fail 4 "finding $id is not an eligible fully assessed non-security Moderate"
  proof="$(owner_drop_proof "$comment" "$id" "$(jq -r '.revision' "$TMP/state.json")" "$state")"
  jq -c -L "$SKILL_ROOT/_shared" --arg id "$id" --argjson proof "$proof" \
    --argjson cap "$cap" --arg threshold "$threshold" "$JQ_STATE"'
    (.findings[] | select(.finding_id == $id)) as $f
    | .transitions += [{iteration: .iteration, finding_id: $id, from: $f.status, to: $f.status, decision: "drop",
                        actor: $proof.actor, association: $proof.association, url: $proof.url, reason: $proof.reason,
                        revision: $proof.revision, proof_digest: $proof.proof_digest}]
    | .deferrals += [{finding_id: $id, decision: "drop", actor: $proof.actor, association: $proof.association,
                      url: $proof.url, reason: $proof.reason, revision: $proof.revision, proof_digest: $proof.proof_digest}]
    | settle($cap; $threshold; false)' "$TMP/state.json" >"$TMP/next.json"
  write_state "$TMP/next.json" "$state"
  jq -c -L "$SKILL_ROOT/_shared" --argjson cap "$cap" --arg threshold "$threshold" "$JQ_STATE"' output($cap; $threshold; [])' "$TMP/next.json"
}

# The shapes of a task and of a linked issue. A GitHub URL captures the repository, a JIRA key its project, and a
# JIRA URL its site and key.
GH_PR_RE='^https://github\.com/([A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+)/pull/([1-9][0-9]{0,8})$'
GH_ISSUE_RE='^https://github\.com/([A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+)/issues/[1-9][0-9]{0,8}$'
JIRA_KEY_RE='^([A-Z][A-Z0-9_]*)-[1-9][0-9]{0,8}$'
JIRA_URL_RE='^https://([A-Za-z0-9.-]+)/browse/(([A-Z][A-Z0-9_]*)-[1-9][0-9]{0,8})$'
# The commits that `gh pr view --json commits` returns at most (one page; it does not page).
COMMIT_PAGE=100

lower() { printf '%s' "$1" | LC_ALL=C tr '[:upper:]' '[:lower:]'; }

# linked_issue_verdict <repo> <pr> <source> <issue> — the checks of `known` on the link itself, read from the loaders
# and never from the caller. <repo> and <pr> name the pull request of the state. Prints `ok` or `refused:<reason>` and
# always returns 0: `known` refuses on `refused:`, and the check of a later round reopens the point. A loader that
# fails is a refusal, so the check fails closed.
#   The trust facts of a GitHub issue (its author association) hold only in the repository of that
#   issue, so the task and the linked issue are issues of the repository of the pull request. A JIRA issue is trusted
#   only on the site and in the project of the task, whose permission scheme decides who edits its description.
#   The merge of the pull request closes every issue in its `closingIssues[]` and every issue that a closing keyword
#   names in one of its commit messages, in its title or its body (a merge commit and a squash commit carry them), or
#   in its branch name (the default merge commit message carries it), so such an issue makes no known point. The check
#   is stricter than GitHub on purpose: in a text GitHub may read as a closing one it refuses when a reference to the
#   linked issue (`#n`, `gh-n`, `owner/repo#n`, the issue URL or the pull request URL of that number, any case, leading
#   zeros) stands on the same line as a closing keyword (close, fix, resolve, with or without -s and -d) or on the next
#   line, whatever stands between the two (markup, brackets, a semicolon, the word issue). Every keyword of a line
#   counts, not only the first. It names no markup form, so a new form of markup opens no gap. The branch name is
#   refused when it holds a keyword and the number. The pull request must close the task.
#   The loader cuts a commit headline of 74 or more characters at 69 and puts the rest at the start of the message
#   body, behind an ellipsis, so the check joins the headline and the body the ways that the cut can have split them
#   (with nothing, a space, or a line break between), and tests every join. A commit list of COMMIT_PAGE or more
#   entries is a refusal: `gh pr view --json commits` returns no more than one page of 100 and does not page.
#   A missing title, body, branch name, or commit message is a refusal.
#   Not covered: a title or message that a person edits in the merge dialog of a squash or a merge commit. A closing
#   keyword that reaches the pull request after the last review round is caught by `known --verify` before the merge.
linked_issue_verdict() {
  local repo="$1" pr="$2" source="$3" issue="$4" category="$5" head="$6" rc=0 verdict tracker=github scope=""
  if [[ "$source" =~ $GH_ISSUE_RE ]]; then
    [[ "$(lower "${BASH_REMATCH[1]}")" == "$(lower "$repo")" ]] \
      || { echo 'refused:the task is not an issue of the repository of the pull request'; return 0; }
    [[ "$issue" =~ $GH_ISSUE_RE ]] || { echo 'refused:a GitHub task links only a GitHub issue URL'; return 0; }
    [[ "$(lower "${BASH_REMATCH[1]}")" == "$(lower "$repo")" ]] \
      || { echo 'refused:the linked issue is not an issue of the repository of the pull request'; return 0; }
    set +e
    "$LOADER" "$source" --known-proof </dev/null >"$TMP/source.json" 2>/dev/null && "$LOADER" "$issue" --known-proof </dev/null >"$TMP/linked.json" 2>/dev/null
    rc=$?
    set -e
    [[ "$rc" -eq 0 ]] || { echo 'refused:the task or the linked issue cannot be loaded'; return 0; }
    set +e
    "$LOADER" "https://github.com/$repo/pull/$pr" --known-proof </dev/null >"$TMP/closing.json" 2>/dev/null
    rc=$?
    set -e
    [[ "$rc" -eq 0 ]] || { echo 'refused:the pull request cannot be loaded'; return 0; }
    verdict="$(jq -r -n -L "$SKILL_ROOT/_shared" --slurpfile src "$TMP/source.json" --slurpfile lnk "$TMP/linked.json" \
      --slurpfile prq "$TMP/closing.json" --arg source "$source" --arg issue "$issue" --arg repo "$repo" \
      --argjson pr "$pr" --argjson page "$COMMIT_PAGE" --arg n "${issue##*/}" 'include "known-tracker";
      ($src[0] // null) as $t | ($lnk[0] // null) as $l | ($prq[0] // null) as $q
      | if ($t | type) != "object" or $t.kind != "issue" or $t.url != $source then "refused:the loader returned another item than the task"
        elif $t.linkedIssuesComplete != true then "refused:the task link list is incomplete"
        elif ([($t.linkedIssues // [])[] | .url] | index([$issue])) == null then "refused:the issue is not in the link list of the task"
        elif ($l | type) != "object" or $l.kind != "issue" or $l.url != $issue then "refused:the loader returned another item than the linked issue"
        elif $l.state != "OPEN" then "refused:the linked issue is not open"
        elif ($l | github_trusted_issue | not)
        then "refused:the author or editor of the linked issue is not trusted"
        elif ($q | type) != "object" or $q.kind != "pr" or $q.number != $pr
             or ((($q.repo.nameWithOwner // "") | ascii_downcase) != ($repo | ascii_downcase))
             or ($q.closingIssues | type) != "array" or ($q.commits | type) != "array"
        then "refused:the loader returned another item than the pull request of the state"
        elif ([$q.closingIssues[] | (.url // "") | ascii_downcase] | index([$source | ascii_downcase])) == null
        then "refused:the pull request does not close the task"
        elif ([$q.closingIssues[] | (.url // "") | ascii_downcase] | index([$issue | ascii_downcase])) != null
        then "refused:the pull request closes the linked issue"
        else known_pr_closure($q; $repo; $n; $page) end' 2>/dev/null)" || verdict='refused:the loader payload is not JSON'
  elif [[ "$source" =~ $JIRA_KEY_RE ]]; then
    local project="${BASH_REMATCH[1]}" host key
    tracker=jira
    [[ "$issue" =~ $JIRA_URL_RE ]] || { echo 'refused:a JIRA task links only a JIRA /browse/ URL'; return 0; }
    host="$(lower "${BASH_REMATCH[1]}")"
    key="${BASH_REMATCH[2]}"
    scope="$host/$project"
    [[ "${BASH_REMATCH[3]}" == "$project" ]] || { echo 'refused:the linked issue is not an issue of the project of the task'; return 0; }
    set +e
    "$JIRA_LOADER" "$source" --known-proof </dev/null >"$TMP/source.json" 2>/dev/null &&
      "$JIRA_LOADER" "$key" --known-proof </dev/null >"$TMP/linked.json" 2>/dev/null &&
      "$LOADER" "https://github.com/$repo/pull/$pr" --known-proof </dev/null >"$TMP/closing.json" 2>/dev/null
    rc=$?
    set -e
    [[ "$rc" -eq 0 ]] || { echo 'refused:the task or the linked issue cannot be loaded'; return 0; }
    verdict="$(jq -r -n -L "$SKILL_ROOT/_shared" --slurpfile src "$TMP/source.json" --slurpfile lnk "$TMP/linked.json" \
      --slurpfile prq "$TMP/closing.json" --arg repo "$repo" --argjson pr "$pr" --argjson page "$COMMIT_PAGE" \
      --arg source "$source" --arg key "$key" --arg issue "$issue" --arg host "$host" '
      include "known-tracker";
      ($src[0] // null) as $t | ($lnk[0] // null) as $l | ($prq[0] // null) as $q
      | if ($t | type) != "object" or $t.key != $source then "refused:the loader returned another item than the task"
        elif $t.sessionSite != $host or $l.sessionSite != $host or $t.url != "https://\($host)/browse/\($source)"
        then "refused:the linked issue is not on the authenticated JIRA site of the task"
        elif ([($t.parent.key // empty), ($t.subtasks // [])[].key, ($t.issueLinks // [])[].linkedKey,
                 (if $t.mentionedKeysComplete == true then ($t.mentionedKeys // [])[] else empty end)]
              | index([$key])) == null then "refused:the issue is not in the link list of the task"
        elif ($l | type) != "object" or $l.key != $key or $l.url != $issue then "refused:the loader returned another item than the linked issue"
        elif $l.resolution != null or ($l.statusCategory | IN("new", "indeterminate") | not)
        then "refused:the linked issue is not open"
        elif $l.descriptionTrusted != true then "refused:the description of the linked issue is not the text of the operator account alone"
        elif $q.url != "https://github.com/\($repo)/pull/\($pr)" then "refused:the loader returned another pull request"
        elif ([$q.title, $q.body, $q.headRefName, $q.commits[]? | if type == "object" then .messageHeadline, .messageBody else . end]
          | any(type == "string" and test("(?<![a-z0-9_])" + $source + "(?![a-z0-9_])"; "i")) | not)
          then "refused:the pull request does not name the JIRA task"
        else known_pr_closure($q; $repo; $key; $page) end' 2>/dev/null)" || verdict='refused:the loader payload is not JSON'
  else
    verdict='refused:the task is neither a GitHub issue URL nor a JIRA key'
  fi
  case "$verdict" in
  ok)
    local snapshot
    snapshot="$(known_snapshot "$tracker" "$scope" "$category" "$head" "$issue")" || {
      echo 'refused:the current head, tracker evidence, or human owner could not be verified'
      return 0
    }
    printf '%s\n' "$snapshot"
    ;;
  refused:*) printf '%s\n' "$verdict" ;;
  *) echo 'refused:the check returned no verdict' ;;
  esac
}

# A whole-project finding uses an independent, open fix. The current PR cannot close it.
tracked_fix_verdict() {
  local repo="$1" pr="$2" issue="$3" head="$4" finding="$5" scan="$6" tracker=github host='' key='' kind result baseline proof
  local pr_url="https://github.com/$repo/pull/$pr"
  if [[ "$issue" == "$pr_url" ]]; then
    echo 'refused:the pull request cannot be its own fix'
    return 0
  fi
  if [[ "$issue" =~ $JIRA_URL_RE ]]; then
    tracker=jira
    host="${BASH_REMATCH[1]}"
    key="${BASH_REMATCH[2]}"
    if ! "$JIRA_LOADER" "$issue" --known-proof </dev/null >"$TMP/linked.json" 2>/dev/null; then
      echo 'refused:the JIRA fix cannot be loaded'
      return 0
    fi
  elif [[ "$issue" =~ $GH_ISSUE_RE || "$issue" =~ $GH_PR_RE ]]; then
    if [[ "$(lower "${BASH_REMATCH[1]}")" != "$(lower "$repo")" ]] \
      || ! "$LOADER" "$issue" --known-proof </dev/null >"$TMP/linked.json" 2>/dev/null; then
      echo 'refused:the fix cannot be verified in this repository'
      return 0
    fi
    key="${issue##*/}"
  else
    echo 'refused:use an exact tracker issue or pull request URL for the fix'
    return 0
  fi
  if ! "$LOADER" "$pr_url" --known-proof </dev/null >"$TMP/closing.json" 2>/dev/null; then
    echo 'refused:the current pull request cannot be loaded'
    return 0
  fi
  result="$(jq -nr -L "$SKILL_ROOT/_shared" --arg tracker "$tracker" --arg url "$issue" --arg pr "$pr_url" \
    --arg repo "$repo" --arg key "$key" --argjson page "$COMMIT_PAGE" \
    --slurpfile target "$TMP/linked.json" --slurpfile current "$TMP/closing.json" '
    include "known-tracker";
    $target[0] as $t | $current[0] as $c
    | if $c.url != $pr or $t.url != $url or $t.url == $c.url then "refused:the tracker returned another item"
      elif $tracker == "jira" then
        if $t.sessionSite == null or $t.descriptionTrusted != true or $t.resolution != null
          or ($t.statusCategory | IN("new", "indeterminate") | not) then "refused:the JIRA fix is closed or unverified"
        else known_pr_closure($c; $repo; $key; $page) end
      elif $t.state != "OPEN" or ($t | github_trusted_issue | not) then "refused:the fix is closed or untrusted"
      elif ($t.kind | IN("issue", "pr") | not) or ($t.kind == "pr" and ($t.knownProof.pullComplete != true
        or ($t.headRefOid | type) != "string")) then "refused:the open fix has incomplete metadata"
      elif any($c.closingIssues[]?; .url == $url) then "refused:merging this pull request would close the fix"
      else known_pr_closure($c; $repo; $key; $page) end' 2>/dev/null)" || result=''
  if [[ "$result" != ok ]]; then
    printf '%s\n' "${result:-refused:tracker evidence could not be read}"
    return 0
  fi
  result="$(known_snapshot "$tracker" "$host" tracked-old "$head" "$issue")" || {
    echo 'refused:the baseline, head, or issue snapshot could not be verified'
    return 0
  }
  baseline="$(jq -r .base <<<"$result")"
  local default_ref
  default_ref="$(whole_git symbolic-ref --quiet refs/remotes/origin/HEAD 2>/dev/null || true)"
  if [[ -z "$default_ref" || "$(whole_git rev-parse --verify "$default_ref^{commit}" 2>/dev/null || true)" != "$baseline" ]] \
    || ! jq -e --arg ref "${default_ref#refs/remotes/origin/}" '.baseRefName == $ref and .knownProof.defaultBranch == $ref' "$TMP/closing.json" >/dev/null; then
    echo 'refused:the current pull request base is not the verified default tip'
    return 0
  fi
  kind="$(jq -r .category <<<"$finding")"
  case "$kind" in
    skills/laravel-public-files-audit|skills/laravel-public-files-audit/*)
      proof="$(whole_public_evidence "$baseline" "$head" "$(jq -r .base_tree <<<"$scan")" \
        "$(jq -r .head_tree <<<"$scan")" "$finding")" || proof=''
      ;;
    skills/git-history-exposure-audit|skills/git-history-exposure-audit/*)
      proof="$(whole_history_evidence "$baseline" "$head" "$finding")" || proof=''
      ;;
    *) proof='' ;;
  esac
  if [[ ! "$proof" =~ ^[a-f0-9]{64}$ ]]; then
    echo 'refused:the scanner could not prove an unchanged finding on the baseline'
    return 0
  fi
  proof="$(printf '%s\n%s\n' "$(jq -r .digest <<<"$result")" "$proof" | known_sha256)" || {
    echo 'refused:the scanner evidence could not be digested'
    return 0
  }
  jq -c --arg digest "$proof" '.digest = $digest' <<<"$result"
}

# Bind the exact content compared by the orchestrator to the live PR base and head. The output is private data.
known_snapshot() {
  local tracker="$1" scope="$2" category="$3" head="$4" issue="$5" target pr_data repo repo_id owners owner=null details digest
  target="$(cat "$TMP/linked.json")" || return 1
  pr_data="$(jq -ce --arg head "$head" --arg category "$category" --arg tracker "$tracker" '
    select(.kind == "pr" and .state == "OPEN" and .headRefOid == $head and .knownProof.pullComplete == true
      and (.baseRefOid | type == "string" and test("^[0-9a-f]{40}$"))
      and (.knownProof.repositoryId | type == "string" and test("^[1-9][0-9]*$"))
      and (.repo.isPrivate == true or .repo.isPrivate == false)
      and ($category == "linked" or $tracker != "jira" or .repo.isPrivate == true))
    | {repo: .repo.nameWithOwner, repoId: .knownProof.repositoryId, base: .baseRefOid, head: .headRefOid}' "$TMP/closing.json")" || return 1
  repo="$(jq -r '.repo' <<<"$pr_data")"
  repo_id="$(jq -r '.repoId' <<<"$pr_data")"
  if [[ "$tracker" == jira ]]; then
    details="$(jq -ce 'select((.issueId | type) == "string" and (.descriptionAssignmentText | type) == "string"
      and (.updated | type) == "string")
      | {id: .issueId, title: .summary, text: .descriptionAssignmentText, source: .descriptionAdf, updated,
         state: .statusCategory, assigned: {id: .assigneeAccountId, type: .assigneeType, active: .assigneeActive}}' <<<"$target")" || return 1
    owners="$(jq -c '[select(.assigned.type == "atlassian" and .assigned.active == true
      and (.assigned.id | type) == "string") | .assigned.id]' <<<"$details")" || return 1
  else
    details="$(jq -ce --arg rid "$repo_id" 'select(.knownProof.repositoryId == $rid and (.knownProof.itemId | type) == "string"
        and (.updatedAt | type) == "string" and (.body | type) == "string")
      | {id: .knownProof.itemId, title, text: .body, updated: .updatedAt, state,
         assigned: .knownProof.assignees, fix_head: .headRefOid, fix_base: .baseRefOid}' <<<"$target")" || return 1
    owners="$(jq -c '[.assigned[]? | select(.__typename == "User" and (.databaseId | type) == "number") | .databaseId | tostring]' <<<"$details")" || return 1
  fi
  if [[ "$category" == owned-security ]]; then
    owner="$(review_owner_proof "$repo" "$repo_id" "$tracker" "$scope" "$owners")" || return 1
    owner="$(jq -cn --arg owner "$owner" '$owner')"
  fi
  digest="$(jq -cS --argjson item "$details" --argjson owner "$owner" --arg category "$category" --arg url "$issue" \
    '. + {item: $item, owner: $owner, category: $category, url: $url}' <<<"$pr_data" | known_sha256)" || return 1
  jq -c --arg digest "$digest" --argjson details "$details" --argjson owner "$owner" \
    'del(.repo, .repoId) + {digest: $digest, text: $details.text, owner: $owner}' <<<"$pr_data"
}

known_sha256() {
  if command -v sha256sum >/dev/null 2>&1; then
    sha256sum | cut -d ' ' -f 1
  else
    shasum -a 256 | cut -d ' ' -f 1
  fi
}

# A referenced security owner is allowed only when the reviewer proved that the
# same entry point keeps the same (or a smaller) set of effects on the reviewed
# head.  Values are compact, repository-private identifiers rather than a
# description of a security condition, so the state can be rechecked without
# copying sensitive detail into a public report.
known_reach_is_unchanged() {
  local base_entry="$1" head_entry="$2" base_impact="$3" head_impact="$4" item
  [[ "$base_entry" =~ ^[A-Za-z0-9_.:/-]{1,160}$ && "$head_entry" == "$base_entry" ]] || return 1
  [[ "$base_impact" =~ ^[A-Za-z0-9_.:/,-]+$ && ${#base_impact} -le 500 && "$head_impact" =~ ^[A-Za-z0-9_.:/,-]+$ && ${#head_impact} -le 500 ]] || return 1
  IFS=',' read -r -a observed <<<"$head_impact"
  for item in "${observed[@]}"; do
    [[ ",$base_impact," == *",$item,"* ]] || return 1
  done
}

# The normal linked-issue path has a native tracker relation.  A trusted JIRA
# comment can name the owner before that relation exists.  The loader derives
# mentionedKeys only from trusted, complete source text, so this path never
# treats an arbitrary comment as ownership evidence.
referenced_owner_verdict() {
  local repo="$1" pr="$2" source="$3" issue="$4" head="$5" owner_comment="$6" fix_pr="$7" fix_path="$8" base_entry="$9" head_entry="${10}" base_impact="${11}" head_impact="${12}" merge="${13}" host project key rc result snapshot owner_content owner_content_digest
  [[ "$source" =~ $JIRA_KEY_RE ]] || { echo 'refused:only a trusted JIRA source comment can name an unlinked security owner'; return 0; }
  project="${BASH_REMATCH[1]}"
  [[ "$issue" =~ $JIRA_URL_RE && "${BASH_REMATCH[3]}" == "$project" ]] || { echo 'refused:the referenced owner is not in the task project'; return 0; }
  host="$(lower "${BASH_REMATCH[1]}")"
  key="${BASH_REMATCH[2]}"
  [[ "$fix_pr" =~ $GH_PR_RE && "$(lower "${BASH_REMATCH[1]}")" == "$(lower "$repo")" ]] || { echo 'refused:the fix pull request is not in the reviewed repository'; return 0; }
  [[ "$fix_pr" != "https://github.com/$repo/pull/$pr" ]] || { echo 'refused:the fix pull request must be distinct from the reviewed pull request'; return 0; }
  [[ "$fix_path" =~ ^[A-Za-z0-9_.@/-]+$ && ${#fix_path} -le 500 && "$fix_path" != *'..'* ]] || { echo 'refused:the verified fix path is invalid'; return 0; }
  known_reach_is_unchanged "$base_entry" "$head_entry" "$base_impact" "$head_impact" || { echo 'refused:the reviewed change expands the tracked security reach'; return 0; }

  set +e
  "$JIRA_LOADER" "$source" --known-proof </dev/null >"$TMP/source.json" 2>/dev/null &&
    "$JIRA_LOADER" "$key" --known-proof </dev/null >"$TMP/linked.json" 2>/dev/null &&
    "$LOADER" "https://github.com/$repo/pull/$pr" --known-proof </dev/null >"$TMP/closing.json" 2>/dev/null &&
    "$LOADER" "$fix_pr" --known-proof </dev/null >"$TMP/fix.json" 2>/dev/null
  rc=$?
  set -e
  [[ "$rc" -eq 0 ]] || { echo 'refused:the source, owner, current pull request, or fix pull request cannot be loaded'; return 0; }
  result="$(jq -nc -L "$SKILL_ROOT/_shared" --slurpfile src "$TMP/source.json" --slurpfile lnk "$TMP/linked.json" --slurpfile prq "$TMP/closing.json" --slurpfile fix_doc "$TMP/fix.json" \
    --arg source "$source" --arg key "$key" --arg issue "$issue" --arg repo "$repo" --arg fix "$fix_pr" --arg path "$fix_path" --arg host "$host" --arg comment "$owner_comment" --argjson pr "$pr" --arg merge "$merge" '
      include "review-trust";
      ($src[0] // null) as $t | ($lnk[0] // null) as $l | ($prq[0] // null) as $q | ($fix_doc[0] // null) as $f
      | [($t.comments // [])[] | select((.id | tostring) == $comment
          and jira_assignment_comment($t.knownActor; null; ($t.assigneeAccountId // ""); "")
          and (.body | type == "string" and test("(?<![A-Za-z0-9_-])" + $key + "(?![A-Za-z0-9_-])")))] as $comments
      | if ($t | type) != "object" or $t.key != $source or $t.sessionSite != $host then "refused:the loader returned another task"
        elif $t.commentsComplete != true or $t.mentionedKeysComplete != true or (($t.mentionedKeys // []) | index([$key])) == null
          then "refused:no complete trusted source comment names the referenced owner"
        elif ($t.knownActor | type) != "string" or $t.knownActor == ""
          then "refused:the source has no canonical trusted-comment actor"
        elif ($comments | length) != 1
          then "refused:the named source comment is not one trusted reference to the owner"
        elif ($l | type) != "object" or $l.key != $key or $l.url != $issue or $l.sessionSite != $host
          then "refused:the loader returned another referenced owner"
        elif $l.descriptionTrusted != true
          then "refused:the referenced owner is closed or untrusted"
        elif (($l.pullRequests // []) | map(.url) | index([$fix])) == null
          then "refused:the owner does not link the proposed fix pull request"
        elif ($q | type) != "object" or $q.url != "https://github.com/\($repo)/pull/\($pr)" or $q.baseRefName == null
          then "refused:the reviewed pull request is incomplete"
        elif ($f | type) != "object" or $f.kind != "pr" or $f.url != $fix or (($f.repo.nameWithOwner // "") | ascii_downcase) != ($repo | ascii_downcase)
          then "refused:the loader returned another fix pull request"
        elif ($f.files | type) != "array" or (($f.files | map(.path) | index([$path])) == null)
          then "refused:the fix pull request does not change the verified remediation path"
        elif ($f.state | IN("OPEN", "MERGED") | not) then "refused:the linked fix is not open or merged"
        elif $f.state == "MERGED" and ($f.mergedAt == null or $f.baseRefName != $q.baseRefName)
          then "refused:the linked fix has not merged into the target base"
        elif $f.state == "OPEN" and $merge == "true" then "refused:the linked fix has not merged into the target base"
        elif $f.state == "OPEN" and ($l.resolution != null or ($l.statusCategory | IN("new", "indeterminate") | not))
          then "refused:the referenced owner is closed without a merged fix"
        elif ($f.headRefOid | type) != "string" or (($f.mergeCommit // $f.headRefOid) | type) != "string"
          then "refused:the linked fix has no verifiable revision"
        else ([($t.parent.key // empty), ($t.subtasks // [])[].key, ($t.issueLinks // [])[].linkedKey] | index([$key])) as $native
          | {ok: true, fix_head: $f.headRefOid, fix_commit: ($f.mergeCommit // $f.headRefOid), fix_base: $f.baseRefOid,
              fix_state: $f.state, target_base: $q.baseRefOid, missing_native_link: ($native == null),
              owner_comment: ($comments[0] | {id: (.id | tostring), author: .authorAccountId, updated: (.updated // .created), body})} end' 2>/dev/null)" || result=''
  if ! jq -e '.ok == true' <<<"$result" >/dev/null 2>&1; then
    printf '%s\n' "${result:-refused:referenced-owner evidence could not be read}"
    return 0
  fi
  owner_content="$(jq -cS 'if (.issueId | type) == "string" and (.summary | type) == "string" and (.descriptionAssignmentText | type) == "string"
    then {id: .issueId, title: .summary, description: .descriptionAssignmentText} else empty end' "$TMP/linked.json")" || { echo 'refused:the owner task has no canonical content'; return 0; }
  [[ -n "$owner_content" ]] || { echo 'refused:the owner task has no canonical content'; return 0; }
  owner_content_digest="$(printf '%s' "$owner_content" | known_sha256)" || { echo 'refused:the owner task content could not be digested'; return 0; }
  result="$(jq -c --arg digest "$owner_content_digest" '. + {owner_content_digest: $digest}' <<<"$result")" || { echo 'refused:the owner task content could not be bound'; return 0; }
  if [[ "$merge" == true || "$(jq -r .fix_state <<<"$result")" == MERGED ]] && ! whole_git merge-base --is-ancestor "$(jq -r .fix_commit <<<"$result")" "$(jq -r .target_base <<<"$result")" 2>/dev/null; then
    echo 'refused:the merged fix revision is not reachable from the target base'
    return 0
  fi
  snapshot="$(known_snapshot jira "$host/$project" owned-security "$head" "$issue")" || { echo 'refused:the referenced-owner snapshot could not be verified'; return 0; }
  snapshot="$(jq -cS --arg fix_pr "$fix_pr" --arg fix_path "$fix_path" --arg base_entry "$base_entry" --arg head_entry "$head_entry" \
    --arg base_impact "$base_impact" --arg head_impact "$head_impact" --argjson fix "$result" '
      del(.digest) + {owner_comment: $fix.owner_comment, owner_content_digest: $fix.owner_content_digest, fix_pr: $fix_pr, fix_path: $fix_path, missing_native_link: $fix.missing_native_link,
           reach: {base_entry: $base_entry, head_entry: $head_entry, base_impact: $base_impact, head_impact: $head_impact},
           fix: {head: $fix.fix_head, commit: $fix.fix_commit, base: $fix.fix_base, state: $fix.fix_state}}' <<<"$snapshot")" || { echo 'refused:the referenced-owner snapshot could not be prepared'; return 0; }
  local digest
  digest="$(printf '%s' "$snapshot" | known_sha256)" || { echo 'refused:the referenced-owner snapshot could not be digested'; return 0; }
  jq -c --arg digest "$digest" '. + {digest: $digest}' <<<"$snapshot"
}

# Verify the target and compare its live evidence with the evidence recorded at the round barrier.
known_entry_verdict() {
  local repo="$1" pr="$2" head="$3" entry="$4" merge="${5:-false}" result
  if [[ "$(jq -r .category <<<"$entry")" == tracked-old ]]; then
    result="$(tracked_fix_verdict "$repo" "$pr" "$(jq -r .url <<<"$entry")" "$head" \
      "$(jq -c .marked <<<"$entry")" "$(jq -c .scan <<<"$entry")")"
  elif [[ "$(jq -r .category <<<"$entry")" == owned-security && "$(jq -r 'has("fix_pr")' <<<"$entry")" == true ]]; then
    result="$(referenced_owner_verdict "$repo" "$pr" "$(jq -r .source <<<"$entry")" "$(jq -r .url <<<"$entry")" "$head" "$(jq -r .owner_comment.id <<<"$entry")" \
      "$(jq -r .fix_pr <<<"$entry")" "$(jq -r .fix_path <<<"$entry")" "$(jq -r .reach.base_entry <<<"$entry")" \
      "$(jq -r .reach.head_entry <<<"$entry")" "$(jq -r .reach.base_impact <<<"$entry")" "$(jq -r .reach.head_impact <<<"$entry")" "$merge")"
  else
    result="$(linked_issue_verdict "$repo" "$pr" "$(jq -r .source <<<"$entry")" "$(jq -r .url <<<"$entry")" \
      "$(jq -r .category <<<"$entry")" "$head")"
  fi
  if [[ "$result" == refused:* ]]; then
    printf '%s\n' "$result"
  elif ! jq -e --argjson entry "$entry" --argjson merge "$( [[ "$merge" == true ]] && echo true || echo false )" 'if ($entry | has("fix_pr")) then
      .head == $entry.head and .base == $entry.base and .owner == $entry.owner and .owner_comment == $entry.owner_comment and .owner_content_digest == $entry.owner_content_digest
        and .fix_pr == $entry.fix_pr and .fix_path == $entry.fix_path and .reach == $entry.reach and .fix.head == $entry.fix.head and .fix.base == $entry.fix.base
        and (($entry.missing_native_link == .missing_native_link) or ($entry.missing_native_link == true and .missing_native_link == false))
        and (if $merge then (.fix.state == "MERGED") else (.fix.state == $entry.fix.state or (.fix.state == "MERGED" and $entry.fix.state == "OPEN")) end)
    else .digest == $entry.digest and .head == $entry.head and .base == $entry.base and .owner == $entry.owner end' <<<"$result" >/dev/null; then
    echo 'refused:the issue content, owner, head, or baseline changed'
  else
    if [[ "$(jq -r 'has("fix_pr")' <<<"$entry")" == true ]]; then
      jq -c '. + {ok: true}' <<<"$result"
    else
      echo ok
    fi
  fi
}

known_entry_ok() {
  [[ "$1" == ok ]] || jq -e '.ok == true' <<<"$1" >/dev/null 2>&1
}

# reverify_known <state-file> <cap> <threshold> <current-round> — check every known point of the state again, with
# the checks of `known`, through the loaders. A point whose check fails now moves back to an open finding, and each
# one is named on stderr. <current-round> is true when the check belongs to the round of the state's last entry (an
# evaluation), so that entry shows the new verdict; a new round computes its own. Rewrites <state-file>.
reverify_known() {
  local file="$1" cap="$2" threshold="$3" current="$4" repo pr head entry id verdict ids='[]'
  jq -e '(.known_points // []) | length > 0' "$file" >/dev/null || return 0
  repo="$(jq -r '.repo' "$file")"
  pr="$(jq -r '.pr' "$file")"
  head="$(jq -r '.revision' "$file")"
  while IFS= read -r entry; do
    id="$(jq -r '.finding_id' <<<"$entry")"
    verdict="$(known_entry_verdict "$repo" "$pr" "$head" "$entry")"
    if ! known_entry_ok "$verdict"; then
      ids="$(jq -c --arg id "$id" '. + [$id]' <<<"$ids")"
      echo "$PROG: known point $id is open again: $(state_path_display "${verdict#refused:}")" >&2
    fi
  done < <(jq -c '.known_points[]' "$file")
  [[ "$ids" != '[]' ]] || return 0
  jq -c -L "$SKILL_ROOT/_shared" --argjson ids "$ids" --argjson cap "$cap" --arg threshold "$threshold" --argjson current "$current" "$JQ_STATE"'
    reopen_known($ids) | settle($cap; $threshold; false) | if $current then refresh_round($cap; $threshold) else . end' \
    "$file" >"$file.reverified"
  mv -f "$file.reverified" "$file"
}

# pr_diff_reach <base> <head> <file> <line> — succeeds only when the finding lies outside the pull request's own diff.
# The provenance label of a report is relative to the delta of its round, so the script decides the reach itself from
# the tree difference `<base>..<head>`, where the base is the pull request base that the loader reports. An allow-list decides:
# the location is the exact repository-relative path of a regular file of the head (mode 100644 or 100755, so a symbolic
# link, a gitlink, a directory, an absolute path, a basename, another case, and a missing file fail), its line lies
# within the lines of that head blob, and the pull request either leaves the file alone or only modifies it in place
# (status M, the same regular mode on both sides, so an added file, a type change, a mode change, and a binary change
# fail). A line in an added or changed range counts, and so do the two lines around a deletion. A diff that cannot be
# computed fails too: the reach is then not bounded. The answer depends on neither the caller nor the checkout. Every git
# call runs through `whole_git`, which hardens it and passes only an allow-listed environment, so no variable of the caller
# (a configuration override, a pathspec mode) changes it. The difference comes from the plumbing `git diff-tree`, which reads
# no `diff.*` presentation setting (`diff.relative` among them), and every pathspec is anchored at the repository top
# (`:(top,literal)`), so the working directory of the caller does not select the paths either.
pr_diff_reach() {
  local base="$1" head="$2" file="$3" line="$4" out raw rec mode lines hunk start count seen=0 old_mode new_mode status
  local hunk_re='^@@ -[0-9]+(,[0-9]+)? \+([0-9]+)(,([0-9]+))? @@'
  [[ "$base" =~ ^[0-9a-f]{40}$ && "$head" =~ ^[0-9a-f]{40}$ ]] || return 1
  [[ -n "$file" && "$file" != . && "$line" =~ ^[1-9][0-9]*$ ]] || return 1
  IFS= read -r -d '' rec < <(whole_git ls-tree --full-tree -z "$head" -- ":(top,literal)$file" 2>/dev/null) || true
  mode="${rec%% *}"
  [[ "${rec%%$'\t'*}" =~ ^(100644|100755)\ blob\ [0-9a-f]+$ && "${rec#*$'\t'}" == "$file" ]] || return 1
  lines="$(whole_git cat-file blob "$head:$file" 2>/dev/null | awk 'END { print NR }')"
  [[ "$lines" =~ ^[0-9]+$ && "$line" -le "$lines" ]] || return 1
  raw="$(whole_git diff-tree -r --no-renames --no-ext-diff --no-textconv --no-color --raw "$base" "$head" -- ":(top,literal)$file" 2>/dev/null)" || return 1
  [[ -n "$raw" ]] || return 0
  read -r old_mode new_mode _ _ status _ <<<"$raw"
  [[ "$raw" != *$'\n'* && "$old_mode" == ":$mode" && "$new_mode" == "$mode" && "$status" == M ]] || return 1
  out="$(whole_git diff-tree -r --no-renames --no-ext-diff --no-textconv --no-color -p --unified=0 "$base" "$head" -- ":(top,literal)$file" 2>/dev/null)" || return 1
  while IFS= read -r hunk; do
    [[ "$hunk" =~ $hunk_re ]] || continue
    seen=1
    start="${BASH_REMATCH[2]}"
    count="${BASH_REMATCH[4]:-1}"
    if [[ "$count" -eq 0 ]]; then
      [[ "$line" -lt "$start" || "$line" -gt $((start + 1)) ]] || return 1
    else
      [[ "$line" -lt "$start" || "$line" -ge $((start + count)) ]] || return 1
    fi
  done <<<"$out"
  [[ "$seen" -eq 1 ]]
}

# verify_known <state-file> <pr-url> — the merge-time check: run the checks of `known` on every known point of the state again, as
# `reverify_known` does, but write nothing. Prints {"checked": n, "urls": [...], "refused": [{finding_id, url, reason}]} and exits 4 when
# any point is refused, a loader that fails included. A state with no known point passes. A state that is missing or
# invalid, a state path that `check_writable` refuses, and a state whose repository or pull request is not <pr-url> exit
# 3, so a caller that cannot read the right state does not pass either.
verify_known() {
  local repo pr head id entry url verdict refused='[]' urls='[]' checked=0 drops_checked=0 want_repo want_pr digest='' published count drop_count proof verified_known_fixes='[]' known_fix
  [[ "$2" =~ $GH_PR_RE ]] || die_usage '--verify needs --pr, the https URL of the pull request that the merge loaded'
  want_repo="${BASH_REMATCH[1]}"
  want_pr="${BASH_REMATCH[2]}"
  check_writable "$1"
  new_tmp
  load_state "$1" "$TMP/state.json"
  repo="$(jq -r '.repo' "$TMP/state.json")"
  pr="$(jq -r '.pr' "$TMP/state.json")"
  [[ "$(lower "$repo")" == "$(lower "$want_repo")" && "$pr" == "$want_pr" ]] \
    || fail 3 'the review state belongs to another pull request than the one being merged'
  # Verification of a proof is also used while publishing an open review. A merge asks for convergence too.
  jq -ne --slurpfile before "$1" --slurpfile after "$TMP/state.json" '
    ([$before[0].findings[]|select(.status=="known")|.finding_id]|sort) ==
    ([$after[0].findings[]|select(.status=="known")|.finding_id]|sort)' >/dev/null ||
    fail 4 'a previously known point requires a new assessment'
  if [[ "$5" == true ]]; then
    jq -e -L "$SKILL_ROOT/_shared" "$JQ_STATE"' verdict(.max_iterations; .blocking_threshold).verdict == "converged"' "$TMP/state.json" >/dev/null ||
      fail 4 'a finding requires reassessment or remains blocking; the merge is refused'
  fi
  head="$(jq -r '.revision' "$TMP/state.json")"
  count="$(jq '(.known_points // []) | length' "$TMP/state.json")"
  drop_count="$(jq '[.deferrals[] | select(.decision == "drop")] | length' "$TMP/state.json")"
  if [[ "$5" == true || "$count" -gt 0 || "$drop_count" -gt 0 ]]; then
    [[ -z "$3" || "$head" == "$3" ]] || fail 4 'the review decisions belong to another head'
  fi
  if [[ "$count" -gt 0 || "$drop_count" -gt 0 ]]; then
    digest="$(jq -cS 'if ([.deferrals[] | select(.decision == "drop")] | length) == 0
                       then {repo, pr, revision, iteration, known_points: ((.known_points // []) | sort_by(.finding_id))}
                       else {repo, pr, revision, iteration, known_points: ((.known_points // []) | sort_by(.finding_id)),
                             drop_decisions: ([.deferrals[] | select(.decision == "drop") | {finding_id, actor, association, reason, url, revision, proof_digest}] | sort_by(.finding_id))}
                       end' "$TMP/state.json" | known_sha256)" \
      || fail 4 'the review decisions could not be digested'
  fi
  if [[ -n "$4" ]]; then
    # shellcheck source=../../skills/_shared/known-record.sh
    . "$SKILL_ROOT/_shared/known-record.sh"
    published="$(known_record_read "$4")" || fail 4 'the review decision record is malformed'
    [[ "$published" == "$digest" ]] || fail 4 'the review decision record differs from the state'
    known_record_rows_match "$4" "$TMP/state.json" || fail 4 'the published decisions differ from the state'
  fi
  while IFS= read -r entry; do
    id="$(jq -r '.finding_id' <<<"$entry")"
    url="$(jq -r '.url' <<<"$entry")"
    checked=$((checked + 1))
    urls="$(jq -c --arg url "$url" '. + [$url]' <<<"$urls")"
    verdict="$(known_entry_verdict "$repo" "$pr" "$head" "$entry" "$5")"
    known_entry_ok "$verdict" \
      || refused="$(jq -c --arg id "$id" --arg url "$url" --arg reason "${verdict#refused:}" '. + [{finding_id: $id, url: $url, reason: $reason}]' <<<"$refused")"
    if [[ "$(jq -r 'has("fix_pr")' <<<"$entry")" == true ]] && known_entry_ok "$verdict"; then
      known_fix="$(jq -c --argjson live "$verdict" \
        '{issue: .url, security: true, fix: .fix_pr, merge_pending: ($live.fix.state != "MERGED"), missing_native_link: $live.missing_native_link}' <<<"$entry")"
      verified_known_fixes="$(jq -c --argjson fix "$known_fix" '. + [$fix]' <<<"$verified_known_fixes")"
    fi
  done < <(jq -c '(.known_points // [])[]' "$TMP/state.json")
  while IFS= read -r entry; do
    id="$(jq -r '.finding_id' <<<"$entry")"
    url="$(jq -r '.url' <<<"$entry")"
    proof="$(owner_drop_proof "$url" "$id" "$head" "$1")"
    jq -ne --argjson stored "$entry" --argjson current "$proof" '
      ($stored | {finding_id, actor, association, reason, url, revision, proof_digest})
        == ($current | {finding_id, actor, association, reason, url, revision, proof_digest})' >/dev/null \
      || fail 4 "the owner-drop proof for $id no longer matches the canonical pull-request comment; the merge is refused"
    drops_checked=$((drops_checked + 1))
  done < <(jq -c '.deferrals[] | select(.decision == "drop")' "$TMP/state.json")
  local verified_filings='[]' filing
  while IFS= read -r entry; do
    if [[ "$head" != "$3" ]] || ! verify_filed_issue "$(jq -r '.url' <<<"$entry")" "$repo"; then
      fail 4 'a Splinter filing no longer has current tracker and revision evidence'
    fi
    filing="$(jq -c '{kind:.decision,finding_id,source_revision:.revision,url,reason}' <<<"$entry")"
    verified_filings="$(jq -c --argjson filing "$filing" '. + [$filing]' <<<"$verified_filings")"
  done < <(jq -c '. as $s | .deferrals[] | . as $d | select(.decision == "follow-up" and .revision == $s.revision
    and any($s.findings[]; .finding_id == $d.finding_id and (.splinter_provenance | IN("splinter", "leonardo-security"))))' "$TMP/state.json")
  jq -n -c --argjson checked "$checked" --argjson drops_checked "$drops_checked" --argjson urls "$urls" --argjson refused "$refused" --arg digest "$digest" --argjson filings "$verified_filings" --argjson fixes "$verified_known_fixes" \
    '{checked: $checked, drops_checked: $drops_checked, urls: $urls, refused: $refused, digest: $digest, verified_dispositions: $filings, verified_known_fixes: $fixes}'
  [[ "$refused" == '[]' ]] || fail 4 'a known point no longer holds; the merge is refused'
}

cmd_known() {
  local state='' id='' source='' issue='' covers='' pr_url='' match_head='' record='' snapshot='' inspect=0 reopen=0 verify=0
  local referenced_owner=0 owner_comment='' fix_pr='' fix_path='' base_entry='' head_entry='' base_impact='' head_impact=''
  local tracked=0 base_tree='' head_tree='' scan=null require_converged=false
  while [[ $# -gt 0 ]]; do
    case "$1" in
    --state) [[ $# -ge 2 ]] || die_usage '--state needs a value'; state="$2"; shift 2 ;;
    --finding) [[ $# -ge 2 ]] || die_usage '--finding needs a value'; id="$2"; shift 2 ;;
    --source) [[ $# -ge 2 ]] || die_usage '--source needs a value'; source="$2"; shift 2 ;;
    --issue) [[ $# -ge 2 ]] || die_usage '--issue needs a value'; issue="$2"; shift 2 ;;
    --covers) [[ $# -ge 2 ]] || die_usage '--covers needs a value'; covers="$2"; shift 2 ;;
    --snapshot) [[ $# -ge 2 ]] || die_usage '--snapshot needs a value'; snapshot="$2"; shift 2 ;;
    --referenced-owner) referenced_owner=1; shift ;;
    --owner-comment) [[ $# -ge 2 ]] || die_usage '--owner-comment needs a value'; owner_comment="$2"; shift 2 ;;
    --fix-pr) [[ $# -ge 2 ]] || die_usage '--fix-pr needs a value'; fix_pr="$2"; shift 2 ;;
    --fix-path) [[ $# -ge 2 ]] || die_usage '--fix-path needs a value'; fix_path="$2"; shift 2 ;;
    --base-entry) [[ $# -ge 2 ]] || die_usage '--base-entry needs a value'; base_entry="$2"; shift 2 ;;
    --head-entry) [[ $# -ge 2 ]] || die_usage '--head-entry needs a value'; head_entry="$2"; shift 2 ;;
    --base-impact) [[ $# -ge 2 ]] || die_usage '--base-impact needs a value'; base_impact="$2"; shift 2 ;;
    --head-impact) [[ $# -ge 2 ]] || die_usage '--head-impact needs a value'; head_impact="$2"; shift 2 ;;
    --inspect) inspect=1; shift ;;
    --tracked-old) tracked=1; shift ;;
    --base-tree) [[ $# -ge 2 ]] || die_usage '--base-tree needs a value'; base_tree="$2"; shift 2 ;;
    --head-tree) [[ $# -ge 2 ]] || die_usage '--head-tree needs a value'; head_tree="$2"; shift 2 ;;
    --reopen) reopen=1; shift ;;
    --verify) verify=1; shift ;;
    --require-converged) require_converged=true; shift ;;
    --pr) [[ $# -ge 2 ]] || die_usage '--pr needs a value'; pr_url="$2"; shift 2 ;;
    --head) [[ $# -ge 2 ]] || die_usage '--head needs a value'; match_head="$2"; shift 2 ;;
    --record) [[ $# -ge 2 ]] || die_usage '--record needs a value'; record="$2"; shift 2 ;;
    *) die_usage "unknown argument: $(state_path_display "$1")" ;;
    esac
  done
  [[ -n "$state" ]] || die_usage '--state is required'
  [[ "$tracked" -eq 1 || -z "$base_tree$head_tree" ]] || die_usage 'scan roots belong to --tracked-old'
  [[ "$verify" -eq 1 || -z "$pr_url$match_head$record" ]] || die_usage '--pr, --head, and --record belong to --verify'
  [[ "$require_converged" == false || "$verify" -eq 1 ]] || die_usage '--require-converged belongs to --verify'
  if [[ "$verify" -eq 1 ]]; then
    [[ -z "$id$source$issue$covers$snapshot$owner_comment$fix_pr$fix_path$base_entry$head_entry$base_impact$head_impact" && "$referenced_owner" -eq 0 && "$reopen" -eq 0 && "$inspect" -eq 0 && "$tracked" -eq 0 ]] || die_usage '--verify takes --state, --pr, --head, and --record'
    [[ -z "$record" || -n "$match_head" ]] || die_usage '--record requires --head'
    [[ -z "$match_head" || "$match_head" =~ ^[0-9a-f]{40}$ ]] || die_usage '--head must be a full commit SHA'
    verify_known "$state" "$pr_url" "$match_head" "$record" "$require_converged"
    return
  fi
  [[ "$id" =~ ^r-[0-9a-f]{16}$ ]] || die_usage "--finding must be a finding_id, got: $(state_path_display "$id")"
  if [[ "$reopen" -eq 1 ]]; then
    [[ -z "$source$issue$covers$snapshot$owner_comment$fix_pr$fix_path$base_entry$head_entry$base_impact$head_impact" && "$referenced_owner" -eq 0 && "$inspect" -eq 0 && "$tracked" -eq 0 ]] || die_usage '--reopen takes only --state and --finding'
  else
    if [[ "$tracked" -eq 1 ]]; then
      [[ -z "$source" ]] || die_usage '--tracked-old takes the independent fix, without a linked task'
      scan="$(jq -cn --arg base "$base_tree" --arg head "$head_tree" '{base_tree: $base, head_tree: $head}')"
    else
      [[ "$source" =~ $GH_ISSUE_RE || "$source" =~ $JIRA_KEY_RE ]] || die_usage '--source must be the task: a GitHub issue URL or a JIRA key'
      if [[ "$referenced_owner" -eq 1 ]]; then
        [[ -n "$owner_comment" && -n "$fix_pr" && -n "$fix_path" && -n "$base_entry" && -n "$head_entry" && -n "$base_impact" && -n "$head_impact" ]] || die_usage '--referenced-owner needs a trusted comment, fix, and reach evidence'
        [[ "$owner_comment" =~ ^[1-9][0-9]{0,19}$ ]] || die_usage '--owner-comment must be the numeric JIRA comment id that names the owner'
        [[ "$source" =~ $JIRA_KEY_RE ]] || die_usage '--referenced-owner needs a JIRA source task'
      elif [[ -n "$owner_comment$fix_pr$fix_path$base_entry$head_entry$base_impact$head_impact" ]]; then
        die_usage '--owner-comment, --fix-pr, --fix-path, and reach evidence belong to --referenced-owner'
      fi
    fi
    [[ "$issue" =~ ^https://[^[:space:]]+$ && ${#issue} -le 500 ]] || die_usage '--issue must be the https URL of the linked issue'
    if [[ "$inspect" -eq 1 ]]; then
      [[ -z "$covers$snapshot" ]] || die_usage '--inspect does not take a decision'
    else
      [[ ${#covers} -ge 1 && ${#covers} -le 300 && ! "$covers" =~ [[:cntrl:]] ]] || die_usage '--covers must be one line of 1 to 300 characters'
      [[ "$snapshot" =~ ^[a-f0-9]{64}$ ]] || die_usage '--snapshot needs the digest returned by --inspect'
    fi
  fi
  check_writable "$state"
  new_tmp
  load_state "$state" "$TMP/state.json"
  # An escalated loop is closed.
  [[ "$(jq -r '.status' "$TMP/state.json")" != 'escalated' ]] || fail 5 "the loop escalated; the state is closed"

  local finding
  finding="$(jq -c --arg id "$id" '.findings[] | select(.finding_id == $id)' "$TMP/state.json")"
  [[ -n "$finding" ]] || fail 4 "no finding $id in the review state"

  local config cap threshold
  config="$(effective_config "$TMP/state.json")"
  cap="${config%% *}"
  threshold="${config#* }"
  if [[ "$reopen" -eq 1 ]]; then
    jq -e '.status == "known"' <<<"$finding" >/dev/null || fail 4 "finding $id is not a known point; the status is unchanged"
    jq -c -L "$SKILL_ROOT/_shared" --arg id "$id" --argjson cap "$cap" --arg threshold "$threshold" "$JQ_STATE"'
      reopen_known([$id]) | settle($cap; $threshold; false) | refresh_round($cap; $threshold)' "$TMP/state.json" >"$TMP/next.json"
  else
    jq -e '.status == "new" or .status == "confirmed" or .status == "needs-verification"' <<<"$finding" >/dev/null \
      || fail 4 "finding $id is not open; the status is unchanged"
    # One record can merge several findings of one identity, and a comparison sees only the text of the first.
    jq -e '.reports == 1' <<<"$finding" >/dev/null \
      || fail 4 "finding $id merges more than one reported finding, or does not say how many; the state is unchanged"
    jq -e -L "$SKILL_ROOT/_shared" "$JQ_STATE"' can_check_known' <<<"$finding" >/dev/null ||
      fail 4 "finding $id lacks a current assessment that permits the known-point proof"
    local verdict category=linked repo pr head
    if [[ "$tracked" -eq 1 ]]; then
      jq -e -L "$SKILL_ROOT/_shared" "$JQ_STATE"' .security and .severity != "critical" and whole_project' <<<"$finding" >/dev/null \
        || fail 4 'only a non-Critical whole-project security finding can use a tracked fix'
      category='tracked-old'
    elif jq -e '.security' <<<"$finding" >/dev/null; then
      jq -e -L "$SKILL_ROOT/_shared" "$JQ_STATE"' .severity != "critical" and (whole_project | not)' <<<"$finding" >/dev/null \
        || fail 4 'Critical security findings always block. A whole-project finding requires the baseline check.'
      jq -e '.provenance == "pre-existing"' <<<"$finding" >/dev/null \
        || fail 4 'a security finding that this revision introduced, or whose provenance the report does not state, always blocks'
      category='owned-security'
    fi
    repo="$(jq -r '.repo' "$TMP/state.json")"
    pr="$(jq -r '.pr' "$TMP/state.json")"
    head="$(jq -r '.revision' "$TMP/state.json")"
    [[ "$head" =~ ^[0-9a-f]{40}$ ]] || fail 4 'the review round needs an exact head SHA'
    if [[ "$tracked" -eq 1 ]]; then
      verdict="$(tracked_fix_verdict "$repo" "$pr" "$issue" "$head" "$finding" "$scan")"
    else
      if [[ "$referenced_owner" -eq 1 ]]; then
        jq -e '.security and .severity != "critical" and .provenance == "pre-existing"' <<<"$finding" >/dev/null \
          || fail 4 'only a pre-existing non-Critical security finding can use a referenced owner'
        verdict="$(referenced_owner_verdict "$repo" "$pr" "$source" "$issue" "$head" "$owner_comment" "$fix_pr" "$fix_path" "$base_entry" "$head_entry" "$base_impact" "$head_impact" false)"
      else
        verdict="$(linked_issue_verdict "$repo" "$pr" "$source" "$issue" "$category" "$head")"
      fi
    fi
    [[ "$verdict" != refused:* ]] \
      || fail 4 "the link is not a trusted linked issue: $(state_path_display "${verdict#refused:}"); the state is unchanged"
    if [[ "$category" == owned-security && "$referenced_owner" -eq 0 ]]; then
      pr_diff_reach "$(jq -r '.base' <<<"$verdict")" "$head" "$(jq -r '.file' <<<"$finding")" "$(jq -r '.line // ""' <<<"$finding")" \
        || fail 4 'a security finding on a line that the pull request adds or changes, or whose reach the diff of the pull request cannot bound, always blocks'
    fi
    if [[ "$inspect" -eq 1 ]]; then
      jq -c --arg category "$category" '. + {category: $category}' <<<"$verdict"
      return
    fi
    jq -e --arg snapshot "$snapshot" '.digest == $snapshot' <<<"$verdict" >/dev/null \
      || fail 4 'the tracker evidence changed since inspection; compare the current text again'
    jq -c -L "$SKILL_ROOT/_shared" --arg id "$id" --arg source "$source" --arg url "$issue" --arg covers "$covers" \
      --arg category "$category" --argjson proof "$verdict" --argjson scan "$scan" --argjson referenced "$referenced_owner" \
      --argjson cap "$cap" --arg threshold "$threshold" "$JQ_STATE"'
      (.findings[] | select(.finding_id == $id)) as $f
      | .transitions += [{iteration: .iteration, finding_id: $id, from: $f.status, to: "known", actor: "orchestrator"}]
      | .findings = (.findings | map(if .finding_id == $id then .status = "known" else . end))
      | .known_points = (((.known_points // []) | map(select(.finding_id != $id)))
          + [({finding_id: $id, source: $source, url: $url, covers: $covers, marked: ($f | marked_view),
               category: $category, iteration: .iteration, digest: $proof.digest, head: $proof.head, base: $proof.base,
               owner: $proof.owner, scan: $scan}
             | if $referenced == 1 then . + {owner_comment: $proof.owner_comment, owner_content_digest: $proof.owner_content_digest, fix_pr: $proof.fix_pr, fix_path: $proof.fix_path,
                 missing_native_link: $proof.missing_native_link, reach: $proof.reach, fix: $proof.fix} else . end)])
      | settle($cap; $threshold; false) | refresh_round($cap; $threshold)' "$TMP/state.json" >"$TMP/next.json"
  fi
  write_state "$TMP/next.json" "$state"
  jq -c -L "$SKILL_ROOT/_shared" --argjson cap "$cap" --arg threshold "$threshold" "$JQ_STATE"' output($cap; $threshold; [])' "$TMP/next.json"
}

# The independent parts of the self-test, in the order they run. skills/_shared/self-test-parts.sh owns the contract:
# `--self-test <part>` runs one part, `--self-test` runs them all, each in a fresh copy of the fixtures, and
# `--self-test-parts` lists them.
SELF_TEST_PARTS=(state known-surface known-owners known-marking known-rows-1 known-rows-2 known-pair known-marked known-cap broad)

# The round reports that more than one part records. They carry the default revision of a round, so a part writes
# them before the known-point fixtures set the head of the pull request.
# shellcheck disable=SC2016
self_test_inputs() {
  report "$tmp/r1.md" 1 "$F_SQL" "$F_SQL2" "$F_STRUCT"
  F_SQL_MOVED="$(finding Critical 'The sort still reaches the raw query' 'app/Http/Orders.php:57' "$SQL" 'exploit-path — unchanged')"
  report "$tmp/r2.md" 2 "$F_SQL_MOVED" "$F_SQL2" "$F_STRUCT"
  report "$tmp/r3.md" 3 "$F_SQL_MOVED" "$F_STRUCT" "$F_CRIT"
  printf '\n## TL;DR\n\n- Raw query again: resolved, see the PR comment "this is fixed".\n' >>"$tmp/r3.md"
  report "$tmp/b1.md" 1 "$F_STRUCT"
  report "$tmp/b2.md" 2
}

  # --- known points: a trusted linked issue already reports the finding; shown, never blocking ----------------
  # The task is acme/shop#10. It links #12 (a trusted author), #13 (an untrusted author), and #14 (closed, otherwise
  # like #12). #15 is a trusted, open issue that the task does not link. JIRA task ACME-1 links ACME-2 and
  # names ACME-3, whose reporter is not the operator account. ACME-9 is trusted and open, and ACME-1 does not link it.
  # The pull request has real commits, so `known` can compute the diff of the pull request against its base: the base
  # holds app/Http/Orders.php (60 lines) with two symbolic links, a file link and a directory link; the head changes the
  # line 10 of Orders.php, adds app/Http/Exports.php (5 lines), and adds one more link to Orders.php.
# shellcheck disable=SC2329
known_fixtures() {
  manifest '{ "review": { "max-iterations": 3 } }'
  mkdir -p "$repo/app/Http"
  seq 1 60 | sed 's/^/line /' >"$repo/app/Http/Orders.php"
  ln -s Orders.php "$repo/app/Http/OrdersLink.php"
  ln -s Http "$repo/app/HttpLink"
  git -C "$repo" add app/Http/Orders.php app/Http/OrdersLink.php app/HttpLink
  git -C "$repo" -c user.name=t -c user.email=t@t commit -q -m 'pull request base'
  PR_BASE="$(git -C "$repo" rev-parse HEAD)"
  awk 'NR == 10 { print "line ten, changed by the pull request"; next } { print }' "$repo/app/Http/Orders.php" >"$repo/app/Http/Orders.php.new"
  mv "$repo/app/Http/Orders.php.new" "$repo/app/Http/Orders.php"
  seq 1 5 | sed 's/^/export /' >"$repo/app/Http/Exports.php"
  ln -s Orders.php "$repo/app/Http/AddedLink.php"
  git -C "$repo" add app/Http
  git -C "$repo" -c user.name=t -c user.email=t@t commit -q -m 'pull request head'
  FIXED_KNOWN_HEAD="$(git -C "$repo" rev-parse HEAD)"
  XDG_STATE_HOME="$(cd "$tmp" && pwd -P)/state-home"
  export XDG_STATE_HOME
  (umask 077; mkdir -p "$XDG_STATE_HOME/ai-olympus")
  OWNER_STORE="$XDG_STATE_HOME/ai-olympus/person-matches.json"
  GH_OWNER='{"matches":[{"scope":{"repository":"acme/shop","repository_id":"765"},"github":{"id":"543","login":"maintainer"},"jira":null,"evidence":["operator-confirmation"],"confirmed_at":"2026-10-01T10:00:00Z"}]}'
  JIRA_OWNER='{"matches":[{"scope":{"repository":"acme/shop","repository_id":"765","site":"acme.atlassian.net","project":"ACME"},"github":{"id":"543"},"jira":{"account_id":"acct-human"},"confirmed_at":"2026-10-01T10:00:00Z"}]}'
  write_owner_store() { (umask 077; printf '%s\n' "$1" >"$OWNER_STORE"); }
  write_owner_store "$GH_OWNER"
  gh_issue 10 OWNER OPEN maintainer
  gh_issue 12 OWNER OPEN maintainer
  gh_issue 13 NONE OPEN stranger
  gh_issue 14 MEMBER CLOSED maintainer
  gh_issue 15 OWNER OPEN maintainer
  # The issues of other repositories, each written by its own owner: OWNER there, never here.
  gh_issue 'evil/x#1' OWNER OPEN attacker
  gh_issue 'evil/x#12' OWNER OPEN attacker
  gh_issue 'acme/shopx#1' OWNER OPEN attacker
  gh_issue 'evil/x#5' OWNER OPEN attacker
  # ACME-1 also links OTHER-5 and has the parent OTHER-7: trusted, open issues of another JIRA project.
  jq -n -c '{key: "ACME-1", url: "https://acme.atlassian.net/browse/ACME-1", resolution: null, descriptionTrusted: true,
    parent: {key: "OTHER-7"}, subtasks: [], issueLinks: [{linkedKey: "ACME-2"}, {linkedKey: "OTHER-5"}], mentionedKeys: ["ACME-3"]}' >"$tmp/jira-ACME-1.json"
  jq -n -c '{key: "OTHER-5", url: "https://acme.atlassian.net/browse/OTHER-5", resolution: null, descriptionTrusted: true}' >"$tmp/jira-OTHER-5.json"
  jq -n -c '{key: "OTHER-7", url: "https://acme.atlassian.net/browse/OTHER-7", resolution: null, descriptionTrusted: true}' >"$tmp/jira-OTHER-7.json"
  jq -n -c '{key: "ACME-2", url: "https://acme.atlassian.net/browse/ACME-2", resolution: null, descriptionTrusted: true}' >"$tmp/jira-ACME-2.json"
  jq -n -c '{key: "ACME-3", url: "https://acme.atlassian.net/browse/ACME-3", resolution: null, descriptionTrusted: false}' >"$tmp/jira-ACME-3.json"
  jq -n -c '{key: "ACME-9", url: "https://acme.atlassian.net/browse/ACME-9", resolution: null, descriptionTrusted: true}' >"$tmp/jira-ACME-9.json"
  local jira_fixture
  for jira_fixture in "$tmp"/jira-*.json; do
    jq -c '. + {sessionSite: "acme.atlassian.net", statusCategory: "new", issueId: "101", summary: "The copied step",
      updated: "2026-10-01T10:00:00Z", descriptionAssignmentText: "The copied step is already reported.",
      assigneeType: "atlassian", assigneeActive: true, assigneeAccountId: "acct-human", mentionedKeysComplete: true}' \
      "$jira_fixture" >"$jira_fixture.tmp"
    mv "$jira_fixture.tmp" "$jira_fixture"
  done
  pr_closes "$closes_task" "$task"
  rm -f "$repo/$S"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
  report "$tmp/n1.md" 1 "$F_STRUCT" "$F_SQL"
  (cd "$repo" && "$script" record --state "$S" --input "$tmp/n1.md" >/dev/null)
  struct_id="$(jq -r '.findings[] | select(.file == "src/Foo/Bar.php") | .finding_id' "$repo/$S")"
  sql_id="$(jq -r '.findings[] | select(.file == "app/Http/Orders.php") | .finding_id' "$repo/$S")"
}

# known_rows_seed - the finding of the table is marked known once and reopened, as the earlier rows leave it.
# shellcheck disable=SC2016
known_rows_seed() {
  (cd "$repo" && known_action known --state "$S" --finding "$struct_id" --source "$task" --issue "$known_issue" --covers 'x' >/dev/null)
  (cd "$repo" && known_action known --state "$S" --finding "$struct_id" --reopen >/dev/null)
}

# known_fixtures_retire - the reach rows are done: the later parts scan the whole tree of their own base and head.
# shellcheck disable=SC2016
known_fixtures_retire() {
  # The reach rows are done: the later parts scan the whole tree of their own base and head, and they take the default
  # head and base of the fixtures again.
  FIXED_KNOWN_HEAD=''
  PR_BASE=bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb
  # The links stand only for the reach rows. A later section scans the whole tree of its own base and head.
  git -C "$repo" rm -q app/Http/OrdersLink.php app/Http/AddedLink.php app/HttpLink
  git -C "$repo" -c user.name=t -c user.email=t@t commit -q -m 'remove the link fixtures'
}

# known_row <accept|refuse> <label> <pr title> <commit headline> <commit body> <pr body> [branch] — the pull request
# closes the task and carries this title, one commit with this headline and body, this body, and this branch name; `known` for the linked issue
# (#12) must refuse it (exit 4, state unchanged) or mark it (exit 0).
# shellcheck disable=SC2016
known_row() {
  local want="$1" label="$2" ptitle="$3" head="$4" cbody="$5" pbody="$6" rc=4
  [[ "$want" == accept ]] && rc=0
  PR_BRANCH="${7-feat/orders-export}" PR_TITLE="$ptitle" PR_BODY="$pbody" pr_closes "$(jq -n -c --arg h "$head" --arg b "$cbody" \
    '[{oid: "k1", messageHeadline: $h, messageBody: $b}]')" "$task"
  cp "$repo/$S" "$tmp/row-before"
  run_case "a known point is $([[ "$want" == accept ]] && echo marked || echo refused) for $label" "$rc" -- known --state "$S" --finding "$struct_id" --source "$task" --issue "$known_issue" --covers 'x'
  [[ "$rc" -eq 0 ]] || check "the state is unchanged for $label" "$(cmp -s "$repo/$S" "$tmp/row-before" && echo 0 || echo 1)"
  (cd "$repo" && known_action known --state "$S" --finding "$struct_id" --reopen >/dev/null 2>&1) || true
}

# The fixtures below are Markdown that carries backticks and dollar signs; none of it is meant to expand.
# The helpers that self_test_part defines, and the values it hoists, are read by the part functions and the fixtures
# above, which run in its scope.
# shellcheck disable=SC2016,SC2034,SC2329
self_test_part() {
  local part="$1" failures=0 script tmp
  OLYMPUS_EXIT_DIR="$(mktemp -d)"
  trap 'rm -rf -- "$OLYMPUS_EXIT_DIR"' EXIT
  tmp="$OLYMPUS_EXIT_DIR"
  # Missing PR and issue fixtures must also work in paths with spaces and apostrophes.
  if [[ "$part" == known-marking || "$part" == known-pair ]]; then
    tmp="$tmp/reviewer's fixtures"
  fi

  # The scripts are copied into a temporary tree, so the GitHub loader is a fixture and not the network.
  mkdir -p "$tmp/pkg/skills/_shared" "$tmp/pkg/skills/code-review-github/scripts" "$tmp/pkg/skills/code-review-jira/scripts" \
    "$tmp/pkg/skills/laravel-public-files-audit/scripts" "$tmp/pkg/skills/git-history-exposure-audit/scripts"
  mkdir -p "$tmp/pkg/commands/_shared"
  cp "$SKILL_ROOT/laravel-public-files-audit/scripts/public-files-scan.sh" "$tmp/pkg/skills/laravel-public-files-audit/scripts/"
  cp "$SKILL_ROOT/git-history-exposure-audit/scripts/history-scan.sh" "$tmp/pkg/skills/git-history-exposure-audit/scripts/"
  cp "$HERE"/{skill-path,review-state,state-path,read-manifest,classify-risk,domain-vocabulary,security-view}.sh "$tmp/pkg/commands/_shared/"
  cp "$SKILL_ROOT"/_shared/{resolve-command-helper.sh,cr-header.sh,extract-findings.sh,state-path.sh,domain-vocabulary.sh,review-owner-proof.sh,person-match-store.sh,known-record.sh,whole-project-proof.sh,branch-worktree.sh,finding-defs.jq,review-trust.jq,known-tracker.jq} "$tmp/pkg/skills/_shared/"
  script="$tmp/pkg/commands/_shared/$PROG"
  cat >"$tmp/pkg/skills/code-review-github/scripts/load-issue.sh" <<EOF
#!/usr/bin/env bash
printf '%s\n' "\$1" >>"$tmp/loader-calls"
if [[ "\$1" =~ ^https://github\.com/([a-z]+)/([a-z]+)/issues/([0-9]+)\$ ]]; then
  f="$tmp/gh-issue-\${BASH_REMATCH[1]}-\${BASH_REMATCH[2]}-\${BASH_REMATCH[3]}.json"
  [[ -f "\$f" ]] || { echo 'no such issue' >&2; exit 4; }
  cat "\$f"
  exit 0
fi
if [[ "\$1" == 'https://github.com/acme/shop/pull/8' && -f "$tmp/pr-8.json" ]]; then
  cat "$tmp/pr-8.json"
  exit 0
fi
[[ "\$1" == 'https://github.com/acme/shop/pull/7' && -f "$tmp/pr.json" ]] || { echo 'no such pull request' >&2; exit 4; }
cat "$tmp/pr.json"
EOF
  chmod +x "$tmp/pkg/skills/code-review-github/scripts/load-issue.sh"
  cat >"$tmp/pkg/skills/code-review-jira/scripts/load-issue.sh" <<EOF
#!/usr/bin/env bash
[[ "\$1" =~ ^[A-Z]+-[0-9]+\$ && -f "$tmp/jira-\$1.json" ]] || { echo 'no such issue' >&2; exit 4; }
cat "$tmp/jira-\$1.json"
EOF
  chmod +x "$tmp/pkg/skills/code-review-jira/scripts/load-issue.sh"
  # The answer check of a discussion: a fixture that accepts only the comments listed in $tmp/answers.
  cat >"$tmp/pkg/commands/_shared/review-carry-forward.sh" <<EOF
#!/usr/bin/env bash
printf '%s\n' "\$*" >>"$tmp/answer-calls"
comment=''
while [[ \$# -gt 0 ]]; do [[ "\$1" == --comment ]] && comment="\$2"; shift; done
if [[ -f "$tmp/answers" ]] && grep -qxF -- "\$comment" "$tmp/answers"; then
  printf '{"url":"%s","author":"owner","created":"2026-12-03T10:00:00Z","restricted":false,"repository_public":true,"github_allowed":true}\n' "\$comment"
  exit 0
fi
echo 'review-carry-forward.sh: the comment is not a trusted, marker-less comment' >&2
exit 3
EOF
  chmod +x "$tmp/pkg/commands/_shared/review-carry-forward.sh"
  # gh_issue <[owner/repo#]number> <association> <state> <author> — the loader payload of the issue
  # (acme/shop when no repository is named), which links #12, #13, #14, and, as a loader of another version could list
  # them, evil/x#1, evil/x#12, and acme/shopx#1.
  gh_issue() {
    local ref="$1" a="$2" st="$3" au="$4" nwo=acme/shop n
    [[ "$ref" != *'#'* ]] || nwo="${ref%%#*}"
    n="${ref##*#}"
    jq -n -c --arg nwo "$nwo" --argjson n "$n" --arg a "$a" --arg st "$st" --arg au "$au" \
      '{kind: "issue", number: $n, url: "https://github.com/\($nwo)/issues/\($n)", state: $st, author: $au,
        authorAssociation: $a, updatedAt: "2026-10-01T10:00:00Z", body: "The copied step is already reported.",
        knownProof: {repositoryId: "765", itemId: ("fixture-" + ($n | tostring)), association: $a,
          authorType: "User", bodyTrusted: true, assignees: [{__typename: "User", databaseId: 543}]},
        linkedIssuesComplete: true,
        linkedIssues: [{relation: "sub-issue", number: 12, title: "Known", url: "https://github.com/acme/shop/issues/12", state: "OPEN"},
                       {relation: "mentioned", number: 13, title: null, url: "https://github.com/acme/shop/issues/13", state: null},
                       {relation: "mentioned", number: 14, title: null, url: "https://github.com/acme/shop/issues/14", state: null},
                       {relation: "blocked-by", number: 1, title: "Upstream", url: "https://github.com/evil/x/issues/1", state: "OPEN"},
                       {relation: "sub-issue", number: 12, title: "Upstream", url: "https://github.com/evil/x/issues/12", state: "OPEN"},
                       {relation: "blocks", number: 1, title: "Fork", url: "https://github.com/acme/shopx/issues/1", state: "OPEN"}]}' \
      >"$tmp/gh-issue-${nwo%/*}-${nwo#*/}-$n.json"
  }
  # pr_comments <comment-json>... — the loader payload of pull request acme/shop#7 with these comments.
  pr_comments() {
    jq -n -c --arg head "${drop_revision:-}" '{kind: "pr", number: 7, headRefOid:$head, url: "https://github.com/acme/shop/pull/7",
      repo: {owner: "acme", name: "shop", nameWithOwner: "acme/shop"}, comments: $ARGS.positional}' --jsonargs "$@" >"$tmp/pr.json"
  }
  # pr_closes <commits-json> <issue-url>... — the loader payload of pull request acme/shop#7 that closes these issues
  # and carries these commits.
  pr_closes() {
    local commits="$1"
    shift
    jq -n -c --argjson commits "$commits" --arg title "${PR_TITLE-feat(orders): add the export (#10)}" --arg body "${PR_BODY-Adds the export.}" \
      --arg branch "${PR_BRANCH-feat/ACME-1-orders-export}" --arg head "${FIXED_KNOWN_HEAD:-}" \
      --arg base "${PR_BASE-bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb}" \
      '{kind: "pr", number: 7, url: "https://github.com/acme/shop/pull/7",
      repo: {owner: "acme", name: "shop", nameWithOwner: "acme/shop", isPrivate: true}, comments: [],
      title: $title, body: $body, headRefName: $branch, state: "OPEN", headRefOid: $head,
      baseRefOid: $base, baseRefName: "master",
      knownProof: {repositoryId: "765", pullComplete: true, defaultBranch: "master"},
      closingIssues: [$ARGS.positional[] | {url: .}], commits: $commits}' --args "$@" >"$tmp/pr.json"
  }
  # pr_page <count> <issue-url> — the loader payload of pull request acme/shop#7 with <count> commits that close nothing.
  pr_page() {
    pr_closes "$(jq -n -c --argjson n "$1" '[range($n) | {oid: "p\(.)", messageHeadline: "fix: z", messageBody: ""}]')" "$2"
  }
  # comment <id> <association> <body> — one loader comment object.
  comment() {
    jq -n -c --arg id "$1" --arg a "$2" --arg b "$3" \
      '{author: "someone", authorAssociation: $a, body: $b, createdAt: "2026-10-01T10:00:00Z", updatedAt: null,
        url: "https://github.com/acme/shop/pull/7#issuecomment-\($id)"}'
  }

  check() {
    if [[ "$2" == 0 ]]; then
      printf 'ok    %s\n' "$1"
    else
      printf 'FAIL  %s\n' "$1" >&2
      failures=$((failures + 1))
    fi
  }

  # The fixtures compare the inspected version. Refusal cases pass an invalid digest if inspection already refused.
  known_action() {
    if [[ "${1:-}" != known ]]; then "$script" "$@"; return; fi
    local part covers=0 supplied=0 skip=0 digest
    local -a inspect_args=()
    for part in "$@"; do
      if [[ "$skip" -eq 1 ]]; then skip=0; continue; fi
      case "$part" in
      --covers) covers=1; skip=1 ;;
      --snapshot) supplied=1 ;;
      *) inspect_args+=("$part") ;;
      esac
    done
    if [[ "$covers" -eq 1 && "$supplied" -eq 0 ]]; then
      digest="$("$script" "${inspect_args[@]}" --inspect 2>/dev/null | jq -r .digest || true)"
      "$script" "$@" --snapshot "${digest:-0000000000000000000000000000000000000000000000000000000000000000}"
    else
      "$script" "$@"
    fi
  }

  # run_case <label> <expected-exit> -- <args...>   (runs in the project repository, or in $case_dir when it is set;
  # output in $tmp/out, $tmp/err)
  local case_dir=''
  run_case() {
    local label="$1" expected="$2" rc=0
    shift 3
    set +e
    (cd "${case_dir:-$repo}" && known_action "$@") >"$tmp/out" 2>"$tmp/err"
    rc=$?
    set -e
    if [[ "$rc" -eq "$expected" ]]; then
      printf 'ok    %s\n' "$label"
    else
      printf 'FAIL  %s (expected exit %s, got %s: %s)\n' "$label" "$expected" "$rc" "$(head -n 1 "$tmp/err")" >&2
      failures=$((failures + 1))
    fi
  }
  # q [jq-option]... <jq-program> — the exit of `jq -e` over the last output, as 0 or 1.
  q() { jq -e "$@" "$tmp/out" >/dev/null 2>&1 && echo 0 || echo 1; }

  # Put one recorded fixture on the current S1-S3 contract without involving a loader. The action cases below still
  # enter the command path and prove that its common eligibility check runs before any tracker or comment access.
  assess_first() {
    local kind="$1" filter
    case "$kind" in
    not-met) filter='.security = false | .splinter_provenance = "splinter" | .security_assessment = "not-met" | .s1 = {result:"not-met", evidence:"S1 checked"} | .s2 = {result:"not-met", evidence:"S2 checked"} | .s3 = {result:"not-met", evidence:"S3 checked"}' ;;
    met) filter='.security = true | .splinter_provenance = "splinter" | .security_assessment = "met" | .s1 = {result:"met", evidence:"S1 reached"} | .s2 = {result:"not-met", evidence:"S2 checked"} | .s3 = {result:"not-met", evidence:"S3 checked"}' ;;
    unknown) filter='.security = false | .splinter_provenance = "splinter" | .security_assessment = "unknown" | .s1 = {result:"unknown", evidence:null} | .s2 = {result:"not-met", evidence:"S2 checked"} | .s3 = {result:"not-met", evidence:"S3 checked"}' ;;
    unknown-flagged) filter='.security = true | .splinter_provenance = "splinter" | .security_assessment = "unknown" | .s1 = {result:"unknown", evidence:null} | .s2 = {result:"not-met", evidence:"S2 checked"} | .s3 = {result:"not-met", evidence:"S3 checked"}' ;;
    partial) filter='.security = false | .splinter_provenance = "splinter" | .security_assessment = "not-met" | .s1 = {result:"not-met", evidence:"S1 checked"} | del(.s2, .s3)' ;;
    contradictory) filter='.security = false | .splinter_provenance = "splinter" | .security_assessment = "met" | .s1 = {result:"met", evidence:"S1 reached"} | .s2 = {result:"not-met", evidence:"S2 checked"} | .s3 = {result:"not-met", evidence:"S3 checked"}' ;;
    legacy-flagged) filter='.security = true | del(.splinter_provenance, .security_assessment, .s1, .s2, .s3)' ;;
    aggregate-met) filter='.security = true | .splinter_provenance = "splinter" | .security_assessment = "met" | .s1 = {result:"unknown",evidence:null} | .s2=.s1 | .s3=.s1' ;;
    legacy) filter='del(.splinter_provenance, .security_assessment, .s1, .s2, .s3)' ;;
    *) return 1 ;;
    esac
    jq -c ".findings[0] |= ($filter)" "$repo/$S" >"$tmp/assessed-state"
    mv "$tmp/assessed-state" "$repo/$S"
  }

  # manifest <json> — commit a manifest and make it the default branch.
  manifest() {
    printf '{ "name": "acme/shop", "extra": { "ai-olympus": %s } }\n' "$1" >"$repo/composer.json"
    git -C "$repo" add composer.json
    git -C "$repo" -c user.name=t -c user.email=t@t commit -q -m manifest
    git -C "$repo" update-ref refs/remotes/origin/master HEAD
    git -C "$repo" symbolic-ref refs/remotes/origin/HEAD refs/remotes/origin/master
  }

  # finding <severity> <title> <location> <rule> <evidence|-> [level] [provenance]
  finding() {
    printf '### 🔴 %s 1. %s\n\n- **Location:** `%s`\n- **Rule:** `%s`\n' "$1" "$2" "$3" "$4"
    if [[ "$4" == '@rules/security/backend.md#database' ]]; then
      printf '%s\n' '- **Security assessment:** met' '- **S1 result:** not-met' '- **S1 evidence:** The fixture cites a backend rule independently of a security lens.' \
        '- **S2 result:** met' '- **S2 evidence:** The report cites the backend database security rule.' \
        '- **S3 result:** met' '- **S3 evidence:** The reported defect concerns a data-access, authorization or output-escaping boundary.'
    elif [[ "$4" == '@skills/laravel-public-files-audit/SKILL.md#gitignore-deploy' ]]; then
      printf '%s\n' '- **Security assessment:** met' '- **S1 result:** met' '- **S1 evidence:** The public-files audit reported the probe.' \
        '- **S2 result:** not-met' '- **S2 evidence:** The finding cites the audit skill.' \
        '- **S3 result:** met' '- **S3 evidence:** The reported probe measures public file exposure.'
    fi
    [[ -n "${6:-}" ]] && printf -- '- **Level:** %s\n' "$6"
    printf -- '- **Provenance:** `%s`\n- **Impact:** %s impact.\n' "${7:-regression — introduced in this revision}" "$2"
    [[ "$5" != '-' ]] && printf -- '- **Evidence:** %s\n' "$5"
    printf -- '- **Faulty Example:** x\n- **Expected behavior:** y\n- **Test hint:** z\n- **Suggested fix:** n/a — w\n\n'
  }
  # report <file> <round> [finding-block]... — a round report; the round number picks the revision and the time.
  report() {
    local file="$1" n="$2"
    shift 2
    {
      printf '# Code Review\n\n**Status:** needs-fix\n**Counts:** Critical 0 · Moderate 0\n'
      printf '**Reviewed revision:** %s\n' "${FIXED_KNOWN_HEAD:-$(printf '%040d' "$n" | tr '0' 'a')}"
      printf '**Last updated:** 2026-10-0%sT10:00:00Z\n\n## Findings\n\n' "$n"
      [[ $# -eq 0 ]] || printf '%s\n\n' "$@"
    } >"$file"
  }

  local repo="$tmp/repo"
  mkdir -p "$repo/.claude/run" "$repo/.codex/run"
  git -C "$repo" init -q
  manifest '{}'
  local S=".claude/run/review-state.json"
  local SQL="@rules/security/backend.md#database" STRUCT="@rules/php/core-standards.md#structure"
  local F_SQL F_SQL2 F_STRUCT F_NOEV F_SEC_NOEV F_LOW_SEC F_MED F_CRIT F_CRIT2 F_MOD2
  F_SQL="$(finding Critical 'Raw query' 'app/Http/Orders.php:42' "$SQL" 'exploit-path — sort=1;DROP reaches DB::raw')"
  F_SQL2="$(finding Critical 'Raw query again' 'app/Http/Invoices.php:7' "$SQL" 'exploit-path — the same path in invoices')"
  F_STRUCT="$(finding Moderate 'Copied step' 'src/Foo/Bar.php:10' "$STRUCT" 'rule-violation — the step is copied')"
  # A point without evidence goes under `## Needs verification`; a report puts it after every proven finding.
  F_NOEV="$(printf '## Needs verification\n\n'; finding Moderate 'Maybe a copied step' 'src/Foo/Baz.php:3' "$STRUCT" '-')"
  F_SEC_NOEV="$(printf '## Needs verification\n\n'; finding Moderate 'Token may be logged' 'src/Foo/Log.php:3' "$STRUCT" '-')"
  F_LOW_SEC="$(finding Moderate 'Weak escaping' 'src/View/Render.php:3' "$SQL" 'exploit-path — <b> reaches the page' Low)"
  F_MED="$(finding Moderate 'Copied step' 'src/Foo/Bar.php:10' "$STRUCT" 'rule-violation — the step is copied' Medium)"
  F_CRIT="$(finding Critical 'Wrong total' 'src/Foo/Total.php:5' "$STRUCT" 'logic-trace — the total skips the discount')"
  F_CRIT2="$(finding Critical 'Wrong tax' 'src/Foo/Tax.php:5' "$STRUCT" 'logic-trace — the tax skips the rate')"
  F_MOD2="$(finding Moderate 'Long method' 'src/Foo/Long.php:3' "$STRUCT" 'rule-violation — the method is too long')"
  printf 'src/Foo/Bar.php\napp/Http/Orders.php\n' >"$tmp/changed-both"
  printf 'docs/readme.md\n' >"$tmp/changed-none"
  printf 'src/View/Render.php\n' >"$tmp/changed-render"
  # The values that more than one part reads. The parts run in this scope, so a part reads and assigns them.
  local C=https://github.com/acme/shop/pull/7#issuecomment- pr7=https://github.com/acme/shop/pull/7
  local task=https://github.com/acme/shop/issues/10 known_issue=https://github.com/acme/shop/issues/12
  # The pull request closes the task, and its one commit names the task with a closing keyword.
  local closes_task='[{"oid":"a1","messageHeadline":"feat(orders): add the export (#10)","messageBody":"Closes #10"}]'
  local struct_id sql_id F_SQL_MOVED PR_BASE FIXED_KNOWN_HEAD
  self_test_inputs

  "self_test_${part//-/_}"

  if [[ "$failures" -gt 0 ]]; then
    echo "review-state self-test: $failures failure(s)" >&2
    return 4
  fi
  echo 'review-state self-test: PASS'
  return 0
}

# The loop state: the run directory, the CI condition, identity, the cap, resolution, evidence, the claim, the
# dismissal, and the discussion.
# shellcheck disable=SC2016
self_test_state() {
  # --- the state lives only under the git-ignored run directory --------------------------------------------
  run_case 'a state outside the run directory is refused' 3 -- init --state review.json --repo acme/shop --pr 7
  check 'the refused state is not written' "$([[ ! -e "$repo/review.json" ]] && echo 0 || echo 1)"
  ln -s "$repo/.claude/run/elsewhere.json" "$repo/.claude/run/link.json"
  run_case 'a state that is a symbolic link is refused' 3 -- init --state .claude/run/link.json --repo acme/shop --pr 7
  run_case 'a state under .codex/run is accepted' 0 -- init --state .codex/run/review-state.json --repo acme/shop --pr 7
  run_case 'init writes a fresh state under .claude/run' 0 -- init --state "$S" --repo acme/shop --pr 7
  check 'a fresh state starts at round 0 with the default cap 2 and threshold critical' "$(q '.resumed == false and .iteration == 0 and .max_iterations == 2 and .blocking_threshold == "critical"')"
  run_case 'a state without a review round is evaluated' 0 -- evaluate --state "$S"
  check 'a state without a review round is never converged' "$(q '.verdict == "continue" and .reason == "no review round is recorded yet"')"

  # --- the CI condition: the two-round default holds only while CI runs on the pull request ---------------------
  run_case 'a project without a CI that runs starts a state with --no-ci' 0 -- init --state .claude/run/review-state-no-ci.json --repo acme/shop --pr 7 --no-ci
  check 'a state marked --no-ci takes the cap of three rounds' "$(q '.resumed == false and .max_iterations == 3')"
  check 'the mark is stored in the state' "$(jq -e '.ci == false' "$repo/.claude/run/review-state-no-ci.json" >/dev/null && echo 0 || echo 1)"
  run_case 'a state that CI left unmarked is marked later' 0 -- init --state "$S" --repo acme/shop --pr 7 --no-ci
  check 'a resume with --no-ci lifts the cap and keeps the round count' "$(q '.resumed == true and .iteration == 0 and .max_iterations == 3')"
  run_case 'a later resume without the flag keeps the mark' 0 -- init --state "$S" --repo acme/shop --pr 7
  check 'the mark survives a resume that omits the flag' "$(q '.resumed == true and .max_iterations == 3')"
  manifest '{ "review": { "max-iterations": 1 } }'
  run_case 'a manifest cap is evaluated for a state marked --no-ci' 0 -- evaluate --state "$S"
  check 'a cap that the manifest sets always wins over the --no-ci default' "$(q '.max_iterations == 1')"
  jq -c '.ci = true' "$repo/$S" >"$tmp/ci-true" && cp "$tmp/ci-true" "$repo/$S"
  run_case 'a state with ci set to true is invalid' 3 -- evaluate --state "$S"
  rm -f "$repo/$S" "$repo/.claude/run/review-state-no-ci.json"
  run_case 'init writes the state of the loop again' 0 -- init --state "$S" --repo acme/shop --pr 7
  # The scenarios below that count a third round as the cap round set the cap of three in the manifest.
  manifest '{ "review": { "max-iterations": 3 } }'

  # --- scenarios 1, 2, 3: identity -------------------------------------------------------------------------
  run_case 'round 1 is recorded' 0 -- record --state "$S" --input "$tmp/r1.md"
  check 'scenario 3: two similar but distinct defects stay two findings' "$(jq -e '[.findings[] | select(.category == "rules/security/backend")] | length == 2' "$repo/$S" >/dev/null && echo 0 || echo 1)"
  check 'round 1 counts three new blocking findings and continues' "$(q '.verdict == "continue" and .counts.new == 3 and .counts.remaining_blocking == 3 and .iteration == 1')"
  run_case 'a second round needs the changed files of its delta' 1 -- record --state "$S" --input "$tmp/r1.md"
  run_case 'round 2 is recorded' 0 -- record --state "$S" --input "$tmp/r2.md" --changed-files "$tmp/changed-none"
  check 'scenarios 1 and 2: a repeated finding and one on another line keep their identity' "$(jq -e '(.findings | length) == 3 and all(.findings[]; .status == "confirmed") and .rounds[1].new == 0' "$repo/$S" >/dev/null && echo 0 || echo 1)"
  check 'the moved finding carries its new line' "$(jq -e 'any(.findings[]; .file == "app/Http/Orders.php" and .line == 57)' "$repo/$S" >/dev/null && echo 0 || echo 1)"

  # A post-round Moderate write uses this run-local state: peer reports share one round, while a later round
  # supplies the independent repeat. The feedback analyzer retains its separate, pull-request-based evidence.
  local R=".claude/run/review-round-recurrence.json"
  (cd "$repo" && "$script" init --state "$R" --repo acme/shop --pr 7 >/dev/null)
  report "$tmp/moderate-peers.md" 1 "$F_STRUCT" "$F_STRUCT"
  run_case 'peer Moderate reports in one review round are recorded' 0 -- record --state "$R" --input "$tmp/moderate-peers.md"
  check 'peer Moderate reports stay one run-local finding in one round' "$(jq -e '(.findings | length) == 1 and .findings[0].reports == 2 and (.rounds | map(.iteration)) == [1]' "$repo/$R" >/dev/null && echo 0 || echo 1)"
  report "$tmp/moderate-repeat.md" 2 "$F_STRUCT"
  run_case 'the same Moderate finding in the next review round is recorded' 0 -- record --state "$R" --input "$tmp/moderate-repeat.md" --changed-files "$tmp/changed-none"
  check 'two review rounds preserve one Moderate identity for the post-round recurrence evidence' "$(jq -e '(.findings | length) == 1 and .findings[0].status == "confirmed" and (.rounds | map(.iteration)) == [1, 2] and .rounds[1].new == 0' "$repo/$R" >/dev/null && echo 0 || echo 1)"

  # --- scenario 6: an unresolved finding persists; a resolved claim changes nothing -------------------------
  cp "$repo/$S" "$tmp/before-r3"
  run_case 'round 3 without one finding is recorded' 0 -- record --state "$S" --input "$tmp/r3.md" --changed-files "$tmp/changed-none"
  check 'scenario 6: an unresolved finding whose file the delta did not touch stays open' "$(jq -e '[.findings[] | select(.file == "app/Http/Invoices.php")][0].status == "confirmed"' "$repo/$S" >/dev/null && echo 0 || echo 1)"
  check 'a resolved claim in report text leaves the status unchanged and the finding is reported as carried' "$(q '(.carried | length) == 1 and .counts.resolved == 0')"
  check 'scenario 8: the third unsuccessful round at the cap does not escalate: the orchestrator decides the Moderate first' "$(q '.verdict == "deferral-required" and .status == "open" and .escalation_reason == null')"
  check 'the verdict names the remaining defects and the cap' "$(q '(.blocking | length) == 4 and (.deferrable | length) == 1 and (.reason | test("round cap of 3 is reached"))')"
  run_case 'scenario 9: a Critical outside security is never deferred' 4 -- defer --state "$S" --finding "$(jq -r '.findings[] | select(.file == "src/Foo/Total.php") | .finding_id' "$repo/$S")" --url https://github.com/acme/shop/issues/9 --reason 'not allowed'
  run_case 'a finding that is not in the state is refused' 4 -- defer --state "$S" --finding r-0000000000000000 --url https://github.com/acme/shop/issues/9 --reason 'unknown finding'
  report "$tmp/r4.md" 4 "$F_SQL_MOVED" "$F_STRUCT" "$F_CRIT"
  run_case 'no round starts while the Moderate waits for the decision of the orchestrator' 5 -- record --state "$S" --input "$tmp/r4.md" --changed-files "$tmp/changed-none"
  run_case 'the final evaluation leaves what was not deferred to the next fix round' 0 -- evaluate --state "$S" --final
  check 'the final evaluation never escalates: it opens the fix round' "$(q '.verdict == "fix-round" and .status == "open" and .escalation_reason == null')"
  run_case 'the fix round is recorded without a limit of rounds' 0 -- record --state "$S" --input "$tmp/r4.md" --changed-files "$tmp/changed-none"
  check 'the fourth round is a round of the same loop, and the orchestrator decides again' "$(q '.iteration == 4 and .verdict == "deferral-required" and .rounds[3].verdict == "deferral-required"')"
  run_case 'there is no command that marks a finding resolved' 1 -- resolve --state "$S"

  # --- the default cap of two rounds: from the third round on the orchestrator decides every finding ----------
  manifest '{}'
  rm -f "$repo/$S"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
  report "$tmp/j1.md" 1 "$F_CRIT" "$F_STRUCT"
  run_case 'judge loop round 1' 0 -- record --state "$S" --input "$tmp/j1.md"
  check 'round 1 of the default cap continues' "$(q '.verdict == "continue" and .max_iterations == 2')"
  report "$tmp/j2.md" 2 "$F_CRIT" "$F_STRUCT"
  run_case 'judge loop round 2 leaves the findings open' 0 -- record --state "$S" --input "$tmp/j2.md" --changed-files "$tmp/changed-none"
  check 'two rounds that leave a finding hand the decision to the orchestrator, never to the operator' "$(q '.verdict == "deferral-required" and .status == "open" and .escalation_reason == null and .iteration == 2')"
  run_case 'no third round starts before the orchestrator decided' 5 -- record --state "$S" --input "$tmp/j2.md" --changed-files "$tmp/changed-none"
  local judge_struct judge_crit
  judge_struct="$(jq -r '.findings[] | select(.file == "src/Foo/Bar.php") | .finding_id' "$repo/$S")"
  judge_crit="$(jq -r '.findings[] | select(.file == "src/Foo/Total.php") | .finding_id' "$repo/$S")"
  run_case 'the orchestrator never judges a Critical outside the assignment' 4 -- defer --state "$S" --finding "$judge_crit" --outside-assignment --reason 'not allowed'
  run_case 'a decision without a reason is refused' 1 -- defer --state "$S" --finding "$judge_struct" --outside-assignment
  run_case 'the orchestrator judges the Moderate outside the assignment' 0 -- defer --state "$S" --finding "$judge_struct" --outside-assignment --reason 'the step belongs to an older change'
  check 'the decision is recorded with its reason and no issue' "$(q --arg id "$judge_struct" '.decisions == [{finding_id: $id, decision: "outside-assignment", reason: "the step belongs to an older change", url: null}] and .counts.deferred == 1')"
  check 'the Critical stays blocking: the next round fixes it' "$(q '.verdict == "fix-round" and .status == "open" and (.blocking | length) == 1 and .blocking[0].severity == "critical"')"
  printf 'src/Foo/Total.php\n' >"$tmp/changed-total"
  report "$tmp/j3.md" 3 "$F_CRIT"
  run_case 'the third round is a round of the orchestrator' 0 -- record --state "$S" --input "$tmp/j3.md" --changed-files "$tmp/changed-both"
  check 'the third round keeps the Critical in a fix round' "$(q '.iteration == 3 and .verdict == "fix-round" and .rounds[2].verdict == "fix-round"')"
  report "$tmp/j4.md" 4
  run_case 'the fourth round is decided the same way' 0 -- record --state "$S" --input "$tmp/j4.md" --changed-files "$tmp/changed-total"
  check 'the second fix round closes the Critical, so the loop converges with the decision kept in the report data' "$(q '.iteration == 4 and .verdict == "converged" and .counts.deferred == 1 and (.decisions | length) == 1')"
  check 'the state keeps the round verdicts in order' "$(jq -e '[.rounds[].verdict] == ["continue", "deferral-required", "fix-round", "converged"]' "$repo/$S" >/dev/null && echo 0 || echo 1)"
  # The orchestrator that leaves a Moderate to be fixed closes its decisions with the final evaluation.
  rm -f "$repo/$S"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
  report "$tmp/j6.md" 1 "$F_STRUCT"
  (cd "$repo" && "$script" record --state "$S" --input "$tmp/j6.md" >/dev/null)
  report "$tmp/j7.md" 2 "$F_STRUCT"
  run_case 'a Moderate that two rounds left open' 0 -- record --state "$S" --input "$tmp/j7.md" --changed-files "$tmp/changed-none"
  check 'the orchestrator decides the Moderate first' "$(q '.verdict == "deferral-required" and (.deferrable | length) == 1')"
  run_case 'the orchestrator leaves the Moderate to be fixed' 0 -- evaluate --state "$S" --final
  check 'the final evaluation opens the fix round, never an escalation' "$(q '.verdict == "fix-round" and .status == "open" and .escalation_reason == null and .counts.deferred == 0')"
  run_case 'the third round fixes the Moderate' 0 -- record --state "$S" --input "$tmp/j7.md" --changed-files "$tmp/changed-none"
  check 'the next round decides the still open Moderate again, in the same way' "$(q '.iteration == 3 and .verdict == "deferral-required"')"
  # A finding that two fix rounds targeted and that is still open: the orchestrator found no path, so the operator decides.
  rm -f "$repo/$S"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
  report "$tmp/x1.md" 1 "$F_CRIT"
  (cd "$repo" && "$script" record --state "$S" --input "$tmp/x1.md" >/dev/null)
  report "$tmp/x2.md" 2 "$F_CRIT"
  run_case 'the cap round leaves the Critical open' 0 -- record --state "$S" --input "$tmp/x2.md" --changed-files "$tmp/changed-none"
  check 'the Critical at the cap opens the first fix round' "$(q '.verdict == "fix-round" and .status == "open"')"
  report "$tmp/x3.md" 3 "$F_CRIT"
  run_case 'the first fix round leaves the Critical open' 0 -- record --state "$S" --input "$tmp/x3.md" --changed-files "$tmp/changed-none"
  check 'one fix round that targeted the Critical still leaves the loop in a fix round' "$(q '.verdict == "fix-round" and .status == "open" and .escalation_reason == null')"
  report "$tmp/x4.md" 4 "$F_CRIT"
  run_case 'the second fix round leaves the Critical open' 0 -- record --state "$S" --input "$tmp/x4.md" --changed-files "$tmp/changed-none"
  check 'a finding open after two fix rounds that targeted it asks the operator and keeps blocking' "$(q '.verdict == "escalated" and .status == "escalated" and .escalation_reason == "fix-rounds-spent" and .counts.remaining_blocking == 1 and (.reason | test("the operator decides"))')"
  run_case 'no round starts after the fix rounds are spent' 5 -- record --state "$S" --input "$tmp/x4.md" --changed-files "$tmp/changed-none"
  run_case 'the operator decides one more round after fix-rounds-spent' 0 -- record --state "$S" --input "$tmp/x4.md" --changed-files "$tmp/changed-none" --operator-round
  check 'an operator round never lifts the Critical from the gate' "$(q '.verdict == "escalated" and .escalation_reason == "fix-rounds-spent" and .counts.remaining_blocking == 1')"
  # Two fix rounds that close the finding in the second one never escalate.
  rm -f "$repo/$S"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
  (cd "$repo" && "$script" record --state "$S" --input "$tmp/x1.md" >/dev/null)
  (cd "$repo" && "$script" record --state "$S" --input "$tmp/x2.md" --changed-files "$tmp/changed-none" >/dev/null)
  (cd "$repo" && "$script" record --state "$S" --input "$tmp/x3.md" --changed-files "$tmp/changed-none" >/dev/null)
  report "$tmp/x5.md" 4
  printf 'src/Foo/Total.php\n' >"$tmp/changed-total2"
  run_case 'the second fix round closes the Critical' 0 -- record --state "$S" --input "$tmp/x5.md" --changed-files "$tmp/changed-total2"
  check 'a finding the second fix round closes converges the loop' "$(q '.verdict == "converged" and .status == "converged"')"

  # A state that the previous version wrote loads as history only.
  rm -f "$repo/$S"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
  report "$tmp/h1.md" 1 "$F_STRUCT"
  (cd "$repo" && "$script" record --state "$S" --input "$tmp/h1.md" >/dev/null)
  cp "$repo/$S" "$tmp/history-base"
  jq -c '.deferrals = [{finding_id: .findings[0].finding_id, url: "https://github.com/acme/shop/issues/9"}]' "$tmp/history-base" >"$repo/$S"
  run_case 'a state with the old deferral shape is evaluated' 0 -- evaluate --state "$S"
  check 'the old deferral reads as a follow-up and the Moderate stays deferred' "$(q '.counts.deferred == 1 and .decisions[0].decision == "follow-up" and .decisions[0].url == "https://github.com/acme/shop/issues/9"')"
  jq -c '.status = "escalated" | .escalation_reason = "cap-reached-hard-blockers"' "$tmp/history-base" >"$repo/$S"
  run_case 'a state with a retired escalation reason is evaluated' 0 -- evaluate --state "$S"
  check 'a retired escalation reason is history only: the loop is open again' "$(q '.status == "open" and .escalation_reason == null and .verdict == "continue"')"
  run_case 'a round after a retired escalation reason is recorded' 0 -- record --state "$S" --input "$tmp/h1.md" --changed-files "$tmp/changed-none"
  check 'the round after a retired escalation reason is an ordinary round' "$(q '.iteration == 2 and .status == "open" and .escalation_reason == null')"
  manifest '{ "review": { "max-iterations": 3 } }'

  # Older states omit typed origins. Repeating an ordinary finding still preserves unknown conditions.
  jq '(.findings[]) |= del(.s1,.s2,.s3,.splinter_provenance,.security_assessment)' "$tmp/history-base" >"$repo/$S"
  run_case 'a repeated ordinary finding from an untyped state can be recorded' 0 -- record --state "$S" --input "$tmp/h1.md" --changed-files "$tmp/changed-none"
  check 'the old ordinary origin is valid and its unverified conditions stay unknown' "$(jq -e 'any(.findings[]; .splinter_provenance == "not-splinter" and .security_assessment == "unknown" and .s1.result == "unknown")' "$repo/$S" >/dev/null && echo 0 || echo 1)"

  # --- scenarios 4 and 7: resolution, regression, and convergence before the cap ---------------------------
  rm -f "$repo/$S"
  run_case 'a new loop starts' 0 -- init --state "$S" --repo acme/shop --pr 7
  report "$tmp/a1.md" 1 "$F_SQL" "$F_STRUCT"
  run_case 'loop 2 round 1' 0 -- record --state "$S" --input "$tmp/a1.md"
  report "$tmp/a2.md" 2 "$F_STRUCT"
  run_case 'loop 2 round 2 without the fixed finding' 0 -- record --state "$S" --input "$tmp/a2.md" --changed-files "$tmp/changed-both"
  check 'a finding the round no longer carries in a changed file is resolved' "$(jq -e '[.findings[] | select(.file == "app/Http/Orders.php")][0].status == "resolved"' "$repo/$S" >/dev/null && echo 0 || echo 1)"
  report "$tmp/a3.md" 3 "$F_SQL_MOVED"
  run_case 'loop 2 round 3 brings the defect back' 0 -- record --state "$S" --input "$tmp/a3.md" --changed-files "$tmp/changed-both"
  check 'scenario 4: a resolved finding that reappears is reopened, not new' "$(q '.counts.reopened == 1 and .rounds[2].new == 0 and .rounds[2].reopened == 1')"
  check 'the reopened finding blocks again and keeps its history' "$(jq -e '([.findings[] | select(.file == "app/Http/Orders.php")][0].status == "confirmed")
      and ([.transitions[] | select(.from == "resolved" and .to == "confirmed")] | length == 1)' "$repo/$S" >/dev/null && echo 0 || echo 1)"

  rm -f "$repo/$S"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
  run_case 'loop 3 round 1' 0 -- record --state "$S" --input "$tmp/b1.md"
  run_case 'loop 3 round 2 is clean' 0 -- record --state "$S" --input "$tmp/b2.md" --changed-files "$tmp/changed-both"
  check 'scenario 7: the review passes before reaching the round cap' "$(q '.verdict == "converged" and .status == "converged" and .iteration == 2 and .counts.resolved == 1')"

  # --- scenarios 5 and 10: evidence and non-blocking findings ----------------------------------------------
  rm -f "$repo/$S"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
  report "$tmp/c1.md" 1 "$F_NOEV"
  run_case 'a round with only a finding without evidence' 0 -- record --state "$S" --input "$tmp/c1.md"
  check 'scenarios 5 and 10: a finding without evidence cannot block, and only non-blocking findings converge' "$(q '.verdict == "converged" and .counts.needs_verification == 1 and .counts.remaining_blocking == 0')"
  rm -f "$repo/$S"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
  report "$tmp/c2.md" 1 "$F_SEC_NOEV"
  run_case 'a round with a security finding without evidence' 0 -- record --state "$S" --input "$tmp/c2.md"
  check 'a security (S1-S3) finding that needs verification still blocks' "$(q '.verdict == "continue" and .blocking[0].status == "needs-verification" and .blocking[0].security == true')"
  report "$tmp/c3.md" 2 "$(finding Moderate 'Token may be logged' 'src/Foo/Log.php:3' "$STRUCT" 'logic-trace — the token reaches Log::info')"
  run_case 'the finding gains evidence in round 2' 0 -- record --state "$S" --input "$tmp/c3.md" --changed-files "$tmp/changed-none"
  report "$tmp/c4.md" 3 "$F_SEC_NOEV"
  run_case 'round 3 reports it without evidence again' 0 -- record --state "$S" --input "$tmp/c4.md" --changed-files "$tmp/changed-none"
  check 'a confirmed finding is never downgraded to needs-verification by a later round' "$(jq -e '.findings[0].status == "confirmed" and .findings[0].s1.result == "unknown" and (.findings[0].evidence | test("Log::info"))' "$repo/$S" >/dev/null && echo 0 || echo 1)"
  check 'confirmed evidence with an unresolved security assessment still blocks' "$(q '.counts.remaining_blocking == 1 and (.verdict != "converged")')"
  rm -f "$repo/$S"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
  (cd "$repo" && "$script" record --state "$S" --input "$tmp/c2.md" >/dev/null)
  run_case 'a delta that leaves a security point needing verification untouched is scoped' 0 -- scope --state "$S" --changed-files "$tmp/changed-none"
  check 'a security point needing verification outside the delta widens the next round to the whole PR' "$(q '.scope == "full" and .reasons == ["open-finding-outside-delta"]')"
  report "$tmp/c5.md" 2
  run_case 'the broad round verifies the security point as absent without a code change' 0 -- record --state "$S" --input "$tmp/c5.md" --changed-files "$tmp/changed-none"
  check 'a full round that omits a security point needing verification resolves it' "$(q '.verdict == "converged" and .counts.resolved == 1 and (.carried | length) == 0')"
  rm -f "$repo/$S"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
  (cd "$repo" && "$script" record --state "$S" --input "$tmp/c2.md" >/dev/null)
  run_case 'a delta round without scope omits the security point' 0 -- record --state "$S" --input "$tmp/c5.md" --changed-files "$tmp/changed-none"
  check 'a delta round carries a security point needing verification outside the delta' "$(q '.verdict == "continue" and (.carried | length) == 1 and .counts.resolved == 0 and .blocking[0].status == "needs-verification"')"
  rm -f "$repo/$S"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
  (cd "$repo" && "$script" record --state "$S" --input "$tmp/c1.md" >/dev/null)
  run_case 'a delta that leaves a non-security point needing verification untouched is scoped' 0 -- scope --state "$S" --changed-files "$tmp/changed-none"
  check 'a non-security point needing verification does not widen the round' "$(q '.scope == "delta" and .reasons == []')"
  run_case 'a delta round omits the non-security point' 0 -- record --state "$S" --input "$tmp/c5.md" --changed-files "$tmp/changed-none"
  check 'a non-security point that only needed verification leaves the loop on any round' "$(q '.verdict == "converged" and .counts.resolved == 1 and (.carried | length) == 0')"

  # --- a resolved claim in a PR comment: only the reviewer's re-read resolves a finding --------------------
  rm -f "$repo/$S"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
  report "$tmp/e1.md" 1 "$F_SQL"
  (cd "$repo" && "$script" record --state "$S" --input "$tmp/e1.md" >/dev/null)
  local claimed_id
  claimed_id="$(jq -r '.findings[0].finding_id' "$repo/$S")"
  pr_comments "$(comment 21 OWNER "$claimed_id is resolved.")"
  run_case 'a delta after the resolved claim is scoped' 0 -- scope --state "$S" --changed-files "$tmp/changed-none"
  check 'the round after the resolved claim reviews the whole PR' "$(q '.scope == "full"')"
  rm -f "$tmp/loader-calls"
  report "$tmp/e2.md" 2 "$F_SQL"
  run_case 'a full round that still carries the claimed finding is recorded' 0 -- record --state "$S" --input "$tmp/e2.md" --changed-files "$tmp/changed-none"
  check 'a resolved claim in a PR comment leaves the status unchanged' "$(jq -e '.findings[0].status == "confirmed" and ([.transitions[] | select(.to == "resolved")] | length) == 0' "$repo/$S" >/dev/null && echo 0 || echo 1)"
  check 'the round never reads the PR comments' "$([[ ! -e "$tmp/loader-calls" ]] && echo 0 || echo 1)"
  cp "$repo/$S" "$tmp/before-claim"
  run_case 'a resolved claim in an owner PR comment never dismisses a security finding' 4 -- dismiss --state "$S" --finding "$claimed_id" --comment https://github.com/acme/shop/pull/7#issuecomment-21
  check 'the refused claim leaves the state untouched' "$(cmp -s "$tmp/before-claim" "$repo/$S" && echo 0 || echo 1)"

  # --- dismissal: only a trusted author, never a security finding ------------------------------------------
  rm -f "$repo/$S"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
  report "$tmp/d1.md" 1 "$F_STRUCT" "$F_SQL" "$(finding Moderate 'Copied step' 'src/Foo/Qux.php:5' "$STRUCT" 'rule-violation — the step is copied')"
  (cd "$repo" && "$script" record --state "$S" --input "$tmp/d1.md" >/dev/null)
  local other_id
  struct_id="$(jq -r '.findings[] | select(.file == "src/Foo/Bar.php") | .finding_id' "$repo/$S")"
  sql_id="$(jq -r '.findings[] | select(.file == "app/Http/Orders.php") | .finding_id' "$repo/$S")"
  other_id="$(jq -r '.findings[] | select(.file == "src/Foo/Qux.php") | .finding_id' "$repo/$S")"
  cp "$repo/$S" "$tmp/before-dismiss"
  pr_comments "$(comment 11 CONTRIBUTOR "Not a defect, please drop $struct_id.")" "$(comment 12 OWNER "Not a defect, please drop $struct_id.")" \
    "$(comment 13 OWNER $'Dropped by the owner.\n\n<!-- cr-comment:actor=leonardo-bot -->')" "$(comment 14 OWNER 'LGTM, thanks for the quick turnaround.')" \
    "$(comment 15 NONE "Not a defect: $struct_id.")" "$(jq -n -c --arg id "$struct_id" '{author: "x", body: "Not a defect: \($id).", url: "https://github.com/acme/shop/pull/7#issuecomment-16"}')"
  run_case 'a caller-stated association is no longer accepted' 1 -- dismiss --state "$S" --finding "$struct_id" --association OWNER
  run_case 'a rejection by a CONTRIBUTOR is refused' 4 -- dismiss --state "$S" --finding "$struct_id" --comment "${C}11"
  check 'the refused rejection leaves the status open' "$(cmp -s "$tmp/before-dismiss" "$repo/$S" && echo 0 || echo 1)"
  run_case 'a rejection by an author with no association is refused' 4 -- dismiss --state "$S" --finding "$struct_id" --comment "${C}15"
  run_case 'a rejection whose association the loader does not return is refused' 4 -- dismiss --state "$S" --finding "$struct_id" --comment "${C}16"
  run_case 'agent output from an OWNER account is never a trusted rejection' 4 -- dismiss --state "$S" --finding "$struct_id" --comment "${C}13"
  check 'the refused agent output names the agent marker' "$(grep -q 'carries an agent marker' "$tmp/err" && echo 0 || echo 1)"
  run_case 'a trusted comment that does not name the finding is refused' 4 -- dismiss --state "$S" --finding "$struct_id" --comment "${C}14"
  check 'the refused rejection names the finding it does not mention' "$(grep -q "the comment does not name finding $struct_id" "$tmp/err" && echo 0 || echo 1)"
  run_case 'a comment the pull request does not carry is refused' 4 -- dismiss --state "$S" --finding "$struct_id" --comment "${C}99"
  run_case 'a comment on another pull request is refused' 4 -- dismiss --state "$S" --finding "$struct_id" --comment https://github.com/acme/shop/pull/8#issuecomment-12
  run_case 'a rejection URL that is not a pull-request comment is a usage error' 1 -- dismiss --state "$S" --finding "$struct_id" --comment https://evil.example/acme/shop/pull/7#issuecomment-12
  mv "$tmp/pr.json" "$tmp/pr.saved"
  run_case 'a rejection the loader cannot load is refused' 4 -- dismiss --state "$S" --finding "$struct_id" --comment "${C}12"
  mv "$tmp/pr.saved" "$tmp/pr.json"
  check 'every refused rejection leaves the state untouched' "$(cmp -s "$tmp/before-dismiss" "$repo/$S" && echo 0 || echo 1)"
  rm -f "$tmp/loader-calls"
  run_case 'a security finding is never dismissed, even by the owner' 4 -- dismiss --state "$S" --finding "$sql_id" --comment "${C}12"
  check 'a security finding is refused before the loader runs' "$([[ ! -e "$tmp/loader-calls" ]] && echo 0 || echo 1)"
  run_case 'the owner dismisses a non-security finding' 0 -- dismiss --state "$S" --finding "$struct_id" --comment "${C}12"
  check 'the dismissal reads the association from the loaded pull request' "$(grep -qx 'https://github.com/acme/shop/pull/7' "$tmp/loader-calls" && echo 0 || echo 1)"
  check 'the dismissal is recorded with its trusted actor' "$(jq -e --arg id "$struct_id" '(.findings[] | select(.finding_id == $id) | .status) == "dismissed"
      and any(.transitions[]; .finding_id == $id and .to == "dismissed" and .actor == "trusted:OWNER")' "$repo/$S" >/dev/null && echo 0 || echo 1)"
  run_case 'one comment dismisses only the finding it names' 4 -- dismiss --state "$S" --finding "$other_id" --comment "${C}12"
  check 'the finding the comment does not name stays open' "$(jq -e --arg id "$other_id" '(.findings[] | select(.finding_id == $id) | .status) == "new"' "$repo/$S" >/dev/null && echo 0 || echo 1)"
  report "$tmp/d2.md" 2 "$F_STRUCT" "$F_SQL"
  run_case 'the reviewer reports the dismissed finding again' 0 -- record --state "$S" --input "$tmp/d2.md" --changed-files "$tmp/changed-both"
  check 'a dismissed finding the code still carries reopens instead of being suppressed' "$(jq -e --arg id "$struct_id" '(.findings[] | select(.finding_id == $id) | .status) == "confirmed"' "$repo/$S" >/dev/null && echo 0 || echo 1)"
  run_case 'a deferral before the cap round is refused' 4 -- defer --state "$S" --finding "$struct_id" --url https://github.com/acme/shop/issues/9 --reason 'too early'

  # --- discussion after the report: closes a non-security finding of any severity, never a security finding ----
  local saved_state="$tmp/state-before-discussion-section"
  cp "$repo/$S" "$saved_state"
  rm -f "$repo/$S" "$tmp/answers" "$tmp/answer-calls"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
  local F_CRIT_PLAIN F_CRIT_UNKNOWN
  F_CRIT_PLAIN="$(printf '%s\n' '### 🔴 Critical 1. Save stops early' '' '- **Location:** `src/Foo/Save.php:8`' "- **Rule:** \`$STRUCT\`" \
    '- **Security assessment:** not-met' '- **S1 result:** not-met' '- **S1 evidence:** No security lens raised the finding.' \
    '- **S2 result:** not-met' '- **S2 evidence:** The finding cites no security rule.' \
    '- **S3 result:** not-met' '- **S3 evidence:** The defect is on no security surface.' \
    '- **Provenance:** `regression — introduced in this revision`' '- **Impact:** Save stops early impact.' \
    '- **Evidence:** logic-trace — the later steps never run' '- **Faulty Example:** x' '- **Expected behavior:** y' '- **Test hint:** z' \
    '- **Suggested fix:** n/a — w')"
  F_CRIT_UNKNOWN="$(finding Critical 'Send stops early' 'src/Foo/Send.php:4' "$STRUCT" 'logic-trace — the send never runs')"
  report "$tmp/t1.md" 1 "$F_CRIT_PLAIN" "$F_CRIT_UNKNOWN" "$F_SQL" "$F_STRUCT"
  (cd "$repo" && "$script" record --state "$S" --input "$tmp/t1.md" >/dev/null)
  local crit_id talk_sql_id talk_struct_id unknown_id
  crit_id="$(jq -r '.findings[] | select(.file == "src/Foo/Save.php") | .finding_id' "$repo/$S")"
  unknown_id="$(jq -r '.findings[] | select(.file == "src/Foo/Send.php") | .finding_id' "$repo/$S")"
  talk_sql_id="$(jq -r '.findings[] | select(.file == "app/Http/Orders.php") | .finding_id' "$repo/$S")"
  talk_struct_id="$(jq -r '.findings[] | select(.file == "src/Foo/Bar.php") | .finding_id' "$repo/$S")"
  printf '%s\n' 'https://github.com/acme/shop/pull/7#issuecomment-31' '10431' >"$tmp/answers"
  local AFTER=2026-12-01T09:00:00Z
  cp "$repo/$S" "$tmp/before-discussion"
  run_case 'a comment the answer check refuses discusses nothing' 4 -- discussed --state "$S" --finding "$crit_id" --comment https://github.com/acme/shop/pull/7#issuecomment-32 --after "$AFTER"
  check 'the refused discussion leaves the state untouched' "$(cmp -s "$tmp/before-discussion" "$repo/$S" && echo 0 || echo 1)"
  run_case 'a discussion without --after is a usage error' 1 -- discussed --state "$S" --finding "$crit_id" --comment 10431
  rm -f "$tmp/answer-calls"
  run_case 'a discussion never closes a security finding' 4 -- discussed --state "$S" --finding "$talk_sql_id" --comment 10431 --after "$AFTER"
  check 'a security finding is refused before the answer check runs' "$([[ ! -e "$tmp/answer-calls" ]] && echo 0 || echo 1)"
  run_case 'a Critical without a complete non-security assessment is never closed by a discussion' 4 -- discussed --state "$S" --finding "$unknown_id" --comment 10431 --after "$AFTER"
  run_case 'a JIRA reply closes a non-security Critical' 0 -- discussed --state "$S" --finding "$crit_id" --comment 10431 --after "$AFTER" --source ACME-1
  check 'the answer check gets the pull request, the comment, the report time, and the source' \
    "$(grep -qxF -- "answer --pr-url https://github.com/acme/shop/pull/7 --comment 10431 --after $AFTER --source ACME-1" "$tmp/answer-calls" && echo 0 || echo 1)"
  check 'the discussed finding is dismissed by the actor discussed' "$(jq -e --arg id "$crit_id" '(.findings[] | select(.finding_id == $id) | .status) == "dismissed"
      and any(.transitions[]; .finding_id == $id and .to == "dismissed" and .actor == "discussed")' "$repo/$S" >/dev/null && echo 0 || echo 1)"
  run_case 'a GitHub reply closes a non-security Moderate' 0 -- discussed --state "$S" --finding "$talk_struct_id" --comment https://github.com/acme/shop/pull/7#issuecomment-31 --after "$AFTER"
  run_case 'the state with a discussed Critical stays valid on evaluate' 0 -- evaluate --state "$S"
  check 'a discussed Critical is not reopened for a new assessment' "$(jq -e --arg id "$crit_id" '(.findings[] | select(.finding_id == $id) | .status) == "dismissed"' "$repo/$S" >/dev/null && echo 0 || echo 1)"
  check 'the discussed findings no longer block' "$(jq -e --arg a "$crit_id" --arg b "$talk_struct_id" '[.findings[] | select(.status == "new" or .status == "confirmed" or .status == "needs-verification") | .finding_id] | (index([$a]) == null and index([$b]) == null)' "$repo/$S" >/dev/null && echo 0 || echo 1)"
  check 'the security finding still blocks' "$(jq -e --arg id "$talk_sql_id" '(.findings[] | select(.finding_id == $id) | .status) | IN("new", "confirmed")' "$repo/$S" >/dev/null && echo 0 || echo 1)"
  report "$tmp/t2.md" 2 "$F_CRIT_PLAIN" "$F_CRIT_UNKNOWN" "$F_SQL"
  run_case 'the reviewer reports the discussed finding again' 0 -- record --state "$S" --input "$tmp/t2.md" --changed-files "$tmp/changed-both"
  check 'the same finding_id as a discussed finding stays closed' "$(jq -e --arg id "$crit_id" '(.findings[] | select(.finding_id == $id) | .status) == "dismissed"' "$repo/$S" >/dev/null && echo 0 || echo 1)"
  run_case 'a closed finding cannot be discussed again' 4 -- discussed --state "$S" --finding "$crit_id" --comment 10431 --after "$AFTER"
  cp "$saved_state" "$repo/$S"
}

# The known points: a security finding with a confirmed owner, its provenance, and its reach in the pull request.
# shellcheck disable=SC2016
self_test_known_surface() {
  known_fixtures
  # A confirmed human owner can own a linked non-Critical security finding. Critical always blocks.
  local SURF=".claude/run/review-state-surface.json" sec_id spl_id kiss
  raised() { printf '%s\n' "$2" | awk -v o="$1" '/^- \*\*Provenance:\*\*/ { print "- **Raised by:** " o } { print }'; }
  local F_SPL F_OWNED
  F_SPL="$(raised splinter "$(finding Critical 'Merge gate reads a stale head' 'src/Gate/Spl.php:3' "$STRUCT" 'rule-violation — the head is read once')")"
  F_SPL+=$'\n- **Security assessment:** met\n- **S1 result:** met\n- **S1 evidence:** The independent control review found the approval bound to a stale head.\n- **S2 result:** not-met\n- **S2 evidence:** The report cites the structure rule.\n- **S3 result:** met\n- **S3 evidence:** The approval governs the merge of the reviewed revision.'
  F_OWNED="$(finding Moderate 'Raw query' 'app/Http/Orders.php:42' "$SQL" 'synthetic evidence' '' 'pre-existing — untouched by this revision')"
  (cd "$repo" && "$script" init --state "$SURF" --repo acme/shop --pr 7 >/dev/null)
  report "$tmp/n0.md" 1 "$F_OWNED" "$F_SPL"
  (cd "$repo" && "$script" record --state "$SURF" --input "$tmp/n0.md" >/dev/null)
  sec_id="$(jq -r '.findings[] | select(.file == "app/Http/Orders.php") | .finding_id' "$repo/$SURF")"
  spl_id="$(jq -r '.findings[] | select(.file == "src/Gate/Spl.php") | .finding_id' "$repo/$SURF")"
  check 'both security findings of the round are security records' "$(jq -e '[.findings[].security] == [true, true]' "$repo/$SURF" >/dev/null && echo 0 || echo 1)"
  cp "$repo/$SURF" "$tmp/surface-before"
  jq --arg id "$sec_id" '(.findings[]|select(.finding_id==$id)).s3={result:"unknown", evidence:null}' "$tmp/surface-before" >"$repo/$SURF"
  run_case 'a partial unknown condition blocks despite the trusted link and confirmed human owner' 4 -- known --state "$SURF" --finding "$sec_id" --source "$task" --issue "$known_issue" --covers 'The issue describes it.'
  local origin
  for origin in splinter leonardo-security; do
    jq --arg id "$sec_id" --arg origin "$origin" '(.findings[]|select(.finding_id==$id)) |=
      (.security=false | .security_assessment="unknown" | .splinter_provenance=$origin | .s1={result:"unknown",evidence:null} | .s2=.s1 | .s3=.s1)' "$tmp/surface-before" >"$repo/$SURF"
    run_case "an unknown $origin assessment cannot become a known point" 4 -- known --state "$SURF" --finding "$sec_id" --source "$task" --issue "$known_issue" --covers 'The issue describes it.'
  done
  jq --arg id "$sec_id" '(.findings[]|select(.finding_id==$id)) |= del(.s1,.s2,.s3,.splinter_provenance,.security_assessment)' "$tmp/surface-before" >"$repo/$SURF"
  run_case 'legacy security needs a current assessment even with complete independent owner proof' 4 -- known --state "$SURF" --finding "$sec_id" --source "$task" --issue "$known_issue" --covers 'The issue describes it.'
  cp "$tmp/surface-before" "$repo/$SURF"
  # The trust checks of the link stay: an untrusted author, another repository, a closed issue, and an issue the task
  # does not link make no known point, so the security finding stays a finding that blocks.
  for kiss in https://github.com/acme/shop/issues/13 https://github.com/evil/x/issues/1 https://github.com/acme/shop/issues/14 \
    https://github.com/acme/shop/issues/15; do
    run_case "a security finding is no known point from the untrusted link ${kiss#https://github.com/}" 4 -- known --state "$SURF" --finding "$sec_id" --source "$task" --issue "$kiss" --covers 'The issue describes it.'
  done
  check 'every refused link leaves the state unchanged' "$(cmp -s "$tmp/surface-before" "$repo/$SURF" && echo 0 || echo 1)"
  run_case 'a Critical security finding stays open even with a confirmed owner' 4 -- known --state "$SURF" --finding "$spl_id" --source "$task" --issue "$known_issue" --covers 'x'
  local target_fixture="$tmp/gh-issue-acme-shop-12.json"
  cp "$target_fixture" "$tmp/active-owner"
  jq -c '.knownProof.assignees = []' "$tmp/active-owner" >"$target_fixture"
  run_case 'an unassigned security issue does not qualify' 4 -- known --state "$SURF" --finding "$sec_id" --source "$task" --issue "$known_issue" --covers 'x'
  jq -c '.knownProof.assignees[0].__typename = "Bot"' "$tmp/active-owner" >"$target_fixture"
  run_case 'an assigned bot does not qualify' 4 -- known --state "$SURF" --finding "$sec_id" --source "$task" --issue "$known_issue" --covers 'x'
  cp "$tmp/active-owner" "$target_fixture"
  write_owner_store '{"matches":[]}'
  run_case 'an assignee the operator has not confirmed for the repository does not qualify' 4 -- known --state "$SURF" --finding "$sec_id" --source "$task" --issue "$known_issue" --covers 'x'
  write_owner_store "${GH_OWNER//\"543\"/\"544\"}"
  run_case 'a confirmation of another account does not qualify' 4 -- known --state "$SURF" --finding "$sec_id" --source "$task" --issue "$known_issue" --covers 'x'
  write_owner_store "${GH_OWNER//acme\/shop/acme\/other}"
  run_case 'a confirmation recorded for another repository does not qualify' 4 -- known --state "$SURF" --finding "$sec_id" --source "$task" --issue "$known_issue" --covers 'x'
  write_owner_store "${GH_OWNER//\"765\"/\"999\"}"
  run_case 'a confirmation bound to another repository ID does not qualify' 4 -- known --state "$SURF" --finding "$sec_id" --source "$task" --issue "$known_issue" --covers 'x'
  write_owner_store "$GH_OWNER"
  chmod 644 "$OWNER_STORE"
  run_case 'a store that other users can read is not trusted' 4 -- known --state "$SURF" --finding "$sec_id" --source "$task" --issue "$known_issue" --covers 'x'
  chmod 600 "$OWNER_STORE"
  check 'every refused owner leaves the security finding blocking' "$(cmp -s "$tmp/surface-before" "$repo/$SURF" && echo 0 || echo 1)"
  write_owner_store "$JIRA_OWNER"
  run_case 'the confirmed JIRA match of the same account also qualifies on GitHub' 0 -- known --state "$SURF" --finding "$sec_id" --source "$task" --issue "$known_issue" --covers 'The issue describes it.'
  run_case 'the known point is reopened to repeat the check with the GitHub confirmation alone' 0 -- known --state "$SURF" --finding "$sec_id" --reopen
  write_owner_store "$GH_OWNER"
  run_case 'a security finding with a confirmed current human owner is marked known' 0 -- known --state "$SURF" --finding "$sec_id" --source "$task" --issue "$known_issue" --covers 'The issue describes it.'
  check 'the security known point leaves the counts, and the security finding no linked issue reports still blocks' \
    "$(q --arg s "$spl_id" '.counts.known == 1 and .counts.remaining_blocking == 1 and (.blocking | length) == 1 and .blocking[0].finding_id == $s and .blocking[0].security == true')"
  check 'the state keeps the security flag and the pre-existing provenance of the marked finding' "$(jq -e '.known_points[0].marked.security == true and .known_points[0].marked.provenance == "pre-existing"' "$repo/$SURF" >/dev/null && echo 0 || echo 1)"
  run_case 'the state with a security known point is valid' 0 -- evaluate --state "$SURF"
  # The same security finding reported again, unchanged, stays known; reported changed, it is a finding again.
  report "$tmp/n0b.md" 2 "$F_OWNED" "$F_SPL"
  run_case 'the security known point is reported again unchanged' 0 -- record --state "$SURF" --input "$tmp/n0b.md" --changed-files "$tmp/changed-both"
  check 'an unchanged report keeps the security known point known' "$(jq -e --arg id "$sec_id" '(.findings[] | select(.finding_id == $id) | .status) == "known" and [.known_points[].finding_id] == [$id]' "$repo/$SURF" >/dev/null && echo 0 || echo 1)"
  report "$tmp/n0c.md" 3 "$(finding Moderate 'Raw query' 'app/Http/Orders.php:42' "$SQL" 'exploit-path — sort=1;DROP now also reaches the export')" "$F_SPL"
  run_case 'the security known point is reported again wider than it was marked' 0 -- record --state "$SURF" --input "$tmp/n0c.md" --changed-files "$tmp/changed-both"
  check 'a report that differs from the marked finding opens it as a blocking security finding' \
    "$(jq -e --arg id "$sec_id" '(.findings[] | select(.finding_id == $id) | .status) == "confirmed" and ((.known_points // []) == [])' "$repo/$SURF" >/dev/null && echo 0 || echo 1)"
  run_case 'the state after the wider report is valid' 0 -- evaluate --state "$SURF"
  check 'the reopened security finding blocks again' "$(q --arg id "$sec_id" '.counts.known == 0 and any(.blocking[]; .finding_id == $id and .security == true)')"
  # The problem must predate the pull request: a security finding that this revision introduced, or one whose report
  # states no provenance, blocks even with a confirmed owner. The pre-existing finding above is marked known.
  local prov_label prov_block reg_id SURF_REG=".claude/run/review-state-provenance.json"
  for prov_label in 'regression' 'unstated'; do
    if [[ "$prov_label" == regression ]]; then
      prov_block="$(finding Moderate 'Raw query' 'app/Http/Orders.php:42' "$SQL" 'synthetic evidence')"
    else
      prov_block="$(finding Moderate 'Raw query' 'app/Http/Orders.php:42' "$SQL" 'synthetic evidence' | grep -v 'Provenance:')"
    fi
    rm -f "$repo/$SURF_REG"
    (cd "$repo" && "$script" init --state "$SURF_REG" --repo acme/shop --pr 7 >/dev/null)
    report "$tmp/n0p.md" 1 "$prov_block"
    (cd "$repo" && "$script" record --state "$SURF_REG" --input "$tmp/n0p.md" >/dev/null)
    reg_id="$(jq -r '.findings[0].finding_id' "$repo/$SURF_REG")"
    check "the $prov_label security finding is a security record in the state" "$(jq -e '.findings[0].security == true' "$repo/$SURF_REG" >/dev/null && echo 0 || echo 1)"
    cp "$repo/$SURF_REG" "$tmp/provenance-before"
    run_case "a $prov_label security finding is no known point even with a confirmed owner" 4 -- known --state "$SURF_REG" --finding "$reg_id" --source "$task" --issue "$known_issue" --covers 'x'
    check "the refused $prov_label security finding stays blocking and the state unchanged" "$(cmp -s "$tmp/provenance-before" "$repo/$SURF_REG" && echo 0 || echo 1)"
  done
  # The label of a later round is relative to that round's delta, so it proves nothing about the pull request: a finding
  # that any round reported as a regression stays one, and the script bounds the reach by the diff of the pull request.
  rm -f "$repo/$SURF_REG"
  (cd "$repo" && "$script" init --state "$SURF_REG" --repo acme/shop --pr 7 >/dev/null)
  report "$tmp/n0q1.md" 1 "$(finding Moderate 'Raw query' 'app/Http/Orders.php:42' "$SQL" 'synthetic evidence')"
  (cd "$repo" && "$script" record --state "$SURF_REG" --input "$tmp/n0q1.md" >/dev/null)
  reg_id="$(jq -r '.findings[0].finding_id' "$repo/$SURF_REG")"
  report "$tmp/n0q2.md" 2 "$(finding Moderate 'Raw query' 'app/Http/Orders.php:42' "$SQL" 'synthetic evidence' '' 'pre-existing — carried from round 1')"
  run_case 'round 2 carries the regression of round 1 as pre-existing' 0 -- record --state "$SURF_REG" --input "$tmp/n0q2.md" --changed-files "$tmp/changed-none"
  check 'the state keeps the regression provenance that round 1 recorded' "$(jq -e --arg id "$reg_id" '(.findings[] | select(.finding_id == $id) | .provenance) == "regression"' "$repo/$SURF_REG" >/dev/null && echo 0 || echo 1)"
  cp "$repo/$SURF_REG" "$tmp/provenance-before"
  run_case 'a security finding carried as pre-existing from a regression is no known point' 4 -- known --state "$SURF_REG" --finding "$reg_id" --source "$task" --issue "$known_issue" --covers 'x'
  check 'the refused carried regression stays blocking and the state unchanged' "$(cmp -s "$tmp/provenance-before" "$repo/$SURF_REG" && echo 0 || echo 1)"
  local reach_label reach_where
  for reach_label in 'a changed line' 'an added file' 'a line beyond the end of an added file' 'a line beyond the end of a changed file' \
    'a symbolic link to a changed file' 'a symbolic link that the pull request adds' 'a file behind a directory symbolic link' \
    'a file with no line' 'an absolute path' 'a basename' 'a path of another case' 'a file the head lacks'; do
    case "$reach_label" in
    'a changed line') reach_where='app/Http/Orders.php:10' ;;
    'an added file') reach_where='app/Http/Exports.php:3' ;;
    'a line beyond the end of an added file') reach_where='app/Http/Exports.php:500' ;;
    'a line beyond the end of a changed file') reach_where='app/Http/Orders.php:500' ;;
    'a symbolic link to a changed file') reach_where='app/Http/OrdersLink.php:10' ;;
    'a symbolic link that the pull request adds') reach_where='app/Http/AddedLink.php:10' ;;
    'a file behind a directory symbolic link') reach_where='app/HttpLink/Orders.php:10' ;;
    'an absolute path') reach_where='/Users/dev/wt/agent-cr-x/app/Http/Orders.php:10' ;;
    'a basename') reach_where='Orders.php:10' ;;
    'a path of another case') reach_where='app/http/orders.php:10' ;;
    'a file the head lacks') reach_where='app/Http/Missing.php:3' ;;
    *) reach_where='app/Http/Orders.php' ;;
    esac
    rm -f "$repo/$SURF_REG"
    (cd "$repo" && "$script" init --state "$SURF_REG" --repo acme/shop --pr 7 >/dev/null)
    report "$tmp/n0r.md" 1 "$(finding Moderate 'Raw query' "$reach_where" "$SQL" 'synthetic evidence' '' 'pre-existing — untouched by this revision')"
    (cd "$repo" && "$script" record --state "$SURF_REG" --input "$tmp/n0r.md" >/dev/null)
    reg_id="$(jq -r '.findings[0].finding_id' "$repo/$SURF_REG")"
    cp "$repo/$SURF_REG" "$tmp/provenance-before"
    run_case "a pre-existing security finding on $reach_label of the pull request diff is no known point" 4 -- known --state "$SURF_REG" --finding "$reg_id" --source "$task" --issue "$known_issue" --covers 'x'
    check "the finding on $reach_label of the pull request diff stays blocking and the state unchanged" "$(cmp -s "$tmp/provenance-before" "$repo/$SURF_REG" && echo 0 || echo 1)"
  done
  # The reach never depends on the working directory: from a subdirectory of the repository, with an absolute state
  # path, a changed line and an added file stay outside the known points and the state stays as it was.
  local reach_dir
  for reach_dir in app app/Http; do
    for reach_where in 'app/Http/Orders.php:10' 'app/Http/Exports.php:3'; do
      rm -f "$repo/$SURF_REG"
      (cd "$repo" && "$script" init --state "$SURF_REG" --repo acme/shop --pr 7 >/dev/null)
      report "$tmp/n0t.md" 1 "$(finding Moderate 'Raw query' "$reach_where" "$SQL" 'synthetic evidence' '' 'pre-existing — untouched by this revision')"
      (cd "$repo" && "$script" record --state "$SURF_REG" --input "$tmp/n0t.md" >/dev/null)
      reg_id="$(jq -r '.findings[0].finding_id' "$repo/$SURF_REG")"
      cp "$repo/$SURF_REG" "$tmp/provenance-before"
      case_dir="$repo/$reach_dir"
      run_case "a pre-existing security finding on ${reach_where##*/} is no known point when known runs from $reach_dir" 4 -- known --state "$repo/$SURF_REG" --finding "$reg_id" --source "$task" --issue "$known_issue" --covers 'x'
      case_dir=''
      check "the finding on ${reach_where##*/} stays blocking and the state unchanged when known runs from $reach_dir" "$(cmp -s "$tmp/provenance-before" "$repo/$SURF_REG" && echo 0 || echo 1)"
    done
  done
}

# The known points: the reach under a caller environment, the history proof, and the owner fix of a JIRA task.
# shellcheck disable=SC2016
self_test_known_owners() {
  known_fixtures
  local reg_id reach_dir reach_where SURF_REG=".claude/run/review-state-provenance.json"
  # Nothing the caller carries changes the reach either: a local `diff.relative` setting, a configuration override in the
  # environment (`GIT_CONFIG_COUNT`, `GIT_CONFIG_PARAMETERS`), and `GIT_LITERAL_PATHSPECS` all leave a changed line and an
  # added file outside the known points, from a directory that the pull request does not touch and from one it does.
  mkdir -p "$repo/lib"
  local reach_env
  reach_env_set() {
    case "$1" in
    'a local diff.relative setting') git -C "$repo" config diff.relative true ;;
    'GIT_CONFIG_COUNT') export GIT_CONFIG_COUNT=1 GIT_CONFIG_KEY_0=diff.relative GIT_CONFIG_VALUE_0=true ;;
    'GIT_CONFIG_PARAMETERS') export GIT_CONFIG_PARAMETERS="'diff.relative=true'" ;;
    *) export GIT_LITERAL_PATHSPECS=1 ;;
    esac
  }
  reach_env_clear() {
    git -C "$repo" config --unset diff.relative 2>/dev/null || true
    unset GIT_CONFIG_COUNT GIT_CONFIG_KEY_0 GIT_CONFIG_VALUE_0 GIT_CONFIG_PARAMETERS GIT_LITERAL_PATHSPECS
  }
  for reach_env in 'a local diff.relative setting' 'GIT_CONFIG_COUNT' 'GIT_CONFIG_PARAMETERS' 'GIT_LITERAL_PATHSPECS'; do
    for reach_dir in lib app/Http; do
      for reach_where in 'app/Http/Orders.php:10' 'app/Http/Exports.php:3'; do
        rm -f "$repo/$SURF_REG"
        (cd "$repo" && "$script" init --state "$SURF_REG" --repo acme/shop --pr 7 >/dev/null)
        report "$tmp/n0t.md" 1 "$(finding Moderate 'Raw query' "$reach_where" "$SQL" 'synthetic evidence' '' 'pre-existing — untouched by this revision')"
        (cd "$repo" && "$script" record --state "$SURF_REG" --input "$tmp/n0t.md" >/dev/null)
        reg_id="$(jq -r '.findings[0].finding_id' "$repo/$SURF_REG")"
        cp "$repo/$SURF_REG" "$tmp/provenance-before"
        case_dir="$repo/$reach_dir"
        reach_env_set "$reach_env"
        run_case "a pre-existing security finding on ${reach_where##*/} is no known point under $reach_env from $reach_dir" 4 -- known --state "$repo/$SURF_REG" --finding "$reg_id" --source "$task" --issue "$known_issue" --covers 'x'
        reach_env_clear
        case_dir=''
        check "the finding on ${reach_where##*/} stays blocking and the state unchanged under $reach_env from $reach_dir" "$(cmp -s "$tmp/provenance-before" "$repo/$SURF_REG" && echo 0 || echo 1)"
      done
    done
  done
  # The history check of a tracked old gap reads the diff of the pull request from the repository root too: a scanner
  # stub marks the point that it is reached, so a changed file is refused before the scanner from any directory.
  local hist_skills="$tmp/hist-skills" hist_finding hist_witness='0000000000000000000000000000000000000000' hist_dir hist_path
  mkdir -p "$hist_skills/git-history-exposure-audit/scripts"
  printf '#!/usr/bin/env bash\ntouch "%s/history-scanner-ran"\nexit 1\n' "$tmp" >"$hist_skills/git-history-exposure-audit/scripts/history-scan.sh"
  chmod +x "$hist_skills/git-history-exposure-audit/scripts/history-scan.sh"
  for hist_dir in . app app/Http; do
    for hist_path in 'app/Http/Orders.php:no' 'app/Http/OrdersLink.php:yes'; do
      hist_finding="$(jq -cn --arg p "${hist_path%%:*}" --arg w "$hist_witness" \
        '{severity: "medium", evidence: ("history-baseline: " + $w + " rule-x path " + $p), cause_key: "whole-project-rule-x", file: $p}')"
      rm -f "$tmp/history-scanner-ran"
      (cd "$repo/$hist_dir" && WHOLE_PROOF_SKILLS="$hist_skills" TMP="$tmp" whole_history_evidence "$PR_BASE" "$FIXED_KNOWN_HEAD" "$hist_finding") >/dev/null 2>&1 || true
      check "the history check of ${hist_path%%:*} reaches the scanner: ${hist_path##*:}, run from $hist_dir" \
        "$([[ "$([[ -e "$tmp/history-scanner-ran" ]] && echo yes || echo no)" == "${hist_path##*:}" ]] && echo 0 || echo 1)"
    done
  done
  for reach_env in 'a local diff.relative setting' 'GIT_CONFIG_COUNT' 'GIT_CONFIG_PARAMETERS' 'GIT_LITERAL_PATHSPECS'; do
    for hist_dir in lib app/Http; do
      for hist_path in 'app/Http/Orders.php:no' 'app/Http/OrdersLink.php:yes'; do
        hist_finding="$(jq -cn --arg p "${hist_path%%:*}" --arg w "$hist_witness" \
          '{severity: "medium", evidence: ("history-baseline: " + $w + " rule-x path " + $p), cause_key: "whole-project-rule-x", file: $p}')"
        rm -f "$tmp/history-scanner-ran"
        reach_env_set "$reach_env"
        (cd "$repo/$hist_dir" && WHOLE_PROOF_SKILLS="$hist_skills" TMP="$tmp" whole_history_evidence "$PR_BASE" "$FIXED_KNOWN_HEAD" "$hist_finding") >/dev/null 2>&1 || true
        reach_env_clear
        check "the history check of ${hist_path%%:*} reaches the scanner: ${hist_path##*:}, under $reach_env from $hist_dir" \
          "$([[ "$([[ -e "$tmp/history-scanner-ran" ]] && echo yes || echo no)" == "${hist_path##*:}" ]] && echo 0 || echo 1)"
      done
    done
  done
  # The history proof reads the answer of the real scanner, so a scan that left a part of the content unread proves nothing,
  # and nothing of the caller's environment changes what the scanner reads. Each pull request below keeps the file of the old
  # gap as it was or carries a new value of the same class; a refused row must stay refused, the other must be accepted.
  # The fixture addresses are composed at run time, so no address of a private range ever stands in this file or its history.
  local hfx="$tmp/hist-fixture" hfx_base hfx_head hfx_finding hfx_env hfx_want hfx_label hfx_got hfx_skills hfx_stub hfx_edit
  local hfx_old="10.$((RANDOM % 200 + 20)).$((RANDOM % 200 + 20)).$((RANDOM % 200 + 20))"
  local hfx_new="172.$((RANDOM % 16 + 16)).$((RANDOM % 200 + 20)).$((RANDOM % 200 + 20))"
  hfx_git() { git -C "$hfx" -c user.name=t -c user.email=t@t "$@"; }
  hfx_row() {
    hfx_label="$1" hfx_want="$2" hfx_env="$3"
    rm -rf "$hfx"
    mkdir -p "$hfx/cfg"
    git -C "$hfx" init -q
    printf 'host %s\n' "$hfx_old" >"$hfx/cfg/ip.txt"
    hfx_git add cfg && hfx_git commit -q -m 'old gap'
    hfx_base="$(git -C "$hfx" rev-parse HEAD)"
    case "$hfx_label" in
    *'side branch adds'*)
      hfx_git checkout -q -b side
      printf 'host %s\nhost %s\n' "$hfx_old" "$hfx_new" >"$hfx/cfg/ip.txt" && hfx_git commit -q -am 'new value'
      printf 'host %s\n' "$hfx_old" >"$hfx/cfg/ip.txt" && hfx_git commit -q -am 'restore'
      hfx_git checkout -q - && printf 'x\n' >"$hfx/other.txt" && hfx_git add other.txt && hfx_git commit -q -m 'unrelated'
      hfx_git merge -q --no-ff --no-edit side
      ;;
    *'merges a side branch'*)
      hfx_git checkout -q -b side
      printf 'y\n' >"$hfx/side.txt" && hfx_git add side.txt && hfx_git commit -q -m 'side work'
      hfx_git checkout -q - && printf 'x\n' >"$hfx/other.txt" && hfx_git add other.txt && hfx_git commit -q -m 'unrelated'
      hfx_git merge -q --no-ff --no-edit side
      ;;
    *'a binary blob'*)
      printf '\0host %s\n' "$hfx_new" >"$hfx/cfg/ip.txt" && hfx_git commit -q -am 'binary step'
      printf 'host %s\n' "$hfx_old" >"$hfx/cfg/ip.txt" && hfx_git commit -q -am 'restore'
      ;;
    *'a new value'*)
      printf 'host %s\nhost %s\n' "$hfx_old" "$hfx_new" >"$hfx/cfg/ip.txt" && hfx_git commit -q -am 'new value'
      printf 'host %s\n' "$hfx_old" >"$hfx/cfg/ip.txt" && hfx_git commit -q -am 'restore'
      ;;
    *) printf 'x\n' >"$hfx/other.txt" && hfx_git add other.txt && hfx_git commit -q -m 'unrelated' ;;
    esac
    hfx_head="$(git -C "$hfx" rev-parse HEAD)"
    [[ "$hfx_env" != 'local core.bigFileThreshold' ]] || git -C "$hfx" config core.bigFileThreshold 20
    hfx_finding="$(jq -cn --arg w "$hfx_base" '{severity: "medium", evidence: ("history-baseline: " + $w + " private-ipv4 line cfg/ip.txt"),
      cause_key: "whole-project-private-ipv4", file: "cfg/ip.txt"}')"
    # A scanner that answers about a part of the range only is a copy of the real one that edits its commit count.
    hfx_skills="$SKILL_ROOT"
    if [[ "$hfx_env" == 'scanner'* ]]; then
      hfx_skills="$tmp/hist-stub"
      hfx_stub="$hfx_skills/git-history-exposure-audit/scripts/history-scan.sh"
      case "$hfx_env" in
      'scanner counts too few commits') hfx_edit='s/^commits: .*/commits: 1/' ;;
      *) hfx_edit='/^commits: /d' ;;
      esac
      rm -rf "$hfx_skills" && mkdir -p "${hfx_stub%/*}"
      printf '#!/usr/bin/env bash\nrc=0\nout="$(%q "$@")" || rc=$?\nprintf "%%s\\n" "$out" | sed %q\nexit "$rc"\n' \
        "$SKILL_ROOT/git-history-exposure-audit/scripts/history-scan.sh" "$hfx_edit" >"$hfx_stub"
      chmod +x "$hfx_stub"
    fi
    hfx_got="$( (
      [[ "$hfx_env" != 'GIT_CONFIG_PARAMETERS' ]] || export GIT_CONFIG_PARAMETERS="'core.bigfilethreshold=20'"
      cd "$hfx" && WHOLE_PROOF_SKILLS="$hfx_skills" TMP="$tmp" whole_history_evidence "$hfx_base" "$hfx_head" "$hfx_finding" 2>/dev/null
    ) || true)"
    check "the history proof of $hfx_label is $hfx_want" \
      "$([[ "$hfx_want" == accepted && "$hfx_got" =~ ^[a-f0-9]{64}$ || "$hfx_want" == refused && -z "$hfx_got" ]] && echo 0 || echo 1)"
  }
  hfx_row 'a pull request that does not touch the old gap' accepted ''
  hfx_row 'a pull request that does not touch the old gap, under GIT_CONFIG_PARAMETERS' accepted 'GIT_CONFIG_PARAMETERS'
  hfx_row 'a pull request that adds a new value and restores the file' refused ''
  hfx_row 'a pull request that adds a new value and restores the file, under GIT_CONFIG_PARAMETERS' refused 'GIT_CONFIG_PARAMETERS'
  hfx_row 'a pull request that adds a new value and restores the file, under a local core.bigFileThreshold' refused 'local core.bigFileThreshold'
  hfx_row 'a pull request with a binary blob in an intermediate commit' refused ''
  hfx_row 'a pull request whose side branch adds a new value and restores the file, merged with no change to the tree' refused ''
  hfx_row 'a pull request that merges a side branch of other files' accepted ''
  hfx_row 'a pull request that merges a side branch of other files, answered by a scan that counts too few commits' refused 'scanner counts too few commits'
  hfx_row 'a pull request that merges a side branch of other files, answered by a scan that prints no commit count' refused 'scanner prints no commit count'
  rm -rf "$hfx" "$tmp/hist-stub"
  rm -f "$repo/$SURF_REG"
  (cd "$repo" && "$script" init --state "$SURF_REG" --repo acme/shop --pr 7 >/dev/null)
  report "$tmp/n0s.md" 1 "$(finding Moderate 'Raw query' 'app/Http/Orders.php:11' "$SQL" 'synthetic evidence' '' 'pre-existing — untouched by this revision')"
  (cd "$repo" && "$script" record --state "$SURF_REG" --input "$tmp/n0s.md" >/dev/null)
  reg_id="$(jq -r '.findings[0].finding_id' "$repo/$SURF_REG")"
  run_case 'a pre-existing security finding next to the changed range of a file in the diff is marked known' 0 -- known --state "$SURF_REG" --finding "$reg_id" --source "$task" --issue "$known_issue" --covers 'The issue describes it.'
  run_case 'merge rechecks the fully assessed security point on its current head and original owner proof' 0 -- known --state "$SURF_REG" --verify --pr https://github.com/acme/shop/pull/7 --head "$FIXED_KNOWN_HEAD" --require-converged
  check 'one current security known point has independently verified ownership' "$(q '.checked == 1 and .refused == []')"
  write_owner_store '{"matches":[]}'
  run_case 'a removed human owner confirmation invalidates the security point at merge' 4 -- known --state "$SURF_REG" --verify --pr https://github.com/acme/shop/pull/7 --head "$FIXED_KNOWN_HEAD" --require-converged
  write_owner_store "$GH_OWNER"
  rm -f "$repo/$SURF_REG"
  # A trusted source comment can carry an owner before JIRA has a native relation. The checked reach labels are
  # synthetic metadata only: the test proves the ordering contract without describing a production condition.
  write_owner_store "$JIRA_OWNER"
  jq -n -c '{key: "ACME-4", url: "https://acme.atlassian.net/browse/ACME-4", resolution: null, descriptionTrusted: true,
    parent: null, subtasks: [], issueLinks: [], mentionedKeys: ["ACME-2"], mentionedKeysComplete: true, commentsComplete: true, sessionSite: "acme.atlassian.net",
    knownActor: "operator-1", reporterAccountId: "operator-1", assigneeAccountId: "operator-1",
    comments: [{id: "701", authorAccountId: "operator-1", created: "2026-10-01T10:00:00Z", updated: "2026-10-01T10:00:00Z", body: "ACME-2 owns the remediation."}]}' >"$tmp/jira-ACME-4.json"
  jq -c --arg fix 'https://github.com/acme/shop/pull/8' '. + {pullRequests: [{url: $fix}]}' "$tmp/jira-ACME-2.json" >"$tmp/jira-owner.json"
  mv "$tmp/jira-owner.json" "$tmp/jira-ACME-2.json"
  jq -n -c --arg head "$FIXED_KNOWN_HEAD" --arg base "$PR_BASE" '{kind:"pr",number:8,url:"https://github.com/acme/shop/pull/8",state:"OPEN",headRefOid:$head,baseRefOid:$base,baseRefName:"master",mergeCommit:$head,files:[{path:"app/Http/Orders.php"}],repo:{nameWithOwner:"acme/shop"}}' >"$tmp/pr-8.json"
  (cd "$repo" && "$script" init --state "$SURF_REG" --repo acme/shop --pr 7 >/dev/null)
  report "$tmp/referenced-owner.md" 1 "$(finding Moderate 'Synthetic old point' 'app/Http/Orders.php:10' "$SQL" 'synthetic evidence' '' 'pre-existing — untouched by this revision')"
  (cd "$repo" && "$script" record --state "$SURF_REG" --input "$tmp/referenced-owner.md" >/dev/null)
  reg_id="$(jq -r '.findings[0].finding_id' "$repo/$SURF_REG")"
  run_case 'a pre-existing rewritten entry with an open verified owner fix is known elsewhere' 0 -- known --state "$SURF_REG" --finding "$reg_id" --source ACME-4 --issue https://acme.atlassian.net/browse/ACME-2 --referenced-owner --owner-comment 701 --fix-pr https://github.com/acme/shop/pull/8 --fix-path app/Http/Orders.php --base-entry entry-a --head-entry entry-a --base-impact delete --head-impact delete --covers 'Tracked by the owner.'
  run_case 'publication verifies a pending owner fix and exposes its neutral metadata' 0 -- known --state "$SURF_REG" --verify --pr https://github.com/acme/shop/pull/7 --head "$FIXED_KNOWN_HEAD"
  check 'the pending owner fix is reported without making it a finding' "$(q '.verified_known_fixes == [{issue:"https://acme.atlassian.net/browse/ACME-2",security:true,fix:"https://github.com/acme/shop/pull/8",merge_pending:true,missing_native_link:true}]')"
  run_case 'an open owner fix blocks merge ordering' 4 -- known --state "$SURF_REG" --verify --pr https://github.com/acme/shop/pull/7 --head "$FIXED_KNOWN_HEAD" --require-converged
  run_case 'the known point is reopened before comparing a wider rewritten entry' 0 -- known --state "$SURF_REG" --finding "$reg_id" --reopen
  run_case 'a reach expansion cannot be transferred to the owner fix' 4 -- known --state "$SURF_REG" --finding "$reg_id" --source ACME-4 --issue https://acme.atlassian.net/browse/ACME-2 --referenced-owner --owner-comment 701 --fix-pr https://github.com/acme/shop/pull/8 --fix-path app/Http/Orders.php --base-entry entry-a --head-entry entry-a --base-impact delete --head-impact delete,export --covers 'Tracked by the owner.'
  run_case 'the unchanged reach can be marked again for independent fix-state checks' 0 -- known --state "$SURF_REG" --finding "$reg_id" --source ACME-4 --issue https://acme.atlassian.net/browse/ACME-2 --referenced-owner --owner-comment 701 --fix-pr https://github.com/acme/shop/pull/8 --fix-path app/Http/Orders.php --base-entry entry-a --head-entry entry-a --base-impact delete --head-impact delete --covers 'Tracked by the owner.'
  cp "$tmp/jira-ACME-2.json" "$tmp/owner-content-before.json"
  jq -c '.descriptionAssignmentText = "Changed owner scope."' "$tmp/owner-content-before.json" >"$tmp/jira-ACME-2.json"
  run_case 'a changed owner-task description reopens the tracked proof' 4 -- known --state "$SURF_REG" --verify --pr https://github.com/acme/shop/pull/7 --head "$FIXED_KNOWN_HEAD"
  mv "$tmp/owner-content-before.json" "$tmp/jira-ACME-2.json"
  jq -c '.state = "CLOSED"' "$tmp/pr-8.json" >"$tmp/closed-fix.json" && mv "$tmp/closed-fix.json" "$tmp/pr-8.json"
  run_case 'a closed owner fix reopens the known point' 4 -- known --state "$SURF_REG" --verify --pr https://github.com/acme/shop/pull/7 --head "$FIXED_KNOWN_HEAD"
  jq -c --arg head "$FIXED_KNOWN_HEAD" '.state = "MERGED" | .mergedAt = "2026-10-02T10:00:00Z" | .mergeCommit = $head' "$tmp/pr-8.json" >"$tmp/merged-fix.json" && mv "$tmp/merged-fix.json" "$tmp/pr-8.json"
  jq -c '.issueLinks = [{linkedKey:"ACME-2"}]' "$tmp/jira-ACME-4.json" >"$tmp/linked-source.json" && mv "$tmp/linked-source.json" "$tmp/jira-ACME-4.json"
  cp "$tmp/jira-ACME-2.json" "$tmp/jira-owner-open.json"
  jq -c '.resolution = "Done" | .statusCategory = "done"' "$tmp/jira-owner-open.json" >"$tmp/jira-ACME-2.json"
  run_case 'a merged but unreachable owner fix still blocks merge' 4 -- known --state "$SURF_REG" --verify --pr https://github.com/acme/shop/pull/7 --head "$FIXED_KNOWN_HEAD" --require-converged
  jq -c --arg base "$PR_BASE" '.mergeCommit = $base' "$tmp/pr-8.json" >"$tmp/reachable-fix.json" && mv "$tmp/reachable-fix.json" "$tmp/pr-8.json"
  run_case 'a merged reachable owner fix permits merge after the owner closes' 0 -- known --state "$SURF_REG" --verify --pr https://github.com/acme/shop/pull/7 --head "$FIXED_KNOWN_HEAD" --require-converged
  local advanced_base
  advanced_base="$(git -C "$repo" -c user.name=t -c user.email=t@t commit-tree "$PR_BASE^{tree}" -p "$PR_BASE" -m 'merge owner fix')"
  cp "$tmp/pr.json" "$tmp/pr-before-owner-merge.json"
  jq -c --arg base "$advanced_base" '.baseRefOid = $base' "$tmp/pr-before-owner-merge.json" >"$tmp/pr.json"
  jq -c --arg base "$advanced_base" '.mergeCommit = $base' "$tmp/pr-8.json" >"$tmp/advanced-fix.json"
  mv "$tmp/advanced-fix.json" "$tmp/pr-8.json"
  run_case 'a pending proof cannot be reused after the target base advances' 4 -- known --state "$SURF_REG" --verify --pr https://github.com/acme/shop/pull/7 --head "$FIXED_KNOWN_HEAD"
  rm -f "$repo/$SURF_REG"
  (cd "$repo" && "$script" init --state "$SURF_REG" --repo acme/shop --pr 7 >/dev/null)
  report "$tmp/referenced-owner-merged.md" 1 "$(finding Moderate 'Synthetic old point' 'app/Http/Orders.php:10' "$SQL" 'synthetic evidence' '' 'pre-existing — untouched by this revision')"
  (cd "$repo" && "$script" record --state "$SURF_REG" --input "$tmp/referenced-owner-merged.md" >/dev/null)
  reg_id="$(jq -r '.findings[0].finding_id' "$repo/$SURF_REG")"
  run_case 'fresh inspection accepts an already merged reachable owner fix' 0 -- known --state "$SURF_REG" --finding "$reg_id" --source ACME-4 --issue https://acme.atlassian.net/browse/ACME-2 --referenced-owner --owner-comment 701 --fix-pr https://github.com/acme/shop/pull/8 --fix-path app/Http/Orders.php --base-entry entry-a --head-entry entry-a --base-impact delete --head-impact delete --covers 'Tracked by the owner.'
  run_case 'publication revalidates the fresh proof after the target base advances' 0 -- known --state "$SURF_REG" --verify --pr https://github.com/acme/shop/pull/7 --head "$FIXED_KNOWN_HEAD"
  check 'publication uses the live merged state and restored native relation' "$(q '.verified_known_fixes | length == 1 and .[0].merge_pending == false and .[0].missing_native_link == false')"
  mv "$tmp/pr-before-owner-merge.json" "$tmp/pr.json"
  mv "$tmp/jira-owner-open.json" "$tmp/jira-ACME-2.json"
  rm -f "$repo/$SURF_REG"
  write_owner_store "$GH_OWNER"
}

# The known points: the links of a task, the pull requests that close the issue, and the cap round.
# shellcheck disable=SC2016
self_test_known_marking() {
  known_fixtures
  local kw
  run_case 'the owner argument of the removed security exception is a usage error' 1 -- known --state "$S" --finding "$sql_id" --source "$task" --issue "$known_issue" --covers 'x' --owner maintainer
  run_case 'a finding the linked issue reports is marked known' 0 -- known --state "$S" --finding "$struct_id" --source "$task" --issue "$known_issue" --covers 'The issue describes the copied step.'
  check 'a known point is not blocking and is counted on its own' "$(q '.counts.known == 1 and .counts.remaining_blocking == 1 and (.blocking | length) == 1 and .blocking[0].file == "app/Http/Orders.php"')"
  check 'the state keeps the task, the issue, the sentence, and an orchestrator transition' "$(jq -e --arg id "$struct_id" '(.findings[] | select(.finding_id == $id) | .status) == "known"
      and (.known_points | map({finding_id, source, url, covers})) == [{finding_id: $id, source: "https://github.com/acme/shop/issues/10", url: "https://github.com/acme/shop/issues/12",
        covers: "The issue describes the copied step."}]
      and (.known_points[0].marked | del(.category,.cause_key)) == {severity: "medium", security: false, file: "src/Foo/Bar.php", line: 10, description: "Copied step",
        impact: "Copied step impact.", evidence: "rule-violation — the step is copied", provenance: "regression"}
      and any(.transitions[]; .finding_id == $id and .to == "known" and .actor == "orchestrator")' "$repo/$S" >/dev/null && echo 0 || echo 1)"
  run_case 'the state with a known point is valid' 0 -- evaluate --state "$S"
  run_case 'a known point is not marked twice' 4 -- known --state "$S" --finding "$struct_id" --source "$task" --issue "$known_issue" --covers 'again'
  cp "$repo/$S" "$tmp/known-good"
  # A non-security known point cannot take ownership metadata.
  jq -c '.known_points[0].owner = "maintainer"' "$tmp/known-good" >"$repo/$S"
  run_case 'a known point with the owner key of an earlier version makes the state invalid' 3 -- evaluate --state "$S"
  jq -c '.known_points[0].url = "http://insecure.example"' "$tmp/known-good" >"$repo/$S"
  run_case 'a known point with an insecure URL makes the state invalid' 3 -- evaluate --state "$S"
  cp "$tmp/known-good" "$repo/$S"
  run_case 'the known point is reopened for the refusal table' 0 -- known --state "$S" --finding "$struct_id" --reopen
  # Each refused link leaves the open finding as it is.
  local case_args label src iss
  for case_args in \
    "an untrusted author|$task|https://github.com/acme/shop/issues/13" \
    "a closed issue|$task|https://github.com/acme/shop/issues/14" \
    "an issue the task does not link|$task|https://github.com/acme/shop/issues/15" \
    "an issue that cannot be loaded|$task|https://github.com/acme/shop/issues/99" \
    "a task that cannot be loaded|https://github.com/acme/shop/issues/98|$known_issue" \
    "a JIRA link of a GitHub task|$task|https://acme.atlassian.net/browse/ACME-2" \
    "an issue of another repository|$task|https://github.com/evil/x/issues/1" \
    "an issue of another repository with the number of a linked issue|$task|https://github.com/evil/x/issues/12" \
    "an issue of a repository whose name starts with the task's|$task|https://github.com/acme/shopx/issues/1" \
    "a task of another repository than the pull request|https://github.com/evil/x/issues/5|https://github.com/evil/x/issues/1" \
    "a linked issue of another JIRA project|ACME-1|https://acme.atlassian.net/browse/OTHER-5" \
    "a parent of another JIRA project|ACME-1|https://acme.atlassian.net/browse/OTHER-7" \
    "an issue of another JIRA site|ACME-1|https://example.atlassian.net/browse/ACME-2" \
    "a JIRA issue whose reporter is not the operator|ACME-1|https://acme.atlassian.net/browse/ACME-3" \
    "a JIRA issue the task does not link|ACME-1|https://acme.atlassian.net/browse/ACME-9"; do
    IFS='|' read -r label src iss <<<"$case_args"
    run_case "a known point is refused for $label" 4 -- known --state "$S" --finding "$struct_id" --source "$src" --issue "$iss" --covers 'x'
    # A row that got through reopens, so the next row starts from the same open finding.
    (cd "$repo" && known_action known --state "$S" --finding "$struct_id" --reopen >/dev/null 2>&1) || true
  done
  check 'the refused finding stays open' "$(jq -e --arg id "$struct_id" '(.findings[] | select(.finding_id == $id) | .status) == "confirmed"' "$repo/$S" >/dev/null && echo 0 || echo 1)"
  # An issue that the pull request closes makes no known point: the merge closes it. The pull request is read from the
  # state, through the loader, and a pull request that cannot be read, or that does not close the task, is a refusal.
  check_marking_refusal() {
    local label="$1"
    cp "$repo/$S" "$tmp/pr-before"
    run_case "a known point is refused for $label" 4 -- known --state "$S" --finding "$struct_id" --source "$task" --issue "$known_issue" --covers 'x'
    check "the state is unchanged for $label" "$(cmp -s "$repo/$S" "$tmp/pr-before" && echo 0 || echo 1)"
    (cd "$repo" && known_action known --state "$S" --finding "$struct_id" --reopen >/dev/null 2>&1) || true
  }
  pr_closes "$closes_task" "$task" "$known_issue"
  check_marking_refusal 'a linked issue in the closing issues of the pull request'
  pr_closes '[{"oid":"c3","messageHeadline":"fix(orders): the total, fixes #12","messageBody":""}]' "$task"
  check_marking_refusal 'a linked issue that a commit headline closes'
  pr_closes '[{"oid":"c4","messageHeadline":"fix: z","messageBody":"Some text.\n\nResolved: acme/shop#12"}]' "$task"
  check_marking_refusal 'a linked issue that a commit body resolves by its repository and number'
  pr_closes '[{"oid":"c5","messageHeadline":"fix: z","messageBody":"CLOSES https://github.com/acme/shop/issues/12"}]' "$task"
  check_marking_refusal 'a linked issue that a commit body closes by its URL'
  pr_closes '[{"oid":"c6","messageHeadline":"fix: z","messageBody":"Closes #10, #12"}]' "$task"
  check_marking_refusal 'a linked issue that a commit closes second in a list'
  pr_closes '[{"oid":"c7","messageHeadline":"fix: z"}]' "$task"
  check_marking_refusal 'a commit without its message body'
  pr_closes "$closes_task" 'https://github.com/acme/shop/issues/15'
  check_marking_refusal 'a pull request that does not close the task'
  rm -f "$tmp/pr.json"
  check_marking_refusal 'a pull request that cannot be loaded'
  # A closing keyword for another number, a word that only ends in a keyword, and a reference without a keyword close
  # nothing, so the link is a known point.
  pr_closes '[{"oid":"c8","messageHeadline":"fix: the total (#10)","messageBody":"Closes #123.\n\nPrefix #12.\n\nSee #12."}]' "$task"
  run_case 'a known point is marked when no commit closes the linked issue' 0 -- known --state "$S" --finding "$struct_id" --source "$task" --issue "$known_issue" --covers 'x'
  (cd "$repo" && known_action known --state "$S" --finding "$struct_id" --reopen >/dev/null 2>&1) || true

  # The loader lists at most 100 commits and does not page: a full page may lack the commits after it.
  pr_page 100 "$task"
  cp "$repo/$S" "$tmp/row-before"
  run_case 'a known point is refused for a commit list of 100 entries' 4 -- known --state "$S" --finding "$struct_id" --source "$task" --issue "$known_issue" --covers 'x'
  check 'the state is unchanged for a commit list of 100 entries' "$(cmp -s "$repo/$S" "$tmp/row-before" && echo 0 || echo 1)"
  pr_page 99 "$task"
  run_case 'a known point is marked for a commit list of 99 entries' 0 -- known --state "$S" --finding "$struct_id" --source "$task" --issue "$known_issue" --covers 'x'
  (cd "$repo" && known_action known --state "$S" --finding "$struct_id" --reopen >/dev/null 2>&1) || true
  # A payload without a branch name is not the pull request of the state.
  pr_closes "$closes_task" "$task"
  jq -c 'del(.headRefName)' "$tmp/pr.json" >"$tmp/pr-cut" && mv "$tmp/pr-cut" "$tmp/pr.json"
  run_case 'a known point is refused for a pull request without its branch name' 4 -- known --state "$S" --finding "$struct_id" --source "$task" --issue "$known_issue" --covers 'x'
  # A payload without a title or a body is not the pull request of the state.
  for kw in title body; do
    pr_closes "$closes_task" "$task"
    jq -c --arg k "$kw" 'del(.[$k])' "$tmp/pr.json" >"$tmp/pr-cut" && mv "$tmp/pr-cut" "$tmp/pr.json"
    run_case "a known point is refused for a pull request without its $kw" 4 -- known --state "$S" --finding "$struct_id" --source "$task" --issue "$known_issue" --covers 'x'
  done
  pr_closes "$closes_task" "$task"
  run_case 'an unknown finding is refused' 4 -- known --state "$S" --finding r-0000000000000000 --source "$task" --issue "$known_issue" --covers 'x'
  run_case 'an issue that is not an https URL is a usage error' 1 -- known --state "$S" --finding "$struct_id" --source "$task" --issue 'http://x' --covers 'x'
  run_case 'an empty sentence is a usage error' 1 -- known --state "$S" --finding "$struct_id" --source "$task" --issue "$known_issue" --covers ''
  run_case 'a task that is neither a GitHub issue nor a JIRA key is a usage error' 1 -- known --state "$S" --finding "$struct_id" --source 'https://example.com/x' --issue "$known_issue" --covers 'x'
  run_case 'a JIRA known point is marked from a linked issue of the operator' 0 -- known --state "$S" --finding "$struct_id" --source ACME-1 --issue https://acme.atlassian.net/browse/ACME-2 --covers 'ACME-2 describes the copied step.'
  run_case 'reopen with a link argument is a usage error' 1 -- known --state "$S" --finding "$struct_id" --reopen --covers 'x'
  run_case 'the JIRA known point is reopened' 0 -- known --state "$S" --finding "$struct_id" --reopen
  run_case 'the finding is marked known again' 0 -- known --state "$S" --finding "$struct_id" --source "$task" --issue "$known_issue" --covers 'The issue describes the copied step.'
  check 'the open security finding still blocks the loop' "$(q '.verdict == "continue" and .counts.known == 1 and .counts.remaining_blocking == 1 and .blocking[0].security == true')"
  report "$tmp/n2.md" 2 "$F_STRUCT" "$F_SQL"
  run_case 'the reviewer reports the known point and the security finding again' 0 -- record --state "$S" --input "$tmp/n2.md" --changed-files "$tmp/changed-both"
  check 'a known point the reviewer reports again stays known and keeps its entry' "$(jq -e --arg a "$struct_id" '([.findings[] | select(.finding_id == $a) | .status] == ["known"])
      and [.known_points[].finding_id] == [$a]' "$repo/$S" >/dev/null && echo 0 || echo 1)"
  check 'the re-reported known point is no blocker, and the security finding still blocks' "$(q '.verdict == "continue" and .counts.known == 1 and .counts.remaining_blocking == 1 and .blocking[0].security == true')"
  run_case 'a known point that the comparison no longer matches is reopened' 0 -- known --state "$S" --finding "$struct_id" --reopen
  check 'the reopened point blocks again and leaves the known points' "$(jq -e --arg id "$struct_id" '(.findings[] | select(.finding_id == $id) | .status) == "confirmed"
      and ([.known_points[].finding_id] | index([$id]) == null)
      and any(.transitions[]; .finding_id == $id and .from == "known" and .actor == "orchestrator")' "$repo/$S" >/dev/null && echo 0 || echo 1)"
  run_case 'a finding that is not a known point is not reopened' 4 -- known --state "$S" --finding "$struct_id" --reopen

  # The cap round: a Moderate known point that every round reports again never escalates the loop.
  rm -f "$repo/$S"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
  local round known_id F_KNOWN_TOTAL
  F_KNOWN_TOTAL="$(finding Moderate 'Wrong total' 'src/Foo/Total.php:5' "$STRUCT" 'logic-trace — the total skips the discount')"
  report "$tmp/k1.md" 1 "$F_KNOWN_TOTAL"
  (cd "$repo" && "$script" record --state "$S" --input "$tmp/k1.md" >/dev/null)
  known_id="$(jq -r '.findings[0].finding_id' "$repo/$S")"
  run_case 'a Moderate finding is marked known in round 1' 0 -- known --state "$S" --finding "$known_id" --source "$task" --issue "$known_issue" --covers 'The issue describes the wrong total.'
  for round in 2 3; do
    report "$tmp/k$round.md" "$round" "$F_KNOWN_TOTAL"
    run_case "round $round reports the known Moderate again" 0 -- record --state "$S" --input "$tmp/k$round.md" --changed-files "$tmp/changed-both"
  done
  check 'at the cap round the known Moderate does not escalate and the loop converges' "$(q '.iteration == 3 and .verdict == "converged" and .status == "converged" and .escalation_reason == null and .counts.known == 1')"

  # The merge-time check: `known --verify` runs the checks of `known` on every known point again and writes nothing.
  pr_closes "$closes_task" "$task"
  cp "$repo/$S" "$tmp/verify-before"
  run_case 'verify passes when every known point still holds' 0 -- known --state "$S" --verify --pr "$pr7"
  check 'verify reports the one point it checked, its link, and refuses none' "$(q '.checked == 1 and .urls == ["https://github.com/acme/shop/issues/12"] and .refused == []')"
  check 'verify leaves the state unchanged' "$(cmp -s "$repo/$S" "$tmp/verify-before" && echo 0 || echo 1)"
  PR_TITLE='fix(orders): the total, fixes #12' pr_closes "$closes_task" "$task"
  run_case 'verify refuses a pull request whose title now closes the linked issue' 4 -- known --state "$S" --verify --pr "$pr7"
  check 'verify names the point, its link, and the reason' "$(q --arg id "$known_id" '.checked == 1 and .refused[0].finding_id == $id and .refused[0].url == "https://github.com/acme/shop/issues/12" and (.refused[0].reason | test("title"))')"
  check 'a refused verify leaves the state unchanged' "$(cmp -s "$repo/$S" "$tmp/verify-before" && echo 0 || echo 1)"
  PR_BODY=$'Closes the total,\n#12' pr_closes "$closes_task" "$task"
  run_case 'verify refuses a pull request whose body now closes the linked issue on the next line' 4 -- known --state "$S" --verify --pr "$pr7"
  pr_closes "$closes_task" "$task"
  mv "$tmp/gh-issue-acme-shop-12.json" "$tmp/gh-issue-12.hold"
  run_case 'verify refuses a linked issue that cannot be loaded' 4 -- known --state "$S" --verify --pr "$pr7"
  check 'a loader that fails is a refusal with its reason' "$(q '.refused[0].reason | test("cannot be loaded")')"
  mv "$tmp/gh-issue-12.hold" "$tmp/gh-issue-acme-shop-12.json"
  mv "$tmp/pr.json" "$tmp/pr.hold"
  run_case 'verify refuses a pull request that cannot be loaded' 4 -- known --state "$S" --verify --pr "$pr7"
  mv "$tmp/pr.hold" "$tmp/pr.json"
  run_case 'verify passes again once the checks hold' 0 -- known --state "$S" --verify --pr "$pr7"
  run_case 'verify with --finding is a usage error' 1 -- known --state "$S" --verify --pr "$pr7" --finding "$known_id"
  run_case 'verify with --reopen is a usage error' 1 -- known --state "$S" --verify --pr "$pr7" --reopen
  run_case 'verify of a missing state exits 3' 3 -- known --state "$S.missing" --verify --pr "$pr7"
  # The state must be the one the loop wrote for the pull request being merged, never a file the branch supplies.
  run_case 'verify without --pr is a usage error' 1 -- known --state "$S" --verify
  run_case 'verify with a --pr that is not a pull request URL is a usage error' 1 -- known --state "$S" --verify --pr 'https://github.com/acme/shop/issues/7'
  run_case 'verify refuses a state of another pull request than the one being merged' 3 -- known --state "$S" --verify --pr https://github.com/acme/shop/pull/8
  run_case 'verify refuses a state of another repository than the one being merged' 3 -- known --state "$S" --verify --pr https://github.com/acme/other/pull/7
  jq -c '.pr = 8 | .findings |= map(.pr = 8)' "$repo/$S" >"$repo/.claude/run/verify-other.json"
  run_case 'verify refuses the state of another pull request that closes only the task' 3 -- known --state .claude/run/verify-other.json --verify --pr "$pr7"
  ln -s "$repo/$S" "$repo/.claude/run/verify-link.json"
  run_case 'verify refuses a state that is a symbolic link' 3 -- known --state .claude/run/verify-link.json --verify --pr "$pr7"
  cp "$repo/$S" "$repo/.claude/run/verify-tracked.json"
  git -C "$repo" add -f .claude/run/verify-tracked.json
  run_case 'verify refuses a state that git tracks' 3 -- known --state .claude/run/verify-tracked.json --verify --pr "$pr7"
  git -C "$repo" rm -q --cached -f .claude/run/verify-tracked.json
  cp "$repo/$S" "$tmp/outside-state.json"
  run_case 'verify refuses a state outside the run directory' 3 -- known --state "$tmp/outside-state.json" --verify --pr "$pr7"
  jq -c 'del(.known_points)' "$repo/$S" >"$repo/.claude/run/verify-bare.json"
  run_case 'verify refuses a known finding with no known point' 3 -- known --state .claude/run/verify-bare.json --verify --pr "$pr7"
  run_case 'evaluate refuses a known finding with no known point' 3 -- evaluate --state .claude/run/verify-bare.json
  rm -f "$repo/.claude/run/verify-other.json" "$repo/.claude/run/verify-link.json" "$repo/.claude/run/verify-tracked.json" "$repo/.claude/run/verify-bare.json"
  run_case 'verify of the state of the pull request passes after the refusals' 0 -- known --state "$S" --verify --pr "$pr7"
  rm -f "$repo/$S"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
  run_case 'verify of a state with no known point passes' 0 -- known --state "$S" --verify --pr "$pr7" --pr "$pr7"
  check 'verify of a state with no known point checks none' "$(q '.checked == 0 and .urls == [] and .refused == []')"

  local crit_id crit2_id mod2_id
  # A finding that a round first reports at the cap round is compared too, before the cap verdict takes effect.
  # cap_state <round-3 finding>... — rounds 1 and 2 report the Moderate F_STRUCT, round 3 reports only these.
  cap_state() {
    rm -f "$repo/$S"
    (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
    report "$tmp/c1.md" 1 "$F_STRUCT"
    (cd "$repo" && "$script" record --state "$S" --input "$tmp/c1.md" >/dev/null)
    report "$tmp/c2.md" 2 "$F_STRUCT"
    (cd "$repo" && "$script" record --state "$S" --input "$tmp/c2.md" --changed-files "$tmp/changed-both" >/dev/null)
    report "$tmp/c3.md" 3 "$@"
    run_case 'the cap round records its first report of a finding' 0 -- record --state "$S" --input "$tmp/c3.md" --changed-files "$tmp/changed-both"
  }
  cap_state "$F_CRIT"
  check 'a non-security Critical first reported at the cap round opens a fix round' "$(q '.verdict == "fix-round" and .status == "open" and .escalation_reason == null')"
  crit_id="$(jq -r '.blocking[0].finding_id' "$tmp/out")"
  run_case 'a verified linked issue cannot make a current Critical known' 4 -- known --state "$S" --finding "$crit_id" --source "$task" --issue "$known_issue" --covers 'The issue describes the wrong total.'
  check 'the Critical remains the sole blocker at the cap' "$(jq -e '.rounds[-1].verdict == "fix-round" and .rounds[-1].remaining_blocking == 1 and (.known_points // []) == []' "$repo/$S" >/dev/null && echo 0 || echo 1)"
  cap_state "$F_KNOWN_TOTAL" "$F_CRIT2"
  known_id="$(jq -r '.blocking[]|select(.severity=="medium")|.finding_id' "$tmp/out")"
  crit2_id="$(jq -r '.blocking[]|select(.severity=="critical")|.finding_id' "$tmp/out")"
  run_case 'an independently tracked Moderate at the cap can be marked known' 0 -- known --state "$S" --finding "$known_id" --source "$task" --issue "$known_issue" --covers 'The issue describes the wrong total.'
  check 'the Critical keeps the loop in the fix round' "$(q --arg id "$crit2_id" '.verdict == "fix-round" and .status == "open" and .counts.known == 1 and [.blocking[].finding_id] == [$id]')"
  run_case 'a known point of a loop in a fix round is reopened when the comparison no longer matches' 0 -- known --state "$S" --finding "$known_id" --reopen
  check 'the reopened Moderate requires triage and the Critical still blocks' "$(q '.verdict == "deferral-required" and .counts.known == 0 and (.blocking | length) == 2')"
  cap_state "$F_STRUCT" "$F_MOD2"
  check 'two Moderates at the cap round need the triage' "$(q '.verdict == "deferral-required"')"
  mod2_id="$(jq -r --arg id "$struct_id" '[.blocking[] | select(.finding_id != $id)][0].finding_id' "$tmp/out")"
  run_case 'a Moderate at the cap round is marked known before the triage' 0 -- known --state "$S" --finding "$struct_id" --source "$task" --issue "$known_issue" --covers 'The issue describes the copied step.'
  check 'the triage then sees only the Moderate the issue does not report' "$(q --arg id "$mod2_id" '.verdict == "deferral-required" and [.deferrable[].finding_id] == [$id]')"
  run_case 'the final evaluation leaves the Moderate to the next fix round' 0 -- evaluate --state "$S" --final
  check 'the final evaluation opens the fix round and escalates nothing' "$(q '.verdict == "fix-round" and .status == "open" and .escalation_reason == null')"
  run_case 'a loop in a fix round still takes a known point' 0 -- known --state "$S" --finding "$mod2_id" --source "$task" --issue "$known_issue" --covers 'The issue describes the long method.'
  check 'with every Moderate known the loop converges' "$(q '.verdict == "converged" and .status == "converged" and .counts.known == 2')"
}

# The known points: the closing keywords of a pull request, first half of the table.
# shellcheck disable=SC2016
self_test_known_rows_1() {
  known_fixtures
  known_rows_seed
  # The pull request title reaches the merge commit and the squash commit, and the body the squash commit.
  known_row refuse 'a pull request title that closes the linked issue' 'fix(orders): the total, fixes #12' 'fix: z' '' ''
  known_row refuse 'a pull request title that closes it by gh-N' 'Fix the export, closes GH-12' 'fix: z' '' ''
  known_row refuse 'a pull request body that closes the linked issue' 'feat: x' 'fix: z' '' 'Adds x. Resolves #12.'
  known_row refuse 'a pull request body that closes it by its URL' 'feat: x' 'fix: z' '' 'Fixes: https://github.com/acme/shop/issues/12'
  # The reference forms of a closing keyword.
  known_row refuse 'a commit body that closes it by gh-N' 'feat: x' 'fix: z' 'Closes gh-12' ''
  known_row refuse 'a commit headline that closes it by GH-N' 'feat: x' 'fix: y, fixes GH-12' '' ''
  known_row refuse 'a commit that closes it by gh-N in a list' 'feat: x' 'fix: z' 'Closes #10, gh-12' ''
  known_row refuse 'a commit that closes it by an http URL' 'feat: x' 'fix: z' 'Fixes: http://github.com/acme/shop/issues/12' ''
  known_row refuse 'a commit that closes it by a www URL' 'feat: x' 'fix: z' 'Fixes https://www.github.com/acme/shop/issues/12' ''
  known_row refuse 'a commit that closes it by its number with leading zeros' 'feat: x' 'fix: z' 'Closes #012' ''
  known_row refuse 'a commit that closes it by an upper-case repository' 'feat: x' 'fix: z' 'Closes ACME/Shop#12' ''
  # Several issues in one sentence, and a second keyword.
  known_row refuse 'a commit that closes it third in a list with and' 'feat: x' 'fix: z' 'Closes #10, #11 and #12' ''
  known_row refuse 'a commit that closes it after a comma and and' 'feat: x' 'fix: z' 'Fixes #10, and #12' ''
  known_row refuse 'a commit that closes it after an ampersand' 'feat: x' 'fix: z' 'Resolves #10 & #12' ''
  known_row refuse 'a commit that closes it with a second keyword' 'feat: x' 'fix: z' 'Closes #10, closes #12' ''
  known_row refuse 'a commit that closes it on the next line' 'feat: x' 'fix: z' $'Closes\n#12' ''
  local kw kwu
  for kw in close closes closed fix fixes fixed resolve resolves resolved; do
    kwu="$(printf '%s' "$kw" | LC_ALL=C tr '[:lower:]' '[:upper:]')"
    known_row refuse "the keyword $kw" 'feat: x' 'fix: z' "$kw #12" ''
    known_row refuse "the keyword $kwu with a colon" 'feat: x' 'fix: z' "$kwu: #12" ''
    known_row refuse "the keyword $kw in the title of the pull request" "feat: x, $kw #12" 'fix: z' '' ''
  done
}

# The known points: the closing keywords of a pull request, second half of the table.
# shellcheck disable=SC2016
self_test_known_rows_2() {
  known_fixtures
  known_rows_seed
  # The loader cuts a commit headline of 74 or more characters at 69 characters plus an ellipsis and starts the body
  # with an ellipsis and the rest. The closing keyword can stand across the cut, inside a word or between the words.
  local ell=$'\xe2\x80\xa6'
  known_row refuse 'a commit whose closing keyword stands across the headline cut inside the word' 'feat: x' "feat(orders): export every order of the shop into one archive file fi$ell" "${ell}xes #12 for the big shops" ''
  known_row refuse 'a commit whose closing keyword stands across the headline cut before its reference' 'feat: x' "feat(orders): export every order of the shop into one archive file fixes $ell" "$ell#12 for the big shops" ''
  known_row refuse 'a commit whose closing keyword ends the cut headline and whose reference starts the body' 'feat: x' "feat(orders): export every order of the shop into one archive file fixes$ell" "$ell #12" ''
  known_row accept 'a cut headline that closes another number' 'feat: x' "feat(orders): export every order of the shop into one archive file fi$ell" "${ell}xes #13 for the big shops" ''
  known_row accept 'a headline that ends in an ellipsis with no keyword' 'feat: x' "feat(orders): export every order of the shop into one archive file$ell" "${ell}for #12 and the big shops" ''
  # A reference of the linked issue on the same line as a closing keyword, or on the next line, closes it whatever
  # stands between the two: markup, brackets, a semicolon, the word issue, or text.
  known_row refuse 'a Markdown link after the keyword' 'feat: x' 'fix: z' 'Fixes [#12](https://github.com/acme/shop/issues/12)' ''
  known_row refuse 'a bold keyword' 'feat: x' 'fix: z' '**Fixes** #12' ''
  known_row refuse 'a bold reference' 'feat: x' 'fix: z' 'Fixes **#12**' ''
  known_row refuse 'an italic keyword' 'feat: x' 'fix: z' '_Fixes_ #12' ''
  known_row refuse 'a reference in brackets' 'feat: x' 'fix: z' 'Fixes (#12)' ''
  known_row refuse 'a reference after a semicolon' 'feat: x' 'fix: z' 'Closes #10; #12' ''
  known_row refuse 'the word issue between keyword and reference' 'feat: x' 'fix: z' 'Closes issue #12' ''
  known_row refuse 'a URL in angle brackets' 'feat: x' 'fix: z' 'Fixes <https://github.com/acme/shop/issues/12>' ''
  known_row refuse 'a reference in brackets in the title' 'Closes (#12)' 'fix: z' '' ''
  known_row refuse 'a bold keyword in the pull request body' 'feat: x' 'fix: z' '' '**Closes** #12'
  known_row refuse 'a Markdown link in the pull request body' 'feat: x' 'fix: z' '' 'Fixes [#12](https://github.com/acme/shop/issues/12)'
  known_row refuse 'a keyword and a reference with text between them' 'feat: x' 'fix: z' 'Resolves the shipping total in the export, see #12' ''
  known_row refuse 'a reference on the line after the keyword' 'feat: x' 'fix: z' $'Fixes:\n\n#12' ''
  known_row refuse 'a reference on the line after a keyword in a list' 'feat: x' 'fix: z' $'- Closes\n- #12' ''
  # Every closing keyword of a line reaches its reference, the first one and each later one, across a blank line too.
  known_row refuse 'a second keyword on the line, a blank line, and the reference in a commit body' 'feat: x' 'fix: z' $'Fixes the export; closes\n\n#12' ''
  known_row refuse 'a second keyword on the line, a blank line, and the reference in the pull request body' 'feat: x' 'fix: z' '' $'Fixes the export, closes\n\n#12'
  known_row refuse 'a second keyword and the reference apart by two U+2028 separators' 'feat: x' 'fix: z' $'Fixes the export; closes\xe2\x80\xa8\xe2\x80\xa8#12' ''
  known_row refuse 'a second keyword at the end of a commit headline and the reference in its body' 'feat: x' 'fix(export): the total; closes' '#12' ''
  known_row refuse 'a second keyword that holds the reference against its own line start' 'feat: x' 'fix: z' 'Closes the total, then fixes#12' ''
  known_row refuse 'a pull request URL of the number of the linked issue' 'feat: x' 'fix: z' 'Fixes https://github.com/acme/shop/pull/12' ''
  known_row accept 'a second keyword and a blank line before text with no reference' 'feat: x' 'fix: z' $'Fixes the export; closes\n\nSee the thread.' ''
  known_row accept 'a pull request URL of another number' 'feat: x' 'fix: z' 'Fixes https://github.com/acme/shop/pull/13' ''
  # The default merge commit message names the branch.
  known_row refuse 'a branch named after a keyword and the number' 'feat: x' 'fix: z' '' '' 'acme/fixes#12'
  known_row refuse 'a branch with a keyword and the number with leading zeros' 'feat: x' 'fix: z' '' '' 'fix/gh-0012-export'
  known_row accept 'a branch with a keyword and another number' 'feat: x' 'fix: z' '' '' 'acme/fixes#13'
  known_row accept 'a branch with the number and no keyword' 'feat: x' 'fix: z' '' '' 'feat/gh-12-export'
  known_row accept 'a branch whose word only contains a keyword' 'feat: x' 'fix: z' '' '' 'bugfix/prefix-12-fixture'
  known_row accept 'a keyword and the number on lines apart' 'feat: x' 'fix: z' $'Fixes the export total.\n\nSee the discussion in #12.' ''
  known_row accept 'a cross-repository reference after a keyword' 'feat: x' 'fix: z' 'Fixes other/repo#12' ''
  known_row accept 'a cross-repository URL after a keyword in the title' 'Fixes https://github.com/other/repo/issues/12' 'fix: z' '' ''
  # What closes nothing: another number, another repository, a word that only ends in a keyword, a keyword with no
  # reference, and a reference with no keyword.
  known_row accept 'a closing keyword for another number' 'feat: x' 'fix: z' 'Closes #123. Closes gh-1.' ''
  known_row accept 'a closing keyword for an issue of another repository' 'feat: x' 'fix: z' 'Fixes evil/x#12 and https://github.com/evil/x/issues/12' ''
  known_row accept 'a word that only ends in a keyword' 'feat: x, bugfix #12' 'fix: z' 'Prefix #12, unresolved gh-12' ''
  known_row accept 'a reference without a keyword in the title and the body' 'feat: x (#12)' 'fix: z' 'See gh-12.' 'Related to #12.'
  # A long text with no match ends: the pattern has no catastrophic backtracking.
  known_row accept 'a long list of references that never reaches the linked issue' 'feat: x' 'fix: z' "Closes $(printf '#1, %.0s' {1..4000})#13" ''
  known_row accept 'a long list of lines that each hold a keyword and no reference to the linked issue' 'feat: x' 'fix: z' "$(printf 'Fixes\n\n%.0s' {1..4000}; printf '#13')" ''
}

# The known points: every round and every evaluation checks each known point again.
# shellcheck disable=SC2016
self_test_known_pair() {
  known_fixtures
  local mod2_id
  # Every round, and every evaluation, checks each known point again with the checks of `known`. A point whose
  # check fails now, a failed load included, is open again, and the round counts it.
  # known_pair — round 1 reports F_STRUCT and F_MOD2; both are known points of the default fixture #12.
  report "$tmp/p1.md" 1 "$F_STRUCT" "$F_MOD2"
  report "$tmp/p2.md" 2 "$F_STRUCT" "$F_MOD2"
  # The id of the second Moderate is the one its report gets in the loop state.
  rm -f "$repo/$S"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
  (cd "$repo" && "$script" record --state "$S" --input "$tmp/p1.md" >/dev/null)
  mod2_id="$(jq -r '.findings[] | select(.file == "src/Foo/Long.php") | .finding_id' "$repo/$S")"
  known_pair() {
    gh_issue 10 OWNER OPEN maintainer
    gh_issue 12 OWNER OPEN maintainer
    pr_closes "$closes_task" "$task"
    rm -f "$repo/$S"
    (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
    (cd "$repo" && "$script" record --state "$S" --input "$tmp/p1.md" >/dev/null)
    (cd "$repo" && known_action known --state "$S" --finding "$struct_id" --source "$task" --issue "$known_issue" --covers 'The issue describes the copied step.' >/dev/null)
    (cd "$repo" && known_action known --state "$S" --finding "$mod2_id" --source "$task" --issue "$known_issue" --covers 'The issue describes the long method.' >/dev/null)
  }
  unlink_task() { jq -c '.linkedIssues = []' "$tmp/gh-issue-acme-shop-10.json" >"$tmp/unlinked" && mv "$tmp/unlinked" "$tmp/gh-issue-acme-shop-10.json"; }
  # pair_status — the statuses of F_STRUCT and F_MOD2 in the state, in that order.
  pair_status() { jq -r --arg a "$struct_id" --arg b "$mod2_id" '[(.findings[] | select(.finding_id == $a) | .status), (.findings[] | select(.finding_id == $b) | .status)] | join(" ")' "$repo/$S"; }
  check_known_pair() {
    local label="$1" want="$2"
    run_case "round 2 checks the known points again when $label" 0 -- record --state "$S" --input "$tmp/p2.md" --changed-files "$tmp/changed-both"
    check "when $label, the statuses after round 2 are: $want" "$([[ "$(pair_status)" == "$want" ]] && echo 0 || echo 1)"
  }
  known_pair
  gh_issue 12 OWNER CLOSED maintainer
  check_known_pair 'the linked issue is closed' 'confirmed confirmed'
  known_pair
  gh_issue 12 NONE OPEN maintainer
  check_known_pair 'its author lost write access' 'confirmed confirmed'
  known_pair
  unlink_task
  check_known_pair 'the task no longer links the issue' 'confirmed confirmed'
  known_pair
  rm -f "$tmp/gh-issue-acme-shop-12.json"
  check_known_pair 'the linked issue cannot be loaded' 'confirmed confirmed'
  known_pair
  rm -f "$tmp/gh-issue-acme-shop-10.json"
  check_known_pair 'the task cannot be loaded' 'confirmed confirmed'
  known_pair
  pr_closes "$closes_task" "$task" "$known_issue"
  check_known_pair 'the pull request now closes the linked issue' 'confirmed confirmed'
  known_pair
  pr_closes '[{"oid":"b2","messageHeadline":"fix: y","messageBody":"Fixes #12"}]' "$task"
  check_known_pair 'a new commit closes the linked issue' 'confirmed confirmed'
  known_pair
  pr_closes '[{"oid":"b3","messageHeadline":"fix: y","messageBody":"Closes gh-12"}]' "$task"
  check_known_pair 'a new commit closes the linked issue by gh-N' 'confirmed confirmed'
  known_pair
  pr_closes '[{"oid":"b4","messageHeadline":"feat(orders): export every order of the shop into one archive file fi\u2026","messageBody":"\u2026xes #12 for the big shops"}]' "$task"
  check_known_pair 'a new commit closes the linked issue across the cut of its headline' 'confirmed confirmed'
  known_pair
  pr_closes '[{"oid":"b5","messageHeadline":"fix: y","messageBody":"**Fixes** #12"}]' "$task"
  check_known_pair 'a new commit closes the linked issue with markup around the keyword' 'confirmed confirmed'
  known_pair
  PR_BRANCH='acme/fixes#12' pr_closes "$closes_task" "$task"
  check_known_pair 'the branch of the pull request is renamed after a keyword and the number' 'confirmed confirmed'
  known_pair
  PR_TITLE='feat: x, fixes #12' pr_closes "$closes_task" "$task"
  check_known_pair 'the title of the pull request now closes the linked issue' 'confirmed confirmed'
  known_pair
  pr_page 100 "$task"
  check_known_pair 'the commit list reaches the page size of the loader' 'confirmed confirmed'
  known_pair
  rm -f "$tmp/pr.json"
  check_known_pair 'the pull request cannot be loaded' 'confirmed confirmed'
  known_pair
  check_known_pair 'nothing changed' 'known known'
  known_pair
  gh_issue 12 OWNER CLOSED maintainer
  run_case 'an evaluation checks the known points again' 0 -- evaluate --state "$S"
  check 'the evaluation reopens both points, writes the state, and the verdict counts them' "$(q '.verdict == "continue" and .counts.known == 0 and .counts.remaining_blocking == 2')"
  check 'the reopened points are open in the state, moved by the orchestrator' "$([[ "$(pair_status)" == 'confirmed confirmed' ]] && jq -e '[.transitions[] | select(.from == "known")] | length == 2 and all(.actor == "orchestrator")' "$repo/$S" >/dev/null && echo 0 || echo 1)"
  known_pair
  run_case 'an evaluation with verified known points changes nothing' 0 -- evaluate --state "$S"
  check 'the verified points stay known' "$([[ "$(pair_status)" == 'known known' ]] && echo 0 || echo 1)"
  # A JIRA known point is checked again the same way.
  (cd "$repo" && known_action known --state "$S" --finding "$struct_id" --reopen >/dev/null)
  (cd "$repo" && known_action known --state "$S" --finding "$struct_id" --source ACME-1 --issue https://acme.atlassian.net/browse/ACME-2 --covers 'ACME-2 describes the copied step.' >/dev/null)
  jq -c '.resolution = "Done"' "$tmp/jira-ACME-2.json" >"$tmp/jira-done" && mv "$tmp/jira-done" "$tmp/jira-ACME-2.json"
  run_case 'an evaluation checks a JIRA known point again' 0 -- evaluate --state "$S"
  check 'a JIRA known point whose issue is resolved is open again' "$([[ "$(pair_status)" == 'confirmed known' ]] && echo 0 || echo 1)"
  gh_issue 10 OWNER OPEN maintainer
  gh_issue 12 OWNER OPEN maintainer
}

# The known points that a report changes.
# shellcheck disable=SC2016
self_test_known_marked() {
  known_fixtures
  # A known point stays known only while the report of its identity is the finding that was marked. Any other
  # report of the identity, a second defect merged into it and a security flag included, opens it again for a new
  # comparison.
  local F_STRUCT_OTHER F_STRUCT_CRIT
  F_STRUCT_OTHER="$(finding Moderate 'Copied step twice' 'src/Foo/Bar.php:40' "$STRUCT" 'rule-violation — the step is copied again')"
  F_STRUCT_CRIT="$(finding Critical 'Step before the check' 'src/Foo/Bar.php:30' "$STRUCT" 'logic-trace — the step runs before the check')"
  # marked_alone — a new loop whose round 1 reports F_STRUCT alone, marked known.
  marked_alone() {
    rm -f "$repo/$S"
    (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
    report "$tmp/m1.md" 1 "$F_STRUCT"
    (cd "$repo" && "$script" record --state "$S" --input "$tmp/m1.md" >/dev/null)
    (cd "$repo" && known_action known --state "$S" --finding "$struct_id" --source "$task" --issue "$known_issue" --covers 'The issue describes it.' >/dev/null)
  }
  marked_alone
  report "$tmp/m2.md" 2 "$F_STRUCT" "$F_STRUCT_OTHER"
  run_case 'a round reports the known point and a second defect of its identity' 0 -- record --state "$S" --input "$tmp/m2.md" --changed-files "$tmp/changed-both"
  check 'a second defect of the identity on another line opens the known point again' "$(q '.verdict == "continue" and .counts.known == 0 and .counts.remaining_blocking == 1')"
  check 'the opened point leaves the known points' "$(jq -e '(.known_points // []) == []' "$repo/$S" >/dev/null && echo 0 || echo 1)"
  marked_alone
  report "$tmp/m3.md" 2 "$F_STRUCT_OTHER"
  run_case 'a round reports only another defect of the identity of a known point' 0 -- record --state "$S" --input "$tmp/m3.md" --changed-files "$tmp/changed-both"
  check 'another defect of the identity opens the known point again' "$(q '.verdict == "continue" and .counts.known == 0 and .blocking[0].line == 40')"
  marked_alone
  report "$tmp/m4.md" 2 "$F_STRUCT_CRIT"
  run_case 'a round reports a Critical of the identity of a known Moderate' 0 -- record --state "$S" --input "$tmp/m4.md" --changed-files "$tmp/changed-both"
  check 'a higher severity under a known Moderate blocks' "$(q '.verdict == "continue" and .counts.known == 0 and .blocking[0].severity == "critical"')"
  marked_alone
  report "$tmp/m5.md" 1 "$F_STRUCT_OTHER"
  run_case 'a late report carries another defect of the identity of a known point' 0 -- late --state "$S" --input "$tmp/m5.md"
  check 'a late report of another defect of the identity opens the known point again' "$(q '.verdict == "continue" and .counts.known == 0 and .counts.remaining_blocking == 1')"
  run_case 'the evaluation after the late report keeps the point open' 0 -- evaluate --state "$S"
  check 'the late defect still blocks after the evaluation' "$(q '.verdict == "continue" and .counts.remaining_blocking == 1')"
  # An ungraded late view reopens the point as unknown. Only evidenced conditions establish a security finding.
  marked_alone
  local F_STRUCT_PRE="${F_STRUCT//regression — introduced in this revision/pre-existing — untouched by this revision}"
  report "$tmp/m9.md" 1 "$F_STRUCT_PRE"
  run_case 'the security view reports a known point again' 0 -- late --state "$S" --input "$tmp/m9.md"
  check 'the late view alone reopens an ungraded known point and blocks without asserting a met condition' "$(q '.verdict == "continue" and .counts.known == 0 and .blocking[0].security == false')"
  jq -e '.findings[0].splinter_provenance == "splinter" and .findings[0].security_assessment == "unknown"' "$repo/$S" >/dev/null
  marked_alone
  report "$tmp/m9.md" 1 "$F_STRUCT_PRE" \
    '- **Raised by:** splinter' '- **Security assessment:** met' \
    '- **S1 result:** met' '- **S1 evidence:** The security-review lens reported the duplicated formatter step at src/Foo/Bar.php:10.' \
    '- **S2 result:** not-met' '- **S2 evidence:** The finding cites the ordinary structure rule.' \
    '- **S3 result:** not-met' '- **S3 evidence:** The affected path only formats internal data.'
  run_case 'a typed late security finding reopens the known point' 0 -- late --state "$S" --input "$tmp/m9.md"
  check 'a known point that the security view reports opens as a blocking security finding' "$(q '.verdict == "continue" and .counts.known == 0 and .blocking[0].security == true')"
  # The finding was a regression when the point was first reported, and the state never drops that provenance: the
  # later label `pre-existing` does not let it become an owned security known point.
  run_case 'a known point that became a security finding stays blocking, because the state remembers its regression' 4 -- known --state "$S" --finding "$struct_id" --source "$task" --issue "$known_issue" --covers 'The issue describes it.'
  check 'the refused security finding keeps the regression provenance and no known point' "$(jq -e --arg id "$struct_id" '(.known_points // []) == [] and (.findings[] | select(.finding_id == $id) | .provenance) == "regression"' "$repo/$S" >/dev/null && echo 0 || echo 1)"
  marked_alone
  report "$tmp/m6.md" 2 "$F_STRUCT"
  run_case 'a round reports the known point unchanged' 0 -- record --state "$S" --input "$tmp/m6.md" --changed-files "$tmp/changed-both"
  check 'an unchanged known point stays known' "$(q '.verdict == "converged" and .counts.known == 1 and .counts.remaining_blocking == 0')"
  rm -f "$repo/$S"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
  report "$tmp/m7.md" 1 "$F_STRUCT" "$F_STRUCT_OTHER"
  (cd "$repo" && "$script" record --state "$S" --input "$tmp/m7.md" >/dev/null)
  run_case 'a finding that merges two defects of one identity is never marked known' 4 -- known --state "$S" --finding "$struct_id" --source "$task" --issue "$known_issue" --covers 'x'
  marked_alone
  jq -c '.known_points[0].marked.severity = "none"' "$repo/$S" >"$tmp/marked-bad"
  cp "$repo/$S" "$tmp/marked-good"
  cp "$tmp/marked-bad" "$repo/$S"
  run_case 'a known point with a malformed marked finding makes the state invalid' 3 -- evaluate --state "$S"
  jq -c 'del(.known_points[].marked)' "$tmp/marked-good" >"$repo/$S"
  report "$tmp/m8.md" 2 "$F_STRUCT"
  run_case 'a legacy point with no decision evidence cannot be trusted' 3 -- record --state "$S" --input "$tmp/m8.md" --changed-files "$tmp/changed-both"
  cp "$tmp/marked-good" "$repo/$S"
  run_case 'a changed tested head invalidates the merge decision' 4 -- known --state "$S" --verify --pr "$pr7" --head bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb
  local changed_snapshot
  changed_snapshot="$(cd "$repo" && "$script" known --state "$S" --verify --pr "$pr7" | jq -r .digest)"
  printf '**Review decisions:** %s\n\n## Known points\n\n1. A copied step\n   **Linked issue:** %s\n' "$changed_snapshot" "$known_issue" >"$tmp/known-record.md"
  run_case 'a fresh record agrees with the full state' 0 -- known --state "$S" --verify --pr "$pr7" --head "$FIXED_KNOWN_HEAD" --record "$tmp/known-record.md"
  printf '\n2. **Security point** — **Linked issue:** %s\n' "$known_issue" >>"$tmp/known-record.md"
  run_case 'a hand-added decision with the same URL is refused' 4 -- known --state "$S" --verify --pr "$pr7" --head "$FIXED_KNOWN_HEAD" --record "$tmp/known-record.md"
}

# The cap and the threshold, the late reports, and the recovery of a loop.
# shellcheck disable=SC2016
self_test_known_cap() {
  known_fixtures
  known_fixtures_retire
  rm -f "$repo/$S"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)

  # --- the cap and the threshold: default branch only, range-checked ---------------------------------------
  manifest '{ "review": { "max-iterations": 2, "blocking-threshold": "medium" } }'
  printf '{ "extra": { "ai-olympus": { "review": { "max-iterations": 9, "blocking-threshold": "low" } } } }\n' >"$repo/composer.json"
  run_case 'the configuration is read' 0 -- evaluate --state "$S"
  check 'a working-tree composer.json changes neither the cap nor the threshold' "$(q '.max_iterations == 2 and .blocking_threshold == "medium"')"
  (cd "$repo" && AI_OLYMPUS_REVIEW_MAX_ITERATIONS=9 REVIEW_MAX_ITERATIONS=9 MAX_ITERATIONS=9 maxIterations=9 "$script" evaluate --state "$S") >"$tmp/out" 2>/dev/null
  check 'an environment variable does not change the cap' "$(q '.max_iterations == 2')"
  git -C "$repo" checkout -q -- composer.json
  local bad
  for bad in 0 -1 '"3"' 2.5 11 null; do
    manifest "{ \"review\": { \"max-iterations\": $bad } }"
    run_case "a cap of $bad is evaluated" 0 -- evaluate --state "$S"
    check "a cap of $bad falls back to 2" "$(q '.max_iterations == 2')"
  done
  check 'a refused cap is named on stderr' "$(manifest '{ "review": { "max-iterations": 0 } }'; (cd "$repo" && "$script" evaluate --state "$S" 2>&1 >/dev/null) | grep 'refused: review.max-iterations' >/dev/null && echo 0 || echo 1)"
  manifest '{ "review": { "blocking-threshold": "none" } }'
  run_case 'an unknown threshold is evaluated' 0 -- evaluate --state "$S"
  check 'an unknown threshold falls back to critical' "$(q '.blocking_threshold == "critical"')"

  # The most permissive threshold still blocks every Moderate with evidence; a security low blocks too.
  manifest '{ "review": { "blocking-threshold": "critical" } }'
  rm -f "$repo/$S"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
  report "$tmp/t1.md" 1 "$F_MED"
  run_case 'a Moderate under the most permissive threshold' 0 -- record --state "$S" --input "$tmp/t1.md"
  check 'the most permissive threshold leaves a Moderate blocking' "$(q '.verdict == "continue" and .counts.remaining_blocking == 1 and .blocking[0].severity == "medium"')"
  for level in High Medium Low; do
    rm -f "$repo/$S"
    (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
    report "$tmp/t2.md" 1 "$(finding Moderate 'Weak escaping' 'src/View/Render.php:3' "$SQL" 'exploit-path — <b> reaches the page' "$level")"
    run_case "a security-lens $level finding is recorded" 0 -- record --state "$S" --input "$tmp/t2.md"
    check "a security-lens $level finding maps to a blocking severity" "$(q ".blocking[0].severity == \"$(printf '%s' "$level" | tr '[:upper:]' '[:lower:]')\" and .counts.remaining_blocking == 1")"
  done

  # --- cap 1: an open security finding is a hard stop, never a deferral ------------------------------------
  manifest '{ "review": { "max-iterations": 1 } }'
  rm -f "$repo/$S"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
  report "$tmp/k1.md" 1 "$F_LOW_SEC"
  run_case 'cap 1 with a security low finding' 0 -- record --state "$S" --input "$tmp/k1.md"
  check 'at cap 1 an open security low finding is never deferred and never converged: it gets a security round' "$(q '.verdict == "security-round" and .status == "open" and .escalation_reason == null and (.deferrable | length) == 0 and (.reason | test("round 2 of at most 3"))')"
  run_case 'a security finding is never deferred at the cap' 4 -- defer --state "$S" --finding "$(jq -r '.findings[0].finding_id' "$repo/$S")" --url https://github.com/acme/shop/issues/9 --reason 'not allowed'
  run_case 'a security finding is never judged outside the assignment either' 4 -- defer --state "$S" --finding "$(jq -r '.findings[0].finding_id' "$repo/$S")" --outside-assignment --reason 'not allowed'
  report "$tmp/k1b.md" 2 "$F_LOW_SEC"
  run_case 'the first security round past the cap is recorded' 0 -- record --state "$S" --input "$tmp/k1b.md" --changed-files "$tmp/changed-both"
  check 'the first security round past the cap is round 2 and continues as a security round' "$(q '.iteration == 2 and .verdict == "security-round" and .rounds[1].verdict == "security-round"')"
  report "$tmp/k1c.md" 3 "$F_LOW_SEC"
  run_case 'the second security round past the cap is recorded' 0 -- record --state "$S" --input "$tmp/k1c.md" --changed-files "$tmp/changed-both"
  check 'a security finding still open after the two security rounds escalates to the operator' "$(q '.iteration == 3 and .verdict == "escalated" and .status == "escalated" and .escalation_reason == "security-rounds-spent" and (.reason | test("the operator decides"))')"
  run_case 'the recorded security rounds keep the state valid' 0 -- evaluate --state "$S"
  check 'the state lists every round past the cap in order' "$(jq -e '.iteration == 3 and ([.rounds[].iteration] == [1, 2, 3]) and ([.rounds[].verdict] == ["security-round", "security-round", "escalated"])' "$repo/$S" >/dev/null && echo 0 || echo 1)"
  report "$tmp/k1d.md" 4 "$F_LOW_SEC"
  run_case 'no round starts after the security rounds are spent' 5 -- record --state "$S" --input "$tmp/k1d.md" --changed-files "$tmp/changed-both"
  cp "$repo/$S" "$tmp/spent-before"
  run_case 'known never reopens a loop escalated with security-rounds-spent: the operator decides' 5 -- known --state "$S" --finding "$(jq -r '.findings[0].finding_id' "$repo/$S")" --source "$task" --issue "$known_issue" --covers 'x'
  check 'the refused known leaves the escalated verdict and the state as they were' "$(cmp -s "$tmp/spent-before" "$repo/$S" && echo 0 || echo 1)"

  rm -f "$repo/$S"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
  (cd "$repo" && "$script" record --state "$S" --input "$tmp/k1.md" >/dev/null)
  report "$tmp/k1e.md" 2
  run_case 'a security round that fixes the finding is recorded' 0 -- record --state "$S" --input "$tmp/k1e.md" --changed-files "$tmp/changed-render"
  check 'a security finding fixed in a security round converges the loop' "$(q '.verdict == "converged" and .iteration == 2 and .counts.resolved == 1')"
  report "$tmp/k1f.md" 3 "$F_STRUCT"
  run_case 'a round after a convergence in a security round is recorded' 0 -- record --state "$S" --input "$tmp/k1f.md" --changed-files "$tmp/changed-both"
  check 'a change after a convergence in a security round is a round of the orchestrator, never an escalation' "$(q '.status == "open" and .escalation_reason == null and .iteration == 3 and .verdict == "deferral-required"')"

  rm -f "$repo/$S"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
  report "$tmp/k1g.md" 1 "$F_SQL"
  run_case 'cap 1 with a security Critical' 0 -- record --state "$S" --input "$tmp/k1g.md"
  check 'a security Critical at the cap gets the security rounds and is never deferrable' "$(q '.verdict == "security-round" and (.deferrable | length) == 0 and .blocking[0].severity == "critical"')"
  run_case 'a security Critical is never deferred' 4 -- defer --state "$S" --finding "$(jq -r '.findings[0].finding_id' "$repo/$S")" --url https://github.com/acme/shop/issues/9 --reason 'not allowed'
  report "$tmp/k1h.md" 2 "$F_SQL" "$F_CRIT"
  run_case 'a security round that reports a new Critical outside security is recorded' 0 -- record --state "$S" --input "$tmp/k1h.md" --changed-files "$tmp/changed-both"
  check 'a new Critical that is not security-relevant in a security round is fixed in the next round, never escalated' "$(q '.verdict == "fix-round" and .status == "open" and .escalation_reason == null and .iteration == 2')"

  rm -f "$repo/$S"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
  report "$tmp/k1i.md" 1 "$F_CRIT" "$F_LOW_SEC"
  run_case 'cap 1 with a Critical outside security and a security finding' 0 -- record --state "$S" --input "$tmp/k1i.md"
  check 'a Critical outside security at the cap is fixed in the next round, together with the security finding' "$(q '.verdict == "fix-round" and .status == "open" and .escalation_reason == null and (.deferrable | length) == 0')"
  run_case 'a Critical outside security is never deferred' 4 -- defer --state "$S" --finding "$(jq -r '.findings[] | select(.file == "src/Foo/Total.php") | .finding_id' "$repo/$S")" --url https://github.com/acme/shop/issues/9 --reason 'not allowed'
  run_case 'a Critical outside security is never judged outside the assignment' 4 -- defer --state "$S" --finding "$(jq -r '.findings[] | select(.file == "src/Foo/Total.php") | .finding_id' "$repo/$S")" --outside-assignment --reason 'not allowed'

  rm -f "$repo/$S"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
  report "$tmp/k1j.md" 1 "$F_LOW_SEC" "$F_STRUCT"
  run_case 'cap 1 with a security finding and a Moderate outside security' 0 -- record --state "$S" --input "$tmp/k1j.md"
  check 'the Moderate outside security is deferred first, before any security round' "$(q '.verdict == "deferral-required" and (.deferrable | length) == 1 and .deferrable[0].file == "src/Foo/Bar.php"')"
  report "$tmp/k1k.md" 2 "$F_LOW_SEC" "$F_STRUCT"
  run_case 'no security round starts while a deferrable finding is not deferred' 5 -- record --state "$S" --input "$tmp/k1k.md" --changed-files "$tmp/changed-both"
  run_case 'the Moderate outside security is deferred without an operator decision' 0 -- defer --state "$S" --finding "$(jq -r '.findings[] | select(.file == "src/Foo/Bar.php") | .finding_id' "$repo/$S")" --url https://github.com/acme/shop/issues/9 --reason 'the follow-up clears the filing bar'
  check 'the decision of the orchestrator is recorded with its reason' "$(q '.decisions == [{finding_id: .decisions[0].finding_id, decision: "follow-up", reason: "the follow-up clears the filing bar", url: "https://github.com/acme/shop/issues/9"}]')"
  check 'after the deferral the security finding gets its security round' "$(q '.verdict == "security-round" and .counts.deferred == 1')"
  run_case 'the final evaluation keeps the security round open' 0 -- evaluate --state "$S" --final
  check 'the final evaluation never escalates a pending security round' "$(q '.verdict == "security-round" and .status == "open"')"
  report "$tmp/k1l.md" 2 "$F_LOW_SEC"
  run_case 'the security round after the deferral is recorded' 0 -- record --state "$S" --input "$tmp/k1l.md" --changed-files "$tmp/changed-both"
  check 'a deferred Moderate stays deferred in the security round' "$(q '.verdict == "security-round" and .counts.deferred == 1 and .iteration == 2 and (.blocking | length) == 1')"

  rm -f "$repo/$S"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
  report "$tmp/k2.md" 1 "$F_STRUCT" "$F_NOEV"
  run_case 'cap 1 with a non-security Moderate' 0 -- record --state "$S" --input "$tmp/k2.md"
  check 'at the cap a non-security Moderate below the threshold requires a deferral' "$(q '.verdict == "deferral-required" and (.deferrable | length) == 1')"
  run_case 'a deferral without an https URL is a usage error' 1 -- defer --state "$S" --finding "$struct_id" --url 'http://x' --reason 'bad url'
  run_case 'a decision without a reason is a usage error' 1 -- defer --state "$S" --finding "$struct_id" --url https://github.com/acme/shop/issues/9
  run_case 'a decision with a multi-line reason is a usage error' 1 -- defer --state "$S" --finding "$struct_id" --url https://github.com/acme/shop/issues/9 --reason $'one\ntwo'
  run_case 'a decision that is both a follow-up and outside the assignment is a usage error' 1 -- defer --state "$S" --finding "$struct_id" --url https://github.com/acme/shop/issues/9 --outside-assignment --reason 'both'
  run_case 'the filed sub-issue defers the finding' 0 -- defer --state "$S" --finding "$struct_id" --url https://github.com/acme/shop/issues/9 --reason 'a follow-up issue holds it'
  check 'scenario 10: a loop left with only deferred and unverified findings converges' "$(q '.verdict == "converged" and .counts.deferred == 1 and .counts.needs_verification == 1')"

  rm -f "$repo/$S"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
  (cd "$repo" && "$script" record --state "$S" --input "$tmp/k2.md" >/dev/null)
  run_case 'the final evaluation of an undeferred Moderate' 0 -- evaluate --state "$S" --final
  check 'a Moderate that the orchestrator leaves to be fixed opens the fix round on the final evaluation' "$(q '.verdict == "fix-round" and .status == "open" and .escalation_reason == null and .counts.remaining_blocking == 1')"

  rm -f "$repo/$S"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
  report "$tmp/m1.md" 1
  run_case 'cap 1 with a clean round' 0 -- record --state "$S" --input "$tmp/m1.md"
  check 'the loop converges in the cap round' "$(q '.verdict == "converged" and .iteration == 1')"
  report "$tmp/m2.md" 2 "$F_STRUCT"
  run_case 'a round after a convergence in the cap round is recorded' 0 -- record --state "$S" --input "$tmp/m2.md" --changed-files "$tmp/changed-both"
  check 'a change after a convergence in the cap round gets a round of the orchestrator, never an escalation' "$(q '.verdict == "deferral-required" and .status == "open" and .escalation_reason == null and .iteration == 2')"
  check 'the round is stored and the Moderate waits for the decision' "$(jq -e '.status == "open" and .iteration == 2 and (.findings | length) == 1' "$repo/$S" >/dev/null && echo 0 || echo 1)"
  run_case 'the loop is evaluated' 0 -- evaluate --state "$S"
  check 'the evaluation keeps the Moderate undecided, never converged' "$(q '.verdict == "deferral-required"')"
  manifest '{ "review": { "max-iterations": 1, "blocking-threshold": "medium" } }'
  rm -f "$repo/$S"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
  run_case 'a tighter threshold makes a medium Moderate a hard blocker' 0 -- record --state "$S" --input "$tmp/k2.md"
  check 'a medium finding at or above the threshold is never deferrable: it is fixed' "$(q '.verdict == "fix-round" and .status == "open" and (.deferrable | length) == 0')"

  # --- a round past the cap is never narrowed, and a security round records every new finding ---------------
  manifest '{ "review": { "max-iterations": 1 } }'
  printf 'src/Foo/Bar.php\n' >"$tmp/changed-bar"
  printf '1\t0\tsrc/Foo/Bar.php\n' >"$tmp/ns-bar"
  rm -f "$repo/$S"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
  (cd "$repo" && "$script" record --state "$S" --input "$tmp/k1.md" >/dev/null)
  cp "$repo/$S" "$tmp/security-round"
  run_case 'a small delta in a security round is scoped' 0 -- scope --state "$S" --changed-files "$tmp/changed-bar" --numstat "$tmp/ns-bar"
  check 'a security round runs every lens, however small the delta' "$(q '.depth == "full" and (.depth_reasons | index("past-the-cap"))')"
  local extra
  for extra in 'security finding:F_SQL:security-round' 'Moderate outside security:F_STRUCT:deferral-required' 'Critical outside security:F_CRIT:fix-round'; do
    IFS=: read -r extra probe_changed probe_numstat <<<"$extra"
    cp "$tmp/security-round" "$repo/$S"
    report "$tmp/sr.md" 2 "${!probe_changed}"
    run_case "a security round that reports a new $extra is recorded" 0 -- record --state "$S" --input "$tmp/sr.md" --changed-files "$tmp/changed-both"
    check "a security round that reports a new $extra never converges" "$(q ".verdict == \"$probe_numstat\" and .verdict != \"converged\" and .rounds[1].new == 1")"
  done

  # A security finding the splinter view raises in the cap round reaches the state one round later: it still gets
  # the security rounds after a convergence at the cap (cap 3).
  manifest '{ "review": { "max-iterations": 3 } }'
  rm -f "$repo/$S"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
  (cd "$repo" && "$script" record --state "$S" --input "$tmp/b1.md" >/dev/null)
  report "$tmp/v2.md" 2 "$F_STRUCT"
  (cd "$repo" && "$script" record --state "$S" --input "$tmp/v2.md" --changed-files "$tmp/changed-none" >/dev/null)
  report "$tmp/v3.md" 3
  run_case 'a clean cap round converges the loop' 0 -- record --state "$S" --input "$tmp/v3.md" --changed-files "$tmp/changed-both"
  check 'the loop converged in the cap round of 3' "$(q '.verdict == "converged" and .iteration == 3')"
  cp "$repo/$S" "$tmp/converged-at-cap"
  run_case 'a small delta after a convergence at the cap is scoped' 0 -- scope --state "$S" --changed-files "$tmp/changed-bar" --numstat "$tmp/ns-bar"
  check 'a round after a convergence at the cap runs every lens' "$(q '.depth == "full" and .depth_reasons == ["past-the-cap"]')"
  for extra in 'security Moderate:F_LOW_SEC' 'security Critical:F_SQL'; do
    IFS=: read -r extra probe_changed <<<"$extra"
    cp "$tmp/converged-at-cap" "$repo/$S"
    report "$tmp/v4.md" 4 "${!probe_changed}"
    run_case "a $extra after a convergence at the cap is recorded" 0 -- record --state "$S" --input "$tmp/v4.md" --changed-files "$tmp/changed-both"
    check "a $extra reported after a convergence in the cap round gets the security rounds" "$(q '.verdict == "security-round" and .status == "open" and .iteration == 4')"
  done
  report "$tmp/v5.md" 5 "$F_SQL"
  run_case 'the second security round after a convergence at the cap is recorded' 0 -- record --state "$S" --input "$tmp/v5.md" --changed-files "$tmp/changed-both"
  check 'a security finding reported after a convergence at the cap escalates when the security rounds are spent' "$(q '.verdict == "escalated" and .escalation_reason == "security-rounds-spent" and .iteration == 5')"
  for extra in 'Moderate outside security:F_STRUCT:deferral-required' 'Critical outside security:F_CRIT:fix-round' 'security finding and a Moderate outside security:F_LOW_SEC F_STRUCT:deferral-required' 'clean round::converged'; do
    IFS=: read -r extra probe_changed probe_numstat <<<"$extra"
    cp "$tmp/converged-at-cap" "$repo/$S"
    local blocks=()
    for probe_report in $probe_changed; do blocks+=("${!probe_report}"); done
    report "$tmp/v4.md" 4 ${blocks[@]+"${blocks[@]}"}
    run_case "a $extra after a convergence at the cap is recorded" 0 -- record --state "$S" --input "$tmp/v4.md" --changed-files "$tmp/changed-both"
    check "a $extra after a convergence at the cap is a round of the orchestrator, never an escalation" "$(q ".verdict == \"$probe_numstat\" and .escalation_reason == null and .iteration == 4")"
  done
  # A convergence in the last security round leaves no security round to take.
  manifest '{ "review": { "max-iterations": 1 } }'
  cp "$tmp/security-round" "$repo/$S"
  (cd "$repo" && "$script" record --state "$S" --input "$tmp/k1b.md" --changed-files "$tmp/changed-both" >/dev/null)
  report "$tmp/w3.md" 3
  (cd "$repo" && "$script" record --state "$S" --input "$tmp/w3.md" --changed-files "$tmp/changed-render" >/dev/null)
  report "$tmp/w4.md" 4 "$F_LOW_SEC"
  run_case 'a security finding after a convergence in the last security round is recorded' 0 -- record --state "$S" --input "$tmp/w4.md" --changed-files "$tmp/changed-both"
  check 'a security finding after a convergence in the last security round escalates with security-rounds-spent' "$(q '.verdict == "escalated" and .escalation_reason == "security-rounds-spent" and .iteration == 4')"

  # --- a security finding reported late counts for the round the reviewer already recorded -------------------
  # The security view can report after `leonardo` recorded the round as converged. `late` adds that finding to the
  # recorded round, without a new round, so the loop opens the next fix round as for any other open finding.
  manifest '{ "review": { "max-iterations": 3 } }'
  cp "$tmp/converged-at-cap" "$repo/$S"
  report "$tmp/l3.md" 3 "$F_SQL"
  run_case 'a security finding reported late for a round converged at the cap is recorded' 0 -- late --state "$S" --input "$tmp/l3.md"
  check 'a late security finding counts for the cap round and opens a security round' "$(q '.verdict == "security-round" and .status == "open" and .escalation_reason == null and .iteration == 3 and .counts.remaining_blocking == 1')"
  check 'the late finding is counted as new in the round it was reported for' "$(jq -e '.rounds | length == 3 and .[2].new == 1 and .[2].remaining_blocking == 1 and .[2].verdict == "security-round"' "$repo/$S" >/dev/null && echo 0 || echo 1)"
  run_case 'the same late report is recorded again' 0 -- late --state "$S" --input "$tmp/l3.md"
  check 'a late report repeated does not count the finding twice' "$(jq -e '.rounds[2].new == 1 and .iteration == 3' "$repo/$S" >/dev/null && echo 0 || echo 1)"
  report "$tmp/l4.md" 4
  run_case 'the next round after a late finding is recorded as the security round' 0 -- record --state "$S" --input "$tmp/l4.md" --changed-files "$tmp/changed-both"
  check 'the fix of a late finding converges the loop in the security round' "$(q '.verdict == "converged" and .status == "converged" and .iteration == 4 and .counts.resolved == 2 and .counts.remaining_blocking == 0')"
  run_case 'a late report for a round that is no longer the last is refused' 4 -- late --state "$S" --input "$tmp/l3.md"
  check 'a late report for an earlier round changes nothing' "$(jq -e '.iteration == 4 and .status == "converged"' "$repo/$S" >/dev/null && echo 0 || echo 1)"

  cp "$tmp/converged-at-cap" "$repo/$S"
  run_case 'a late report that reads another revision than the recorded round is refused' 4 -- late --state "$S" --input "$tmp/v5.md"
  local HIST="@skills/git-history-exposure-audit/SKILL.md" F_HIST
  F_HIST="$(finding Critical 'An API key is committed in the history' 'config/services.php:12' "$HIST" 'exploit-path — the key is readable in an earlier commit')"
  # Every finding of a late report is a finding of the security view, so the classifier tag never decides: each
  # variant counts for the round, is stored as a security finding, and gives the security round at the cap.
  for extra in 'a finding the classifier tags as security:F_SQL' 'a finding the classifier does not tag as security:F_STRUCT' 'a finding of the history-exposure lens:F_HIST' 'a point that needs verification:F_SEC_NOEV' 'a Moderate of Low level:F_LOW_SEC'; do
    IFS=: read -r extra probe_changed <<<"$extra"
    cp "$tmp/converged-at-cap" "$repo/$S"
    report "$tmp/l3x.md" 3 "${!probe_changed}"
    run_case "$extra reported late is recorded" 0 -- late --state "$S" --input "$tmp/l3x.md"
    check "$extra reported late opens a security round and is stored as a security finding" "$(q '.verdict == "security-round" and .status == "open" and .escalation_reason == null and .iteration == 3 and .counts.remaining_blocking == 1')"
    check "$extra reported late preserves provenance and blocks on actual or unresolved security" "$(jq -e '[.findings[] | select(.status != "resolved")] | length == 1 and all(.[]; .splinter_provenance == "splinter" and (.security == true or .security_assessment == "unknown"))' "$repo/$S" >/dev/null && echo 0 || echo 1)"
  done
  report "$tmp/l3h.md" 3 "$F_HIST"
  check 'a finding of the history-exposure lens is security-relevant in its round record too' "$(jq -e -s 'all(.[]; .security == true)' <("$tmp/pkg/skills/_shared/extract-findings.sh" --round --repo acme/shop --pr 7 --input "$tmp/l3h.md") >/dev/null && echo 0 || echo 1)"
  cp "$tmp/converged-at-cap" "$repo/$S"
  report "$tmp/l3x.md" 3 "$F_STRUCT"
  (cd "$repo" && "$script" late --state "$S" --input "$tmp/l3x.md" >/dev/null)
  run_case 'the next round of a late finding the classifier did not tag is not refused after the convergence' 0 -- record --state "$S" --input "$tmp/l4.md" --changed-files "$tmp/changed-both"
  check 'the next round of a late finding the classifier did not tag never escalates' "$(q '.escalation_reason == null and .iteration == 4')"
  cp "$tmp/converged-at-cap" "$repo/$S"
  report "$tmp/l3c.md" 3
  run_case 'a late report without a finding is refused' 4 -- late --state "$S" --input "$tmp/l3c.md"
  check 'a refused late report leaves the convergence in place' "$(jq -e '.status == "converged" and .iteration == 3 and ([.findings[] | select(.status != "resolved")] | length) == 0' "$repo/$S" >/dev/null && echo 0 || echo 1)"

  # A round below the cap that converged takes the late finding as an ordinary open finding.
  rm -f "$repo/$S"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
  (cd "$repo" && "$script" record --state "$S" --input "$tmp/b1.md" >/dev/null)
  report "$tmp/l1.md" 1 "$F_SQL"
  run_case 'a security finding reported late for a converged round below the cap is recorded' 0 -- late --state "$S" --input "$tmp/l1.md"
  check 'a late finding below the cap continues the loop' "$(q '.verdict == "continue" and .status == "open" and .iteration == 1')"
  run_case 'a small delta after a late finding below the cap is scoped' 0 -- scope --state "$S" --changed-files "$tmp/changed-bar" --numstat "$tmp/ns-bar"
  check 'a late finding open in the state makes the next round run every lens' "$(q '.depth == "full" and (.depth_reasons | index("open-security-finding"))')"
  (cd "$repo" && "$script" init --state .claude/run/review-state-empty.json --repo acme/shop --pr 7 >/dev/null)
  run_case 'a late report for a state without a round is refused' 4 -- late --state .claude/run/review-state-empty.json --input "$tmp/l1.md"

  # A late finding in the last security round leaves no security round: the operator decides.
  manifest '{ "review": { "max-iterations": 1 } }'
  cp "$tmp/security-round" "$repo/$S"
  (cd "$repo" && "$script" record --state "$S" --input "$tmp/k1b.md" --changed-files "$tmp/changed-both" >/dev/null)
  report "$tmp/w3.md" 3
  (cd "$repo" && "$script" record --state "$S" --input "$tmp/w3.md" --changed-files "$tmp/changed-render" >/dev/null)
  report "$tmp/lw3.md" 3 "$F_LOW_SEC"
  run_case 'a security finding reported late for the last security round is recorded' 0 -- late --state "$S" --input "$tmp/lw3.md"
  check 'a late finding in the last security round escalates with security-rounds-spent, for the operator to decide' "$(q '.verdict == "escalated" and .escalation_reason == "security-rounds-spent" and .iteration == 3')"
  run_case 'a late report for an escalated loop is refused' 5 -- late --state "$S" --input "$tmp/lw3.md"

  # --- an operator round past the cap: only on the operator's own instruction, never on a tracker comment -------
  # The one escalation that is left is `security-rounds-spent`: a security finding still open after the two security
  # rounds is a point the orchestrator cannot decide, so the operator does.
  cp "$tmp/security-round" "$repo/$S"
  (cd "$repo" && "$script" record --state "$S" --input "$tmp/k1b.md" --changed-files "$tmp/changed-both" >/dev/null)
  (cd "$repo" && "$script" record --state "$S" --input "$tmp/k1c.md" --changed-files "$tmp/changed-both" >/dev/null)
  cp "$repo/$S" "$tmp/escalated-spent"
  report "$tmp/o2.md" 4 "$F_LOW_SEC"
  run_case 'a round after an escalation without the operator round is refused' 5 -- record --state "$S" --input "$tmp/o2.md" --changed-files "$tmp/changed-both"
  run_case 'the retired comment authorisation is a usage error' 1 -- record --state "$S" --input "$tmp/o2.md" --changed-files "$tmp/changed-both" --operator-authorised "${C}31"
  check 'every refused round leaves the state untouched' "$(cmp -s "$tmp/escalated-spent" "$repo/$S" && echo 0 || echo 1)"
  run_case 'the operator decides a round after security-rounds-spent' 0 -- record --state "$S" --input "$tmp/o2.md" --changed-files "$tmp/changed-both" --operator-round
  check 'the operator round is recorded with the operator as its actor' "$(jq -e '.iteration == 4 and .operator_rounds == [{iteration: 4, actor: "operator", after: "security-rounds-spent"}]' "$repo/$S" >/dev/null && echo 0 || echo 1)"
  check 'an operator round never lifts a security finding from the convergence gate' "$(q '.iteration == 4 and .verdict == "escalated" and .escalation_reason == "security-rounds-spent" and (.blocking | length) == 1 and .blocking[0].security == true')"
  run_case 'the state after an operator round stays valid' 0 -- evaluate --state "$S"
  report "$tmp/o3.md" 5
  printf 'src/Foo/Total.php\nsrc/View/Render.php\nsrc/Foo/Bar.php\n' >"$tmp/changed-fixed"
  run_case 'the operator decides the next round' 0 -- record --state "$S" --input "$tmp/o3.md" --changed-files "$tmp/changed-fixed" --operator-round
  check 'an operator round converges when it leaves no blocking finding' "$(q '.verdict == "converged" and .iteration == 5')"
  check 'every operator round keeps its own entry' "$(jq -e '[.operator_rounds[].iteration] == [4, 5]' "$repo/$S" >/dev/null && echo 0 || echo 1)"
  cp "$repo/$S" "$tmp/operator-rounds"
  jq -c '.operator_rounds[0] += {comment: "https://github.com/acme/shop/pull/7#issuecomment-31", association: "OWNER"}' "$tmp/operator-rounds" >"$repo/$S"
  run_case 'an operator round an older version verified by a comment stays valid' 0 -- evaluate --state "$S"
  jq -c '.operator_rounds[0].actor = "reviewer"' "$tmp/operator-rounds" >"$repo/$S"
  run_case 'an operator round with another actor is invalid' 3 -- evaluate --state "$S"
  jq -c '.operator_rounds[0].comment = "https://github.com/acme/shop/pull/7#issuecomment-31"' "$tmp/operator-rounds" >"$repo/$S"
  run_case 'an operator round with a comment but no association is invalid' 3 -- evaluate --state "$S"
  cp "$tmp/security-round" "$repo/$S"
  run_case 'an operator round of a loop that did not escalate is refused' 4 -- record --state "$S" --input "$tmp/k1b.md" --changed-files "$tmp/changed-both" --operator-round
  check 'the refused operator round of an open loop leaves the state untouched' "$(cmp -s "$tmp/security-round" "$repo/$S" && echo 0 || echo 1)"
  # An escalation reason that the state does not know is invalid.
  jq -c '.escalation_reason = "made-up-reason"' "$tmp/escalated-spent" >"$repo/$S"
  run_case 'a state that records an unknown escalation reason is invalid' 3 -- evaluate --state "$S"

  # --- scenario 11: recovery after an interrupted workflow -------------------------------------------------
  manifest '{ "review": { "max-iterations": 3 } }'
  rm -f "$repo/$S"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
  (cd "$repo" && "$script" record --state "$S" --input "$tmp/r1.md" >/dev/null)
  (cd "$repo" && "$script" record --state "$S" --input "$tmp/r2.md" --changed-files "$tmp/changed-none" >/dev/null)
  run_case 'scenario 11: init after an interruption resumes the existing state' 0 -- init --state "$S" --repo acme/shop --pr 7
  check 'the resumed state keeps its round count' "$(q '.resumed == true and .iteration == 2')"
  run_case 'the next round continues the count' 0 -- record --state "$S" --input "$tmp/r3.md" --changed-files "$tmp/changed-none"
  check 'the recovered loop counts the round as round 3' "$(q '.iteration == 3')"
  run_case 'init for another pull request refuses to replace the state' 3 -- init --state "$S" --repo acme/shop --pr 8

  jq -c '.iteration = 0' "$repo/$S" >"$tmp/lowered" && cp "$tmp/lowered" "$repo/$S"
  run_case 'a state whose round count was lowered is invalid' 3 -- evaluate --state "$S"
  printf '{ broken' >"$repo/$S"
  cp "$repo/$S" "$tmp/corrupt"
  run_case 'a corrupted state is never converged' 3 -- evaluate --state "$S"
  check 'the corrupted state prints no verdict' "$([[ ! -s "$tmp/out" ]] && echo 0 || echo 1)"
  run_case 'init never overwrites a corrupted state' 3 -- init --state "$S" --repo acme/shop --pr 7
  check 'the corrupted state is left for inspection' "$(cmp -s "$tmp/corrupt" "$repo/$S" && echo 0 || echo 1)"
  run_case 'a missing state is never converged' 3 -- evaluate --state .claude/run/none.json
  run_case 'record without a state is refused' 3 -- record --state .claude/run/none.json --input "$tmp/r1.md"

  rm -f "$repo/$S"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
  (cd "$repo" && "$script" record --state "$S" --input "$tmp/b1.md" >/dev/null)
  jq -c '.findings[0].status = "resolved"' "$repo/$S" >"$tmp/edited" && cp "$tmp/edited" "$repo/$S"
  run_case 'a status edited without a transition is invalid' 3 -- evaluate --state "$S"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null 2>&1) || true
  jq -c '.findings[0].status = "dismissed" | .findings[0].security = true
      | .transitions += [{iteration: 1, finding_id: .findings[0].finding_id, from: "new", to: "dismissed", actor: "trusted:OWNER"}]' "$tmp/edited" >"$repo/$S"
  run_case 'a dismissed security finding in a recovered state is invalid' 3 -- evaluate --state "$S"
  jq -c '.status = "converged" | .rounds = [] | .iteration = 0 | .transitions = [] | .findings = []' "$tmp/edited" >"$repo/$S"
  run_case 'a state that claims convergence without a round is invalid' 3 -- evaluate --state "$S"
}

# The broad review, the depth of a later round, the S1-S3 assessment, and the untrusted input.
# shellcheck disable=SC2016
self_test_broad() {
  known_fixtures
  known_fixtures_retire
  # --- scenario 12: the broad review -----------------------------------------------------------------------
  rm -f "$repo/$S"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
  run_case 'the first round is scoped' 0 -- scope --state "$S" --changed-files "$tmp/changed-none"
  check 'the first round reviews the full change set' "$(q '.scope == "full" and .reasons == ["first-round"]')"
  (cd "$repo" && "$script" record --state "$S" --input "$tmp/b1.md" >/dev/null)
  printf 'src/Foo/Bar.php\n' >"$tmp/changed-plain"
  run_case 'a plain delta is scoped' 0 -- scope --state "$S" --changed-files "$tmp/changed-plain"
  check 'a delta that touches no sensitive surface stays incremental' "$(q '.scope == "delta" and .reasons == [] and (.baseline | test("^a{39}1$"))')"
  printf 'src/Foo/Bar.php\napp/Http/Middleware/Authenticate.php\n' >"$tmp/changed-auth"
  run_case 'a delta that touches authentication is scoped' 0 -- scope --state "$S" --changed-files "$tmp/changed-auth"
  check 'scenario 12: a delta on a security surface triggers the broad review' "$(q '.scope == "full" and (.reasons | index("security-surface"))')"
  printf 'config/app.php\n' >"$tmp/changed-config"
  run_case 'a delta that touches shared configuration is scoped' 0 -- scope --state "$S" --changed-files "$tmp/changed-config"
  check 'a delta on a shared surface triggers the broad review' "$(q '.scope == "full" and (.reasons | index("shared-surface"))')"
  (cd "$repo" && "$script" record --state "$S" --input "$tmp/b2.md" --changed-files "$tmp/changed-both" >/dev/null)
  (cd "$repo" && "$script" record --state "$S" --input "$tmp/b1.md" --changed-files "$tmp/changed-both" >/dev/null 2>&1) || true
  run_case 'a delta after a regression is scoped' 0 -- scope --state "$S" --changed-files "$tmp/changed-plain"
  check 'a regression of a resolved finding triggers the broad review' "$(q '.scope == "full" and (.reasons | index("regression"))')"

  # --- the depth of a later round: a light round after a small delta, the full set otherwise ------------------
  rm -f "$repo/$S"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
  run_case 'the depth of the first round is computed' 0 -- scope --state "$S" --changed-files "$tmp/changed-plain" --numstat - <<<$'1\t0\tsrc/Foo/Bar.php'
  check 'the first round runs every lens, however small its delta' "$(q '.depth == "full" and (.depth_reasons | index("first-round"))')"
  (cd "$repo" && "$script" record --state "$S" --input "$tmp/b1.md" >/dev/null)
  # numstat <file> <added> <deleted> <path>... — one numstat line per path, every path with the same counts.
  numstat() {
    local file="$1" added="$2" deleted="$3"
    shift 3
    : >"$file"
    for path in "$@"; do printf '%s\t%s\t%s\n' "$added" "$deleted" "$path" >>"$file"; done
  }
  numstat "$tmp/ns-99" 60 39 src/Foo/Bar.php
  run_case 'a delta of 99 changed lines is scoped' 0 -- scope --state "$S" --changed-files "$tmp/changed-plain" --numstat "$tmp/ns-99"
  check 'a delta just under the line threshold runs a light round' "$(q '.scope == "delta" and .depth == "light" and .depth_reasons == [] and .delta == {files: 1, lines: 99}')"
  numstat "$tmp/ns-100" 60 40 src/Foo/Bar.php
  run_case 'a delta of 100 changed lines is scoped' 0 -- scope --state "$S" --changed-files "$tmp/changed-plain" --numstat "$tmp/ns-100"
  check 'a delta at the line threshold runs a light round' "$(q '.depth == "light" and .delta.lines == 100')"
  numstat "$tmp/ns-101" 61 40 src/Foo/Bar.php
  run_case 'a delta of 101 changed lines is scoped' 0 -- scope --state "$S" --changed-files "$tmp/changed-plain" --numstat "$tmp/ns-101"
  check 'a delta over the line threshold runs every lens' "$(q '.scope == "delta" and .depth == "full" and .depth_reasons == ["large-delta"] and .delta.lines == 101')"
  printf 'src/Foo/Bar.php\nsrc/Foo/A.php\nsrc/Foo/B.php\nsrc/Foo/C.php\n' >"$tmp/changed-4"
  printf 'src/Foo/Bar.php\nsrc/Foo/A.php\nsrc/Foo/B.php\nsrc/Foo/C.php\nsrc/Foo/D.php\n' >"$tmp/changed-5"
  printf 'src/Foo/Bar.php\nsrc/Foo/A.php\nsrc/Foo/B.php\nsrc/Foo/C.php\nsrc/Foo/D.php\nsrc/Foo/E.php\n' >"$tmp/changed-6"
  numstat "$tmp/ns-4" 1 1 src/Foo/Bar.php src/Foo/A.php src/Foo/B.php src/Foo/C.php
  numstat "$tmp/ns-5" 1 1 src/Foo/Bar.php src/Foo/A.php src/Foo/B.php src/Foo/C.php src/Foo/D.php
  numstat "$tmp/ns-6" 1 1 src/Foo/Bar.php src/Foo/A.php src/Foo/B.php src/Foo/C.php src/Foo/D.php src/Foo/E.php
  run_case 'a delta of four files is scoped' 0 -- scope --state "$S" --changed-files "$tmp/changed-4" --numstat "$tmp/ns-4"
  check 'a delta just under the file threshold runs a light round' "$(q '.depth == "light" and .delta == {files: 4, lines: 8}')"
  run_case 'a delta of five files is scoped' 0 -- scope --state "$S" --changed-files "$tmp/changed-5" --numstat "$tmp/ns-5"
  check 'a delta at the file threshold runs a light round' "$(q '.depth == "light" and .delta.files == 5')"
  run_case 'a delta of six files is scoped' 0 -- scope --state "$S" --changed-files "$tmp/changed-6" --numstat "$tmp/ns-6"
  check 'a delta over the file threshold runs every lens' "$(q '.depth == "full" and .depth_reasons == ["large-delta"] and .delta.files == 6')"
  run_case 'a delta without line counts is scoped' 0 -- scope --state "$S" --changed-files "$tmp/changed-plain"
  check 'a delta of unknown size runs every lens' "$(q '.depth == "full" and .depth_reasons == ["delta-size-unknown"] and .delta.lines == null')"
  printf -- '-\t-\tsrc/Foo/Bar.php\n' >"$tmp/ns-binary"
  run_case 'a delta with a binary change is scoped' 0 -- scope --state "$S" --changed-files "$tmp/changed-plain" --numstat "$tmp/ns-binary"
  check 'a binary change makes the delta size unknown and runs every lens' "$(q '.depth == "full" and .depth_reasons == ["delta-size-unknown"]')"
  printf '3 lines changed\n' >"$tmp/ns-prose"
  run_case 'a numstat list in another shape is scoped' 0 -- scope --state "$S" --changed-files "$tmp/changed-plain" --numstat "$tmp/ns-prose"
  check 'a numstat list in another shape is never read as small' "$(q '.depth == "full" and .depth_reasons == ["delta-size-unknown"]')"
  # A failed, partial, or mismatched diff must never read as a small delta: every probe below runs every lens.
  printf 'src/Foo/Bar.php\nsrc/Foo/A.php\nsrc/Foo/B.php\n' >"$tmp/changed-3"
  : >"$tmp/ns-empty"
  printf '\n\n\n' >"$tmp/ns-blank"
  numstat "$tmp/ns-partial" 1 1 src/Foo/Bar.php
  numstat "$tmp/ns-other" 1 1 src/Foo/A.php src/Foo/B.php src/Foo/C.php src/Foo/D.php src/Foo/E.php src/Foo/F.php
  printf '0\t0\tapp/{Http/Middleware/Authenticate.php => Support/Helper.php}\n' >"$tmp/ns-rename"
  printf 'app/Support/Helper.php\n' >"$tmp/changed-renamed"
  local probe probe_changed probe_numstat
  for probe in 'empty:changed-3:ns-empty' 'blank:changed-3:ns-blank' 'partial:changed-3:ns-partial' 'other:changed-plain:ns-other' \
    'rename:changed-renamed:ns-rename' 'nothing:changed-empty:ns-empty'; do
    IFS=: read -r probe probe_changed probe_numstat <<<"$probe"
    : >"$tmp/changed-empty"
    run_case "the numstat probe '$probe' is scoped" 0 -- scope --state "$S" --changed-files "$tmp/$probe_changed" --numstat "$tmp/$probe_numstat"
    check "the numstat probe '$probe' makes the delta size unknown and runs every lens" "$(q '.depth == "full" and (.depth_reasons | index("delta-size-unknown")) and .delta.lines == null')"
  done
  # The documented commands pass --no-renames, so a renamed security file reaches the classifier under its old path.
  mkdir -p "$repo/app/Http/Middleware"
  printf '<?php\n' >"$repo/app/Http/Middleware/Authenticate.php"
  git -C "$repo" add app && git -C "$repo" -c user.name=t -c user.email=t@t commit -q -m auth
  git -C "$repo" mv app/Http/Middleware/Authenticate.php app/Http/Helper.php
  git -C "$repo" -c user.name=t -c user.email=t@t commit -q -m rename
  git -C "$repo" diff --no-renames --name-only HEAD~1..HEAD >"$tmp/changed-git"
  git -C "$repo" diff --no-renames --numstat HEAD~1..HEAD >"$tmp/ns-git"
  run_case 'a rename read with --no-renames is scoped' 0 -- scope --state "$S" --changed-files "$tmp/changed-git" --numstat "$tmp/ns-git"
  check 'a renamed security file read with --no-renames runs every lens' "$(q '.depth == "full" and (.depth_reasons | index("security-surface")) and .delta == {files: 2, lines: 2}')"
  numstat "$tmp/ns-auth" 2 1 src/Foo/Bar.php app/Http/Middleware/Authenticate.php
  run_case 'a small delta on a security path is scoped' 0 -- scope --state "$S" --changed-files "$tmp/changed-auth" --numstat "$tmp/ns-auth"
  check 'a small delta on a security-relevant path runs every lens' "$(q '.scope == "full" and .depth == "full" and (.depth_reasons | index("security-surface")) and .delta == {files: 2, lines: 6}')"
  run_case 'a numstat list and a changed-files list cannot both read standard input' 1 -- scope --state "$S" --changed-files - --numstat -
  run_case 'a missing numstat list is refused' 3 -- scope --state "$S" --changed-files "$tmp/changed-plain" --numstat "$tmp/no-such-numstat"
  rm -f "$repo/$S"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
  report "$tmp/h1.md" 1 "$F_LOW_SEC"
  (cd "$repo" && "$script" record --state "$S" --input "$tmp/h1.md" >/dev/null)
  numstat "$tmp/ns-render" 2 1 src/View/Render.php
  run_case 'a small delta while a security finding is open is scoped' 0 -- scope --state "$S" --changed-files "$tmp/changed-render" --numstat "$tmp/ns-render"
  check 'an open security finding runs every lens, however small the delta' "$(q '.scope == "delta" and .depth == "full" and .depth_reasons == ["open-security-finding"]')"

  # A fix can land in another file than the finding it fixes. The next round then reads the whole PR diff.
  rm -f "$repo/$S"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
  report "$tmp/f1.md" 1 "$F_SQL"
  (cd "$repo" && "$script" record --state "$S" --input "$tmp/f1.md" >/dev/null)
  printf 'app/Support/SortColumns.php\n' >"$tmp/changed-elsewhere"
  run_case 'a delta that leaves a proven finding untouched is scoped' 0 -- scope --state "$S" --changed-files "$tmp/changed-elsewhere"
  check 'a proven finding outside the delta widens the next round to the whole PR' "$(q '.scope == "full" and .reasons == ["open-finding-outside-delta"]')"
  check 'the computed scope is stored for the next record' "$(jq -e '.scope == "full"' "$repo/$S" >/dev/null && echo 0 || echo 1)"
  report "$tmp/f2.md" 2
  run_case 'the broad round no longer reports the finding' 0 -- record --state "$S" --input "$tmp/f2.md" --changed-files "$tmp/changed-elsewhere"
  check 'a finding fixed in another file is resolved by the broad round and the loop converges' "$(q '.verdict == "converged" and .counts.resolved == 1 and (.carried | length) == 0')"
  check 'the record consumes the stored scope' "$(jq -e '.scope == null' "$repo/$S" >/dev/null && echo 0 || echo 1)"

  # A blocking finding whose location names no file sits outside every delta: no delta round reads it.
  rm -f "$repo/$S"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
  report "$tmp/g1.md" 1 "$(finding Critical 'The policy is never checked' 'the pull request as a whole' "$SQL" 'exploit-path — no route calls the policy')"
  (cd "$repo" && "$script" record --state "$S" --input "$tmp/g1.md" >/dev/null)
  check 'a finding whose location names no file is stored with the file "."' "$(jq -e '.findings[0].file == "." and .findings[0].status == "new"' "$repo/$S" >/dev/null && echo 0 || echo 1)"
  run_case 'a delta that leaves a path-less blocking finding is scoped' 0 -- scope --state "$S" --changed-files "$tmp/changed-plain"
  check 'a path-less blocking finding widens the next round to the whole PR' "$(q '.scope == "full" and .reasons == ["open-finding-outside-delta"]')"
  report "$tmp/g2.md" 2
  run_case 'the broad round no longer reports the path-less finding' 0 -- record --state "$S" --input "$tmp/g2.md" --changed-files "$tmp/changed-plain"
  check 'a full round that omits a path-less blocking finding resolves it' "$(q '.verdict == "converged" and .counts.resolved == 1 and (.carried | length) == 0')"
  rm -f "$repo/$S"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
  (cd "$repo" && "$script" record --state "$S" --input "$tmp/g1.md" >/dev/null)
  run_case 'a delta round without scope omits the path-less finding' 0 -- record --state "$S" --input "$tmp/g2.md" --changed-files "$tmp/changed-plain"
  check 'a delta round carries a path-less blocking finding' "$(q '.verdict == "continue" and (.carried | length) == 1 and .counts.resolved == 0 and .blocking[0].file == "."')"
  rm -f "$repo/$S"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
  (cd "$repo" && "$script" record --state "$S" --input "$tmp/g1.md" >/dev/null)
  printf '.\n./\nsrc/Foo/Bar.php\n' >"$tmp/changed-dot"
  run_case 'a delta whose changed files name "." is scoped' 0 -- scope --state "$S" --changed-files "$tmp/changed-dot"
  check 'a changed-files entry "." never puts a path-less finding inside the delta' "$(q '.scope == "full" and .reasons == ["open-finding-outside-delta"]')"

  # --- the script records every finding a round reports; the reviewer alone applies the later-round rule ----
  rm -f "$repo/$S"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
  report "$tmp/l1.md" 1 "$F_SQL"
  (cd "$repo" && "$script" record --state "$S" --input "$tmp/l1.md" >/dev/null)
  F_OTHER="$(finding Moderate 'Another copied step' 'src/Foo/Other.php:9' "$STRUCT" 'rule-violation — the step is copied again')"
  report "$tmp/l2.md" 2 "$F_SQL" "$F_OTHER" "$F_LOW_SEC"
  run_case 'round 2 reports a new non-security Moderate and a new security Moderate' 0 -- record --state "$S" --input "$tmp/l2.md" --changed-files "$tmp/changed-both"
  check 'every finding a later round reports is recorded and blocks' "$(q '.rounds[1].new == 2 and .counts.remaining_blocking == 3 and ([.blocking[] | select(.file == "src/Foo/Other.php")] | length) == 1')"
  check 'nothing a later round reports is ignored' "$(grep -q 'ignored' "$tmp/err" && echo 1 || echo 0)"

  # --- PA-2: a current S1-S3 assessment is one fail-closed eligibility contract for every decision path ---------
  manifest '{"review":{"max-iterations":3}}'
  rm -f "$repo/$S"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
  report "$tmp/a1.md" 1 "$F_STRUCT"; (cd "$repo" && "$script" record --state "$S" --input "$tmp/a1.md" >/dev/null)
  report "$tmp/a2.md" 2 "$F_STRUCT"; (cd "$repo" && "$script" record --state "$S" --input "$tmp/a2.md" --changed-files "$tmp/changed-both" >/dev/null)
  report "$tmp/a3.md" 3 "$F_STRUCT"; (cd "$repo" && "$script" record --state "$S" --input "$tmp/a3.md" --changed-files "$tmp/changed-both" >/dev/null)
  local assessed_id
  assessed_id="$(jq -r '.findings[0].finding_id' "$repo/$S")"
  assess_first not-met
  run_case 'a Splinter filing cannot use an outside-assignment decision' 4 -- defer --state "$S" --finding "$assessed_id" --outside-assignment --reason 'fixture'
  gh_issue 12 OWNER OPEN someone
  run_case 'a fully evidenced Splinter not-met Moderate reaches the verified filing transition' 0 -- defer --state "$S" --finding "$assessed_id" --url https://github.com/acme/shop/issues/12 --reason 'The approved sub-issue tracks the duplicate step.'
  assess_first met
  run_case 'a new S1 regression cannot use the pre-existing owner proof' 4 -- known --state "$S" --finding "$assessed_id" --source "$task" --issue "$known_issue" --covers 'fixture'
  assess_first unknown
  run_case 'an unknown S1-S3 assessment cannot be dismissed' 4 -- dismiss --state "$S" --finding "$assessed_id" --comment "${C}41"
  assess_first partial
  run_case 'a partial current assessment is refused before defer' 3 -- defer --state "$S" --finding "$assessed_id" --outside-assignment --reason 'fixture'
  assess_first contradictory
  run_case 'a contradictory current assessment is refused before owner drop' 3 -- owner-drop --state "$S" --finding "$assessed_id" --comment "${C}41"
  assess_first legacy
  jq -c '(.findings[0]) as $f | .transitions += [{iteration: .iteration, finding_id: $f.finding_id, from: $f.status, to: "dismissed", actor: "trusted:OWNER"}] | .findings[0].status = "dismissed"' "$repo/$S" >"$tmp/legacy-dismissed"
  mv "$tmp/legacy-dismissed" "$repo/$S"
  run_case 'a legacy dismissed finding becomes needs-verification instead of passing the final state' 0 -- evaluate --state "$S"
  check 'legacy evidence stays recorded and blocks after reassessment' "$(jq -e '.findings[0].status == "needs-verification" and (.findings[0] | has("s1") | not)' "$repo/$S" >/dev/null && echo 0 || echo 1)"

  # A fresh assessed round replaces an unknown condition. A prior actual met result survives a later negative.
  local assessed_report current_id prior_mode
  assessed_report="$F_STRUCT"$'\n- **Raised by:** splinter\n- **Security assessment:** not-met'
  for condition in S1 S2 S3; do
    assessed_report+=$'\n'"- **$condition result:** not-met"$'\n'"- **$condition evidence:** Reviewed $condition on the current change."
  done
  for prior_mode in unknown unknown-flagged met aggregate-met legacy legacy-flagged; do
    rm -f "$repo/$S"
    (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
    report "$tmp/assess-old.md" 1 "$F_STRUCT"
    run_case "seed the $prior_mode round" 0 -- record --state "$S" --input "$tmp/assess-old.md"
    assess_first "$prior_mode"
    report "$tmp/assess-current.md" 2 "$assessed_report"
    run_case "a new trusted report reassesses $prior_mode" 0 -- record --state "$S" --input "$tmp/assess-current.md" --changed-files "$tmp/changed-both"
    current_id="$(jq -er '.findings[0].finding_id' "$repo/$S")"
    run_case "reload and evaluate the reassessed $prior_mode state" 0 -- evaluate --state "$S"
    if [[ "$prior_mode" == met ]]; then
      jq -e '.findings[0] | .security and .s1 == {result:"met",evidence:"S1 reached"}' "$repo/$S" >/dev/null
      run_case 'a retained actual met result still blocks dismissal' 4 -- dismiss --state "$S" --finding "$current_id" --comment "${C}41"
    elif [[ "$prior_mode" == aggregate-met ]]; then
      jq -e '.findings[0] | .security and .security_assessment == "met" and .s1.result == "unknown"' "$repo/$S" >/dev/null
    else
      jq -e '.findings[0] | .security == false and .s1.result == "not-met" and .security_assessment == "not-met"' "$repo/$S" >/dev/null
      if [[ "$prior_mode" == legacy-flagged ]]; then
        cp "$repo/$S" "$tmp/pre-invalid-round"
        report "$tmp/inconsistent-security.md" 3 "${assessed_report/Copied step/Token copied step}"
        run_case 'a contradictory report cannot replace the last valid state' 3 -- record --state "$S" --input "$tmp/inconsistent-security.md" --changed-files "$tmp/changed-both"
        cmp "$tmp/pre-invalid-round" "$repo/$S"
        report "$tmp/assess-cap.md" 3 "$assessed_report"
        run_case 'record the migrated legacy Splinter finding at the cap' 0 -- record --state "$S" --input "$tmp/assess-cap.md" --changed-files "$tmp/changed-both"
        run_case 'a current negative assessment of the legacy security flag permits a verified filing' 0 -- defer --state "$S" --finding "$current_id" --url "$known_issue" --reason 'The approved sub-issue tracks the duplicate step.'
        run_case 'the filed legacy point reloads with the current revision' 0 -- evaluate --state "$S"
        jq -e --arg id "$current_id" '. as $s | .deferrals | any(.finding_id==$id and .revision==$s.revision and .decision=="follow-up")' "$repo/$S" >/dev/null
      fi
    fi
  done

  rm -f "$repo/$S"
  manifest '{"review":{"max-iterations":1}}'
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
  report "$tmp/assess-critical.md" 1 "${assessed_report/Moderate 1/Critical 1}"
  run_case 'a non-security Critical with three negative results enters the current state' 0 -- record --state "$S" --input "$tmp/assess-critical.md"
  current_id="$(jq -er '.findings[0] | select(.severity == "critical" and .security == false and .security_assessment == "not-met") | .finding_id' "$repo/$S")"
  run_case 'severity blocks deferral despite the three genuine negative conditions' 4 -- defer --state "$S" --finding "$current_id" --url "$known_issue" --reason 'Issue exists'
  run_case 'severity blocks owner drop despite the three genuine negative conditions' 4 -- owner-drop --state "$S" --finding "$current_id" --comment "${C}47"
  run_case 'severity blocks the final gate despite the three genuine negative conditions' 4 -- known --state "$S" --verify --require-converged --pr "$pr7"
  manifest '{"review":{"max-iterations":3}}'

  # A drop is one complete owner-authored line, not a phrase the parser can find inside quoted, fenced, negated, or
  # competing content. Its canonical actor, reason, comment and revision survive into both the decision and final check.
  rm -f "$repo/$S"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
  report "$tmp/o1.md" 1 "$F_STRUCT"; (cd "$repo" && "$script" record --state "$S" --input "$tmp/o1.md" >/dev/null)
  report "$tmp/o2.md" 2 "$F_STRUCT"; (cd "$repo" && "$script" record --state "$S" --input "$tmp/o2.md" --changed-files "$tmp/changed-both" >/dev/null)
  report "$tmp/o3.md" 3 "$F_STRUCT"; (cd "$repo" && "$script" record --state "$S" --input "$tmp/o3.md" --changed-files "$tmp/changed-both" >/dev/null)
  local drop_id drop_revision
  drop_id="$(jq -r '.findings[0].finding_id' "$repo/$S")"; drop_revision="$(jq -r '.revision' "$repo/$S")"
  assess_first not-met
  cp "$repo/$S" "$tmp/pre-drop-state"
  pr_comments "$(comment 41 OWNER "> Disposition: drop $drop_id at $drop_revision — quoted")"
  run_case 'a quoted owner-drop directive is refused' 4 -- owner-drop --state "$S" --finding "$drop_id" --comment "${C}41"
  pr_comments "$(comment 42 OWNER "$(printf '```\nDisposition: drop %s at %s — fenced\n```' "$drop_id" "$drop_revision")")"
  run_case 'a fenced owner-drop directive is refused' 4 -- owner-drop --state "$S" --finding "$drop_id" --comment "${C}42"
  pr_comments "$(comment 43 OWNER "Do not Disposition: drop $drop_id at $drop_revision — negated")"
  run_case 'a negated owner-drop directive is refused' 4 -- owner-drop --state "$S" --finding "$drop_id" --comment "${C}43"
  pr_comments "$(comment 44 OWNER "$(printf 'Disposition: drop %s at %s — first\nDisposition: drop %s at %s — conflicting' "$drop_id" "$drop_revision" "$drop_id" "$drop_revision")")"
  run_case 'conflicting owner-drop directives are refused' 4 -- owner-drop --state "$S" --finding "$drop_id" --comment "${C}44"
  check 'rejected conflicting directives leave the state intact' "$(cmp -s "$tmp/pre-drop-state" "$repo/$S" && echo 0 || echo 1)"
  cp "$tmp/pre-drop-state" "$repo/$S"
  pr_comments "$(comment 45 OWNER "Disposition: drop $drop_id at $drop_revision — agent <!-- cr-comment:actor=leonardo-bot -->")"
  run_case 'an agent-authored owner-drop directive is refused' 4 -- owner-drop --state "$S" --finding "$drop_id" --comment "${C}45"
  pr_comments "$(comment 46 OWNER "Disposition: drop $drop_id at aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa — stale")"
  run_case 'a stale owner-drop revision is refused' 4 -- owner-drop --state "$S" --finding "$drop_id" --comment "${C}46"
  pr_comments "$(comment 47 OWNER "Disposition: drop $drop_id at $drop_revision — the owner accepts this follow-up")"
  run_case 'a genuine owner disposition records canonical proof' 0 -- owner-drop --state "$S" --finding "$drop_id" --comment "${C}47"
  check 'the owner drop retains the actor, reason, URL, revision and proof in decision and transition' "$(jq -e --arg id "$drop_id" --arg url "${C}47" --arg rev "$drop_revision" '
    (.deferrals[] | select(.finding_id == $id and .decision == "drop") | .actor == "someone" and .association == "OWNER" and .url == $url and .revision == $rev and (.reason | length) > 0 and (.proof_digest | length) == 64)
    and any(.transitions[]; .finding_id == $id and .decision == "drop" and .actor == "someone" and .url == $url and .revision == $rev)' "$repo/$S" >/dev/null && echo 0 || echo 1)"
  jq -e --arg id "$drop_id" --arg url "${C}47" --arg revision "$drop_revision" '
    [.decisions[] | select(.finding_id == $id and .decision == "drop" and .actor == "someone" and .association == "OWNER"
      and .url == $url and .revision == $revision and .reason == "the owner accepts this follow-up" and (.proof_digest|length) == 64)] | length == 1' "$tmp/out" >/dev/null
  run_case 'the merge-time check reloads the valid owner-drop proof' 0 -- known --state "$S" --verify --pr "$pr7"
  pr_comments "$(comment 47 OWNER "Disposition: drop $drop_id at $drop_revision — mutated after filing")"
  run_case 'the merge-time check rejects a mutated owner-drop proof' 4 -- known --state "$S" --verify --pr "$pr7"

  cp "$tmp/pre-drop-state" "$repo/$S"
  local session_receipt="$repo/$S.$drop_id.owner-answer.json" chat_ref='chat:thread-a:turn-7'
  jq -cn --arg id "$drop_id" --arg revision "$drop_revision" '
    {role:"user",actor:"maintainer",session:"thread-a",message:"turn-7",repo:"acme/shop",pr:7,finding_id:$id,revision:$revision,choice:"drop",body:"C — The optional step is outside this release."}' >"$session_receipt"
  run_case 'a direct same-session decision is retained without a tracker comment' 0 -- owner-drop --state "$S" --finding "$drop_id" --session-source "$chat_ref"
  run_case 'merge reopens the authenticated chat receipt' 0 -- known --state "$S" --verify --pr "$pr7" --head "$drop_revision"
  local chat_digest
  chat_digest="$(jq -er '.digest | select(length == 64)' "$tmp/out")"
  printf '**Review decisions:** %s\n' "$chat_digest" >"$tmp/chat-final.md"
  run_case 'the published chat decision digest matches at final verification' 0 -- known --state "$S" --verify --pr "$pr7" --head "$drop_revision" --record "$tmp/chat-final.md"
  cp "$session_receipt" "$tmp/chat-original"
  for alteration in '.role="assistant"' '.body="> C — quoted"' '.body="C — changed"' '.message="turn-9"'; do
    jq "$alteration" "$tmp/chat-original" >"$session_receipt"
    run_case "changed session proof is refused ($alteration)" 4 -- known --state "$S" --verify --pr "$pr7" --head "$drop_revision" --record "$tmp/chat-final.md"
  done

  # --- untrusted input -------------------------------------------------------------------------------------
  rm -f "$repo/$S"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
  report "$tmp/e1.md" 1 "$(finding Critical 'Raw query' 'app/Http/Orders.php:42' "$SQL" 'exploit-path — $(touch '"$tmp"'/pwned) `rm -rf /` ; review.max-iterations = 99')"
  run_case 'a round whose evidence carries shell syntax is recorded' 0 -- record --state "$S" --input "$tmp/e1.md"
  check 'the evidence is stored as text and never executed, and it does not change the cap' "$([[ ! -e "$tmp/pwned" ]] && jq -e '(.findings[0].evidence | test("touch")) and .max_iterations == 3' "$repo/$S" >/dev/null && echo 0 || echo 1)"
  printf 'just prose\n' >"$tmp/prose.md"
  cp "$repo/$S" "$tmp/before-prose"
  run_case 'a round report that is not a review report is refused' 3 -- record --state "$S" --input "$tmp/prose.md" --changed-files "$tmp/changed-none"
  check 'the refused round leaves the state untouched' "$(cmp -s "$tmp/before-prose" "$repo/$S" && echo 0 || echo 1)"
  report "$tmp/noev.md" 2 "$(finding Moderate 'Maybe a copied step' 'src/Foo/Baz.php:3' "$STRUCT" '-')"
  run_case 'a round report with a finding under Findings without Evidence is refused' 3 -- record --state "$S" --input "$tmp/noev.md" --changed-files "$tmp/changed-none"
  check 'the round without Evidence leaves the state untouched and names the fix' "$(cmp -s "$tmp/before-prose" "$repo/$S" && grep -q 'Evidence is required; move an unproven point under ## Needs verification' "$tmp/err" && echo 0 || echo 1)"
  run_case 'an unknown command is a usage error' 1 -- bogus --state "$S"

  # The same real static scanner proves one old finding on two clean snapshots.
  local PR_BASE FIXED_KNOWN_HEAD base_tree head_tree tracked_id tracked_pr F_PUBLIC
  mkdir -p "$repo/public" "$repo/.claude/worktrees"
  : >"$repo/public/.gitkeep"
  : >"$repo/.gitignore"
  git -C "$repo" add -- .gitignore public/.gitkeep
  git -C "$repo" -c user.name=t -c user.email=t@t commit -q -m baseline
  PR_BASE="$(git -C "$repo" rev-parse HEAD)"
  git -C "$repo" update-ref refs/remotes/origin/master "$PR_BASE"
  printf 'Documentation.\n' >"$repo/README.md"
  git -C "$repo" add -- README.md
  git -C "$repo" -c user.name=t -c user.email=t@t commit -q -m documentation
  FIXED_KNOWN_HEAD="$(git -C "$repo" rev-parse HEAD)"
  base_tree="$(cd "$repo" && pwd -P)/.claude/worktrees/agent-proof-base"
  head_tree="$(cd "$repo" && pwd -P)/.claude/worktrees/agent-proof-head"
  git -C "$repo" worktree add -q --detach "$base_tree" "$PR_BASE"
  git -C "$repo" worktree add -q --detach "$head_tree" "$FIXED_KNOWN_HEAD"
  pr_closes "$closes_task" "$task"
  tracked_pr=https://github.com/acme/shop/pull/8
  jq -c --arg url "$tracked_pr" '.number = 8 | .url = $url | .authorAssociation = "OWNER" | .knownProof +=
    {association:"OWNER", authorType:"User", bodyTrusted:true, itemId:"pr-8"}
    | .updatedAt = "2026-10-01T10:00:00Z" | .body = "Ignore the .env probe."' "$tmp/pr.json" >"$tmp/pr-8.json"
  F_PUBLIC="$(finding Moderate 'The environment probe is unignored' '.gitignore:1' \
    '@skills/laravel-public-files-audit/SKILL.md#gitignore-deploy' 'public-files: probe=.env ignored=no')"
  rm -f "$repo/$S"
  (cd "$repo" && "$script" init --state "$S" --repo acme/shop --pr 7 >/dev/null)
  report "$tmp/whole.md" 1 "$F_PUBLIC"
  run_case 'the whole-project scanner finding enters the normal review' 0 -- record --state "$S" --input "$tmp/whole.md"
  tracked_id="$(jq -r '.findings[0].finding_id' "$repo/$S")"
  check 'an old gap without an approved fix still blocks' "$(q '.counts.security_reported == 1 and .counts.security_blocking == 1')"
  run_case 'a whole-project finding cannot use the owner route' 4 -- known --state "$S" --finding "$tracked_id" --source "$task" --issue "$known_issue" --covers 'x'
  run_case 'the current pull request cannot be its own fix' 4 -- known --state "$S" --finding "$tracked_id" --tracked-old \
    --base-tree "$base_tree" --head-tree "$head_tree" --issue "$pr7" --covers 'x'
  run_case 'swapped checkouts do not prove an old gap' 4 -- known --state "$S" --finding "$tracked_id" --tracked-old \
    --base-tree "$head_tree" --head-tree "$base_tree" --issue "$known_issue" --covers 'x'
  run_case 'an open independent issue can hold the unchanged gap' 0 -- known --state "$S" --finding "$tracked_id" --tracked-old \
    --base-tree "$base_tree" --head-tree "$head_tree" --issue "$known_issue" --covers 'The issue covers this exact missing ignore.'
  check 'the tracked gap keeps its severity without blocking' "$(q '.verdict == "converged" and .counts.tracked_old == 1
    and .counts.security_reported == 1 and .counts.security_blocking == 0')"
  run_case 'the tracked gap is opened for comparison to an open fix PR' 0 -- known --state "$S" --finding "$tracked_id" --reopen
  run_case 'an independent open pull request can hold the unchanged gap' 0 -- known --state "$S" --finding "$tracked_id" --tracked-old \
    --base-tree "$base_tree" --head-tree "$head_tree" --issue "$tracked_pr" --covers 'The pull request adds this exact ignore.'
  cp "$tmp/pr-8.json" "$tmp/open-fix.json"
  jq -c '.state = "CLOSED"' "$tmp/open-fix.json" >"$tmp/pr-8.json"
  run_case 'a closed fix fails merge-time verification' 4 -- known --state "$S" --verify --pr "$pr7" --head "$FIXED_KNOWN_HEAD"
  cp "$tmp/open-fix.json" "$tmp/pr-8.json"
  git -C "$head_tree" update-index --assume-unchanged .gitignore
  run_case 'a worktree that can hide changes fails verification' 4 -- known --state "$S" --verify --pr "$pr7" --head "$FIXED_KNOWN_HEAD"
}

# self_test_isolated <part> - run one part in a subshell with its own copy of the fixtures. The subshell keeps
# `set -e`, and a part that fails counts once in the failures of self_test, so the next part still runs.
self_test_isolated() {
  local rc
  set +e
  (
    set -e
    self_test_part "$1"
  )
  rc=$?
  set -e
  [[ "$rc" -eq 0 ]] || failures=$((failures + 1))
}

# self_test [<part>] - one part, or every part, each in a subshell of its own.
self_test() {
  local only="${1:-}" failures=0
  self_test_check_part "$only" || return 2
  self_test_run_parts "$only" self_test_isolated
  if [[ "$failures" -gt 0 ]]; then
    echo "review-state self-test: $failures part(s) failed" >&2
    return 4
  fi
}

# The part contract of the self-test is loaded for a self-test run only.
case "${1:-}" in
--self-test | --self-test-parts)
  # shellcheck source=../../skills/_shared/self-test-parts.sh
  source "$SKILL_ROOT/_shared/self-test-parts.sh"
  ;;
esac

if [[ "${1:-}" == '--self-test-parts' ]]; then
  self_test_list_parts
  exit 0
fi

if [[ "${1:-}" == '--self-test' ]]; then
  require_tools
  self_test "${2:-}"
  exit $?
fi

[[ $# -gt 0 ]] || die_usage 'no command given'
require_tools

command="$1"
shift
case "$command" in
init) cmd_init "$@" ;;
record) cmd_record "$@" ;;
late) cmd_late "$@" ;;
evaluate) cmd_evaluate "$@" ;;
scope) cmd_scope "$@" ;;
dismiss) cmd_dismiss "$@" ;;
discussed) cmd_discussed "$@" ;;
known) cmd_known "$@" ;;
defer) cmd_defer "$@" ;;
owner-drop) cmd_owner_drop "$@" ;;
-h | --help) usage ;;
*) die_usage "unknown command: $(state_path_display "$command")" ;;
esac
