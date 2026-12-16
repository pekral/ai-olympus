# Defect screenshots

Expanded procedure for `@skills/interactive-testing/SKILL.md` *Report* and the capture-evidence step of the interactive-testing agent. Put the approved marked screenshot of the whole visible page directly under each verified UI finding it proves, in both the GitHub review and the JIRA summary. A regression shows both approved states in BASE → HEAD order. Each image has its own caption. This file owns what may be captured, what may be published, and how. The publishers enforce the same conditions in code (`<skills>/_shared/screenshot-guard.sh`).

## Which finding gets a screenshot

- **Errors only.** A scenario that passed gets no screenshot and no line in a comment. A finding the walkthrough did not reproduce gets none either, and neither does a finding found by reading the code.
- **One screenshot per state.** A defect has one screenshot, taken on the step that fails, never on a page before or after it. A regression has two screenshots of the same step: the default branch (`BASE`) first, then the change (`HEAD`). The finding text says it is a regression against the default branch.
- **An API-only defect gets text only.** There is no screen to show.
- **A security finding never gets a screenshot.** Neither does a finding marked `do_not_file_publicly`, on GitHub and in JIRA alike. Such a screenshot can show another person's data or the path to an exploit, and a public image stays public.

## The publication gate — an allow-list, never a deny-list

A screenshot is published only when **all** of these hold. A condition that is unmet or cannot be verified leaves the finding text-only, and the handoff names the condition.

1. **The page is no error or debug view.** A framework error page (Ignition, Whoops, a Symfony or Django or Rails exception page) and a page with a debug toolbar (`phpdebugbar`, `sf-toolbar`, `sf-wdt`, a debug panel) are never captured and never published. Detect them before the capture: the title or the body holds `Whoops`, `Ignition`, `Stack trace`, `Request headers`, `Environment`, or one of the toolbar identifiers above. Such a page shows request headers, cookies, session data, SQL bindings, and environment values.
2. **The capture is the whole visible page.** Take the browser tool's screenshot of the tested viewport as it is, PNG or JPEG, and never crop it. Only the marking of *Marking the defect* below is added to it, so the reader sees the defect in the context of the page.
3. **The page shows no other person's personal data.** The local database is often a copy of production, so a name, an address, an order number, or any other value of a record this run did not create counts as personal data. Leave the finding text-only if any such value is readable anywhere on the page.
4. **Keep the captured pixels unchanged except the marking.** Leave the run’s own test values visible. Capture without masks, overlays, or redaction. Inspect the whole page for passwords, tokens, keys, cookies, headers and other authentication material, including text in embedded content. If any secret is visible or any region cannot be inspected, leave the finding text-only.
5. **You looked at the marked file.** Use the guard to re-encode the marked PNG before a visual read. Verify that the frame surrounds the defect, the arrow points at it, the label is readable, and all other readable content is allowed by the conditions above. A page change during capture, an uninspectable object or an unverified pixel region means text-only. This check comes after the four conditions above and replaces none of them.

## The manifest

