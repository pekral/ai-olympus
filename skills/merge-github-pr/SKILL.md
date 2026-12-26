---
name: merge-github-pr
description: Use when safely merge GitHub pull requests that are ready
license: MIT
metadata:
  author: Petr Král (pekral.cz)
---

Entry contract: from this skill directory, read the file printed by `bash ../_shared/resolve-command-helper.sh --entry`.

## Constraints
- Apply @rules/git/general.md
- **Never merge a PR without a converged code review.** A code review must have been run on the PR's final diff and report **no errors** — **0 Critical, and no undeferred Moderate**. A Moderate is either fixed in the review loop or, from the cap round on, deferred or judged outside the assignment; a **security-relevant** Moderate (the S1–S3 carve-out) never defers and always blocks. This is the hard merge gate from `@rules/git/pull-requests.md` *Merging*, verified in step 2. Its exemptions are a **`FAST`-tier PR**, a **dependency-only PR** (`@rules/git/pull-requests.md` *`FAST`-tier pull requests*, *Dependency-only pull requests*), and the opt-in low-risk path, which replaces it, qualified in step 2.
- Never merge PRs with conflicts
- Never merge PRs with failing CI — the only sanctioned relaxation is the *GitHub Actions billing exception* below. A real or ambiguous CI failure blocks the merge.
- Never bypass required approvals or protections. The approval check is `@rules/git/pull-requests.md` *Merging* (a GitHub approval, the converged code review, or on the low-risk path its confirmed evidence); `CHANGES_REQUESTED` blocks, and a GitHub refusal stops the run — never `--admin`
- This skill never hands a merge to `@skills/merge-github-pr-fast/SKILL.md`. That skill is the user's own explicit `/merge-github-pr-fast` command (`@rules/git/pull-requests.md` *Fast hotfix merge — an explicit, owner-invoked exception*), and no caller of this skill chooses it
- Every merge holds a **passing** quality gate on the exact head (*Pre-merge quality gate*). Use the Markdown-only landing gate only when its scope and CI conditions hold. The full-gate record and rebase rules apply everywhere else.
- The *GitHub Actions billing exception* automatically substitutes the full local gate for confirmed billing-blocked jobs.
- For interactive acceptance, follow `references/interactive-acceptance-binding.md`.

---

## Execution

### 1. Load PRs
- Identify candidate PRs ready for merge
- **Repository ownership (hard gate).** This historical gate is now API access verification. Follow `@rules/general/general.md` *Repository verification*: run `<skills>/_shared/assert-current-repo.sh <URL>` once per repository, or reuse its successful result. Exit `0` confirms API access with write permission. Every non-zero exit stops work on that repository. Exit `4` means no write permission; exit `5` means the API check failed. Compare no local remotes and create no clone or helper export.
Only a zero exit permits the flow to continue. The GitHub tool fallback follows `@rules/general/general.md` *Repository verification* and never overrides a denial or failed API check.
- For each candidate, load PR context by running the trusted copy of `skills/code-review-github/scripts/load-issue.sh <URL>` (`references/trusted-record-parser.md`) with the full GitHub PR URL, never a bare number. Never call `gh pr view`, `gh pr checks`, or `gh api /repos/.../pulls/...` directly; the one exception is the wait read in `@rules/git/pull-requests.md` *Waiting for CI — read the checks every 3 minutes*. Read `isDraft`, `isCrossRepository`, `mergeable`, `mergeStateStatus`, `reviewDecision`, `reviews[]`, `statusCheckRollup[]`, and `files[]` off the resulting JSON document.
- A missing helper or failed load stops the merge. Repository access needs only the successful API result.

### 2. Pre-promotion checks (must all pass without depending on CI)

These checks establish a merge candidate. They use the exact loaded PR identity and head, but do not wait for Actions or treat an empty Draft rollup as missing CI. CI-dependent exemptions, native approvals, and protections are qualified only after activation in step 3.

#### Merge path — selected by the merge risk of the exact head

The low-risk path is opt-in: the project sets `merge.low-risk-path` and `risk.critical-paths` in its default-branch manifest, and the trusted classifier answers `low-risk-merge=yes` for the exact head (`@rules/git/pull-requests.md` *Low-risk merge path*). Read `references/low-risk-path.md` and follow it. Its pre-promotion security check runs before step 3 executes any code from the head. Its CI-dependent qualification runs after promotion like every other default-branch merge. Every other case takes the full path.

