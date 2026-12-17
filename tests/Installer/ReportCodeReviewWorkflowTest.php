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

    expect($krang)->toContain('This section owns its steps. The preflight uses the scoped exception in `commands/report-code-review.md`.');
    expect($krang)->toContain('The subsequent review is read-only and uses the admitted head.');
    expect($leonardo)->toContain('which the branch checkout gate opens (`@skills/code-review/references/branch-checkout-gate.md` step 4)');
    expect($leonardo)->toContain(
        'April publishes from the verified evidence',
    );
    expect($leonardo)->not->toContain('never to pass `--create`');
    expect($leonardo)->toContain('preserving `tracker-report: deferred`');
    expect((string) file_get_contents($packageDir . '/commands/_shared/orchestration/process-code-review.inc'))
        ->toContain('the technical publication writes only the PR review');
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
    expect($krang)->toContain('A missing test remains a finding for the author of the changes.');
    expect($krang)->toContain('Dispatch no implementer.');
    expect($krang)->not->toContain('Dispatch no `donatello`, no other `raphael`, and no `april`');
    expect($krang)->not->toContain('*Missing-tests mode*');
    expect($krang)->not->toContain('missing-tests commit');
    expect($krang)->not->toContain('(missing tests)');
    expect((string) file_get_contents($packageDir . '/agents/donatello.md'))
        ->not->toContain('## Missing-tests mode');
    expect($leonardo)->toContain('**When the dispatch carries `review_only`**');
    expect($leonardo)->toContain('skip the step-10 fix loop');
    expect($leonardo)->toContain('Review the pull request\'s head SHA in the verified review checkout, because no review checks out the main tree');
    expect($leonardo)->toContain('The security checks run inline once over the current PR.');
    expect($krang)->toContain('Raphael\'s actual completed walkthrough', 'with `review phase: consolidate`');
    expect(packageSource('agents/april.md'))->toContain('Pass `pr-summary` `review-only` and the findings of the published review');
    $prSummary = (string) file_get_contents($packageDir . '/skills/pr-summary/SKILL.md');
    expect($prSummary)
        ->toContain('### Review-only run — `Review findings` in place of `How to test`')
        ->toContain('**Tracker publication follows the bound review-only decision.**');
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
    expect(packageSource('commands/_shared/orchestration/review-publication.inc'))
        ->toContain('saves the accepted scenario plan and exact-head report')
        ->toContain('Render the reconciled `## Interactive testing`')
        ->toContain('`--scenario-plan <file> --scenario-report <file>`');
    expect((string) file_get_contents($packageDir . '/skills/code-review-github/references/cr-wrapper-contract.md'))
        ->toContain('Render `## Interactive testing` from the interactive testing report the caller passes');
    expect((string) file_get_contents($packageDir . '/skills/interactive-testing/SKILL.md'))
        ->toContain('A review-only caller (`/report-code-review`) fixes nothing: it requests no repair')
        ->toContain('5. Repair nothing on your own initiative.');
});

test('review reports compare explicit requirements from the source and PR conversation against the reviewed diff', function (): void {
    $wrapper = packageSource('skills/code-review-github/references/cr-wrapper-contract.md');
    $assignment = packageSource('skills/assignment-compliance-check/SKILL.md');

    expect($assignment)->toContain(
        'establish the effective assignment using `@rules/code-review/review-process.md` *Resolve tracker decisions before evaluating the assignment*',
    )
        ->toContain('the verdict, and evidence from the reviewed diff or the relevant code at that revision');
    expect($wrapper)->toContain('The report includes decisions from new comments even when the code diff did not change.')
        ->toContain('Never stamp an older assessment with a freshly computed fingerprint.');
    expect(packageSource('skills/code-review-github/templates/pr-comment-output.md'))
        ->toContain('One line per effective requirement with its verdict, evidence on the reviewed revision, and source.');
    expect(packageSource('commands/_shared/orchestration/review-only-mode.inc'))
        ->toContain('Include the effective requirements comparison from `## Functional Review` in the operator handoff.');
});

