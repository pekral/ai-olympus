### The GitHub shape of `Review findings`

A review-only run on GitHub follows the same design as the JIRA shape (`references/jira-shape.md` items 1, 3, 10 to 12) and the visible GitHub pull-request review (`@skills/code-review-github/templates/review-body.md`), in the form a programmer reads (owner decision of 2026-12-04).

1. **The comment opens with one summary paragraph.** The first sentence says what is left before the merge: the points to fix and the questions to confirm, in words. Then one sentence for each already created task that covers a finding, with its link. Then who must act, and each `@login` mention stands at the start of its sentence. Then the proposed follow-up tasks, if any, and ` 👍`, and, when a walkthrough ran, one sentence on what was clicked through and what was not tried. The paragraph never says what the tracker state already shows: the status, the assignee, or that nothing is merged or deployed.
2. **Every finding opens with its icon, then the bold English type:** `🔴 **(bug):**` for Critical, `🟡 **(bug):**` for Moderate, `🟢 **(bug):**` for Low, and `ℹ️ **(question):**` for a point that needs a human decision. Markdown has no colour, so the icon is the only sign of the severity. The findings follow the order of `references/jira-shape.md` item 11, and the questions come last.
3. **A finding of the current pull request has two further lines:** `**How to fix:**` with the fastest fix in one or two sentences, then one decision line:
   - `**Fix in this PR:** @login please fix this in this PR, the fix is quick and no follow-up task is proposed.`
   - `**Follow-up task:** <reason>. I am not creating the task yet, I will create it when it is needed.` It mentions nobody. A quick bug fix always stays in the pull request, and a Critical or security finding never becomes a follow-up task.
   A short code example is added only when the fix cannot be stated without it.
4. **A bug that already exists on the default branch gets no fix advice.** Its one further line is `**Follow-up task:** the bug already exists on the default branch, I propose to handle it separately. I am not creating the task yet, I will create it when it is needed.`
5. **A point with a verified external fix uses a neutral row in Review findings.** The opening names any outstanding merge dependency without counting it as a fix (*Known points* below).
6. **The comment is written for programmers, in English.** A review-only GitHub comment is technical output, so the exception of `@rules/reports/general.md` *Tracker-Published Reports — Language* applies to the whole comment; the manifest `language.github` still fixes its language when it is set.

The main TL;DR sentence includes the verified count and keys from the caller’s `assignment_deferred` packet in its language. Omit every deferred point’s text from the rest of the report. An absent packet adds no clause.

### Known points

A known point is a finding that a linked issue already reports (`@rules/code-review/review-process.md` *Known points — a finding that a linked issue already reports (issue #682)*). This skill is the one owner of how the tracker comment shows it; the templates only point here.

- **The caller passes each known point** with its link and its one sentence on what the linked issue covers, from the `known_points` of the loop state. The review does not count it, so the comment never counts it either.
- **A security known point carries only its link.** Its bullet is the link of the issue and one neutral sentence that a linked issue already reports the point, with no description of the point, on every target (`@rules/code-review/review-process.md` *Known points*).
- **On JIRA and on GitHub, a known point without a verified fix PR is not listed.** It has no bullet, icon, colour, or type and is not counted: one sentence names what the already created task handles, with its link (owner rule 3 of 2026-12-04). On JIRA and in a review-only run on GitHub the sentence stands in the opening paragraph (`references/jira-shape.md` item 1); in any other GitHub run it is the first line of the comment, above `What changed`. `check-jira-comment.php` refuses the retired group `Already reported in a linked issue`.
- **On JIRA and GitHub, list each verified external fix after the ordinary findings.** Read `verified_known_fixes` from the exact-head private `review-state.sh known --verify` result. Use the neutral row in the target template. Show the task link and fix PR link, state the merge order for a pending fix, and ask the task owner to add the Jira issue link when it is missing. Include no severity, type, location, defect description or fix paragraphs. Pass each row to the Jira checker with `--known-fix <pending|merged>:<linked|missing>=<issue-url>|<fix-pr-url>`. Use audience-appropriate links and preserve the private evidence boundary.
- **On Bugsnag, new findings come first, then the known points.** The section `Already reported in a linked issue` follows `Review findings`, or `How to test`. Render the section only when there is a known point.
- **One bullet per point, in plain language:** what the point is, what the linked issue covers, and the link of the issue. The link is the one of exception 3 in `@rules/reports/general.md` *Three exceptions, and there is no fourth*. On Bugsnag the URL is plain text.
- **A known point mentions nobody.**
- **A known point is no point to resolve.** It carries no severity label and no count, and a verified external fix may still hold the merge until its fix reaches the base branch. A review with no new finding still renders the sentence that says there is no point to resolve, and then the known points.
- **Length on JIRA.** A known point is shortened to its link and one clause before any `Review findings` bullet is shortened.

### Tracked security gaps

The caller passes the verified `tracked-old` entries of the current reviewed head. Keep each original severity and approved fix URL. On GitHub render *Tracked security gaps* after known points. On JIRA render the group of the same name inside *Review findings*, after the other groups. Use the audience-appropriate link only. In Czech, title the group *Sledované bezpečnostní mezery* and write *Už je na výchozí větvi.* before the fix link. These are separate from open findings.

The top deploy paragraph takes the number of blockers from the reviewed verdict. When the only security findings are verified tracked gaps, the paragraph says that no security finding blocks the merge. Preserve other blockers and the actual merge and deployment status. Pass `--tracked-fix <Severity>=<verified URL>` to `check-jira-comment.php` for each displayed entry, derived from the verified review state.

### An issue with several pull requests

When the issue links more than one pull request, render the issue-level verdict once and group everything that retells one pull request under its own heading, per `references/several-pull-requests.md`. A run that reviewed one of them renders only that group; the groups of the others stay in the earlier comments. On JIRA, a stack of pull requests is the exception: one comment carries every part the run reviewed, per `references/several-pull-requests.md` *A stack on JIRA*.

### Closing line — the PR and the source issue

A GitHub or Bugsnag comment ends with one line linking the pull request and the source tracker item, separated by ` · ` — a `PR #123` link, then an `PROJ-6974` link, each written in the target's own link syntax (see the three templates). Render whichever of the two links exists; when neither exists, omit the line. It is a navigation aid, never prose, and it is never compressed or translated.
