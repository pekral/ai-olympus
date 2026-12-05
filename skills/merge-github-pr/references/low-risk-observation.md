# Low-risk observation

This helper is local telemetry, never a merge, review, CI, quality-gate, or approval input. `low-risk-merge=` remains the sole path-selection value.

## Candidate

For the exact pull-request base and head, run the trusted classifier as `references/low-risk-path.md` *Select the candidate* item 3 directs. Record its `low-risk-observation=` value through:

`<commands>/_shared/observe-low-risk-merge.sh record --repository <owner/repo> --pr <PR number> --head <head> --base <base tip> --candidate <eligible|ineligible|unknown>`

Records contain only the canonical repository identity, pull-request number, base and head commit ids, candidate verdict, and outcome. The storage key binds all four identities. Summaries deduplicate only by repository and pull request. They contain no patch, finding text, review text, or tracker data. A helper failure is reported as unknown and never blocks the caller.

## Review seed and outcome

The normal review loop runs before `merge-github-pr`, so it seeds the exact reviewed head itself. Use the same classifier call when its exact base and head are available. If either is unavailable, record `--candidate unknown` with `--repository <owner/repo>` and whichever exact `--head` or `--base` is available; the missing flag stays absent. If no exact identifiers are available, skip telemetry and continue the loop.

When a full review records a Critical finding, undeferred Moderate, or security finding, update that same head with:

`<commands>/_shared/observe-low-risk-merge.sh record --if-present --repository <owner/repo> --pr <PR number> --head <reviewed head> --base <base tip> --outcome review-blocked`

Only a Critical finding, an undeferred Moderate finding, or a security finding sets `review-blocked`; every other blocked review leaves the pending observation unchanged. `--if-present` makes an unavailable observation a no-op. It never changes classification, publishes to GitHub, alters review state, or blocks the loop.

## Merge outcome

After GitHub confirms a merge, update the gated head with `--if-present --repository <owner/repo> --pr <PR number> --head <gated head> --base <base tip> --outcome merged`. A pull request that predates observation remains unrecorded; neither summary nor outcome updates backfill it.
