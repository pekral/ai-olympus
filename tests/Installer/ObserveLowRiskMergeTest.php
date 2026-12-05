<?php

declare(strict_types = 1);

use Symfony\Component\Process\Process;

function observeLowRiskMergeScript(): string
{
    return dirname(__DIR__, 2) . '/commands/_shared/observe-low-risk-merge.sh';
}

/**
 * @param list<string> $arguments
 * @param array<string, string|\Stringable|false>|null $environment
 */
function observeLowRiskMergeProcess(array $arguments, ?array $environment = null): Process
{
    return new Process([
        '/bin/bash', observeLowRiskMergeScript(), ...$arguments,
    ], env: $environment);
}

/**
 * @param list<string> $arguments
 */
function observeLowRiskMergeRecord(string $state, array $arguments): void
{
    observeLowRiskMergeProcess([
        'record', '--state-dir', $state, ...$arguments,
    ])->mustRun();
}

/**
 * @return array<string, mixed>
 */
function observeLowRiskMergeSummary(string $state): array
{
    $output = observeLowRiskMergeProcess([
        'summary', '--state-dir', $state,
    ])->mustRun()->getOutput();

    $summary = json_decode($output, associative: true, flags: JSON_THROW_ON_ERROR);

    assert(is_array($summary));

    /** @var array<string, mixed> $summary */
    return $summary;
}

test('the local observer records an eligible candidate and counts a qualifying blocked review as a miss', function (): void {
    $state = sys_get_temp_dir() . '/low-risk-observation-' . bin2hex(random_bytes(6));
    $head = str_repeat('a', 40);
    $base = str_repeat('b', 40);

    try {
        observeLowRiskMergeRecord($state, [
            '--repository', 'pekral/ai-olympus', '--pr', '772', '--head', $head,
            '--base', $base, '--candidate', 'eligible',
        ]);
        observeLowRiskMergeRecord($state, [
            '--repository', 'pekral/ai-olympus', '--pr', '772', '--head', $head,
            '--base', $base, '--outcome', 'review-blocked', '--if-present',
        ]);

        expect(observeLowRiskMergeSummary($state))->toMatchArray([
            'candidates' => 1,
            'misses' => 1,
            'pending' => 0,
            'records' => 1,
            'unknown' => 0,
        ]);
    } finally {
        installerRemoveDirectory($state);
    }
});

test('the observer counts partial revision observations separately as unknown', function (): void {
    $state = sys_get_temp_dir() . '/low-risk-observation-' . bin2hex(random_bytes(6));
    $head = str_repeat('a', 40);
    $base = str_repeat('b', 40);

    try {
        observeLowRiskMergeRecord($state, [
            '--repository', 'pekral/ai-olympus', '--pr', '772', '--head', $head,
            '--candidate', 'unknown',
        ]);
        observeLowRiskMergeRecord($state, [
            '--repository', 'pekral/ai-olympus', '--pr', '772', '--base', $base,
            '--candidate', 'unknown',
        ]);

        expect(observeLowRiskMergeSummary($state))->toMatchArray([
            'candidates' => 0,
            'misses' => 0,
            'pending' => 1,
            'records' => 2,
            'unknown' => 1,
        ]);
    } finally {
        installerRemoveDirectory($state);
    }
});

test('the observer keeps distinct base observations and isolates repositories', function (): void {
    $state = sys_get_temp_dir() . '/low-risk-observation-' . bin2hex(random_bytes(6));
    $head = str_repeat('a', 40);
    $firstBase = str_repeat('b', 40);
    $secondBase = str_repeat('c', 40);

    try {
        observeLowRiskMergeRecord($state, [
            '--repository', 'Pekral/AI-Olympus', '--pr', '7', '--head', $head,
            '--base', $firstBase, '--candidate', 'eligible',
        ]);
        observeLowRiskMergeRecord($state, [
            '--repository', 'pekral/ai-olympus', '--pr', '7', '--head', $head,
            '--base', $secondBase, '--candidate', 'eligible', '--outcome', 'merged',
        ]);
        observeLowRiskMergeRecord($state, [
            '--repository', 'other/ai-olympus', '--pr', '7', '--head', $head,
            '--base', $firstBase, '--candidate', 'eligible', '--outcome', 'review-blocked',
        ]);

        expect(observeLowRiskMergeSummary($state))->toMatchArray([
            'candidates' => 2,
            'misses' => 1,
            'pending' => 1,
            'records' => 3,
            'unknown' => 0,
        ]);
    } finally {
        installerRemoveDirectory($state);
    }
});

