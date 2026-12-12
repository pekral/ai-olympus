#!/usr/bin/env php
<?php

declare(strict_types=1);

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

    $socket = stream_socket_server('tcp://127.0.0.1:0', $errorNumber, $errorMessage);
    if ($socket === false) {
        fwrite(STDERR, "network proxy scan: could not listen on loopback: {$errorMessage}\n");
        return 3;
    }

    stream_set_blocking($socket, false);
    $address = (string) stream_socket_get_name($socket, false);
    $proxyUrl = 'http://' . $address;
    $environment = array_merge($_ENV, [
        'HTTP_PROXY' => $proxyUrl,
        'HTTPS_PROXY' => $proxyUrl,
        'http_proxy' => $proxyUrl,
        'https_proxy' => $proxyUrl,
        'NO_PROXY' => '127.0.0.1,localhost,::1',
        'no_proxy' => '127.0.0.1,localhost,::1',
        'AI_OLYMPUS_NETWORK_PROXY' => $proxyUrl,
    ]);
    $pipes = [];
    $process = proc_open(array_slice($arguments, $commandStart), [STDIN, STDOUT, STDERR], $pipes, null, $environment);
    if (!is_resource($process)) {
        fclose($socket);
        fwrite(STDERR, "network proxy scan: could not start the test command\n");
        return 3;
    }

    $hosts = [];
    do {
        $read = [$socket];
        $write = null;
        $except = null;
        stream_select($read, $write, $except, 0, 100000);
        $client = @stream_socket_accept($socket, 0);
        if ($client !== false) {
            stream_set_timeout($client, 1);
            $line = (string) fgets($client);
            if (preg_match('/^(?:CONNECT\s+([^\s:]+)(?::\d+)?|(?:GET|POST|PUT|PATCH|DELETE|HEAD|OPTIONS)\s+https?:\/\/([^\/\s:]+))/i', $line, $match) === 1) {
                $hosts[] = strtolower($match[1] !== '' ? $match[1] : $match[2]);
            } else {
                $hosts[] = 'unknown';
            }

            fwrite($client, "HTTP/1.1 502 Network audit proxy blocked this request\r\nConnection: close\r\nContent-Length: 0\r\n\r\n");
            fclose($client);
        }

        $status = proc_get_status($process);
    } while ($status['running']);

    $exitCode = $status['exitcode'];
    $closedExitCode = proc_close($process);
    if ($exitCode < 0) {
        $exitCode = $closedExitCode;
    }
    fclose($socket);

    foreach (array_values(array_unique($hosts)) as $host) {
        printf("external connection test=%s host=%s previous=%s\n", $test, $host, $previous);
    }

    if ($exitCode !== 0) {
        return $exitCode;
    }

    return $hosts === [] ? 0 : 4;
}

function selfTest(): int
{
    $fixture = dirname(__DIR__, 3) . '/tests/Fixtures/test-audit-network/sync-queue-outbound.php';
    ob_start();
    $fixtureStatus = runScan([
        '--test', 'tests/Feature/ProfileSyncTest.php',
        '--previous', 'tests/Feature/AccountTest.php',
        '--', PHP_BINARY, $fixture,
    ]);
    $report = (string) ob_get_clean();

    ob_start();
    $cleanStatus = runScan(['--test', 'tests/Feature/CleanTest.php', '--', PHP_BINARY, '-r', '']);
    ob_end_clean();

    $checks = [
        'sync queue fixture outbound call is detected' => $fixtureStatus === 4 && str_contains($report, 'test=tests/Feature/ProfileSyncTest.php') && str_contains($report, 'host=crm.invalid') && str_contains($report, 'previous=tests/Feature/AccountTest.php'),
        'clean command has no finding' => $cleanStatus === 0,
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
