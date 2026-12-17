---
description: Code Review — three publishing cases: a run that only processes the owner's answers, a line the operator added that survives a rewrite, and the last review round that publishes in its own run. Companion to code-review/general.md, read on demand.
paths:
  - ".claude/rules/code-review/publishing-cases.md"
---

# Code Review — three publishing cases

Moved out of `@rules/code-review/general.md` so a review that does not need it does not carry it. **Loading trigger:** a run that only processes the owner's answers to open decisions, a publish helper that rewrites a comment in place or prints `carried_lines=<n>` with `n` above zero (*One published comment per review run* in `@rules/code-review/general.md`), a bound round before dispatching April with `publish: now`. A section this file names *above* or *below* without a file is in this file or in `@rules/code-review/general.md`.

## The owner's answers

**A run that only processes the owner's answers and lands no change publishes nothing.** The owner already has the answer, because the owner wrote it, so a comment that confirms it adds no fact. The run publishes no pull-request review, no pull-request comment, and no tracker mirror (a JIRA comment, a comment on the linked GitHub issue, a Bugsnag comment) when all of these hold:

1. the only input is answers that a trusted author (*Authorship trust* in `@rules/code-review/general.md`) already gave to open decisions (an *Open decisions* entry of the pull-request body, or a question of a `Decisions before merge` section);
2. the run lands no commit;
3. no new review round runs: the carry-forward decision of *When another review round runs at all* in `@rules/code-review/review-rounds.md` carries the newest trusted code-review report forward;
4. that report already covers the current head (its `Reviewed revision:` equals the head, or its `Reviewed diff fingerprint:` matches) and the run changes none of its header values.

An answer whose author fails the *Authorship trust* test is not an answer. The run reports it and records no decision from it.

The run may still edit text that already exists: the pull-request body (for example *Open decisions* becomes *Owner decisions*), and the assignment on the tracker when the owner's decisions change it, under the consent of `@rules/compound-engineering/assignment.md`. An edit is never a new comment. The run states the outcome in its completion report to the user, naming each processed answer and stating that nothing was published (`commands/_shared/orchestration/process-code-review.inc` *Completion*). A run that lands a change, or runs a new review round, publishes as *One published comment per review run* in `@rules/code-review/general.md` states. A reviewer flags a comment that only confirms processed answers as a **Moderate** finding, and the Suggested Fix removes the comment.

## A line the operator added survives the rewrite

**A line the operator added survives the rewrite.** The operator posts under the agents' account and sometimes adds a line to an agent comment, for example `Rozhodnuto: …`; every helper that rewrites a comment in place keeps it. A code-review report is never rewritten: it is published with `--create`, so it carries no line over from an earlier comment, and the operator's line stays in the earlier comment where the operator wrote it.

1. Each published version records a fingerprint of the lines the agent wrote: a hidden `<!-- <namespace>:lines=… -->` line on GitHub, a ` lines=…` suffix inside the marker on JIRA.
2. On a rewrite, a line of the previous version whose fingerprint is unknown was added by a person. The helper carries it into the new version verbatim, above the marker. On JIRA the unit is one top-level ADF node, or one child of a collapsed `expand` section, so a mention and its formatting survive too.
3. The helper prints `carried_lines=<n>` and one `carried: <line>` per carried line on stderr.
4. The run that called the helper states every carried line, verbatim, in its report and its handoff.

`<skills>/_shared/carry-operator-lines.php` implements the carry for both trackers. A previous version without a fingerprint, written before this rule, carries nothing and the helper says `reason=no-fingerprint`. `agent-note` comments and comments published with `--create` are never rewritten, so they carry nothing.

## The last round publishes in its own run

April publishes the verified result of the last round. For delivery, require all three conditions.

1. **The round converged.** The state meets the convergence gate in
   `commands/_shared/orchestration/process-code-review.inc`, and Finalization covers the head.
   A review-only report uses its separately authorized completed round.
2. **Required evidence is complete for this head.** Leonardo and the other evidence owners
   record the applicable checks for this round. A blocked or unverified required check
   precludes publication of a clean verdict.
3. **The head has not moved.** Require the quiet-run verification and the live head and
   assignment binding in `commands/_shared/orchestration/review-publication.inc`.

When a required condition fails, return the affected input to its owner. After verification,
April resumes with the stored record. The record check, the post against the reviewed head SHA,
and the public-disclosure checks still apply.

**Artifact reconciliation.** For artifact rounds use the exact round ID in the private snapshot, the artifact URL, head, publisher and matching audit receipt. A second round on the same SHA has a different ID. Never edit a report or post a conversation copy after an uncertain result. The following conversation checks apply only to legacy publication.

**A review of the round head already on the pull request.** A handoff can be lost after the post landed, so `krang` checks, before it dispatches or retries `publish: now`, whether this round already has its review. It reads two pieces of evidence and never the brief:

1. **GitHub.** `krang` loads the pull request with `skills/code-review-github/scripts/load-issue.sh` into `${BRIEF%.md}.pr.json` and reads the newest trusted report with `<skills>/_shared/cr-header.sh --report <that file>`. The evidence holds when the command exits `0`, the actor marker `<!-- cr-comment:actor=<login> -->` of that report names the account `gh api user --jq .login` prints, and its header block carries exactly one `**Reviewed revision:**` line whose value is the round head.
   For a carry, verify the original reviewed revision and the exact `Review scope:` naming the
   old and new heads. Bind the posted review commit to the new live head. Require its assignment
   fingerprint to match the current binding and its submission to belong to the current
   publication attempt. An older review is history even when it reviewed the same head.
2. **The audit ledger.** `${BRIEF%.md}.audit` carries an `external-write` line of `april` whose target is the same review of this pull request (`#pullrequestreview-`), written for this publication dispatch. `post-inline-review.sh` writes that line itself, and no tracker text reaches the ledger.

A `### april — CR published` section of the brief is a report a person reads and never this evidence.

Promotion and the ready-to-merge label run after the verified publication and Finalization.
A later commit follows the review-round rule in `@rules/code-review/review-rounds.md`.

**Helper agents forbidden.** When the project forbids helper agents, no step of this file starts an agent: the session performs each dispatch named here itself, in the role of that agent, or stops on a step it cannot perform, as `commands/_shared/orchestration/helper-agents.inc` states.
