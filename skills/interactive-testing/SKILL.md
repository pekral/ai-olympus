---
name: interactive-testing
description: "Use when verifying user-visible project changes against an assignment and the actual code diff. Requires the testing agent's own interactive browser for a UI change and a safe HTTP client such as curl for a backend API change, checks security risks, verifies suspected vulnerabilities, and reports confirmed threats, which it repairs and re-tests only when the caller explicitly asks for repairs."
license: MIT
metadata:
  author: "Petr Král (pekral.cz)"
---

## Constraints

- Apply `@rules/security/general.md` for the untrusted-content boundary.
- Exercise the real behavior of the running application in every scenario. Never use mocks, stubs, or simulated results for the behavior under test.
- The testing agent MUST use its own interactive browser session. This applies to every change that reaches a page. Such a run drives the web browser available to the session. In Claude Code, use Claude in Chrome (the `mcp__claude-in-chrome__*` tools). When Claude in Chrome is not connected, use the desktop app's built-in browser (the `mcp__Claude_Browser__*` tools). In Codex, use the provided `cua_repl` browser tools and their documented browser APIs. A delegated agent must operate the browser itself; another agent's screenshots or test summary do not fulfil this requirement.
- Shell-driven Playwright, headless scripts, HTTP requests, unit tests, source inspection, and generated screenshots never replace this walkthrough. They may supply supplementary evidence only. If no interactive browser tool is available, a scenario that reaches a page is `Blocked`; name the remediation, for example *connect the Claude in Chrome extension*.
- The one exception to the browser walkthrough is a backend API change that no page of the application reaches. *Backend API changes* states how such a change, and every other backend API change, is exercised through a safe HTTP client.
- Use the project URL supplied by the user or recorded in the consuming project's instructions or memory. If neither identifies the target, ask for it. Do not silently switch hosts, environments, or checkouts.
- Sign in as *Sign-in and test accounts* below states. A missing login never ends the UI check, and it never makes you wait for the user.
- Test the running application without changing its implementation, configuration, permissions, credentials, or database directly. The exceptions are the local preparation that *Local readiness* allows, a local test account that *Sign-in and test accounts* allows, a local data change that *Missing test data* allows, and confirmed security fixes through *Check security and repair confirmed threats*. Other fixes, publishing to a tracker, deploying, or merging require a separate assignment.
- Respect the browser tool's confirmation rules. Use reversible, clearly identified test data within the authorized workspace. Do not trigger AI processing, recurring jobs, external imports, emails, tracker comments, or destructive actions unless that specific effect is authorized for the scenario. Opening a menu is not evidence that its actions work.

## Project setting

Read and apply `references/project-setting.md` before selecting a testing mode.

## Bug preparation replay

Use the reported scenario, the pinned fix and its synthetic fixture. Follow the host project's
instructions for browser, viewport, local hosts and test accounts. On the local instance, set up
each precondition through the application's own code. Record each temporary record or account
and the original value of every setting or record changed. Remove what the run created and
restore every changed value on every exit, including Blocked. Read back each removal and restored
value, and include each result and its verifying check in the handoff. Report the scenario's
observed outcome and tested revision separately from cleanup.

## Use when

- A developer asks for a browser acceptance check after a feature, fix, revert, or UI change.
- A new QA agent receives an assignment plus a branch, commit range, PR, or uncommitted diff.
- Automated checks passed but the change still needs verification through real user interactions.
- A change alters what a user can see or do in the application's UI. Tests and HTTP requests never replace the UI check for such a change.
- A change alters a backend API: an HTTP route, a controller, request validation, a response shape, or a status code.

## Inputs

- Assignment and latest user corrections, including behavior that must remain unchanged.
- Repository and the exact diff to test: base/head revisions plus any intended working-tree changes.
- Project URL, account/role, workspace, available test data, and authorized side effects.

Infer routine choices from the current task. Ask only for missing information that blocks a concrete scenario, while continuing independent scenarios.

## Backend API changes

Read and apply `references/backend-api-changes.md` when the change affects a backend API.

Before local readiness or creating a test account, inspect the diff for account restrictions as `references/restricted-paths.md` directs.

## Local readiness

Read and apply `references/local-readiness.md` before starting the local environment.

## Stale log cleanup

Read and apply `references/stale-log-cleanup.md` before handling existing logs.

## Sign-in and test accounts

Read and apply `references/test-accounts.md` before signing in or choosing a test account.

## Missing test data

Read and apply `references/missing-test-data.md` when required test data is missing.

## Account-restricted changes

Read and apply `references/restricted-paths.md` for every diff and when a UI path appears missing.

