---
description: "Code Review — published product documentation as a requirement the assignment need not restate: when to consult it, how to cite it, and how a mismatch is reported. Companion to code-review/general.md, read on demand."
paths:
  - ".claude/rules/code-review/product-documentation.md"
---

# Code Review — published product documentation

Moved out of `@rules/code-review/general.md` so a review that does not need it does not carry it. **Loading trigger:** the project names a product documentation source, in the `product-docs` key of its manifest or in its `CLAUDE.md`. A section this file names *above* or *below* without a file is in this file or in `@rules/code-review/general.md`.

## Published product documentation is a requirement the assignment need not restate

When a project publishes documentation describing what its product **promises** a user — a help centre, a public API reference, a vendor's own docs for an integration the project embeds — that promise is a requirement for every change touching the behaviour it describes, **even when the assignment never mentions it**.

- **The trigger is the subject of the change, never the path of a file.** Consult the documentation whenever the work touches user-configured behaviour, a billing or quota rule, an import or export format, an integration or webhook a user connects, or any string a user reads. It applies to every phase — the analysis mapping a report to a cause, the implementation choosing between two readings, and the review judging whether the result is right.
- **Which source is authoritative is the project's own declaration.** The project names it in the `product-docs` key of its manifest (`@rules/general/general.md` *Project manifest*), read from the default branch through `~/.local/bin/ai-agent-policy manifest`, or in its `CLAUDE.md`; when both name one, the manifest wins. The project's `CLAUDE.md` may add how to search that source — a search URL, a sitemap, the language of the articles — and the gate of *Project `CLAUDE.md` as an additional review input* in `@rules/code-review/general.md` applies those specifics. A run never adopts a documentation source the project has not named, and never treats a search result as one.
- **Cite the article or report the claim as not verified.** A claim about intended behaviour carries the article's URL. Without it, it is a claim from memory: report it as not verified under *Safety* in `@rules/code-review/general.md`, never as a fact and never as an assumption.
- **Carry the exact verified link with the finding.** Every finding that cites documentation includes the article or section URL in its evidence. Pass the same URL with the finding to `@skills/pr-summary/SKILL.md` *Review-only run* so it survives reposting and shortening. Where no source was resolved, retain the request for a link and record the coverage gap.
- **Compare the acceptance criteria with the documentation, not only the change.** An assignment can itself ask for a behaviour the documentation describes differently. Before judging the diff, compare every criterion that describes user-facing behaviour with the documentation and give it one status: `consistent` with the article URL, `contradicts` with the article URL and the sentence, or `not documented` with what was searched.
- **"Undocumented" is a conclusion to be earned.** Reach it only after searching the source and say what was searched. Undocumented behaviour is a legitimate state and never a finding on its own.

**A mismatch is reported, never dropped, and it reaches both surfaces.** Four shapes count, and each is one finding: the change contradicts a documented behaviour; the change alters a documented behaviour and the assignment says nothing about the documentation; the change relies on a behaviour the documentation describes differently; or an acceptance criterion itself asks for a behaviour the documentation describes differently. The fourth shape names the criterion and where it comes from, and it never leaves the criterion unmet: the owner decides which side changes. Which of the three it is decides **which side changes** — the code or the article — never whether it is reported.

- **On the pull-request comment** — a **Moderate** finding carrying the article URL, the sentence stating the documented behaviour, and the `file:line` that contradicts it. The **Suggested Fix** names the side that changes: the code that needs the correction, or the article and the sentence that needs rewriting. Naming the discrepancy in prose does not satisfy the requirement.
- **In the non-technical tracker comment** — as a *Clarifying questions* entry, in one plain-language sentence carrying the article URL, with no `file:line`, no snippet, and no severity label. On JIRA the entry closes the bullet it concerns: the acceptance criterion in the fourth shape, otherwise the retold finding (`@skills/pr-summary/SKILL.md` *The JIRA shape*). The change ships either way; the answer decides whether the shipped behaviour is the intended one.

Routing it to the tracker is not optional. **Never silence one because the code looks deliberate** — a change that intentionally supersedes the documentation is the second shape above, and the article still has to follow.
