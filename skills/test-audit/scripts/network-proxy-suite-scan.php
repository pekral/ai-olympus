#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once __DIR__ . '/network-proxy-common.php';

function suiteUsage(): never
{
    fwrite(STDERR, "Usage: network-proxy-suite-scan.php -- <serial PHPUnit or Pest command> [args...]\n");
    exit(2);
}

/** @param list<string> $arguments
 * @return list<string>
 */
function suiteCommand(array $arguments): array
{
    if (($arguments[0] ?? null) !== '--' || !isset($arguments[1])) {
        suiteUsage();
    }

    return array_slice($arguments, 1);
}

/** @return array{0: ?string, 1: string} */
function suiteLifecycle(string $trace, int &$offset, ?string $current, string $previous): array
{
    $contents = file_get_contents($trace);
    if ($contents === false || $offset >= strlen($contents)) {
        return [$current, $previous];
    }

    $lastNewline = strrpos($contents, "\n", $offset);
    if ($lastNewline === false) {
        return [$current, $previous];
    }

    $records = explode("\n", substr($contents, $offset, $lastNewline - $offset));
    $offset = $lastNewline + 1;
    foreach ($records as $record) {
        $entry = json_decode($record, true);
        if (!is_array($entry) || !is_string($entry['event'] ?? null) || !is_string($entry['file'] ?? null)) {
            continue;
        }

        if ($entry['event'] === 'started') {
            $current = $entry['file'];
            continue;
        }

        if ($entry['event'] === 'finished' && $current === $entry['file']) {
            $previous = $current;
            $current = null;
        }
    }

    return [$current, $previous];
}

/**
 * @param resource $client
 * @return array{test: string, host: string, previous: string}
 */
function suiteAttempt($client, ?string $current, string $previous): array
{
    $host = proxyDestinationHost(proxyRequestLine($client));
    stream_set_blocking($client, false);
    stream_get_contents($client);
    $closed = feof($client);
    proxyReject($client);

    if ($closed) {
        return ['test' => 'unattributed', 'host' => $host, 'previous' => $current ?? $previous];
    }

    return ['test' => $current ?? 'unattributed', 'host' => $host, 'previous' => $previous];
}

/** @param list<string> $command */
function runSuiteScan(array $command): int
{
    try {
        $listener = proxyListener();
    } catch (RuntimeException $exception) {
        fwrite(STDERR, 'network proxy suite scan: ' . $exception->getMessage() . "\n");

        return 3;
    }

    $temporary = sys_get_temp_dir() . '/ai-olympus-network-proxy-' . bin2hex(random_bytes(8));
    if (!mkdir($temporary, 0700) && !is_dir($temporary)) {
        fclose($listener['socket']);
        fwrite(STDERR, "network proxy suite scan: could not create lifecycle directory\n");

        return 3;
    }

    $trace = $temporary . '/lifecycle.jsonl';
    $ini = $temporary . '/tracer.ini';
    $prepend = $temporary . '/prepend.php';
    $tracer = __DIR__ . '/network-proxy-phpunit-tracer.php.fixture';
    file_put_contents($trace, '');
    file_put_contents($prepend, "<?php\n\n\$original = getenv('AI_OLYMPUS_NETWORK_PROXY_ORIGINAL_PREPEND');\nif (is_string(\$original) && is_file(\$original)) { require_once \$original; }\nrequire_once " . var_export($tracer, true) . ";\n");
    file_put_contents($ini, 'auto_prepend_file = ' . $prepend . "\n");

    $scanDirectory = getenv('PHP_INI_SCAN_DIR');
    $environment = proxyEnvironment($listener['url'], [
        'AI_OLYMPUS_NETWORK_PROXY_TRACE' => $trace,
        'AI_OLYMPUS_NETWORK_PROXY_AUTOLOAD' => getcwd() . '/vendor/autoload.php',
        'AI_OLYMPUS_NETWORK_PROXY_ORIGINAL_PREPEND' => (string) ini_get('auto_prepend_file'),
        'PHP_INI_SCAN_DIR' => ($scanDirectory === false ? PATH_SEPARATOR : $scanDirectory . PATH_SEPARATOR) . $temporary,
    ]);
    $pipes = [];
    $process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes, null, $environment);
    if (!is_resource($process)) {
        fclose($listener['socket']);
        unlink($trace);
        unlink($ini);
        unlink($prepend);
        rmdir($temporary);
        fwrite(STDERR, "network proxy suite scan: could not start the test command\n");

        return 3;
    }

    $offset = 0;
    $current = null;
    $previous = 'none';
    $attempts = [];
    $readLifecycle = static function () use ($trace, &$offset, &$current, &$previous): void {
        [$current, $previous] = suiteLifecycle($trace, $offset, $current, $previous);
    };
    $exitCode = proxyServe($listener['socket'], $process, 1000, static function ($client) use ($readLifecycle, &$current, &$previous, &$attempts): void {
        $readLifecycle();
        $attempts[] = suiteAttempt($client, $current, $previous);
    }, $readLifecycle);
    $readLifecycle();
    fclose($listener['socket']);
    unlink($trace);
    unlink($ini);
    unlink($prepend);
    rmdir($temporary);

    foreach ($attempts as $attempt) {
        proxyReportLine($attempt['test'], $attempt['host'], $attempt['previous']);
    }

    if ($exitCode === 0 && $offset === 0) {
        fwrite(STDERR, "network proxy suite scan: PHPUnit lifecycle tracer recorded no test events\n");

        return 3;
    }

    return proxyScanResult($exitCode, $attempts !== []);
}

