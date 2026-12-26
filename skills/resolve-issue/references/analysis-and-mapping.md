### Problem analysis

6. **Gate — assignment specificity.** Step 5 already mapped every scenario to a code path; this gate only decides how clear the *requirements* are, from the scenario table and the current requirements:
   - **Specific** — expected behavior is unambiguous for every scenario and the root cause (bugs) or target behavior (features) is explicitly stated. **Skip** `@skills/analyze-problem/SKILL.md`; use the scenario table plus current requirements as the input for step 7.
   - **General** — requirements are vague, acceptance criteria are missing, or the root cause is not identified (when in doubt, general). **Run** `@skills/analyze-problem/SKILL.md` over the issue description, scenario table, and current requirements, and use its output for step 7.
7. Review the input from step 6 and split the identified items into three groups (`@rules/compound-engineering/general.md` *The assignment is the scope*):
   - **In scope** — items that directly match the issue requirements; implemented.
   - **Pre-existing security vulnerabilities** — already in the affected files (see *Pre-existing issue handling* below); fixed in a **separate commit** in the same PR.
   - **Out of scope (deferred)** — valid findings outside the current issue (enhancements, refactors, and a future feature the assignment itself marks as later work); never implemented; added to the PR `## TODO` list **and filed as a follow-up issue when it clears the filing bar** of `@rules/compound-engineering/tracker.md` *File deferred points as follow-up tracker issues* (see *Deferred-item follow-up issues* below).

### Read, Map & Verify before implementing (mandatory pre-flight)

Reading, mapping, and verifying come first; implementing comes last. This pre-flight is **blocking** — do not add or modify a single line of production code until all three steps pass, and never act on an assumption you have not confirmed by reading the code. (The context preparation above maps scenarios to code paths; this gate grounds the actual implementation in the real files you are about to change.)

1. **Read** — open and read the actual files you will change and the code they depend on (callers, called methods, related tests, configuration, migrations). Confirm what the code does by reading it, not by guessing from names or the issue description.
2. **Map** — map the change's blast radius: every call site, caller, data-flow path, and existing test that the in-scope change touches, plus the existing logic to reuse: grep the whole project by behaviour, never by name (DRY), and keep simple, non-repeated logic inline (`@rules/php/core-standards.md` Design Principles).
   Then run a **completeness sweep** over the whole tree. Grep the entire repository for every name, pattern, convention, and section title the change renames, removes, or redefines — never only the files the assignment names, and never only the files you have already opened.
   Cover every file category the repository carries: source, tests, `rules/`, `skills/`, `agents/`, documentation, configuration, and generated assets such as `CHANGELOG.md` or `README.md`. Record the full match list before you edit anything, then classify each match as in scope for this change or as a stated exception. An incomplete sweep leaves a stale reference in a file nobody opened, and that reference surfaces later as a failing pinned test or a broken cross-reference.
   On a `STANDARD` or `CRITICAL` task, record the Map result through `@skills/blast-radius-analysis/SKILL.md`: it grades each impact, names the regression scenarios to test, and owns a scope change.
3. **Verify** — check your assumptions against the real code and its observed behavior (for bugs, reproduce the failure; for features, confirm the integration points exist as assumed). If reading and mapping contradict the issue framing or the scenario table, stop and surface the discrepancy instead of implementing on a wrong premise.

Only after Read, Map, and Verify are complete may implementation begin.

For repeated work across files or scenarios, follow `@rules/compound-engineering/orchestration.md` *Batch a whole change set — one phase, one set*: map the whole set before the phase, batch it through the existing edit, generation, validation, and review paths, and leave gate placement, TDD ordering, regression proof, and public-safe batch reporting to their owning contracts.