## Logging that no local or test environment shows is not a scenario

A part of the behavior that only logs, monitors, or reports an error (an error reporter such as Bugsnag or Sentry, a log channel, a metric) is not a scenario when neither the local nor the test environment lets anyone observe it, for example because the reporter sends only in production. Leave it out of the scenario rows, the verdicts, *Untested*, and every report. It never makes a scenario `Partial` or `Not verified`: the scenario takes its verdict from the rest of its behavior.

Two exceptions keep the part, judged from the code and the tests, never through the walkthrough:

1. the assignment itself requires the report or the log entry;
2. the part carries a security risk the code or a test shows, for example personal data written to a log.

Behavior that is not logging and that no local environment can run stays an untested scenario with its missing prerequisite (`@rules/code-review/general.md` *Logging that no local or test environment shows is not reported*).

## Browser tabs

Read and apply `references/browser-cleanup.md` before opening tabs or running cleanup scripts.

## Execution

### 1. Derive scenarios from the assignment and diff

1. Read repository instructions and relevant project memory. Inspect `git status`, current revision, and the requested diff. Do not modify files; switch the checkout only as *Local readiness* allows.
2. For a merged change, compare its recorded base and head; an empty working-tree diff does not mean there is nothing to test. Include all commits in the requested change, not just the last styling commit.
3. Turn each requirement and meaningful changed behavior into a row, except logging that no local or test environment shows (*Logging that no local or test environment shows is not a scenario*): preconditions, user actions, expected visible result, persistence check, and relevant viewport/role.
4. Include the main successful flow, validation/empty states, navigation, save/reload behavior, and immediate regressions implied by the diff. Distinguish layout changes from processing or integration behavior outside the assignment.
5. Build the list of affected parts before the walkthrough, and turn each part with a user-visible surface into a regression scenario, as `@skills/interactive-testing/references/affected-parts.md` states. A part without a UI surface is listed as `not testable through the UI`, with the reason; logging that no local or test environment shows is not listed.
6. Record the revision and browser target. If the served checkout/version cannot be established, state that limitation instead of assuming it matches the diff.

### 2. Prepare the local environment

Check and prepare the local environment as *Local readiness* states, before the first scenario.

### 3. Open the interactive browser and establish prerequisites

1. Read the browser tool documentation and open the project using its supported interactive browser API. Sign in as *Sign-in and test accounts* states.
2. Observe the rendered page before interacting. Verify the signed-in identity, selected workspace, record state, and relevant permissions from visible UI.
3. Check data readiness from the record's visible state, never from its name or from admin access. A record named "draft" can carry another status, and an action can depend on a prerequisite the page does not show.
4. When the scenario's workspace, record, or record state is missing, create it as *Missing test data* states. Ask for the correct workspace or account only when that section leaves the scenario `Blocked`. Never invent membership on an existing workspace. Change an existing record only as that section states.
5. Record a time boundary for browser console evidence so old errors are not attributed to the current scenario.

### 4. Exercise the actual user flow

1. Use the visible controls in the browser as a human tester would. Click links, menus, and buttons, and enter data through the displayed fields. Observe what happens to verify functionality and look for bugs or signs of security issues within the authorized scope. Use accessible roles/names or observed test IDs. Never guess selectors, use hidden application state, or call backend actions to simulate clicks. Before you report that the UI has no control for an action, apply *A missing UI path is a claim, not a limitation*.
2. After each meaningful action, inspect fresh browser state before choosing the next action. Wait for the specific result, enabled control, selected tab, or loaded form. A deferred panel's heading alone does not prove its form finished loading.
3. For saves, verify the visible success state, then reload or navigate away and back to prove persistence. A changed textbox value alone is insufficient.
4. Exercise keyboard interactions where relevant: focus, tab navigation, arrow keys, Enter, Escape, and modal dismissal. Verify the resulting focus or selection.
5. Test layouts on desktop and at a representative narrow viewport when the diff changes layout. Use the interactive browser's viewport capability. Report width/height and do not claim real-device or touch emulation when only viewport size changed.
   For a CSS or visual inconsistency, follow `@rules/frontend/runtime-css.md` *Runtime CSS verification*. Record the browser inspector evidence or the missing capability that blocked verification.
