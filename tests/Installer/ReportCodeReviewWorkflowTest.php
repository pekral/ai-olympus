<?php

declare(strict_types = 1);

test('report-code-review runs one review-only pass through krang and leonardo', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $command = (string) file_get_contents($packageDir . '/commands/report-code-review.md');
    $krang = krangContractText();
    $leonardo = (string) file_get_contents($packageDir . '/agents/leonardo.md');

    expect($command)->toContain('$ARGUMENTS');
    expect($command)->toContain('review-only mode');
    expect($command)->toContain('$code-review-jira');
    expect($command)->toContain('`commands/_shared/krang-workflow.inc` *Review-only mode — `/report-code-review`* is the one owner of this run.');
    expect($command)->toContain('Do not restate, shorten, or
extend those steps in the dispatch prompt');
    expect($command)->not->toContain('dispatches `raphael`');
    expect($command)->not->toContain('dispatches `leonardo`');
    expect($command)->not->toContain('Missing-tests mode');
    expect($command)->not->toContain('SECURITY_OWNER');

    expect($krang)->toContain(
        'This section is the one owner of its steps: `commands/report-code-review.md` only validates the reference and hands it here',
    );
    expect($krang)->toContain('It changes nothing in the pull request: no fix and no test.');
    expect($leonardo)->toContain('which the branch checkout gate opens (`@skills/code-review/references/branch-checkout-gate.md` step 4)');
    expect($leonardo)->toContain(
        'Tell the wrapper to publish every comment as a new one, with `--create`, and to leave the comments of an earlier run unchanged.',
    );
    expect($leonardo)->not->toContain('never to pass `--create`');
    expect($leonardo)->toContain('When the dispatch carries `tracker-report: deferred`, pass it to `process-code-review`');
    expect((string) file_get_contents($packageDir . '/commands/_shared/orchestration/process-code-review.inc'))
        ->toContain('When the caller passed `tracker-report: deferred`, pass it to the wrapper too');
    expect((string) file_get_contents($packageDir . '/skills/code-review-jira/SKILL.md'))
        ->toContain('With `tracker-report: deferred`, skip this section and the linked-GitHub-issue mirror below');
    expect($krang)->toContain(
        'When the brief\'s `## Source` carries a GitHub issue URL, a GitHub PR URL, or a JIRA key, state `tracker-report: deferred`.',
    );
    expect($krang)->toContain('rewritten in the brief\'s `## Language` and in the target tracker\'s format');
    $githubPublisher = (string) file_get_contents($packageDir . '/skills/code-review-github/scripts/upsert-comment.sh');
    expect($githubPublisher)->toContain('Every code-review report publish')
        ->and($githubPublisher)->not->toContain('No packaged workflow');
    expect($leonardo)->toContain('never a separate security comment, and never `SECURITY_OWNER` on the wrapper');

    expect($krang)->toContain('## Review-only mode — `/report-code-review`');
    expect($krang)->toContain('`Review report done`');
    expect($krang)->toContain('A missing test is a finding for the author of the changes, never a commit of this run');
    expect($krang)->toContain('Dispatch no `donatello` and no other `raphael`. Dispatch `april` only in step 4a, after the review is published');
    expect($krang)->not->toContain('Dispatch no `donatello`, no other `raphael`, and no `april`');
    expect($krang)->not->toContain('*Missing-tests mode*');
    expect($krang)->not->toContain('missing-tests commit');
    expect($krang)->not->toContain('(missing tests)');
    expect((string) file_get_contents($packageDir . '/agents/donatello.md'))
        ->not->toContain('## Missing-tests mode');
    expect($leonardo)->toContain('**When the dispatch carries `review_only`**');
    expect($leonardo)->toContain('skip the step-10 fix loop');
    expect($leonardo)->toContain('review the pull request\'s head SHA in your review worktree, because no review checks out the main tree');
    expect($leonardo)->toContain('That invocation always runs `@skills/security-review/SKILL.md` over the current diff of the pull request');
    expect($krang)->toContain('its review always runs `@skills/security-review/SKILL.md` over the current diff of the pull request, exactly once.');
    expect($krang)->toContain(
        'It serves the application from its own test worktree, never from the main tree: it runs `@skills/code-review/references/branch-checkout-gate.md`',
    );
    expect($leonardo)->toContain('pass `review-only` and the published findings to `pr-summary`');
    $prSummary = (string) file_get_contents($packageDir . '/skills/pr-summary/SKILL.md');
    expect($prSummary)
        ->toContain('### Review-only run — `Review findings` in place of `How to test`')
        ->toContain('**A new comment on every run.** A review-only run publishes through the GitHub and JIRA helpers like any other run, with `--create`');
    expect($prSummary)->not->toContain('**One comment, updated in place.**');
    expect((string) file_get_contents($packageDir . '/skills/code-review-github/references/cr-wrapper-contract.md'))
        ->toContain('**A review-only run posts a new review too.**')
        ->toContain('**A deferred tracker report — `tracker-report: deferred`.**');
    expect((string) file_get_contents($packageDir . '/commands/_shared/orchestration/tracker-review-lenses.inc'))
        ->toContain('after the `prepare-issue-context` pre-flight has returned, `security-review` may run in parallel')
        ->toContain('as parallel tool calls in this same context, never as a subagent.');
    expect((string) file_get_contents($packageDir . '/commands/_shared/orchestration/specialized-reviews.inc'))
        ->toContain('after the `prepare-issue-context` pre-flight has returned, `security-review` may run in parallel')
        ->toContain('It still runs exactly once over the current diff, and its findings land in the one review comment of this run.');
});

