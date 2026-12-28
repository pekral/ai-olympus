# Contributing to AI Olympus

Thank you for your interest in improving this project. This guide covers how to set up the repository, what the quality gate actually checks, and the conventions your pull request is expected to follow.

## Getting started

1. Fork the repository and clone your fork.
2. Use PHP 8.5 and Composer 2 for the development dependencies, then install them: `composer install`. The development tools need PHP 8.4 or newer, but the package supports PHP 8.2 and newer. Write PHP 8.2 syntax and use no function that is newer than PHP 8.2 in `src/`, `tests/`, `bin/`, and the PHP scripts under `skills/`: no typed class constants, no `new` without parentheses before `->`, no property hooks, and no `array_any()`.
3. (Optional, for Claude Code and Codex users) Sync this package's own rules, skills, and agents into the repository: `composer olympus -- install --force --prune`.

## Migration checks

Run `make rust-fmt` before pushing. Use `make rust-check` for rustfmt, Clippy and the component installer tests. Run `composer shellcheck` and `composer shell-self-tests` to exercise the remaining scripts. Set `SHELL_SELF_TESTS_SHARD=1/4` through `4/4` to reproduce a single CI shard. The runner uses `scripts/shell-self-test-durations.txt` to balance work.

GitHub Actions verifies Rust and Krang handoffs, ShellCheck, all four shell shards, skill and instruction checks, and context tools. The installer matrix exercises Composer distribution installation and updates on PHP 8.2 through 8.6. Shell helpers for screenshots still require PHP with GD. The network proxy self-test runs the installed ai-test-checks against a synchronous queue fixture and then exercises the PHPUnit lifecycle tracer. Run it through `composer test:network-proxy` with development dependencies installed. PHP lint, static analysis, dependency audit and coverage are available locally and do not gate migration PRs.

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
~/.local/bin/ai-team project-tools context graph query Installer --limit 5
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
~/.local/bin/ai-team install
~/.local/bin/ai-team project-tools skill-checker
cargo test --locked --manifest-path tests/native/Cargo.toml --test handoffs
```

Krang reads the stage IDs and role assignments from `~/.local/bin/ai-team route`. Olympus keeps the review order, tracker destination and escalation rules. Use the same flags for recording and replay.

#### Shared events v1

Run `~/.local/bin/ai-team event-context origin/master --tier STANDARD` once at the start of a single-revision pass. Keep the JSON outside the checkout. Copy its `task`, `revision` and `output` into every observation, including completion. The output binds `version` (1), `base` (full commit) and `plan_id`. Start a new run when any binding changes. Never reconstruct observations from a plan.

`~/.local/bin/ai-agent-evals schema | jq .event` defines the record. The runner supplies `run` (use the same ID in Metrics), increasing `seq` from 1, `source`, `role`, `action`, `outcome` and cumulative `elapsed_ms`. Keep prompts, credentials and raw payloads out of traces. Only a trusted process may write runner evidence. A matching JSON structure alone cannot authenticate its producer.

A trusted runner records one event per observed stage in `olympus.jsonl`, then records `complete` with the original router ID in `output.plan_id`. Use the [Evals event format](https://github.com/agentic-vibes/ai-agent-evals), task `olympus`, one opaque run ID and the full HEAD commit. Keep the trace outside the clean checkout. Only a single pass on one revision fits this format. See the integration test for an example.

```bash
~/.local/bin/ai-team replay origin/master /private/path/to/traces --tier STANDARD
~/.local/bin/ai-team stats
```

AI Quality Gate runs AI Test Integrity on the requested range and AI Agent Evals on the recorded events. Inspect candidates with `~/.local/bin/ai-test-integrity scan --base origin/master --head HEAD`. A replay failure requires investigation. Only the normal review and CI workflow can authorize a merge. The normal integrity scan reads native findings for text changes. Olympus retains the checks for binary fixtures, renamed tests, Composer scripts, spaced Pest calls and changes without review.

For compatible manifest tiers, the Olympus gate adapter passes the validated arguments to AI Quality Gate and checks its private evidence. Keep using `~/.local/share/ai-olympus/bin/ai-quality-gate olympus-run` and `~/.local/share/ai-olympus/bin/ai-quality-gate olympus-verify`. Olympus owns the machine locks and its existing record format. Project-local executables require the Olympus runner because the native gate rejects binaries inside the checkout.

`composer olympus -- stats --last=7d` reads orchestration counters directly from the Olympus JSONL log. AI Agent Metrics skips truncated lines and keeps missing counters distinct from zero. The report does not import data into SQLite. `composer olympus -- stats --run=ID` selects the matching agent events and aggregates them in a temporary SQLite store. Keep independent streams in separate `AI_OLYMPUS_HOME` directories.

The separate `ai-team stats` command imports the local stream into a persistent private SQLite store. Repeated imports verify the previously imported prefix. Never edit or truncate an imported stream.

The optional Claude and Codex skill bundles the 12 [AI Contracts templates](https://github.com/agentic-vibes/ai-contracts/tree/93829a16bbe4496d0926401a7fe10b78c268aefa/contracts) and their MIT license. Inspect the plan before installing into a trusted project. AI Agent Installer owns only this bundle. Composer still manages Olympus itself.

```bash
~/.local/bin/ai-team contracts plan . claude,codex
~/.local/bin/ai-team contracts install . claude,codex
```
