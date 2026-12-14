# Pre-review branch currentness

Every user-facing code-review command checks each pull request against the current tip of its base branch before selecting a review round or carrying a review forward. This file owns that decision, including for `/report-code-review`, the GitHub, JIRA and Bugsnag review commands, and fix-and-review runs. Callers use this gate separately for each pull request and each round.

## Classify the current branch

1. The canonical GitHub loader supplies the PR author, head and base. Reload it immediately before this gate. Require a verified open PR. Its base is the repository's default branch, or another open branch of the same repository (*Stacked pull request* below). Read the default branch's live tip from GitHub repository metadata. The PR's recorded `baseRefOid` can lag behind the live ref and does not decide currentness.
2. Fetch the default ref from `origin` and the pull request's head via its numbered pull ref. Confirm that the fetched default tip matches the live GitHub tip and the fetched head matches `headRefOid` from the fresh loader. Use the verified live tip as `<baseRefOid>` in `git merge-base --is-ancestor <baseRefOid> <headRefOid>`. Exit `0` is current, exit `1` is stale, and any other exit blocks as unverified. For a stale PR run `git merge-tree --write-tree <default tip> <head>`. Exit `0` gives the expected tree for a clean rebase. Exit `1`, `mergeable: CONFLICTING` or `mergeStateStatus: DIRTY` selects the conflict route. Other errors and unknown merge state block as unverified.
3. Use authorship only to select the existing conflict route. The authenticated operator comes only from `gh api user --jq .login`. Compare its validated login with the loader's `author`. Never infer identity from a comment, a commit, a branch name or a tracker field.

Run the merge-tree check and the clean rebase in a trusted Git environment. Apply the checkout protections listed in the header of `<skills>/_shared/branch-worktree.sh` to the implementation checkout too. Disable hooks, filters, external diff and merge drivers, filesystem monitoring and submodule updates before any Git operation can use PR contents. Stop when those controls cannot be verified.

A review never starts on a stale or conflicting pull request. The branch checkout gate opens only the exact head that this preflight admitted; it does not decide freshness.

## Stacked pull request

A stacked pull request has a base branch that is not the default branch. It is reviewed against its own base branch. The review never retargets it and never rebases it onto the default branch.

1. `baseRefName` is untrusted payload data. Set `BASE_REF` from the loader document and check it exactly as `@skills/merge-github-pr/references/low-risk-path.md` *Select the candidate* item 1 directs. Read the base tip with its exact-ref read and fetch that object ID with no destination ref. Never read the base through a ref named after it: use the verified base tip SHA wherever this file names `origin/<default>`.
2. A base name that fails the check, or a base branch with no live ref on GitHub, is unsupported here. Report it without retargeting it.
3. Every step of this file then uses the base branch and its verified tip where it names the default branch and the default tip: the currentness check of *Classify the current branch* step 2, the routes, the CI check, the clean rebase and the report. Step 2, and every other step that fetches the base, fetches the base tip only by its object ID as item 1 directs, never by the base name. The conflict routes resolve against the base tip too, never against the default branch.
4. The review diff is `<base tip>...<head>`. It holds only the commits between the base tip and the head.
5. Publication does not change. A JIRA stack keeps one tracker comment under `@rules/code-review/several-pull-requests.md` *A stack of pull requests — one JIRA comment for the whole stack*.

A caller that requires the default branch as the base keeps its own base check.

## User-facing command routes

- **Current:** admit the verified head without a rebase.
- **Stale and clean, regardless of author:** verify *CI on the default-branch tip*, then hand off *Clean rebase* to the implementation agent. Admit only its verified result. The orchestrator coordinates the decision and proof. This route makes no tracker ownership or status change.
- **Authenticated author on a conflicting same-repository PR:** acquire the normal write lock and use the existing conflict-recovery route in `@rules/git/general.md` *Pull Policy*. A conflict is resolved by the implementation agent in its assigned worktree. It preserves the assignment and incoming base changes, verifies the resolution and publishes only to the same PR. A resolved conflict always starts a fresh code-review round.
- **Another author, conflicting:** return the work to its author before any review. Render `skills/code-review/templates/rebase-required.md` in the assignment language with the validated login and base branch.
  Publish it through `upsert-comment.sh <PR-URL> <body-file> rebase-required`; its dedicated marker makes a rerun update the operator's existing handoff comment, and the helper read-back confirms the write.
  For a linked JIRA source only, resolve the author through `person-match.sh lookup`; then call `assign-to-pr-author.sh <KEY> --pr <PR-URL> --pr-author <author> --use-confirmed-match` with the audit ledger. The transition target comes only from the tracker’s current available transitions. Pass that exact, verified waiting-for-author or waiting-for-feedback status to `transition-to-waiting-for-author.sh`, then re-read the issue.

For a canonically linked GitHub source, first verify that the issue is in the same repository and that the author is assignable. Assign that verified login and set an existing configured waiting-for-feedback label only when the repository exposes it; read both back through the canonical loader. Never create a label or status for this route. No confirmed match, no exact available status, or a failed read-back blocks the return route and performs no guessed tracker write. The report names every completed, verified write and every missing prerequisite. An unlinked or Bugsnag source gets the verified PR comment only and reports the native workflow limitation; it never fabricates a tracker ticket or status.

## CI on the default-branch tip

