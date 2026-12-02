<?php

declare(strict_types = 1);

use Symfony\Component\Process\Process;

require dirname(__DIR__) . '/vendor/autoload.php';

$root = dirname(__DIR__);
$argvValues = $_SERVER['argv'] ?? [];

if (!is_array($argvValues)) {
    fwrite(STDERR, "Invalid command arguments.\n");
    exit(1);
}

$arguments = [];

foreach ($argvValues as $argument) {
    if (!is_string($argument)) {
        fwrite(STDERR, "Invalid command argument.\n");
        exit(1);
    }

    $arguments[] = $argument;
}

$process = new Process([PHP_BINARY, $root . '/vendor/bin/test-redundancy', 'analyse', '--', ...array_slice($arguments, 1)], $root, timeout: null);
$process->run(static function (string $type, string $output): void {
    if ($type === Process::ERR) {
        fwrite(STDERR, $output);
    }
});

if (!$process->isSuccessful()) {
    fwrite(STDERR, $process->getOutput());
    exit(1);
}

try {
    $report = json_decode($process->getOutput(), associative: true, flags: JSON_THROW_ON_ERROR);

    if (!is_array($report) || !is_array($report['files'] ?? null)) {
        throw new RuntimeException('Invalid test-redundancy report: expected files.');
    }

    $blocked = false;

    foreach ($report['files'] as $file) {
        if (!is_array($file) || !is_string($file['file'] ?? null) || !is_array($file['candidates'] ?? null)) {
            throw new RuntimeException('Invalid test-redundancy file report.');
        }

        foreach ($file['candidates'] as $candidate) {
            if (!is_array($candidate) || !is_string($candidate['action'] ?? null) || !is_string($candidate['test'] ?? null)) {
                throw new RuntimeException('Invalid test-redundancy candidate.');
            }

            if (!in_array($candidate['action'], ['delete', 'merge-into-dataset'], true)) {
                continue;
            }

            fwrite(STDERR, sprintf("%s: %s > %s\n", $candidate['action'], $file['file'], $candidate['test']));
            $blocked = true;
        }
    }
} catch (JsonException | RuntimeException $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");
    exit(1);
}

if ($blocked) {
    fwrite(STDERR, "Review each candidate against its covering test, then run composer test-redundancy:verify after changing tests.\n");
    exit(1);
}

fwrite(STDOUT, "Test redundancy passed: no failing test or delete / merge-into-dataset candidate.\n");
