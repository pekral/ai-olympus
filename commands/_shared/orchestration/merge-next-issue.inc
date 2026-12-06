# Merge one queued issue without arguments

This command resolves one unattended GitHub issue from the current checkout and merges it only after the existing delivery, review, interactive-testing, quality, and merge gates have accepted its final revision.

The session holds the `krang` role for this request and never starts `krang` as a subagent, per `@rules/compound-engineering/orchestration.md` *Starting the orchestrator — the top-level role and the nested hand-over*.

Before it dispatches a specialist, resolve and apply `commands/_shared/orchestration/helper-agents.inc`. Its allowed and forbidden paths own how this command dispatches or runs each stage inline.

Invoking `/merge-next-issue` or `$merge-next-issue` is the operator's explicit consent to the one merge this command may perform, and is equivalent to `--merge` only for its selected unit. It does not broaden ordinary `/prepare-issue-for-merge` or `$verify-merge-readiness`: those still stop before merge unless their caller explicitly supplies `--merge`.

1. Run `<commands>/_shared/select-next-issue.sh` in the current checkout. It verifies GitHub write access, paginates every open issue carrying `Resolve_by_AI`, excludes pull requests and `Resolve_by_AI:in-progress`, and returns the oldest remaining issue whose author holds write or admin permission on the repository. The issue title and body become the assignment of an unattended merge, and only the author and accounts with write access can edit them, so the selector skips an issue of any other author whatever its labels say, and names each skipped issue on standard error. Report every skipped issue to the operator; never select or resolve it in this command.
2. With `state: "empty"`, report that no eligible issue exists and finish without a tracker or repository write. With `state: "selected"`, keep the returned `repository`, `issue_url`, and `issue_number` as the immutable unit identity for the run.
3. Run `commands/_shared/orchestration/batch-preparation.inc` as a batch of one for that `issue_url`, with `--merge --interactive-acceptance`. This explicit command is the worktree request for the unit. It delegates delivery and repair work, and it keeps the selected GitHub issue as the only source.
4. The batch's interactive-acceptance mode runs its barrier in the final merge loop. It must not merge until the latest checked pull-request head has interactive-testing evidence, and a repair stays on that same pull request. The mode refuses a pull request whose base differs from the repository default branch before every prepare, repair, or merge write.
5. After the unit terminates, use the batch cleanup result. It removes only clean worktrees and branches created by this run, and it reports every retained path with the reason. Never remove a worktree or a change that belongs to another run.

The command is unattended. A missing test environment, a failing gate, a human decision, or an unsafe pull-request identity ends this one unit as `Blocked`, with the source issue, pull request when one exists, and the step that resolves the blocker. It never selects a second issue in the same run.
