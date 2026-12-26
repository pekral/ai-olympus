## Final report

**A missing post-convergence report is stated, never left silent.** Report the publication status in the handoff. When the run ends without that reporting step and the source is a tracker, the handoff carries the literal token `report: not-published (no-orchestrator)` — a machine token, identical in every handoff language — so a reader sees the gap instead of assuming it was covered.

Reporting is split by audience and destination:

### Technical report → codebase tracker (GitHub PR)

Post the technical report as a comment on the GitHub PR, rendered from `skills/resolve-issue/templates/technical-report-comment.md`. It must contain:

- **Self-check summary** — the result of each item of the *Pre-PR self-check* above. Report what this pass actually did — never a code-review or security-review verdict it did not produce (`@rules/code-review/review-process.md` *Output Rules — Truthful reporting*).

### Non-technical report → original task tracker

In merge preparation defer the source report to the caller's final `/report-code-review` and
continue to *Per-tracker follow-up*. On other runs post the non-technical report, in the voice of
`@skills/agent-voice/SKILL.md`, on the tracker where the assignment was created:

- **GitHub** (task filed as a GitHub issue): post as a comment on the original issue
- **JIRA** (task filed in JIRA): publish through the canonical JIRA helper with `--create`, which converts the template source to ADF and applies it through `--body-adf` per `@rules/jira/general.md`; use the JIRA shape per `references/tracker-follow-up.md`
- **Bugsnag** (task originated from a Bugsnag error): post the non-technical report as a comment directly on the Bugsnag error via `skills/code-review-bugsnag/scripts/upsert-comment.sh <URL|TRIPLE> -` (requires `BUGSNAG_TOKEN`). Report a publication failure when the script cannot post. Also mirror it as a comment on the linked GitHub issue from `linkedIssues[]` when one exists.

Render the non-technical report from the template of the target tracker: `skills/pr-summary/templates/pr-summary-github.md`, `skills/pr-summary/templates/pr-summary-jira.md`, or `skills/pr-summary/templates/pr-summary-bugsnag.md`. It must be understandable by non-technical testers and product managers. A pre-existing security fix from *Pre-existing issue handling* is one plain-language item of *What changed*, and on GitHub and Bugsnag a one-line re-verify hint in *How to test*.

### Per-tracker follow-up

Once the PR is open, signal the review-waiting phase on the source tracker (phase 2 of `@rules/compound-engineering/tracker.md` *Tracker status tracks the phase of work*): GitHub applies the `ready for review` label unconditionally, creating it when the repository lacks it; JIRA runs `skills/code-review-jira/scripts/transition-to-code-review.sh <KEY|URL>`; Bugsnag has no phase status to set and relies on the comment above as the substitute signal, which is that rule's named exception.
The run also writes the PR link-back on the source tracker (`@rules/compound-engineering/tracker.md` *Every pull request links back to its tracker issue*): on GitHub the `Closes #<N>` already in the PR body is that link, JIRA uses the source key in the PR title and the native Development panel, and Bugsnag uses its mirrored GitHub issue or an error comment. Every one of these writes is verified by re-reading the item through its deterministic loader.
The full per-tracker procedure — the create-apply-verify steps, the PR link-back, and the claim label that stays in place — lives in `references/tracker-follow-up.md`.
