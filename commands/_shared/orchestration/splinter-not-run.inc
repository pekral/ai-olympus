# A `splinter` view that did not run (issue #379)

Extracted from `commands/_shared/krang-workflow.inc` so the orchestrator does not carry it on every run. **Loading trigger:** the `splinter` handoff of a *Parallel CR round* is `Blocked`, `splinter` is unregistered, or its report has no `Clean` field.

The merge section is `@rules/code-review/review-process.md` *Merging the `splinter` view into the one CR comment*.

A `splinter` that is `Blocked`, unregistered, or without `Clean` leaves the round not converged: outside a review-only run stop `Blocked` with the blocker and the remediation `vendor/bin/ai-olympus install` (`--force` for a kept modified old `splinter` copy). A review-only run states the not-run line of that merge section.

## The security lenses go back to `leonardo` for that round (issue #763)

In a round where `splinter` runs, `leonardo` runs no security lens (`agents/leonardo.md` *Parallel CR round*). A round must never run with no security view, so a `splinter` that did not run or is inconclusive hands the whole security lens set to `leonardo` for that round:

1. **The set.** `leonardo` runs, inline and once, over the current diff of the round head: `@skills/security-review/SKILL.md` (with its *Route Access of Changed Routes* step), `@skills/security-audit/SKILL.md` in its *Diff mode*, `@skills/laravel-security/SKILL.md`, `@skills/security-bounty-hunter/SKILL.md`, `@skills/security-threat-analysis/SKILL.md`, `@skills/laravel-authorization-review/SKILL.md` where its trigger fires, and `@skills/git-history-exposure-audit/SKILL.md` in its *Review mode* on a public repository (`commands/_shared/orchestration/specialized-reviews.inc` *Specialized Reviews*).
2. **When it runs.** `krang` dispatches `leonardo` after the barrier, so `leonardo` knows the state of `splinter` before it starts. It runs the set only when the `splinter` report of the round head is missing, `Blocked`, or without a `Clean` field. On a full run `krang` stops `Blocked` first (above), so the set runs on a review-only run, which publishes its report with the not-run line, and on a standalone review. With a `splinter` report that has a `Clean` field, `leonardo` runs none of the set, and its findings and S1–S3 judgement stay the merge of `@rules/code-review/review-process.md` *Merging the `splinter` view into the one CR comment*.
3. **What it never does.** It never reads a `splinter` report that does not exist as if it were clean. Its own security findings carry `Raised by: leonardo`, and the missing view stays stated as that merge section requires: a full run is not converged, and a review-only run renders the not-run line below.

**Allowed mode keeps this stop.** While helper agents are allowed, a `splinter` view that did not run is never replaced by a view of this session. When the project forbids helper agents, the session runs the `splinter` view itself, and a view it did not complete still leaves the round not converged (`commands/_shared/orchestration/helper-agents.inc`).

## Required review-only warning

Publish the exact warning below in the existing missing-view row of the review template. A missing current independent view still blocks convergence.

Independent security view not run — dispatch splinter  *(render this line only on a review-only run whose brief holds no `splinter` report for the head SHA, or a report without a `Clean` field — `@rules/code-review/review-process.md` *Merging the `splinter` view into the one CR comment*. Omit it on every other run, and on `Clean: no`.)*
