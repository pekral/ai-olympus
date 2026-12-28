<?php

declare(strict_types = 1);

use Pekral\AiOlympus\Installer;
use Tests\Support\StderrCapture;

function memoryHelperRoot(): string
{
    $root = installerCreateProjectRoot();
    installerWriteFile($root . '/.gitignore', ".claude/run/\n.codex/run/\n");
    exec('git -C ' . escapeshellarg($root) . ' init -q 2>&1');

    return $root;
}

function memoryHelperAdd(string $root, string $slug, string $runDirectory, string $role = 'donatello'): void
{
    installerWriteFile($root . '/' . $runDirectory . '/' . $slug . '.json', (string) json_encode([
        'added' => '2026-11-11',
        'evidence' => 'PR #9, tests/PathTest.php',
        'lesson' => 'A joined path escaped the project',
        'paths' => ['src/PathJoin.php'],
        'role' => $role,
        'rule' => 'Resolve the path and compare its prefix.',
        'slug' => $slug,
        'source' => 'https://example.test/pull/9',
        'trigger' => 'a path is joined from input',
    ]));
    $cwd = (string) getcwd();
    chdir($root);

    try {
        ob_start();
        [$exitCode] = StderrCapture::run(
            static fn (): int => Installer::run(
                ['ai-olympus', 'memory', 'add', '--entry', $runDirectory . '/' . $slug . '.json', '--run-dir', $runDirectory],
            ),
        );
        ob_end_clean();
    } finally {
        chdir($cwd);
    }

    expect($exitCode)->toBe(0);
}

/**
 * @return array{0: int, 1: string}
 */
function memoryHelperRun(string $root, string ...$arguments): array
{
    $binary = $root . '/memory-test';
    $autoload = var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', return: true);
    installerWriteFile($binary, "#!/usr/bin/env php\n<?php require $autoload; exit(Pekral\\AiOlympus\\Installer::run(\$argv));");
    chmod($binary, 0700);
    $command = 'cd ' . escapeshellarg($root) . ' && ~/.local/bin/ai-team memory-read ' . escapeshellarg(dirname(__DIR__, 2) . '/commands/_shared') . ' '
        . implode(' ', array_map('escapeshellarg', $arguments)) . ' --binary ' . escapeshellarg($binary) . ' 2>&1';
    $output = [];
    $exitCode = 0;
    exec($command, $output, $exitCode);

    return [$exitCode, implode("\n", $output)];
}

test(
    'the memory read helper searches the real memory, packs the slice, records it, and refuses a dispatch with no record (issue #940)',
    function (): void {
        $root = memoryHelperRoot();
        memoryHelperAdd($root, 'unsafe-path-join', '.claude/run');
    
        [$refusedExit] = memoryHelperRun($root, 'require', '--phase', 'implementation', '--brief', '.claude/run/t.md', '--role', 'donatello');
        [$readExit, $record] = memoryHelperRun(
            $root,
            'read',
            '--phase',
            'implementation',
            '--brief',
            '.claude/run/t.md',
            '--role',
            'donatello',
            '--path',
            'src/PathJoin.php',
        );
        [$requireExit] = memoryHelperRun($root, 'require', '--phase', 'implementation', '--brief', '.claude/run/t.md', '--role', 'donatello');
        [$offerExit] = memoryHelperRun($root, 'offer', '--phase', 'implementation', '--brief', '.claude/run/t.md', '--role', 'donatello');
        $slice = (string) file_get_contents($root . '/.claude/run/t.memory-read-donatello-implementation-initial.md');
        $stats = memoryHelperStats($root, '.claude/run');
    
        expect($refusedExit)->toBe(3)
            ->and($readExit)->toBe(0)
            ->and($record)->toContain('"status":"matched"')->toContain('"slugs":["unsafe-path-join"]')
            ->and($requireExit)->toBe(0)
            ->and($offerExit)->toBe(0)
            ->and($slice)->toContain("## Project memory — donatello\nKnown pitfalls to check:\n")->toContain('Source slugs: unsafe-path-join')
            ->and($stats)->toContain('"offered":1,"slug":"unsafe-path-join"')
            ->and(glob($root . '/.claude/run/*.{request,candidates,package}.json', GLOB_BRACE))->toBe([]);
    
        installerRemoveDirectory($root);
    },
);

test('the memory read helper fails open and keeps its record under Codex when the memory has no match (issue #940)', function (): void {
    $root = memoryHelperRoot();

    [$exitCode, $record] = memoryHelperRun(
        $root,
        'read',
        '--phase',
        'review',
        '--brief',
        '.codex/run/t.md',
        '--role',
        'leonardo',
        '--path',
        'src/Other.php',
    );
    [$requireExit] = memoryHelperRun($root, 'require', '--phase', 'review', '--brief', '.codex/run/t.md', '--role', 'leonardo');

    expect($exitCode)->toBe(0)
        ->and($record)->toContain('"status":"none"')
        ->and($requireExit)->toBe(0)
        ->and(is_file($root . '/.codex/run/t.memory-reads'))->toBeTrue()
        ->and(is_file($root . '/.claude/run/t.memory-reads'))->toBeFalse();

    installerRemoveDirectory($root);
});

function memoryHelperStats(string $root, string $runDirectory): string
{
    $cwd = (string) getcwd();
    chdir($root);

    try {
        ob_start();
        StderrCapture::run(static fn (): int => Installer::run(['ai-olympus', 'memory', 'stats', '--run-dir', $runDirectory]));
        $output = (string) ob_get_clean();
    } finally {
        chdir($cwd);
    }

    return $output;
}

/**
 * @return array{0: int, 1: string}
 */
