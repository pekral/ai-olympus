#!/usr/bin/env php
<?php

declare(strict_types = 1);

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

/**
 * @param list<string> $arguments
 * @return array{command: list<string>, previous: string, test: string}
 */
function scanArguments(array $arguments): array
{
    $options = ['--previous' => 'none', '--test' => ''];
    $index = 0;

    while (isset($arguments[$index]) && $arguments[$index] !== '--') {
        if (!array_key_exists($arguments[$index], $options) || !isset($arguments[$index + 1])) {
            usage();
        }

        $options[$arguments[$index]] = $arguments[$index + 1];
        $index += 2;
    }

    $command = array_slice($arguments, $index + 1);

    if ($options['--test'] === '' || !isset($arguments[$index]) || $command === []) {
        usage();
    }

    return ['command' => $command, 'previous' => $options['--previous'], 'test' => $options['--test']];
}

/** @param list<string> $arguments */
function runScan(array $arguments): int
{
    $scan = scanArguments($arguments);
    $listener = proxyListener('network proxy scan');

    if ($listener === null) {
        return 3;
    }

    $pipes = [];
    $process = proc_open($scan['command'], [STDIN, STDOUT, STDERR], $pipes, null, proxyEnvironment($listener['url']));

    if (!is_resource($process)) {
        fclose($listener['socket']);
        fwrite(STDERR, "network proxy scan: could not start the test command\n");

        return 3;
    }

    $served = proxyServe($listener['socket'], $process, 100_000, static function ($client): string {
        $host = proxyDestinationHost(proxyRequestLine($client));
        proxyReject($client);

        return $host;
    });
    fclose($listener['socket']);

    foreach (array_values(array_unique($served['results'])) as $host) {
        proxyReportLine($scan['test'], $host, $scan['previous']);
    }

    return proxyScanResult($served['exitCode'], $served['results'] !== []);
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

    return [PHP_BINARY, '-r', $client, $proxyFile, ...array_values($requestLines)];
}

/** @return array{report: string, status: int, url: string} */
function credentialScan(): array
{
    $proxyFile = (string) tempnam(sys_get_temp_dir(), 'ai-olympus-network-proxy-');
    $scan = proxyCapture(static fn (): int => runScan([
        '--test', 'tests/Feature/CredentialTest.php',
        '--', ...proxyClientCommand(
            $proxyFile,
            'GET http://leakuser:leakpass@api.example/v1/customers?token=leaktoken HTTP/1.1',
            'CONNECT leakuser:leakpass@vault.example:443 HTTP/1.1',
            'GET http://bad_host!/v1?token=leaktoken HTTP/1.1',
        ),
    ]));
    $url = (string) file_get_contents($proxyFile);
    unlink($proxyFile);

    return ['report' => $scan['report'], 'status' => $scan['status'], 'url' => $url];
}

/** @return list<int> */
function exitedStatuses(string $fixture): array
{
    $statuses = [];

    for ($attempt = 0; $attempt < 20; $attempt++) {
        $statuses[] = proxyCapture(static fn (): int => runScan(['--test', 'tests/Feature/ExitTest.php', '--', PHP_BINARY, $fixture]))['status'];
    }

    return $statuses;
}

function selfTest(): int
{
    $warnings = proxyCollectWarnings();
    $fixture = dirname(__DIR__, 3) . '/tests/Fixtures/test-audit-network/sync-queue-outbound.php';
    $fixtureScan = proxyCapture(static fn (): int => runScan([
        '--test', 'tests/Feature/ProfileSyncTest.php',
        '--previous', 'tests/Feature/AccountTest.php',
        '--', PHP_BINARY, $fixture,
    ]));
    $cleanScan = proxyCapture(static fn (): int => runScan(['--test', 'tests/Feature/CleanTest.php', '--', PHP_BINARY, '-r', '']));
    $credentialScan = credentialScan();
    $exitedStatuses = exitedStatuses($fixture);
    restore_error_handler();

    return proxySelfTestReport([
        'absolute-form request reports only its host' => str_contains($credentialScan['report'], 'host=api.example'),
        'a child that connects and exits at once is always reported' => array_unique($exitedStatuses) === [4],
        'child receives a loopback proxy' => parse_url($credentialScan['url'], PHP_URL_HOST) === '127.0.0.1',
        'clean command has no finding' => $cleanScan['status'] === 0,
        'CONNECT request with user info reports only its host' => str_contains($credentialScan['report'], 'host=vault.example'),
        'invalid host is reported as unknown' => str_contains($credentialScan['report'], 'host=unknown'),
        'report carries no user info, password, or query' => $credentialScan['status'] === 4 && !str_contains($credentialScan['report'], 'leak'),
        'scans raise no PHP warning, suppressed or not' => $warnings->none(),
        'sync queue fixture outbound call is detected' => $fixtureScan['status'] === 4 && proxyReportHas(
            $fixtureScan['report'],
            'test=tests/Feature/ProfileSyncTest.php',
            'host=crm.invalid',
            'previous=tests/Feature/AccountTest.php',
        ),
    ]);
}

if (($argv[1] ?? null) === '--self-test') {
    exit(selfTest());
}

exit(runScan(array_values(array_slice($argv ?? [], 1))));
