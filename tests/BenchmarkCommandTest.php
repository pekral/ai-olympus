<?php

declare(strict_types = 1);

use Pekral\AiOlympus\Installer;
use Tests\Support\StderrCapture;

/**
 * @return array{0: int, 1: string, 2: string}
 */
function benchmarkRun(string $root, string ...$arguments): array
{
    $current = (string) getcwd();
    chdir($root);

    try {
        ob_start();
        $argv = ['ai-olympus', 'bench'];

        foreach ($arguments as $argument) {
            $argv[] = $argument;
        }

        [$exitCode, $stderr] = StderrCapture::run(static fn (): int => Installer::run($argv));
        $stdout = (string) ob_get_clean();
    } finally {
        chdir($current);
    }

    return [$exitCode, $stdout, $stderr];
}

/**
 * @return array<int, string>
 */
function benchmarkRepository(?string $hiddenTest = null, bool $trackHiddenTest = false): array
{
    $root = installerCreateProjectRoot();
    mkdir($root . '/bench/tests', recursive: true);
    $hiddenTest ??= implode(PHP_EOL, [
        '<?php',
        '$state = getcwd() . \'/attempt-state\';',
        'if (is_file($state)) { exit(3); }',
        'file_put_contents($state, \'fresh\');',
        'exit(is_file(getcwd() . \'/fixed\') ? 0 : 1);',
        '',
    ]);
    file_put_contents($root . '/bench/tests/fixed.php', $hiddenTest);
    file_put_contents($root . '/.gitignore', $trackHiddenTest ? '' : "bench/tests/\n");
    file_put_contents($root . '/prompt.md', 'Make fixed exist.');
    $git = static fn (string ...$arguments): string => manifestRepositoryGit($root, ...$arguments);
    $git('init');
    $git('add', '.');
    $git('commit', '-m', 'base');
    $base = $git('rev-parse', 'HEAD');
    file_put_contents($root . '/fixed', 'yes');
    $git('add', 'fixed');
    $git('commit', '-m', 'solution');

    return [$root, $base, $git('rev-parse', 'HEAD')];
}

/**
 * @param list<array{id: string, base: string, solution: string, prompt: string, hidden_test: string}> $cases
 */
function benchmarkManifest(string $root, array $cases, ?string $approvedRef = null): string
{
    $manifest = $root . '/bench.json';
    file_put_contents($manifest, json_encode([
        'approved_ref' => $approvedRef ?? $cases[0]['solution'],
        'cases' => $cases,
        'trusted' => true,
        'version' => 1,
    ], JSON_THROW_ON_ERROR));

    return $manifest;
}

function benchmarkOutputs(string $root): void
{
    mkdir($root . '/.claude/run/bench', recursive: true);
    file_put_contents($root . '/.gitignore', ".claude/run/\n", FILE_APPEND);
}

/**
 * @return list<mixed>
 */
function benchmarkTasks(string $root): array
{
    $result = json_decode((string) file_get_contents($root . '/.claude/run/bench/tasks.json'), associative: true);

    if (!is_array($result) || !is_array($result['tasks'] ?? null)) {
        throw new RuntimeException('Benchmark task output is invalid.');
    }

    return array_values($result['tasks']);
}

/**
 * @return array{id: string, base: string, solution: string, prompt: string, hidden_test: string}
 */
function benchmarkCase(string $base, string $solution, string $hiddenTest = 'bench/tests/fixed.php'): array
{
    return [
        'base' => $base,
        'hidden_test' => $hiddenTest,
        'id' => 'fixed-file',
        'prompt' => 'Make the fixed file exist.',
        'solution' => $solution,
    ];
}

