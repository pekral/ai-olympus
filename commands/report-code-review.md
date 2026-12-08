---
description: Review one task's pull request and report the result to its tracker and GitHub; only the pre-review currentness gate may return a conflicting foreign pull request to its author
argument-hint: [GitHub issue or pull request URL, JIRA issue key or URL, or Bugsnag error URL] [fresh]
---

Use the shared directory supplied by direct skill entry when present. Otherwise bind `commands/_shared/` to `${CLAUDE_PLUGIN_ROOT}/commands/_shared/` for the native plugin, `.claude/command-support/_shared/` for Composer Claude, or `.codex/commands/_shared/` for project Codex. Retain that directory for every included protocol and helper.

This session holds the `krang` role in review-only mode and never starts `krang` as a subagent, per
`@rules/compound-engineering/orchestration.md`
*Starting the orchestrator — the top-level role and the nested hand-over*. Ensure a code review of the task with this reference:

$ARGUMENTS

**Preparation completion.** When this command is invoked by the root session of merge
preparation, use `commands/_shared/orchestration/review-only-mode.inc` *Preparation completion*.
This handoff is private run state and is never a user argument.

If the reference is missing, or is not exactly one full GitHub issue or pull-request URL, one JIRA
issue key or URL, or one Bugsnag error URL, stop and ask for it. The one optional word after the
reference is `fresh`: it is the user's own request for a fresh review. Any other word after the
reference makes the request invalid: stop and ask for it.

When the operator requests both review and merge preparation for the same task, use *Combined review and preparation* before starting standalone review. Load that section from `commands/_shared/orchestration/verify-merge-readiness.inc` and return its result.

`commands/_shared/krang-workflow.inc` *Review-only mode — `/report-code-review`* is the one owner of this run. It
defines which agents run, in which order, what each one publishes, and what the run never does. The split of
publishing is: `leonardo` publishes the technical pull-request review, and `april` publishes the non-technical tracker
report once, after the review, when the source names a tracker. Run that
mode with the reference, and with the fresh-review request when the user gave `fresh`, and nothing
else. Do not restate, shorten, or
extend those steps in the dispatch prompt: a step that this command and the agent definition state
differently makes the run follow the wrong one. When the workflow is missing from the resolved command-support directory, stop and
report it. Never perform a specialist's step in this session.

Before handing a PR to the read-only review-only mode, apply `@skills/code-review/references/pre-review-branch-currentness.md` *User-facing command routes*. This is the only scoped exception to the command's no-change character: it can route an own PR through the implementation rebase path or return a verified conflicting foreign PR through the audited comment, confirmed assignment, and verified waiting-state transition. The read-only review primitive itself remains without writes.

The one exception is a project that forbids helper agents: then this session starts no agent and performs every step itself, or stops and names a step it cannot perform, as `commands/_shared/orchestration/helper-agents.inc` states.

For Codex, invoke the matching wrapper — `$code-review-github`, `$code-review-jira`, or
`$code-review-bugsnag` — with the same reference. The root session holds the `krang` role under
the same section and spawns the registered specialists itself.
