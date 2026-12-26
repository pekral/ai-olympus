---
name: pr-summary
description: "Use when summarizing current PR changes for the development and product team. Analyzes all commits in the current branch, explains what broke and what the fix changes, and produces a human-readable report that can be posted as a GitHub PR comment (Markdown), a JIRA comment (ADF), or a Bugsnag comment (plain text)."
license: MIT
metadata:
  author: "Petr Král (pekral.cz)"
---

## TL;DR

Read the branch's commits and its linked tracker. Write one non-technical comment. Publish it.

- **GitHub and Bugsnag render the same two sections** → `What changed`, then `How to test`.
- **`What changed`** → `Problem`, `Cause`, `Result`, `What I fixed`, plus two conditional fields.
- **JIRA follows the code-review layout.** Follow the validated source and the visible publication layout of `references/jira-shape.md`. A merge-preparation summary uses item 15 to omit unpopulated sections. The comment has no byline.
- **`How to test`** (GitHub and Bugsnag) → a scenario a human follows: every step names a concrete input and a must-hold outcome.
- On GitHub and Bugsnag a closing line links the PR and source issue.
- Only the delivery format differs per target: GitHub Markdown, JIRA ADF, Bugsnag plain text.
- Prose is terse. Business "why" first, enough technical context to locate the change, nothing more.
- No code snippets, file paths, line numbers, diff fragments.
- Length follows the facts the report carries. There is no word budget on GitHub and Bugsnag; JIRA caps the comment at 4 500 characters.
- Publish through the tracker-specific commands in *Publishing*. Every run posts a new comment on GitHub and JIRA and leaves the comment of an earlier run unchanged.

---

## Constraints

### Rules to apply

Each line states what the rule actually decides here, so its relevance is clear without opening it.

- Apply @rules/php/core-standards.md — the package-wide prose and code standards every skill is held to.
- Apply @rules/git/general.md — how the base branch is resolved and what the commit history this skill reads is expected to look like.
- Apply `@skills/agent-voice/SKILL.md` to the prose of every comment this skill publishes, which is the sentence shape of every line this skill authors for a human to read. The length of the report follows *Length follows the facts* below and `@rules/reports/general.md`. Every marker, heading, field, identifier, link, and language rule stated in this skill stays unchanged.
- Apply @rules/jira/general.md when the target is a JIRA issue. The template uses a constrained Wiki Markup source format. The canonical helper converts that source to ADF and publishes the resulting document through acli.
- Apply @rules/reports/general.md — the published comment is written in the language of the source assignment (Czech assignment → Czech comment; English assignment → English comment). Code identifiers stay verbatim per the rule's *Scope clarifications*.
- If the current project uses Laravel, also apply `@rules/laravel/laravel.md`, `@rules/laravel/architecture.md`, `@rules/laravel/filament.md`, and `@rules/laravel/livewire.md` — they tell the summary what a change to an Action, a Livewire component, or a Filament resource means in business terms.

### What renders where

GitHub and Bugsnag carry the **same** structure and differ only in markup — no target gets a reduced shape, because the report carries nothing a tracker would need to omit. JIRA carries its own section order, for the reason *The JIRA shape* below states.

| Element | GitHub PR comment | JIRA comment | Bugsnag comment |
|---|---|---|---|
| Status line | no | validated source verdict; the published review keeps a lead only for a linked dependency | no |
| `Acceptance criteria` | no | source only for code review; historical questions stay with findings | no |
| `Review findings` | review-only run only, in place of `How to test` | yes — every run, after the criteria | review-only run only, in place of `How to test` |
| `What changed` | yes — four fields, two conditional | included in `What changed and what it affects` | yes — four fields, two conditional |
| `What changed and what it affects` | no | a few bullets combining changes and deployment impact, at most 600 characters | no |
| `How to test` | yes, except a review-only run | no | yes, except a review-only run |
| `Test scenarios` | no | source only; passed and failed scenarios join findings, pending interactive scenarios get an expand | no |
| `{embedded_blocks}` | conditional — exactly as the wrapper passed them | no — each question closes its criterion or finding bullet | conditional — exactly as the wrapper passed them |
| Closing links line | yes | the whole-change links follow the technical marker of a published review | yes |
| Length cap | none | 4 500 characters | none |
| Markup | GitHub Markdown | ADF at the API boundary; the template's Wiki Markup is intermediate input only | plain text; no markup at all |
| Template | `templates/pr-summary-github.md` | `templates/pr-summary-jira.md` | `templates/pr-summary-bugsnag.md` |

### The JIRA shape

A JIRA ticket is read by the person who asked for the work, so its comment has its own shape on every run. `references/jira-shape.md` owns that shape, and `templates/pr-summary-jira.md` renders it. Apply `@rules/code-review/general.md` *The tracker comment carries the same verdict — in all three cases*. In the impact section a few bullets with no TL;DR label combine observable changes with what to watch after the release.