test('trusted historical task accepts a repeatable fail/pass fixture from fresh state and keeps hidden tests out of output', function (): void {
    [$root, $base, $solution] = benchmarkRepository();
    $manifest = benchmarkManifest($root, [benchmarkCase($base, $solution)]);
    benchmarkOutputs($root);

    [$exitCode, $stdout, $stderr] = benchmarkRun(
        $root,
        'validate',
        $manifest,
        '--agent-output',
        '.claude/run/bench/tasks.json',
        '--private-output',
        '.claude/run/bench/results.json',
    );

    expect($exitCode)->toBe(0);
    expect($stderr)->toBe('');
    expect(json_decode($stdout, associative: true))->toBe(
        ['agent_output' => '.claude/run/bench/tasks.json', 'private_output' => '.claude/run/bench/results.json'],
    );
    expect(json_decode((string) file_get_contents($root . '/.claude/run/bench/tasks.json'), associative: true))->toBe(
        ['version' => 1, 'tasks' => [['id' => 'fixed-file', 'prompt' => 'Make the fixed file exist.', 'base' => $base]]],
    );
    expect(json_decode((string) file_get_contents($root . '/.claude/run/bench/results.json'), associative: true))->toBe(
        ['version' => 1, 'tasks' => [['id' => 'fixed-file', 'status' => 'accepted', 'solution' => $solution, 'hidden_test' => 'bench/tests/fixed.php']]],
    );

    installerRemoveDirectory($root);
});

test('bench rejects malformed cases and unavailable hidden tests without exposing them to the task output', function (): void {
    [$root, $base, $solution] = benchmarkRepository();
    benchmarkOutputs($root);
    $manifest = $root . '/bench.json';
    file_put_contents($manifest, '}');

    [$malformedExit, , $malformedError] = benchmarkRun(
        $root,
        'validate',
        $manifest,
        '--agent-output',
        '.claude/run/bench/tasks.json',
        '--private-output',
        '.claude/run/bench/results.json',
    );
    $invalidCase = benchmarkCase($base, $solution, 'bench/tests/../fixed.php');
    file_put_contents(
        $manifest,
        json_encode(['version' => 1, 'trusted' => true, 'approved_ref' => $solution, 'cases' => [$invalidCase]], JSON_THROW_ON_ERROR),
    );

    [$caseExit, , $caseError] = benchmarkRun(
        $root,
        'validate',
        $manifest,
        '--agent-output',
        '.claude/run/bench/tasks.json',
        '--private-output',
        '.claude/run/bench/results.json',
    );
    $missingField = benchmarkCase($base, $solution);
    unset($missingField['prompt']);
    file_put_contents(
        $manifest,
        json_encode(['version' => 1, 'trusted' => true, 'approved_ref' => $solution, 'cases' => [$missingField]], JSON_THROW_ON_ERROR),
    );

    [$missingFieldExit, , $missingFieldError] = benchmarkRun(
        $root,
        'validate',
        $manifest,
        '--agent-output',
        '.claude/run/bench/tasks.json',
        '--private-output',
        '.claude/run/bench/results.json',
    );
    file_put_contents(
        $manifest,
        json_encode(['version' => 1, 'trusted' => true, 'approved_ref' => $solution, 'cases' => ['not-a-case']], JSON_THROW_ON_ERROR),
    );

    [$wrongTypeExit, , $wrongTypeError] = benchmarkRun(
        $root,
        'validate',
        $manifest,
        '--agent-output',
        '.claude/run/bench/tasks.json',
        '--private-output',
        '.claude/run/bench/results.json',
    );
    $secretCase = benchmarkCase($base, $solution);
    $secretCase['prompt'] = 'Apply revision ' . strtoupper($solution) . '.';
    file_put_contents(
        $manifest,
        json_encode(['version' => 1, 'trusted' => true, 'approved_ref' => $solution, 'cases' => [$secretCase]], JSON_THROW_ON_ERROR),
    );

    [$secretExit, , $secretError] = benchmarkRun(
        $root,
        'validate',
        $manifest,
        '--agent-output',
        '.claude/run/bench/tasks.json',
        '--private-output',
        '.claude/run/bench/results.json',
    );
    $missing = benchmarkManifest($root, [benchmarkCase($base, $solution, 'bench/tests/missing.php')]);

    [$missingExit] = benchmarkRun(
        $root,
        'validate',
        $missing,
        '--agent-output',
        '.claude/run/bench/tasks.json',
        '--private-output',
        '.claude/run/bench/results.json',
    );

    expect($malformedExit)->toBe(1);
    expect($malformedError)->toContain('trusted version 1');
    expect($caseExit)->toBe(1);
    expect($caseError)->toContain('safe id');
    expect($missingFieldExit)->toBe(1);
    expect($missingFieldError)->toContain('safe id');
    expect($wrongTypeExit)->toBe(1);
    expect($wrongTypeError)->toContain('safe id');
    expect($secretExit)->toBe(1);
    expect($secretError)->toContain('safe id');
    expect($missingExit)->toBe(0);
    expect(file_get_contents($root . '/.claude/run/bench/tasks.json'))->not->toContain('missing.php');
    expect(file_get_contents($root . '/.claude/run/bench/results.json'))->toContain('unavailable hidden test');

    installerRemoveDirectory($root);
});

