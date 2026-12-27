# Contributing to AI Olympus

Thank you for your interest in improving this project. This guide covers how to set up the repository, what the quality gate actually checks, and the conventions your pull request is expected to follow.

## Getting started

1. Fork the repository and clone your fork.
2. Use PHP 8.5 and Composer 2 for the development dependencies, then install them: `composer install`. The development tools need PHP 8.4 or newer, but the package supports PHP 8.2 and newer. Write PHP 8.2 syntax and use no function that is newer than PHP 8.2 in `src/`, `tests/`, `bin/`, and the PHP scripts under `skills/`: no typed class constants, no `new` without parentheses before `->`, no property hooks, and no `array_any()`.
3. (Optional, for Claude Code and Codex users) Sync this package's own rules, skills, and agents into the repository: `composer olympus -- install --force --prune`.

## The quality gate: `composer build`

For automatic PHP fixes in this repository, use the full build script. When a PHP checker or CI reports an automatically fixable error, run it instead of individual fixers or manual formatting edits. It also serves as the final gate once work and review have converged:

```bash
composer build
```

This is the authoritative gate — see the `scripts` section of `composer.json` for the exact commands. It runs, in order:

1. `composer olympus -- install --force --prune` — reinstalls this package's own rules/skills (the repository dogfoods its own installer).
2. `@fix` — auto-fixes: `composer-normalize-fix`, `rector-fix`, `pint-fix`, `phpcs-fix`.
3. `@check` — the full check suite, which must pass with **zero errors**:
   - `skill-check` — the read-only Skill Checker for the full catalog; required whenever a change touches a `skills/**/SKILL.md` file.
   - `instruction-check` — AI Instruction Checker checks source rules and agent definitions against `instruction-checker.toml`.
   - `composer-normalize-check` — `composer.json` normalization (dry-run).
   - `phpcs-check` — PHP CodeSniffer.
   - `pint-check` — Laravel Pint.
   - `rector-check` — Rector (dry-run).
   - `analyse` — PHPStan static analysis.
   - `security-audit` — `composer audit`.
   - `shell-self-tests` — self-tests for the shared shell scripts under `skills/_shared/`.
   - `shellcheck` — shell script analysis (enforced in CI; skipped locally when ShellCheck is unavailable).
   - `test:coverage` — the Pest test suite with **100% code coverage required** (`--min=100`, via PCOV).

Run `composer instruction-check` to install or refresh AI Instruction Checker 0.2.0 and check the source tree. The installer verifies the downloaded binary against a pinned SHA-256 digest. Use `~/.local/bin/ai-team project-tools ai-instruction-checker --replace` to upgrade. The standalone GitHub Actions job uses the same warning threshold. For the full report, run `./.tools/ai-instruction-checker check . --config instruction-checker.toml --format json`.

The individual commands are defined in `composer.json` (`composer check`, `composer fix`, `composer phpcs-check`, …). Run `composer skill-check` at the repository root to verify or update Skill Checker 0.1.0 and check the catalog. The installer verifies both the archive and the executable. Use `~/.local/bin/ai-team project-tools skill-checker --replace` for a fresh download. Errors and warnings fail the check. Verify each finding against its source before editing. For an intentional operation, document the evidence with the exact path, line and fingerprint in `skill-checker.yaml`. Recheck it when the source changes.

**CI is not the same gate.** `.github/workflows/pr.yml` runs `security-audit`, `composer-normalize-check`, `phpcs-check`, `pint-check`, `rector-check`, `analyse`, `shellcheck`, `shell-self-tests`, and `test:coverage` on PHP 8.4, 8.5, and 8.6, and Skill Checker in its own job. The quality checks of each PHP version run as six parallel jobs. One runs static analysis and ShellCheck, one measures coverage, and four run the shell self-tests (`SHELL_SELF_TESTS_SHARD=<k>/<n>` makes `ai-team self-tests` run shard k of n). A script with a slow self-test lists its independent parts with `--self-test-parts` and runs one part with `--self-test <part>`, so every part is a job of its own. `skills/_shared/self-test-parts.sh` owns that contract, so a split script only names its parts in `SELF_TEST_PARTS` and sources the helper. The runner gives each job, longest first, to the shard with the least recorded time, using the seconds in `scripts/shell-self-test-durations.txt`. Refresh that file after a change to a slow self-test with `SHELL_SELF_TESTS_RECORD=<file> composer shell-self-tests`. The required checks `🔍 Quality Checks (PHP <version>)` pass only when every one of these jobs passed. It does not auto-fix files. The `php-compatibility` job lints every tracked PHP file (including the scripts under `skills/`) on PHP 8.2 and 8.3, which the development tools cannot run on. A separate compatibility job installs the distribution as a dependency on PHP 8.2 to 8.6 and exercises the CLI and opt-in Composer auto-install without development dependencies. Run the full `composer build` locally once the review has converged, immediately before merging. The root `CLAUDE.md` also permits this build before a push when resolving PHP check failures. The consumer template at `templates/CLAUDE.md` retains its own workflow.

