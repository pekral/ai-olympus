# Failed-attempt video

Use video for a supplementary Playwright scenario on a local instance with synthetic data. The acceptance tester’s interactive walkthrough, inspected screenshot and per-viewport verdict still own UI acceptance. For an interactive browser without a documented video API, record `video unavailable — browser API does not expose recording`. Identify a supplementary recording as Playwright evidence. API-only scenarios keep their HTTP client and request no browser fixture.

Choose the acceptance-criterion ID, viewport label, exact reviewed revision and zero-based attempt index before the scenario. Use short alphanumeric labels, with dots, underscores or hyphens. Keep private user data, passwords, full URLs, security probes and sensitive debug screens out of recorded sessions. For a known sensitive scenario set `video: 'off'` before setup. If sensitive pixels appear unexpectedly, call `attempt.discardVideo()` before finishing.

## An existing Playwright Test runner

Resolve `<commands>/_shared/acceptance-video-fixture.cjs` using the active harness’s installed command directory, next to `browser-drive.sh`. Pass its absolute path as `ACCEPTANCE_VIDEO_FIXTURE` to the project’s existing runner. The project keeps its own Playwright and browser versions. The following scratch spec uses a synthetic page and the public test-scoped `acceptanceAttempt` fixture.

```js
const { test: base, expect } = require('@playwright/test');
const acceptanceTest = require(process.env.ACCEPTANCE_VIDEO_FIXTURE);
const test = acceptanceTest(base, () => ({
  runDir: '.codex/run',
  criterion: 'AC-1',
  viewport: 'mobile',
  revision: process.env.REVIEWED_HEAD,
  retentionDays: 7,
  contextOptions: {viewport: {width: 390, height: 844}, locale: 'en-US'},
}));
test.use({ video: 'retain-on-failure' });

test('AC-1 shows the receipt', async ({ acceptanceAttempt }) => {
  const page = await acceptanceAttempt.context.newPage();
  await page.setContent('<main>Local acceptance receipt</main>');
  await expect(page.getByRole('main')).toHaveText('Local acceptance receipt');
});
```

The example uses a Codex run directory. Claude uses `.claude/run`. The named fixture reads the runner’s current `retry` and the attempt’s actual `status` after the test. Its own setup and teardown have a separate timeout. Use the context it supplies for every page and popup in this scenario. Requesting the stock `page` or `context` fixture also starts the runner’s normal recording setup, before this adapter could recover from that recorder’s error.

Supply the scenario’s full browser-context settings explicitly. The adapter preserves the public `contextOptions` and layers the scenario’s `contextOptions` over them. Copy separately configured runner settings the scenario requires, such as a device profile’s context options, base URL, permissions, storage state or locale. Keep those values out of the evidence handoff. Regular project tests continue using their existing fixtures. Use ordinary acceptance assertions with expected status `passed`.

## A scratch CommonJS scenario

Run `<commands>/_shared/browser-drive.sh <scenario.js>` from the local project. The driver supplies `ACCEPTANCE_VIDEO_HELPER` for that invocation. Raw Node scenarios use Playwright Library’s `recordVideo` option through the same lifecycle. The runner example above consumes Playwright Test’s literal retention mode.

```js
const assert = require('node:assert/strict');
const { chromium } = require('playwright');
const { runAttempt } = require(process.env.ACCEPTANCE_VIDEO_HELPER);

async function main() {
  const browser = await chromium.launch();
  try {
    await runAttempt(browser, {
      video: 'retain-on-failure', runDir: '.codex/run',
      criterion: 'AC-1', viewport: 'desktop', revision: process.env.REVIEWED_HEAD,
      attempt: 0, contextOptions: {viewport: {width: 1280, height: 720}},
    }, async ({context}) => {
      const page = await context.newPage();
      await page.setContent('<main>Local acceptance receipt</main>');
      assert.equal(await page.locator('main').innerText(), 'Local acceptance receipt');
    });
  } finally { await browser.close(); }
}
main().catch(error => { console.error(error); process.exitCode = 1; });
```

The scenario runs once. A recording setup failure can open a context once more with the same non-recording options before any actions. Failure to create that ordinary context remains a genuine setup failure. The helper awaits context closure before reading the completed videos. A recorder timeout, save error, or cleanup error has its own evidence status and stage. A passed or skipped attempt discards its files. A failed, timed-out or interrupted attempt keeps the available recordings, including captured popups. A passing retry leaves earlier failed attempts intact.

## Private evidence and expiry

In the main checkout’s ignored `<runDir>/acceptance-videos/attempt-<id>/`, `attempt.json` identifies the criterion, viewport, reviewed revision, attempt index, actual outcome, evidence status, creation/finalization times, expiry and local page filenames. A worktree uses the main checkout’s durable run directory. If this path is tracked, exposed to Git, linked elsewhere, or unavailable, recording falls back. Keep the directory out of all CI artifact globs and report uploads. The helper creates private directories and files and attaches nothing to a runner report.

Collect rows through the raw helper’s optional fourth argument or the fixture factory’s optional third argument. This callback receives `{criterion, viewport, revision, attempt, outcome, status, files, stage?}` after each attempt, including setup or recording failures. Use a private local handoff sink. If one page cannot supply a usable video, the failure row has status `error` and keeps the references to the other pages that were saved. Each reference is relative to the main checkout. Record each attempt individually in the private brief for the implementation agent.

| Criterion | Viewport | Revision | Attempt | Outcome | Recording status or error stage | Local references | Playback verified |
| --- | --- | --- | --- | --- | --- | --- | --- |
| AC-1 | mobile | reviewed commit | 0 | failed | retained | filenames from this attempt | inspected frame or pending |

Keep references and video files private. A tracker comment can describe the observed failure. Existing screenshot publication permissions apply only to the separately approved screenshot. Never attach these raw videos to GitHub, JIRA, a model request, an HTML reporter, or an artifact uploader.

For the PR report, give the caller the private attempt reference and matching failed scenario. Only a separate, inspected and sanitized copy approved for publication by digest may enter the review artifact under [Review artifact](../../../commands/_shared/verification.inc#review-artifact). Omit the video if inspection or consent is missing. Do not retain successful recordings.

The default expiry is seven elapsed days from finalization. Set `retentionDays` to a positive integer in the attempt options. The helper runs expiry cleanup when recording starts and after finalization. A local maintenance call may also run `cleanup('.codex/run')` or `cleanup('.claude/run')` from the installed helper inside the project. Expired entries are removed only while cleanup runs and only when their finalized ownership record and complete set of regular files match. Keep active attempts, incomplete or unrecognised ownership, unrelated files and linked paths out of manual bulk cleanup. Normal task scratch and test-worktree cleanup leave retained attempts in the main checkout until expiry.

## Verify real playback locally

Use an already installed local browser and Playwright runner. In an isolated scratch copy of the runner example, configure one retry and deliberately fail one ordinary assertion on `testInfo.retry === 0` after the synthetic page is visible. On retry 1 allow the same assertion to pass. Read the failed attempt’s exact local reference and confirm that the passing retry added no video. Repeat a passing attempt without retries and check its private handoff.

Open the retained file in a local browser-backed video element using a local file or a loopback-only server scoped to the isolated fixture. Wait for loaded frame data, check nonzero frame dimensions, seek to a frame, and visually inspect the synthetic receipt. Record that observation, criterion, revision and retry in the private evidence table. An extension, nonempty file or file-double test does not establish playback. When a browser binary, local decoder or permission is missing, record the exact missing capability and leave playback pending.
