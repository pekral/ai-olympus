# Skill Catalog

All 83 skills this package ships, grouped by what you reach for them for. Each description is the
skill's own `description:` front-matter, trimmed to one line — nothing here claims a capability the
skill does not declare.

A skill is invoked by name: `/skill-name` in Claude Code, `$skill-name` in Codex. Follow any row's
link to read the skill itself.

| Group | Skills |
|---|---|
| [Issue → PR workflow](#issue--pr-workflow) | 17 |
| [Code review](#code-review) | 8 |
| [Security](#security) | 8 |
| [Testing](#testing) | 10 |
| [Databases](#databases) | 6 |
| [Frontend & UI](#frontend--ui) | 9 |
| [Content & writing](#content--writing) | 4 |
| [Infrastructure & performance](#infrastructure--performance) | 6 |
| [Refactoring & code quality](#refactoring--code-quality) | 6 |
| [Analysis & planning](#analysis--planning) | 6 |
| [Meta & tooling](#meta--tooling) | 2 |

## Issue → PR workflow

| Skill | What it is for |
|-------|----------------|
| [`build-prototype`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/build-prototype/SKILL.md) | Building a runnable prototype, exercising its criteria interactively, and repairing observed defects |
| [`resolve-issue`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/resolve-issue/SKILL.md) | Resolving an issue from any supported tracker (GitHub, JIRA, Bugsnag) |
| [`prepare-issue-context`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/prepare-issue-context/SKILL.md) | Preparing data and context before /resolve-issue, TDD, or CR runs |
| [`verify-merge-readiness`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/verify-merge-readiness/SKILL.md) | A GitHub issue, a GitHub pull request, or a JIRA issue must have its pull request brought to a merge-ready state without merging, then summarized in one source-issue TL;DR while superseded preparation comments are removed safely |
| [`merge-next-issue`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/merge-next-issue/SKILL.md) | One oldest unclaimed GitHub issue in the current repository must be resolved, interactively tested, and merged without an issue argument |
| [`merge-review-comments`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/merge-review-comments/SKILL.md) | The operator explicitly asks to merge the latest review comments of one tracker item (a GitHub issue, a JIRA issue, or a Bugsnag error) into one complete comment; only the operator can start it |
| [`do-it`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/do-it/SKILL.md) | Free-form instructions with several tasks must become a prioritised queue of issues and be executed to converged pull requests: an existing issue is reused, the order comes from priority, difficulty, and duration, and the parallel batches come from `~/.local/share/ai-olympus/bin/ai-agent-router parallel` |
| [`process-code-review`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/process-code-review/SKILL.md) | Processing pull request code review feedback |
| [`merge-github-pr`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/merge-github-pr/SKILL.md) | Safely merge GitHub pull requests that are ready |
| [`merge-github-pr-fast`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/merge-github-pr-fast/SKILL.md) | Land a hotfix pull request now, only on the user's explicit `/merge-github-pr-fast`: one security-only check of the diff, then green CI or a passing gate on the head commit |
| [`mark-ready-to-deploy`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/mark-ready-to-deploy/SKILL.md) | The operator's own chat message says a task or a pull request is ready to deploy: marks the pull request, its closing issues, and the named JIRA issues ready to deploy and assigns each back to the pull-request author |
| [`pr-summary`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/pr-summary/SKILL.md) | Summarizing current PR changes for the development and product team |
| [`create-issue`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/create-issue/SKILL.md) | Create a single issue from provided text without modifying its content |
| [`create-issues-from-text`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/create-issues-from-text/SKILL.md) | Break down assignment into multiple structured issues |
| [`github-issue-triage`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/github-issue-triage/SKILL.md) | GitHub issues must be prioritized, sorted, or labelled by type, the open backlog swept (merged issues closed, epics kept flat, issues re-parented), a new issue checked against the code (already implemented, reproducible, or missing detail), or the issues labelled `analyze` analysed and labelled with their effort size |
| [`github-release-roadmap`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/github-release-roadmap/SKILL.md) | Planning a GitHub release roadmap for one repository |
| [`publish-github-release`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/publish-github-release/SKILL.md) | Publish the next version of the repository, only on the user's explicit `/publish-github-release`: checks that the release milestone has no open issue or pull request, audits the security of the diff since the last tag, merges the release pull request, and publishes the tag and the GitHub release |
| [`composer-update-pr`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/composer-update-pr/SKILL.md) | Updating the Composer dependencies of a project and opening a Draft pull request with a TL;DR of the updates |

## Code review

| Skill | What it is for |
|-------|----------------|
| [`code-review`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/code-review/SKILL.md) | Senior PHP code review focused on architecture, business logic, and risk detection |
| [`code-review-github`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/code-review-github/SKILL.md) | Perform code review for GitHub pull requests and post findings as PR comments plus a non-technical summary to every linked issue |
| [`code-review-jira`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/code-review-jira/SKILL.md) | Run code review for JIRA issues and publish results to GitHub PR and JIRA |
| [`code-review-bugsnag`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/code-review-bugsnag/SKILL.md) | Run code review for a Bugsnag error and publish results to the linked GitHub PR and the Bugsnag error |
| [`api-review`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/api-review/SKILL.md) | Reviewing HTTP API design in a PR or change set |
| [`assignment-compliance-check`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/assignment-compliance-check/SKILL.md) | Checking that the pull request implementation actually fulfills the business requirements stated in the linked issue or task |
| [`laravel-authorization-review`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/laravel-authorization-review/SKILL.md) | Reviewing authorization / access control in a Laravel project |
| [`atomicity-audit`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/atomicity-audit/SKILL.md) | Reviewing changed shared state for evidence-backed atomicity, crash-consistency, and lost-update failures |

## Security

| Skill | What it is for |
|-------|----------------|
| [`security-review`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/security-review/SKILL.md) | Performing a focused security review for Laravel/PHP projects |
| [`security-audit`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/security-audit/SKILL.md) | The user explicitly asks for a security audit of the whole repository or of one subsystem; every code review also runs it in *Diff mode* over the current diff |
| [`git-history-exposure-audit`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/git-history-exposure-audit/SKILL.md) | The user explicitly asks what the git history and the GitHub texts of a repository still expose; every code review of a public repository also runs it in *Review mode* over the commits the pull request adds |
| [`security-bounty-hunter`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/security-bounty-hunter/SKILL.md) | Hunting for exploitable, remotely reachable vulnerabilities in a PHP/Laravel codebase for responsible disclosure or a bounty submission, not a general best-practices review |
| [`security-threat-analysis`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/security-threat-analysis/SKILL.md) | Analyzing a specific security threat from a referenced source (CVE, GHSA, security advisory, blog post, or write-up) |
| [`laravel-security`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/laravel-security/SKILL.md) | Building, configuring, or hardening security-sensitive Laravel features |
| [`laravel-public-files-audit`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/laravel-public-files-audit/SKILL.md) | The user explicitly asks whether a Laravel project serves files that must never be public; the security view of every code review of a Laravel project runs its full static scan |
| [`machine-payments-protocol`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/machine-payments-protocol/SKILL.md) | Implementing, designing, or reviewing the Machine Payments Protocol (MPP) HTTP 402 payment flow in a Laravel/PHP application |

## Testing

| Skill | What it is for |
|-------|----------------|
| [`test-driven-development`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/test-driven-development/SKILL.md) | Implementing a feature or bugfix with strict TDD |
| [`test-audit`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/test-audit/SKILL.md) | The single test-value bar: an authoring gate for new or changed tests, a code-review lens for changed tests, and an explicit read-only audit that proposes KEEP / CONSOLIDATE / MOVE / DELETE with evidence |
| [`create-test`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/create-test/SKILL.md) | Creating or updating the minimum tests that protect the changed behaviour, then verifying coverage of the changed code |
| [`create-missing-tests-in-pr`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/create-missing-tests-in-pr/SKILL.md) | A PR review already exists and its missing tests — only for a missing behavioural contract — must be completed |
| [`rewrite-tests-pest`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/rewrite-tests-pest/SKILL.md) | Rewriting existing tests to Pest syntax |
| [`e2e-testing`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/e2e-testing/SKILL.md) | Writing or stabilizing Playwright end-to-end browser tests against a Laravel app |
| [`interactive-testing`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/interactive-testing/SKILL.md) | Verifying user-visible project changes against an assignment and the actual code diff in an interactive browser; a project switches it off with the manifest key `interactive-testing` set to `false` |
| [`auto-interactive-testing`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/auto-interactive-testing/SKILL.md) | Working through every open `interactive-testing` issue as one unattended batch: fix the linked defects, run the scenarios, resolve and merge new defects, re-test, clean up, then report and close each issue |
| [`test-assignment`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/test-assignment/SKILL.md) | A task's pull request must be tested against its assignment and the test must prove that nothing else broke |
| [`tester-cookbook`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/tester-cookbook/SKILL.md) | Preparing a concise QA report for an internal tester from a JIRA task and its linked pull requests |

## Databases

| Skill | What it is for |
|-------|----------------|
| [`mysql-patterns`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/mysql-patterns/SKILL.md) | Designing MySQL schema features or applying advanced MySQL patterns in Laravel |
| [`mysql-problem-solver`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/mysql-problem-solver/SKILL.md) | Analyze real MySQL query and schema problems using code inspection, schema review, and EXPLAIN when available |
| [`postgres-patterns`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/postgres-patterns/SKILL.md) | Designing PostgreSQL schema features or applying advanced Postgres patterns in Laravel |
| [`redis-patterns`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/redis-patterns/SKILL.md) | Using Redis in a Laravel app |
| [`laravel-horizon-audit`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/laravel-horizon-audit/SKILL.md) | Auditing the Laravel Horizon, Redis queue, job, deployment, and monitoring configuration of a project |
| [`laravel-telescope`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/laravel-telescope/SKILL.md) | Analyzing Laravel Telescope requests from URL and DB |

## Frontend & UI

| Skill | What it is for |
|-------|----------------|
| [`frontend-patterns`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/frontend-patterns/SKILL.md) | Building Livewire/Blade/Alpine UI in a Laravel app |
| [`frontend-a11y`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/frontend-a11y/SKILL.md) | Building or reviewing accessible UI in a Laravel app |
| [`frontend-design-direction`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/frontend-design-direction/SKILL.md) | The work is not just making UI function but making it feel purposeful and polished |
| [`page-redesign`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/page-redesign/SKILL.md) | Redesigning an existing page so non-technical operators can work it quickly |
| [`deliver-page-redesign`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/deliver-page-redesign/SKILL.md) | One page of a running application must be redesigned end to end from its URL: previews approved by the user first, then implementation and an interactive browser walkthrough |
| [`frontend-slides`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/frontend-slides/SKILL.md) | Building standalone HTML/CSS/JS presentation slide decks |
| [`diagram-design`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/diagram-design/SKILL.md) | A change, analysis, or document needs a diagram |
| [`design-system`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/design-system/SKILL.md) | Generating, auditing, or reviewing the visual design system of a Laravel app |
| [`seo`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/seo/SKILL.md) | Auditing, planning, or implementing SEO in a Laravel app |

## Content & writing

| Skill | What it is for |
|-------|----------------|
| [`agent-voice`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/agent-voice/SKILL.md) | Writing prose a human reads — a chat reply, the final report, or a tracker comment — in the selected voice (`relaxed` by default, or `technical`) |
| [`unslop`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/unslop/SKILL.md) | Cutting AI tells from a text; every tracker comment for people to read goes through it before the publish |
| [`web-article-writer`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/web-article-writer/SKILL.md) | Writing, rewriting, or adapting a publication-ready article for a website or blog |
| [`x-brand-writing`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/x-brand-writing/SKILL.md) | Drafting two distinct copy-ready X posts or threads for a host project from verified evidence, with its voice and existing assets, without publishing |

## Infrastructure & performance

| Skill | What it is for |
|-------|----------------|
| [`repository-maintenance`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/repository-maintenance/SKILL.md) | Generating a versioned maintenance profile and agent guide from project evidence, with a patch the owner can apply |
| [`digitalocean`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/digitalocean/SKILL.md) | Inspecting DigitalOcean resources (droplets, App Platform apps and logs, managed databases, Kubernetes clusters, domains and DNS records, load balancers, monitoring alerts) with the official `doctl` CLI |
| [`docker-patterns`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/docker-patterns/SKILL.md) | Writing or reviewing Docker and docker-compose setups for a Laravel application |
| [`latency-critical-systems`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/latency-critical-systems/SKILL.md) | Working on latency-sensitive Laravel paths |
| [`php-memory-leak-audit`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/php-memory-leak-audit/SKILL.md) | A code review diff changes asynchronous PHP code (a queue job, a queued listener, a worker) that can keep memory alive between jobs; only `leonardo` runs it |
| [`vite-patterns`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/vite-patterns/SKILL.md) | Configuring or optimizing Vite (laravel-vite-plugin) asset bundling in a Laravel app |

## Refactoring & code quality

| Skill | What it is for |
|-------|----------------|
| [`simplification-audit`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/simplification-audit/SKILL.md) | The user explicitly asks for an audit of the codebase or to refactor a part of the codebase, and `MODE=cr` over the current diff of every code review |
| [`class-refactoring`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/class-refactoring/SKILL.md) | Refactor PHP classes to improve structure, readability, and maintainability while preserving behavior |
| [`refactor-entry-point-to-action`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/refactor-entry-point-to-action/SKILL.md) | Refactoring controller, job, command, listener, or Livewire entry-point logic into a dedicated Action class while preserving behavior and response contracts |
| [`git-workflow`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/git-workflow/SKILL.md) | Choosing a Git branching strategy or handling merge vs rebase, conflicts, stashing, undoing mistakes, and release tagging |
| [`laravel-architecture-guard`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/laravel-architecture-guard/SKILL.md) | A Laravel project's layering (Action → ModelService → Repository / ModelManager, or the project's own layers) must be enforced by a test instead of review |
| [`cleanup-local-branches`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/cleanup-local-branches/SKILL.md) | Cleaning up local Git branches after origin pruning |

## Analysis & planning

| Skill | What it is for |
|-------|----------------|
| [`analyze-problem`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/analyze-problem/SKILL.md) | Verify the cause of a problem and turn the findings into a tracker assignment using the shared GitHub or Jira template. |
| [`blast-radius-analysis`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/blast-radius-analysis/SKILL.md) | A planned code change must be mapped to everything that depends on it before implementation starts |
| [`analyze-support-issue`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/analyze-support-issue/SKILL.md) | A JIRA issue from a support team needs an analysis a non-technical colleague can act on |
| [`product-capability`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/product-capability/SKILL.md) | A PRD or product intent is clear but the implementation constraints are not |
| [`understand-propose-implement-verify`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/understand-propose-implement-verify/SKILL.md) | Following a strict problem-solving loop: understand, propose, implement, verify |
| [`smartest-project-addition`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/smartest-project-addition/SKILL.md) | You want exactly one high-impact, concrete proposal for the next project addition |

## Meta & tooling

| Skill | What it is for |
|-------|----------------|
| [`skill-creator`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/skill-creator/SKILL.md) | Creating a new Agent skill in this repository |
| [`documentation-sync`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/documentation-sync/SKILL.md) | Comparing existing project documentation with implementation before a pull request or in a guarded standalone audit |

---

Writing the README itself is not in this catalog.
[`pekral/github-readme-generator`](https://github.com/pekral/github-readme-generator) is a
standalone Agent Skill that builds a repository's root `README.md` from its code, manifests,
scripts, tests, and workflows. Install it with `npx skills add pekral/github-readme-generator`, or
as a Claude Code plugin from its own marketplace.
