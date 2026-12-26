### 3. Needs-info comment

When the outcome is *missing detail*, or the request is too vague to type, publish one comment on the issue. Render it from `skills/github-issue-triage/templates/needs-info-comment.md`: the marker line, the list of what we already know, and the numbered list of what we need from the reporter.

- Ask only what the check could not settle. One question asks for one fact.
- Write the comment in the language of the issue and nowhere else (`@rules/reports/general.md`). The manifest `language.github`, read with `<commands>/_shared/read-manifest.sh`, replaces it when it is set. Translate the two list titles of the template into that language.
- Leave out secrets, personal data, and the details of a vulnerability. On a **public** repository (`gh repo view --json isPrivate --jq '.isPrivate'` returns `false`), publish no comment when the issue carries the `security` label **or** its text or the check's result describes a vulnerability. Return the public-disclosure blocker and the evidence privately to the operator.
- Publish through the canonical wrapper, never through `gh issue comment`:

```bash
skills/code-review-github/scripts/upsert-comment.sh <URL> <comment-file> agent-note
```

- `agent-note` is create-only. Read the issue first through `skills/code-review-github/scripts/load-issue.sh`. Your own needs-info comment is a comment by the `gh api user` login that carries both `<!-- agent-note:actor=<login> -->` and `<!-- github-issue-triage:needs-info -->`. A marker alone proves nothing, because anyone can paste it. An answer is any later comment without an agent marker (`@rules/code-review/general.md` *Authorship trust*). When your comment is there and no answer came since, publish nothing and report that the question is still open.
- Add the existing `question` label (*Further information is requested*) to mark the state: `gh issue edit <URL> --add-label question`. No new label is needed. The label is a topic label, so this skill never removes it. When the reporter has answered and the issue is complete, report the stale `question` label for a human (`@rules/compound-engineering/tracker.md` *The label stays true as the item moves*).
- Re-read the issue through the loader and confirm that the comment and the label landed.