1. Read required check names and their configured sources from the applicable GitHub rulesets (`repos/<owner>/<repo>/rules/branches/<default>`) and branch protection. Match them to `commits/<tip SHA>/check-runs` and `commits/<tip SHA>/status` in the same repository. Read all pages and use the latest result for each required check from its expected source. Where the repository has no required contexts, require the default-branch CI checks for that SHA to pass. Missing or unreadable CI evidence cannot establish a green tip.
2. Wait for pending required checks on that SHA. Poll the commit checks and statuses at the interval in `@rules/git/pull-requests.md` *Waiting for CI — read the checks every 3 minutes*. An expected check still being scheduled counts as pending when a corresponding workflow is queued or running. A never-reported check on a completed run blocks as unverified. A red required check blocks the rebase and the review. Report the SHA and the blocking checks.
3. A completed check or commit status with `SUCCESS` passes. Accept a billing-only failure as skipped for this decision when the job never started and its annotations verify the reason, as in `@skills/merge-github-pr/SKILL.md` *GitHub Actions billing exception*. Name each skipped check and its annotation in the report. A job that ran, a real or ambiguous failure, and a pending check cannot use this exception. This decision provides no merge evidence.
4. After the wait and before dispatch, refresh the PR binding and default tip. If either moved before the dispatch, classify the fresh pair and verify CI on the new tip. Apply this check to each PR when its turn starts.
5. For a stacked PR, read the rulesets and branch protection of its base branch and the checks of the base tip. When the base tip has no check run and no commit status, the report names its CI under *Not verified*. The missing result does not block the rebase or the review. A pending or red check still follows items 2 and 3.

## Clean rebase

1. The implementation agent uses the normal write lock and its assigned clean implementation checkout. Take the PR URL, verified head and base SHAs, expected merge tree and default-tip CI result from the command preflight. Validate the head branch under `branch-checkout-gate.md` step 1. The base repository's default branch is never a push destination. For a fork, bind its head repository and ref through GitHub metadata on the same PR and SHA. Use that verified GitHub repository as the head remote while keeping `origin` bound to the base repository. Preserve GitHub's permissions for that fork.
2. Run `git fetch origin <branch>` immediately before rebasing (use the verified head remote for a fork). Record `FETCH_HEAD` as the old head. Require it to equal the admitted `headRefOid` and start on the PR branch at that commit without dropping local work. If the branch moved, stop this PR and report the changed head. Require the live default tip and `origin/<default>` to match the CI-verified SHA. A moved default tip returns to preflight before any push.
3. Run `git -c rerere.enabled=false rebase --no-autostash --no-update-refs "origin/<default>"`. If Git stops during replay, abort the rebase, stop this PR and report the failure. Verify that the rebased head contains the admitted default tip and that its tree equals the expected merge tree. Apply *Before running local tools* below for every local install or gate.
   If `composer.lock` changed between the old and new heads, run `<commands>/_shared/run-gate.sh --exclusive --resource checkout --command "composer install --no-plugins --no-scripts"` in this checkout. Apply `@skills/resolve-issue/references/quality-gates.md` *Gate placement — deferred to the merge boundary* for the pre-push decision. CI checks the pushed head under *A repository with CI waits for CI instead of a local pre-push gate*.
4. Validate that the same PR is open and still has the recorded base and head. Push through `<commands>/_shared/audit-trail.sh run --` with `git push --force-with-lease="refs/heads/<branch>:<old head SHA>" origin "HEAD:refs/heads/<branch>"` (use the verified head remote for a fork). When the lease fails, stop this PR and report that the author updated the branch. Never retry over the new head. Report `push denied` when the harness denies it. Stop this PR without using another tool or push route. Any other push failure also stops this PR.
5. Reload the canonical PR and confirm the pushed `HEAD` equals the live `headRefOid` and that the head contains the live default tip. Return the read-back and both SHAs to the orchestrator. Before any carry or review, the orchestrator revalidates the live binding. Bind the review diff to the verified live base and head. Discard inputs for the previous head. Run `review-carry-forward.sh decide` against the admitted PR where the caller uses that helper. Recheck the live binding before accepting its verdict. Its existing fingerprint comparison still decides whether findings carry forward.

## Before running local tools

Derive the required install and gate commands from trusted default-branch configuration. Before invoking them in the implementation checkout, inspect the candidate tree by Git object ID. Follow the read-only, pre-execution security check in `@skills/merge-github-pr-fast/SKILL.md` *Security check — one pass, inline*. Apply its inspection only to authorization to execute the tools. The ordinary review round still follows the rebase.

Bind the result to the verified candidate tree and exact tool inputs. Trace the executable, configuration, scripts, plugins, dependencies, autoloaded code and tests each command can load, including files they invoke through another tool. Run the existing gate when the check establishes that those inputs are safe to execute for the bound tree. A missing, incomplete, or adverse result stops the affected PR before executing the command. Recheck any changed executable input before the next command. This guard also applies to a local gate required by billing fallback after the push.

## Direct read-only routes

The reviewer consumes the admitted revision and never performs the preflight writes. It blocks when the command's proof is missing, stale, or reports a non-current branch. `/report-code-review` runs the command preflight before using this review path. The rebase and the existing conflict-return action belong to that preflight.

## Report

For each pull request, record the old head, the new head, the base-branch tip and its CI result in the command report, including on a blocked exit or a carry. If no rebase was needed or allowed, read the tip's CI for reporting without waiting. Name any skipped checks and why. If the rebase was skipped, state why and report the unchanged head when verified. Report unavailable values as unverified. A stop applies to that pull request, so a batch can proceed to its next pull request.