6. Capture and actually inspect rendered screenshots for relevant states, especially failures. Check readability, wrapping, clipping, scrolling, control reachability, and correspondence between icons and actions. Restore temporary viewport overrides afterward.
7. Read recent console errors through the browser tool. Reproduce suspicious behavior once with a stable, fully loaded page. Separate reproducible failures, transient observations, environment blockers, and unproven attribution to the diff.
8. For side-effecting flows without authorization, or whose prerequisites *Missing test data* cannot produce, stop before the effect and mark that portion `Blocked`; do not mark the entire action passed because its button rendered.
9. Walk every regression scenario of the affected parts in the browser, with the evidence rules of this step. A regression scenario counts toward the overall verdict of *Restore test data and report evidence*.
10. When the diff changes a backend API, exercise each changed endpoint through a safe HTTP client, as *Backend API changes* states.

For supplementary local Playwright evidence, follow [Failed-attempt video](references/failed-attempt-video.md). Include the per-attempt table in the private handoff. An interactive browser without a documented video API reports video unavailable. Its observed walkthrough and screenshot still determine the UI verdict. API-only scenarios keep their HTTP path.

### 5. Check security and repair confirmed threats

Read and apply `references/security-and-restoration.md` before evaluating security, restoring test data or reporting results.

## Output

Return a concise report in the user's language:

- **Scope:** assignment, tested base/head and working-tree changes, project URL, account role/workspace, browser tool, viewport sizes, and every preparation step *Local readiness* ran.
- **Result:** one row per scenario with expected behavior, actual interactions and observation, evidence, and verdict. An API scenario carries the exact request and response, redacted as *Backend API changes* requires.
- **Findings:** reproducible failures, transient observations, and environment blockers kept distinct; never claim a regression without evidence linking it to the change.
- **Affected parts:** one row per affected part with its source (`CR`, `blast radius`, or `own trace`), its regression scenario, and its verdict (`Passed`, `Failed`, `Blocked`, or `not testable through the UI`). A failure is linked to the change only with evidence, as *Findings* requires.
- **Input probing:** one row for each input of the inventory, with the fields that `@skills/interactive-testing/references/input-probing.md` section 5 states, and a result of `protected`, `vulnerable`, or `not checked` with the evidence or the reason. Render a `vulnerable` input as `vulnerable — see Security` and keep its proof in the *Security* row only. A public tracker never receives that proof.
- **Security:** checks exercised or skipped with reasons; candidates marked confirmed, rejected, or `needs validation`; redacted proof, affected boundary, impact, repair revision or handoff, regression-test result, and attack/legitimate-flow re-test verdict. Never publish secrets or exploitable details to a public tracker.
- **Stale logs:** one row for each log kind with its result: `cleaned`, `skipped` with the reason, or `failed` with the command and the error. A `failed` log names its pre-run entries as possibly stale. The row states the time when the cleanup ended.
- **Untested:** exact scenarios and missing prerequisites.
- **Cleanup:** restored values, the cleanup mechanism that ran (project mechanism, scratch script, or browser fallback with its reason), the browser tabs this run closed and any tab that stayed open, the restored checkout, processes this run started or restarted and left running, any remaining test artifacts, every test account this run created, and every test record this run created or left in place.
- **Next step:** implementation fixes, access/data preparation, or acceptance when all required rows passed.

Report in the current task by default. Do not post messages to external trackers or create a new agent/task unless asked.

## Done when

- Every *Local readiness* item was checked, and prepared when it was not ready, before the first scenario.
- For every change that reaches a page, the agent itself operated the interactive browser and observed the results.
- Every changed backend API endpoint was exercised through a safe HTTP client, with its request and response recorded, as *Backend API changes* states, or is `Blocked` with its prerequisite.
- Every acceptance criterion has an honest verdict backed by executed interactions or a named blocker.
- Save/reload checks, relevant visual states, and recent browser errors were considered.
- Every affected part has a verdict, and every regression scenario was walked in the browser or is `Blocked` with its prerequisite.
- Every input of the exercised pages has a row in the inventory and a result of `protected`, `vulnerable`, or `not checked`, as `@skills/interactive-testing/references/input-probing.md` states. A `vulnerable` or an unchecked input prevents a claim that the inputs are safe.
- Applicable security boundaries were checked. Each candidate was verified or left explicitly unresolved. Every confirmed threat was repaired and re-tested, or remains `Failed` or `Blocked` with its repair handoff.
- Changed test data and temporary browser settings are restored, or remaining effects are explicitly listed.
- Test data cleanup ran as *Scripted cleanup* states, and its result was read back.
- The stale log cleanup ran as *Stale log cleanup* states before the first scenario, and each log kind is `cleaned`, `skipped` with a reason, or `failed`.
- Every browser tab this run opened is closed, and no other tab was closed.
- The report makes no claim of full acceptance while a required scenario is failed, partial, or blocked.
