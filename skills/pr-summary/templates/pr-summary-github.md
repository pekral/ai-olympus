## What changed

**Problem:** [Who hit it, on what, and what they saw instead. Name the scale when it is known — how many attempts, over how long, how many accounts. Terse, but every number stays.]

**Cause:** [One mechanism, stated so a non-developer follows it. A missing or partially met acceptance criterion is named here in prose — never as a verdict field.]

**Result:** [What the cause actually cost: the number, the runtime, the failure it produced. When the failure was silent, say why it was silent.]

**What I fixed:**

- [One change the reader can observe. State the new behaviour and, where a number exists, the before-and-after.]
- [Next observable change.]

**Side benefit:** [Optional — an improvement the fix produces that the assignment never asked for. Omit this field entirely when there is none.]

**Filed separately:** [Optional — a genuinely unrelated defect found during the work and filed on its own ticket. Name the ticket and state that it is linked. Omit this field entirely when there is none.]

## How to test

1. **[Scenario title]** *(local testability: yes | yes, when … | no, because …)* — [The scenario's starting point, with concrete inputs — account, URL, entity name, value typed in. When the change is reachable only behind a test parameter, this step enables it, naming the exact toggle and value. Then the must-hold outcome: what the tester must see for the step to pass.]
2. [Next scenario step — concrete input, then its must-hold outcome. Say so in the step when this is the important one.]
3. [Regression: the neighbouring flows the tester exercises to confirm nothing else moved, and the outcome that must stay unchanged. When the change applies only to named test accounts, the opening sentence lists them, says other accounts are unchanged, and every scenario says `local testability: no, because the change applies only to selected test accounts`.]

## Tracked security gaps

- [Only when a gap was verified on the default branch and left unchanged. Give its original severity and one sentence stating that it already exists on the default branch and where the fix is tracked, with the approved fix link.]

{embedded_blocks}

[PR #123](PR_URL) · [ISSUE-KEY](ISSUE_URL)

<!-- ─────────────────────────────────────────────────────────────────────────────
     TEMPLATE GUIDANCE — never part of the published comment.

     For a repeated review, apply *Tracker report publication* from the caller. Use `templates/review-questions-comment.md` for the separate questions comment.

     Everything above this marker is the comment body. Everything below it is an
     HTML comment: GitHub renders nothing for it, so it cannot reach a reader even
     if the whole file is copied into a comment by mistake. Keep it that way — a
     blockquote (`>`) would render as a visible, official-looking quotation, which
     is exactly how meta-instructions leak unnoticed.

     Headings and field labels
       Translate them into the assignment language per `@rules/reports/general.md`
       — a Czech assignment renders `## Co se změnilo`, `**Problém:**`,
       `**Příčina:**`, `**Výsledek:**`, `**Co jsem opravil:**`,
       `**Vedlejší přínos:**`, `**Na jiný ticket:**`, `## Jak otestovat`. Never mix
       an English heading with assignment-language prose.

     Czech combined review and merge preparation
       Start with the readiness verdict and follow it with `## Co se změnilo`.
       Keep `**Příčina:**` as a separate field with one evidenced cause. When the
       cause could not be verified, state that in the field. Omit `## Přehled`.
       Put the technical evidence the caller requires under `## Důkazy ke sloučení`
       before the closing links. Use the Czech merge-decision template for the
       questions and include `### Už rozhodnuto` only when the brief has an answered
       decision with its author and link.

     Length
       There is no word budget. The report is as long as the facts it carries and
       no longer — see `@skills/pr-summary/SKILL.md` *Length follows the facts*.

     {embedded_blocks}
       Render this slot only when the calling CR wrapper passes one or more markdown
       blocks (typically the `## Assignment Compliance` block returned by
       `@skills/assignment-compliance-check/SKILL.md`). Each block is appended
       verbatim, in the order received (only the part of a block above its
       `=== END OF COMMENT BODY` line), separated by a single blank line. When no
       blocks are passed, omit this slot entirely — including the surrounding blank
       lines — so the comment runs straight from `How to test` to the closing links
       line; that is the shape of a non-CR invocation, never of a clean CR result.
       This slot is the only route the assignment verdict takes into this comment,
       and a CR run with a linked tracker always passes it — met, not met, or no
       criteria stated (`@rules/code-review/general.md` *Two-Part CR Output* →
       *The tracker comment carries the same verdict — in all three cases*). The
       template itself still renders no verdict, no banner, and no
       "satisfies the assignment" line of its own; it appends the passed block
       verbatim.

     Review findings (review-only run, in place of `How to test`)
       The comment opens with one summary paragraph: what is left before the
       merge, one sentence with the link of each already created task that
       covers a finding, who must act (each @login at the start of its
       sentence), the proposed follow-up tasks, then 👍. Each finding is:

         🔴 **(bug):** <what is wrong, with its evidence>
         **How to fix:** <the fastest fix, one or two sentences>
         **Fix in this PR:** @login please fix this in this PR, the fix is quick and no follow-up task is proposed.

       or ends with `**Follow-up task:** <reason>. I am not creating the task
       yet, I will create it when it is needed.` Icons: 🔴 Critical, 🟡
       Moderate, 🟢 Low, ℹ️ question (last, no fix lines). A bug already on
       the default branch has only the follow-up line. The comment is English
       and written for programmers. The findings new in this review come
       first. `### Already reported in an earlier review` renders only when
       that group has a finding. The groups, the answer TL;DR, and
       the rule that each finding is a TL;DR of its solution backed by evidence
       are owned by `@skills/pr-summary/SKILL.md` *Review-only run* and *The GitHub
       shape of `Review findings`*.
       The section lists only the points that must be resolved before the
       merge: a defect or an open question. It lists every such point,
       and never an assumption, a hypothesis, or a point with no evidence.

     Known points (a finding that an already created task covers)
       Never a section and never counted. One sentence names the already
       created task with its link: in the opening paragraph of a review-only
       run, otherwise as the first line of the comment, above `What changed`.
       A security known point is only the link and one neutral sentence that a linked issue already reports it. When a distinct fix PR was verified, place `- Tracked in another task. [KEY-1](<issue URL>) [PR #42](<fix PR URL>)` in Review findings instead of the opening. Append the merge-order sentence for a pending fix and the task-owner linking instruction if the Jira link is missing. The row carries no severity, type prefix, code location, defect description or fix paragraphs. Omit the row from the fix count.
       The rule is owned by `@skills/pr-summary/SKILL.md` *Known points*.

     Closing links line
       One line, the pull request and the source tracker item, separated by ` · `.
       Render whichever of the two links exists; omit the line when neither does.

     The canonical statement of every rule above lives in
     `@skills/pr-summary/SKILL.md`. This block restates the slot mechanics for
     whoever is filling the template in; the skill is the source of truth if the
     two ever disagree.
     ───────────────────────────────────────────────────────────────────────────── -->
