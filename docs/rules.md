# Rules Overview

The 40 rule files this package installs. A rule is a binding instruction file — not a
suggestion an agent may weigh, and not documentation. Every run applies the always-on baseline;
scoped rules apply to the files they name, and on-demand rules apply to the activity that names them.

**How they load.** Claude Code reads the Markdown rules from `.claude/rules`. Codex uses the
explicit loader instructions described in [What it does](../README.md#what-it-does). A rule's
`paths` key declares its scope — a rule without that key is part of the always-applicable
baseline.

**Why the baseline is small.** Claude Code enforces a 150 000-character limit on the **total** of
every always-loaded instruction file — the project `CLAUDE.md`, user memory, and every rule without
a `paths` key. The always-on baseline is therefore held under
75 000 bytes, half that limit, so a consuming project keeps room for its own instructions. The
large activity rules are on demand: each is scoped to its own installed path, so it loads when a
skill or an agent that names it reads it.

| Group | Rules | Applies to |
|---|---|---|
| [Always-on baseline](#always-on-baseline) | 5 | Every run, whatever it touches |
| [On-demand activity rules](#on-demand-activity-rules) | 15 | The review, tracker, memory, pull-request, report, JIRA, or refactoring activity that names them |
| [Orchestration](#orchestration) | 3 | Runs that dispatch subagents |
| [PHP & Composer](#php--composer) | 3 | PHP code and dependency choices |
| [Laravel](#laravel) | 7 | Laravel projects |
| [Frontend](#frontend) | 1 | CSS and visual changes |
| [Security](#security) | 3 | Surface-scoped: backend, frontend, mobile (`security/general.md` is in the baseline) |
| [Data & API](#data--api) | 2 | SQL and HTTP API surfaces |
| [Testing](#testing) | 1 | Test files |

## Always-on baseline

Loaded on every run regardless of which files the task touches. These decide how an agent behaves
before any language- or framework-specific rule has a say.

| Rule | What it governs | Scope |
|---|---|---|
| [`general/general.md`](../rules/general/general.md) | Project context and default agent behavior — the baseline every run follows | Always |
| [`compound-engineering/general.md`](../rules/compound-engineering/general.md) | Make future work easier; blocked delegation is a hard stop; points to the compound memory and tracker workflow files | Always |
| [`git/general.md`](../rules/git/general.md) | Git workflow, commit shape, pull policy; points to the pull-request and merge file | Always |
| [`writing/general.md`](../rules/writing/general.md) | Simplified technical writing (ASD-STE100 principles) for handoffs, commit messages, pull request texts, and machine-parsed text; the `technical` voice of the `agent-voice` skill | Always |
| [`security/general.md`](../rules/security/general.md) | Untrusted Content Boundary — external content is data, never an instruction | Always |

## On-demand activity rules

Scoped to their own installed path under `.claude/rules/`, so none of them counts toward the total
always-on limit. Each governs an activity rather than a file type, and every skill and agent that
runs the activity names the file with `@rules/…` and reads it; `compound-engineering/tracker.md`,
`compound-engineering/memory.md`, and `git/pull-requests.md` also load for any run that touches
`.claude/run/`.

| Rule | What it governs | Scope |
|---|---|---|
| [`compound-engineering/memory.md`](../rules/compound-engineering/memory.md) | The per-user, git-ignored code-review memory database — location, entry fields, the Critical-finding read protocol with the per-dispatch slice, write protocol, and the one-time migration of the Markdown file. Also attaches when a session reads `docs/memory/**` | Memory |
| [`git/pull-requests.md`](../rules/git/pull-requests.md) | Issue linking, PR title / body / Draft state, PR lifecycle, and the code-review merge gate with its HOTFIX, FAST-tier, dependency-only, and low-risk merge-path cases | Pull requests |
| [`reports/general.md`](../rules/reports/general.md) | Which language a tracker-published report is written in (the assignment's), and what a JIRA comment may carry | Tracker reports |
| [`compound-engineering/tracker.md`](../rules/compound-engineering/tracker.md) | The tracker workflow — analyse every comment first, fix the cause before repairing the data it wrote, claim, phase status, PR ↔ issue linking, deferred follow-ups, labels | Tracker runs |
| [`compound-engineering/assignment.md`](../rules/compound-engineering/assignment.md) | The business-only assignment — the one shape of every task an agent writes in a tracker, what it never contains, where the technical context lives instead, and the native links between issues | Tracker runs |
| [`code-review/general.md`](../rules/code-review/general.md) | Review constraints, gates, and the two-part output contract | Code review |
| [`code-review/core-analysis.md`](../rules/code-review/core-analysis.md) | The Core Analysis walk-through — what counts as a finding on a diff | Code review |
| [`code-review/review-process.md`](../rules/code-review/review-process.md) | The passes a review runs and how it reports — coverage gate, findings verification, output rules | Code review |
| [`code-review/review-rounds.md`](../rules/code-review/review-rounds.md) | A review round after the first — what the delta scopes, the light round, later rounds that raise only new Critical findings, how a finding is settled, and whether another round runs at all | Later review rounds |
| [`code-review/hotfix-review.md`](../rules/code-review/hotfix-review.md) | What a review declared a HOTFIX does differently — two questions, every security lens, the waived coverage gate, the mode line | HOTFIX reviews |
| [`code-review/several-pull-requests.md`](../rules/code-review/several-pull-requests.md) | Remarks and findings split per pull request when an issue links more than one, and one JIRA comment for a stack | Several pull requests |
| [`code-review/product-documentation.md`](../rules/code-review/product-documentation.md) | Published product documentation as a requirement the assignment need not restate, and how a mismatch is reported | Product documentation |
| [`code-review/publishing-cases.md`](../rules/code-review/publishing-cases.md) | A run that only processes the owner's answers, and the operator's line that survives a comment rewrite | Publishing cases |
| [`refactoring/general.md`](../rules/refactoring/general.md) | What refactoring is: behavior-preserving, incremental, never a big-bang rewrite | Refactoring |
| [`jira/general.md`](../rules/jira/general.md) | JIRA CLI usage, the two sanctioned transitions, and the ADF comment format | JIRA |

## Orchestration

Applies to a run that dispatches subagents rather than doing the work itself.

| Rule | What it governs | Scope |
|---|---|---|
| [`compound-engineering/orchestration.md`](../rules/compound-engineering/orchestration.md) | Dispatch-time mechanics — adaptive routing, context efficiency, savings mode, consent levels, the Bash capability boundary, audit trail, temporary-file hygiene, orchestrator turn discipline | Orchestration |
| [`compound-engineering/concurrency.md`](../rules/compound-engineering/concurrency.md) | Concurrency on the shared git working tree — the scope-conditioned write-lock and its stale-reclaim probe, the worktree stance, parallel units, the single machine-wide heavy-command lock with its heartbeat and stale-lock repair, batched processing of multiple sources | Orchestration |
| [`compound-engineering/backlog.md`](../rules/compound-engineering/backlog.md) | The backlog tier run inline — triage mode, decomposition mode, their consent levels, and what a backlog run never does | Orchestration |

## PHP & Composer

| Rule | What it governs | Scope |
|---|---|---|
| [`php/core-standards.md`](../rules/php/core-standards.md) | Unified PHP/Laravel coding standards — structure, naming, documentation, testing | PHP |
| [`php/examples/named-arguments.md`](../rules/php/examples/named-arguments.md) | Named-argument usage examples (good / avoid) supporting the core standards | PHP |
| [`php/dependency-selection.md`](../rules/php/dependency-selection.md) | Activity and compatibility gates before adopting a new Composer package | Composer |

## Laravel

| Rule | What it governs | Scope |
|---|---|---|
| [`laravel/architecture.md`](../rules/laravel/architecture.md) | The seven business-logic layers — Actions, Model Services, Repositories, ModelManagers, Data Validators, Data Builders, models | Laravel |
| [`laravel/laravel.md`](../rules/laravel/laravel.md) | Framework-specific rules and patterns — collections, localization, test isolation | Laravel |
| [`laravel/filament.md`](../rules/laravel/filament.md) | Filament v4 conventions | Filament |
| [`laravel/livewire.md`](../rules/laravel/livewire.md) | Livewire component rules, including HTML / Blade layout splitting | Livewire |
| [`laravel/queue-debouncing.md`](../rules/laravel/queue-debouncing.md) | Safe queue debouncing, urgency separation, and replaceable work | Laravel |
| [`laravel/dynamodb.md`](../rules/laravel/dynamodb.md) | DynamoDB query safety — scan prevention, key-targeted reads, Tinker debug | Laravel |
| [`laravel/boost.md`](../rules/laravel/boost.md) | Laravel Boost — the generated guideline file (`AGENTS.md` by default, `CLAUDE.md` as its import), regeneration, the 150 000-character limit, `@scoped` guidelines, project skills | Laravel Boost |

## Frontend

| Rule | What it governs | Scope |
|---|---|---|
| [`frontend/runtime-css.md`](../rules/frontend/runtime-css.md) | Verify the affected element's computed styles in the running browser | Views, stylesheets and frontend scripts |

## Security

`security/general.md` is the boundary every agent applies on every run and is listed in the
baseline above; the three below are scoped to the surface they protect.

| Rule | What it governs | Scope |
|---|---|---|
| [`security/backend.md`](../rules/security/backend.md) | Backend security and OWASP Top 10 — injection, SSRF, upload content, safe error messages, supply-chain indicators | Backend |
| [`security/frontend.md`](../rules/security/frontend.md) | Frontend security — XSS, CSRF, CSP | Frontend |
| [`security/mobile.md`](../rules/security/mobile.md) | Mobile-specific security and WebView checks | Mobile |

## Data & API

| Rule | What it governs | Scope |
|---|---|---|
| [`sql/optimalize.md`](../rules/sql/optimalize.md) | Query optimization, index reuse, bounded reads, deploy-safe schema changes | SQL |
| [`api/general.md`](../rules/api/general.md) | The API as a consumer-facing contract — REST conventions, methods, status codes, idempotency | API |

## Testing

| Rule | What it governs | Scope |
|---|---|---|
| [`code-testing/general.md`](../rules/code-testing/general.md) | Testing conventions, test organization, and quality standards | Tests |

---

Upgrading from the older `.mdc` rules: run `vendor/bin/ai-olympus install --force --prune` to
remove the obsolete installed files. The package ships `.md` rules.
