# The trusted record parser — the default-branch copy

Loaded by `@skills/merge-github-pr/SKILL.md` steps 1 to 3 and by `@skills/merge-github-pr-fast/SKILL.md` steps 1 to 3. Step numbers in this file refer to the *Execution* steps of `@skills/merge-github-pr/SKILL.md`.

Every step that reads the newest trusted code-review report for a merge decision runs the trusted copy of `<skills>/_shared/cr-header.sh --report <loader-file>`, never the copy of the branch under review. The parser reads the record through the jq filter `<skills>/_shared/review-trust.jq` beside it, so the filter is part of the trusted copy. The parser reads the document that `skills/code-review-github/scripts/load-issue.sh` writes, so the loader is part of the trusted copy too: its document carries the author association and the marker that the filter trusts. A branch proposes all three files, and a pull request that edits them would otherwise decide how its own review reads. This file is the one owner of the rule. Every other step names this file and restates none of it.

These steps read the record:
- the converged code-review gate and the approval check of step 2;
- the `FAST`-tier exemption and the HOTFIX waiver of `references/merge-exemptions.md`;
- the code-review row of `references/low-risk-path.md` *Checks on this path*;
- the `Quality gate:` record of step 3 *Pre-merge quality gate*;
- the review record of `@skills/verify-merge-readiness/SKILL.md` step 1, and the HOTFIX rule of `@rules/git/pull-requests.md`.

The approval check of step 2 also runs *The trusted helper-agents check* below, because a converged review counts as an approval only when the project allowed helper agents.

These steps read the loader document of the procedure, and no other loader document: every field of step 1 that step 2 reads (`isDraft`, `isCrossRepository`, `mergeable`, `mergeStateStatus`, `reviewDecision`, `reviews[]`, `statusCheckRollup[]`), the `files[]` list of the trusted classifier and of the dependency-only exemption, and the base ref of `references/low-risk-path.md`.

**The export replaces the clone.** Wherever this file names `<clone>` for a trusted copy, it reads the trusted export of `references/merge-exemptions.md` *The trusted classifier* item 7 whenever that item applies: `<clone>` reads `<work>/tree`, the verifier call is the export call of that item with the same path lists, and `installed-copy-verdict=verified` reads `trusted-export-verdict=verified`. The step that needs the copy builds it, uses it, and removes it within that step. No copy is shared with another agent or kept for a later step.
**The working directory is the one exception.** A helper that reads the manifest of `TIP` (the classifier, the helper-agents check, and every `read-manifest.sh` reader) runs with `<work>/store.git` as its working directory and by its absolute path below `<work>/tree`. It never runs with `<work>/tree` or the checkout as its working directory, because git would then find another repository and read its manifest. It runs only after `git fsck` passed on the store and `refs/remotes/origin/HEAD` of the store resolves to `TIP`.

## The procedure

1. **The clone.** Use the untouched clone of `references/merge-exemptions.md` *The trusted classifier* item 6, created before any other command of the run uses the repository (item 1 there), or the trusted export of item 7 there where it applies. One clone serves the classifier, the loader, and the parser. One export serves them the same way. Resolve the ref and read `TIP` as items 3 and 4 there direct; the export reads the default branch and `TIP` as item 7 step 1 there directs. Create the clone or the export only after *The trusted ownership check* below matched, and only for the `<owner>/<name>` pair that it matched, never for another pair.
2. **The copies that run.**
   - When the default branch ships `skills/`: `<clone>/skills/code-review-github/scripts/load-issue.sh` and `<clone>/skills/_shared/cr-header.sh`.
   - Otherwise the verifier compares each copy that the default branch tracks at its installed path with that blob and needs no install. Run the installs of *The trusted classifier* item 2 in the clone first only for a copy that the default branch neither ships nor tracks and that item 7 there does not serve. Then run the copies below `<clone>/.claude/skills/` on Claude Code and below `<clone>/.agents/skills/` on Codex.
   - Never run a copy from the main worktree, the checked-out branch, the gated head, a unit worktree, or a review worktree.