function memoryHelperShell(string $root, string $script, string ...$arguments): array
{
    $shared = dirname(__DIR__, 2) . '/commands/_shared';
    $entry = $script === 'memory-read'
        ? '~/.local/bin/ai-team memory-read ' . escapeshellarg($shared)
        : 'bash ' . escapeshellarg($shared . '/' . $script);
    $command = 'cd ' . escapeshellarg($root) . ' && ' . $entry . ' '
        . implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1';
    $output = [];
    $exitCode = 0;
    exec($command, $output, $exitCode);

    return [$exitCode, implode("\n", $output)];
}

test('a lesson that reached its dispatch is reported as offered when the offer statistics write fails (issue #940)', function (): void {
    $root = memoryHelperRoot();
    memoryHelperAdd($root, 'unsafe-path-join', '.claude/run');
    $read = ['--phase', 'critical', '--key', 'r1', '--brief', '.claude/run/t.md', '--role', 'donatello'];

    memoryHelperRun($root, 'read', ...[...$read, '--path', 'src/PathJoin.php']);
    [$offerExit] = memoryHelperShell($root, 'memory-read', 'offer', ...[...$read, '--binary', $root . '/missing-binary']);
    [, $report] = memoryHelperShell($root, 'memory-read', 'report', '--brief', '.claude/run/t.md');

    expect($offerExit)->toBe(0)
        ->and($report)->toBe(
            'critical/r1 donatello: matched; paths 1 (src/PathJoin.php); offered unsafe-path-join (offer statistics not recorded)',
        );

    installerRemoveDirectory($root);
});

test('a search that runs after its dispatch is recorded late, reported late, and never offered (issue #940)', function (): void {
    $root = memoryHelperRoot();
    memoryHelperAdd($root, 'unsafe-path-join', '.claude/run');
    installerWriteFile($root . '/.claude/run/t.dispatches', "donatello:fix|abc|2|dispatched|2026-12-18T10:00:00Z\n");
    $critical = ['--phase', 'critical', '--key', 'r2', '--brief', '.claude/run/t.md', '--role', 'donatello'];

    [$readExit, $record] = memoryHelperRun($root, 'read', ...[...$critical, '--path', 'src/PathJoin.php']);
    [$offerExit] = memoryHelperRun($root, 'offer', ...$critical);
    [, $report] = memoryHelperShell($root, 'memory-read', 'report', '--brief', '.claude/run/t.md');

    expect($readExit)->toBe(0)
        ->and($record)->toContain('"status":"matched"')->toContain('"late":true')
        ->and($offerExit)->toBe(0)
        ->and(memoryHelperStats($root, '.claude/run'))->toContain('"offered":0,"slug":"unsafe-path-join"')
        ->and($report)->toBe(
            'critical/r2 donatello: matched; paths 1 (src/PathJoin.php); matched unsafe-path-join, not offered; late: searched after its dispatch',
        );

    installerRemoveDirectory($root);
});

test('a first-round search after the collect dispatch of the review is recorded late and never offered (issue #940)', function (): void {
    $root = memoryHelperRoot();
    memoryHelperAdd($root, 'unsafe-path-join', '.claude/run', 'leonardo');
    installerWriteFile($root . '/.claude/run/t.dispatches', "leonardo:collect|abc|1|dispatched|2026-12-18T10:00:00Z\n");
    $review = ['--phase', 'review', '--key', 'round1', '--brief', '.claude/run/t.md', '--role', 'leonardo'];

    [, $record] = memoryHelperRun($root, 'read', ...[...$review, '--path', 'src/PathJoin.php']);
    memoryHelperRun($root, 'offer', ...$review);
    [, $report] = memoryHelperShell($root, 'memory-read', 'report', '--brief', '.claude/run/t.md');

    expect($record)->toContain('"status":"matched"')->toContain('"late":true')
        ->and(memoryHelperStats($root, '.claude/run'))->toContain('"offered":0,"slug":"unsafe-path-join"')
        ->and($report)->toBe(
            'review/round1 leonardo: matched; paths 1 (src/PathJoin.php); matched unsafe-path-join, not offered; late: searched after its dispatch',
        );

    installerRemoveDirectory($root);
});

test('the round check owes no search for a loop state an earlier run left, and owes the fix search this run dispatched (issue #940)', function (): void {
    $root = memoryHelperRoot();
    $head = str_repeat('1', 40);
    $earlierHead = str_repeat('2', 40);
    $state = '.claude/run/state.json';
    $verify = ['--verify-heads', $head, $head, $head, 'skip', '', '.claude/run/t.md', $state];
    installerWriteFile($root . '/' . $state, (string) json_encode(['iteration' => 2, 'revision' => $earlierHead, 'findings' => [
        ['finding_id' => 'r-a', 'severity' => 'critical', 'status' => 'confirmed'],
        ['finding_id' => 'r-b', 'severity' => 'medium', 'status' => 'new'],
    ],
    ]));

    [$resumedExit, $resumed] = memoryHelperShell($root, 'review-dispatch.sh', ...$verify);
    installerWriteFile($root . '/.claude/run/t.dispatches', "donatello:fix|{$earlierHead}|2|dispatched|2026-12-18T10:00:00Z\n");
    [$fixedExit, $fixed] = memoryHelperShell($root, 'review-dispatch.sh', ...$verify);

    expect($resumedExit)->toBe(0)
        ->and($resumed)->toBe('verified-head=' . $head)
        ->and($fixedExit)->toBe(3)
        ->and($fixed)->toEndWith('blocked=no code-review memory search is recorded for the fix of the Critical findings of round 2');

    installerRemoveDirectory($root);
});
