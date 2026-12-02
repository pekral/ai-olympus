<?php

declare(strict_types = 1);

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * @param list<string> $paths
 * @return array{exit: int|null, error: string, arguments: list<string>}
 */
function runTestRedundancyCheck(string $report, int $toolExit = 0, array $paths = []): array
{
    $packageDir = dirname(__DIR__, 3);
    $root = sys_get_temp_dir() . '/ai-olympus-redundancy-' . bin2hex(random_bytes(6));
    mkdir($root . '/scripts', 0o700, recursive: true);
    mkdir($root . '/vendor/bin', 0o700, recursive: true);
    copy($packageDir . '/scripts/check-test-redundancy.php', $root . '/scripts/check-test-redundancy.php');
    file_put_contents($root . '/vendor/autoload.php', '<?php require ' . var_export($packageDir . '/vendor/autoload.php', return: true) . ';');
    file_put_contents($root . '/vendor/bin/test-redundancy', '<?php '
        . 'file_put_contents(dirname(__DIR__, 2) . "/arguments.json", json_encode(array_slice($argv, 1), JSON_THROW_ON_ERROR));'
        . 'fwrite(STDERR, "native diagnostic\\n"); echo ' . var_export($report, return: true) . '; exit(' . $toolExit . ');');

    try {
        $process = new Process([PHP_BINARY, $root . '/scripts/check-test-redundancy.php', ...$paths], $root);
        $process->run();
        /** @var list<string> $arguments */
        $arguments = json_decode((string) file_get_contents($root . '/arguments.json'), associative: true, flags: JSON_THROW_ON_ERROR);

        return ['exit' => $process->getExitCode(), 'error' => $process->getErrorOutput(), 'arguments' => $arguments];
    } finally {
        (new Filesystem())->remove($root);
    }
}

test('the redundancy check blocks actionable candidates and keeps review decisions', function (string $action, int $expectedExit): void {
    $report = json_encode(
        ['files' => [['file' => 'tests/ExampleTest.php', 'candidates' => [['action' => $action, 'test' => 'example']]]]],
        JSON_THROW_ON_ERROR,
    );

    $result = runTestRedundancyCheck($report);

    expect($result['exit'])->toBe($expectedExit);
})->with([
    'delete' => ['delete', 1],
    'keep' => ['keep', 0],
    'merge into a dataset' => ['merge-into-dataset', 1],
    'review' => ['review', 0],
    'review a dataset row' => ['review-dataset-row', 0],
]);

test('the redundancy check preserves a failing native run', function (): void {
    $result = runTestRedundancyCheck('{"files":[]}', toolExit: 1);

    expect($result['exit'])->toBe(1)
        ->and($result['error'])->toContain('native diagnostic')->toContain('{"files":[]}');
});

test('the redundancy check rejects unreadable reports', function (string $report, string $error): void {
    $result = runTestRedundancyCheck($report);

    expect($result['exit'])->toBe(1)
        ->and($result['error'])->toContain($error);
})->with([
    'invalid candidate' => ['{"files":[{"file":"tests/ExampleTest.php","candidates":[{}]}]}', 'Invalid test-redundancy candidate'],
    'invalid file' => ['{"files":[{}]}', 'Invalid test-redundancy file report'],
    'invalid JSON' => ['not JSON', 'Syntax error'],
    'missing files' => ['{}', 'expected files'],
]);

test('the redundancy check delegates default changed-test selection', function (): void {
    $result = runTestRedundancyCheck('{"files":[]}');

    expect($result['exit'])->toBe(0)
        ->and($result['arguments'])->toBe(['analyse', '--']);
});

test('the redundancy check passes explicit paths', function (): void {
    $result = runTestRedundancyCheck('{"files":[]}', paths: ['tests/ChangedTest.php', 'tests/A fileTest.php']);

    expect($result['exit'])->toBe(0)
        ->and($result['arguments'])->toBe(['analyse', '--', 'tests/ChangedTest.php', 'tests/A fileTest.php']);
});