test('security is the most important part of every code review', function (): void {
    $packageDir = dirname(__DIR__, 2);

    expect((string) file_get_contents($packageDir . '/rules/code-review/general.md'))
        ->toContain('## Security is the most important part of every review')
        ->toContain('Security ranks above every other check of a review, DRY included.')
        ->toContain('A `FAST`-tier run has no code review, so it has no security review either')
        ->toContain('it shortens another lens and never a security lens')
        ->toContain('In each severity list of the published review, the security findings come first.');
    expect((string) file_get_contents($packageDir . '/agents/leonardo.md'))
        ->toContain('**Security agenda (the most important part of every review');
});

test('report-code-review adds the interactive-testing result to the review report', function (): void {
    $packageDir = dirname(__DIR__, 2);

    expect(krangContractText())
        ->toContain('Then run one *Parallel CR round* with `review_only` in all four dispatch prompts.')
        ->toContain(
            'publishes the one review report, with the `splinter` view merged in and the `interactive-testing` result and the database report in it',
        );
    expect((string) file_get_contents($packageDir . '/agents/leonardo.md'))
        ->toContain('pass the `raphael` walkthrough report from the brief to the wrapper');
    expect((string) file_get_contents($packageDir . '/skills/code-review-github/references/cr-wrapper-contract.md'))
        ->toContain('Render `## Interactive testing` from the interactive testing report the caller passes');
    expect((string) file_get_contents($packageDir . '/skills/interactive-testing/SKILL.md'))
        ->toContain('A review-only caller (`/report-code-review`) fixes nothing: it requests no repair')
        ->toContain('5. Repair nothing on your own initiative.');
});

