[Deploy verdict in the assignment language, one paragraph (references/jira-shape.md item 1): first what is left before the merge, then one sentence for each already created task that covers a finding, with its link, then who must act, each mention at the start of its sentence, then the proposed follow-up tasks, then 👍, then what was clicked through and what was not tried. Never say that nothing is merged or deployed.]

{expand:⚠️ Acceptance criteria}
[Paragraph: what the reviewer checked and ran on the reviewed revision, and the overall verdict.]
[Paragraph: whether the change meets every criterion, and each deviation a person approved, with who approved it and when.]
* [Only a criterion that is not met, partly met, or waits for an answer. What is missing and why. Its open question closes the bullet.]
{expand}

{expand:⚠️ Findings from the code review}
You can go through the whole change here: [code of the change on GitHub|PR_URL/files]
[When the round found nothing new and earlier points still apply: I found no new problem, this point from the previous review still applies:]
* 🔴 {color:#ae2e24}*(bug):*{color} [Severity icon and coloured change type, then what is wrong and its evidence.] [View in code →|CODE_LINK]
  *How to fix:* [One or two sentences with the fastest fix.]
  *Fix in this ticket:* [~accountid:<author-id>] please fix this in this ticket, the fix is quick and no follow-up task is proposed.
* 🟡 {color:#946f00}*(refactor):*{color} [Next point, a longer fix or a nice-to-have point.] [View in code →|CODE_LINK]
  *How to fix:* [The fastest fix.]
  *Follow-up task:* [Why it can be a separate task.] I am not creating the task yet, I will create it when it is needed.
* ℹ️ *(question):* [~accountid:<product-owner-id>] [a lowercase question for the product owner, after every finding.]

h3. Tracked security gaps

* 🟡 {color:#946f00}*(security):*{color} Already on the default branch. [Tracked fix|VERIFIED_FIX_URL]
{expand}

{expand:⚠️ Test scenarios}
[One paragraph for the tester and for the interactive testing agent: what every scenario needs, and that each scenario carries the result of its interactive test.]
# {color:#946f00}*⚠️ [Scenario title: what must hold.]*{color} {color:#946f00}(lokálně: ne, protože [concrete reason]){color}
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

Translate the section titles and the labels to the assignment language. In Czech the labels are Jak opravit, Opravit v tomhle ticketu, Navazující úkol, Zobrazit v kódu → and kód změny na GitHubu. In Czech use Akceptační kritéria, Nálezy z kontroly kódu, Testovací scénáře, Co se změnilo a co to ovlivní, Technická značka pro AI agenty. The comment carries no byline and no footer. It opens with the deploy verdict alone, and it ends with the technical marker block. A pull-request group is the one exception to the section order (references/several-pull-requests.md).

Acceptance criteria are always present. The body is prose: what the reviewer checked and ran, the overall verdict, and each deviation a person approved with who approved it and when. A criterion that is not met, partly met, or waits for an answer is a bullet, and its open question closes the bullet. Never list every criterion as a numbered item. The title shows ⚠️ when the block holds such a bullet and ✅ otherwise. If no criteria were given, one sentence says so.

Findings open with the whole-change line, then the bullets ordered by severity, highest first, with the questions last. After the ordinary findings, put each verified external fix in the neutral row of references/jira-shape.md item 10. No empty paragraph stands between two findings or two scenarios, and the block has no closing summary. Never add a link or a button that creates a tracker issue.

When the round found nothing new and earlier points still apply, write the sentence that says so before those bullets. Never write a heading for the points of an earlier review. The group of Review findings below the new findings, the tracked security gaps, keeps its heading. An external fix needs no separate group. The opening describes an outstanding merge dependency without increasing the number of fixes in this task. A finding that carries a screenshot of the interactive test names its area and versions in parentheses right after its change type, for example `*(bug):* (Dodací list · HEAD) …` or, for a regression, `*(bug):* (Odeslání zásilky · BASE → HEAD) …` (references/jira-shape.md item 14); the area is free text of 1 to 60 characters without `·`, `(` and `)`.

Keep the actual finding and code-location link together, using the severity icons, colours, types, ordering, decisions and mentions in references/jira-shape.md items 10 to 12. A bug that already exists on the default branch carries only the follow-up paragraph: Follow-up task: the bug already exists on the default branch, I propose to handle it separately. I am not creating the task yet, I will create it when it is needed. For multiple pull requests follow references/several-pull-requests.md. Give each group a level-three plain-text heading (`h3.`) with its PR number, the user-visible change and the acceptance criteria it addresses. Keep the entire heading within 255 Unicode characters.

Use ⚠️ for a failed, blocking or pending item and explain which applies in words. A scenario title carries the colour of its icon: #216e4e for ✅ and #946f00 for ⚠️. Immediately after the bold title, render the non-bold local-testability marker in the same colour: `(lokálně: ano)`, `(lokálně: ano, když …)` with a locally preparable condition, or `(lokálně: ne, protože …)` with a concrete reason. Use ✅ for a verified result. An unreviewed change or an unexecuted test is pending. The Test scenarios title keeps its icon: ⚠️ when any scenario is ⚠️, ✅ otherwise. Omit the icon from the impact heading and from the marker heading.

Test scenarios open with one paragraph for the tester and for the interactive testing agent. A numbered list follows. Every item is five paragraphs: a bold title that starts with the status icon, its non-bold local-testability marker, then the labelled paragraphs Prerequisite, Steps, Expected result and Test result (in Czech Předpoklad, Kroky, Očekávaný výsledek, Výsledek testu). Write the title paragraph on the list line and each further paragraph on its own line indented by exactly two spaces, which the converter reads as another paragraph of the same item. The interactive-testing result supplies the marker; pr-summary never infers it.

A scenario is ✅ only when it passed with evidence. A scenario that did not run or failed is ⚠️, and its test result says why. When the result says the diff applies only to named test accounts, the introduction first lists those accounts and says that other accounts are unchanged; every scenario is then ⚠️ with `(lokálně: ne, protože změna platí jen pro vybrané testovací účty)`. A model scenario must be labelled and never claims a live test. Keep technical instructions below the template boundary. The development panel shows associated pull requests when GitHub for Jira is configured and the real issue key is included in the pull request title.

A JIRA comment has no Clarifying questions section. Follow *Tracker report publication* from the caller for review-only questions. In other modes, put each question with its criterion or finding.

Reporting another review round

Open with two to five short first-person sentences. Name the round and fixes, whether the code follows the decisions, how you verified it, and what remains unverified. If there are new questions, mention their addressees when pointing to the separate comment. End with “Nic není sloučené ani nasazené.” (English “Nothing is merged or deployed.”) when that state is verified. Place no new question in this report.

Follow *Tracker report publication* for the original questions to retain or carry forward. Directly below it, add an answer paragraph in the same list item. Attribute the verified reply by name and date, state the answer in one sentence, then state the current code and merge verdict. Apply this in both Acceptance criteria and Review findings. In Czech the line is:

  ✅ *Odpověď* ([jméno], [d. m.]): [ověřená odpověď]. Kód to splňuje. Sloučení to neblokuje. [Odpověď ve vlákně|JIRA_REPLY_URL]

In English use:

  ✅ *Answer* ([name], [date]): [verified answer]. The code matches. This does not block the merge. [Source reply|JIRA_REPLY_URL]

Replace the placeholders before publishing. Use the focused-comment URL of the verified reply on this issue. If the code differs or could not be verified, use “Kód to zatím nesplňuje.” or “Kód jsem v tomhle bodě neověřil.” (English “The code still differs.” or “I could not verify the code.”). State “Sloučení to blokuje.” (English “This blocks the merge.”) when a blocker remains. The current blocking verdict controls the section icon. Remove the resolved question from the count of open questions. Report a fixed finding in one sentence naming the previous behavior, the fix and its passing test. Put these sentences before any active findings.

Add a test scenario for each newly verified fix. For a calendar or clock boundary that cannot be replayed on the running instance, apply *Calendar or fixed-time scenario* in the review-only workflow, record the fixed inputs and passing CI evidence, and use ✅ only when the exact case is covered.

Give the finding type, then one point that must be resolved before the merge, per bullet, as a TL;DR of its solution: what is wrong, what the fix is, and what the fix changes for the user or the business. Name the evidence in plain words, for example "an order created without a customer fails". Report a defect or open question, never an assumption, a hypothesis, or a point that needs no action. Every such point of the technical review belongs here. A security point that still needs verification and blocks the merge is the first bullet, named as a blocker without disclosing the technical suspicion.

Interactive testing that the project switched off is stated in one sentence (@skills/pr-summary/SKILL.md, What the comment carries). A reconciled browser scenario with a concrete local limitation remains visible as `Not verified`; a `Blocked` scenario requires the bound round's same-head follow-up before publication. Prepare missing sign-in, test data, or local tables for the walkthrough rather than presenting them as exceptions (@rules/code-review/general.md, What a code review checks, and nothing else).

@skills/pr-summary/SKILL.md *Length follows the facts* names JIRA as the target with a 4 500-character visible-text limit for this comment. A link counts its label. Shorten the impact wording first, then write each Review findings bullet in two sentences. Retain every finding and every open criterion.

Before publishing, run php skills/pr-summary/scripts/check-jira-comment.php --criteria <present|none> --author <account-id|none> --product-owner <account-id|none> --repository <owner/name> --pull-request <number> --jira-issue <issue-url> --revision <commit> <source-file> on the rendered source, with the Reviewed revision from the technical report. For a selected-browser round, add `--scenario-report <accepted-report>` so the native five-paragraph `Test scenarios` source is bound to the accepted rows. For a grouped multi-PR source also add `--scenario-pull-request <current-pr>`. Pass each verified external fix with `--known-fix <pending|merged>:<linked|missing>=<issue-url>|<fix-pr-url>` as one argument. Publish only an accepted source.

Merge-preparation summary

Apply *Merge-preparation summary renders only populated sections* in references/jira-shape.md item 15. Use the same expand slots in the order shown above. Render the deploy verdict without a heading, stating the readiness verdict or exact blocker, the work done, and that nothing is merged or deployed. Keep the criteria slot, with one sentence if no criteria were given.

Render the findings slot only for an actionable finding, open question, or verified external fix that requires action. Render the scenarios slot only for recorded interactive-test results. Render the impact slot only for verified changes or review evidence. Omit an unused slot with both expand delimiters and all of its content. Keep the marker slot last.

Use the checker arguments above with `upsert-comment.sh --create --merge-readiness <check arguments> -- <KEY|URL> - merge-readiness`. The publisher binds the issue URL, validates the merge-readiness shape, and fills the marker and fingerprints before it creates the comment.
