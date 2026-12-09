# Tracker review lenses

### 3. Run Reviews

Run each applicable lens once. Use the verified assignment result under *Krang's assignment review* of `review-lenses-assignment.inc` in Leonardo’s routed round. Direct skill invocations run the assignment procedure in the root session. Leonardo runs the technical lenses inline. Share the bound assignment, head, diff, and parsed review across all checks. Use `commands/_shared/orchestration/specialized-reviews.inc` for the lens index and triggers. The wrapper and its base skill share results for overlapping entries. Leonardo consolidates every finding and publishes according to step 4.

- Always obtain these results. Reuse the bound assignment outputs where the assignment contract applies:
    - `@skills/assignment-compliance-check/SKILL.md` — non-technical business-logic vs assignment check. The skill **does not publish anywhere itself** — it returns the assembled `## Assignment Compliance` markdown block on every run that has a linked tracker, carrying exactly one of three verdicts (every acceptance criterion met / a named criterion not met and what is missing / the assignment states no explicit criteria plus the basis the state was judged on), or the status `no linked issue — assignment compliance skipped` when no linked tracker exists.
The CR wrapper passes the returned block as an embedded block to `@skills/pr-summary/SKILL.md`, so each tracker receives **one consolidated comment** per CR run that always states whether the assignment was met — on the skip status there is no tracker comment at all and the wrapper surfaces the status on the GitHub PR comment summary line. **Do not embed** the block into the GitHub PR comment — keep the PR comment focused on technical findings and surface the consolidated-comment status in the summary line.
    - `@skills/code-review/SKILL.md`
    - `@skills/analyze-problem/SKILL.md` — **always run, scoped to assignment conformance**, invoked by Krang read-only (analysis-only — no plan artifact, no code / git writes). Compares the loaded assignment's requirements / acceptance criteria / expected behavior against what the PR diff actually implements and raises every unmet requirement as a **Critical** finding with reproducer fields on the GitHub PR comment. Canonical definition lives in `@skills/code-review/SKILL.md` Specialized Reviews → Always run; it is distinct from the per-Critical-finding verification and must not duplicate gaps already raised by `assignment-compliance-check`.
    - `@skills/security-review/SKILL.md` — run inline and keep its evidence for the current review.

- Run conditionally:
    - **Database operations detected in the diff.** Resolve the engine once, then apply the gating query, schema and advisory analysis in `commands/_shared/orchestration/review-lenses-database.inc`. The NoSQL trigger is independent.
On PostgreSQL, capture the lens's findings and surface them on the GitHub PR comment under the dedicated `## Database Analysis` section (see Output Rules) — never silently fold them into the Critical / Moderate buckets. On MySQL / MariaDB a second, independent trigger — a migration, an upsert, a JSON column, a full-text index, a partition definition, deadlock handling, or read/write splitting — runs `@skills/mysql-patterns/SKILL.md` with `MODE=cr` inline; its findings land in that same single section, never a second one. The non-technical tracker comment **does not** carry this section (it stays plain-language via `pr-summary`).
    - Third-party API or service changes → ensure the **Third-Party API & Service Analysis** step from `@skills/code-review/SKILL.md` is executed for the diff, including the ordered documentation source walk (step 2) and, when it resolves no reference, the blocking documentation request (step 7). Capture every request and publish it on the GitHub PR comment under `## Documentation Requests` (see Output Rules) — the PR comment is the surface the change's author reads, so a request that never reaches it leaves the accompanying Moderate finding unanswerable.

#### Reuse-first gate (PR diff only)

1. Restrict the analysis to lines added or modified in the PR — never review untouched code.
2. Apply the **reuse-first gate** from `@rules/code-review/general.md` *Reuse Existing Logic* to every block of new or modified logic on the diff: first verify the new logic is necessary to satisfy the assignment at all (an existing helper / Service / Action / Data Builder / DTO / trait / ModelManager / Repository / scope may already fulfil it), then, when some logic is genuinely needed, check whether an equivalent implementation already exists to reuse. Either way the finding is a rule violation in the standard severity buckets, at the severity `@rules/code-review/core-analysis.md` *Reuse of existing logic* declares.


### Coverage deferral

Only the sanctioned isolated-worktree exception in `@rules/code-review/review-process.md` *Validation & Coverage Gate* permits a savings-mode `deferred to donatello` verdict (non-Critical). Supply the original header and render `Coverage: deferred to donatello (isolated worktree, no vendor/)`. Keep the executed result in the scoped-validation handoff. Ordinary missing coverage or unavailable tooling remains Critical. Use exactly the supplied header in the tracker output.