## Adding or changing a skill

If your change adds a new Agent skill under `skills/`, use the `skill-creator` skill (`skills/skill-creator/SKILL.md`) to scaffold it — it generates a `SKILL.md` that already follows this repository's conventions and the `skill-checker.yaml` limits, and reminds you to update the README skill count and the changelog. If you are changing an existing skill, run `composer skill-check` after editing its `SKILL.md`.

## What's actually version-controlled

Contributions target `skills/`, `rules/`, `agents/`, `src/`, `tests/`, `docs/`, and the root project files (`README.md`, `CLAUDE.md`, `composer.json`, etc.) — these are the tracked directories and files. `.claude/`, `.cursor/`, and `.codex/` are local, machine-generated Claude Code / Cursor / Codex artifacts listed in `.gitignore`; changes there are never part of a pull request.

## Commits and pull requests

Follow `rules/git/general.md`:

- Commit format: `type(scope): description` (`feat`, `fix`, `docs`, `style`, `refactor`, `test`, `chore`), lowercase `type`/`scope`, no trailing period.
- Commit messages and PR titles are always in **English**, regardless of the language the issue or PR description is written in.
- Never include AI co-author trailers (no `Co-Authored-By:` lines, no "Generated with …" notes).
- Put the literal `Closes #123` in the **pull request body**, not only in a commit message — GitHub reads the link off the body, and every review skill here reads it long before the merge.
- Open the PR as a **Draft** until the code review has converged (0 Critical, no undeferred Moderate) — this repository's review/fix loop promotes it out of Draft once it's ready to merge.
- The merge strategy is rebase-and-merge.

## Changelog

Add one bullet to `CHANGELOG.md` under `## [Unreleased]`, matching the existing format: an emoji, a bold category (`**Added**`, `**Changed**`, `**Fixed**`, `**Removed**`, …), a short description, ending with `Per issue #N.` (or an equivalent short attribution if there is no tracked issue).

## Reporting bugs and requesting features

Please use the issue templates (offered automatically when you open a new issue) so bug reports include the environment details needed to reproduce them.

## Reporting a security vulnerability

Do **not** open a public issue for a security vulnerability — see [SECURITY.md](SECURITY.md) for the private reporting process.

## Code of Conduct

This project follows the [Contributor Covenant Code of Conduct](CODE_OF_CONDUCT.md). By participating, you are expected to uphold it.

## Native context tools

AI Code Graph and AI Context Packer 0.1.0 support Linux x86-64, Apple silicon and Windows x86-64 with Git Bash. Install with Bash, Git, curl, unzip and sha256sum or shasum. Retrieval also uses jq. Run the following from the project root.

```sh
~/.local/bin/ai-team project-tools context ensure
~/.local/bin/ai-team project-tools context status
~/.local/bin/ai-team project-tools context graph build
~/.local/bin/ai-team project-tools context graph query GraphQuery --limit 5
```

In a consuming project, the Composer plugin runs `ensure` automatically. Check the installed pair with `~/.local/bin/ai-team project-tools context status` after installing the rules. The installer checks the archive and executable digests before activating the pair. Use `install --replace` to force a fresh download in a Git checkout.

Krang verifies both binaries before using them. Only installation needs the network. The native graph stores a separate SQLite index per checkout under `$XDG_CACHE_HOME/ai-olympus/code-graph` or `~/.cache/ai-olympus/code-graph`. It can contain private paths and symbols. Use a private cache outside the repository. A failed graph build falls back to search.

The Olympus gate still decides whether retrieval runs. The shared packer accepts `--native` after `pack` or `lookup`. It checks the request, sources and ignored scratch paths before packing. Native lookup returns a cache miss (exit 3) because the early lookup has no candidates or graph slices. Native packing skips that cache. The existing packer retains its cache when called without the flag.

## Source ownership

Restore the team profile before working in a fresh clone.

