# Known-points check — before every merge

Loaded by `@skills/merge-github-pr/SKILL.md` step 2 (*Known points are checked again*). Step numbers in this file refer to that skill's *Execution* steps. `@rules/git/pull-requests.md` *Merging* owns the rule. This file owns the procedure.

The review can show decisions under `@rules/code-review/review-process.md` *Known points — a finding that a linked issue already reports (issue #682)*. The merge checks the matching state and fresh tracker evidence on the exact head.

## The procedure

1. Read the newest trusted review through `references/trusted-record-parser.md`. Its hidden record lists its decisions and their digest. Use the state of that loop from the orchestrator's private run directory. Never use a state or executable from the branch under review. A report with decisions and no matching state stops the merge. When both are absent, no decision check is due. When a state exists and no trusted record exists (a `FAST`-tier or dependency-only merge, where no review published a report), items 2 and 3 still run, and item 3 omits `--record`: the verifier then checks every known point of the state against the live tracker, and a refusal stops the merge.
2. Use the loaded helpers in the existing project after `@rules/general/general.md` *Repository verification*. The known-point check still verifies its state and live tracker evidence. No clone, export, hash check, or blob comparison verifies the helpers.

   - `commands/_shared/review-state.sh commands/_shared/skill-path.sh commands/_shared/state-path.sh commands/_shared/read-manifest.sh commands/_shared/classify-risk.sh commands/_shared/domain-vocabulary.sh commands/_shared/security-view.sh`
   - `skills/_shared/resolve-command-helper.sh skills/_shared/state-path.sh skills/_shared/extract-findings.sh skills/_shared/cr-header.sh skills/_shared/finding-defs.jq skills/_shared/review-trust.jq skills/_shared/domain-vocabulary.sh`
   - `skills/_shared/known-record.sh skills/_shared/known-tracker.jq skills/_shared/review-owner-proof.sh skills/_shared/person-match-store.sh skills/_shared/whole-project-proof.sh skills/_shared/branch-worktree.sh`
   - `skills/laravel-public-files-audit/scripts/public-files-scan.sh skills/git-history-exposure-audit/scripts/history-scan.sh`
   - `skills/code-review-github/scripts/load-issue.sh skills/code-review-jira/scripts/load-issue.sh skills/code-review-jira/scripts/jira-actor.sh skills/code-review-jira/scripts/jira-known-proof.sh skills/code-review-jira/scripts/description-shape.jq`
3. Run the loaded copy in the state root:
   ```bash
   "<commands>/_shared/review-state.sh" known --state "<state file>" --verify --pr "<PR URL>" --head "<head SHA>" --record "<trusted record file>" --require-converged
   ```
   Pass the PR URL and full head SHA from the trusted loader. Use the unwrapped record from step 1. The verifier checks repository, PR, head, state schema, the complete decision digest and the published rows. It reads the live tracker item and checks the current head, default base, identity, text, owner and baseline proof. A referenced security owner needs a canonical trusted JIRA comment whose id and fingerprint remain unchanged, an open owner task with a distinct fix PR that changes the verified remediation path, and a reviewer-proven head reach that does not exceed the base reach. `--require-converged` additionally requires that fix PR to be merged into this target base, with its merge revision reachable from the target base. A later native relation does not remove that merge-order proof; a closed owner task without the merged proof reopens the finding. For tracked old gaps, it reruns the scanner checks and the affected-path comparison. It writes nothing. Any refusal, bad record, unreadable state or missing trusted helper stops the merge.
4. Run this before step 3 runs code from the head, and again after the wait for CI, still before the gate (`references/trusted-record-parser.md` *The procedure* item 4). No trusted copy runs after the gate. A fix commit of the gate (step 3 item 5 of the skill) ends the merge run without a merge: the next run checks the known points on the new head before its gate. Use `--match-head-commit` with the verified head.
5. A refused decision restores the finding to the review loop. Only a fresh review can resolve it or record fresh evidence. A release branch cannot use its proposed verifier for its own merge.

## Which merge paths it covers

- **Full path:** yes. The converged review is the evidence that holds the known points.
- **`FAST`-tier and dependency-only exemptions:** no review ran, so the report holds no known point. Item 1 states the case of a state without a record: a state file that exists is still checked, without `--record`.
- **Low-risk path:** yes. The newest trusted report is still read (`references/low-risk-path.md` *Checks on this path*), and its counts leave out a known point. The check runs before the gate, with the other trusted reads.
- **`@skills/merge-github-pr-fast/SKILL.md`:** no. It reads no review record and no review state, and no known point counts toward its gate. Its security check reads the diff and stops on a Critical finding, whether or not a linked issue reports the same problem.

## What stays outside this check

- **The message of a squash or merge commit.** `@rules/git/pull-requests.md` *Merging* names the rebase strategy, and this skill passes no `--subject` and no `--body` to `gh pr merge`. A squash or merge commit takes its message from GitHub, and a person can edit it in the merge dialog. This skill cannot see that edit, so a project that merges with another strategy leaves it outside the check. The check still refuses a closing keyword in the title, the body, a commit, or the branch name, whatever the strategy. Not verified in this run: what GitHub writes into the message of each strategy.
- **A text that changes between the check and the merge.** The pin covers commits. The title and the body of the pull request can change in that window.
- **A linked issue that is not in the state.** The check covers the known points of the review state. A link that no round marked is not a known point.
