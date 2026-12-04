<?php

declare(strict_types = 1);

use Symfony\Component\Process\Process;

test('a review has one reviewer with separately selected database and runtime work', function (string $path, string $db, string $qa): void {
    $selector = dirname(__DIR__, 2) . '/commands/_shared/review-dispatch.sh';
    $process = new Process(['bash', $selector, '--files', '-'], input: $path . "\n");
    $process->mustRun();
    $record = explode("\n", trim($process->getOutput()));

    expect($record)->toContain('reviewer=leonardo', 'database=' . $db, 'raphael=' . $qa)
        ->and(preg_grep('/^reviewer=/', $record))->toHaveCount(1)
        ->and(preg_grep('/^(round-views|casey)=/', $record))->toBeEmpty();
})->with([
    'migration' => ['database/migrations/add_index.php', 'run', 'skip'],
    'screen' => ['resources/views/index.blade.php', 'skip', 'run'],
    'unclassified' => ['src/NewArea.php', 'run', 'run'],
    'workflow' => ['commands/_shared/krang-workflow.inc', 'skip', 'skip'],
]);

test('delivery and review-only use the same single-reviewer round and bound later rounds', function (): void {
    $workflow = packageSource('commands/_shared/krang-workflow.inc');
    $round = packageSection($workflow, '## Code review round', '## Review-only mode');

    expect($workflow)->toContain('run the *Code review round*')
        ->and(packageSource('commands/_shared/orchestration/review-only-mode.inc'))->toContain('run one *Code review round*')
        ->and($round)->toContain('Send one blocking Task to `leonardo`', 'review-state.sh scope', 'current delta and unresolved findings')
        ->and($round)->toContain('full PR range', 'incomplete required check')
        ->and($round)->not->toContain('Task call to `bebop`', 'round views:', 'splinter-not-run.inc', '.view-');
});

test('one inline review covers the required lenses and preserves the merge blockers', function (): void {
    $review = packageSource('agents/leonardo.md');
    $lenses = packageSource('commands/_shared/orchestration/specialized-reviews.inc');
    $round = packageSection(packageSource('commands/_shared/krang-workflow.inc'), '## Code review round', '## Review-only mode');

    expect($lenses)->toContain('review-lenses-assignment.inc', 'review-lenses-quality.inc', 'review-lenses-tests.inc', 'review-lenses-database.inc')
        ->and($review)->toContain('S1–S3', 'security-audit', 'git-history-exposure-audit', 'laravel-public-files-audit', 'Remediation-conformance agenda')
        ->and(packageSource('commands/_shared/orchestration/review-lenses-tests.inc'))->toContain('test-integrity.sh', 'regression proof')
        ->and($round)->toContain('Critical security findings always block', 'known --state', 'deferral-required', 'security-round', 'Finalization')
        ->and(packageSource('rules/code-review/publishing-cases.md'))->toContain('Required evidence is complete for this head', 'The head has not moved');
});
