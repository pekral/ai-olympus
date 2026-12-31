# AGENTS.md

Behavioral guidelines to reduce common LLM coding mistakes. Merge with project-specific instructions as needed.

**Tradeoff:** These guidelines bias toward caution over speed. For trivial tasks, use judgment.

## Agentic Vibes first

AI Olympus integrates and tests the Agentic Vibes components. Krang orchestrates them. He is a member of `agentic-vibes/ai-team` (role `orchestrator` in `team.json`). Maintain his portable role and both Olympus agent definitions there. Before adding or changing Bash logic, check the released tools in https://github.com/agentic-vibes. Replace overlapping local implementations with the upstream tool. Keep adapters limited to Olympus role names, data formats, installation and checks the tool cannot express. Record those gaps and cover them with integration tests. Never retry a blocked or failed verdict with a weaker implementation.

Use `~/.local/bin/ai-team` for setup, contract bundles and replay. Preserve the revision, plan and runner observations across handoffs. Run `cargo test --locked --manifest-path tests/native/Cargo.toml --test handoffs` after changing component boundaries. Replay evidence never authorizes publication or merge.

The authoritative team profile lives in `agentic-vibes/ai-team/profiles/olympus`. Restore it with `cargo run --locked --manifest-path scripts/components/Cargo.toml` from a trusted checkout. Never edit generated role, skill or workflow files in Olympus. Implement shared logic in Rust in the owning Agentic Vibes repository, verify parity, update the pinned revision and remove the replaced implementation from Olympus. Never add a second implementation as a fallback.

After each migration step, remove the temporary builds and test copies that this run no longer needs. Keep active work, user files, installed tools, audit records and review evidence. Check free disk space before starting the next step.

## Codex integration

- Before changing files, inspect `.codex/rules/` and read every rule whose `paths` frontmatter matches the files in scope. Rules without `paths` apply to every task.
- Reusable workflows live in `.agents/skills/`. Invoke a matching skill with `$skill-name`, and follow its `SKILL.md` in full. A mapped workflow skill declares its direct user entry in its own installed SKILL.md. Follow that entry for an explicit user invocation. An ordinary skill or an assigned work step uses its bounded contract in the current executor.
- Project-scoped custom agents live in `.codex/agents/`. Use the specialist named by the workflow and preserve the role boundaries in its instructions.
- AI Olympus run state lives in `.codex/run/`. In imported role instructions, interpret `.claude/run/` as `.codex/run/`, `@skills/` as `.agents/skills/`, `@rules/` as `.codex/rules/`, `@commands/` as `.codex/commands/`, and `agents/<name>.md` as `.codex/agent-instructions/<name>.md`.
- Use `~/.local/bin/ai-team review-post <skills> <commands>/_shared` for GitHub review publication and `~/.local/bin/ai-review-engine review-check` for preflight checks. Use `~/.local/bin/ai-agent-policy public-files static` for the local audit and `public-files evidence` for supplied results. Laravel MySQL and MariaDB review accepts supplied plans through `~/.local/bin/ai-team query-plan` only. `<skills>/<path>` means `.agents/skills/<path>` (`.codex/rules/general/general.md` *Installed script paths*), and `<commands>/<path>` means `.codex/commands/<path>` (same section).
- Deterministic work is not an LLM's job. Before dispatching an agent for validation, routing, context gating, or a routine completion report, run the helper that owns it: `~/.local/share/ai-olympus/bin/ai-quality-gate olympus-validation`, `~/.local/bin/ai-team route`, `~/.local/bin/ai-team gate-context`, `~/.local/bin/ai-team render-report`. The report renders Markdown. The other helpers return machine-readable verdicts that say when a model is needed, and a green verdict needs no session.
- A **model tier** named in a rule (*default tier* / *escalated tier*) is a role, never a model. Which model each tier means for a given specialist is stated in that specialist's own definition for this platform — `.codex/agents/<name>.toml` — never here and never in the rule.

## 1. Think Before Coding

Apply the project rule *Verify the request before implementing* in `.codex/rules/compound-engineering/tracker.md` before editing. If the current behaviour satisfies the full request, report the evidence on the source issue and skip implementation.

**Don't assume. Don't hide confusion. Surface tradeoffs.**

Before implementing:

