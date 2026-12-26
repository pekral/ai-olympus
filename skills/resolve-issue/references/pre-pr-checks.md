## Pre-PR self-check (lightweight, deterministic)

After implementation, and **before creating the pull request**, verify only what must hold before the work is handed off.

Record each result in the handoff. Carry the reuse, entry-point and criterion evidence from `references/pre-pr-self-check.md` into **Testing** in the PR.

1. **Acceptance criteria are covered** — each maps to implemented behaviour and to a test exercising it with the data the assignment states.
2. **The tests covering the change were executed** — the diff-targeted selection, not the full build.
3. **Static analysis and the linters pass** for the changed files.
4. **No debug artifact survives** — no `dd()` / `dump()` / `var_dump()` / `console.log`, no commented-out block, no temporary or editor-backup file, no `[DEBUG-xxxx]` tag (`references/bug-diagnosis.md` step 6 prints nothing).
5. **No accidental file is staged** — no scratch file, no local config, no committed secret or `.env`.
6. **The diff matches the requested scope** — anything else is removed or recorded as a deferred follow-up (*Deferred-item follow-up issues* below).
7. **Nothing obviously warrants escalation** — say so in the handoff when the change turned out to touch a security boundary, a migration, or a payment path.
8. **Tests proven and intact** — `@skills/test-audit/references/test-integrity.md`.

On a `CRITICAL` change, also observe the strength of the tests with the observe-only mutation check (`@skills/test-audit/references/test-integrity.md` *The mutation check — observe only*). It never blocks the pull request.

**This is not a review, and it never substitutes for one.** It does **not** run `code-review` / `security-review` over its own diff, produces no severity-graded findings, and gates nothing on a finding count. Return unresolved judgment calls with their evidence.

**Blocked, not shipped.** When an item cannot be satisfied — a criterion lacks implementation or a proving test with its stated data, the tests covering the change fail, static analysis is red — stop as **Blocked** and surface it rather than opening a pull request that knowingly carries it. The procedure, the boundary, and what the removed duplicate review cost live in `references/pre-pr-self-check.md`. Prevention proposal sources also need the `references/safeguard-implementation.md` proofs.
