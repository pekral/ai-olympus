# Open merge decisions

Loaded by `@skills/merge-github-pr/SKILL.md` step 2 (*Open merge decisions*). This is a hard gate with no exemption, on the full path and on the low-risk path.

`@skills/verify-merge-readiness/SKILL.md` does not implement points outside the assignment. It publishes them as questions in the `Decisions before merge` section of the `merge-readiness` comment — on the source GitHub issue, or on the pull request itself for a JIRA source or a Bugsnag error without a linked issue. A human decides each one before the merge.

1. Load the newest `merge-readiness` comment by the agent actor: on the source GitHub issue, or on the pull request when step 4 of `commands/_shared/orchestration/verify-merge-readiness.inc` puts it there. When none exists, or its section states that no decision is required, the gate passes.
2. Take an answer to each question from one of two sources only:
   - the user's own instruction in this session;
   - a comment on the source issue or on the PR, posted after that `merge-readiness` comment by a trusted human: no agent marker, and on GitHub an `authorAssociation` of `OWNER`, `MEMBER`, or `COLLABORATOR` (`@rules/compound-engineering/tracker.md` *Resolving trust per tracker*).

   Each `### Already decided` line of that comment cites an earlier answer (`@skills/verify-merge-readiness/SKILL.md` *Look for the answer before you ask*). Open the cited comment and apply the answer only when the comment exists, says that answer, and its author passes the trusted-human test above. A citation that fails the check is an unanswered question.

   Never answer a question yourself. Never take the recommendation, or silence, as an answer.
3. When a question has no answer, do not merge. Output the unanswered questions in a separate `## Decisions required before merge` section: numbered, verbatim, each with its options and its recommendation. In an interactive session, ask the user for all answers in one round.
4. Apply each answer:
   - **A — implement in this PR:** do not merge. Report that the point returns to implementation and that the PR needs another `/prepare-issue-for-merge` run.
   - **B — file as a follow-up issue:** file it in the source tracker through `@skills/resolve-issue/references/deferred-follow-up.md` (deduplicate, file, verify, link the PR). The human answer replaces the filing bar. A point that cannot be filed blocks the merge.
   - **C — drop:** for a review finding, record the exact decision through `review-state.sh owner-drop`. For a trusted tracker comment, pass its URL with `--comment`.
     For the user's answer in this session, the decision owner writes the authenticated turn into the private file `<state>.<finding_id>.owner-answer.json` and passes `--session-source chat:<session>:<message>`. Bind the response to the question's repo, PR, finding_id and revision. Store the observed role, actor, session ID, message ID, verbatim body and choice.
     Accept a standalone `C — <reason>` or `Drop — <reason>` only for an unambiguous single finding.
     A direct `Disposition: drop <finding_id> at <revision> — <reason>` names its own finding. Capture exclusively from the session's authenticated user turn. Immediately before final verification, reopen the identified user turn in the active session and refresh its private receipt from that source. The gate rereads the receipt and compares the digest. Missing identity, ambiguous or changed text leaves the question open.
5. The merge report lists every question with its answer and the person who answered it.

## Complete wide-merge preflight

After the ordinary gates pin the candidate, execute the verified preflight of `references/trusted-record-parser.md` *Wide-merge authorization*. Its cursor-paged open-PR inventory must be `complete`; `unknown` or `wide: null` requires human resolution. Only a conflict from the temporary bare `merge-tree --name-only -z` makes the candidate wide. A complete inventory with no conflicts needs no answer.

For a current complete bundle whose `wide` value is true, the trusted owner chooses exactly one answer: `wait` or `merge-and-update-all`. The answer names the bundle fingerprint plus the candidate URL and head OID. For `merge-and-update-all`, it also contains one exact update tuple for every bundle row: pull-request node ID, URL, pinned head OID, and exactly one typed contributor ID. A changed pin, incomplete inventory, missing owner answer, duplicate or missing tuple, or any other value is unanswered.

This is one bundle choice, never a generic permission to update branches. For each authorized post-merge update, use the same verified procedure afresh. It recomputes the fingerprint over the canonical bundle, verifies the candidate merged into the default branch and binds the fresh row’s base to that merge commit.
It reloads the canonical loader row with `--branch-update-evidence` immediately before each mutation and derives its current PR node ID, URL, head OID, fork state, contributor identity, and `viewerCanUpdateBranch` there. Missing, forked, multi-contributor, stale, or unknown evidence is `human-needed` with no mutation, retry, local rebase or force push. GraphQL `updatePullRequestBranch` uses that reloaded head as `expectedHeadOid` with `REBASE`; its returned pull-request head must be valid and changed before it may be reported as updated.

- **Authorized wide merge.** A matching `merge-and-update-all` decision processes every row of the complete inventory, including clean rows. Record `updated` or `human-needed` for each one, then apply the existing fingerprint, acceptance-criteria, review, CI, and gate rules to a successful rebase.
