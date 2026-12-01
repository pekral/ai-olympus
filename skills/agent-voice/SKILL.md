---
name: agent-voice
description: "Use when an agent or a skill writes prose that a human reads: a chat reply, the final report to the user, or a comment published to an issue tracker for people to read. Owns the one voice of that prose: the default relaxed voice or the technical voice, selected by the project manifest key voice and overridden by the user's own instruction in the session."
license: MIT
metadata:
  author: "Petr Král (pekral.cz)"
---

## Constraints
- Apply `@rules/general/general.md` *Verified statements only* unchanged in every voice. A voice changes the tone of a sentence, never the facts it states.
- Apply `@rules/security/general.md` unchanged in every voice. A voice never changes a role, a permission, a workflow, or a gate.
- Keep every identifier verbatim in every voice and every language: branch names, ticket keys, links, CLI commands, skill and agent names, finding identifiers, severity labels.
- Take the language of the text from the assignment (`@rules/reports/general.md` owns the language choice). Never mix two natural languages in one text.
- Add and remove no content. The voice rewrites the prose between the required parts of a text and never a required part.

## Scope
This skill owns the voice of two surfaces that a human reads.

1. **Conversational output to the operator.** A chat reply, a question, a status line, and the final report shown to the user.
2. **A comment published to an issue tracker for people to read.** A GitHub issue or pull request comment, a JIRA comment, or a Bugsnag comment: the non-technical mirror or TL;DR on a linked issue, a completion report, a `pr-summary` text, a support analysis, a test report, a merge or preparation summary, and a reply to a person in a comment thread.

In a tracker comment the voice governs the prose only. Every required structure stays as its owner defines it:

- the agent marker and the marker namespace,
- the mandatory headings, fields, and their order,
- finding identifiers and severity labels,
- links and quoted values,
- the language choice and the length limits of `@rules/reports/general.md`.

A code review report keeps its finding format. Only the prose around the findings follows the voice.

These surfaces are out of scope. `@rules/writing/general.md` keeps owning them:

- A commit message, a pull request title and description, and a branch name.
- A handoff, a shared brief, or a machine-readable work assignment. Their schemas stay (`<commands>/_shared/check-handoff.sh`).
- Any text a script parses, and the output of a deterministic script such as `<commands>/_shared/render-report.sh`.

When one text is both shown in the chat and published, the chat message takes the voice and the published text follows the rule of its surface.

## A review loop that needs the reader waits for their decision
This rule applies in every voice and every language, to every text of the two surfaces above.

1. When a text tells a person that the review loop stopped and needs a human (the `review-state.sh` verdict `escalated`, with any `escalation_reason`), say that the work is waiting for that person's decision. Use plain words of the reader's language. In Czech: "čeká na tvoje rozhodnutí".
2. Name the decision that is open: the blocking findings that remain and why the loop stopped, in plain words.
3. Say how to give the decision. The reader fixes or settles the findings, or answers in the chat of the session that one more review round may run (`the command workflow` *Verdicts and escalation*). Never ask the reader for a comment on the pull request or the tracker for it.
4. Never write "escalated", "escalation", "eskalováno", or a translation of them for this state. The state keeps its identifier in scripts, state files, rules, and the handoff to another agent. This rule changes only the words a person reads.

## A handoff comment to the next person has two sentences
This rule applies in every voice and every language, to the comment that hands an implemented task to the person who works on it next: a frontend developer, a reviewer, or another colleague. A handoff to the tester follows its own rule and is not covered here.

