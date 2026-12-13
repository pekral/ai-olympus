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

    $records = explode("\n", substr($contents, $offset));
    $offset = strlen($contents);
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

/** @param list<string> $command */
function runSuiteScan(array $command): int
{
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errorNumber, $errorMessage);
    if ($socket === false) {
        fwrite(STDERR, "network proxy suite scan: could not listen on loopback: {$errorMessage}\n");

        return 3;
    }

    $temporary = sys_get_temp_dir() . '/ai-olympus-network-proxy-' . bin2hex(random_bytes(8));
    if (!mkdir($temporary, 0700) && !is_dir($temporary)) {
        fclose($socket);
        fwrite(STDERR, "network proxy suite scan: could not create lifecycle directory\n");

        return 3;
    }

    $trace = $temporary . '/lifecycle.jsonl';
    $ini = $temporary . '/tracer.ini';
    $prepend = $temporary . '/prepend.php';
    $tracer = __DIR__ . '/network-proxy-phpunit-tracer.php.fixture';
    $address = stream_socket_get_name($socket, false);
    if ($address === false) {
        fclose($socket);
        unlink($trace);
        rmdir($temporary);
        fwrite(STDERR, "network proxy suite scan: could not read loopback listener address\n");

        return 3;
    }
    $proxyUrl = 'http://' . $address;
    file_put_contents($trace, '');
    file_put_contents($prepend, "<?php\n\n\$original = getenv('AI_OLYMPUS_NETWORK_PROXY_ORIGINAL_PREPEND');\nif (is_string(\$original) && is_file(\$original)) { require_once \$original; }\nrequire_once " . var_export($tracer, true) . ";\n");
    file_put_contents($ini, 'auto_prepend_file = ' . $prepend . "\n");
    stream_set_blocking($socket, false);

    $scanDirectory = getenv('PHP_INI_SCAN_DIR');
    $environment = proxyEnvironment([
        'HTTP_PROXY' => $proxyUrl,
        'HTTPS_PROXY' => $proxyUrl,
        'http_proxy' => $proxyUrl,
        'https_proxy' => $proxyUrl,
        'NO_PROXY' => '127.0.0.1,localhost,::1',
        'no_proxy' => '127.0.0.1,localhost,::1',
        'AI_OLYMPUS_NETWORK_PROXY' => $proxyUrl,
        'AI_OLYMPUS_NETWORK_PROXY_TRACE' => $trace,
        'AI_OLYMPUS_NETWORK_PROXY_AUTOLOAD' => getcwd() . '/vendor/autoload.php',
        'AI_OLYMPUS_NETWORK_PROXY_ORIGINAL_PREPEND' => (string) ini_get('auto_prepend_file'),
        'PHP_INI_SCAN_DIR' => ($scanDirectory === false ? PATH_SEPARATOR : $scanDirectory . PATH_SEPARATOR) . $temporary,
    ]);
    $pipes = [];
    $process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes, null, $environment);
    if (!is_resource($process)) {
        fclose($socket);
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
    do {
        [$current, $previous] = suiteLifecycle($trace, $offset, $current, $previous);
        $read = [$socket];
        $write = null;
        $except = null;
        stream_select($read, $write, $except, 0, 1000);
        $client = @stream_socket_accept($socket, 0);
        if ($client !== false) {
            [$current, $previous] = suiteLifecycle($trace, $offset, $current, $previous);
            stream_set_blocking($client, true);
            stream_set_timeout($client, 1);
            $line = (string) fgets($client);
            stream_set_blocking($client, false);
            stream_get_contents($client);
            $closed = feof($client);
            if ($closed && $current !== null) {
                $previous = $current;
            }
            $test = $current !== null && !$closed ? $current : 'unattributed';
            $attempts[] = ['test' => $test, 'host' => proxyDestinationHost($line), 'previous' => $previous];
            fwrite($client, "HTTP/1.1 502 Network audit proxy blocked this request\r\nConnection: close\r\nContent-Length: 0\r\n\r\n");
            fclose($client);
        }

        $status = proc_get_status($process);
    } while ($status['running']);

    [$current, $previous] = suiteLifecycle($trace, $offset, $current, $previous);
    $exitCode = $status['exitcode'];
    $closedExitCode = proc_close($process);
    if ($exitCode < 0) {
        $exitCode = $closedExitCode;
    }
    fclose($socket);
    unlink($trace);
    unlink($ini);
    unlink($prepend);
    rmdir($temporary);

    foreach ($attempts as $attempt) {
        printf("external connection test=%s host=%s previous=%s\n", $attempt['test'], $attempt['host'], $attempt['previous']);
    }

    if ($exitCode !== 0) {
        return $exitCode;
    }

    if ($offset === 0) {
        fwrite(STDERR, "network proxy suite scan: PHPUnit lifecycle tracer recorded no test events\n");

        return 3;
    }

    return $attempts === [] ? 0 : 4;
}

function suiteSelfTest(): int
{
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

    ob_start();
    $status = runSuiteScan([PHP_BINARY, dirname(__DIR__, 3) . '/vendor/bin/phpunit', $first, $second, '--no-coverage', '--colors=never']);
    $report = (string) ob_get_clean();
    $firstPath = realpath($first) ?: $first;
    $secondPath = realpath($second) ?: $second;
    unlink($first);
    unlink($second);
    if (is_file($state)) {
        unlink($state);
    }
    rmdir($temporary);

    $passed = $status === 4 && str_contains($report, 'test=' . $secondPath) && str_contains($report, 'host=suite.invalid') && str_contains($report, 'previous=' . $firstPath);
    printf("%s suite lifecycle attributes a state-dependent external connection\n", $passed ? 'ok' : 'not ok');

    return $passed ? 0 : 1;
}

if (($argv[1] ?? null) === '--self-test') {
    exit(suiteSelfTest());
}

exit(runSuiteScan(suiteCommand(array_slice($argv, 1))));