```sh
cargo run --locked --manifest-path scripts/components/Cargo.toml
~/.local/bin/ai-team olympus . --check
```

The [AI Team profile](https://github.com/agentic-vibes/ai-team/tree/main/profiles/olympus) owns agent definitions, command contracts, workflow references and skill instructions. Edit those files upstream. The generated copies here are ignored. Restoration refuses local changes and symbolic links. Use a fresh clone for a changed pin. Cargo uses the locked dependencies of each pinned tool. With `COMPOSER_DISABLE_NETWORK=1` the build requires the Cargo cache.

Keep only host integration, project tests and helpers awaiting Rust migration in Olympus. Check both the Rust tests and the original host scenarios before removing a helper. Update the exact commit pins in `scripts/components/src/main.rs`.

## Krang component tests

Use a trusted checkout. Install the pinned 0.1.0 CLIs in `~/.local/bin` before running the shell tests. Existing executables in that directory must be trusted. The integration test needs Git, Node and jq. It uses a temporary repository and private metrics store.

```bash
bash commands/_shared/agentic-vibes.sh install
~/.local/bin/ai-team project-tools skill-checker
bash tests/Installer/agentic-vibes.sh
```

Krang reads the stage IDs and role assignments from `~/.local/bin/ai-team route`. Olympus keeps the review order, tracker destination and escalation rules. Use the same flags for recording and replay.

#### Shared events v1

Run `bash commands/_shared/agentic-vibes.sh event-context origin/master --tier STANDARD` once at the start of a single-revision pass. Keep the JSON outside the checkout. Copy its `task`, `revision` and `output` into every observation, including completion. The output binds `version` (1), `base` (full commit) and `plan_id`. Start a new run when any binding changes. Never reconstruct observations from a plan.

`~/.local/bin/ai-agent-evals schema | jq .event` defines the record. The runner supplies `run` (use the same ID in Metrics), increasing `seq` from 1, `source`, `role`, `action`, `outcome` and cumulative `elapsed_ms`. Keep prompts, credentials and raw payloads out of traces. Only a trusted process may write runner evidence. A matching JSON structure alone cannot authenticate its producer.

A trusted runner records one event per observed stage in `olympus.jsonl`, then records `complete` with the original router ID in `output.plan_id`. Use the [Evals event format](https://github.com/agentic-vibes/ai-agent-evals), task `olympus`, one opaque run ID and the full HEAD commit. Keep the trace outside the clean checkout. Only a single pass on one revision fits this format. See the integration test for an example.

```bash
bash commands/_shared/agentic-vibes.sh replay origin/master /private/path/to/traces --tier STANDARD
bash commands/_shared/agentic-vibes.sh stats
```

AI Quality Gate runs AI Test Integrity on the requested range and AI Agent Evals on the recorded events. Inspect candidates with `~/.local/bin/ai-test-integrity scan --base origin/master --head HEAD`. A replay failure requires investigation. Only the normal review and CI workflow can authorize a merge. The normal integrity scan reads native findings for text changes. Olympus retains the checks for binary fixtures, renamed tests, Composer scripts, spaced Pest calls and changes without review.

For compatible manifest tiers, the Olympus gate adapter passes the validated arguments to AI Quality Gate and checks its private evidence. Keep using `run-gate.sh` and `verify-gate.sh`. Olympus owns the machine locks and its existing record format. Project-local executables require the Olympus runner because the native gate rejects binaries inside the checkout.

`composer olympus -- stats --last=7d` reads orchestration counters directly from the Olympus JSONL log. AI Agent Metrics skips truncated lines and keeps missing counters distinct from zero. The report does not import data into SQLite. `composer olympus -- stats --run=ID` selects the matching agent events and aggregates them in a temporary SQLite store. Keep independent streams in separate `AI_OLYMPUS_HOME` directories.

The separate `ai-team stats` command imports the local stream into a persistent private SQLite store. Repeated imports verify the previously imported prefix. Never edit or truncate an imported stream.

The optional Claude and Codex skill bundles the 12 [AI Contracts templates](https://github.com/agentic-vibes/ai-contracts/tree/93829a16bbe4496d0926401a7fe10b78c268aefa/contracts) and their MIT license. Inspect the plan before installing into a trusted project. AI Agent Installer owns only this bundle. Composer still manages Olympus itself.

```bash
bash commands/_shared/agentic-vibes.sh contracts plan . claude,codex
bash commands/_shared/agentic-vibes.sh contracts install . claude,codex
```
