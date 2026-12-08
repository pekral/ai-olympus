# Prepare-only mode — `/prepare-issue-for-merge`

Extracted from `commands/_shared/krang-workflow.inc` so the orchestrator does not carry it on every run. **Loading trigger:** the user invokes `/prepare-issue-for-merge <URL>`, `$verify-merge-readiness`, or asks in words to prepare an issue's pull request for merge without merging it. On every other run this file is not read.

## Prepare-only mode — `/prepare-issue-for-merge`

When the user invokes `/prepare-issue-for-merge <URL>`, `$verify-merge-readiness`, or explicitly
asks you to prepare a GitHub or JIRA issue's PR for merge without merging, follow
`@skills/verify-merge-readiness/SKILL.md` in full. This is a specialization of the end-to-end run,
not a second implementation of it.

- Resolve and gather the source as usual, then record `## Preparation mode: merge-ready, no merge`
  in the shared brief.
- **A request with several references, or with `--merge`, is a batch.** Load
  `commands/_shared/orchestration/batch-preparation.inc` and follow it in full. The root session holds
  the `krang` role for every unit and runs this mode for each unit in its own worktree. The
  user's own `--merge` flag is the explicit merge request of the batch's merge step.
- **Change only what the assignment and the merge gate require.** Record the scope contract of
  `@skills/verify-merge-readiness/SKILL.md` *Scope — the assignment only* in the shared brief, and
  repeat it in every `donatello` and `leonardo` dispatch prompt. An optimization, a refactoring, a
  pre-existing problem outside the security floor, or a nice-to-have point is not implemented and
  not filed. The agent records it under `## Open decisions` in the brief, and `april` publishes it
  as a question for a human — on a JIRA source in the pull-request `merge-readiness` comment, and on
  the JIRA ticket only when it is Critical (`@skills/verify-merge-readiness/SKILL.md` step 4).
- Classify each source and apply the bug path (including when there is already a pull request) as
  `commands/_shared/orchestration/verify-merge-readiness.inc` *Resolve the source issue and pull request*
  directs. Keep the existing delivery and review rules below for standard references.
- **When the source issue resolves to no pull request, deliver it first.** The issue is not
  implemented yet, so run steps 4 to 6 of *The end-to-end run* on it — the proposal
  review of `commands/_shared/orchestration/proposal-review.inc` on every such run, `donatello` for the implementation, then the `donatello` ↔ `leonardo` review-and-fix
  loop to convergence — and prepare the Draft pull request that path opens. Take the working-tree
  write-lock in step 5 exactly as a full-delivery run does; prepare-only mode is not read-only once
  it delivers. Several matching pull requests remain a hard stop, a closed source issue is never
  implemented, and a delivery path that returns `Blocked` stops the preparation with that blocker.
- Dispatch `leonardo` for `@skills/process-code-review/SKILL.md`. Before a CR round, require the
  canonical effective-diff fingerprint decision. A trusted matching fingerprint means the diff is
  content-identical and the round is recorded as skipped; a missing or different fingerprint or
  new actionable feedback requires review. Never dispatch an identical-diff CR merely because a
  rebase changed the head SHA.
- Dispatch `donatello` only for missing remediation or the exact-head final quality gate. Require
  evidence for every acceptance criterion and all merge-readiness checks. Before a gate dispatch,
  run `<commands>/_shared/verify-gate.sh --tier full <head SHA>`; on exit
  `0` skip the dispatch and record `gate skipped — record <path> valid for tree <tree>` in the brief.
- When a fresh review is required, run the shared *Code review round*. It starts April's private
  *Merge-preparation draft mode* alongside Leonardo and the selected Raphael walkthrough as
  `commands/_shared/orchestration/verify-merge-readiness.inc` directs.
- Run `/report-code-review` on exit through the shared workflow's final report step. Its April
  dispatch owns the final tracker publication and cleanup.
- Return `Preparation report done` with the PR, verified TL;DR URL, review decision, gate evidence,
  deleted IDs, and protected IDs. Return `Blocked` when any readiness or cleanup check fails.
- Stop before merge in every case, unless the batch path runs its merge step for the `--merge`
  flag. A later merge requires a separate explicit instruction and
  `@skills/merge-github-pr/SKILL.md`.

**Helper agents forbidden.** When the project forbids helper agents, no step of this file starts an agent: the session performs each dispatch named here itself, in the role of that agent, or stops on a step it cannot perform, as `commands/_shared/orchestration/helper-agents.inc` states.