test('review-only mode splits publishing: leonardo publishes the pull-request review and april the tracker report', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $mode = (string) file_get_contents($packageDir . '/commands/_shared/orchestration/review-only-mode.inc');
    $leonardo = (string) file_get_contents($packageDir . '/agents/leonardo.md');
    $april = (string) file_get_contents($packageDir . '/agents/april.md');
    $command = (string) file_get_contents($packageDir . '/commands/report-code-review.md');

    expect($mode)
        ->toContain('a JIRA key, or a Bugsnag error URL, state `tracker-report: deferred`, so `leonardo` publishes the pull-request review only')
        ->toContain('a GitHub PR URL, a JIRA key, or a Bugsnag error URL, dispatch `april` through the Task tool')
        ->toContain('names a GitHub issue other than the source, tell `april` to publish the GitHub-shaped report on it too')
        ->toContain('`@skills/code-review-github/references/cr-wrapper-contract.md` *Linked GitHub issues*')
        ->toContain('4a. **Publish the tracker report through `april`, once, after the review is published.**')
        ->toContain('dispatch `april` through the Task tool (ledger role `april:reporting`)')
        ->toContain('`review-only` and the findings of the published review, so the tracker report carries `Review findings` in place of `How to test`')
        ->toContain('an `Assignment Compliance` block')
        ->toContain(
            'It publishes a new comment (`--create`), reads it back, and returns `Reporting done` with the link, or `Reporting done (already covered)`',
        )
        ->toContain('**The run is finished only after `april` returned one of those two states.**')
        ->toContain('ends `Blocked`')
        ->toContain('**A source that names no tracker dispatches no `april`.**')
        ->toContain('the tracker comment URL that `april` returned');
    expect($mode)->not->toContain('the tracker-matching wrapper already publishes both');

    expect($leonardo)
        ->toContain('When the dispatch carries `tracker-report: deferred`, publish the pull-request review only')
        ->toContain('leave the tracker report to `april`')
        ->toContain('Without that line, tell the wrapper to pass `review-only` and the published findings to `pr-summary`');

    expect($april)
        ->toContain('## Review-only reporting')
        ->toContain('The review carried `tracker-report: deferred`, so you publish the run\'s one tracker report.')
        ->toContain('**`Review findings` takes the place of `How to test`.**')
        ->toContain('**The evidence is the published review record, and nothing else.**')
        ->toContain(
            'Never take a finding from the `leonardo` handoff, from its *Security findings outside the assignment* field, '
            . 'or from any finding marked `do not file publicly`',
        )
        ->toContain('a comment counts as coverage only when it was posted after the review at the review URL')
        ->toContain('**A Bugsnag target.**')
        ->toContain('`skills/code-review-bugsnag/scripts/upsert-comment.sh <URL|TRIPLE> -`')
        ->toContain(
            'which a *Review-only reporting* dispatch is for its tracker report '
            . '(L1, on a Bugsnag target through `skills/code-review-bugsnag/scripts/upsert-comment.sh`)',
        )
        ->toContain('Publish with `--create`, so the comment of an earlier run stays unchanged')
        ->toContain('The handoff statuses are those of *Post-convergence reporting mode*, with the same meaning each');

    expect((string) file_get_contents($packageDir . '/skills/code-review-bugsnag/SKILL.md'))
        ->toContain('With `tracker-report: deferred`, skip this section');

    expect($command)
        ->toContain('`leonardo` publishes the technical pull-request review, and `april` publishes the non-technical tracker')
        ->toContain('report once, after the review, when the source names a tracker.');
});

test('report-code-review runs leonardo, splinter, raphael, and casey in one parallel round', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $krang = krangContractText();

    expect($krang)
        ->toContain('`leonardo ∥ splinter ∥ raphael ∥ casey (review-only) → leonardo (publish) → april (review-only reporting)`')
        ->toContain('Hold the barrier, then dispatch `leonardo` with `publish: now` and `review_only`');
    expect((string) file_get_contents($packageDir . '/commands/_shared/orchestration/specialized-reviews.inc'))
        ->toContain('`commands/_shared/krang-workflow.inc` dispatches `casey` in every *Parallel CR round*, beside `leonardo` and `raphael`')
        ->toContain('A review-only run (`/report-code-review`) is one such round.');
    expect((string) file_get_contents($packageDir . '/agents/casey.md'))->not->toContain('--create');
});
