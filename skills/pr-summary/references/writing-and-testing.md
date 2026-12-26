### What changed — four required fields, two conditional ones (GitHub and Bugsnag)

Required, always rendered, in this order. On JIRA this content joins the deployment impact in `What changed and what it affects` instead — see *The JIRA shape* above:

- **Problem** — what the reader's own world looked like when it was broken: who hit it, on what, what they saw instead. Name the scale when it is known (how many attempts, over how long, how many accounts).
- **Cause** — why it happened. One mechanism, stated so a non-developer follows it. This is where a missing or partially met acceptance criterion is named in prose, never as a verdict field.
- **Result** — what the cause actually cost: the number, the runtime, the silent failure it produced. When a failure was silent, say why it was silent.
- **What I fixed** — a bullet list, one bullet per change the reader can observe. Each bullet states the new behaviour and, where a number exists, the before-and-after.

Conditional — render only when it has content, never as an empty field:

- **Side benefit** — an improvement the fix produces that the assignment never asked for (load removed from a shared system, a class of failure that can no longer happen).
- **Filed separately** — a genuinely unrelated defect found during the work and filed on its own ticket. Name the ticket and state that it is linked.

### How to test — a scenario, not a checklist of tests

`How to test` is what a human does, in the application's own domain. It is never a list of automated tests and never a code-level instruction. It renders on GitHub and Bugsnag; JIRA renders its corresponding Test scenarios (*The JIRA shape* above).

- Every step names **concrete inputs**: the account, the URL, the entity name, the value typed in.
- Every step states an explicit **must-hold outcome** — what the tester must see for the step to pass.
- Order the steps by what matters. When one step is the important one, say so in that step.
- When the change is reachable only behind a locally preparable test parameter — a feature flag, an ENV switch, a query-string parameter, a request header, an A/B variant, or a beta toggle — the **first** step enables it, naming the exact toggle and the value required. A named-account restriction is not a preparable parameter: its interactive-testing result follows the account-restriction rule below. There is no separate metadata line for a preparable toggle on any target; the toggle lives inside the step that enables it.
- Cover the regression too: name the neighbouring flows the tester should exercise to confirm nothing else moved.
- The interactive-testing result is the only source of local testability. Render its supplied `yes`, `yes, when <locally preparable condition>`, or `no, because <concrete reason>` after every scenario title; never infer it from the diff or from the scenario text. The JIRA source uses the coloured marker from `references/jira-shape.md` item 7, while GitHub uses the textual marker in its template. The published JIRA scenario keeps a condition or limitation when one was recorded.
- When interactive testing detected a new account-name or account-ID allow-list, feature flag, or equivalent restriction for named test accounts, the first scenario sentence lists those accounts and says that other accounts are unchanged. Do not create a temporary account with an allow-listed name to make the scenario run. Every scenario remains pending and locally unavailable with the account-restriction reason from the handoff.
- **A review-only run replaces the section.** See *Review-only run* below.
- **Caller-supplied steps win.** When the caller passes pre-authored steps derived from designed test scenarios, use those steps as passed — never compressed, never rewritten. The caller's scenarios are the source of truth for this section.

### An unmet criterion addresses the author

When the assignment verdict names a criterion that is not met or partially met, the comment states why and mentions the author of the changes (`@rules/code-review/general.md` *The author of the changes is the account that pushed the pull request*).

- **State why.** Each unmet criterion names what the change does not do and what the review observed that shows it, in plain prose.
- **Mention the author once, after the unmet criteria, on GitHub and Bugsnag.** One sentence asks the author to confirm the claim and fix the gap, or to refute it in a reply. It follows the embedded blocks. A JIRA comment carries no such sentence (`references/jira-shape.md` item 2).
- **The mention syntax is the tracker's own.**
  1. GitHub: `@<login>` of the pull request's `author.login`.
  2. Bugsnag: the author's name as plain text, because the helper carries no mention.
- **Every criterion met: no mention.** The author stays internal information.