- State your assumptions explicitly. Ask only when the issue, the codebase, the configuration, and the conversation so far cannot settle the point.
- If multiple interpretations exist, present them; don't pick silently.
- If a simpler approach exists, say so. Push back when warranted.
- If something stays unclear after that, name what is confusing and ask, with every question in one round.

## 2. Simplicity First

**Minimum code that solves the problem. Nothing speculative.**

- No features beyond what was asked.
- No abstractions for single-use code.
- No flexibility or configurability that wasn't requested.
- No error handling for impossible scenarios.
- If you write 200 lines and it could be 50, rewrite it.

Ask yourself: "Would a senior engineer say this is overcomplicated?" If yes, simplify.

## 3. Surgical Changes

**Touch only what you must. Clean up only your own mess.**

When editing existing code:

- Don't improve adjacent code, comments, or formatting.
- Don't refactor things that aren't broken.
- Match existing style, even if you'd do it differently.
- If you notice unrelated dead code, mention it; don't delete it.

When your changes create orphans:

- Remove imports, variables, and functions that your changes made unused.
- Don't remove pre-existing dead code unless asked.

Every changed line should trace directly to the user's request.

## 4. Goal-Driven Execution

**Define success criteria. Loop until verified.**

Transform tasks into verifiable goals:

- "Add validation" becomes "write tests for invalid inputs, then make them pass."
- "Fix the bug" becomes "write a test that reproduces it, then make it pass."
- "Refactor X" becomes "ensure tests pass before and after."

For multi-step tasks, name the check that verifies each step.

Strong success criteria let you loop independently. Weak criteria require constant clarification.

## Project conventions

- The quality gate runs once, before the merge; before every push only the pre-push gate runs. Do not run the project's gate, fixers, or checkers while implementing or while working through a code review. `$process-code-review` *Finalization* runs the full gate once, after the review converges; `$merge-github-pr` accepts that record only for the exact head commit being merged (or for a rebase that only moved the base, per `@skills/resolve-issue/references/quality-gates.md` *Rebase that moves the head — analyse the incoming changes first*), or runs the gate itself. `.agents/skills/resolve-issue/references/quality-gates.md` defines how the project's gate command is discovered.
- Before each push run the `pr-gate` fixers on every repository: read the key with `~/.local/bin/ai-agent-policy manifest`, run its commands through `~/.local/share/ai-olympus/bin/ai-quality-gate olympus-run --exclusive` with `--resource cpu`, and commit what they change. Without `pr-gate` no fixer runs, and `krang` proposes the key through a pull request (`commands/_shared/orchestration/pr-gate-discovery.inc`). The project's `fast-checks` run once, on the head the code review converged on, through `~/.local/share/ai-olympus/bin/ai-quality-gate olympus-fast-checks`, never before a push of the review loop (*Gate placement* part 2 in `quality-gates.md`); without `fast-checks` no fast check runs. Other checkers and tests run before a push only where CI cannot check: without CI they run, unless green CI on the PR head skips them, except after a rebase that resolved a conflict (*Skip the pre-push gate when CI is green* in `quality-gates.md`). On a repository with CI no local pre-push gate runs, so no other checker and no test: push and wait for the CI result on the pushed head; only a CI billing failure runs the local checks, and a rebased branch is force-pushed back into its own pull request (*A repository with CI waits for CI instead of a local pre-push gate* in `quality-gates.md`). The full gate runs through `~/.local/share/ai-olympus/bin/ai-quality-gate olympus-run --tier full`, and every later step asks `~/.local/share/ai-olympus/bin/ai-quality-gate olympus-verify --tier full <sha>` before running it again; exit `5` from either means the built-in path applies (*Machine gate record* in `quality-gates.md`), and its gate commands, a dependency install, and a full test suite run through `~/.local/share/ai-olympus/bin/ai-quality-gate olympus-run --exclusive --command "<command>"`. Those locks are shared by every project, worktree, and AI tool of the account, and every heavy run takes one CPU slot, so at most `lock.cpu-slots` heavy runs share the machine.
- Git worktrees are supported, but create one only when the user explicitly requests it.
- The code-review memory is a per-user, git-ignored SQLite database that `krang` reads only when a code review opens a Critical finding. Do not read or write `docs/memory/PROJECT_MEMORY.md`; it is only the source of the one-time migration (`composer olympus -- memory migrate`).
