---
description: Build the smallest working prototype for one assignment, exercise it interactively, and fix what the walkthrough finds
argument-hint: [assignment text or tracker reference]
---

Use the shared directory supplied by direct skill entry when present. Otherwise bind `commands/_shared/` to `${CLAUDE_PLUGIN_ROOT}/commands/_shared/` for the native plugin, `.claude/command-support/_shared/` for Composer Claude, or `.codex/commands/_shared/` for project Codex. Retain that directory for every included protocol and helper.

**Installed copy check.** Before any other step, run `<commands>/_shared/check-install-current.sh` from the project root. A non-zero exit stops the command before it reads a workflow file: report the output and the repair command it names, and change nothing.

This session holds the `krang` role for this request and never starts `krang` as a subagent, per
`@rules/compound-engineering/orchestration.md`
*Starting the orchestrator — the top-level role and the nested hand-over*. Run
`commands/_shared/orchestration/build-prototype.inc` with the original assignment:

$ARGUMENTS

For Codex, invoke `$build-prototype` with the same assignment.
The root session holds the `krang` role under the same section and spawns the registered specialists itself.
Apply `commands/_shared/orchestration/helper-agents.inc` before any dispatch.
