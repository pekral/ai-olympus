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

function memoryHelperAdd(string $root, string $slug, string $runDirectory): void
{
    installerWriteFile($root . '/' . $runDirectory . '/' . $slug . '.json', (string) json_encode([
        'added' => '2026-11-11',
        'evidence' => 'PR #9, tests/PathTest.php',
        'lesson' => 'A joined path escaped the project',
        'paths' => ['src/PathJoin.php'],
        'role' => 'donatello',
        'rule' => 'Resolve the path and compare its prefix.',
        'slug' => $slug,
        'source' => 'https://example.test/pull/9',
        'trigger' => 'a path is joined from input',
    ]));
    $cwd = (string) getcwd();
    chdir($root);

    try {
        ob_start();
        $exitCode = 0;
        StderrCapture::run(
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
    $helper = dirname(__DIR__, 2) . '/commands/_shared/memory-read.sh';
    $binary = dirname(__DIR__, 2) . '/bin/ai-olympus';
    $command = 'cd ' . escapeshellarg($root) . ' && bash ' . escapeshellarg($helper) . ' '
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
