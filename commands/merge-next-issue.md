---
description: Resolve and merge one oldest unclaimed GitHub issue from the current repository
argument-hint: none
---

Use the shared directory supplied by direct skill entry when present. Otherwise bind `commands/_shared/` to `${CLAUDE_PLUGIN_ROOT}/commands/_shared/` for the native plugin, `.claude/command-support/_shared/` for Composer Claude, or `.codex/commands/_shared/` for project Codex. Retain that directory for every included protocol and helper.

This session holds the `krang` role for this request and never starts `krang` as a subagent, per `@rules/compound-engineering/orchestration.md`
*Starting the orchestrator — the top-level role and the nested hand-over*.

The command accepts no arguments. Run `commands/_shared/orchestration/merge-next-issue.inc` in full.

For Codex, invoke `$merge-next-issue`. The root session holds the `krang` role under the same section and spawns the registered specialists itself.