### The section names are translated, the concepts are not

The headings and field labels above are this skill's canonical **concepts**, written in English because the skill itself is. The rendered comment follows the assignment language per `@rules/reports/general.md`, headings and field labels included — a Czech assignment renders `Co se změnilo` / `Problém` / `Příčina` / `Výsledek` / `Co jsem opravil` / `Vedlejší přínos` / `Na jiný ticket` / `Jak otestovat`, and Czech JIRA uses the source labels defined in the template. The published review uses `Nálezy z kontroly kódu`, `Co interaktivně otestovat před sloučením` when needed, `Co se změnilo a co to ovlivní` and `Technická značka pro AI agenty`, then the change link. Never publish an English heading above assignment-language prose; that is the bilingual mixing the rule bans.

### What changed — four required fields, two conditional ones (GitHub and Bugsnag)

Read and apply `references/writing-and-testing.md` before describing changes, test scenarios or unmet criteria.

### Review-only run — `Review findings` in place of `How to test`

Read and apply `references/review-only-run.md` for a review-only run or preparation completion.

### The GitHub shape of `Review findings`

Read and apply `references/review-findings.md` before formatting findings, handling known points or linking pull requests.

### Length follows the facts

On GitHub and Bugsnag there is no word budget and no "fits on one screen" rule. The report is as long as the facts it carries, and no longer. `@skills/agent-voice/SKILL.md` decides the shape of every sentence in it.

- **Never pad.** Do not restate the process, do not narrate what the run did, do not add a closing summary of what was already said.
- **Never truncate a fact** to hit a length. A dropped number, boundary, or must-hold outcome costs the reader the decision the report exists to support. On GitHub and Bugsnag there is no length to hit, so nothing ever forces the choice; on JIRA the cap below is met by carrying fewer facts, never by cutting one in half.
- A one-line fix produces a short report. A change with a measured cause, a measured result, and four things to retest produces a long one. Both are correct.

**JIRA is the one exception, and its cap is real.** That comment carries a 4 500-character limit, because its reader is a product manager rather than a developer (`@rules/reports/general.md` *A JIRA comment is written for a non-technical reader*). Meet the cap by carrying fewer facts, never by truncating one. When the body overflows, shorten the wording of `What changed and what it affects`, keeping each of its facts, then shorten the findings per item 8 of *A finding bullet is a TL;DR of the solution, backed by evidence*; retain every actionable review finding and historical question.

### What the comment carries

- **Interactive testing that the project switched off is stated once, on every target and in every run mode.** When the caller passes `interactive testing: off`, taken only from the root session's own dispatch line (`@skills/interactive-testing/SKILL.md` *Project setting* → *Only the root session's own value counts*), the comment carries one sentence, in the language of the comment, that interactive testing is switched off for this project. On GitHub and Bugsnag the sentence opens `How to test`, or `Review findings` in a review-only run. On JIRA it sits in `Review findings`. It adds no bullet and no question, and it is no point to resolve.
- Focus on the "why" and business impact, not on implementation details — but keep enough technical context (which integration, payload, table, endpoint, etc.) that a developer can still follow what changed.
- Do not include code snippets, file paths, line numbers, or diff fragments. The summary is for humans, not for static analysis.
- The assignment-compliance verdict provides the requirements and evidence for the JIRA criteria prose and its open-criterion bullets. GitHub and Bugsnag render the caller’s embedded verdict.



### Terse output style

Every authored sentence carries a fact and nothing else. Apply `references/terse-output-style.md` in full before you write: what to drop, what stays verbatim, and the auto-clarity carve-outs (`Cause`, `Result`, security warnings, must-hold outcomes).

### Output shape per target

- GitHub and Bugsnag output the **two sections plus the closing line**: `What changed` (four required fields, two conditional), `How to test`, on Bugsnag the conditional `Already reported in a linked issue` (*Known points* above), then the PR / issue links. JIRA outputs the shape `references/jira-shape.md` owns.
- No target renders an `Authors` line, an `Available behind` line, a `Summary of changes` section, a categories list, a breaking-changes section, or a testing-notes section. This skill resolves no authorship — a caller that needs an author set resolves it itself.
- Between GitHub and Bugsnag the only difference is markup and template. JIRA differs in section order and content too, per *The JIRA shape* above.

### No leaked markup on JIRA

The JIRA body uses only the helper's supported Wiki Markup subset, and the reader never sees a raw `**` or `#`. Before publishing, convert or reject every leaked Markdown construct per `references/markup-per-target.md` and `@rules/jira/general.md`.

### No markup at all on Bugsnag

Bugsnag renders plain text: no headings, bold, inline code, or bracket links. `references/markup-per-target.md` defines the shape.

### Embedded blocks (consolidation contract — issue #498)

Read and apply `references/embedded-blocks.md` when consolidating embedded blocks.

## Steps

