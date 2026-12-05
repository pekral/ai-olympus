# Low-risk observation

This helper is local telemetry, never a merge, review, CI, quality-gate, or approval input. `low-risk-merge=` remains the sole path-selection value.

## Candidate

For the exact pull-request base and head, run the trusted classifier as `references/low-risk-path.md` *Select the candidate* item 3 directs. Record its `low-risk-observation=` value through:

`<commands>/_shared/observe-low-risk-merge.sh record --pr <PR number> --head <head> --base <base tip> --candidate <eligible|ineligible|unknown>`

Records contain only the pull-request number, base and head commit ids, candidate verdict, and outcome. They contain no patch, finding text, review text, or tracker data. A helper failure is reported as unknown and never blocks the caller.

## Review seed and outcome

The normal review loop runs before `merge-github-pr`, so it seeds the exact reviewed head itself. Use the same classifier call when its exact base and head are available. If either is unavailable, record `--candidate unknown` for the known exact identifiers; if no exact identifiers are available, skip telemetry and continue the loop.

When a full review records a Critical finding, undeferred Moderate, or security finding, update that same head with:

`<commands>/_shared/observe-low-risk-merge.sh record --if-present --pr <PR number> --head <reviewed head> --base <base tip> --outcome review-blocked`

`--if-present` makes an unavailable observation a no-op. It never changes classification, publishes to GitHub, alters review state, or blocks the loop.

## Merge outcome

After GitHub confirms a merge, update the gated head with `--if-present --outcome merged`. A pull request that predates observation remains unrecorded.