test('the observer does not backfill an unobserved historical pull request', function (): void {
    $state = sys_get_temp_dir() . '/low-risk-observation-' . bin2hex(random_bytes(6));
    $head = str_repeat('a', 40);
    $base = str_repeat('b', 40);

    try {
        $before = observeLowRiskMergeSummary($state);
        $process = observeLowRiskMergeProcess([
            'record', '--state-dir', $state, '--if-present', '--repository', 'pekral/ai-olympus',
            '--pr', '772', '--head', $head, '--base', $base, '--outcome', 'merged',
        ]);

        $process->mustRun();

        expect(json_decode($process->getOutput(), associative: true, flags: JSON_THROW_ON_ERROR))
            ->toMatchArray(['recorded' => false])
            ->and(observeLowRiskMergeSummary($state))->toMatchArray($before);
    } finally {
        installerRemoveDirectory($state);
    }
});

test('the observer persists locally without invoking a tracker command', function (): void {
    $state = sys_get_temp_dir() . '/low-risk-observation-' . bin2hex(random_bytes(6));
    $bin = $state . '-bin';
    $probe = $bin . '/tracker-probe';
    $head = str_repeat('a', 40);
    $base = str_repeat('b', 40);

    try {
        mkdir($bin, 0777, recursive: true);
        file_put_contents($bin . '/gh', "#!/usr/bin/env bash\ntouch \"$probe\"\nexit 1\n");
        chmod($bin . '/gh', 0755);

        observeLowRiskMergeProcess([
            'record', '--state-dir', $state, '--repository', 'pekral/ai-olympus', '--pr', '772',
            '--head', $head, '--base', $base, '--candidate', 'eligible',
        ], ['PATH' => $bin . ':' . getenv('PATH')])->mustRun();

        expect(is_file($probe))->toBeFalse()
            ->and(observeLowRiskMergeSummary($state))->toMatchArray(['records' => 1]);
    } finally {
        installerRemoveDirectory($state);
        installerRemoveDirectory($bin);
    }
});

test('the observer rejects malformed identifiers and symbolic-link storage without external writes', function (): void {
    $state = sys_get_temp_dir() . '/low-risk-observation-' . bin2hex(random_bytes(6));
    $outside = $state . '-outside';
    $head = str_repeat('a', 40);
    $base = str_repeat('b', 40);

    try {
        $malformed = observeLowRiskMergeProcess([
            'record', '--state-dir', $state, '--repository', 'pekral/ai-olympus', '--pr', '../772',
            '--head', $head, '--base', $base, '--candidate', 'eligible',
        ]);

        expect($malformed->run())->toBe(1)
            ->and(is_dir($state))->toBeFalse();

        $invalidHead = observeLowRiskMergeProcess([
            'record', '--state-dir', $state, '--repository', 'pekral/ai-olympus', '--pr', '772',
            '--head', '../head', '--base', $base, '--candidate', 'eligible',
        ]);

        expect($invalidHead->run())->toBe(1)
            ->and(is_dir($state))->toBeFalse();

        $missingRevisions = observeLowRiskMergeProcess([
            'record', '--state-dir', $state, '--repository', 'pekral/ai-olympus', '--pr', '772',
            '--candidate', 'unknown',
        ]);

        expect($missingRevisions->run())->toBe(1)
            ->and(is_dir($state))->toBeFalse();

        mkdir($outside, 0777, recursive: true);
        file_put_contents($outside . '/sentinel', 'unchanged');
        symlink($outside, $state);
        $linked = observeLowRiskMergeProcess([
            'record', '--state-dir', $state, '--repository', 'pekral/ai-olympus', '--pr', '772',
            '--head', $head, '--base', $base, '--candidate', 'eligible',
        ]);

        expect($linked->run())->toBe(1)
            ->and(file_get_contents($outside . '/sentinel'))->toBe('unchanged')
            ->and(is_dir($outside . '/records'))->toBeFalse();
    } finally {
        unlink($state);
        installerRemoveDirectory($state);
        installerRemoveDirectory($outside);
    }
});

test('the merge entries preserve local observation without changing review classification', function (): void {
    $merge = packageSource('skills/merge-github-pr/SKILL.md');
    $fast = packageSource('skills/merge-github-pr-fast/SKILL.md');
    $lowRisk = packageSource('skills/merge-github-pr/references/low-risk-path.md');
    $observation = packageSource('skills/merge-github-pr/references/low-risk-observation.md');
    $review = packageSource('commands/_shared/orchestration/process-code-review.inc');

    expect($merge)->toContain('Observe-only low-risk candidates')
        ->and($merge)->toContain('remains the only path-selection value')
        ->and($fast)->toContain('low-risk-observation.md')
        ->and($fast)->toContain('*Candidate* directs')
        ->and($fast)->toContain('*Merge outcome* directs')
        ->and($fast)->toContain('same `OBSERVED_BASE`')
        ->and($fast)->toContain('security, CI, or merge result')
        ->and($lowRisk)->toContain('low-risk-observation')
        ->and($observation)->toContain('--repository <owner/repo>')
        ->and($observation)->toContain('Only a Critical finding, an undeferred Moderate finding, or a security finding')
        ->and($observation)->toContain('neither summary nor outcome updates backfill it')
        ->and($observation)->toContain('never changes classification')
        ->and($review)->toContain('Review seed and outcome')
        ->and($review)->toContain('never changes this loop');
});
