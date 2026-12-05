<?php

declare(strict_types = 1);

use Symfony\Component\Process\Process;

test('the local observer records an eligible candidate and counts a blocked review as a miss', function (): void {
    $state = sys_get_temp_dir() . '/low-risk-observation-' . bin2hex(random_bytes(6));
    $script = dirname(__DIR__, 2) . '/commands/_shared/observe-low-risk-merge.sh';
    $head = str_repeat('a', 40);
    $base = str_repeat('b', 40);

    try {
        (new Process([
            'bash', $script, 'record', '--state-dir', $state, '--pr', '772', '--head', $head,
            '--base', $base, '--candidate', 'eligible',
        ]))->mustRun();

        (new Process([
            'bash', $script, 'record', '--state-dir', $state, '--pr', '772', '--head', $head,
            '--base', $base, '--outcome', 'review-blocked', '--if-present',
        ]))->mustRun();

        (new Process([
            'bash', $script, 'record', '--state-dir', $state, '--pr', '772', '--head', str_repeat('c', 40),
            '--base', $base, '--candidate', 'eligible', '--outcome', 'merged',
        ]))->mustRun();

        $summary = (new Process(['bash', $script, 'summary', '--state-dir', $state]))->mustRun()->getOutput();

        expect(json_decode($summary, associative: true, flags: JSON_THROW_ON_ERROR))->toMatchArray([
            'candidates' => 1,
            'misses' => 1,
            'pending' => 0,
            'records' => 2,
            'unknown' => 0,
        ]);
    } finally {
        installerRemoveDirectory($state);
    }
});

test('the merge and review workflows keep observation separate from merge selection', function (): void {
    $merge = packageSource('skills/merge-github-pr/SKILL.md');
    $lowRisk = packageSource('skills/merge-github-pr/references/low-risk-path.md');
    $observation = packageSource('skills/merge-github-pr/references/low-risk-observation.md');
    $review = packageSource('commands/_shared/orchestration/process-code-review.inc');

    expect($merge)->toContain('Observe-only low-risk candidates')
        ->and($merge)->toContain('remains the only path-selection value')
        ->and($lowRisk)->toContain('low-risk-observation')
        ->and($lowRisk)->toContain('low-risk-observation.md')
        ->and($observation)->toContain('observe-low-risk-merge.sh record')
        ->and($observation)->toContain('--outcome merged')
        ->and($observation)->toContain('--outcome review-blocked')
        ->and($observation)->toContain('never changes classification')
        ->and($review)->toContain('Review seed and outcome')
        ->and($review)->toContain('never changes this loop');
});
