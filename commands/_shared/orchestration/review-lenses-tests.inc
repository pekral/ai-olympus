# Code Review — test view lenses

Leonardo reads this file when the tests checks apply. Reuse evidence from the same head throughout the round.

## Specialized Reviews — test lenses

- Run conditionally:
    - **Test surface detected in the diff → the test-value lens runs.** Trigger it whenever the diff adds or modifies a test file: a path under `tests/**` or `**/tests/**`, a `*Test.php` file, a `*.spec.ts` / `*.test.ts` file, or a Pest file that declares `it(` / `test(` blocks.
That pattern list is the whole gate: **a diff matching none of those patterns runs no test-value lens at all** — a change confined to production code, configuration, or documentation never triggers one. A review never runs the full test audit: that is an explicit `audit` request, never a lens.
        - **`@skills/test-audit/SKILL.md` with `MODE=cr`** — that skill's own read-only contract: the lens returns findings as markdown, edits no test or production file, and runs no test. It applies the authoring gate and the junk patterns to the tests the diff adds or modifies, and to the production lines those tests exist for — never to an unchanged test elsewhere in the suite. Its scope is the changed tests, their directly related tests, and their owner boundary, so its token and time cost stays proportional to the diff.
**The test-value lens carries no severity scale of its own.** Its findings map onto the standard **Critical / Moderate** buckets of `## Findings` exactly as the skill's *Output* section states, each carrying the usual reproducer fields. It adds **no** report section and **no** summary-line slot.
**Gating — one finding per violation, never two.** `@rules/code-review/core-analysis.md` *Test organization* owns a test's placement, file name, description, and AAA order; *Visibility widened for a test* owns a private member reached through reflection or a widened visibility; *Job-dispatch assertions carry no payload closure* owns dispatch closures; `@rules/code-review/review-process.md` *Test isolation* owns real network, process, and DNS access; its *Acceptance-criteria use-case coverage* owns the mapping between the stated criteria and the tests; its *Coverage gate* owns an uncovered changed line.
**The test-value lens owns whether each added or modified test earns its place** — what it protects, the regression it catches, its owner boundary, its overlap with other tests, the production seams it demands, and every junk pattern. When a test both proves no criterion and matches a junk pattern, the lens's finding is the one published.

## Test integrity

**Bug preparation:** when the root session's classification selects the bug path, verify the
reproducing test exists in the bound pull request and use the regression proof below to check that
it fails without the fix with the reported exception and matching application frames. A missing or
ineffective reproducing test is a **Critical** finding even when no test file changes and coverage
is already green. Keep the root-cause frame and the sanitized red output in the private review
record. If a tracker supplies no stack or exception, use the observable failure established during
diagnosis as the reproduction contract.

**Test-integrity agenda:** on every review, a diff that changes no test included, run `scan` of the trusted copy of `<skills>/_shared/test-integrity.sh` and judge each candidate against its `Test change:` reason. When the regression proof is required under `@skills/test-audit/references/test-integrity.md` *When the proof is required*, also verify the proof that `donatello` hands over. Run `verify` of the trusted copy of `<skills>/_shared/test-integrity.sh` on the record that its `Regression proof:` field in the shared brief names, and judge whether each test failed on the base for the right reason. `@skills/test-audit/references/test-integrity.md` owns the procedure and the trusted copy, and `@rules/code-review/core-analysis.md` *Test or CI check weakened by the diff, and the regression proof* owns the severity. A check that did not run makes the test view `Blocked: test-integrity check incomplete: <reason>`, and `leonardo` returns `not converged — test-integrity check incomplete: <reason>`, never a clean review.