test('bench rejects non-repeatable and non-discriminating hidden tests', function (): void {
    $alwaysPassing = "<?php\nexit(0);\n";
    [$passingRoot, $passingBase, $passingSolution] = benchmarkRepository($alwaysPassing);
    benchmarkOutputs($passingRoot);

    [$passingExit] = benchmarkRun(
        $passingRoot,
        'validate',
        benchmarkManifest($passingRoot, [benchmarkCase($passingBase, $passingSolution)]),
        '--agent-output',
        '.claude/run/bench/tasks.json',
        '--private-output',
        '.claude/run/bench/results.json',
    );
    $state = sys_get_temp_dir() . '/ai-olympus-bench-test-' . bin2hex(random_bytes(8));
    $unstable = "<?php\nif (is_file('{$state}')) { exit(0); }\nfile_put_contents('{$state}', 'state');\nexit(1);\n";
    [$unstableRoot, $unstableBase, $unstableSolution] = benchmarkRepository($unstable);
    benchmarkOutputs($unstableRoot);

    [$unstableExit] = benchmarkRun(
        $unstableRoot,
        'validate',
        benchmarkManifest($unstableRoot, [benchmarkCase($unstableBase, $unstableSolution)]),
        '--agent-output',
        '.claude/run/bench/tasks.json',
        '--private-output',
        '.claude/run/bench/results.json',
    );

    expect($passingExit)->toBe(0);
    expect(file_get_contents($passingRoot . '/.claude/run/bench/results.json'))->toContain('does not fail on base');
    expect($unstableExit)->toBe(0);
    expect(file_get_contents($unstableRoot . '/.claude/run/bench/results.json'))->toContain('unstable hidden test');

    unlink($state);
    installerRemoveDirectory($passingRoot);
    installerRemoveDirectory($unstableRoot);
});

test('bench requires separate ignored output files and reports an unwritable output file', function (): void {
    [$root, $base, $solution] = benchmarkRepository();
    benchmarkOutputs($root);
    $manifest = benchmarkManifest($root, [benchmarkCase($base, $solution)]);

    [$equalExit, , $equalError] = benchmarkRun(
        $root,
        'validate',
        $manifest,
        '--agent-output',
        '.claude/run/bench/tasks.json',
        '--private-output',
        '.claude/run/bench/tasks.json',
    );
    [$unsafeExit, , $unsafeError] = benchmarkRun(
        $root,
        'validate',
        $manifest,
        '--agent-output',
        'tasks.json',
        '--private-output',
        '.claude/run/bench/results.json',
    );
    mkdir($root . '/.claude/run/bench/directory.json');

    [$writeExit, , $writeError] = benchmarkRun(
        $root,
        'validate',
        $manifest,
        '--agent-output',
        '.claude/run/bench/directory.json',
        '--private-output',
        '.claude/run/bench/results.json',
    );

    expect($equalExit)->toBe(1);
    expect($equalError)->toContain('must be different files');
    expect($unsafeExit)->toBe(1);
    expect($unsafeError)->toContain('must be distinct git-ignored JSON files');
    expect($writeExit)->toBe(1);
    expect($writeError)->toContain('Cannot write benchmark output');

    installerRemoveDirectory($root);
});

