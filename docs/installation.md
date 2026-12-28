# Installation

Operational reference for the `ai-olympus` installer. The two commands you need to get started are in the [README installation](../README.md#installation) — this page covers everything beyond them: how the installer finds your project, what it writes, how to automate it, and every CLI switch.

Everything on this page describes the **Composer** path. A project without Composer installs through the [plugin marketplace](#installing-without-composer-plugin-marketplace) instead, which is deliberately narrower.

## Requirements

- PHP 8.2 or newer and Composer 2, for the Composer installer
- Current stable Rust with Cargo and network access for the first build of the pinned Agentic Vibes components
- Claude Code, Codex, Cursor, or Google Antigravity, to run the workflows; GitHub workflows also need an authenticated `gh` CLI
- The pinned Rust memory tool bundles SQLite and FTS5. It requires no PHP database extension.

CI verifies installation on PHP 8.2 through 8.6. Agent availability and permissions depend on your host.

## Installing with Composer

Install the development version from your Composer project root.

```bash
composer require pekral/ai-olympus:dev-master --dev
composer olympus -- install --force
```

> [!IMPORTANT]
> `install` normally copies only missing files; security rule files are refreshed even without `--force`. `--force` also replaces the other installed rules, skills, and agents, so save local customizations first. Neither root instruction file (`CLAUDE.md`, `AGENTS.md`) is overwritten.
>
> During the agent rename, the installer removes verified, unchanged copies of the old definitions once their replacements are installed. Edited old definitions and custom agents are preserved. See the [old-to-new name mapping](agents.md#renamed-agents). Use `--prune` only after reviewing orphaned files: it also removes custom files absent from the package.

The `dev-master` branch provides the `olympus` Composer command. The package installs no executables in `vendor/bin`. Commit your project's `composer.lock` to keep installations reproducible. Composer may ask whether you trust the package as a plugin. See the [plugin trust model](../SECURITY.md#plugin-trust-model).

The installer writes, for Claude Code, Codex, Cursor, and Google Antigravity:

- `.claude/rules` and `.codex/rules` — the rule library
- `.claude/skills` and `.agents/skills` — the skills, in the project only
- `.claude/agents`, `.codex/agents`, and `.codex/agent-instructions` — the nine agents and their Codex adapters
- `.claude/commands` — the eight Claude Code slash commands; their shared support is in `.claude/command-support`
- `.codex/commands` — command contracts loaded by the Codex root instructions, not native slash commands
- `.cursor/rules` — generated Cursor `.mdc` rules from the canonical Markdown rules
- `.cursor/agents` — generated Cursor-native agent wrappers from the canonical role definitions
- `.agents/rules` and `.agents/rules.json` — generated Antigravity rules and its native discovery manifest
- `.agents/agents` — generated Antigravity-native agent wrappers from the canonical role definitions
- `AGENTS.md` in the project root, unless one already exists

`--global` additionally writes the skills to `~/.claude/skills` and `~/.agents/skills`. Every other switch, the installer flow, and the distribution contents are described further down this page.

## Configuration

Nothing has to be configured before the first run; restart the agent session after installation.

The installer never generates a `CLAUDE.md`, and it keeps an existing `CLAUDE.md` and `AGENTS.md`. Without a `CLAUDE.md`, Claude Code 2.1.277+ uses `AGENTS.md` as its project instructions (except on Bedrock, Vertex, and Foundry). If your project already had an `AGENTS.md`, merge the [Codex integration section](../AGENTS.md#codex-integration) into it.

Automatic installation of rules on `composer install` and `composer update` is off by default; [`extra.ai-olympus.auto-install`](#automatic-installation-via-composer-plugin) turns it on, and then every install and update runs `install --force`. The same `extra.ai-olympus` object is the [project manifest](#project-manifest), which tells the workflows how your project runs its quality gate and coverage; every key is optional, and an absent key keeps the built-in behaviour. Your own `CLAUDE.md`, `AGENTS.md`, `.ai/rules/**`, and the manifest take precedence over the packaged rules; only the security floor stays fixed.

The manifest key `parallel.max-units` (1 to 3) caps how many units of a batch run at the same time; without it the planner uses 2 and the batch cap is 3 (see *Project manifest* in [`rules/general/general.md`](../rules/general/general.md)).

Interactive testing is on by default. The manifest key `interactive-testing` set to `false` switches it off for the project; every report that would carry its result then says it is switched off, and the review, the tests, and CI stay as they are (see [Project manifest](#project-manifest)).

Helper agents are allowed by default, and the installer adds `"helper-agents": true` to your `composer.json` when the key is missing. The manifest key `helper-agents` set to `false` forbids them for the project: the session you talk to does every step itself, every check stays, the review is then not independent and never counts as merge approval, and every final report says whether helper agents were allowed (see [Project manifest](#project-manifest)).

Agents talk to you in a relaxed, straight-to-the-point voice, in the chat and in the tracker comments people read. The `voice` key of the project manifest switches it to `technical`, and your own instruction in the session overrides it; commit messages, handoffs, and machine-parsed text stay technical either way (see the [`agent-voice`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/agent-voice/SKILL.md) skill). Before a tracker comment is published, the [`unslop`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/unslop/SKILL.md) skill cuts AI writing patterns from its prose.

Installation leaves global Claude settings unchanged by default. The opt-in switches, such as `--disable-co-author-attribution`, `--allow-subagent-writes`, and `--deny-network-bash`, configure Claude Code only and grant Codex no permissions; see the [trust model](../SECURITY.md).

## Versions and upgrades

The Composer installer requires PHP `^8.2` and Composer 2. CI checks the distribution install on PHP 8.2, 8.3, 8.4, 8.5, and 8.6. Required quality checks cover Rust and Krang, ShellCheck and shell self-tests.

Install the development version from Packagist.

```bash
composer require pekral/ai-olympus:dev-master --dev
composer olympus -- install --force --prune
```

Commit the consuming project's `composer.lock` to keep installations reproducible. The `dev-master` constraint tracks the default branch. During `0.x`, a new minor version may change workflow behavior or installer options. Review the [changelog](../CHANGELOG.md) before changing the constraint, save local customizations, and refresh installed files with `--force --prune` after an update.

## Global settings and attribution

A default install does not read or write `~/.claude/settings.json`. To opt into the package's AI co-author preference, run:

```bash
composer olympus -- install --disable-co-author-attribution
```

This sets `includeCoAuthoredBy: false` only when the key is absent and preserves all existing values and unrelated settings. It affects Claude Code across projects. Existing preferences written by older installations are left unchanged; remove the key manually to return to Claude Code's default. Without `HOME` or `USERPROFILE`, the flag has no effect. Automatic installation never enables this flag.

## How the Installer Works

The Composer plugin passes command arguments to `ai-team olympus-cli`. The Rust installer discovers the project root by walking up from the current directory until it finds a `composer.json`. It installs rules, skills, and nine agent roles for Claude Code, Codex, Cursor, and Google Antigravity. [What the installer writes](#installing-with-composer) lists their destinations. The installer copies files by default. It symlinks files where supported when you pass `--symlink`.

When the package is required via Composer, sources are read from `vendor/pekral/ai-olympus/rules` and `vendor/pekral/ai-olympus/skills`. The installer never generates a `CLAUDE.md`; this repository's root `CLAUDE.md` holds maintenance instructions for this repository only. [Claude Code 2.1.277+ reads `AGENTS.md` when `CLAUDE.md` is absent](https://code.claude.com/docs/en/changelog#2-1-277), except on Bedrock, Vertex, and Foundry.

During the Ninja Turtles identity upgrade, the installer also removes verified, unmodified copies of the six previous agent definitions after installing their replacements. Edited definitions and unrelated custom agents are preserved. See [renamed agents](agents.md#renamed-agents) before removing any reported orphans.

### Distribution contents

GitHub distribution archives and `composer archive` include `assets/agents/` for avatar consumers and omit the social-preview/banner artwork, the README demo replay (`assets/demo-run.gif` and `assets/demo-run.svg`), brand logos, and `docs/`. The installer reads `src/`, `rules/`, `skills/`, `agents/`, `commands/`, `codex/agents/`, `templates/CLAUDE.md`, and `AGENTS.md`; it does not require the artwork or this repository's documentation. A workflow's `docs/memory/PROJECT_MEMORY.md` refers to the consuming project's own memory, not the package's development history.

Claude Code receives only the eight public `commands/*.md` files in `.claude/commands`. The installer places `commands/_shared/` below `.claude/command-support/`, because Claude discovers Markdown recursively below `.claude/commands` as commands. Codex receives the complete command contract below `.codex/commands`; it is loaded by the root instructions and is not native slash-command support.

Composer uses distribution archives by default; `--prefer-dist` selects them explicitly. `--prefer-source` clones the Git repository and therefore includes its artwork and documentation. The originals and documentation remain available on [GitHub](https://github.com/pekral/ai-olympus). Existing locked revisions retain their original archive contents until the dependency is updated.

## Automatic Installation via Composer Plugin

After you allow the plugin, `composer require`, `composer install`, `composer update` and `composer olympus -- install` check Skill Checker 0.1.0, AI Instruction Checker 0.2.0, AI Code Graph and AI Context Packer in `.tools/`. Matching binaries need no download. Both checkers update independently of the context tools. Run `./.tools/skill-checker --version` and `./.tools/ai-instruction-checker --version` to verify them. The plugin extends the previous generated `.tools/.gitignore` with the checker entries. If you maintain a custom ignore file, ignore all four executables there.

Outside Git, the installers record successful installations in `.tools/.olympus-skill-checker`, `.tools/.olympus-instruction-checker` and `.tools/.olympus-context-tools`. Without the corresponding record they refuse to replace unknown files. In Git, tracked binaries or binaries that Git would include in a commit block replacement.

Skill Checker and AI Instruction Checker support x86-64 and ARM64 on Linux, macOS and Windows. The context tools support Linux x86-64, Apple silicon and Windows x86-64 with Git Bash. Skill Checker uses tar on Linux and macOS and PowerShell on Windows. Installation needs Bash, Git, curl, unzip and sha256sum or shasum. With `COMPOSER_DISABLE_NETWORK=1`, the installer skips downloads. An unavailable tool produces a warning. The built-in retrieval remains available. Retry with `composer olympus -- install`. Composer's `--no-scripts` skips the automatic install and update hooks.

By default, the Composer plugin does **not** auto-install rules on `composer install` or `composer update`. To enable automatic installation, add the following to your project's `composer.json`:

```json
{
  "extra": {
    "ai-olympus": {
      "auto-install": true
    }
  }
}
```

| Option         | Description                                              | Default   |
|----------------|----------------------------------------------------------|-----------|
| `auto-install` | Enable automatic install on `composer install/update`.   | `false`   |

If you prefer manual control, call `composer olympus -- install --force` with the desired flags in both your Composer `post-install-cmd` and `post-update-cmd` scripts. A project that runs it only in `post-update-cmd` keeps the old installed copy after a `git pull` and a `composer install`.

Every public command starts with `~/.local/bin/ai-team install-current --commands <commands>`. It compares the installed command tree (`.claude/commands`, `.claude/command-support`, `.codex/commands`) with `vendor/pekral/ai-olympus` byte for byte. When they differ, the command stops before it reads a workflow file and names the repair command `composer olympus -- install --force`.

## Project manifest

The same `extra.ai-olympus` object is the **project manifest**: settings the rules, skills, and helper scripts read instead of guessing how your project works. Every key is optional; an absent key keeps the package's built-in behaviour.

```json
{
  "extra": {
    "ai-olympus": {
      "gate": ["vendor/bin/castor php-fast-fix", "vendor/bin/castor php-check"],
      "pr-gate": ["composer fix"],
      "fast-checks": [{ "command": "vendor/bin/phpstan analyse --no-progress", "files": "\\.php$" }, "vendor/bin/pest tests/Unit/PinTest.php"],
      "gate-fresh": ["composer audit"],
      "gate-evidence": "storage/logs/gates",
      "coverage": {"command": "vendor/bin/pest --coverage --min=100", "ci-check": "Changed-line coverage"},
      "env": { "CLAUDECODE": "1" },
      "validation": { "executables": ["vendor/bin/castor"] },
      "risk": { "critical-paths": ["^serverless.*\\.yml$", "^resources/db/"] },
      "language": { "github": "en" },
      "timezone": "UTC",
      "tenancy": "database",
      "product-docs": "https://help.example.com/"
    }
  }
}
```

| Key | Read by | Meaning |
|---|---|---|
| `auto-install` | the Composer plugin | `true` makes the plugin run `install --force` on every `composer install` and `composer update`. See [Automatic Installation via Composer Plugin](#automatic-installation-via-composer-plugin). |
| `bug.labels` | Merge preparation | Case-insensitive GitHub bug labels. An empty list disables label matching. `~/.local/bin/ai-agent-policy manifest` reads the [manifest](../rules/general/general.md#project-manifest) on the default branch. |
| `gate` | quality gate (`skills/resolve-issue/references/quality-gates.md`) | The project's full quality gate, run in order. Replaces discovery through Phing or Composer scripts. |
| `pr-gate` | `~/.local/share/ai-olympus/bin/ai-quality-gate olympus-run --exclusive` with `--resource cpu`, the implementer before each push; `~/.local/bin/ai-agent-policy discover-fixers` | The project's fixers, and fixers only. They run before each push on every repository, and the implementer commits what they change. Checkers and tests stay with CI and the pre-merge gate on a repository with CI (a `.yml` or `.yaml` workflow under `.github/workflows/` on the default branch). Without CI, or after a CI billing failure, they run locally before each push too. When the key is absent, `krang` proposes it once through a pull request, with the fixers `~/.local/bin/ai-agent-policy discover-fixers` finds in `composer.json` and `package.json`. Absent: no fixer runs before a push. |
| `fast-checks` | `~/.local/share/ai-olympus/bin/ai-quality-gate olympus-fast-checks`, the implementer once at convergence; `~/.local/bin/ai-agent-policy discover-fixers --key fast-checks` | The project's own fast checks: static analysis, a coding-standard checker, linters, and fast tests that pin text, size, or structure. They run once, after the code review converged, on every repository, on the files the branch changes only, under the machine lock. A string runs as written; an object `{"command", "files"}` receives each changed file that matches the `files` regex as its own argument, and is skipped when none matches. They never replace CI or the pre-merge gate. When the key is absent, `krang` proposes it once through a pull request, with the checkers `~/.local/bin/ai-agent-policy discover-fixers --key fast-checks` finds. Absent: no fast check runs. |
| `gate-fresh` | `~/.local/share/ai-olympus/bin/ai-quality-gate olympus-run`, `~/.local/share/ai-olympus/bin/ai-quality-gate olympus-verify` | Commands whose result is never reused from a record; they run fresh on every verification. Absent or empty: `composer audit` when `composer.lock` exists. |
| `gate-evidence` | `~/.local/share/ai-olympus/bin/ai-quality-gate olympus-run`, `~/.local/share/ai-olympus/bin/ai-quality-gate olympus-verify` | The directory for gate records and logs. It must be relative, git-ignored, and hold no tracked file. Absent: `.claude/run/gates`. |
| `coverage` | test and review skills | Local coverage command as a string, or an object with a `command` field. |
| `coverage.ci-check` | code review | Exact GitHub Actions check name that enforces changed-line coverage. A successful result can supply review coverage when the job ran on the exact PR head. |
| `env` | every project tool command an agent runs, `~/.local/share/ai-olympus/bin/ai-quality-gate olympus-validation` | Environment variables exported to those commands, always through `~/.local/bin/ai-agent-policy manifest --env`. A name that changes which program runs or what it loads (`PATH`, `HOME`, `GIT_*`, `LD_*`, `DYLD_*`, `BASH_ENV`, …) is refused. |
| `validation.executables` | `~/.local/share/ai-olympus/bin/ai-quality-gate olympus-validation` | Extra `vendor/bin/<name>` executables a validation manifest may run. |
| `parallel.max-units` | `~/.local/share/ai-olympus/bin/ai-agent-router parallel`, `batch-preparation.md` | The one limit of units that run at the same time. `~/.local/share/ai-olympus/bin/ai-agent-router parallel` reads it as the size of a batch, and the cap of `commands/_shared/orchestration/batch-preparation.inc` reads it as a ceiling. 1 to 3, where 3 is the cap of that batch file; any other value falls back to the default. Absent: 2 for `~/.local/share/ai-olympus/bin/ai-agent-router parallel` and 3 for the cap of the batch file. A limit of 1 runs every unit alone. The gate locks stay per resource: a command that declares none waits for every other heavy job. |
| `lock.cpu-slots` | `~/.local/share/ai-olympus/bin/ai-quality-gate olympus-run`, `~/.local/share/ai-olympus/bin/ai-quality-gate olympus-validation` | The slots of the CPU semaphore that every heavy command takes one slot of (a test run, an install, static analysis, rector, pint, phpcs), from any AI tool. 1 to 8; any other value falls back to 2. Absent: 2. |
| `risk.critical-paths` | `~/.local/share/ai-olympus/bin/ai-agent-router olympus-risk` | Extended regexes; a changed path matching one forces the `CRITICAL` tier. The low-risk merge path needs at least one. |
| `risk.bulk-calls` | `~/.local/share/ai-olympus/bin/ai-agent-router olympus-risk --merge-risk` | Extended regexes, matched against the lower-cased added lines of a material file. A match, such as a call that walks every tenant, forces the merge-risk grade `high`. An invalid entry forces it too. Absent: no project call forces the grade. |
| `merge.low-risk-path` | `~/.local/share/ai-olympus/bin/ai-agent-router olympus-risk`, `merge-github-pr` | `true` opts in to the low-risk merge path; needs `risk.critical-paths`. Absent or any other value: every merge takes the full path. |
| `recurrence.threshold` | `ai-review-engine recurrence <skills>` | Pull requests in which one defect class must appear to count as a recurrence. At least 2. Absent: 2. |
| `recurrence.window-days` | `ai-review-engine recurrence <skills>` | Days in which those occurrences must fall. At least 1. Absent: 90. |
| `promotion.min-occurrences` | `ai-review-engine recurrence <skills> --patterns`, `~/.local/bin/ai-team promote-learning` | Validated records one pattern needs before it becomes a promotion candidate of every target type except `memory`. At least 2. Absent: 3. The `memory` target takes no promotion threshold: one resolved Critical record is enough, while a Moderate uses the recurrence threshold and window. |
| `promotion.min-distinct-tasks` | `ai-review-engine recurrence <skills> --patterns`, `~/.local/bin/ai-team promote-learning` | Distinct pull requests those records must come from, for every target type except `memory`. At least 2. Absent: 2. The `memory` target takes no threshold. |
| `promotion.min-confidence` | `ai-review-engine recurrence <skills> --patterns`, `~/.local/bin/ai-team promote-learning` | Share of those records that a fix resolved, in percent, for every target type except `memory`. 0 to 100. Absent: 0. |
| `review.max-iterations` | `~/.local/bin/ai-review-engine review-state` | The round cap of the review-and-fix loop. 1 to 10; any other value falls back to the default. From the cap round on, the orchestrator decides every finding that is left, in every later round the same way. Absent: 2 while CI runs on the pull request, 3 when it does not (no CI, or a billing failure). |
| `review.blocking-threshold` | the review-and-fix loop | The lowest severity (`critical`, `high`, `medium`, `low`) that the orchestrator never defers or judges outside the assignment from the cap round on. It only tightens the convergence gate: every finding with evidence blocks at every severity, and a security finding is never deferred. Absent or unknown: `critical`. |
| `history-exposure.allow` | `git-history-exposure-audit` | `{rule, path}` pairs, each a rule id and a literal path as the scan prints it, that suppress a review-mode finding of the skill. Each suppression is counted in the scan output. Absent: nothing is suppressed. |
| `language.github` | reports, pull requests, commits | Language of everything published to GitHub. Trackers outside GitHub keep the assignment's language. |
| `voice` | every agent and every publishing skill | Voice of the prose a human reads, owned by the `agent-voice` skill: `relaxed` (default) or `technical`. An absent, non-string, or unknown value means `relaxed`. The user's own instruction in the session overrides it. |
| `interactive-testing` | `ai-agent-policy manifest --switch interactive-testing`, `krang`, `raphael`, `interactive-testing`, `merge-github-pr` | `false` switches interactive testing off for the project: no agent runs it, and every report that would carry its result says that interactive testing is switched off for this project. The code review, the security review, the tests, and CI stay. The default is `true`: a project that does not set the key keeps interactive testing, and the installer writes nothing to your `composer.json`. A value that is not a JSON boolean counts as `true`, and the report says so. Read from the default branch, so a pull request that sets `false` takes effect only after it is merged. |
| `helper-agents` | `ai-agent-policy manifest --switch helper-agents`, `krang`, every command and skill that starts an agent, the installer | `false` forbids helper agents for the project: no command and no skill starts one, and the session you talk to does every step itself. Every check stays: the review to zero blocking findings, the security review, the tests, CI, and the checks before a merge. The default is `true`: when your `composer.json` has no key, the installer adds `"helper-agents": true`, and it never changes a value that is there. A value that is not a JSON boolean counts as `true`, and the report says so. Read from the default branch, so a pull request that sets `false` takes effect only after it is merged. |
| `timezone` | PHP standards | The zone the code computes and stores in; every date call passes it explicitly. |
| `tenancy` | authorization review, Laravel architecture | `database` when each tenant has its own database, so the tenant connection is the tenant boundary. |
| `product-docs` | code review | URL of the customer-facing product documentation checked for user-facing behaviour. |
| `jira.product-owner` | `pr-summary` | The product owner's JIRA account ID, used as item 12 of the JIRA shape of the skill. |

### Changed-line coverage in CI

Give the check the same name as `coverage.ci-check`. Check out the exact pull-request head and fetch enough history to resolve its merge base with the target SHA. Generate a Clover report from that checkout and run the installed helper in the check:

```bash
vendor/bin/pest --coverage-clover=coverage.xml
~/.local/bin/ai-test-checks coverage \
  --base "$PR_BASE_SHA" --clover coverage.xml --source src
```

Set `PR_BASE_SHA` to the pull request’s base SHA from the CI event. Repeat `--source` for additional production source paths. Keep the scope aligned with the coverage configuration. The helper uses Clover’s executable PHP line map and prints uncovered changed lines as `file:line`. Keep the job’s checkout and coverage logs so review can verify the exact head, base, and result.

**The manifest is read from the default branch.** `~/.local/bin/ai-agent-policy manifest` prints `extra.ai-olympus` from `origin/<default>:composer.json`, never from the working tree, because the manifest changes what the package executes. A branch that edits the manifest proposes a change; the change governs only after the merge. The default branch is the branch `refs/remotes/origin/HEAD` names, and never a guessed `main` or `master`. When `gh` can answer, that branch must also match the default branch GitHub reports. When `origin/HEAD` is unset or out of date, the manifest is empty and the package keeps its built-in behaviour: run `git remote set-head origin --auto` once in the project.

**Interactive testing is on by default.** Agents exercise a change in the running application, through a real browser or a safe HTTP client, before a pull request can merge. A project that has no local application to run switches that step off with one key:

```json
{ "extra": { "ai-olympus": { "interactive-testing": false } } }
```

The installer never writes the key, so the documented default (`true`) applies until you set it. Only `false` switches the step off. A value that is not a JSON boolean counts as `true`, and the agent says so in its report. While the key is `false`, no agent runs interactive testing, and every report that would carry its result says that interactive testing is switched off for this project. The code review, the security review, the tests, and CI do not change. The security checks that the walkthrough runs against the running application stop with it. The setting is read from the default branch, so a pull request that sets it takes effect only after it is merged. It behaves the same way on Claude Code and on Codex.

**Helper agents are allowed by default.** A run splits its work between helper agents: one implements the change, others review it, test it, and write the reports. A project that wants all the work in the one session you talk to, for example to keep the cost or the number of parallel runs under control, forbids them with one key:

```json
{ "extra": { "ai-olympus": { "helper-agents": false } } }
```

When your `composer.json` has no `helper-agents` key, the installer adds it with the value `true` and never changes a value that is already there. Only `false` forbids helper agents. The installer keeps the formatting of the file: a file it cannot reproduce byte for byte, for example one with a compact list or Windows line endings, stays unchanged, and the install output asks you to add the key yourself. Composer counts `extra` into the content-hash of `composer.lock`, so after that write `composer validate` reports the lock file as out of date and `composer install` warns until you run `composer update --lock`, which refreshes the hash without updating a package. Commit both files together. The Composer plugin runs the same install, so with `auto-install` the first `composer install` or `composer update` after the upgrade writes the key too. A value that is not a JSON boolean counts as `true`, and the agent says so in its report. While the key is `false`, no command and no skill starts a helper agent, also not for a single step, and the session does every step itself. Every check stays: the review to zero blocking findings, the security review, the tests, CI, and the checks before a merge. The same session writes and reviews the change, so every report says that the review was not independent, and that review never counts as the approval of a merge: the merge then needs a GitHub approval or your own instruction in that run. A step the session cannot do without a helper agent stops the command and names the step. Every final report says whether helper agents were allowed. To allow them again, set the key to `true` or remove it. The setting is read from the default branch, so a pull request that sets it takes effect only after it is merged. It behaves the same way on Claude Code and on Codex.

**A gate runs once per git tree.** When the manifest sets `pr-gate`, `gate-fresh`, or `gate-evidence`, it opts into the machine gate record: `~/.local/share/ai-olympus/bin/ai-quality-gate olympus-run --tier full|pr` runs the `gate` or `pr-gate` commands without a shell (the `pr-gate` fixers run before a push through `~/.local/share/ai-olympus/bin/ai-quality-gate olympus-run --exclusive` with `--resource cpu` instead, because a fixer rewrite fails `--tier pr`), under the test-services lock of the project (one lock per resource in `${XDG_CACHE_HOME:-$HOME/.cache}/ai-olympus`, shared by every project and worktree of the account; a caller waits for it up to `AI_OLYMPUS_GATE_LOCK_TIMEOUT` seconds, 3600 by default), and writes a record keyed to the git tree: `<tree>.<tier>.json` with the commands, their exit codes and durations, the head, the environment fingerprint, and the SHA-256 of the log `<tree>.<tier>.log`. `~/.local/share/ai-olympus/bin/ai-quality-gate olympus-verify --tier full|pr <sha>` accepts that record for any commit with the same tree — a rebase, squash, or amend that keeps the bytes keeps it — and then runs `gate-fresh` again. Its exit code is `0` valid, `10` missing, `11` failed, or `12` stale. The record is a local cache: its log hash detects a damaged log and does not prove it authentic, and required CI still applies to every merge. Add the evidence directory to `.gitignore`; the gate refuses to write anywhere else. A project that sets none of the three keys keeps the textual gate record exactly as before, even when it sets `gate`.

**Project instructions take precedence.** Where your `CLAUDE.md`, `AGENTS.md`, `.ai/rules/**`, or the manifest disagree with a packaged rule or skill, the project wins at every severity. The one exception is the security floor: a project instruction cannot disable or weaken a security check, lift a merge gate, move the untrusted-content boundary, or let an agent read an environment value or touch production. The floor names its own exceptions, `helper-agents: false` among them. See [`rules/general/general.md`](../rules/general/general.md).

## Available Commands

```bash
composer olympus -- help                                  # print help
composer olympus -- install                                # install for Claude Code and Codex
composer olympus -- install --force                        # overwrite existing files
composer olympus -- install --symlink                      # prefer symlinks (fallback to copy)
composer olympus -- install --prune                        # remove files in target that no longer exist in source
composer olympus -- install --global                       # also install skills to ~/.claude/skills and ~/.agents/skills
composer olympus -- install --prune-global                 # remove this package's skills from both home locations
composer olympus -- install --disable-co-author-attribution # opt into the global Claude co-author preference
composer olympus -- install --allow-bundled-scripts         # whitelist this package's bundled scripts in ~/.claude/settings.json
composer olympus -- install --allow-subagent-writes         # allow dispatched-subagent file writes (scoped Edit/Write) in .claude/settings.local.json
composer olympus -- install --deny-network-bash             # deny outbound-network Bash commands (curl, wget, ssh, ...) in .claude/settings.local.json
```

## Installer Flow

1. Determine the project root by walking up from the current directory until `composer.json` is found.
2. Resolve the rules source (local `rules/` or `vendor/pekral/ai-olympus/rules`).
3. Install rules into `.claude/rules` and `.codex/rules`.
4. Install skills into `.claude/skills` and `.agents/skills` (and additionally into `~/.claude/skills` and `~/.agents/skills` when `--global` is passed and `HOME`/`USERPROFILE` is set).
5. Copy `agents/` to `.claude/agents` and `.codex/agent-instructions`, install the Codex TOML adapters into `.codex/agents`, and copy `AGENTS.md` to the project root. An existing `AGENTS.md` is never overwritten. The installer never generates a `CLAUDE.md` and never touches an existing one; without a `CLAUDE.md`, Claude Code uses its native `AGENTS.md` fallback. When [Laravel Boost](https://github.com/laravel/boost) is installed, the installer writes no root instruction file and no guideline: Boost generates the guideline file from `.ai/guidelines` (`AGENTS.md` by default for Claude Code; see [`rules/laravel/boost.md`](../rules/laravel/boost.md)). A Codex user on such a project merges the [Codex integration section](../AGENTS.md#codex-integration) into a guideline of their own.
6. Remove any leftover handler under `hooks` in `.claude/settings.local.json` that points at the removed `bash-guard` validator, so a project that once opted into the deleted `--enforce-agent-bash-boundary` flag stops seeing a `PreToolUse` hook error on every Bash call. Only that handler is removed; every other key in the file is preserved, and a project that has no such handler is not written to at all. The file is **read** on every `install` to make this check, so a `.claude/settings.local.json` file that is not valid JSON now ends the install with `Cannot parse Claude settings file <path>: Syntax error.` and exit `1` instead of being skipped. Restart the session afterwards — hooks are read once, at session start. See [`SECURITY.md`](../SECURITY.md#agent-capability-model--residual-risk).
7. Optionally overwrite existing files with `--force`; use `--symlink` to prefer symlinks (fallback to copy on Windows).
8. Surface explicit errors for missing directories, removal failures, and copy/symlink failures.

## CLI Switches

Composer registers the command and install/update events. The pinned Rust
executable runs `ai-team deploy PACKAGE PROJECT` with the selected switches.
It reads the restored package and uses the consuming Composer project as the
destination. Run the Composer command for normal installations. A local change
to a managed profile source stops restoration. A previous, byte-identical
managed version can be upgraded without overwriting local edits.

| Option            | Description                                                                 |
|-------------------|-----------------------------------------------------------------------------|
| `--force`                 | Overwrite files that already exist in the target directory.                                                                                                 |
| `--symlink`               | Create symlinks when the OS permits; automatically falls back to copy.                                                                                      |
| `--prune`                 | Remove files in target that no longer exist in source. A symlink that points outside the package is project-owned and is never removed — Laravel Boost links a project's own skills from `.ai/skills` this way. |
| `--global`                | Opt-in. Also install skills into `~/.claude/skills` and `~/.agents/skills`. Off by default — see [Where skills are installed](#where-skills-are-installed). No effect when `HOME` / `USERPROFILE` is not set. |
| `--prune-global`          | Remove this package's skills from both home locations so project copies load. Matches by skill name; skills under other names are left untouched, and a symlinked install is removed as the link only. Irreversible — see the warning under [Where skills are installed](#where-skills-are-installed). Cannot be combined with `--global`. |
| `--disable-co-author-attribution` | Opt-in. Sets `includeCoAuthoredBy: false` in `~/.claude/settings.json` only when absent. Preserves existing values. See [Global settings and attribution](#global-settings-and-attribution). |
| `--allow-bundled-scripts` | Opt-in. Idempotently appends a narrow allow-list for the installed readers (`ai-team github-load` and `ai-team jira-load`) to `~/.claude/settings.json`, so Claude Code stops prompting on every run. Other entries in `settings.json` are preserved. No effect when `HOME` / `USERPROFILE` is not set. |
| `--allow-subagent-writes` | Opt-in. Idempotently prepends scoped `Edit` / `Write` allow entries for the project working tree to `permissions.allow` in `.claude/settings.local.json`, so a dispatched subagent (e.g. `donatello`) can write files without interactive approval. Existing allow entries and unrelated keys are preserved. |
| `--deny-network-bash`     | Opt-in. Idempotently appends ten `permissions.deny` patterns (`curl`, `wget`, `nc`, `ncat`, `netcat`, `telnet`, `ssh`, `scp`, `sftp`, `openssl s_client`) to `.claude/settings.local.json`, so Claude Code refuses those literal Bash commands. The rule is **session-wide and project-scoped**: inside this project it applies to every agent *and* to your own interactive Bash, never per agent. Existing `allow` and foreign `deny` entries are preserved. It is **not** an egress control — see [`SECURITY.md`](../SECURITY.md#--deny-network-bash) for what it does not cover and how to undo it. |
| *(default)*               | Copy missing files; refresh security rules and remove obsolete `bash-guard` hooks. Preserve root instruction files and global Claude settings.                                                                                                |

## Where skills are installed

Skills go to the project's `.claude/skills` and `.agents/skills` and nowhere else unless you ask for more. Codex's [official skill documentation](https://developers.openai.com/codex/skills/) defines `.agents/skills` as its repository location. The project-first default also follows from how Claude Code resolves a name collision — [its documentation](https://code.claude.com/docs/en/skills) states it plainly:

> When skills share the same name across levels, enterprise overrides personal, and personal overrides project.

So a copy in `~/.claude/skills` wins over the project's own copy, in **every** project on the machine. Install globally and each checkout silently runs whatever version the home directory happens to hold, rather than the version it has checked out — the two drift apart the moment one project upgrades the package and another does not, and nothing in the session surfaces which one won.

Global skills load their private command support from `~/.claude/ai-olympus-commands` and `~/.agents/ai-olympus-commands`. The installer manages those package directories with `--global` and removes them with `--prune-global`.

Keeping the install local ties each project to its own `composer.lock`. Pass `--global` when you genuinely want one shared set across projects that do not carry the package themselves; it installs to both locations, and the home copy then takes precedence.

Upgrading from a version that always installed globally (every release before this flag existed) leaves the old home copies behind, and those keep shadowing the project. Clear them once:

```bash
composer olympus -- install --prune-global
```

It removes only the skill directories this package ships and leaves everything else in `~/.claude/skills` and `~/.agents/skills` alone.

> [!WARNING]
> The match is by skill **name**, and the removal is immediate and irreversible — there is no dry run and no backup. If you hand-edited a home skill that shares a name with one this package ships, `--prune-global` deletes your edited copy too, because a customised copy and a stale one are indistinguishable from the outside. Move such a skill to a name this package does not use before running the flag.

## Installing without Composer (plugin marketplace)

The package is a Claude Code plugin as well as a Composer plugin. Most of what it ships — the git, code-review, compound-engineering, writing, and security rules, and every skill that is not PHP-specific — needs no PHP at all, and a project without Composer had no way to reach any of it.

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

The local marketplace reads the assembled repository root. Rebuild the profile in a clean checkout when the pinned version changes. Keep the checkout available to the client.

### What the plugin loads, and what it cannot

Claude Code reads `skills/` and `agents/` out of a plugin directory. It reads **neither `rules/` nor a `CLAUDE.md`** — there is no plugin mechanism for a project-scoped always-on instruction file. So the split is:

| | Loaded by the plugin |
|---|---|
| 83 skills (`skills/*/SKILL.md`) | ✅ automatically |
| 9 agents (`agents/*.md`) | ✅ automatically |
| `/build-prototype`, `/do-it`, `/merge-next-issue`, `/prepare-issue-for-merge`, `/prepare-pr-for-merge`, `/redesign-page`, `/report-code-review`, `/test-assignment` (`commands/*.md`) | ✅ automatically |
| Rules (`rules/**`) | ❌ Composer only |
| `.claude/settings.local.json` switches (`--deny-network-bash`, …) | ❌ Composer only |

The package used to ship a `/ai-olympus:install-rules` command that copied `rules/` out of the plugin directory. Current plugin installs load the eight public command contracts listed above. Install through Composer to load the rules.

Skills, agents, and the command update on their own after `/plugin update`.

### Which path to choose

Take **Composer** on any PHP project. It installs the rules without a second step, it carries the opt-in security switches, and it pins the whole package to that project's `composer.lock` — so two checkouts cannot silently drift onto different versions.

Take the **plugin marketplace** when the project has no `composer.json` to install into, or when you want the skills and agents available without adding a dev dependency.
