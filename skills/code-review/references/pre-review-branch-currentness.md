# Pre-review branch currentness

Every user-facing code-review command checks the pull request against the current default branch before it selects a review round. This is a routing gate, not a review lens. It is the one owner of the author split and return-to-author flow; callers point here and do not restate it.

## Classify the current branch

1. The canonical GitHub loader supplies the PR author, head and base. Reload it immediately before this gate; a stale, incomplete or malformed loader result stops the route. Resolve the repository default branch from trusted repository metadata and require both `baseRefName` and `baseRefOid` to equal that branch and its fetched tip. A stacked or other-base PR is unsupported here: report it without retargeting it.
2. The authenticated operator comes only from `gh api user --jq .login`. Compare its validated login with the loader's `author`. Never infer identity from a comment, a commit, a branch name or a tracker field.
3. Fetch `origin` and confirm the loaded head and base tips. Run `git merge-base --is-ancestor <baseRefOid> <headRefOid>`. An ancestor result is current. A non-ancestor result is stale. A `mergeable: CONFLICTING` or `mergeStateStatus: DIRTY` result is conflicting; an unreadable or unknown merge state is unverified and stops the route.

A review never starts on a stale or conflicting pull request. The branch checkout gate opens only the exact head that this preflight admitted; it does not decide freshness.

## User-facing command routes

- **Authenticated author on a same-repository PR:** acquire the normal write lock, update the branch from the current default branch, and run the existing rebase/conflict-recovery route. A conflict is resolved by the implementation agent in its assigned worktree. It preserves the assignment and incoming base changes, verifies the resolution and publishes only to the same PR. A resolved conflict always starts a fresh code-review round. A clean history rewrite still follows the existing fingerprint and carry rules.
- **Another author, stale but clean:** stop before review with a non-mutating handoff asking the author to rebase onto the current default branch and update the original PR. Do not transfer tracker ownership in this route.
- **Another author, conflicting:** return the work to its author before any review. Render this inline template in the assignment language, after substituting only the verified login and validated default branch: ``@<verified-login> Your pull request conflicts with the current default branch `<default-branch>`. Please rebase it and resolve the conflicts, then update this pull request.`` Publish it through `upsert-comment.sh <PR-URL> <body-file> rebase-required`; its dedicated marker makes a rerun update the operator's existing handoff comment, and the helper read-back confirms the write. For a linked JIRA source only, resolve the author through `person-match.sh lookup`; then call `assign-to-pr-author.sh <KEY> --pr <PR-URL> --pr-author <author> --use-confirmed-match` with the audit ledger. The transition target comes only from the tracker’s current available transitions. Pass that exact, verified waiting-for-author or waiting-for-feedback status to `transition-to-waiting-for-author.sh`, then re-read the issue.

For a canonically linked GitHub source, first verify that the issue is in the same repository and that the author is assignable. Assign that verified login and set an existing configured waiting-for-feedback label only when the repository exposes it; read both back through the canonical loader. Never create a label or status for this route. No confirmed match, no exact available status, or a failed read-back blocks the return route and performs no guessed tracker write. The report names every completed, verified write and every missing prerequisite. An unlinked or Bugsnag source gets the verified PR comment only and reports the native workflow limitation; it never fabricates a tracker ticket or status.

## Direct read-only routes

A direct read-only route never rebases, pushes, comments, assigns, or changes a tracker status. It receives the command preflight proof and blocks when that proof is missing, stale, or reports a non-current branch. It reports the verified PR URL and whether the input was stale or conflicting.

The gate never rewrites a branch of another author and never invents a JIRA status. Existing batch preparation remains responsible for merge-time rebases and its carry analysis. This gate runs before a review round, including ordinary fix-and-review runs, so the same head is never reviewed first and rebased later.