test('bench keeps execution errors, unmerged fixes, private bases, aliases, and quoted manifest paths out of accepted tasks', function (): void {
    $crashingTest = "<?php\nif (is_file(getcwd() . '/fixed')) { exit(0); }\nthrow new RuntimeException('fixture failure');\n";
    [$crashingRoot, $crashingBase, $crashingSolution] = benchmarkRepository($crashingTest);
    benchmarkOutputs($crashingRoot);

    [$crashingExit] = benchmarkRun(
        $crashingRoot,
        'validate',
        benchmarkManifest($crashingRoot, [benchmarkCase($crashingBase, $crashingSolution)]),
        '--agent-output',
        '.claude/run/bench/tasks.json',
        '--private-output',
        '.claude/run/bench/results.json',
    );
    [$unmergedRoot, $unmergedBase, $unmergedSolution] = benchmarkRepository();
    benchmarkOutputs($unmergedRoot);

    [$unmergedExit] = benchmarkRun(
        $unmergedRoot,
        'validate',
        benchmarkManifest($unmergedRoot, [benchmarkCase($unmergedBase, $unmergedSolution)], $unmergedBase),
        '--agent-output',
        '.claude/run/bench/tasks.json',
        '--private-output',
        '.claude/run/bench/results.json',
    );
    [$trackedRoot, $trackedBase, $trackedSolution] = benchmarkRepository(trackHiddenTest: true);
    benchmarkOutputs($trackedRoot);

    [$trackedExit] = benchmarkRun(
        $trackedRoot,
        'validate',
        benchmarkManifest($trackedRoot, [benchmarkCase($trackedBase, $trackedSolution)]),
        '--agent-output',
        '.claude/run/bench/tasks.json',
        '--private-output',
        '.claude/run/bench/results.json',
    );
    [$aliasExit] = benchmarkRun(
        $crashingRoot,
        'validate',
        benchmarkManifest($crashingRoot, [benchmarkCase($crashingBase, $crashingSolution)]),
        '--agent-output',
        '.claude/run/bench/tasks.json',
        '--private-output',
        '.claude/run/bench/./tasks.json',
    );
    $spacedManifest = $crashingRoot . '/my tasks.json';
    rename($crashingRoot . '/bench.json', $spacedManifest);

    [$spacedExit] = benchmarkRun(
        $crashingRoot,
        'validate',
        'my tasks.json',
        '--agent-output',
        '.claude/run/bench/retry.json',
        '--private-output',
        '.claude/run/bench/retry-private.json',
    );

    expect($crashingExit)->toBe(0);
    expect(benchmarkTasks($crashingRoot))->toBe([]);
    expect($unmergedExit)->toBe(0);
    expect(benchmarkTasks($unmergedRoot))->toBe([]);
    expect($trackedExit)->toBe(0);
    expect(benchmarkTasks($trackedRoot))->toBe([]);
    expect($aliasExit)->toBe(1);
    expect($spacedExit)->toBe(0);

    installerRemoveDirectory($crashingRoot);
    installerRemoveDirectory($unmergedRoot);
    installerRemoveDirectory($trackedRoot);
});

test('bench rejects a manifest without an explicit trust declaration and explains command usage', function (): void {
    $root = installerCreateProjectRoot();
    $manifest = $root . '/bench.json';
    file_put_contents($manifest, '{"version":1,"cases":[]}');

    [$invalidExit, $invalidOutput, $invalidError] = benchmarkRun(
        $root,
        'validate',
        $manifest,
        '--agent-output',
        '.claude/run/bench/tasks.json',
        '--private-output',
        '.claude/run/bench/results.json',
    );
    [$usageExit, $usageOutput, $usageError] = benchmarkRun($root, 'validate');

    expect($invalidExit)->toBe(1);
    expect($invalidOutput)->toBe('');
    expect($invalidError)->toBe('The benchmark manifest must be a trusted version 1 JSON object with cases.' . PHP_EOL);
    expect($usageExit)->toBe(1);
    expect($usageOutput)->toBe('');
    expect($usageError)->toBe('Usage: ai-olympus bench validate <manifest.json> --agent-output <file.json> --private-output <file.json>' . PHP_EOL);

    installerRemoveDirectory($root);
});
