# Code Review — Specialized Reviews

Referenced from `@skills/code-review/SKILL.md` *Specialized Reviews*. The sets below were extracted from the skill body to keep the skill within the skill-check token budget; the skill references them by name. Run them exactly as if they were inline in the review skill.

## Specialized Reviews

**The lenses are split by view (issue #763).** A *Parallel CR round* runs the lenses of a review as independent views, each in its own agent, against the same head SHA. Each view reads only the lens file it runs. This file keeps the security lenses, the index below, and the sections every view shares (*Skills deliberately not run*, *Highest-Priority Fast Track*).

| View | Agent | Lens file | Lenses |
|---|---|---|---|
| Assignment | `bebop` | `commands/_shared/orchestration/review-lenses-assignment.inc` | `prepare-issue-context` pre-flight, `assignment-compliance-check`, `analyze-problem` (assignment conformance), the *Affected behaviour outside the diff* walk |
| Quality | `rocksteady` | `commands/_shared/orchestration/review-lenses-quality.inc` | `code-review` (architecture, DRY, `rules/**`), `simplification-audit` `MODE=cr`, `api-review`, and the conditional frontend, cache, container, build, latency, memory, atomicity, SEO, payment, I/O, and safeguard lenses |
| Quality, on demand | `rocksteady` | `commands/_shared/orchestration/review-lenses-database.inc` | the database lenses, read only when the diff matches the database trigger; `casey` reads the same file for the database report |
| Test | `baxter` | `commands/_shared/orchestration/review-lenses-tests.inc` | the changed-line coverage gate, the test-integrity scan, the test-value lens of `test-audit` |
| Security | `splinter` | this file | every security lens below |

- **The security lenses belong to `splinter` in a round where it runs.** `security-review`, `security-audit` in its *Diff mode*, `laravel-security`, `security-bounty-hunter`, `security-threat-analysis`, `laravel-authorization-review`, and `git-history-exposure-audit` in its *Review mode* run in `splinter` (`agents/splinter.md`), and `leonardo` runs none of them in that round (`commands/_shared/orchestration/splinter-not-run.inc` owns the one exception).
- **One lens, one view.** A lens never runs in two views, so the same line never lands two findings from one lens. Two views can still read one line for different dimensions. Merge those findings by the rule *Merging the round views into the one CR comment* of `@rules/code-review/review-process.md`.
- **A standalone review runs every lens file itself.** Without a round, `leonardo` reads the four lens files and this file and runs the lenses one after another (`commands/_shared/orchestration/tracker-review-lenses.inc`).
- **Atomicity runs once.** `rocksteady` owns it when the quality view runs. `leonardo` consumes that result without rerunning it; on a standalone review or quality-view fallback, `leonardo` runs it once.

- Always run (security lenses; `splinter` runs each of them in a round, `leonardo` runs them on a standalone review and on the fallback of `commands/_shared/orchestration/splinter-not-run.inc`):
    - @skills/security-review/SKILL.md — **owned by `splinter` in a round where it runs, and skipped when `SECURITY_OWNER=leonardo` is set by the caller.** When a **separate, concurrent** agent owns the security review, an inline pass repeats the same full review over the same diff and lands the same findings twice; the duplicate is added latency, not added coverage. **`splinter` is that agent in a *Parallel CR round***, so `leonardo` runs no security lens there. **Absence of the flag means it runs**, and so does a round whose `splinter` view did not run or is inconclusive: it hands the full security lens set back to `leonardo` (`commands/_shared/orchestration/splinter-not-run.inc`), and a standalone review has no concurrent pass. Coverage never drops because someone forgot to set a flag. **No agent this package ships sets `SECURITY_OWNER`** (issue #179).
The flag is for an external caller that genuinely runs a concurrent pass. When the lens is skipped, say so on the summary line (`security: owned by splinter`, or `security: owned by leonardo` for the flag) so the PR comment never implies a security pass that did not happen here.
When `leonardo` runs the lens (the fallback or a standalone review), it runs exactly once over the current diff, and its findings land in the one review comment of this run.
    - @skills/security-audit/SKILL.md in its *Diff mode* — **always run, never skipped**, also when `SECURITY_OWNER` is set (`@rules/code-review/general.md` *Security is the most important part of every review*). Run it inline in this same context, after `security-review`, in sequential passes and never as a subagent. Fold its findings into the security findings of the one review comment. A finding `security-review` already raises on the same line is raised once.
    - @skills/git-history-exposure-audit/SKILL.md in its *Review mode* — **always run when the reviewed repository is public on GitHub, never skipped there**, also when `SECURITY_OWNER` is set (`@rules/code-review/general.md` *Security is the most important part of every review*). Run it inline in this same context, after `security-audit`. The skill owns the visibility check, the trusted script copy, the commands, the severity, and the published shape of a finding. Fold its findings into the security findings of the one review comment. On a private repository render its one not-run line instead.

- Run conditionally (security lenses, with the same owners):
    - **Authorization surface detected in the diff → the authorization lens runs, on a Laravel project.** Trigger it whenever the diff adds or modifies any of: a file under `routes/**`, a controller under `app/Http/Controllers/**`, a single-action `__invoke()` request handler, a Livewire component under `app/Livewire/**` or `app/Http/Livewire/**`, a policy under `app/Policies/**`, a `Gate::define` / `Gate::allows` / `Gate::authorize` call, an `authorize(` / `can(` / `cannot(` call, a `->middleware(` declaration, a route-model-bound method signature, a FormRequest `authorize()` method, an API Resource under `app/Http/Resources/**`, or an Eloquent read that reaches a caller (`find`, `findOrFail`, `firstOrFail`, `where(...)->get()`) inside any of those files.
That pattern list is the whole gate and it decides *whether* the lens runs: **a diff matching none of those patterns runs no authorization lens at all** — a change confined to a migration, a console command, a factory, or a Blade partial never triggers one. The gate is independent of every other conditional trigger, so a diff that touches a controller *and* a migration runs this lens alongside the engine-resolved DB lens.
        - **Project is not Laravel → skip, silently.** Resolve it exactly as the architecture walk does — `laravel/framework` absent from `composer.json` `require`, per `@rules/code-review/core-analysis.md` *Architecture conformance (Laravel)* — never from a filename that looks Laravel-shaped. The lens reads `php artisan route:list --json`, which no other framework answers.
        - **Laravel project → `@skills/laravel-authorization-review/SKILL.md` with `MODE=cr`** — that skill's own read-only contract: the lens returns findings as markdown, edits no route, controller, or policy, and runs exactly one command, the read-only `php artisan route:list --json`. It walks the four authorization layers of every route the diff touches — authentication middleware → policy / gate authorization → **object scoping** → API Resource output — and reports the one category a scanner structurally cannot decide: **broken object-level authorization (IDOR / BOLA)**, a record resolved by route-model binding or by an actor-supplied id and never scoped to the actor who asked for it.
        - **Scope is the diff, never the whole route table.** The skill's step 1.3 intersects the route inventory with the changed files, and in `MODE=cr` that intersection is mandatory: the review reports on the routes this pull request touched and never on a pre-existing route it did not. The per-route coverage map the skill renders in its audit mode is not rendered on a CR.
        - **`route:list` will not boot → the lens still runs**, on the static fallback the skill defines in step 1.4 (parse `routes/*.php`, grep `Route::` and middleware). It reports that fallback on the `Not verified:` header line per `@rules/code-review/general.md` *Safety* (`Not verified: route middleware — php artisan route:list did not boot; routes read statically.`) and moves every structural finding to the open-point class, exactly as the skill prescribes. A lens that cannot reach ground truth reports only what the static read verified; it never reports nothing.
        - **Both outcomes of each decision step are answered**, so no authorization surface is left with no lens and no non-Laravel diff picks one up.
Fold every finding it produces into the standard **Critical / Moderate** buckets of `## Findings`, each carrying the usual reproducer fields (Faulty Example / Expected Behavior / Test Hint / Suggested Fix). The skill's evidence classes map onto that severity scale exactly as its own *Evidence & honesty* section prescribes — a verified unscoped object read reachable by an authenticated stranger is **Critical**; a route whose exposure rests on a point the code does not settle is reported at the severity its verified facts support, with that point under *Not verified*, and never promoted to close the gap. This trigger introduces **no** new report section and **no** new header line beyond the `Not verified:` one the fallback above already uses.
**These are security findings, so they are never filtered.** Clause **(S1)** of `@rules/code-review/general.md` *Assignment-Declared Test-Only Conditions — Exclusion Gate (issue #17)* already names this lens: no finding it produces is excluded per an assignment declaration, deferred into a cap-round sub-issue, or dropped at any severity.
**Gating — one finding per violation, never two.** `@skills/security-review/SKILL.md` reads the same diff from the always-run set and lists *missing authorization (IDOR / BOLA)* among its own categories. **This lens owns object-level authorization** — whether the record a changed route reads, returns, or writes is scoped to its actor, and whether that route's middleware / policy / gate chain authorizes at all. The security review keeps every other category it owns and never restates an object-scoping defect this lens already raised on the same line; when both would report the same missing scope, the authorization lens's finding is the one published, because it is the one anchored to a real route plus a cited `file:line`.
 `@rules/security/backend.md` stays the rule the finding cites, whichever lens raises it.


## Database report — the `casey` agent

The database lenses and the advisory database report moved to `commands/_shared/orchestration/review-lenses-database.inc`, so that only `casey` and a quality view whose diff matches the database trigger read them. The section of that file named *Database report — the `casey` agent* is the one owner of the report, its parts, its critical bar, and its gating. This heading stays so that every citation of this file resolves.

## Skills deliberately not run

The set above says which skills a code review runs. This section says which ones it does **not** run as a lens over the diff, and why. Without it, every analysis of the CR set re-derives the same exclusions from scratch, and nothing stops a skill that writes to the working tree from being added to a review `leonardo` performs read-only.

**Read the groups below as a rule, never as an inventory.** The names in each group are today's members. The criterion on each group is what classifies a skill this repository does not carry yet. Ask the four questions in this order and stop at the first `yes`:

1. **Does it move the run's own artifact forward** — produce the diff, change the pull request's review state, publish the run's summary, or merge it? → **group 4**.
2. **Does it write to the working tree** — author or edit code, tests, or project assets? → **group 1**.
3. **Does it need a running application** — an HTTP request, a browser, a queue, or runtime telemetry? → **group 2**.
4. **Is its output something other than findings on the changed lines?** → **group 3**.

The order carries weight, because the questions overlap. A pipeline phase such as `resolve-issue` also writes code. A skill that writes code also produces something other than findings. Asking the questions in this order gives one answer per skill, so a new skill is classified without further analysis.

A skill that answers `no` four times is a candidate lens rather than an excluded one. Take it through *Adding a `MODE=cr` lens* below instead of adding it to a group here.

### Group 1 — writes to the working tree, so it belongs to a write-capable agent

Criterion: the skill authors or edits files — code, tests, documents, or any other project asset. Most of these belong to `donatello`. `leonardo` is read-only (`agents/leonardo.md`), so a lens that proposes a write must never perform one in a review. Intent does not make such a skill safe here; the mode contract in *Adding a `MODE=cr` lens* below is what does.

**Question 2 puts a skill here even when a later group also describes it.** The questions overlap, so a skill that writes a file and produces something other than findings answers `yes` twice, and the order decides. Every bullet below that also matches a later group says so, so the reader sees the overlap resolved instead of hidden. This group is also the one the guard in `tests/Installer/AgentsTest.php` reads, so a skill parked in a later group by mistake is a skill the guard stops covering.

- `create-test`, `create-missing-tests-in-pr`, `rewrite-tests-pest` — each authors or rewrites test files.
- `test-driven-development` — drives a red / green / refactor cycle that writes both the test and the code.
- `understand-propose-implement-verify` — implements the proposal it produces.
- `frontend-design-direction` — chooses a UI direction and then builds it (*"Build the actual usable experience"*). It also matches group 3's shape, because a design direction is a judgment rather than a finding on a changed line. Question 2 is asked before question 4, so it lands here.
- `page-redesign` — writes the redesign proposal, one HTML mockup per state, and the rendered preview PNGs. It also matches group 3's shape, because a layout proposal is not a finding on a changed line. Question 2 is asked before question 4, so it lands here.
- `skill-creator` — writes `skills/<slug>/SKILL.md` and edits the changelog and the readme. It also matches group 3's shape, because a new skill is not a finding on a changed line. Question 2 is asked before question 4, so it lands here.
- `diagram-design`, `frontend-slides` — each ships a self-contained HTML file, one diagram or one deck per file. They also match group 3's shape, because a picture and a deck are not findings on changed lines. Question 2 is asked before question 4, so they land here.
- `product-capability` — writes its plan to a durable file (`PRODUCT.md`, or a capability document under `docs/`). It also matches group 3's shape, because a capability plan is not a finding on a changed line. Question 2 is asked before question 4, so it lands here.
- `web-article-writer` — writes the article into the target website project, which its `## Output Format` states outright (*"write only the files requested and follow the verified project structure"*). It also matches group 3's shape, because a published article is not a finding on a changed line. Question 2 is asked before question 4, so it lands here.
- `x-brand-writing` — writes host-scoped style preferences after feedback, and its copy output is not a finding on changed lines. Question 2 is asked before question 4, so it lands here.
- `e2e-testing` — authors Playwright `*.spec.ts` files. It also matches group 2's shape, because those tests only produce evidence against a running application, which is why `agents/raphael.md` runs them and `agents/donatello.md` writes them. Question 2 is asked before question 3, so it lands here.
- `class-refactoring`, `refactor-entry-point-to-action` — each restructures production code. Each keeps a read-only `MODE=cr` contract for a caller that wants a proposal, but no review invokes it, so question 2's answer — they write code — places them here.
- `laravel-architecture-guard` — writes architecture tests into the project's suite. It also matches group 3's shape, because a layer rule is not a finding on a changed line. Question 2 is asked before question 4, so it lands here.
- `composer-update-pr` — runs `composer update` and `composer bump`, which rewrite `composer.json` and `composer.lock`, and commits the result. It also matches group 4's shape, because it opens a pull request, but that pull request is not the artifact of the run under review. Question 2 is asked before question 4, so it lands here.
- `git-workflow` — resolves conflicts and undoes commits, so it rewrites the working tree itself. `cleanup-local-branches` stays in group 3 because it deletes local refs and edits no file: acting on git metadata is not a write to the tree, and the two bullets read together are what draws that line.

### Group 2 — needs a running application, so it belongs to `raphael`

Criterion: the skill's evidence comes from a live instance — an HTTP request, a browser, a queue, or runtime telemetry. A code review reads a diff and has no running instance to read.

- `laravel-telescope` — reads telemetry that a live application recorded, and writes nothing itself, so question 2 passes it on to question 3.
- `interactive-testing` — exercises a live application through the testing agent's own interactive browser and reports observed acceptance results; it does not edit the implementation.

### Group 3 — its output is not findings on the changed lines

Criterion: the skill's unit of work is the whole repository, a document, a tracker artifact, or the local git state — not the lines this diff added or modified. A review that ran one would report on code the pull request never touched, which `agents/leonardo.md` *Review scope — the current diff only* forbids.

- `simplification-audit` in its audit mode — audits the whole codebase rather than a diff, so it would report on code the pull request never touched. Its *Diff mode* is the always-run lens above, and only the audit mode stays excluded.
- `tester-cookbook` — writes a QA report for a human tester and posts it as a tracker comment.
- `analyze-support-issue` — analyses a support issue and publishes a tracker comment. It may reproduce a case locally, but its evidence never depends on a running application, so question 3 passes it on to question 4.
- `smartest-project-addition` — proposes the next addition to this package.
- `github-issue-triage`, `github-release-roadmap`, `create-issue`, `create-issues-from-text` — produce tracker artifacts. The review calls none of them, because a code review proposes and files no follow-up issue (`@rules/code-review/general.md` *What a code review checks, and nothing else*).
- `laravel-horizon-audit` — audits the queue, supervisor, and process configuration of the whole repository, so a review would report on files the pull request never touched. Its default mode is static and read-only.
- `laravel-public-files-audit` in its static and runtime modes — audits every file the web root serves, so a review would report on files the pull request never touched. Its *Review mode* runs in the independent security view of `splinter` (`agents/splinter.md` *Workflow* step 3), never in this set.
- `unslop` — rewrites the prose of a text before it is published. Its output is an edited text, not a finding on a changed line, and it writes no file.
- `cleanup-local-branches` — deletes local branch refs. It writes no file, which is what keeps it here while `git-workflow` sits in group 1.

### Group 4 — moves the run's own artifact forward

Criterion: the skill produces or advances the very artifact under review, rather than reading it. The review may invoke such a skill, and it still never reads the diff to produce findings. A skill in this group does **not** leave it by gaining a `MODE=cr` section: a phase is not a lens.

- `resolve-issue` — the implementation phase that produced the diff under review.
- `process-code-review` — drives the convergence loop this review feeds, and promotes the pull request out of Draft.
- `verify-merge-readiness` — drives the issue and pull request to a merge-ready state without merging it.
- `do-it` — turns free-form instructions into issues and drives each one to a converged pull request through `krang`. It also creates tracker artifacts, but question 1 is asked before question 2, so it lands here.
- `deliver-page-redesign` — drives one page redesign from its URL to a reviewed and browser-verified pull request. It also writes code through `donatello`, but question 1 is asked before question 2, so it lands here.
- `test-assignment` — tests one task's pull request against its assignment and publishes the test report, or in `fix` mode continues through `verify-merge-readiness`. It also writes tests through `donatello` and needs a running application through `raphael`, but question 1 is asked before questions 2 and 3, so it lands here.
- `pr-summary` — publishes the run's non-technical tracker summary.
- `merge-github-pr` — merges the pull request after the review converges.
- `merge-github-pr-fast` — merges a hotfix pull request on the user's explicit `/merge-github-pr-fast` command, with one security-only check of the diff in place of the converged review. No review run starts it.
- `publish-github-release` — merges the release pull request and publishes the tag and the GitHub release on the user's explicit `/publish-github-release` command. No review run starts it.
- `merge-review-comments` — merges the review comments of one tracker item into one comment on the operator's explicit `/merge-review-comments` command. It reads and rewrites the published review comments, and no review run starts it.
- `mark-ready-to-deploy` — marks the pull request and its linked tasks ready to deploy and assigns them back to the pull-request author, only on the operator's own word in the chat of the session. No review run starts it.
- `auto-interactive-testing` — works through the open `interactive-testing` issues: it merges the fix for every defect it meets through `krang` and `merge-github-pr`, then publishes each issue's verdicts and closes the issue. It also writes code through `krang` and needs a running application through `interactive-testing`, but question 1 is asked before questions 2 and 3, so it lands here.

### Adding a `MODE=cr` lens — what moves a skill out of groups 1–3

This is the path every conditional lens in the set above already took. A skill leaves this section only when all four of the following exist. Three of them are additions; the fourth is the deletion that keeps the two lists from disagreeing.

1. **A `MODE=cr` section in the skill itself**, stating the read-only contract in the skill's own words: it modifies no project file, authors no test, stages / commits / pushes nothing, runs no fixer or checker, scopes the analysis to the lines the diff added or modified, and returns its findings as markdown. Every instruction that would touch a file is emitted as a written proposal instead.
2. **A trigger under *Specialized Reviews* above**, naming the diff patterns that run the lens and stating in its own sentence that a diff matching none of them runs no such lens at all. The silence on a non-matching diff is written down, never inferred.
3. **A gating paragraph** against every owner that already reads the same lines, dividing the *dimensions* of the change rather than its lines, so one defect is never reported twice.
4. **Removal of the skill from its group above**, so this section and the set above never name the same skill. A skill whose other mode stays excluded keeps one bullet for that mode only, and the bullet says so.

Item 1 on its own is not enough. A skill that gains a read-only mode and no trigger is a lens that nothing ever runs.

## Highest-Priority Fast Track

Referenced from `@skills/code-review/SKILL.md` *Highest-Priority Fast Track*. Run it exactly as if it were inline in the review skill.

Apply this subsection only when the source issue is flagged as **highest priority**, so the bug fix can deploy as fast as possible without sacrificing the Critical / Moderate gate.

1. **Detect highest priority** from the issue context already loaded under **Issue Context Analysis**:
   - **GitHub:** any label whose name matches (case-insensitively) `priority: highest`, `priority/highest`, `priority-highest`, `p0`, `urgent`, or `blocker`.
   - **JIRA:** the native `priority` field equals `Highest` or `Blocker`.
   - **Bugsnag:** the linked GitHub issue carries one of the GitHub labels above.
   If no signal matches, skip the rest of this subsection and run the review normally.
2. **Narrow the review scope** to whatever directly affects the bug fix and its safe deployment. Out-of-scope improvements the diff merely happens to sit near are never blockers — they are dropped (`@rules/code-review/general.md` *What a code review checks, and nothing else*).
3. **Keep the resolution gate at Critical and Moderate.** No widening, no narrowing — those two severities still block the merge, exactly as in the default flow. State this explicitly in the review header so the caller does not have to infer it.
4. Critical and Moderate findings, the **Architecture conformance** walk-through, the **Coverage gate**, the **Database Analysis** section, and every **Specialized Review** that the diff triggers stay mandatory and blocking — fast-track never skips them.
5. **Record the fast-track decision** in the review output: the matched signal (label name or JIRA priority value) and a one-line reminder that the gate remained Critical + Moderate.
