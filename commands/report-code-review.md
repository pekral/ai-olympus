---
description: Review one task's pull request and report the result to its tracker and GitHub. The pre-review gate can rebase a stale pull request or return a conflicting foreign pull request to its author.
argument-hint: [GitHub issue or pull request URL, JIRA issue key or URL, or Bugsnag error URL] [fresh]
---

Use the shared directory supplied by direct skill entry when present. Otherwise bind `commands/_shared/` to `${CLAUDE_PLUGIN_ROOT}/commands/_shared/` for the native plugin, `.claude/command-support/_shared/` for Composer Claude, or `.codex/commands/_shared/` for project Codex. Retain that directory for every included protocol and helper.

**Installed copy check.** Before any other step, run `<commands>/_shared/check-install-current.sh` from the project root. A non-zero exit stops the command before it reads a workflow file: report the output and the repair command it names, and change nothing.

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
publishing is: `leonardo` verifies the findings. `april` publishes the technical pull-request review and the
non-technical tracker report when the source names a tracker. Run that
mode with the reference, and with the fresh-review request when the user gave `fresh`, and nothing
else. Do not restate, shorten, or
extend those steps in the dispatch prompt: a step that this command and the agent definition state
differently makes the run follow the wrong one. When the workflow is missing from the resolved command-support directory, stop and
report it. Never perform a specialist's step in this session.

Step 1 of review-only mode applies `@skills/code-review/references/pre-review-branch-currentness.md` *User-facing command routes* before handing off any PR. This is the scoped exception for a rebase by the implementation agent, regardless of PR author, or the existing audited return of a conflicting foreign PR. The review itself consumes the admitted revision read-only.

The one exception is a project that forbids helper agents: then this session starts no agent and performs every step itself, or stops and names a step it cannot perform, as `commands/_shared/orchestration/helper-agents.inc` states.

For Codex, invoke the matching wrapper — `$code-review-github`, `$code-review-jira`, or
`$code-review-bugsnag` — with the same reference. The root session holds the `krang` role under
the same section and spawns the registered specialists itself.
