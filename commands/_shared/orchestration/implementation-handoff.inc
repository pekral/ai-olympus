# Initial implementation handoff

Step 5 of `commands/_shared/krang-workflow.inc` owns the dispatch. This contract applies to that initial implementation, including its inline execution when helper agents are forbidden. Review fixes, scoped validation, and standalone `resolve-issue` keep their existing handoffs.

## Before dispatch

Run these steps as Krang while holding the existing write lock or the batch unit's exclusive scope.

1. Take the canonical base repository `owner/repo` from the verified project. Set the journal to `${BRIEF%.md}.implementation-pr.json`. Use the same source slug and parent run directory across retries, including a parallel unit. Pass absolute paths. On hosts that require a private-write preflight, apply it before writing any file named here.
2. Run `<commands>/_shared/implementation-handoff.sh recover-pr "$JOURNAL" "$REPO"`. `fresh` uses the ordinary claim and dispatch. `recovered` supplies the exact PR URL and head SHA for a recovery-only dispatch. On recovery, verify the existing PR's link to the assignment through the canonical loader where a tracker source exists. Reuse its claim and skip the tracker claim writes. A nonzero exit blocks the step without another PR attempt.
3. For a new dispatch, first run the *Preventive memory read* for `donatello` (`commands/_shared/orchestration/preventive-memory-read.inc`, with the paths that `## Gathered context` records). Then run `implementation-handoff.sh new-dispatch "$BRIEF"`, which refuses to issue an ID until that search has a record, and record its ID in `${BRIEF%.md}.implementation-dispatch` before recording `dispatched` and calling Donatello. Pass the ID, the journal, the repo, the result path `${BRIEF%.md}.implementation-result.json`, and the manifest path `${BRIEF%.md}.implementation-validation.json` as top-level control fields. Pass the verified PR URL and head SHA on recovery. For a resumed open dispatch, use the saved ID to inspect the result first. If the result has not landed, use the existing liveness handling. Never redispatch an open step.

## Produce the result

On a fresh attempt, run the usual implementation. At the PR creation point call the installed helper, passing the absolute journal, the verified base and head repositories and the pushed branch, the base branch, the prepared title and the checked body file.

```bash
AUDIT_TRAIL_FILE="$AUDIT_FILE" AUDIT_TRAIL_ROLE=donatello \
  <commands>/_shared/implementation-handoff.sh open-pr "$JOURNAL" "$REPO" "$HEAD_REPO" "$BRANCH" "$BASE" "$TITLE" "$BODY_FILE"
```

The helper records the immutable repository and branch pair before its single audited create attempt. Use the JSON result's `pr` and `sha`. An interrupted or uncertain write leaves the journal in place. A later call reconciles it against GitHub and makes no second write. An unresolved journal blocks both creation and review.

On a recovery-only dispatch, read the verified existing PR and its diff at the supplied head. Reconstruct the validation manifest for that head and report the evidence and any incomplete verification. Do not edit the implementation, push, create a PR, or replay tracker writes. Use the private audit trail for this run's reads and any actual writes only. Verify its format without requiring this run to have recorded the earlier PR creation or branch push. GitHub readback of the journaled PR is the evidence for that earlier step.

Write the validation manifest to the path Krang supplied, with the current `head_sha`. Before reporting, write one JSON object atomically to the supplied result path using a temporary sibling and rename it. All results carry numeric `version: 1` and the `dispatch` ID from the caller.

- `status: "completed"` requires `pr` (the canonical URL), `sha` (the full head SHA), and `validation` (the supplied manifest path).
- `status: "blocked"` requires `reason` and advances no step.
- `status: "already_implemented"` requires `reason` with the verified evidence, follows the existing no-change procedure, and advances no step to review.

Validate the object with `<commands>/_shared/check-handoff.sh --role implementation --dispatch "$DISPATCH" --file "$RESULT"`. Keep the human handoff and the archive append. Neither is a substitute for the result file. If the harness prevents writing the result file, report the denial and leave the step unaccepted.

## Accept the result

Run the following before recording `delivered`, refreshing the snapshot, reclassifying the diff, or starting validation or review.

```bash
<commands>/_shared/implementation-handoff.sh accept "$RESULT" "$DISPATCH" "$JOURNAL" "$REPO" "$MANIFEST"
```

Use the command's JSON exclusively for the next transition. It checks the current dispatch ID, the exact open PR on the journaled repository and branches, the current GitHub head SHA, and the manifest's head. On `completed`, take the PR, head, and manifest path from that JSON and continue step 5. On `already_implemented`, follow the no-change finish. On `blocked`, record failed and follow the existing blocked branch, including sandbox remediation where applicable. A missing, rejected, or stale result does not advance the run. Keep the journal and reconcile the same step before any new attempt.

## Cleanup

Krang and Donatello may run this installed helper for the private paths and verified repository supplied by step 5. Krang alone removes the dispatch ID, result, and manifest under the existing brief ownership check. Retain the PR journal through a crash, startup sweep, or blocked stop. Remove it only after successful workflow completion under the same ownership check, or upon explicit operator resolution of an uncertain PR creation outcome.