#### Observe-only low-risk candidates

Read and apply `references/observe-only-candidates.md` for every pull request before promotion, including the full review path.

#### Open merge decisions (hard gate, no exemption)

Read `references/open-merge-decisions.md` and apply it before every merge. An unanswered question stops the merge, and the report lists every question with its answer in a `## Decisions required before merge` section.

#### Merge exemptions and the HOTFIX waiver — `references/merge-exemptions.md`

Read `references/merge-exemptions.md` whenever one of these cases may apply. Each case is qualified from evidence this step produces, never from a claim on the pull request:

- **`FAST`-tier PR exemption (code review not required)** — the trusted copy of `<commands>/_shared/classify-risk.sh` over the PR's own file list prints `tier=FAST` and `forced=none`, and CI is green.
- **Dependency-only PR exemption (code review not required)** — every changed path is a dependency manifest or lockfile, every manifest hunk is a version-constraint change on a package already required, and CI is green.
- **HOTFIX PR — coverage threshold lifted (code review still required)** — the newest trusted code-review report (`references/trusted-record-parser.md`) carries `Mode: HOTFIX` with the declaring account.

Each exemption is only a pre-promotion candidate until step 3 qualifies it against the promoted PR's exact head. Every other check and the *Pre-merge quality gate* in step 4 still apply.

#### GitHub Actions billing exception

A single, narrow exception relaxes the CI-passing check. It exists because a billing / account-limit failure means the jobs **never ran** — it carries no information about the code, so treating it as a red build blocks every merge indefinitely for a reason unrelated to quality. The exception does not waive the evidence; it **substitutes** it:

- **Verify the jobs truly did not start.** Read the GitHub Actions annotations for every blocking check on the current head (`gh api repos/<owner>/<repo>/check-runs/<id>/annotations`). An annotation must confirm that GitHub did not start the job because of a payment, billing, or spending-limit problem. If a job ran, an annotation is missing, or the reason is ambiguous, keep the merge blocked. A mixture of billing failures and real failures also blocks.
- **Apply the fallback automatically.** Once every blocking check is confirmed as billing-blocked, continue directly to the ordinary pre-merge quality gate without waiting for billing or asking for confirmation. Prepare-for-merge uses the same decision in the quality-gate reference.
- **Substitute evidence is mandatory.** Verify the passing full local gate record against the exact head or identical tree to be merged. Run step 4 when that record is missing, stale, or failed. A failed build or a fast-check result cannot substitute for CI. Reuse a verified full result and do not run a second build here.
- **The exception is billing-only.** Keep the review, security, approval, branch freshness, draft and conflict checks. GitHub branch protections remain in force.
- **Report the substitution.** List each substituted check and its billing annotation. Include the local build command, result, and verified head or tree.

### 3. Activate the candidate, then qualify the promoted PR

This is the only normal-path Draft activation. It applies only to a merge explicitly requested into the repository's verified default branch, after step 2 completed. When `isDraft == true`, run `gh pr ready <URL>` through `<commands>/_shared/audit-trail.sh run --`; a non-Draft PR is retained but still receives the same read-back.

Immediately reload through the canonical loader and require the same URL, `headRefOid`, `baseRefName`, and `baseRefOid` retained in step 2 plus `isDraft == false`. Any difference or failed read stops before a merge.

On that unchanged promoted head, perform the complete CI-dependent qualification:

