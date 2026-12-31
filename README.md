<div align="left">
<h1>AI Olympus</h1>

[![Latest Version on Packagist](https://img.shields.io/packagist/v/pekral/ai-olympus.svg?style=flat-square)](https://packagist.org/packages/pekral/ai-olympus)
[![MIT Licensed](https://img.shields.io/badge/license-MIT-brightgreen.svg?style=flat-square)](LICENSE)
[![Pull Request Quality Checks](https://github.com/pekral/ai-olympus/actions/workflows/pr.yml/badge.svg?branch=master)](https://github.com/pekral/ai-olympus/actions/workflows/pr.yml)
[![Total Downloads](https://img.shields.io/packagist/dt/pekral/ai-olympus.svg?style=flat-square)](https://packagist.org/packages/pekral/ai-olympus)

</div>

AI Olympus helps Laravel and PHP teams turn an issue into a reviewed and tested pull request in Claude Code, Codex, Cursor, or Google Antigravity.

![Claude Code session showing issue #911, fixes after review, 23 passing checks and PR #916 marked ready to merge](assets/demo-run.gif)

*48-second replay of the saved Claude Code session for [issue #911](https://github.com/pekral/ai-olympus/issues/911). Selected terminal frames show the work through [review](https://github.com/pekral/ai-olympus/pull/916#pullrequestreview-6336011298) and handoff of [PR #916](https://github.com/pekral/ai-olympus/pull/916). [GitHub output](assets/demo-run.svg) shows the separate merge.*

## Installation

```bash
composer require pekral/ai-olympus:dev-master --dev
composer olympus -- install --force
```

This needs PHP 8.2 or newer, Composer 2 and a current stable Rust toolchain with Cargo. The Composer plugin forwards installation to the Rust installer in [AI Team](https://github.com/agentic-vibes/ai-team/tree/main/src/deploy). The install command restores the [AI Team profile](https://github.com/agentic-vibes/ai-team/tree/main/profiles/olympus) and builds the pinned native components under `~/.local/bin`. The first run needs network access. `--force` replaces the rules, skills, and agents installed earlier, so save local customizations first. Restart the agent session after the installation. What the installer writes, every switch, and the configuration are in [`docs/installation.md`](docs/installation.md).

Krang uses AI Agent Router for stage selection. Install the six [Agentic Vibes](https://github.com/agentic-vibes) CLIs once per account from a trusted checkout. The installer verifies the release archives and leaves existing tools in place. It requires Bash, curl, unzip and SHA-256 support. The adapters use jq.

Run `~/.local/bin/ai-team install`.

In this repository, omit `vendor/pekral/ai-olympus/`. See [Krang component tests](CONTRIBUTING.md#krang-component-tests) for contracts, replay and metrics.

Once you trust the Composer plugin, it installs Skill Checker, AI Instruction Checker, AI Code Graph and AI Context Packer in the project's `.tools/` directory and checks them on subsequent installs and updates. [Supported platforms and offline behaviour](docs/installation.md#automatic-installation-via-composer-plugin).

## Why AI Olympus

The AI Olympus Composer plugin adds the coding-standard rules, reusable skills, and nine specialist agents to your project, and Claude Code, Codex, Cursor, or Google Antigravity loads them.

**Compared with plain Claude Code or Codex**

- **A fixed path from issue to pull request.** `krang` orchestrates, `donatello` implements and opens a Draft pull request, `leonardo` reviews it, `raphael` tests it on a local instance, and `april` reports to the tracker.
- **Gates that stay in place.** The workflows require tests for the changed behaviour and a review with zero Critical and no undeferred Moderate findings before merge. Merging itself needs an explicit request.
- **Effort that matches the task.** A deterministic script classifies each task as `FAST`, `STANDARD`, or `CRITICAL`. A README typo takes the short path, and a change to authentication, secrets, payments, or migrations always takes the full one. See [adaptive routing](#adaptive-routing--how-much-pipeline-a-task-gets).
- **Rules for the stack.** The agents read standards for PHP, Laravel, security, SQL, APIs, tests, git, and code review before they write.

**With Laravel Boost**

- **No fight over the instruction file.** Laravel Boost generates your project's guideline file (`AGENTS.md` by default, or `CLAUDE.md`) from `.ai/guidelines`. AI Olympus never generates a `CLAUDE.md` and never overwrites an existing `CLAUDE.md` or `AGENTS.md`.
- **Your guidelines win.** The block Boost composes counts as your own project instruction, so it takes precedence over the packaged rules. Only the security floor stays fixed.
- **Boost rules apply when `laravel/boost` is installed.** Agents edit the `.ai/guidelines` sources instead of the generated file, regenerate in the same commit, and keep the generated file under the 150 000-character limit of Claude Code. The code review raises a hand edit of a generated file as a Moderate finding. See [`rules/laravel/boost.md`](rules/laravel/boost.md).

Every project manifest key is listed in the [project manifest table](docs/installation.md#project-manifest), and every installer switch in the [CLI switches table](docs/installation.md#cli-switches).

## Install as a Claude Code plugin (no Composer)

Build the complete plugin locally from a trusted checkout. A GitHub-only checkout lacks the generated team profile. Use a current stable Rust toolchain with Cargo, Git and network access on the first run.

```sh
git clone https://github.com/pekral/ai-olympus.git
cd ai-olympus
cargo run --locked --manifest-path scripts/components/Cargo.toml
~/.local/bin/ai-team install
```

Open Claude Code in that directory and register the local marketplace.

```text
/plugin marketplace add .
/plugin install ai-olympus@ai-olympus
```

The assembled plugin loads all 83 skills, the nine agents, and the eight commands into Claude Code only. It does **not** load the rules: Claude Code reads neither `rules/` nor a `CLAUDE.md` out of a plugin directory. The opt-in security switches stay bound to the Composer installer, and a plugin install writes nothing to `.claude/settings.local.json`. See [which path to choose](docs/installation.md#which-path-to-choose).

## Quick start

In Claude Code, start the session as `krang`, so the session itself orchestrates and dispatches the specialists:

```text
claude --agent krang "resolve https://github.com/owner/repo/issues/123"
```

A command works in any session, because the session that receives it holds the `krang` role itself:

```text
/prepare-issue-for-merge https://github.com/owner/repo/issues/123
```

In Codex, invoke the matching skill with `$`:

```text
$verify-merge-readiness https://github.com/owner/repo/issues/123
```

Both entry points accept GitHub, JIRA and Bugsnag references. Bug preparation uses tracker fields
and the default branch's [`bug.labels` setting](rules/general/general.md#project-manifest). It verifies
a regression test and replays the reported scenario locally before review when the change has a UI
or HTTP API path and interactive testing is enabled. Preparation ends with `/report-code-review`,
which publishes the final report to the source tracker.

In Cursor and Google Antigravity, restart after installation and invoke the matching workflow from `.agents/skills`. See [where skills are installed](docs/installation.md#where-skills-are-installed) for generated rules and agent wrappers for each host.

The installer puts the same 83 skills, including their scripts and references, in `.claude/skills` and `.agents/skills`. Select the installed name offered by Codex if it includes a namespace. If newly installed skills do not appear, restart Codex.

To resolve an issue through the full pipeline, ask the root session to take the `krang` role and spawn the specialists itself:

```text
Follow .codex/commands/_shared/krang-workflow.inc as krang and resolve https://github.com/owner/repo/issues/123
```

With several references, or with the optional `--merge` flag, the same command prepares a batch: the session holds the `krang` role for every issue and runs one pipeline for each in its own git worktree, at most 3 at a time. Without `--merge` it stops before merge; with it, each unit rebases onto the latest default branch and merges through `merge-github-pr` with every gate unchanged.

```text
/prepare-issue-for-merge https://github.com/owner/repo/issues/123 https://github.com/owner/repo/issues/124 --merge
```

`/do-it` takes free-form instructions instead of a reference. It splits them into independently deliverable items, reuses the issue of an item that has one (after a trust check on its author), creates one GitHub issue for every other item, orders the queue by priority, difficulty, and duration, and runs every item to a converged pull request through the same batch mechanism. A new task from the issue tracker runs the pipeline of `/prepare-issue-for-merge`, and an item that only processes the code-review comments of a named pull request runs `/process-code-review` on it and creates no issue. It reports each item with its pull request, status, and blocker, and never merges.

```text
/do-it add the CSV export of orders, then a date filter for it, and fix the typo on the login page
```

Claude Code also accepts `/prepare-pr-for-merge` as an alias for `/prepare-issue-for-merge`. Both `/prepare-pr-for-merge` and `/report-code-review` start with the root session acting as `krang`.

The six command workflows have these Codex skill names; pass the same arguments after the name:

| Claude Code command | Codex skill |
|---|---|
| `/prepare-issue-for-merge` | `$verify-merge-readiness` |
| `/merge-next-issue` | `$merge-next-issue` |
| `/do-it` | `$do-it` |
| `/redesign-page` | `$deliver-page-redesign` |
| `/report-code-review` | `$code-review-github`, `$code-review-jira`, or `$code-review-bugsnag`, by tracker |
| `/test-assignment` | `$test-assignment` |

To publish a release, explicitly invoke `/publish-github-release <version>` in Claude Code or `$publish-github-release <version>` in Codex. The workflow checks the milestone, audits the release diff, and merges the release preparation before it creates the tag and GitHub release.

[`rules/compound-engineering/orchestration.md`](rules/compound-engineering/orchestration.md) *Starting the orchestrator — the top-level role and the nested hand-over* explains why `krang` is not started as a subagent.

`krang` routes implementation to `donatello`. It checks the versioned handoff against the active dispatch and current PR head. If PR creation is interrupted, the run looks up the recorded PR before creating one. See the [implementation handoff contract](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/commands/_shared/orchestration/implementation-handoff.inc).

When interactive testing is selected, `raphael` runs the walkthrough while `leonardo` reviews the same PR revision. `krang` gathers context, establishes the effective assignment, and decides whether the change meets it. `leonardo` consolidates quality, test, security, and applicable database findings. `april` can prepare the tracker draft during the round. Publication follows verification of the required review and walkthrough results. See the [review workflow contract](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/commands/_shared/krang-workflow.inc).

`krang` routes page redesign to `michelangelo`, and post-convergence tracker reporting to `april`. Merging requires an explicit request. For a hotfix, start the `merge-github-pr-fast` skill (`/merge-github-pr-fast` in Claude Code, `$merge-github-pr-fast` in Codex). It requires a completed security check with no Critical finding and either green CI or a passing full quality gate on the PR head.

Before code review, the workflow checks whether the pull request contains the current default-branch tip. With passing required CI on that tip and a clean rebase, the implementation agent rebases the original pull request, including a pull request from another author. The reviewer uses the verified new head. A stacked pull request is checked and reviewed against the tip of its own base branch, and it is never retargeted. See [pre-review branch currentness](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/code-review/references/pre-review-branch-currentness.md) for CI waits, billing exceptions and conflict handling.

## What it does

| Layer | What it is | Installed into |
|---|---|---|
| Rules | Project standards for PHP, Laravel, security, SQL, APIs, tests, git, and code review | `.claude/rules`, `.codex/rules`, `.cursor/rules` |
| Skills | Reusable workflows, from `resolve-issue` to `security-review` | `.claude/skills`, `.agents/skills` (also read by Cursor) |
| Agents | Shared role definitions with Codex and Cursor adapters | `.claude/agents`, `.codex/agents`, `.codex/agent-instructions`, `.cursor/agents` |
| Commands | `/build-prototype`, `/do-it`, `/merge-next-issue`, `/prepare-issue-for-merge`, `/prepare-pr-for-merge`, `/redesign-page`, `/report-code-review`, `/test-assignment` | `.claude/commands` (support: `.claude/command-support`); `.codex/commands`; Cursor uses the matching shared skill |

The Markdown files in `.codex/rules` are an instruction library, **not native Codex command-approval rules**: the root `AGENTS.md` tells Codex which of them to read. The eight slash commands are installed for Claude Code only. Codex loads the matching command contracts before it invokes the corresponding skill.

Use `/build-prototype <assignment>` in Claude Code or `$build-prototype <assignment>` in Codex for a
runnable local prototype. The workflow exercises the assignment interactively and rechecks defects
after repair. It skips code review for the prototype run. A later merge uses the normal gates.

The workflows require tests for the changed behaviour and zero Critical and no undeferred Moderate review findings before merge. On a pull request from a branch of the same repository, a converged code review with no blocking finding counts as the approval, because GitHub does not let the author approve their own pull request. A pull request from a fork still needs a GitHub approval. One opt-in path replaces the review and the CI wait. A project sets `merge.low-risk-path: true` and `risk.critical-paths` in its manifest; then, when the default-branch copy of `~/.local/share/ai-olympus/bin/ai-agent-router olympus-risk --merge-risk` answers `low-risk-merge=yes` for the exact head (a `FAST` diff of regular application source and test files inside the allow-list in that script header, none of them critical for the project), `merge-github-pr` reads the diff in one security-only check, then merges on a green full quality gate of that head. Without the opt-in every merge keeps the review and green CI.

Three rules shape the Laravel work, all in `rules/laravel/laravel.md` *Carbon and Framework Helpers*. Date and time code uses Carbon or a Laravel date helper (`now()`, `today()`, the `Date` facade, an Eloquent date cast) instead of `date()`, `strtotime()`, or `new DateTime(...)`. String, array, and collection work reuses `Str`, `Arr`, `Collection`, `Number`, and `data_get()` before any hand-written code. New code first reuses an existing project concept. When no concept fits, it uses a framework helper or a framework class. Examples are the `Http` client with `retry()`, `Cache::remember()`, `Cache::lock()`, `RateLimiter`, `Pipeline`, `Process`, a Notification, and a Policy. Only when neither fits does the agent write new code. A hand-written equivalent of a framework helper or a framework class is a Moderate code-review finding. When your project installs `laravel/pao`, the rules read its compact JSON output of Pest, PHPUnit, Paratest, PHPStan, Rector, and Artisan, and trust only the process exit code.

### Agents

The table lists the agents in this checkout. Each agent's default model tier comes from `agents/*.md` and `codex/agents/*.toml`.

| | Agent | Role | Claude Code | Codex |
|---|---|---|---|---|
| <img src="assets/agents/thumbnails/krang.png" alt="Krang avatar" width="40"> | `krang` | orchestrates delivery, gathers context, and owns the assignment verdict | `opus` · high | `gpt-6.1-sol` · high |
| <img src="assets/agents/thumbnails/donatello.png" alt="Donatello avatar" width="40"> | `donatello` | implementer, opens a draft PR | `sonnet` · high | `gpt-5.6-terra` · high |
| <img src="assets/agents/thumbnails/leonardo.png" alt="Leonardo avatar" width="40"> | `leonardo` | reviews code and consolidates the verified findings | `opus` · high | `gpt-6.1-sol` · high |
| <img src="assets/agents/thumbnails/splinter.png" alt="Splinter avatar" width="40"> | `splinter` | independent security reviewer, read-only | `opus` · high | `gpt-6.1-sol` · high |
| <img src="assets/agents/thumbnails/baxter.png" alt="Baxter Stockman avatar" width="40"> | `baxter` | test view of a review, read-only | `sonnet` · medium | `gpt-6-luna` · medium |
| <img src="assets/agents/thumbnails/raphael.png" alt="Raphael avatar" width="40"> | `raphael` | acceptance tester on a local instance, read-only | `sonnet` · medium | `gpt-6-luna` · medium |
| <img src="assets/agents/thumbnails/michelangelo.png" alt="Michelangelo avatar" width="40"> | `michelangelo` | page redesign proposal | `opus` · high | `gpt-6-astra` · high |
| <img src="assets/agents/thumbnails/casey.png" alt="Casey Jones avatar" width="40"> | `casey` | advisory database report, read-only | `sonnet` · high | `gpt-6-luna` · high |
| <img src="assets/agents/thumbnails/april.png" alt="April O’Neil avatar" width="40"> | `april` | writes technical reviews, tracker reports and announcements | `sonnet` · medium | `gpt-6-luna` · medium |

Role boundaries, the handoff contract, and the avatar assets are in [`docs/agents.md`](docs/agents.md). Running a single specialist, the six command workflows, and how agents hand work over are in [`docs/workflows.md`](docs/workflows.md).

### Adaptive routing — how much pipeline a task gets

Every `krang` run classifies the task with `~/.local/share/ai-olympus/bin/ai-agent-router olympus-risk`, a deterministic Rust command, and picks a `FAST`, `STANDARD`, or `CRITICAL` pipeline. A sensitive area such as authentication, secrets, payments, or migrations forces `CRITICAL`, while tests, static analysis, CI, and the pre-merge quality gate run at every tier. The tiers are roles rather than model names, so Codex / OpenAI sessions route identically. Ask for thorough mode (`--thorough`) to run the complete pipeline regardless of the classification. See [Adaptive routing](docs/workflows.md#adaptive-routing--how-much-pipeline-a-task-gets) for the tier table and overrides.

### What a code review checks

A code review covers functionality against the assignment, security, database optimisation, and code rules. It checks requirements from trusted tracker comments against the current change. The impact walk traces callers upstream and follows changed calls and values downstream to their destinations. Architecture findings name the changed location, observed problem, impact, and smallest fix. See the [code review rules](rules/code-review/general.md).

In `/report-code-review`, a rebase that leaves the effective diff unchanged keeps the existing technical findings. Krang evaluates new comments against the current code. The tracker timeline selects an in-place update when the head is unchanged and the new activity consists of replies to the report. A new head, newer commit, top-level comment, or incomplete timeline selects a new report. Verified answers keep their original questions, author, date and source link. After verifying the report, April posts any new questions in one separate top-level comment addressed to the PR author or product owner. Approved screenshots of the whole page, with the defect marked, appear under the findings they prove. See the [review-only workflow](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/commands/_shared/orchestration/review-only-mode.inc) and [screenshot rules](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/interactive-testing/references/defect-screenshots.md).

Raphael uses the fastest accurate fixture setup for a verified local test database, including scoped SQL, and runs the actual UI scenario in the browser. Raphael marks the defect on the whole visible page of a verified UI screenshot with a frame, an arrow, and a label of up to two short sentences. The marked page is the published image, and the raw capture stays private. When the bug cannot be shown in a browser, the existing report entry stays intact. See the [screenshot workflow](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/interactive-testing/references/defect-screenshots.md#marking-the-defect).

From the second round of a review-and-fix loop, `leonardo` raises only new Critical findings and every security finding. Earlier findings stay tracked until the workflow resolves them. In JIRA, `pr-summary` labels each listed finding with the decision to fix it in the current ticket or address it in a follow-up. The opening paragraph links tasks that already cover findings. The review rules are in [`rules/code-review/general.md`](rules/code-review/general.md) and [`rules/code-review/core-analysis.md`](rules/code-review/core-analysis.md).

### Safety guards

- **A heavy job waits for a job that uses the same resource, and for a CPU slot.** Every gate run, dependency install, full test suite, and targeted check (Pest, Rector, or PHPStan on a path list) holds the locks of its resources in `${XDG_CACHE_HOME:-$HOME/.cache}/ai-olympus` (`AI_OLYMPUS_LOCK_DIR` moves it), shared by every project and worktree of the account: the test services of one project, the `vendor/` of one checkout, and a semaphore of CPU slots (`lock.cpu-slots`, 2 by default) that every heavy job takes one slot of, whichever AI tool runs it. A command that declares no resource takes the machine-wide lock and waits for everything. Agents take the locks through `~/.local/share/ai-olympus/bin/ai-quality-gate olympus-run`, and `~/.local/share/ai-olympus/bin/ai-quality-gate olympus-validation` holds them itself.
- **No unfixed vulnerability on a public tracker.** `create-issue`, `create-issues-from-text`, and `/do-it` check the visibility of the target repository before they create an issue. On a public repository, or when the visibility cannot be shown, they withhold an item that describes an unfixed vulnerability and report it to you with the private routes (GitHub private vulnerability reporting and a draft security advisory). A deferred pre-existing security item of `resolve-issue` goes through the same guard (`skills/create-issues-from-text/SKILL.md` *Guard for a possible vulnerability*).

### Code-review memory

The Composer command delegates to `~/.local/share/ai-olympus/bin/ai-agent-memory olympus-store`. This compatibility command uses bundled SQLite with FTS5 and keeps existing project databases in their original unencrypted format. Keep the run directory private and ignored by Git. The separate encrypted agent store and its keys are unaffected.

Resolved Critical and recurring Moderate code-review findings are kept in a per-user, git-ignored SQLite database (`.claude/run/code-review-memory.sqlite`, or `.codex/run/` under Codex). `krang` reads at most three role- and path-matched lessons before initial implementation and the first review, or for a Critical remediation; an unavailable or empty memory changes no dispatch. `krang` is the only writer: it adds one short TL;DR entry for each lesson that clears the write bar, with no human approval, and lists every entry in its report. The installer never creates or deletes it.

```bash
composer olympus -- memory migrate
```

`memory migrate` moves the entries of `docs/memory/PROJECT_MEMORY.md` into the database once. `memory paths` lists stored paths that are no longer files; `memory paths --update old/path.php=new/path.php` applies the operator-confirmed one-to-one mapping and never removes a lesson. It does not follow a split or a deleted file automatically. `memory stats` reports actual lesson offers, confirmed use, and 60-day removal candidates; it never deletes a lesson. Exit `0` is a result (possibly empty), `1` a usage error, `2` an unavailable memory. The `memory` subcommands and `graph` are described in [`docs/workflows.md`](docs/workflows.md).

## Documentation

- [`docs/installation.md`](docs/installation.md) — requirements, what the installer writes, configuration, installer flow, every CLI switch, auto-install, the project manifest, and where skills are installed
- [`docs/agents.md`](docs/agents.md) — the agent roster, capability model, handoff contract, and troubleshooting
- [`docs/workflows.md`](docs/workflows.md) — command workflows, adaptive routing, metrics, the repository graph, and the code-review memory
- [`docs/skills.md`](docs/skills.md) — the catalog of the 83 reusable skills in the default branch
- [`phpstan/README.md`](phpstan/README.md) — run the native changed-code rules and migrate the old PHPStan include
- [`docs/rules.md`](docs/rules.md) — the 40 rule files, grouped by scope

## Testing

In a trusted checkout, restore the pinned components before running the native tests.

```bash
cargo run --locked --manifest-path scripts/components/Cargo.toml
~/.local/bin/ai-team install
make test                    # native integration and installer tests
composer security-audit      # dependency audit
```

Run `composer instruction-check` to check the source instructions and agents. Composer verifies AI Instruction Checker 0.2.0 in `.tools/` and installs or updates it as needed. Both `composer build` and the AI Instruction Checker job in GitHub Actions fail on warnings or errors. Use `~/.local/bin/ai-team project-tools ai-instruction-checker --replace` to upgrade.

In a source checkout, run `~/.local/bin/ai-team project-tools context ensure` to install [AI Code Graph and AI Context Packer](CONTRIBUTING.md#native-context-tools) 0.1.0. Composer runs the plugin automatically in consuming projects. The Composer fallback runs the pinned Rust binary at `~/.local/share/ai-olympus/bin/ai-code-graph olympus`. Run `composer olympus -- graph build` to replace an older cache. Queries refresh the graph in memory and leave the cache unchanged.

Run `make rust-fmt` before pushing. GitHub Actions verifies the Rust components and Composer installation. The PHP files in `src/` connect Composer to the Rust installer. Laravel query review uses supplied estimates. Public file audits run locally and accept supplied access results without network requests.

## Upgrading

Review the [changelog](CHANGELOG.md) before changing the version constraint, save local customizations, and refresh the installed files with `--force --prune` after the update. During `0.x`, a new minor version may change workflow behaviour or installer options. A project upgraded from a release that always installed skills globally clears the old home copies once with `composer olympus -- install --prune-global`, which deletes them by name, immediately and without a backup. See [versions and upgrades](docs/installation.md#versions-and-upgrades) and [where skills are installed](docs/installation.md#where-skills-are-installed).

## Changelog

In 0.6.9, every command stops when the installed copy of its commands differs from the package and names the repair command. A Critical or Moderate code-review finding needs evidence of a named kind before it is published, and a review-only run records the currentness of each pull request before the review starts. A tracker report starts a new comment when a person commented after the previous report, and a finding or question that a comment discussed is not reported again: the report shows the verified outcome of the discussion, with evidence when the claim does not hold. [AI Olympus 0.6.9](https://github.com/pekral/ai-olympus/releases/tag/0.6.9)

In 0.6.8, a code-review report publishes the defect screenshot as the whole visible page with the defect framed, pointed at, and labelled, in GitHub and in Jira alike. Every refused screenshot, finding link, and reproducer names its reason, and a finished publication no longer blocks the next edit of the Jira report. Review commands review a stacked pull request against its own base, and the MySQL lens checks the length of index and foreign-key names. [AI Olympus 0.6.8](https://github.com/pekral/ai-olympus/releases/tag/0.6.8)

In 0.6.7, April publishes technical code reviews from verified review and QA results. Merge preparation checks the current pull request description before marking it ready. Jira review comments group failed tests and checks that still need to run. [AI Olympus 0.6.7](https://github.com/pekral/ai-olympus/releases/tag/0.6.7)

In 0.6.6, Krang takes over context retrieval and the assignment verdict. Leonardo reviews code and publishes the consolidated findings. Review commands rebase stale pull requests after required CI passes on the default tip. The release also validates the combined Czech GitHub report and improves Jira merge-preparation summaries. The API rules spell out how backend-only changes preserve compatibility with the deployed frontend. [AI Olympus 0.6.6](https://github.com/pekral/ai-olympus/releases/tag/0.6.6)

See the [full changelog](CHANGELOG.md).

## Contributing

See [CONTRIBUTING](CONTRIBUTING.md) for the quality gate, how to add or change a skill, and the commit and pull request conventions. This project follows the [Contributor Covenant Code of Conduct](CODE_OF_CONDUCT.md). Ask questions in the [Discussions Q&A](https://github.com/pekral/ai-olympus/discussions/categories/q-a) and keep the issue tracker for bugs and feature requests.

## Security

See [the security policy](SECURITY.md) for the plugin trust model, the installer security switches, and how to report a vulnerability privately.

## Credits

Created by [Petr Král](https://pekral.cz).

## License

The package code is licensed under the MIT License; see [`LICENSE`](LICENSE). The banner artwork is distributed under CC BY-SA 4.0; artwork sources, licences, and trademarks are listed in [`assets/ATTRIBUTION.md`](assets/ATTRIBUTION.md).