For each screenshot the interactive-testing agent adds one row to its Evidence section, and the reviewer copies it into the screenshot manifest of the review (`screenshots`). The row carries `finding_id`, `finding_type` (`bug`, `tests`, `refactor`, `performance`, or `documentation`), `do_not_file_publicly`, `state` (`head` or `base`), `default_branch` (the resolved default branch for `base`, else `null`), `file`, `masking` (`none`), `crop` (`page` only), `own_data_only` (true: the page shows no other person's personal data), `not_error_page`, `masked_in_capture_session: false`,
and the two state sentences `observed` and `observed_review` (*The caption of a screenshot*).
The `file` is the marked PNG that `mark-defect.php` wrote, never the raw capture.
**The `file` value is the repo-root-relative path** `.claude/run/<source-slug>.artifacts/<name>.png` (`.codex/run/` on Codex), where `<name>` matches `^[a-z0-9-]{1,100}\.png$`. The manifest row and the capture of the evidence record carry the same value. A bare name such as `s2-x.png` is refused early by `<skills>/_shared/screenshot-guard.sh manifest` and `evidence`, with this shape in the reason: both publishers pass the value unchanged to `screenshot-guard.sh file` from the repository root. The guard refuses an entry that misses a field or a condition, and the publishers print the concrete reason for each finding that stays text only: the failed capture rule, the finding id that the review record does not hold, the step that is no Failed row, or the missing regression pair.

The interactive-testing agent writes the independent `<slug>.screenshot-evidence.json` beside `<slug>.screenshots.json` in the run directory after inspecting the re-encoded marked page.
For a JIRA assignment, copy the canonical ticket URL from the run owner’s dispatch into `jira_source`. The publisher checks its exact site and key together with the PR URL.
The document records `target` (the validated PR URL), `reviewed_head` and `captures`. Each capture records the same `finding_id`, `finding_type`, `do_not_file_publicly`, `file`, `state`, `observed` and `observed_review` as the manifest, its `revision`, `viewport` (desktop or mobile), and the `step`. **The `step` is the exact `scenario` text of the Failed row of the accepted scenario report**, the text the `## Interactive testing` table renders in its first column, and never a UI action such as `Open the notification panel`. The `viewport` is the viewport column of that row. The publishers compare the pair with the Failed and Not met rows of the table and refuse a capture of any other step, naming it.
Set `kind: ui`, `verdict: failed` for HEAD or `passed` for BASE, `own_pixels: true`, `visually_verified: true`, `secret_free: true`, and `sha256` to the digest of the canonical image actually inspected. Set `regression` to true for both captures of a known regression, including a HEAD whose BASE evidence is unavailable. Set it to false for an isolated failing HEAD capture. A known regression without both approved images stays text-only.

After inspecting the captures and writing the record, the interactive-testing agent reports its SHA-256 on its own handoff line, `screenshot evidence sha256: <64 lowercase hex digits>`. The controller passes that single line from the accepted QA handoff as its own trusted publication dispatch line. The GitHub review passes it as `--qa-sha256` with the manifest and slug. The JIRA controller records it in `qa_sha256` in the bound publication context.
Only one valid digest in the controller's own dispatch authorizes media. A digest computed by the publisher from a file, taken from a tracker, or quoted in a brief has no authority. The shared reader checks the digest on the same bytes it returns for parsing.

## The finding id of a capture

Every row that names a finding carries the same `r-` id: the findings file, the executed reproducer run, the review record, the manifest row and the capture of the evidence record. It is the id that `<skills>/_shared/extract-findings.sh --round` prints for the consolidated finding, built from the cause and the file of the finding. It is known only after the reviewer consolidated the round, so the tester cannot know it while it walks the scenarios. A capture made up by the tester (`f-…`) never matches the published record, and no publisher can pair it.

1. The tester keys each capture by the Failed scenario row it proves (`step` and `viewport`), and keeps the file in the run artifacts.
2. After the consolidation the reviewer returns one line for each finding that a Failed scenario produced: `<r- id> | <scenario text> | <viewport>`.
3. The orchestrator gives these lines to the tester in one binding dispatch that runs no browser. The tester writes the `r-` id into the manifest rows and the evidence record, computes the digest of the final record, and reports `screenshot evidence sha256: <digest>`.
4. Both publishers refuse an id that the record does not hold, name it, and list the ids of the record. A refusal names an `f-` id as one that the tester made up.

## Marking the defect

Mark every published screenshot with one command, and draw nothing else on it:

```bash
php <skills>/_shared/mark-defect.php <raw capture .png|.jpg> .claude/run/<source-slug>.artifacts/<name>.png <x>,<y>,<width>,<height> "<label>"
```

- **The box** is the failing element in the pixels of the raw capture: the empty row, the wrong value, the broken control. Read it from the page (the element's bounding rectangle scaled to the screenshot) and check it on the screenshot.
- **The command draws three things:** a red frame around the box, a red arrow from the label to the frame, and the label in white text on a red field. It reads PNG and JPEG, writes PNG, and scales a capture above 4,194,304 pixels down to fit the publication limits. The label may use Czech diacritics.
- **The label** names the defect in at most two short sentences, in the language of the assignment, for example `Chyba: upozornění o neplatném publiku je prázdné. Chybí nadpis i text, vidět je jen ikona a datum.` Apply the same privacy check to the label as to the page.
- **Look at the marked PNG** before you add it to the manifest. When the label covers the defect or the arrow points elsewhere, run the command again with a corrected box.
- **The marked PNG is the published file.** The manifest row and the evidence capture name it, its digest is the `sha256` of the capture, and the capture carries no `preview`. Keep the raw capture in the private run artifacts.

## The caption of a screenshot

Every screenshot has a bold caption directly above the image. The same text is the alternative text of the image. The caption names the version and, after an en dash, the state the reader sees in one short sentence.

| Screenshot | Czech comment | English comment |
|---|---|---|
| The default branch of a regression (first) | `Před změnou (BASE) – <state>.` | `Before the change (BASE) – <state>.` |
| The change of a regression (second) | `Po změně (HEAD) – <state>.` | `After the change (HEAD) – <state>.` |
| A defect of the change alone | `HEAD – <state>.` | `HEAD – <state>.` |

- **The interactive-testing agent writes the sentence after inspecting the image.** It says what the screen shows, for example `Odeslání selhalo a zásilka zůstala ve stavu Připraveno.` It never copies a value from the screen. `observed` is in the language of the tracker comment (the JIRA or assignment language). `observed_review` is in the language of the GitHub review. The two are equal when the languages are equal.
- **The guard accepts one plain line.** Each sentence has 1 to 160 characters of letters, digits, spaces and `.,;:'"%-`, no run of 6 or more digits, no dot inside the sentence (so no URL or host name) and no en dash, and it ends with a full stop. A capture that fails this rule stays text-only, and the publisher prints the reason.
- **The publisher builds the caption.** It joins the version prefix of the guard, ` – ` and the sentence, in its own language. The BASE image always comes first.

## The finding text names its area and versions

A finding that carries a screenshot names, right after its change type, the part of the application and the versions that the screenshots show, in parentheses: `(Odeslání zásilky · BASE → HEAD)` for a regression and `(Dodací list · HEAD)` for a defect of the change alone. In a GitHub finding, which shows no change type, the parenthesis opens the problem text. The reviewer writes it, in the language of the comment.

- **The area is free text.** It has 1 to 60 characters, no `·`, no `(` and no `)`, and it does not start or end with a space.
- **The versions match the captures.** `· HEAD` goes with one head capture, `· BASE → HEAD` with a complete regression pair. The finding names the parenthesis once.
- **A missing or mismatched parenthesis leaves the finding text-only.** The publisher prints the reason and attaches no image.

## The baseline of a regression

- **The same test worktree.** Walk the same step on the default branch with the test worktree of `@skills/interactive-testing/SKILL.md` *Local readiness* item 1, moved to `origin/<default>` with `<skills>/_shared/branch-worktree.sh open`. No further worktree exists, so the run cleanup of the orchestrating command removes this one as before.
- **Before the migrations of the head.** Take the base screenshot before the pending migrations of the head run against the local database. When that database already holds a migration the base commit does not have, the base walk shows a state that never existed. Then either create a database for the base walk with the project's documented setup and drop it when the walk ends, or leave the baseline out and say so. A rollback and `migrate:fresh` stay forbidden.
- **The default branch name.** `default_branch` of a `base` row takes the name of the resolved default branch, and it matches `^[A-Za-z0-9._/-]{1,100}$`.

## Evidence URL

Name the user action and viewport in the handoff. Do not include the source URL, its host, path, query or fragment.

## Where the image goes, and when

- **Upload happens only inside the publishing step.** The publisher uploads after its record check, its withheld-finding check, and its head check have passed, and never before. A quiet review round uploads nothing. If the reviewed head moves during publication, the publisher stops and reports already confirmed assets.
- **GitHub.** `skills/code-review-github/scripts/upload-review-asset.sh` writes the file to the branch `cr-assets` of the base repository of the pull request through the GitHub Contents API, outside the diff of every pull request. It runs no `git push`, no hook, and no force. The review links the commit-pinned URL under its finding. Only `post-inline-review.sh` renders it, and every other image form in a finding stays inert.
- **JIRA.** Pass the same manifest to the attributed JIRA summary with `--summary --create --screenshots <manifest> --slug <source-slug>` and the publication context from `@skills/pr-summary/references/jira-shape.md`. The helper binds the original Jira issue and account, the current reviewed PR and finding, the immutable GitHub asset and the reviewed marked page. A single public API session uploads the images and publishes the comment on the bound issue.
  For a snapshot-bound edit of a text-only comment, use `--operator-edit --comment-id <id>` in place of `--create` and keep the same bound review and QA evidence. The editor refuses to replace a stored comment that already contains media.
  It checks the attachment bytes and reads the media UUID from the expected redirect without following it. Missing evidence leaves a finding in text when the review remains current and no write is pending. A changed review or uncertain write stops publication. The final API readback verifies the full ADF, including media under the matching finding.
- **A refused write is never a failed review.** A missing right, a protected branch, or a conflict leaves the finding text-only, and the handoff names the reason.
- **Size.** A PNG is at most 2 MiB, a finding has at most two, and a review has at most 20. Every full clone of the repository downloads `cr-assets`, so the screenshots add to its size.