/** @return list<string> */
function suiteTraceChildCommand(string $proxyFile, string $connections): array
{
    $child = <<<'PHP'
        file_put_contents($argv[1], (string) getenv('AI_OLYMPUS_NETWORK_PROXY'));
        $trace = (string) getenv('AI_OLYMPUS_NETWORK_PROXY_TRACE');
        foreach ([['started', 'tests/AStateTest.php'], ['finished', 'tests/AStateTest.php'], ['started', 'tests/BNetworkTest.php']] as [$event, $file]) {
            file_put_contents($trace, json_encode(['event' => $event, 'file' => $file]) . "\n", FILE_APPEND | LOCK_EX);
        }
        $proxy = parse_url((string) getenv('AI_OLYMPUS_NETWORK_PROXY'));
        $address = 'tcp://' . $proxy['host'] . ':' . $proxy['port'];
        $request = static fn (string $host): string => "CONNECT {$host}:443 HTTP/1.1\r\nHost: {$host}\r\n\r\n";
        if ($argv[2] === 'exit') {
            fwrite(stream_socket_client($address), $request('exit.invalid'));
            exit(0);
        }
        $blocking = stream_socket_client($address);
        $closed = stream_socket_client($address);
        fwrite($closed, $request('closed.invalid'));
        fclose($closed);
        fwrite($blocking, $request('blocking.invalid'));
        stream_get_contents($blocking);
        $open = stream_socket_client($address);
        fwrite($open, $request('open.invalid'));
        stream_get_contents($open);
        PHP;

    return [PHP_BINARY, '-r', $child, $proxyFile, $connections];
}

/** @param list<string> $command
 * @return array{status: int, report: string}
 */
function capturedSuiteScan(array $command): array
{
    ob_start();
    $status = runSuiteScan($command);

    return ['status' => $status, 'report' => (string) ob_get_clean()];
}

/** @return array{0: ?string, 1: string, 2: ?string, 3: string} */
function suiteHalfWrittenRecord(string $directory): array
{
    $trace = $directory . '/half-written.jsonl';
    $record = json_encode(['event' => 'started', 'file' => 'tests/BNetworkTest.php']) . "\n";
    file_put_contents($trace, json_encode(['event' => 'finished', 'file' => 'tests/AStateTest.php']) . "\n" . substr($record, 0, 10));
    $offset = 0;
    [$partialCurrent, $partialPrevious] = suiteLifecycle($trace, $offset, 'tests/AStateTest.php', 'none');
    file_put_contents($trace, substr($record, 10), FILE_APPEND);
    [$current, $previous] = suiteLifecycle($trace, $offset, $partialCurrent, $partialPrevious);
    unlink($trace);

    return [$partialCurrent, $partialPrevious, $current, $previous];
}

