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
        [$exitCode, $stderr] = StderrCapture::run(static fn (): int => Installer::run(['ai-olympus', 'bench', ...$arguments]));
        $stdout = (string) ob_get_clean();
    } finally {
        chdir($current);
    }

    return [$exitCode, $stdout, $stderr];
}

/**
 * @return array<int, string>
 */
function benchmarkRepository(): array
{
    $root = installerCreateProjectRoot();
    mkdir($root . '/bench/tests', recursive: true);
    file_put_contents(
        $root . '/bench/tests/fixed.php',
        "<?php\n\$state = getcwd() . '/attempt-state';\nif (is_file(\$state)) { exit(3); }\nfile_put_contents(\$state, 'fresh');\nexit(is_file(getcwd() . '/fixed') ? 0 : 1);\n",
    );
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

test('trusted historical task accepts a repeatable fail/pass fixture from fresh state and keeps hidden tests out of output', function (): void {
    [$root, $base, $solution] = benchmarkRepository();
    $manifest = $root . '/bench.json';
    mkdir($root . '/.claude/run/bench', recursive: true);
    file_put_contents($root . '/.gitignore', ".claude/run/\n");
    file_put_contents($manifest, json_encode([
        'version' => 1,
        'trusted' => true,
        'cases' => [
            [
                'id' => 'fixed-file',
                'base' => $base,
                'solution' => $solution,
                'prompt' => 'Make the fixed file exist.',
                'hidden_test' => 'bench/tests/fixed.php',
            ],
        ],
    ], JSON_THROW_ON_ERROR));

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