test('review-only mode routes technical and tracker publication through April', function (): void {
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
        ->toContain('Use *Tracker report publication* to select the write for each target separately.')
        ->toContain('April uses `upsert-comment.sh --summary --operator-edit --comment-id <id> <issue> <wiki-file>`')
        ->toContain('When a tracker publication is required, the run finishes after `april` returns one of those two states.')
        ->toContain('A verified carry or a report kept intact under the rule above completes without a publication dispatch.')
        ->toContain('ends `Blocked`')
        ->toContain('**A source that names no tracker dispatches no `april`.**')
        ->toContain('the tracker comment URL that `april` returned');
    expect($mode)->not->toContain('the tracker-matching wrapper already publishes both');

    expect($leonardo)->toContain('April publishes from the verified evidence');

    expect($april)
        ->toContain('## Review-only reporting')
        ->toContain('The review carried `tracker-report: deferred`, so you publish the run\'s one tracker report.')
        ->toContain('**`Review findings` takes the place of `How to test`.**')
        ->toContain('**The evidence is the published review record, and nothing else.**')
        ->toContain(
            'Never take a finding from the `leonardo` handoff, from its *Security findings outside the assignment* field, '
            . 'or from any finding marked `do not file publicly`',
        )
        ->toContain('Apply the bound timeline decision in *Tracker report publication* when a write is required.')
        ->toContain('**A Bugsnag target.**')
        ->toContain('`skills/code-review-bugsnag/scripts/upsert-comment.sh --review-report <URL|TRIPLE> -`')
        ->toContain(
            'which a *Review-only reporting* dispatch is for its tracker report '
            . '(L1, on a Bugsnag target through `skills/code-review-bugsnag/scripts/upsert-comment.sh`)',
        )
        ->toContain('Follow the bound `report` decision')
        ->toContain('*Tracker report publication*')
        ->toContain('The handoff statuses are those of *Post-convergence reporting mode*, with the same meaning each');

    expect((string) file_get_contents($packageDir . '/skills/code-review-bugsnag/SKILL.md'))
        ->toContain('With `tracker-report: deferred`, skip this section');

    expect($command)
        ->toContain('`leonardo` verifies the findings. `april` publishes the technical pull-request review');
});

test('review-only tracker reports keep questions and verified documentation in the same report', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $mode = (string) file_get_contents($packageDir . '/commands/_shared/orchestration/review-only-mode.inc');
    $template = (string) file_get_contents($packageDir . '/skills/pr-summary/templates/pr-summary-jira.md');
    $questions = (string) file_get_contents($packageDir . '/skills/pr-summary/templates/review-questions-comment.md');

    expect($mode)->toContain('The helper starts a new report when a person commented after the latest verified report.')
        ->toContain('A top-level comment and a reply in the report thread count the same.')
        ->toContain('When `previousReportId` is set, leave that report unchanged')
        ->toContain('Keep ambiguous or incomplete answers open.')
        ->toContain('A security-relevant question stays open or becomes a finding')
        ->toContain('Preserve each carried question verbatim')
        ->toContain('operator\'s confirmation of its exact wording, confirmed recipient, and reviewed revision')
        ->toContain('When it returns `report=hold`, an existing report could not be bound safely')
        ->toContain('On `report=update`, update exactly `previousReportId`.')
        ->toContain('On GitHub pass every confirmed recipient with `--question-recipient`')
        ->toContain('A later round updates the latest verified report, unless a person commented after it.')
        ->and($template)->toContain('✅ *Odpověď* ([jméno], [d. m.]): [ověřená odpověď]. Kód to splňuje. Sloučení to neblokuje.')
        ->and($template)->toContain('Remove the resolved question from the count of open questions')
        ->and($questions)->toContain('What the documentation says', 'Who settles this question');
});

test('Jira publication consumes saved answers and accounts after the root verifies freshness', function (): void {
    $handoff = packageSource('commands/_shared/orchestration/review-publication.inc');
    $tracker = packageSource('commands/_shared/orchestration/review-only-mode.inc');
    $reporter = packageSource('agents/april.md');

    expect($handoff)->toContain('timeline decision and previous report ID and version')
        ->toContain('Save the verified answer, author and date, source reply and')
        ->toContain('Krang checks the live PR heads, assignment fingerprints, tracker comment')
        ->toContain('repeat only its affected decision or review step')
        ->and($tracker)->toContain('Reuse the verified Jira author and manifest product owner')
        ->toContain('Krang saves the original report snapshot')
        ->and($reporter)->toContain('the complete saved comment inventory approved for this destination')
        ->toContain('Use the saved prior report version, verified answers, Jira account fields and prepared snapshot.')
        ->toContain('Render each unresolved question in that report with `skills/pr-summary/templates/review-questions-comment.md`');
});
