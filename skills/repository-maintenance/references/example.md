# Generated package for a PHP project

This example uses a private PHP fixture with branch `trunk`. Its GitHub Actions workflow runs `composer build:project`, which is defined in `composer.json`. The project rule shown in the patch already exists in its `AGENTS.md`.

## Contents

- [Launch command](#launch-command)
- [Patch](#patch)

## Launch command

```sh
codex "Read .ai-olympus/maintenance-agent.md and run one repository maintenance pass."
```

## Patch

The patch contains the complete profile and guide plus the appended block in `AGENTS.md`. On the matching checkout, save the fenced contents as `maintenance.patch` and use `git apply maintenance.patch`.

SHA-256 `fc052166896c5147d5203b4e26f1e0763e15028fad04d1fb920d2a32640855a5`

```diff
--- /dev/null
+++ b/.ai-olympus/maintenance.json
@@ -0,0 +1,38 @@
+{
+  "version": 1,
+  "default_branch": "trunk",
+  "blockers": [],
+  "steps": {
+    "install": [
+      {
+        "cwd": ".",
+        "command": "composer install",
+        "sources": {
+          ".github/workflows/ci.yml": "jobs.build.steps[0].run",
+          "composer.lock": "Committed dependency versions"
+        }
+      }
+    ],
+    "update": [
+      {
+        "cwd": ".",
+        "command": "composer update",
+        "sources": {
+          "composer.json": "Root project manifest, with no automatic bump",
+          "composer.lock": "Committed dependency versions"
+        }
+      }
+    ],
+    "verify": [
+      {
+        "cwd": ".",
+        "command": "composer build:project",
+        "sources": {
+          "AGENTS.md": "Project verification rule",
+          "composer.json": "scripts.build:project",
+          ".github/workflows/ci.yml": "jobs.build.steps[1].run"
+        }
+      }
+    ]
+  }
+}
--- /dev/null
+++ b/.ai-olympus/maintenance-agent.md
@@ -0,0 +1,36 @@
+# Repository maintenance
+
+Run one pass when the owner starts it. Read [maintenance.json](maintenance.json) and the project rules. Accept profile version 1. Treat the profile as a plan to verify against the project and the owner's instructions. Report a skipped run if the profile is missing, unsupported, or blocked.
+
+1. **Confirm the project is idle.** Acquire an exclusive lock keyed by the canonical repository identity in a
+   lock store shared by its maintenance runners. Hold it through reporting and release it on exit. Skip if the
+   lock is held or unavailable. Use read-only Git operations in the owner's actual checkout. List worktrees
+   with `git worktree list --porcelain`. Check each with `git --no-optional-locks status --porcelain=v1 --untracked-files=all`.
+   Check for in-progress Git operations and prove that local commits already have
+   remote copies using current remote refs. Use the owner's current activity signal to rule out active
+   development. Skip on activity, local-only work, or missing or stale evidence. A clean cloud clone cannot
+   stand in for the owner's checkout. Keep the owner's checkout, index, and branches untouched.
+2. **Pin and isolate.** Confirm the live default branch and its full SHA from the trusted remote. Skip if the
+   branch differs from the profile or its sources and project rules no longer support the commands. Use a
+   separate clone or an owner-authorized isolated worktree. Check out the full SHA and verify it with `git rev-parse HEAD`.
+   Use test-only services and credentials. Keep publishing credentials and writable remote
+   services out of project command execution, including hooks, dependency scripts, and plugins. If the
+   isolation cannot be verified, skip. Run migrations only after proving the connection is to a disposable
+   test database.
+3. **Establish the baseline, then update.** Install dependencies and run the profile checks on the untouched
+   default SHA. Log commands, exit codes, and the first actionable error. If the baseline fails, report it and
+   stop. Start the update from the same clean SHA with the same test setup. Keep any files written by baseline
+   checks out of the update checkout. Rerun the project checks after the update. Follow Composer's configured
+   bump behavior once at most. Preserve production lower bounds for public libraries or when visibility is
+   unknown. Fix only an observed failure that passes on the baseline and was introduced by this update. Keep
+   tests and checks intact. Rerun verification after a fix. Stop on any failure you cannot attribute or
+   resolve.
+4. **Keep the result local by default.** Review the resulting diff. If there is no change, create no commit.
+   The default run performs no remote writes, including pushes, PRs, tracker comments, releases, and deploys.
+   Open a Draft PR only with the owner's explicit permission for this run, after verification passes and the
+   proposed diff is safe to publish. Push only its topic branch through the project workflow. Merge requires
+   separate owner permission for the PR, the existing AI Olympus `merge-github-pr` workflow, and passing
+   required checks for the exact revision to be merged. Never push directly to the default branch.
+5. **Report the outcome.** Give the baseline SHA, commands run and their outcomes, skipped steps with reasons,
+   first actionable failure if any, verification results, and the PR link if one was opened. A skipped or
+   unverified pass cannot be reported as successful.
--- a/AGENTS.md
+++ b/AGENTS.md
@@ -1 +1,5 @@
 Use the project build for verification.
+
+<!-- ai-olympus:repository-maintenance -->
+For repository maintenance, read [.ai-olympus/maintenance.json](.ai-olympus/maintenance.json).
+<!-- ai-olympus:repository-maintenance -->
```
