<?php

declare(strict_types=1);

/** @return array{socket: resource, url: string}|null */
function proxyListener(string $messagePrefix): ?array
{
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errorNumber, $errorMessage);
    if ($socket === false) {
        fwrite(STDERR, "{$messagePrefix}: could not listen on loopback: {$errorMessage}\n");

        return null;
    }

    $address = stream_socket_get_name($socket, false);
    if ($address === false) {
        fclose($socket);
        fwrite(STDERR, "{$messagePrefix}: could not read loopback listener address\n");

        return null;
    }

    stream_set_blocking($socket, false);

    return ['socket' => $socket, 'url' => 'http://' . $address];
}

/**
 * @param array<string, string> $extra
 * @return array<string, string>
 */
function proxyEnvironment(string $proxyUrl, array $extra = []): array
{
    $inherited = getenv();

    return array_merge(is_array($inherited) ? $inherited : [], [
        'HTTP_PROXY' => $proxyUrl,
        'HTTPS_PROXY' => $proxyUrl,
        'http_proxy' => $proxyUrl,
        'https_proxy' => $proxyUrl,
        'NO_PROXY' => '127.0.0.1,localhost,::1',
        'no_proxy' => '127.0.0.1,localhost,::1',
        'AI_OLYMPUS_NETWORK_PROXY' => $proxyUrl,
    ], $extra);
}

function proxyDestinationHost(string $line): string
{
    if (preg_match('/^([A-Z]+)\s+(\S+)/i', $line, $match) !== 1) {
        return 'unknown';
    }

    $target = $match[2];
    $parsed = strtoupper($match[1]) === 'CONNECT'
        ? parse_url('http://' . $target)
        : parse_url($target);

    if ($parsed === false || !is_string($parsed['host'] ?? null)) {
        return 'unknown';
    }

    $host = strtolower($parsed['host']);

    return filter_var($host, FILTER_VALIDATE_IP) !== false || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false
        ? $host
        : 'unknown';
}

/**
 * @param resource $listener
 * @return resource|null
 */
function proxyAcceptReady($listener, int $waitMicroseconds)
{
    $read = [$listener];
    $write = null;
    $except = null;
    $ready = stream_select($read, $write, $except, 0, $waitMicroseconds);
    if ($ready === false || $ready < 1) {
        return null;
    }

    $client = stream_socket_accept($listener, 0);

    return $client === false ? null : $client;
}

/** @param resource $client */
function proxyRequestLine($client): string
{
    stream_set_blocking($client, true);
    stream_set_timeout($client, 1);

    return (string) fgets($client);
}

/** @param resource $client */
function proxyReject($client): void
{
    fwrite($client, "HTTP/1.1 502 Network audit proxy blocked this request\r\nConnection: close\r\nContent-Length: 0\r\n\r\n");
    fclose($client);
}

/**
 * @param resource $listener
 * @param resource $process
 * @param callable(resource): void $handle
 * @param callable(): void|null $tick
 */
function proxyServe($listener, $process, int $waitMicroseconds, callable $handle, ?callable $tick = null): int
{
    do {
        $status = proc_get_status($process);
        if ($tick !== null) {
            $tick();
        }

        $wait = $status['running'] ? $waitMicroseconds : 0;
        while (($client = proxyAcceptReady($listener, $wait)) !== null) {
            $handle($client);
            $wait = 0;
        }
    } while ($status['running']);

    $closedExitCode = proc_close($process);

    return $status['exitcode'] < 0 ? $closedExitCode : $status['exitcode'];
}

function proxyScanResult(int $exitCode, bool $recorded): int
{
    if ($exitCode !== 0) {
        return $exitCode;
    }

    return $recorded ? 4 : 0;
}

function proxyReportLine(string $test, string $host, string $previous): void
{
    printf("external connection test=%s host=%s previous=%s\n", $test, $host, $previous);
}

/**
 * @param callable(): int $scan
 * @return array{status: int, report: string}
 */
function proxyCapture(callable $scan): array
{
    ob_start();
    $status = $scan();

    return ['status' => $status, 'report' => (string) ob_get_clean()];
}

/**
 * Collect every PHP warning, suppressed or not, into $warnings until restore_error_handler().
 *
 * @param-out list<string> $warnings
 */
function proxyCollectWarnings(?array &$warnings): void
{
    $warnings = [];
    set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    });
}

/** @param array<string, bool> $checks */
function proxySelfTestReport(array $checks): int
{
    $failed = 0;
    foreach ($checks as $label => $passed) {
        printf("%s %s\n", $passed ? 'ok' : 'not ok', $label);
        $failed += $passed ? 0 : 1;
    }

    return $failed === 0 ? 0 : 1;
}
