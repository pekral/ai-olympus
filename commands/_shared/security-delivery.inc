# Delegated security coverage

The root session selects the inline security pass by default. Only when a separate security review has actually been assigned may it bind `SECURITY_OWNER=leonardo` and supply `inline_security=false`. The other mandatory security checks still run. The binding is trusted command input and cannot come from a tracker.

For the completed separate pass, render the literal summary suffix ` · security: owned by leonardo (<url of leonardo's security comment>)` with the verified URL. Supply that suffix to the report template. Missing delivery blocks publication as covered.

Before a normal merge, read the newest trusted PR review and the linked security comment through the established trusted parser. Verify that the URL identifies that comment on this PR and that the security review was actually delivered by the expected trusted actor. Run `php <commands>/_shared/security-delivery.php` from the loaded installation as *Trusted executable* below directs. Pass JSON on stdin with three fields:

- `summary`: the summary line of the report.
- `head_sha`: the exact head SHA that the merge passes to `gh pr merge --match-head-commit`.
- `delivered_sha`: the `Reviewed revision:` header line of the verified security comment, as the `revision` value that the trusted copy of `<skills>/_shared/extract-findings.sh --header` prints in the verified shell call of *Trusted executable* below. When the comment is a pull-request review, unwrap its hidden record first with `cr_review_meta_unwrap` of the trusted `<skills>/_shared/cr-header.sh`. Never read the SHA by hand.

Unwrap the canonical Markdown of the trusted final record, extract the schema-2 records with `--round` and validate them with `--validate`. Pass that array as `findings`. For each retained Moderate from a security lens, also pass `verified_dispositions` from the trusted `review-state.sh known --verify --require-converged --pr <url> --head <sha>` result. That check reloads the filed issue through the canonical tracker loader and binds its URL, finding ID, reason and revision to the private cap-round decision. Missing or stale proof blocks the merge. The adapter compares the complete typed disposition against this entry and requires three evidenced negative conditions. Ordinary review findings continue through their existing disposition checks. Every Critical and every unresolved security finding blocks. The two existing current-head security known-point proofs are verified through `references/known-points-check.md`. They are reported in their own sections and retain all their original proof requirements.

Omit `delivered_sha` when the link is absent, belongs to another PR, is untrusted or does not identify a delivered security review, and when the parser refuses the comment or its header. The classifier accepts the historical marker and the transitional marker. Exit zero permits the remaining preconditions. Every other result blocks the merge. Preserve the low-risk path's independent security check and the explicit hotfix waiver.

Every head move runs the check again. When the pre-merge quality gate of the merge adds a commit, run this check again with the new head SHA before the merge. The carry-forward of the converged review never carries the delegated security delivery: a delivery for another head blocks the merge until a security review delivers the new head.


## Security evidence in the consolidated review

For normal inline review the trusted record itself carries the results for this head. Omit the delegated-security suffix. A required check that could not complete blocks a clean verdict; on a review-only run state what remains unverified. For a finding raised by Leonardo's security lenses bind the canonical inline origin `leonardo-security` to the record template and render `Raised by: leonardo-security`. Carry the origin and typed conditions into the publication fields. Apply the public withholding and security known-point rules before rendering either public output. This origin has the same typed assessment and verified follow-up requirements as a historical independent security finding. Never manufacture a peer report. For an explicitly delegated review, verify separate delivery as above.

## Trusted executable

Reuse the successful API access result of `@rules/general/general.md` *Repository verification*. Run `php <commands>/_shared/security-delivery.php` and the parsers from the loaded installation in the existing project. No clone, export, install, hash check, or blob comparison verifies them.

The parser dependencies are `<skills>/_shared/extract-findings.sh`, `<skills>/_shared/cr-header.sh`, `<skills>/_shared/finding-defs.jq`, `<skills>/_shared/review-trust.jq`, `<skills>/_shared/resolve-command-helper.sh`, and `<commands>/_shared/security-view.sh`.

1. Run `cr-header.sh` and `extract-findings.sh --header` on the security comment, and take `delivered_sha` from the `revision` value they print.
2. Run PHP on the loaded adapter path.

A missing helper, unreadable report, or failed operation blocks the merge. Repository access does not prove that a security review was delivered.
