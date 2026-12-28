# review-trust.jq — the one definition of a trusted tracker comment that the shell helpers share.
#
# A jq module, never run on its own. A script loads it from its own directory with
# `jq -L "$HERE" 'include "review-trust"; …'`. It is program text this package ships; no comment, payload, or
# other input contributes to it. rules/code-review/general.md *Authorship trust* owns the trust value; this file
# only encodes it, per tracker, for the fields the deterministic loaders return.
#
# Review selection and report author verification live in ai-review-engine trusted-report.
# The comment predicates below are still shared by review-state and review-carry-forward.

# write_access — the input is a GitHub `authorAssociation` value. True only for an account with write access.
def write_access: . as $a | ["OWNER", "MEMBER", "COLLABORATOR"] | index([$a]) != null;

# agent_marker — the input is a comment body. True when it carries any `<namespace>:actor=` marker, which makes it
# agent output, never a trusted comment, whatever the namespace.
def agent_marker: type == "string" and test("[a-z][a-z0-9-]*:actor=");

# trusted_github_comment — the input is one GitHub loader comment, review submission, or line-anchored review
# comment. True when a write-access account wrote it and it carries no agent marker.
def trusted_github_comment:
  (.body | type) == "string" and (.body | agent_marker | not) and (.authorAssociation | write_access);

# trusted_jira_comment($actor; $assignee) — the input is one JIRA loader comment. True when it carries no agent
# marker and its author is the operator's account ($actor, the account ID ai-team jira-actor resolves) or the issue's
# assignee ($assignee, a display name: the weaker fallback rules/compound-engineering/tracker.md names).
# jira_summary — the retired byline of an older summary. A summary now carries the `cr-comment:actor=` marker, which agent_marker finds; this read-only test keeps the older ones machine output.
def jira_summary: type == "string" and (sub("^([ \\t\\u0000]*\\R)+"; "") | ltrimstr("🤖 ") | startswith("AI Olympus · "));

def jira_machine_output: agent_marker or jira_summary;

def trusted_jira_comment($actor; $assignee):
  (.body | type) == "string" and (.body | jira_machine_output | not)
  and ((($actor | type) == "string" and $actor != "" and .authorAccountId == $actor)
    or (($assignee | type) == "string" and $assignee != "" and .author == $assignee));

# Assignment candidates include the named product role and prefer Jira's stable assignee ID.
def jira_assignment_comment($actor; $product_owner; $assignee_id; $assignee):
  trusted_jira_comment($actor; (if $assignee_id == "" then $assignee else "" end))
  or ((.body | type) == "string" and (.body | jira_machine_output | not)
      and .authorAccountId != null and .authorAccountId != ""
      and (.authorAccountId == $product_owner or .authorAccountId == $assignee_id));

# This identifies a candidate for assignment review. The reviewer determines
# whether the text contains an explicit decision before applying it.
def jira_relayed_operator_note($actor; $digest):
  ($actor != "" and ($digest | test("^[a-f0-9]{16}$")))
  and .authorAccountId == $actor and (.body | type) == "string"
  and (.body | jira_summary | not)
  and (.body | [scan("([a-z][a-z0-9-]*):actor=") | .[0]] == ["operator-decision"])
  and (.body | split("\n") | map(select(test("\\S"))) | last // ""
       | test("^\\s*_?operator-decision:actor=" + $digest + "_?\\s*$"));

# Jira review summaries authenticate by account ID and the publisher's collapsed actor marker.
def trusted_jira_report($actor; $marker):
  ($actor != "" and ($marker | test("^[a-f0-9]{16}$")))
  and .authorAccountId == $actor and (.body | type) == "string"
  and (.body | split("\n") | any(test("^\\s*_?cr-comment:actor=" + $marker + "(?: lines=[a-f0-9,]+)?(?: head=[a-f0-9]+)?_?\\s*$")));
