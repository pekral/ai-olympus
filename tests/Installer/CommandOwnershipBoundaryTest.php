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

    expect($contract)->toContain('You are a **true orchestrator**')
        ->and($contract)->toContain('dispatch `donatello`')
        ->and($contract)->toContain('`leonardo`')
        ->and(is_dir(dirname(__DIR__, 2) . '/commands/_shared/orchestration'))->toBeTrue()
        ->and(is_file(dirname(__DIR__, 2) . '/commands/_shared/plan-route.sh'))->toBeTrue();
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
            [PHP_BINARY, dirname(__DIR__, 2) . '/commands/_shared/security-delivery.php'],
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

test('the security delivery adapter compares no dates', function (): void {
    $adapter = (string) file_get_contents(dirname(__DIR__, 2) . '/commands/_shared/security-delivery.php');

    expect($adapter)->not->toContain('head_date')
        ->and($adapter)->not->toContain('delivered_date')
        ->and($adapter)->not->toContain('DateTime');
});

test('an invalid security delivery input keeps the merge closed', function (string $input): void {
    $process = new Process([PHP_BINARY, dirname(__DIR__, 2) . '/commands/_shared/security-delivery.php'], input: $input);

    expect($process->run())->toBe(3);
})->with([
    'a JSON scalar' => ['"0 Critical"'],
    'empty input' => [''],
    'not JSON' => ['not json'],
]);

test('the merge verifies the delivery parser in the same verifier call as the adapter', function (): void {
    $section = (string) strstr(packageSource('commands/_shared/security-delivery.inc'), '## Trusted executable');
    $parser = ['extract-findings.sh', 'cr-header.sh', 'finding-defs.jq', 'review-trust.jq', 'resolve-command-helper.sh'];
    $distributions = [
        'Default branch ships the package' => ['skills/_shared/', 'commands/_shared/'],
        'Installed Claude payload' => ['.claude/skills/_shared/', '.claude/command-support/_shared/'],
        'Installed Codex payload' => ['.agents/skills/_shared/', '.codex/commands/_shared/'],
    ];

    foreach ($distributions as $distribution => [$skills, $commands]) {
        $expected = [...array_map(static fn (string $file): string => $skills . $file, $parser), $commands . 'security-view.sh'];

        expect($section)->toContain(sprintf(
            '| %s | `%ssecurity-delivery.php` | `%s` | `%sverify-installed-copy.sh` |',
            $distribution,
            $commands,
            implode(' ', $expected),
            $skills,
        ));
    }

    foreach ([...array_map(static fn (string $file): string => 'skills/_shared/' . $file, $parser), 'commands/_shared/security-view.sh'] as $path) {
        expect(is_file(dirname(__DIR__, 2) . '/' . $path))->toBeTrue();
    }

    expect($section)->toContain('Apply its checks in one verifier call to the adapter path and to the parser paths')
        ->toContain('take `delivered_sha` from the `revision` value they print.')
        ->toContain('Never run a parser or an adapter that this verifier call did not verify.');
});
