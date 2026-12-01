<?php

declare(strict_types = 1);

/**
 * Issue #738: a rebase decides by its conflict, not by the diff fingerprint, whether a pull request
 * gets a new code-review round. The rule has one owner, and every place that rebases points to it.
 */
function rebaseConflictRule(): string
{
    $rounds = packageSource('rules/code-review/review-rounds.md');
    $start = strpos($rounds, '### A rebase decides by its conflict (issue #738)');

    expect($start)->not->toBeFalse();

    return substr($rounds, (int) $start);
}

test('the rule carries a review across a rebase without a conflict and reopens it after a resolved conflict', function (): void {
    $rule = rebaseConflictRule();

    expect($rule)
        ->toContain('`Rebase conflict: none` or `Rebase conflict: resolved`')
        ->toContain('whatever the new fingerprint is')
        ->toContain('`CR skipped — rebase without conflict, verdict carried from <old head> to <new head>`')
        ->toContain('It reviews at least the places the conflict resolution changed')
        ->toContain('A missing, unreadable, or unclear record counts as `resolved`.')
        ->toContain('The pull request is reviewed as before.')
        ->toContain('CI and the pre-merge quality gate run on the new head in every case');
});

test('the carried verdict is republished as a record for the new head so the merge gate accepts it', function (): void {
    $rule = rebaseConflictRule();

    expect($rule)
        ->toContain('a `publish: now` run of `leonardo`')
        ->toContain('`Review scope: carried over from <old head> — rebase without conflict`')
        ->toContain('republishes the counts and findings of the carried report unchanged');
});

test('every place that rebases points to the one rule', function (string $path): void {
    expect(packageSource($path))
        ->toContain('A rebase decides by its conflict (issue #738)');
})->with([
    'preparing a pull request for merge' => ['commands/_shared/orchestration/verify-merge-readiness.inc'],
    'the batch rebase and the merge loop' => ['commands/_shared/orchestration/batch-preparation.inc'],
    'the keyed verdict' => ['rules/code-review/review-process.md'],
    'the merge gate' => ['rules/git/pull-requests.md'],
    'the merge request' => ['commands/_shared/orchestration/merge-request.inc'],
    'the pull-request rebase of the review loop' => ['commands/_shared/orchestration/process-code-review.inc'],
    'the push of a rebased branch' => ['skills/resolve-issue/references/quality-gates.md'],
    'the wrapper contract' => ['skills/code-review-github/references/cr-wrapper-contract.md'],
]);

test('the batch merge loop decides the review by the conflict record, and the update on the server records no conflict', function (): void {
    $batch = packageSource('commands/_shared/orchestration/batch-preparation.inc');

    expect($batch)
        ->toContain('the rebase had no conflict: the root session records `Rebase conflict: none`')
        ->toContain('It hands back `Rebase conflict: resolved` and the files it resolved')
        ->toContain('decide the review by the `Rebase conflict:` record of step 1')
        ->toContain('A record that is missing or unclear counts as `resolved`.')
        ->toContain('CI and the gate run on the new head in every case.');
});

test('the preparation step reads the conflict record before the fingerprint comparison', function (): void {
    $readiness = packageSource('commands/_shared/orchestration/verify-merge-readiness.inc');
    $recordAt = strpos($readiness, 'the `Rebase conflict:` record decides first');
    $comparisonAt = strpos($readiness, 'When the fingerprints match, the effective PR diff is content-identical.');

    expect($recordAt)->not->toBeFalse()
        ->and($comparisonAt)->not->toBeFalse()
        ->and($recordAt)->toBeLessThan($comparisonAt)
        ->and($readiness)->toContain('`resolved`, or a missing record, starts a round over at least the resolved files.');
});
