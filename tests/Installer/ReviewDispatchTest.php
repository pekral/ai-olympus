<?php

declare(strict_types = 1);

test('delivery and review-only use the same single-reviewer round and bound later rounds', function (): void {
    $workflow = packageSource('commands/_shared/krang-workflow.inc');
    $round = packageSection($workflow, '## Code review round', '## Review-only mode');

    expect($workflow)->toContain('run the *Code review round*')
        ->and(packageSource('commands/_shared/orchestration/review-only-mode.inc'))->toContain('run one *Code review round*')
        ->and($round)->toContain('Start `leonardo` with `review phase: collect`', 'review-state.sh scope', 'current delta and unresolved findings')
        ->and($round)->toContain('full PR range', 'incomplete required check')
        ->and($round)->not->toContain('Task call to `bebop`', 'round views:', 'splinter-not-run.inc', '.view-');
});

test('Krang settles assignment compliance for the same head after technical and walkthrough evidence', function (): void {
    $round = packageSection(packageSource('commands/_shared/krang-workflow.inc'), '## Code review round', '## Review-only mode');
    $assignment = packageSource('commands/_shared/orchestration/review-lenses-assignment.inc');
    $reviewer = packageSource('agents/leonardo.md');

    expect($round)->toMatch('/Apply .*Krang.*assignment review.*before technical collection.*Start `leonardo` with `review phase: collect`/s')
        ->and($round)->toMatch(
            '/Before accepting the results, recheck the captured assignment fingerprint.*'
            . 'Settle the assignment verdict.*`review phase: consolidate`, the bound assignment result/s',
        )
        ->and($round)->not->toContain('`shredder`')
        ->and($assignment)->toContain('base, head, diff fingerprint, round, and assignment revision and fingerprint')
        ->and($assignment)->toContain('A failed, missing, stale or incomplete required result prevents a clean verdict')
        ->and($reviewer)->toContain('review-lenses-quality.inc', 'without running the assignment gates, recording convergence or publishing');
});

test('JIRA reporting for a fresh round waits for verified review and QA from the same head', function (): void {
    $workflow = packageSource('commands/_shared/krang-workflow.inc');
    $round = packageSection($workflow, '## Code review round', '## Review-only mode');
    $reviewOnly = packageSource('commands/_shared/orchestration/review-only-mode.inc');
    $merge = packageSource('commands/_shared/orchestration/verify-merge-readiness.inc');
    $april = packageSource('agents/april.md');
    $draft = packageSection($april, '## Review report draft mode', '## Merge-preparation draft mode');

    expect($round)->toContain('`raphael` when the selector says `raphael=run`', '`april` in *Review report draft mode*')
        ->toMatch('/After the join.*verify-heads.*Consolidate once/s')
        ->and($workflow)->toContain('Apply *Code review round* step 3\'s JIRA check')
        ->and($reviewOnly)->toContain('A blocked or stale required result prevents the report dispatch.')
        ->and($merge)->toContain('Krang drives the shared *Code review round*', 'pass its verified review head to April')
        ->and($draft)->toContain('This mode writes no external comment and deletes nothing.')
        ->and($april)->toContain('A missing, conflicting or mismatched binding blocks the write.');
});

test('one inline review covers the required lenses and preserves the merge blockers', function (): void {
    $review = packageSource('agents/leonardo.md');
    $lenses = packageSource('commands/_shared/orchestration/specialized-reviews.inc');
    $round = packageSection(packageSource('commands/_shared/krang-workflow.inc'), '## Code review round', '## Review-only mode');

    expect($lenses)->toContain('review-lenses-assignment.inc', 'review-lenses-quality.inc', 'review-lenses-tests.inc', 'review-lenses-database.inc')
        ->and($review)->toContain('S1–S3', 'security-audit', 'git-history-exposure-audit', 'laravel-public-files-audit', 'Remediation-conformance agenda')
        ->and(packageSource('commands/_shared/orchestration/review-lenses-tests.inc'))->toContain('~/.local/bin/ai-test-checks', 'regression proof')
        ->and($round)->toContain('Critical security findings always block', 'known --state', 'deferral-required', 'security-round', 'Finalization')
        ->and(packageSource('rules/code-review/publishing-cases.md'))->toContain('Required evidence is complete for this head', 'The head has not moved');
});

test('direct review carries the inline security origin and reuses the validated inputs at checkout', function (): void {
    foreach (['skills/code-review/templates/review-output.md', 'skills/code-review-github/templates/pr-comment-output.md'] as $path) {
        expect(packageSource($path))->toContain('canonical inline origin', 'explicitly delegated');
    }

    expect(packageSource('commands/_shared/security-delivery.inc'))->toContain('canonical inline origin `leonardo-security`');
    expect(packageSource('commands/_shared/orchestration/merge-request.inc'))->toContain('A focused record requires evidence for every applicable check');
    expect(packageSource('skills/code-review-github/SKILL.md'))->toContain('runs the defensive security checks inline on the same head');
    expect(packageSource('skills/code-review/references/branch-checkout-gate.md'))->toContain('jq -er \'.headRefName\'');
    expect(packageSource('skills/code-review-github/references/cr-wrapper-contract.md'))->toContain(
        'same repository, PR, base, head and diff fingerprint',
    );
});

test('review checks share the verified checkout with the walkthrough and wait for its frontend build', function (): void {
    $concurrency = packageSource('rules/compound-engineering/concurrency.md');
    $round = packageSection(packageSource('commands/_shared/krang-workflow.inc'), '## Code review round', '## Review-only mode');
    $reviewOnly = packageSource('commands/_shared/orchestration/review-only-mode.inc');

    expect($concurrency)
        ->toContain('Only the write-lock owner opens, switches, restores or removes the shared checkout.')
        ->toContain('Verify the checkout path and its exact head before dispatch and again before accepting either result.')
        ->toContain('Start coverage only after a successful frontend build')
        ->toContain('Run the compatible checks and the interactive walkthrough concurrently')
        ->toContain('Keep checks that share mutable test services serial.');
    expect(packageSource('rules/code-review/review-process.md'))
        ->toContain('Build before local coverage on a frontend change.')
        ->toContain('On `ci`, record the check link and head and run no local coverage.')
        ->toContain('If the GitHub Actions billing exception is confirmed, keep the existing local procedure and merge gate.');
    expect($concurrency)
        ->toContain('Start coverage verification and the applicable static public-files audit with the interactive walkthrough, before the join.')
        ->toContain('run local coverage after the walkthrough join');
    expect($round)->toContain('Shared checkout for review and interactive testing');
    expect($reviewOnly)->not->toContain('Only after the join may Leonardo run the changed-line coverage check');
});
