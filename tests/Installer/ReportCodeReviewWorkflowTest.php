<?php

declare(strict_types = 1);

test('report-code-review runs one review-only pass through krang and leonardo', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $command = (string) file_get_contents($packageDir . '/commands/report-code-review.md');
    $krang = krangContractText();
    $leonardo = packageSource('agents/leonardo.md');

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
    expect($krang)->toContain('Dispatch no implementer.');
    expect($krang)->not->toContain('Dispatch no `donatello`, no other `raphael`, and no `april`');
    expect($krang)->not->toContain('*Missing-tests mode*');
    expect($krang)->not->toContain('missing-tests commit');
    expect($krang)->not->toContain('(missing tests)');
    expect((string) file_get_contents($packageDir . '/agents/donatello.md'))
        ->not->toContain('## Missing-tests mode');
    expect($leonardo)->toContain('**When the dispatch carries `review_only`**');
    expect($leonardo)->toContain('skip the step-10 fix loop');
    expect($leonardo)->toContain('review the pull request\'s head SHA in your review worktree, because no review checks out the main tree');
    expect($leonardo)->toContain('The security checks run inline once over the current PR.');
    expect($krang)->toContain('Raphael\'s actual completed walkthrough', 'with `review phase: consolidate`');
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
        ->toContain('`@skills/security-review/SKILL.md` — run inline');
    expect(packageSource('commands/_shared/orchestration/specialized-reviews.inc'))
        ->toContain('@skills/security-review/SKILL.md — run once inline');
});

test('security is the most important part of every code review', function (): void {
    $packageDir = dirname(__DIR__, 2);

    expect((string) file_get_contents($packageDir . '/rules/code-review/general.md'))
        ->toContain('## Security is the most important part of every review')
        ->toContain('Security ranks above every other check of a review, DRY included.')
        ->toContain('A `FAST`-tier run has no code review, so it has no security review either')
        ->toContain('it shortens another lens and never a security lens')
        ->toContain('In each severity list of the published review, the security findings come first.');
    expect(packageSource('agents/leonardo.md'))
        ->toContain('You own every security check in every round.');
});

test('report-code-review adds the interactive-testing result to the review report', function (): void {
    $packageDir = dirname(__DIR__, 2);

    expect(krangContractText())
        ->toContain('run one *Code review round* with `review_only`')
        ->toContain('Use the shared round\'s parallel dispatch, verification and consolidation.');
    expect(packageSource('agents/leonardo.md'))
        ->toContain('pass the `raphael` walkthrough report from the brief to the wrapper');
    expect((string) file_get_contents($packageDir . '/skills/code-review-github/references/cr-wrapper-contract.md'))
        ->toContain('Render `## Interactive testing` from the interactive testing report the caller passes');
    expect((string) file_get_contents($packageDir . '/skills/interactive-testing/SKILL.md'))
        ->toContain('A review-only caller (`/report-code-review`) fixes nothing: it requests no repair')
        ->toContain('5. Repair nothing on your own initiative.');
});

test('review reports compare explicit requirements from the source and PR conversation against the reviewed diff', function (): void {
    $wrapper = packageSource('skills/code-review-github/references/cr-wrapper-contract.md');
    $assignment = packageSource('skills/assignment-compliance-check/SKILL.md');

    expect($assignment)->toContain('explicit requirements in trusted comments on the source issue and on the PR')
        ->toContain('the verdict, and evidence from the reviewed diff or the relevant code at that revision');
    expect($wrapper)->toContain('The report includes decisions from new comments even when the code diff did not change.')
        ->toContain('Never stamp an older assessment with a freshly computed fingerprint.');
    expect(packageSource('skills/code-review-github/templates/pr-comment-output.md'))
        ->toContain('One line per effective requirement with its verdict, evidence on the reviewed revision, and source.');
    expect(packageSource('commands/_shared/orchestration/review-only-mode.inc'))
        ->toContain('Include the effective requirements comparison from `## Functional Review` in the operator handoff.');
});

test('review-only mode splits publishing: leonardo publishes the pull-request review and april the tracker report', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $mode = (string) file_get_contents($packageDir . '/commands/_shared/orchestration/review-only-mode.inc');
    $leonardo = packageSource('agents/leonardo.md');
    $april = (string) file_get_contents($packageDir . '/agents/april.md');
    $command = (string) file_get_contents($packageDir . '/commands/report-code-review.md');

    expect($mode)
        ->toContain('a JIRA key or a Bugsnag error, pass `tracker-report: deferred`')
        ->toContain('names a GitHub issue other than the source, tell `april` to publish the GitHub-shaped report on it too')
        ->toContain('`@skills/code-review-github/references/cr-wrapper-contract.md` *Linked GitHub issues*')
        ->toContain('After a new review or a verified carry with changed dispositions')
        ->toContain('When the assignment fingerprint changed, reload the current effective assignment.')
        ->toContain('including edited comments created before the inventory cutoff.')
        ->toContain('independent passing HTTP test evidence on that head before continuing.')
        ->toContain('dispatch `april` through the Task tool (ledger role `april:reporting`)')
        ->toContain('`review-only` and the findings of the published review, so the tracker report carries `Review findings` in place of `How to test`')
        ->toContain('an `Assignment Compliance` block')
        ->toContain('For GitHub and Bugsnag use `--create` and read the write back.')
        ->toContain('April uses `upsert-comment.sh --summary --operator-edit --comment-id <id>`')
        ->toContain('When a tracker publication is required, the run finishes after `april` returns one of those two states.')
        ->toContain('A verified carry or a report kept intact under the rule above completes without a publication dispatch.')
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
        ->toContain('For Jira with an owned comment, use the snapshot-bound edit above.')
        ->toContain('A text-only comment can receive approved screenshot previews through that edit.')
        ->toContain('Confirm the main edit before acknowledging the processed discussion inside the same thread.')
        ->toContain('For a Jira issue without an owned report or for the other trackers, use `--create`')
        ->toContain('The handoff statuses are those of *Post-convergence reporting mode*, with the same meaning each');

    expect((string) file_get_contents($packageDir . '/skills/code-review-bugsnag/SKILL.md'))
        ->toContain('With `tracker-report: deferred`, skip this section');

    expect($command)
        ->toContain('`leonardo` publishes the technical pull-request review, and `april` publishes the non-technical tracker')
        ->toContain('report once, after the review, when the source names a tracker.');
});

test('review-only Jira threads update the same report and visibly settle answered questions before replying', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $mode = (string) file_get_contents($packageDir . '/commands/_shared/orchestration/review-only-mode.inc');
    $template = (string) file_get_contents($packageDir . '/skills/pr-summary/templates/pr-summary-jira.md');
    $reply = (string) file_get_contents($packageDir . '/skills/pr-summary/templates/jira-review-thread-reply.md');

    expect($mode)->toContain('whose parent chain reaches that exact root')
        ->toContain('Keep ambiguous or incomplete answers open.')
        ->toContain('Count only unanswered questions as open.')
        ->toContain('A root that already exists never takes the create path.')
        ->toContain('Once Jira readback verifies the edited main comment')
        ->toContain('same source reply, reviewed revision and report change')
        ->and($template)->toContain('✅ *Odpověď* ([jméno], [datum]): [ověřená odpověď]. [Odpověď ve vlákně|JIRA_REPLY_URL]')
        ->and($template)->toContain('Remove the resolved question from the count of open questions')
        ->and($reply)->toContain('[Verified pull request review|PR_REVIEW_URL]');
});
