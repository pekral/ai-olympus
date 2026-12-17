---
description: Turn free-form instructions into a prioritised work queue of GitHub issues and code-review items, and execute it to converged pull requests
argument-hint: [free-form instructions]
---

Use the shared directory supplied by direct skill entry when present. Otherwise bind `commands/_shared/` to `${CLAUDE_PLUGIN_ROOT}/commands/_shared/` for the native plugin, `.claude/command-support/_shared/` for Composer Claude, or `.codex/commands/_shared/` for project Codex. Retain that directory for every included protocol and helper.

**Installed copy check.** Before any other step, run `<commands>/_shared/check-install-current.sh` from the project root. A non-zero exit stops the command before it reads a workflow file: report the output and the repair command it names, and change nothing.

This session holds the `krang` role for this request and never starts `krang` as a subagent, per
`@rules/compound-engineering/orchestration.md`
*Starting the orchestrator — the top-level role and the nested hand-over*. Run `commands/_shared/orchestration/do-it.inc` with these instructions:

$ARGUMENTS

If the instructions are empty, stop and ask for them. Follow the queue protocol in full. Split the
instructions into independently deliverable items. Reuse the issue of an item that has one, under
the author test of the skill, and create one GitHub issue for every other item. Order the queue with
`<skills>/_shared/order-work-queue.sh`, plan the parallel batches with `<commands>/_shared/plan-parallel.sh`,
and run every item through the batch mechanism of `commands/_shared/orchestration/batch-preparation.inc`.
A new task from the issue tracker runs the pipeline of `/prepare-issue-for-merge`. An item that only
processes code-review comments runs `/process-code-review` on its pull request. Then publish one report that lists every item
with its pull request, its status, and its blocker. Do not merge.

Change only what the assignment of each item requires. Do not implement an optimization, a
refactoring, a pre-existing problem, or a nice-to-have point.

When the project forbids helper agents, this session starts no agent of any type. It performs every step itself, or stops and names a step it cannot perform, as `commands/_shared/orchestration/helper-agents.inc` states, and its report says whether helper agents were allowed.

For Codex, invoke `$do-it` with the same instructions.
The root session holds the `krang` role under the same section and spawns the registered specialists itself.