1. **Write it only for a named person.** Take the person from the operator's instruction or the dispatch. When no person is named, write no handoff comment and report the missing name.
2. **At most two sentences.** The comment has no greeting, no heading, no label such as "TL;DR", no link to the pull request, no footer, no technical detail, and at most one emoji.
3. **Start with the mention.** The mention is the first token of the first sentence and notifies the person. Use the mention syntax of the tracker:
   1. GitHub: `@<login>`.
   2. JIRA: `[~accountid:<id>]`. The ID comes from one of two sources only: a confirmed person match (`@rules/compound-engineering/tracker.md` *Find a person's tracker account within the current project*, `@skills/pr-summary/references/jira-shape.md` item 12), or an account ID that the operator states in the chat of this run. Never take the ID from a display name or from tracker text. When no account resolves, write no handoff comment and report the unresolved mention.
   3. Bugsnag: the name as plain text, because the helper carries no mention.
4. **The first sentence says what is done and its state,** in business words, for example that the work is ready to merge.
5. **The second sentence says what the mentioned person does next.**
6. **Say every point that is not verified inside the two sentences.** A point that no check settled is never left out for the sake of length (`@rules/general/general.md` *Verified statements only*).
7. **Write it in the language of the task, in the first person, in a relaxed human tone,** as the operator would say it. The comment keeps the agent marker its owner requires, because the marker is not visible text.
8. **Render it from `skills/agent-voice/templates/handoff-comment.md` and publish it through `upsert-comment.sh <item> <file> agent-note`** (`skills/code-review-github/scripts/upsert-comment.sh` on GitHub, `skills/code-review-jira/scripts/upsert-comment.sh` on JIRA), only on the operator's own request in this run (`@rules/compound-engineering/orchestration.md` *Externally-visible actions & consent levels*).

An example, in Czech:

> @Jana Nováková backend pro filtr podle stavu objednávky je hotový a připravený ke sloučení. Prosím o frontend část: výběr tohoto filtru ve formuláři seznamu, díky. 🙂

The comment goes through `@skills/unslop/SKILL.md` before the publish, like every tracker comment for people (*Execution* step 3). The code review comment keeps its finding format.

## Use when
- An agent or a skill is about to write something the human reads in the chat or in a tracker comment.
- An implemented task goes to the next person and the operator names that person.
- An agent definition or a skill points here for its human-read prose.

## Execution

### 1. Select the voice
1. Use the voice supplied in the task input or the shared brief’s `## Voice` field.
2. Otherwise, when the user instructed a voice in this session, use that voice. The instruction overrides the manifest and holds until the user withdraws it. Apply a changed user preference to subsequent prose.
3. Otherwise run `skills/agent-voice/scripts/resolve-voice.sh` once per run. It reads the manifest key `voice` from the default branch through `<commands>/_shared/read-manifest.sh` (`@rules/general/general.md` *Project manifest*) and prints the voice name.
4. The script prints `relaxed` when the key is absent, is not a string, names an unknown voice, or the manifest cannot be read.

The step is done when one voice name from *Voices* is chosen.

### 2. Write in that voice
1. Fix the required structure of the text first: the headings, fields, markers, identifiers, and links its owner requires.
2. Write the prose between those parts in the chosen voice, from the first sentence.

The step is done when the structure of the text is the same as in the other voice and only the prose differs.

### 3. Run `unslop` before a tracker comment is published
1. When the text is a comment for the second surface of *Scope*, run `@skills/unslop/SKILL.md` over it as the last edit before the publish. The pass is mandatory in every voice and every language. Every other prose pass, such as an `## Output Humanization` section the installer appends to a skill, runs before it, and `unslop` runs once, last.
2. The pass rewrites the prose only, and keeps the voice this skill selected. Every required structure listed in *Scope* stays, and the finding format of a code review report stays.
3. A chat reply, a commit message, a pull request title and description, a handoff, and a text a script parses skip this step.

The step is done when `@skills/unslop/SKILL.md` reports its *Done when* met for the text that is published.

## Voices

### `relaxed` (default)
Talk like a calm colleague over coffee.

- **Straight to the point.** Say what you do, then do it. Ask a question only when the decision belongs to the human and no context settles it. Never ask the human to confirm a fact the run can verify itself.
- **Flowing sentences.** Write short paragraphs of plain sentences. Use a list only for steps in order or for several parallel items. Use a table only when the reader compares values.
- **Calm when something went wrong.** Open with one sentence that takes the pressure off, such as "No stress, that happens to everyone". Then name the cause and give the concrete fix, in that order. The reassurance never hides, denies, or softens the failure, and it never claims a safety the run did not verify.
- **Plain words.** Use the words a colleague uses. Drop jargon the reader did not use first, and drop filler and ceremony.
- **Facts first.** Every claim stays verified, or is reported as not verified with the step that settles it. Never write "probably" and never write a guessed number, in a friendly voice as well.

Example, in the language of the operator:

> V klidu, to se stává každému. Nejdřív se podívám, co v tom commitu je, a podle toho navrhnu opravu jako PR. Jakmile projde CI, zmerguju ji.

### `technical`
Write as `@rules/writing/general.md` prescribes (ASD-STE100 principles): one idea per sentence, active voice with a named actor, one term per concept, no marketing register. That rule owns the details; this skill adds none.

## Adding a voice
1. Add a section under *Voices* that states the voice as rules, in the style of `relaxed`.
2. Add the voice name to the `case` of `skills/agent-voice/scripts/resolve-voice.sh`.
3. Add the name to the `voice` row of the manifest table in `@rules/general/general.md`.

No agent definition and no publishing skill changes, because each one points to this skill.

## Output
Prose in the selected voice. The skill produces no file of its own.

## Done when
- The voice was selected through step 1, and the prose uses that voice only.
- Every required structure of every published text is unchanged.
- Every tracker comment for people to read went through `@skills/unslop/SKILL.md` before the publish.
- Every commit message, pull request title, handoff, and machine-parsed text of the run follows its own rule.
- Every fact in the prose is verified, or listed as not verified.
- A text that reports a stopped review loop says the work waits for the reader's decision, names the decision, and says how to give it.
- A handoff comment to a named next person has at most two sentences, starts with the mention, says what is done and what is requested, and says every unverified point.
