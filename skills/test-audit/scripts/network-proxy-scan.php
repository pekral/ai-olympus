#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once __DIR__ . '/network-proxy-common.php';

/**
 * Run one test command with a loopback proxy that rejects and records outbound HTTP attempts.
 *
 * The caller supplies one test-file label, so a report identifies the test that launched the
 * client without needing to infer runner internals. The proxy never forwards a request.
 */

function usage(): never
{
    fwrite(STDERR, "Usage: network-proxy-scan.php --test <test-file> [--previous <test-file>] -- <command> [args...]\n");
    exit(2);
}

/** @param list<string> $arguments */
function runScan(array $arguments): int
{
    $test = null;
    $previous = 'none';
    $commandStart = null;

    for ($index = 0; $index < count($arguments); $index++) {
        if ($arguments[$index] === '--') {
            $commandStart = $index + 1;
            break;
        }

        if ($arguments[$index] === '--test' && isset($arguments[$index + 1])) {
            $test = $arguments[++$index];
            continue;
        }

        if ($arguments[$index] === '--previous' && isset($arguments[$index + 1])) {
            $previous = $arguments[++$index];
            continue;
        }

        usage();
    }

    if ($test === null || $test === '' || $commandStart === null || !isset($arguments[$commandStart])) {
        usage();
    }

    try {
        $listener = proxyListener();
    } catch (RuntimeException $exception) {
        fwrite(STDERR, 'network proxy scan: ' . $exception->getMessage() . "\n");

        return 3;
    }

    $pipes = [];
    $process = proc_open(array_slice($arguments, $commandStart), [STDIN, STDOUT, STDERR], $pipes, null, proxyEnvironment($listener['url']));
    if (!is_resource($process)) {
        fclose($listener['socket']);
        fwrite(STDERR, "network proxy scan: could not start the test command\n");

        return 3;
    }

    $hosts = [];
    $exitCode = proxyServe($listener['socket'], $process, 100000, function ($client) use (&$hosts): void {
        $hosts[] = proxyDestinationHost(proxyRequestLine($client));
        proxyReject($client);
    });
    fclose($listener['socket']);

    foreach (array_values(array_unique($hosts)) as $host) {
        proxyReportLine($test, $host, $previous);
    }

    return proxyScanResult($exitCode, $hosts !== []);
}

/** @return list<string> */
function proxyClientCommand(string $proxyFile, string ...$requestLines): array
{
    $client = <<<'PHP'
        file_put_contents($argv[1], (string) getenv('AI_OLYMPUS_NETWORK_PROXY'));
        $proxy = parse_url((string) getenv('AI_OLYMPUS_NETWORK_PROXY'));
        foreach (array_slice($argv, 2) as $line) {
            $socket = stream_socket_client('tcp://' . $proxy['host'] . ':' . $proxy['port']);
            fwrite($socket, $line . "\r\n\r\n");
            stream_get_contents($socket);
            fclose($socket);
        }
        PHP;

    return [PHP_BINARY, '-r', $client, $proxyFile, ...$requestLines];
}

/** @param list<string> $arguments
 * @return array{status: int, report: string}
 */
function capturedScan(array $arguments): array
{
    ob_start();
    $status = runScan($arguments);

    return ['status' => $status, 'report' => (string) ob_get_clean()];
}

function selfTest(): int
{
    $warnings = [];
    set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    });

    $fixture = dirname(__DIR__, 3) . '/tests/Fixtures/test-audit-network/sync-queue-outbound.php';
    $fixtureScan = capturedScan([
        '--test', 'tests/Feature/ProfileSyncTest.php',
        '--previous', 'tests/Feature/AccountTest.php',
        '--', PHP_BINARY, $fixture,
    ]);
    $cleanScan = capturedScan(['--test', 'tests/Feature/CleanTest.php', '--', PHP_BINARY, '-r', '']);

    $proxyFile = (string) tempnam(sys_get_temp_dir(), 'ai-olympus-network-proxy-');
    $credentialScan = capturedScan([
        '--test', 'tests/Feature/CredentialTest.php',
        '--', ...proxyClientCommand(
            $proxyFile,
            'GET http://leakuser:leakpass@api.example/v1/customers?token=leaktoken HTTP/1.1',
            'CONNECT leakuser:leakpass@vault.example:443 HTTP/1.1',
            'GET http://bad_host!/v1?token=leaktoken HTTP/1.1',
        ),
    ]);
    $proxyUrl = (string) file_get_contents($proxyFile);
    unlink($proxyFile);

    $exitedStatuses = [];
    for ($attempt = 0; $attempt < 20; $attempt++) {
        $exitedStatuses[] = capturedScan(['--test', 'tests/Feature/ExitTest.php', '--', PHP_BINARY, $fixture])['status'];
    }

    restore_error_handler();

    $checks = [
        'sync queue fixture outbound call is detected' => $fixtureScan['status'] === 4 && str_contains($fixtureScan['report'], 'test=tests/Feature/ProfileSyncTest.php') && str_contains($fixtureScan['report'], 'host=crm.invalid') && str_contains($fixtureScan['report'], 'previous=tests/Feature/AccountTest.php'),
        'clean command has no finding' => $cleanScan['status'] === 0,
        'absolute-form request reports only its host' => str_contains($credentialScan['report'], 'host=api.example'),
        'CONNECT request with user info reports only its host' => str_contains($credentialScan['report'], 'host=vault.example'),
        'invalid host is reported as unknown' => str_contains($credentialScan['report'], 'host=unknown'),
        'report carries no user info, password, or query' => $credentialScan['status'] === 4 && !str_contains($credentialScan['report'], 'leak'),
        'child receives a loopback proxy' => parse_url($proxyUrl, PHP_URL_HOST) === '127.0.0.1',
        'a child that connects and exits at once is always reported' => array_unique($exitedStatuses) === [4],
        'scans raise no PHP warning, suppressed or not' => $warnings === [],
    ];

    $failed = 0;
    foreach ($checks as $label => $passed) {
        printf("%s %s\n", $passed ? 'ok' : 'not ok', $label);
        $failed += $passed ? 0 : 1;
    }

    return $failed === 0 ? 0 : 1;
}

if (($argv[1] ?? null) === '--self-test') {
    exit(selfTest());
}

exit(runScan(array_slice($argv, 1)));
