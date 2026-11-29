[Deploy verdict in the assignment language. Whether the change can be deployed, with the reviewer's own short verdict. Name any blocking finding. Never say that nothing is merged or deployed.]

{expand:⚠️ Acceptance criteria}
[Paragraph: what the reviewer checked and ran on the reviewed revision, and the overall verdict.]
[Paragraph: whether the change meets every criterion, and each deviation a person approved, with who approved it and when.]
* [Only a criterion that is not met, partly met, or waits for an answer. What is missing and why. Its open question closes the bullet.]
{expand}

{expand:⚠️ Findings from the code review}
You can go through the whole change here: [code in the pull request|PR_URL/files]
[When the round found nothing new and earlier points still apply: I found no new problem, this point from the previous review still applies:]
* *(bug):* [Change type, then the point in two sentences: what is wrong, what the fix is and what it changes for the user.] [View in code →|CODE_LINK]
* *(refactor):* [~accountid:<id>] [Next point. A refactor or a tests finding mentions the author right after its type.] [View in code →|CODE_LINK]

h3. Already reported in a linked issue

* *(bug):* [Only when the review marked a finding as a known point. One bullet per point, opening with the change type of its finding like every bullet of Review findings (references/jira-shape.md, item 10), then what it is in plain language, what the linked issue covers, and a link to that issue. A known point of the type refactor or tests mentions the author right after its type, as any finding of those types does. Order the bullets by type. It is no point to resolve, so the group carries no count and no severity. A security known point is only the link and one neutral sentence that a linked issue already reports it. Its type is *(security):*. The group sits inside Review findings, after every new finding.]
h3. Tracked security gaps

* *(security):* *Moderate* — Already on the default branch. [Tracked fix|VERIFIED_FIX_URL]
{expand}

{expand:⚠️ Test scenarios}
[One paragraph for the tester and for the interactive testing agent: what every scenario needs, and that each scenario carries the result of its interactive test.]
# *⚠️ [Scenario title: what must hold.]*
  *Prerequisite:* [The account and data the scenario needs.]
  *Steps:* [What the tester does.]
  *Expected result:* [What must hold afterwards.]
  *Test result:* [Passed with its evidence, or why the interactive test did not run or failed.]
{expand}

{expand:What changed and what it affects}
* [Observable change and affected feature, in before to after form where useful.]
{expand}

{expand:Technical marker for AI agents}
{agent-marker}
{expand}

=== END OF COMMENT BODY — NOTHING BELOW THIS LINE IS EVER PUBLISHED ===

TEMPLATE GUIDANCE

Translate the section titles to the assignment language. In Czech use Akceptační kritéria, Nálezy z kontroly kódu, Testovací scénáře, Co se změnilo a co to ovlivní, Technická značka pro AI agenty. The comment carries no byline and no footer. It opens with the deploy verdict alone, and it ends with the technical marker block. A pull-request group is the one exception to the section order (references/several-pull-requests.md).

Acceptance criteria are always present. The body is prose: what the reviewer checked and ran, the overall verdict, and each deviation a person approved with who approved it and when. A criterion that is not met, partly met, or waits for an answer is a bullet, and its open question closes the bullet. Never list every criterion as a numbered item. The title shows ⚠️ when the block holds such a bullet and ✅ otherwise. If no criteria were given, one sentence says so.

Findings open with the whole-change line, then the typed bullets. When the round found nothing new and earlier points still apply, write the sentence that says so before those bullets. Never write a heading for the points of an earlier review. The two groups of Review findings below the new findings, the points a linked issue already reports and the tracked security gaps, keep their headings. A finding that carries a screenshot of the interactive test names its area and versions in parentheses right after its change type, for example `*(bug):* (Dodací list · HEAD) …` or, for a regression, `*(bug):* (Odeslání zásilky · BASE → HEAD) …` (references/jira-shape.md item 14); the area is free text of 1 to 60 characters without `·`, `(` and `)`.

Keep the actual finding and code-location link together, using the types, ordering and author mentions in references/jira-shape.md. For multiple pull requests follow references/several-pull-requests.md. Give each group a level-three plain-text heading (`h3.`) with its PR number, the user-visible change and the acceptance criteria it addresses. Keep the entire heading within 255 Unicode characters.

Use ⚠️ for a failed, blocking or pending item and explain which applies in words. Use ✅ for a verified result. An unreviewed change or an unexecuted test is pending. The Test scenarios title keeps its icon: ⚠️ when any scenario is ⚠️, ✅ otherwise. Omit the icon from the impact heading and from the marker heading.

Test scenarios open with one paragraph for the tester and for the interactive testing agent. A numbered list follows. Every item is five paragraphs: a bold title that starts with the status icon, then the labelled paragraphs Prerequisite, Steps, Expected result and Test result (in Czech Předpoklad, Kroky, Očekávaný výsledek, Výsledek testu). Write the title paragraph on the list line and each further paragraph on its own line indented by exactly two spaces, which the converter reads as another paragraph of the same item.

A scenario is ✅ only when it passed with evidence. A scenario that did not run or failed is ⚠️, and its test result says why. A model scenario must be labelled and never claims a live test. Keep technical instructions below the template boundary. The development panel shows associated pull requests when GitHub for Jira is configured and the real issue key is included in the pull request title.

A JIRA comment has no Clarifying questions section. Put each question with its criterion or finding.

Give the finding type, then one point that must be resolved before the merge, per bullet, as a TL;DR of its solution: what is wrong, what the fix is, and what the fix changes for the user or the business. Name the evidence in plain words, for example "an order created without a customer fails". Report a defect or open question, never an assumption, a hypothesis, or a point that needs no action. Every such point of the technical review belongs here. A security point that still needs verification and blocks the merge is the first bullet, named as a blocker without disclosing the technical suspicion.

Interactive testing that the project switched off is stated in one sentence (@skills/pr-summary/SKILL.md, What the comment carries). Interactive testing that did not run because no local or test environment was available is never mentioned as completed (@rules/code-review/general.md, What a code review checks, and nothing else). Describe the planned scenario and mark verification pending.

@skills/pr-summary/SKILL.md *Length follows the facts* names JIRA as the target with a 3 000-character visible-text limit. A link counts its label. Shorten the impact wording first, then write each Review findings bullet in two sentences. Retain every finding and every open criterion.

Before publishing, run php skills/pr-summary/scripts/check-jira-comment.php --criteria <present|none> --author <account-id|none> --repository <owner/name> --pull-request <number> --jira-issue <issue-url> --revision <commit> <source-file> on the rendered source, with the Reviewed revision from the technical report. Publish only an accepted source.