function suiteSelfTest(): int
{
    $warnings = [];
    set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    });

    $temporary = sys_get_temp_dir() . '/ai-olympus-network-suite-' . bin2hex(random_bytes(8));
    mkdir($temporary, 0700);
    $state = $temporary . '/state';
    $first = $temporary . '/AStateTest.php';
    $second = $temporary . '/BNetworkTest.php';
    file_put_contents($first, '<?php
use PHPUnit\Framework\TestCase;
final class AStateTest extends TestCase { public function testSetsSuiteState(): void { file_put_contents(' . var_export($state, true) . ", 'set'); self::assertTrue(true); } }
");
    file_put_contents($second, '<?php
use PHPUnit\Framework\TestCase;
final class BNetworkTest extends TestCase { public function testOpensProxyOnlyAfterSuiteState(): void { self::assertFileExists(' . var_export($state, true) . "); \$proxy = parse_url((string) getenv('AI_OLYMPUS_NETWORK_PROXY')); \$socket = stream_socket_client('tcp://' . \$proxy['host'] . ':' . \$proxy['port']); fwrite(\$socket, \"CONNECT suite.invalid:443 HTTP/1.1\\r\\nHost: suite.invalid\\r\\n\\r\\n\"); self::assertStringContainsString('502', (string) stream_get_contents(\$socket)); fclose(\$socket); } }
");

    $suiteScan = capturedSuiteScan([PHP_BINARY, dirname(__DIR__, 3) . '/vendor/bin/phpunit', $first, $second, '--no-coverage', '--colors=never']);
    $firstPath = realpath($first) ?: $first;
    $secondPath = realpath($second) ?: $second;
    unlink($first);
    unlink($second);
    if (is_file($state)) {
        unlink($state);
    }

    $proxyFile = $temporary . '/proxy-url';
    $closedScan = capturedSuiteScan(suiteTraceChildCommand($proxyFile, 'closed'));
    $proxyUrl = (string) file_get_contents($proxyFile);

    $exitedStatuses = [];
    for ($attempt = 0; $attempt < 10; $attempt++) {
        $exitedStatuses[] = capturedSuiteScan(suiteTraceChildCommand($proxyFile, 'exit'))['status'];
    }

    unlink($proxyFile);
    [$partialCurrent, $partialPrevious, $completeCurrent, $completePrevious] = suiteHalfWrittenRecord($temporary);
    rmdir($temporary);
    restore_error_handler();

    $checks = [
        'suite lifecycle attributes a state-dependent external connection' => $suiteScan['status'] === 4 && str_contains($suiteScan['report'], 'test=' . $secondPath) && str_contains($suiteScan['report'], 'host=suite.invalid') && str_contains($suiteScan['report'], 'previous=' . $firstPath),
        'a closed connection is unattributed and names the active test as preceding' => $closedScan['status'] === 4 && str_contains($closedScan['report'], "test=unattributed host=closed.invalid previous=tests/BNetworkTest.php\n"),
        'a closed connection keeps the preceding test of the next connection' => str_contains($closedScan['report'], "test=tests/BNetworkTest.php host=open.invalid previous=tests/AStateTest.php\n"),
        'child receives a loopback proxy' => parse_url($proxyUrl, PHP_URL_HOST) === '127.0.0.1',
        'a child that connects and exits at once is always reported' => array_unique($exitedStatuses) === [4],
        'a half-written lifecycle record waits for its newline' => $partialCurrent === null && $partialPrevious === 'tests/AStateTest.php',
        'a half-written lifecycle record is parsed once it is complete' => $completeCurrent === 'tests/BNetworkTest.php' && $completePrevious === 'tests/AStateTest.php',
        'suite scans raise no PHP warning, suppressed or not' => $warnings === [],
    ];

    $failed = 0;
    foreach ($checks as $label => $passed) {
        printf("%s %s\n", $passed ? 'ok' : 'not ok', $label);
        $failed += $passed ? 0 : 1;
    }

    return $failed === 0 ? 0 : 1;
}

if (($argv[1] ?? null) === '--self-test') {
    exit(suiteSelfTest());
}

exit(runSuiteScan(suiteCommand(array_slice($argv, 1))));
