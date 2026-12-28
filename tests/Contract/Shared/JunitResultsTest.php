<?php

declare(strict_types = 1);

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * @param array<int|string, string> $arguments
 * @return array{exit: int|null, lines: list<string>, error: string}
 */
function runJunitResults(array $arguments): array
{
    $packageDir = dirname(__DIR__, 3);
    $process = new Process([dirname(TEST_AI_TEAM_BINARY) . '/ai-test-checks', 'junit', ...array_values($arguments)], $packageDir);
    $process->run();
    $output = rtrim($process->getOutput(), "\n");

    return ['exit' => $process->getExitCode(), 'lines' => $output === '' ? [] : explode("\n", $output), 'error' => $process->getErrorOutput()];
}

test('a real Pest run names each test as the report reader reads it', function (): void {
    $packageDir = dirname(__DIR__, 3);
    $report = sys_get_temp_dir() . '/ai-olympus-junit-' . bin2hex(random_bytes(6)) . '.xml';
    $pest = new Process(['vendor/bin/pest', 'tests/Fixtures/junit-probe/RegressionProbe.php', '--no-coverage', '--log-junit', $report], $packageDir);
    $pest->run();

    $result = runJunitResults(['--root', $packageDir, $report]);

    (new Filesystem())->remove($report);

    expect($pest->getExitCode())->toBe(1)
        ->and(array_map(static fn (string $line): string => implode("\t", array_slice(explode("\t", $line), 0, 3)), $result['lines']))->toBe([
            "failed\ttests/Fixtures/junit-probe/RegressionProbe.php\tit is red",
            "passed\ttests/Fixtures/junit-probe/RegressionProbe.php\tstays green",
        ]);
});