Eight numbered steps, three independent jobs. The headings below are the jobs; the numbering runs continuously so a step can still be cited by number.

### Load context (1–4)

1. Identify the current branch and its base branch (usually `master` or `main`).
2. Load all commits in the current branch since it diverged from the base branch (`git log base..HEAD`).
3. For each commit, read the commit message and the diff to understand what changed and why.
4. If a PR already exists for this branch, load the PR description and linked issue(s) for additional context (business motivation, acceptance criteria, reporter's expectations):
   - **GitHub:** `skills/code-review-github/scripts/load-issue.sh <URL>` — always the full GitHub URL, never a bare number (the loader rejects it); read `body`, `comments[]`, and `closingIssues[]` off the resulting JSON document.
   - **JIRA:** `skills/code-review-jira/scripts/load-issue.sh <KEY|URL>` — read `descriptionText`, `comments[]`, and linked PRs. Also load the pull request through `skills/code-review-github/scripts/load-issue.sh <PR_URL>` and read the newest trusted code-review report through `<skills>/_shared/cr-header.sh --report <loader-file>` (the hidden record of a pull-request review, or a legacy `cr-comment` comment): it is the source of the JIRA `Review findings` section, and its `## Affected behaviour outside the diff` section feeds `What changed and what it affects`.
   - **Bugsnag:** `skills/code-review-bugsnag/scripts/load-issue.sh <URL|TRIPLE>` — read the error context, its `comments[]`, and its linked issues / PRs.
   - Use the canonical loaders. For JIRA report an unavailable acli read. The GitHub and Bugsnag paths retain their MCP fallback when their loader exits 2 or 3.

### Decide the target (5)

5. Detect the **target tracker** for the comment by following the table in `@skills/resolve-issue/references/source-detection.md` (branch name / PR description / linked issue trail):
   - **JIRA** — the branch or PR description matches a JIRA issue-key regex (e.g. `^[A-Z][A-Z0-9_]+-\d+$`), or the JIRA loader from step 4 returns a non-empty document. Use `templates/pr-summary-jira.md` as intermediate source for the ADF publisher.
   - **Bugsnag** — the caller named a Bugsnag error URL or `organization/project/error` triple, or the Bugsnag loader from step 4 returns a non-empty document. Use `templates/pr-summary-bugsnag.md` (plain text).
   - **GitHub** — otherwise, or when the user explicitly asks for a PR comment. Use `templates/pr-summary-github.md` (GitHub Markdown).
   - If several signals match (a cross-tracker PR), prefer the tracker named in the user's invocation. Absent that, prefer the tracker the assignment itself came from, so the reporter reads the answer where they asked the question.

### Write and publish (6–8)

6. **Write the body sections.** On GitHub and Bugsnag, write `What changed` — the four required fields in order (`Problem`, `Cause`, `Result`, `What I fixed`), then the two conditional ones (`Side benefit`, `Filed separately`) only when each has content. On JIRA follow `references/jira-shape.md` for the validated source and published layout. Derive facts from the commits, diff and tracker context.
7. **Write `How to test`** (GitHub and Bugsnag) — an ordered scenario per *How to test* above: concrete inputs, an explicit must-hold outcome per step, the gating toggle enabled in step 1 when the change is gated, and the regression flows named at the end. Use caller-supplied steps as passed when the caller provided them.
8. **Assemble and render.** On GitHub and Bugsnag, place the embedded blocks, when the caller passed any, directly above the closing links line, separated by a single blank line — each rendered exactly as received, with no re-formatting, no language conversion, and no re-ordering. On JIRA, each question closes its own criterion or finding. Translate all headings, keep the status icons on the first three and use the 4 500-character visible-text cap.

---

## Output format

- **GitHub PR comments** — `templates/pr-summary-github.md`, in GitHub Markdown.
- **JIRA issue comments** — `templates/pr-summary-jira.md`, converted to ADF by the JIRA helper. Never pass the intermediate Wiki Markup directly to `acli` or the JIRA MCP server.
- **Bugsnag error comments** — `templates/pr-summary-bugsnag.md`, in plain text.

GitHub and Bugsnag carry the same two sections and the same closing line, differing only in markup. JIRA carries its own sections, its own order, and its own length cap, per *The JIRA shape* above.

---

## Publishing

Read and apply `references/publishing.md` before publishing on any tracker.

## Principles

- Explain what broke, why it broke, and what the reader can now observe instead
- Focus on business impact, not technical detail — but keep enough "what" that a developer can locate the change without reading the diff
- Every sentence carries a fact; the report is as long as its facts and no longer
- Make the test scenario reproducible by a non-developer tester, with concrete inputs and explicit must-hold outcomes
- Match the formatting to the target tracker (Markdown for GitHub, ADF for JIRA, plain text for Bugsnag)

## Output Humanization
- Use [blader/humanizer](https://github.com/blader/humanizer) for all skill outputs to keep the text natural and human-friendly.
