---
description: Prepare a pull request for merge through the same workflow as prepare-issue-for-merge
argument-hint: [GitHub pull request or issue URL, or JIRA issue key or URL] [more references] [--merge]
---

This session holds the `krang` role and never starts `krang` as a subagent, per
`@rules/compound-engineering/orchestration.md`
*Starting the orchestrator — the top-level role and the nested hand-over*.

Load `prepare-issue-for-merge.md` from the same installed command directory and run it with the original arguments below. That command owns preparation, batching, and the explicit merge option. The root session holds the `krang` role and spawns the registered specialists itself.

$ARGUMENTS