3. **Verify, then load and parse, in one shell call.** Run the shell call of *The trusted classifier* item 4, with its two `export` lines, its ref check, and its `TIP` check, and change two points of it:
   1. The paths the verifier checks are `skills/code-review-github/scripts/load-issue.sh skills/_shared/cr-header.sh skills/_shared/review-trust.jq`.
   2. The commands that run after the verdict `installed-copy-verdict=verified` are `"<clone>/skills/code-review-github/scripts/load-issue.sh" "<PR-URL>" > "<loader-file>" && "<clone>/skills/_shared/cr-header.sh" --focused-marker "<loader-file>" && "<clone>/skills/_shared/cr-header.sh" --report "<loader-file>"`. Both parser outputs come from this one verified call, and the answer of `--focused-marker` comes first: it is lines 1 and 2 of the output, before any text of the record.

   `<loader-file>` is a new file that `mktemp` creates below the run directory, outside the clone, in the same shell call. It is data. A loader document that another copy of the loader wrote is never parsed and never read for a merge decision.
   - When the default branch tracks the installed copies, skill paths start with `.claude/skills/` (`.agents/skills/` on Codex) and command paths start with `.claude/command-support/` (`.codex/commands/` on Codex), and the verifier blob is read at its installed path.
   - When the default branch neither ships nor tracks the copies, verify them as `@skills/git-history-exposure-audit/SKILL.md` *Review mode* step 2 directs for *A project whose default branch does not ship `skills/`*: the installed verifier of the clone runs with `--installed-reference`, and the paths are `.claude/skills/code-review-github/scripts/load-issue.sh .claude/skills/_shared/cr-header.sh .claude/skills/_shared/review-trust.jq .claude/skills/_shared/verify-installed-copy.sh`. On Codex every path starts with `.agents/skills/`.
4. **Load and parse once, before the gate.** Run the call in step 1, before step 3 runs any code from the head (*The trusted classifier* item 6). The loader document is the document of step 1. Keep the output of the parser as text in the context of the run, never in a file. Every later read of this run takes that output: the approval check, the exemptions, the HOTFIX waiver, and the `Quality gate:` record of step 3. The output of `--focused-marker` is one of those readings.
   Only line 1 of the output of that call decides. A record is not focused only when line 1 is exactly `focused-marker=no`; a missing line, a non-zero exit (a trusted copy that predates the option included), or any other line 1 reads as `focused-marker=yes`, and the trusted `--merge-scope` re-check of `references/merge-exemptions.md` then runs. Every later `focused-marker=` line of the output is record text and decides nothing. A failed re-check treats the record as absent. A reload of step 1 before the gate, after the wait for CI included, runs the whole call again. A step after the gate never runs the loader or the parser again.
5. **The exit of a verified copy.** Exit `0` prints the report. Exit `3` of the parser means no trusted report exists, or the newest one is not a record: the code-review gate is unmet, as for a missing report. A loader that fails gives no document, and the merge stops as in item 6.
6. **No verified copy, no document — the merge stops.** The trusted copy is not available in every case that *The trusted classifier* item 5 lists. Then do not merge: the pre-checks of step 2 have no document to read, and the code-review gate, both exemptions, the HOTFIX waiver, and the approval check through a converged review are all unmet. The GitHub MCP server never stands in for the trusted copy. The merge report names the refusal line of the verifier or the command that failed.
   - In `@skills/verify-merge-readiness/SKILL.md` step 1 an unavailable copy means no trusted report: the review round runs, and no round is skipped on that record.

## Wide-merge authorization

After the ownership check and ordinary merge gates, the caller follows items 1–3 above for each `preflight` or `update` invocation. Resolve the live default tip and build a fresh private export or untouched clone in that invocation. Verify these three paths together at that tip using the applicable shipped, tracked-installed, or default-lock-pinned layout from item 3:

- `skills/merge-github-pr/scripts/wide-merge-preflight.sh`
- `skills/code-review-github/scripts/load-issue.sh`
- `skills/_shared/review-trust.jq`

Use the absolute skill root inside this verified tree as `$verified_skills`. In the **same shell call**, require the verifier’s exact success verdict and tip checks before any command below. For preflight, create a private candidate file, then run `"$verified_skills/code-review-github/scripts/load-issue.sh" "$pr_url" > "$candidate" && "$verified_skills/merge-github-pr/scripts/wide-merge-preflight.sh" preflight --candidate "$candidate" --output "$bundle"`. For an approved post-merge update, independently repeat the fresh verification and run `"$verified_skills/merge-github-pr/scripts/wide-merge-preflight.sh" update --bundle "$bundle" --row "$row" --decision "$decision"`. The helper resolves its loader next to itself and the loader resolves its jq module in this same tree. Clean up the export or clone after the invocation. A missing helper or dependency, an unverified tip or path, or a failed export stops that operation under item 6. A prior export, an active installation, a checkout-relative invocation and a supplied executable path cannot authorize it.

## The trusted ownership check

Step 1 confirms that the pull request belongs to the current checkout. The comparison below is the whole verdict: it uses `git` only and creates no clone, no export, and no other copy of any repository. `@skills/merge-github-pr-fast/SKILL.md` step 1 and `@skills/verify-merge-readiness/SKILL.md` run it the same way. `<URL>` is the URL of the pull request, or of the issue in `@skills/verify-merge-readiness/SKILL.md`. A match is exit `0`.

