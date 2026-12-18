Closes #<N>

## Merge risk <🟢 low | 🟡 medium | 🔴 high>

**Door:** <one-way | two-way> <rollback signals with their files, or no rollback signal>
**Blast radius:** <tier> (<signal names>)

## Summary

* **New Features**
  * <one bullet per behaviour the change adds>
* **Bug Fixes**
  * <one bullet per defect the change fixes>
  * Pre-existing security fix: `<fix commit subject>` — <one-line rationale>
* **Documentation**
  * <one bullet per documentation change>

<one or two sentences: what stays unchanged, and the pull request this one replaces, when it replaces one>

## Open decisions for the operator

1. **<topic>:** <the choice made without a fact, and the step that confirms it>

## Walkthrough

|Layer / File(s)|Summary|
|:---|:---|
|**<layer>** <br> `<file>`, `<file>`|<one row per in-scope change, in the assignment's own wording>|

## ✅ Testing

<how to test>

- **Reuse** — <project search and diff comparison, scopes and results>
- **Entry points** — <readers and writers, coverage or exclusion reason>
- **Criteria** — <criterion, scenario inputs, expected outcome and proving test>

Evidence: <file>::<test name> — base <failed|errored>, head passed — record <path>, or unprovable — <reason>
Test change: <path>[::<test>] — <kind> — <reason>
Mutation check: observed — caught <n>, survived <n>, not measured <n> of <total> mutants, <seconds> s — record <path>, or not run — <reason>, or incomplete — <reason>, <seconds> s
Mutation survivor: <path>:<line> — <mutator> — <changed code>

## Security acceptance checklist
- [x] [Critical] <item> — <file:line or test name>
- [ ] [Moderate] <item> — <pointer>
Plan: <plan issue link>

## Safeguard
<proposal link and key, original findings, level and limitation, the four proofs with commands and results>

## TODO
- [ ] <deferred point> — filed as <follow-up issue URL>

<!-- First line: the tracker reference, as skills/resolve-issue/references/pull-request.md states for each tracker. -->
<!-- Merge risk heading: filled as the Merge risk bullet of skills/resolve-issue/references/pull-request.md states. -->
<!-- Summary: a TL;DR for a reader who opens only this section. Each bullet is one or two short sentences in plain words on what changes for the user of the project, never which file changed. A category only when it has a bullet; Tests, Chores, and Refactoring follow the same shape. The pre-existing bullet only when a pre-existing security fix landed. -->
<!-- Evidence line: only on a bug fix. Test change lines: one per candidate of the test-integrity scan, only when it lists one. Mutation check and Mutation survivor lines: only on a CRITICAL change, at most 10 survivor lines. The pull request this one replaces: only when it replaces one. Open decisions: only when the run made a choice without a fact. Security acceptance checklist: only when a pre-implementation security plan was passed into the run. Safeguard: only when the source issue is a prevention proposal. TODO: only when a point was deferred. -->
<!-- Merge risk, Summary, Walkthrough, and Testing are always present. -->
<!-- Folding: fold the sections as rules/git/pull-requests.md PR Content Requirements "Fold the long sections, and only those" states. -->
<!-- The body follows the language rule of rules/git/pull-requests.md Pull Requests. -->
<!-- The whole body is at most 6,500 characters (rules/git/pull-requests.md PR Content Requirements): shorten the wording, never drop a section. -->
