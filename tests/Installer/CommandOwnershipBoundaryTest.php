<?php

declare(strict_types = 1);

use Symfony\Component\Process\Process;

test('skills contain no team-role names', function (): void {
    $roles = '/\\b(krang|donatello|leonardo|splinter|bebop|rocksteady|baxter|michelangelo|raphael|april|casey|shredder)\\b/i';
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/skills', FilesystemIterator::SKIP_DOTS));

    foreach ($files as $file) {
        if (!$file instanceof SplFileInfo || !in_array($file->getExtension(), ['md', 'sh', 'php', 'jq', 'json'], strict: true)) {
            continue;
        }

        $contents = (string) file_get_contents($file->getPathname());
        expect($contents)->not->toMatch($roles);
        expect($contents)->not->toContain('commands/_shared/krang-workflow')
            ->and($contents)->not->toContain('commands/_shared/orchestration/');
    }
});

test('commands own the roster mapping and the moved orchestration protocols', function (): void {
    $contract = packageSource('commands/_shared/krang-workflow.inc');

    expect($contract)->toContain('Dispatch specialist stages through the Task tool')
        ->and($contract)->toContain('dispatch `donatello`')
        ->and($contract)->toContain('`leonardo`')
        ->and(is_dir(dirname(__DIR__, 2) . '/commands/_shared/orchestration'))->toBeTrue()
        ->and(is_executable(TEST_AI_TEAM_BINARY))->toBeTrue();
});

test('every public command starts the command-owned root workflow', function (): void {
    $files = glob(dirname(__DIR__, 2) . '/commands/*.md');

    expect($files)->not->toBeFalse();

    foreach (is_array($files) ? $files : [] as $file) {
        expect((string) file_get_contents($file))->toMatch('/`krang` role|role.*`krang`/s');
    }
});

test(
    'a merge accepts a delegated security delivery only for the exact head SHA being merged',
    function (string $summary, array $evidence, int $expected): void {
        $process = new Process(
            [dirname(TEST_AI_TEAM_BINARY) . '/ai-review-engine', 'security-delivery'],
            input: json_encode(['summary' => $summary, ...$evidence], JSON_THROW_ON_ERROR),
        );

        expect($process->run())->toBe($expected);
    },
)->with([
    'another owner with matching SHA' => [
        '0 Critical · security: owned by review',
        ['delivered_sha' => str_repeat('b2', 20), 'head_sha' => str_repeat('b2', 20)],
        0,
    ],
    'delivered SHA with a trailing newline' => [
        '0 Critical · security: owned by leonardo',
        ['delivered_sha' => str_repeat('a1', 20) . "\n", 'head_sha' => str_repeat('a1', 20)],
        3,
    ],
    'different delivered SHA' => [
        '0 Critical · security: owned by leonardo',
        ['delivered_sha' => str_repeat('b2', 20), 'head_sha' => str_repeat('a1', 20)],
        3,
    ],
    'empty summary' => [
        '',
        ['delivered_sha' => str_repeat('a1', 20), 'head_sha' => str_repeat('a1', 20)],
        3,
    ],
    'malformed head SHA' => [
        '0 Critical · security: owned by leonardo',
        ['delivered_sha' => str_repeat('a1', 4), 'head_sha' => str_repeat('a1', 4)],
        3,
    ],
    'matching head and delivered SHA' => [
        '0 Critical · security: owned by leonardo',
        ['delivered_sha' => str_repeat('a1', 20), 'head_sha' => str_repeat('a1', 20)],
        0,
    ],
    'missing delivered SHA' => [
        '0 Critical · security: owned by leonardo',
        ['head_sha' => str_repeat('a1', 20)],
        3,
    ],
    'missing head SHA' => [
        '0 Critical · security: owned by leonardo',
        ['delivered_sha' => str_repeat('a1', 20)],
        3,
    ],
    'no delegation' => [
        '0 Critical · 0 Moderate',
        [],
        0,
    ],
    'non-hex delivered SHA' => [
        '0 Critical · security: owned by leonardo',
        ['delivered_sha' => str_repeat('g1', 20), 'head_sha' => str_repeat('a1', 20)],
        3,
    ],
    'non-string delivered SHA' => [
        '0 Critical · security: owned by leonardo',
        ['delivered_sha' => ['a1'], 'head_sha' => str_repeat('a1', 20)],
        3,
    ],
    'null delivered SHA' => [
        '0 Critical · security: owned by leonardo',
        ['delivered_sha' => null, 'head_sha' => str_repeat('a1', 20)],
        3,
    ],
    'only the former date fields' => [
        '0 Critical · security: owned by leonardo',
        ['delivered_date' => '2026-05-28T14:00:00Z', 'head_date' => '2026-05-28T12:00:00Z'],
        3,
    ],
    'short delivered SHA' => [
        '0 Critical · security: owned by leonardo',
        ['delivered_sha' => str_repeat('a1', 4), 'head_sha' => str_repeat('a1', 20)],
        3,
    ],
    'uppercase delivered SHA' => [
        '0 Critical · security: owned by leonardo',
        ['delivered_sha' => str_repeat('A1', 20), 'head_sha' => str_repeat('a1', 20)],
        3,
    ],
]);

test('matching delivery dates cannot authorize a different revision', function (): void {
    $record = [
        'summary' => 'security: owned by leonardo',
        'head_sha' => str_repeat('a', 40),
        'delivered_sha' => str_repeat('b', 40),
        'head_date' => '2025-01-01',
        'delivered_date' => '2025-01-01',
    ];
    $process = new Process([dirname(TEST_AI_TEAM_BINARY) . '/ai-review-engine', 'security-delivery'], input: json_encode($record, JSON_THROW_ON_ERROR));

    expect($process->run())->toBe(3);
});

test('an invalid security delivery input keeps the merge closed', function (string $input): void {
    $process = new Process([dirname(TEST_AI_TEAM_BINARY) . '/ai-review-engine', 'security-delivery'], input: $input);

    expect($process->run())->toBe(3);
})->with([
    'a JSON scalar' => ['"0 Critical"'],
    'empty input' => [''],
    'not JSON' => ['not json'],
]);

test('the merge uses the loaded delivery parser and adapter after API access verification', function (): void {
    $section = (string) strstr(packageSource('commands/_shared/security-delivery.inc'), '## Trusted executable');

    expect($section)->toContain('Reuse the successful API access result')
        ->toContain('~/.local/bin/ai-review-engine security-delivery')
        ->toContain('~/.local/bin/ai-review-engine extract-findings')
        ->toContain('~/.local/bin/ai-review-engine review-meta review')
        ->toContain('take `delivered_sha` from its `revision` value.')
        ->toContain('A missing helper, unreadable report, or failed operation blocks the merge.');
});