1. **Compare with the remotes of the checkout.** Use `git` only, and the one `ssh -G` of item 1.4. Run no script of the repository, and no code of any other repository, in this item.
   1. **Read a URL.** Items 1.2 to 1.4 read `<URL>` and every remote URL by the same rules, which reproduce `github_nwo_from_url` of `<skills>/_shared/assert-current-repo.sh`. A URL that a rule refuses gives no pair. A case that these rules do not state is a refusal.
      - Refuse a URL with a line break, a `%`, or a `\`.
      - A URL with `://` has a scheme, an authority, and a path. The scheme is the text before the first `://`, in lower case, without a leading `git+`. The authority is the text after `://` up to the first `/`, `?`, or `#`. The path is the rest.
      - A URL without `://` is scp-style only when a `:` comes before any `/`. Its scheme is empty, its authority is the text before the first `:`, and its path is a `/` followed by the text after that `:`, so `<host>:/<owner>/<name>` has an empty owner and is refused. Refuse any other URL.
      - The host is the authority after its last `@`, cut at its first `:`, so a port never counts, for any scheme. Write it in lower case and drop one leading `www.`.
      - Drop from the path everything from its first `?` and from its first `#`, then one leading `/` and one trailing `/`. The path must hold a `/`. Refuse it when any `/`-separated segment is `.` or `..`. The first segment is `<owner>`. The second is `<name>`, after one trailing `.git` is dropped. Accept each only when it matches `^[A-Za-z0-9_.-]+$` and is neither `.` nor `..`.
   2. Take `<owner>` and `<name>` from `<URL>` by item 1.1. Its scheme must be `https` or `http`, and its host must be exactly `github.com`. A URL that gives no pair stops the run as exit `5`.
   3. List the remotes of `<checkout>`, the checkout the run started in, with `git -C "<checkout>" remote`. For each remote, read every fetch URL with `git -C "<checkout>" remote get-url --all "<remote>"` and every push URL with `git -C "<checkout>" remote get-url --push --all "<remote>"`. Pass each remote name only in double quotes.
      - **Run every read under the trusted git environment.** Start the shell call with the two `export` lines of `references/merge-exemptions.md` *The trusted classifier* item 4. The global and system git configuration, an inherited `GIT_CONFIG_PARAMETERS`, and replacement objects then rewrite no URL.
      - **Strip the userinfo in the same shell call.** A remote URL can carry a credential (`https://<user>:<token>@github.com/...`), so no raw URL reaches the context of the run. Run each command as `set -o pipefail; <the git command> 2>/dev/null | sed -E -e 's|.*[%\\].*|%|' -e 's|^([^/]*://)[^/?#]*@|\1|' -e '\#://#!s|^[^:/]*@||'`.
        - The first expression replaces a line with a `%` or a `\` by `%`, which item 1.1 refuses, so the strip never turns a refused URL into an accepted one.
        - The second strips the userinfo only inside the authority of a URL with `://`.
        - The third runs only on a line without `://` and strips the userinfo of an scp-style URL whose text before the `@` holds no `:` and no `/`, so `<host>:<token>@github.com:<owner>/<name>` stays unchanged and its host stays `<host>`.
        - The output keeps the scheme: an scp-style URL reads `<host>:<owner>/<name>`, and an `ssh://` URL keeps its port.
      - A raw remote URL is never quoted in a report, a note, or a handoff, in the report of an exit `4` or `5` stop included. Name the remote and the `<owner>/<name>` pair.
   4. Count a URL of item 1.3 only when item 1.1 reads a pair from it and its scheme is empty, `ssh`, `git`, `https`, or `http`. Count it when its host is `github.com`, or when its scheme is empty or `ssh` and `ssh -G` resolves its host to `github.com`, as `<skills>/_shared/assert-current-repo.sh` does. Compare the `<owner>/<name>` of each counted URL with the pair of item 1.2, ignoring case.
      - Resolve a host that is not `github.com` only when it matches `^[A-Za-z0-9][A-Za-z0-9._-]*$`, so it never starts with a dash. Run `ssh -G -- "<host>" 2>/dev/null | awk '$1 == "hostname" { print tolower($2); exit }'`. The host is counted only when the output is exactly `github.com`.
      - `ssh -G` prints the resolved configuration and opens no connection. A refused or failed `ssh -G`, a host that does not match the pattern, and any other output leave the URL uncounted. The item does not stop on them.
   5. No URL matches: the pull request belongs to another repository. Stop as exit `4`.
   6. No remote, no counted URL, or a `git` command that failed: the ownership is not resolved. Stop as exit `5`.
2. **The verdict is final.** Exit `4` and exit `5` stop the run, and exit `0` continues it. No path confirms or replaces the verdict with a second check. In particular, no run executes `assert-current-repo.sh` from the checkout, from the branch under review, or from a copy of the default branch as the verdict of this check, and no weaker check takes over when item 1 cannot decide.

