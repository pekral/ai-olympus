---
description: Test one task's pull request against its assignment, prove that nothing else broke, then publish a test report or prepare the pull request for merge
argument-hint: [GitHub issue or pull request URL, or JIRA issue key or URL] [report|fix] [optional test data]
---

Use the shared directory supplied by direct skill entry when present. Otherwise bind `commands/_shared/` to `${CLAUDE_PLUGIN_ROOT}/commands/_shared/` for the native plugin, `.claude/command-support/_shared/` for Composer Claude, or `.codex/commands/_shared/` for project Codex. Retain that directory for every included protocol and helper.

**Installed copy check.** Before any other step, run `<commands>/_shared/check-install-current.sh` from the project root. A non-zero exit stops the command before it reads a workflow file: report the output and the repair command it names, and change nothing.

This session holds the `krang` role in test mode and never starts `krang` as a subagent, per
`@rules/compound-engineering/orchestration.md`
*Starting the orchestrator — the top-level role and the nested hand-over*. Run `commands/_shared/orchestration/test-assignment.inc` with these arguments:

$ARGUMENTS

The first argument is the source reference. If it is missing, or is not exactly one full GitHub
issue or pull-request URL or one JIRA issue key or URL, stop and ask for it. The optional second
argument is the mode: `report` (the default) or `fix`. Everything after the mode is test data the
user wants to see.

Follow the skill in full. Load the assignment and every comment, map every input that reaches the
changed behaviour, build a test matrix of real data, run the whole test suite and the gate on the
final head, check CI, and exercise the running application against the base branch.

In `report` mode, change nothing and publish one test report. In `fix` mode, add the missing tests
and fixes, then prepare the pull request for merge through `@skills/verify-merge-readiness/SKILL.md`.
Never merge. Publish every business decision, optimization, refactoring, and pre-existing problem
as a question in the `Decisions before merge` section instead of implementing it.

When the project forbids helper agents, this session starts no agent of any type. It performs every step itself, or stops and names a step it cannot perform, as `commands/_shared/orchestration/helper-agents.inc` states, and its report says whether helper agents were allowed.

For Codex, invoke `$test-assignment` with the same arguments.
The root session holds the `krang` role under the same section and spawns the registered specialists itself.