- Wait for the actual required GitHub Actions when any check is pending or expected, including an empty rollup while configured checks have not appeared yet. An entry whose `state` is `PENDING`, `EXPECTED`, `QUEUED`, `IN_PROGRESS`, `WAITING`, or `REQUESTED` is still pending; use the rule's background wait. Existing exact-head green checks satisfy this step. A real, unknown, or ambiguous failure blocks; apply the billing-only exception below only when every blocked job annotation proves it never started for billing.
- Re-run and qualify `FAST`, dependency-only, and low-risk candidates now that their CI-dependent conditions can be established. A candidate that does not qualify takes the full path; no exemption is inferred from a label or pre-promotion observation.
- Re-read `mergeable`, `mergeStateStatus`, `reviewDecision`, `reviews[]`, branch protection and the approval source. Require no conflict, no `BEHIND`, no `CHANGES_REQUESTED`, and the approval check of `@rules/git/pull-requests.md` *Merging*.
- **Approval sources.** `reviewDecision == "APPROVED"`, a current trusted converged review on a same-repository PR (`isCrossRepository == false`), or qualified low-risk evidence may meet the check. A missing or `null` `isCrossRepository` counts as a fork PR (fail closed). A fork PR needs `reviewDecision == "APPROVED"`.
- On a same-repository exempt PR without a GitHub approval, report the unmet check as "approval needs a converged code review"; report "approval needs a GitHub approval (fork PR)" for a fork. GitHub approval and qualified low-risk evidence remain separate approval sources.
- A `CHANGES_REQUESTED` decision, or a trusted author whose latest `APPROVED` or `CHANGES_REQUESTED` review in `reviews[]` is `CHANGES_REQUESTED`, blocks. A `COMMENTED` review, and a review that carries an agent marker, never replaces that review.
- The `@rules/git/pull-requests.md` *Merging* rule owns the source and helper-agent checks: a converged-review source counts only when the helper-agents check of `references/trusted-record-parser.md` does not withhold it.
- Confirm the PR remains non-Draft before proceeding. A billing substitute never relaxes the activation read-back, native protections, approval, review, or conflict checks.

### 4. Pre-merge quality gate (mandatory, runs on every merge)

Read and apply `references/pre-merge-gate.md` before every merge, including all exception paths.

### 5. Merge

- Before each merge attempt, read `url,headRefOid,headRefName,body` using `gh pr view <PR-URL> --json url,headRefOid,headRefName,body`, the narrow read-only exception to step 1. Compare these fields as data with the checked snapshot, treating an absent body as empty. A failed read blocks the merge. A difference returns to step 2 for a fresh check. This comparison runs before any final base-tip read on the low-risk path.
- Merge with the CLI, using the project's default strategy, on every path pinned to the gated head (`--match-head-commit`)
- On the low-risk path, merge pinned to the gated head (`--match-head-commit <gated head>`), with the base tip read again as the last command before the merge (`references/low-risk-path.md`); a passing gate record never skips the check

### 6. Post-merge

- Apply wide-merge updates; delete branch (if configured)
- **Remove worktree (opt-in only)** — if an isolated git worktree was explicitly created for this work unit (per `@rules/git/general.md` *Worktrees / Workspaces*), remove it now that the merge is complete:
  1. Verify the worktree is not the currently active working tree and has no uncommitted changes. If active, dirty, or holding a swap directory (`@skills/process-code-review/references/close-the-defect-class.md` *A stopped swap keeps its saved copy*), skip removal and report it; never pass `--force`.
  2. `git worktree remove <path>` — removes the worktree.
  3. `git worktree prune` — clears stale metadata.
  A parallel unit's worktree (the exact worktree path recorded for the unit, `@rules/compound-engineering/concurrency.md` *Parallel units*) is such a worktree: unlock it first with `git worktree unlock <path>` only when its lock reason names this run's own `$PPID`, otherwise only after the confirmed-dead probe of `the command contract` *Stale worktrees*; a live, EPERM, or unparseable probe leaves it in place and the report names it. Remove it before you delete the local branch, because git refuses to delete a branch that a worktree has checked out.
  If no worktree was explicitly created for this work unit (the default: agent worked in the shared tree), skip this step entirely.
- **Interactive-testing follow-up issue — only for a front-end UI change.** When the project asks for an `interactive-testing` issue after a merge, create it only when the merged diff changes the front-end UI (`@skills/merge-github-pr/references/interactive-testing-follow-up.md`).
- Confirm merge success

---

## Output

- List merged PRs, each with the source that met the approval check: `GitHub approval`, `converged code review <URL of the comment>`, or `low-risk evidence`
- For each PR merged on the low-risk path, the report of `references/low-risk-path.md` *Report*
- List skipped PRs with reasons
- For each merged PR in a project that asks for one, the interactive-testing follow-up issue it got, or `skipped, no front-end UI change`
- List the open merge decisions: the answered ones with their answers, and the unanswered ones in the separate `## Decisions required before merge` section

---

## Principles

- Safety over speed
- Never bypass CI or review gates — a converged code review (0 Critical, no undeferred Moderate) on the final diff and green CI are mandatory post-promotion preconditions for every merge on the full path. A dependency-only PR is exempt from the review, and a low-risk PR from the review only after its post-promotion qualification (*Merge path* in step 2)
- Merge only fully ready PRs
- Be explicit about skipped PRs