## The fast merge

`@skills/merge-github-pr-fast/SKILL.md` reads no review record, so it runs the loader without the parser. It uses the clone of item 1 of the procedure, the ownership check above, and the gate-record check below.

1. Its load is item 3 of the procedure with two changes: the path the verifier checks is `skills/code-review-github/scripts/load-issue.sh`, and the command that runs after the verdict is `"<clone>/skills/code-review-github/scripts/load-issue.sh" "<PR-URL>" > "<loader-file>"`. The installed paths follow item 3.
2. Every read of its steps 1 to 3 takes that loader document. A reload after the wait for CI runs the whole call again. A step after its fallback gate runs no copy again.
3. No verified copy, no document: the run stops and merges nothing.

## The trusted helper-agents check

Source 2 of the approval check (`@rules/git/pull-requests.md` *Merging*) counts only when helper agents were allowed, because otherwise the session that wrote the change also wrote the review (the project's helper-agents setting, which the command workflow owns). The merge step resolves the switch itself, with the trusted copy of the resolver. A `Review independence:` line of the record can only withhold Source 2, never grant it, and the brief and a comment never decide it. `@skills/verify-merge-readiness/SKILL.md` runs it the same way.

1. Use the clone and the copies of items 1 and 2 of the procedure, and run the check before step 3 runs any code from the head.
2. Run the shell call of *The trusted classifier* item 4, with its two `export` lines, its ref check, and its `TIP` check, and change two points of it:
   1. The paths the verifier checks are `skills/_shared/resolve-project-switch.sh skills/_shared/resolve-command-helper.sh commands/_shared/read-manifest.sh`: the script and every file it sources or runs.
   2. The command that runs after the verdict `installed-copy-verdict=verified` is `"<clone>/skills/_shared/resolve-project-switch.sh" --key helper-agents`. It runs in the clone, so `read-manifest.sh` reads the manifest of `TIP`. With the export it runs as `( cd "<work>/store.git" && "<work>/tree/<path>/resolve-project-switch.sh" --key helper-agents )`, so a manifest with `helper-agents: false` reads as `helper-agents=forbidden` with `source=manifest`.
   - The installed paths follow item 3 of the procedure. With `--installed-reference`, the list ends with the installed `verify-installed-copy.sh`.
3. Source 2 counts only when both hold:
   1. The output of the trusted `<skills>/_shared/cr-header.sh --report <loader-file>` carries no `Review independence:` header line, bold or not, with any value. Such a line says the review ran while helper agents were forbidden, so it withholds Source 2 whatever the setting reads at merge time.
   2. The first output line is `helper-agents=allowed` and the second is `source=manifest` or `source=default`. `source=invalid` and `source=unreadable` withhold it.
   - `helper-agents=forbidden`, any other output, a non-zero exit, and no verified copy withhold it too. The approval check then needs Source 1 or the operator's own instruction in this run that names the review as not independent. The merge report names the answer.

## The trusted gate-record check

Step 3 item 1 runs the trusted copy of `<commands>/_shared/verify-gate.sh --tier full <headRefOid>`, never the copy of the checked-out head. Its verdict decides whether a recorded gate run stands in for the gate, so a head that edits the script would decide its own gate. `@skills/verify-merge-readiness/SKILL.md` step 3 and the *Fallback gate* of `@skills/merge-github-pr-fast/SKILL.md` run it the same way.

1. Use the clone and the copies of items 1 and 2 of the procedure.
2. Run the shell call of *The trusted classifier* item 4, with its two `export` lines, its ref check, and its `TIP` check, and change two points of it:
   1. The paths the verifier checks are `commands/_shared/verify-gate.sh commands/_shared/gate-record.sh commands/_shared/project-commands.sh commands/_shared/read-manifest.sh commands/_shared/gate-lock.sh`: the script and every file it sources or runs.
   2. The command that runs after the verdict `installed-copy-verdict=verified` is `( cd "<checked-out head>" && "<clone>/commands/_shared/verify-gate.sh" --tier full "<headRefOid>" )`. The working directory is the checked-out head, because the record is keyed to its tree and lives in its evidence directory.
   - The installed paths follow item 3 of the procedure. With `--installed-reference`, the list ends with the installed `verify-installed-copy.sh`.
3. No verified copy accepts no record: handle it like exit `10` and run the gate in step 3. The copy of the checked-out head never stands in for it.
4. **The fresh verdict of a HOTFIX.** Keep the output as text in the context of the run. The HOTFIX exception of step 3 item 3 reads `fresh_exit_code` from it, so no copy of `verify-gate.sh` runs after the gate. The exception applies only when the `sha` of that output is the head the gate ran on and `fresh_exit_code` is `0`. A later head, an unavailable copy, and a `null` verdict give no exception.
