# Documentation synchronization

`@skills/documentation-sync/SKILL.md` owns comparison and finding shape. This file owns only the existing review and implementation route.

## Pre-pull-request lens

When changed implementation can alter published documentation — public API or parameters, configuration/defaults, a CLI command, installation, or an executable example — the quality lens runs `documentation-sync` in `MODE=pre-pr`. Each implementation-backed missing, stale, or false claim is a Moderate finding on the changed implementation line, with the affected documentation path and suggested correction. Leonardo consolidates it, and the normal review loop sends an open Moderate to Donatello for repair in the same pull request. A documentation-only diff does not invent a finding without an implementation mismatch.

## Standalone documentation audit

**Trigger:** a trusted caller explicitly requests a standalone audit, or an operator's opted-in host scheduler starts the same request. The existing Krang route dispatches the implementer in `Documentation-only audit` mode with the default-branch base SHA and the exact existing documentation paths the trusted request names. That scope is independent of the findings JSON and is passed unchanged to the guard before any write or Draft creation. It creates no second orchestrator, CI job, provider client, or schedule.

The implementer runs `documentation-sync` in `MODE=standalone`. A clean report ends `No documentation changes` and opens no branch or pull request. For nonempty findings, it first runs the scope-only preflight:

```sh
<commands>/_shared/documentation-sync-guard.sh preflight --base <base SHA> --findings <private findings JSON> --scope <trusted existing docs path> [--scope <trusted existing docs path>] [--allow-new <trusted new docs path>]
```

- `status=repair` and `pr_action=none` permit only the requested scoped repair.
- `status=noop`, `status=refuse`, and `status=blocked` permit no write or PR.

After that repair, it runs the full final guard:

```sh
<commands>/_shared/documentation-sync-guard.sh final --base <base SHA> --findings <private findings JSON> --scope <trusted existing docs path> [--scope <trusted existing docs path>] [--allow-new <trusted new docs path>]
```

- Only `status=allow` and `pr_action=draft` from `final` permit one documentation-only Draft PR.
- A nonempty finding list with no repair remains blocked and opens no PR.

The audit never changes application code, configuration, CI, agent/rule/skill instructions, tests, or metadata; it never auto-merges. The guard accepts only regular human documentation and refuses instruction, rule, skill, agent, metadata, source, symlink, lexical-escape, and out-of-scope paths. A new documentation path requires exact trusted scope.
