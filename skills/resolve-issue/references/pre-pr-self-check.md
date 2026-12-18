# Pre-PR self-check (lightweight, deterministic)

Referenced from `skills/resolve-issue/SKILL.md` *Pre-PR self-check*. Extracted to keep the skill body under the skill-check token limit; the items themselves are stated inline there, and this file carries the procedure and the boundary.

## Why a self-check and not a review

The pre-PR self-check verifies deterministic evidence. Its result records the checks performed and the sensitive-area classification.

When the project registers `phpstan/changed-code-rules.neon` from AI Olympus, run its normal PHPStan analysis against the working checkout before opening the pull request. Export `AI_OLYMPUS_PHPSTAN_BASE` as the verified target branch commit ID. Include both production and test paths. A nonzero exit blocks PR creation. The reviewer uses the same configuration, target commit and diagnostic identifiers.

## Procedure

1. **Walk the items in order** (the eight listed in the skill body) against the working tree and the diff that is about to become the pull request.
2. **Fix what an item surfaces**, directly — a stray `dd()`, an uncommitted scratch file, a criterion with no test. These are defects with one obvious correction, not findings that need a severity.
3. **Record each item's result in the handoff**, so the orchestrator and the reviewer see what was verified rather than assuming it. A self-check whose result nobody can read is indistinguishable from one that did not run.
4. **Stop as `Blocked` when an item cannot be satisfied.** A failing test on the changed surface, a red static-analysis run, or an acceptance criterion with no implementation is a stop — never a PR opened knowingly carrying it.

## Evidence for the handoff and pull request

Use the actual diff from `references/diff-impact-check.md`, including pending edits. Record each result once in the handoff and use the same compact evidence in the PR body’s **Testing** section. Quote only public-safe fixture values in the PR. Keep secrets and personal data private.

- **Reuse** — start with the pre-flight Map search. For each new or changed behaviour, check the project for an existing implementation, then compare the changed blocks with each other across hunks and files. Reuse an equivalent implementation or consolidate repeated logic. Record the behaviour or terms searched, scope and reused location, or the terms and scope that yielded no match, for both searches.
- **Entry points** — use the reader and writer inventory and dispositions from step 5 of `references/diff-impact-check.md`.
- **Criteria** — use the scenario table from context preparation when present. For each acceptance criterion name its proving test (`path::test`), the assignment’s input values and scenarios, and the expected outcome the test asserts. Include each stated boundary or variant. A passing test that uses different data or omits a required scenario leaves the criterion uncovered. Add the missing coverage and run it. If any criterion still lacks a passing test with the stated data, return `Blocked` before opening the PR.

## Mutation check (a `CRITICAL` change only, observe-only)

After item 8, a change that classifies `CRITICAL` also runs `<skills>/_shared/test-integrity.sh mutate`, as `@skills/test-audit/references/test-integrity.md` *The mutation check — observe only* states. Pass the tier of the dispatch as `--floor`. The script classifies the diff itself and ends `not-run` below `CRITICAL`.

- **It is not an item of the self-check and gates nothing.** A surviving mutant, a `not-run` check, and an `incomplete` check never return `Blocked`, never change the code, and never delay the pull request beyond the run itself.
- **Record the verdict once.** The `Mutation check:` and `Mutation survivor:` lines go into **Testing** in the PR, and the `Mutation check:` field of the handoff carries the verdict, the caught, surviving, and not-measured counts, and the run time, so the later trial can weigh the cost.

## The boundary

- **It is not a review.** It invokes no review skill, produces no severity-graded findings, and gates nothing on a finding count. List judgments requiring independent review separately.
- **It does not run the build.** The project's full gate runs once immediately before the merge (`references/quality-gates.md` *Gate placement — deferred to the merge boundary*); this pass runs the diff-targeted tests and the static analysis for the changed files, each through `<commands>/_shared/run-gate.sh --exclusive --command "<command>"` with `--resource test-services` for the tests and `--resource cpu` for the static analysis (`@skills/resolve-issue/references/quality-gates.md` *Targeted checks take the machine lock too*).
- **It never claims a verdict it did not produce.** The technical report says what this pass checked, never "code review clean" or "security review passed".

PR-comment processing via `@skills/process-code-review/SKILL.md` remains the path used **after** a PR exists; it is not part of this pre-PR pass because it requires an open PR to operate on.
