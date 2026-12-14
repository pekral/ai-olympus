#!/usr/bin/env php
<?php

declare(strict_types = 1);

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

const SUITE_PREPEND = <<<'PHP'
    <?php

    $original = getenv('AI_OLYMPUS_NETWORK_PROXY_ORIGINAL_PREPEND');
    if (is_string($original) && is_file($original)) { require_once $original; }
    require_once %s;

    PHP;

const SUITE_STATE_TEST = <<<'PHP'
    <?php
    use PHPUnit\Framework\TestCase;
    final class AStateTest extends TestCase
    {
        public function testSetsSuiteState(): void
        {
            file_put_contents(%s, 'set');
            self::assertTrue(true);
        }
    }

    PHP;

const SUITE_NETWORK_TEST = <<<'PHP'
    <?php
    use PHPUnit\Framework\TestCase;
    final class BNetworkTest extends TestCase
    {
        public function testOpensProxyOnlyAfterSuiteState(): void
        {
            self::assertFileExists(%s);
            $proxy = parse_url((string) getenv('AI_OLYMPUS_NETWORK_PROXY'));
            $socket = stream_socket_client('tcp://' . $proxy['host'] . ':' . $proxy['port']);
            fwrite($socket, "CONNECT suite.invalid:443 HTTP/1.1\r\nHost: suite.invalid\r\n\r\n");
            self::assertStringContainsString('502', (string) stream_get_contents($socket));
            fclose($socket);
        }
    }

    PHP;

final class SuiteLifecycle
{

    private int $offset = 0;

    private ?string $current = null;

    private string $previous = 'none';

    public function __construct(private readonly string $trace)
    {
    }

    public function read(): void
    {
        foreach ($this->completeRecords() as $record) {
            $this->apply(json_decode($record, true));
        }
    }

    public function current(): ?string
    {
        return $this->current;
    }

    public function previous(): string
    {
        return $this->previous;
    }

    public function recordedEvents(): bool
    {
        return $this->offset > 0;
    }

    /** @return list<string> */
    private function completeRecords(): array
    {
        $contents = file_get_contents($this->trace);

        if ($contents === false || $this->offset >= strlen($contents)) {
            return [];
        }

        $lastNewline = strrpos($contents, "\n", $this->offset);

        if ($lastNewline === false) {
            return [];
        }

        $records = explode("\n", substr($contents, $this->offset, $lastNewline - $this->offset));
        $this->offset = $lastNewline + 1;

        return $records;
    }

    private function apply(mixed $entry): void
    {
        if (!is_array($entry) || !is_string($entry['event'] ?? null) || !is_string($entry['file'] ?? null)) {
            return;
        }

        if ($entry['event'] === 'started') {
            $this->current = $entry['file'];

            return;
        }

        if ($entry['event'] !== 'finished' || $this->current !== $entry['file']) {
            return;
        }

        $this->previous = $this->current;
        $this->current = null;
    }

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

/** @return array{directory: string, ini: string, prepend: string, trace: string}|null */
function suiteTraceFiles(): ?array
{
    $directory = sys_get_temp_dir() . '/ai-olympus-network-proxy-' . bin2hex(random_bytes(8));

    if (!mkdir($directory, 0700) && !is_dir($directory)) {
        fwrite(STDERR, "network proxy suite scan: could not create lifecycle directory\n");

        return null;
    }

    $files = [
        'directory' => $directory,
        'ini' => $directory . '/tracer.ini',
        'prepend' => $directory . '/prepend.php',
        'trace' => $directory . '/lifecycle.jsonl',
    ];
    file_put_contents($files['trace'], '');
    file_put_contents($files['prepend'], sprintf(SUITE_PREPEND, var_export(__DIR__ . '/network-proxy-phpunit-tracer.php.fixture', true)));
    file_put_contents($files['ini'], 'auto_prepend_file = ' . $files['prepend'] . "\n");

    return $files;
}

/** @param array{directory: string, ini: string, prepend: string, trace: string} $files */
function suiteRemoveTraceFiles(array $files): void
{
    unlink($files['trace']);
    unlink($files['ini']);
    unlink($files['prepend']);
    rmdir($files['directory']);
}

/**
 * @param array{directory: string, ini: string, prepend: string, trace: string} $files
 * @return array<string, string>
 */
function suiteEnvironment(string $proxyUrl, array $files): array
{
    $scanDirectory = getenv('PHP_INI_SCAN_DIR');

    return proxyEnvironment($proxyUrl, [
        'AI_OLYMPUS_NETWORK_PROXY_AUTOLOAD' => getcwd() . '/vendor/autoload.php',
        'AI_OLYMPUS_NETWORK_PROXY_ORIGINAL_PREPEND' => (string) ini_get('auto_prepend_file'),
        'AI_OLYMPUS_NETWORK_PROXY_TRACE' => $files['trace'],
        'PHP_INI_SCAN_DIR' => ($scanDirectory === false ? PATH_SEPARATOR : $scanDirectory . PATH_SEPARATOR) . $files['directory'],
    ]);
}

/**
 * @param array{socket: resource, url: string} $listener
 * @param list<string> $command
 * @param array{directory: string, ini: string, prepend: string, trace: string} $files
 */
function suiteServe($listener, array $command, array $files): int
{
    $pipes = [];
    $process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes, null, suiteEnvironment($listener['url'], $files));

    if (!is_resource($process)) {
        fwrite(STDERR, "network proxy suite scan: could not start the test command\n");

        return 3;
    }

    $lifecycle = new SuiteLifecycle($files['trace']);
    $served = proxyServe($listener['socket'], $process, 1_000, static function ($client) use ($lifecycle): array {
        $lifecycle->read();

        return suiteAttempt($client, $lifecycle->current(), $lifecycle->previous());
    }, $lifecycle->read(...));
    $lifecycle->read();

    foreach ($served['results'] as $attempt) {
        proxyReportLine($attempt['test'], $attempt['host'], $attempt['previous']);
    }

    if ($served['exitCode'] === 0 && !$lifecycle->recordedEvents()) {
        fwrite(STDERR, "network proxy suite scan: PHPUnit lifecycle tracer recorded no test events\n");

        return 3;
    }

    return proxyScanResult($served['exitCode'], $served['results'] !== []);
}

/** @param list<string> $command */
function runSuiteScan(array $command): int
{
    $listener = proxyListener('network proxy suite scan');

    if ($listener === null) {
        return 3;
    }

    $files = suiteTraceFiles();
    $exitCode = $files === null ? 3 : suiteServe($listener, $command, $files);
    fclose($listener['socket']);

    if ($files !== null) {
        suiteRemoveTraceFiles($files);
    }

    return $exitCode;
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

/** @return array{0: ?string, 1: string, 2: ?string, 3: string} */
function suiteHalfWrittenRecord(string $directory): array
{
    $trace = $directory . '/half-written.jsonl';
    $record = json_encode(['event' => 'started', 'file' => 'tests/BNetworkTest.php']) . "\n";
    $finished = json_encode(['event' => 'started', 'file' => 'tests/AStateTest.php']) . "\n" . json_encode(
        ['event' => 'finished', 'file' => 'tests/AStateTest.php'],
    ) . "\n";
    file_put_contents($trace, $finished . substr($record, 0, 10));
    $lifecycle = new SuiteLifecycle($trace);
    $lifecycle->read();
    $partial = [$lifecycle->current(), $lifecycle->previous()];
    file_put_contents($trace, substr($record, 10), FILE_APPEND);
    $lifecycle->read();
    unlink($trace);

    return [$partial[0], $partial[1], $lifecycle->current(), $lifecycle->previous()];
}

function suiteRealPath(string $path): string
{
    $real = realpath($path);

    return $real === false ? $path : $real;
}

/** @return array{first: string, report: string, second: string, status: int} */
function suiteStateScan(string $directory): array
{
    $state = $directory . '/state';
    $first = $directory . '/AStateTest.php';
    $second = $directory . '/BNetworkTest.php';
    file_put_contents($first, sprintf(SUITE_STATE_TEST, var_export($state, true)));
    file_put_contents($second, sprintf(SUITE_NETWORK_TEST, var_export($state, true)));
    $scan = proxyCapture(
        static fn (): int => runSuiteScan([PHP_BINARY, dirname(__DIR__, 3) . '/vendor/bin/phpunit', $first, $second, '--no-coverage', '--colors=never']),
    );
    $paths = ['first' => suiteRealPath($first), 'second' => suiteRealPath($second)];
    unlink($first);
    unlink($second);

    if (is_file($state)) {
        unlink($state);
    }

    return ['first' => $paths['first'], 'report' => $scan['report'], 'second' => $paths['second'], 'status' => $scan['status']];
}

/** @return list<int> */
function suiteExitedStatuses(string $proxyFile): array
{
    $statuses = [];

    for ($attempt = 0; $attempt < 10; $attempt++) {
        $statuses[] = proxyCapture(static fn (): int => runSuiteScan(suiteTraceChildCommand($proxyFile, 'exit')))['status'];
    }

    return $statuses;
}

function suiteSelfTest(): int
{
    $warnings = proxyCollectWarnings();
    $temporary = sys_get_temp_dir() . '/ai-olympus-network-suite-' . bin2hex(random_bytes(8));
    mkdir($temporary, 0700);
    $suiteScan = suiteStateScan($temporary);
    $proxyFile = $temporary . '/proxy-url';
    $closedScan = proxyCapture(static fn (): int => runSuiteScan(suiteTraceChildCommand($proxyFile, 'closed')));
    $proxyUrl = (string) file_get_contents($proxyFile);
    $exitedStatuses = suiteExitedStatuses($proxyFile);
    unlink($proxyFile);
    [$partialCurrent, $partialPrevious, $completeCurrent, $completePrevious] = suiteHalfWrittenRecord($temporary);
    rmdir($temporary);
    restore_error_handler();

    return proxySelfTestReport([
        'a child that connects and exits at once is always reported' => array_unique($exitedStatuses) === [4],
        'a closed connection is unattributed and names the active test as preceding' => $closedScan['status'] === 4
            && str_contains($closedScan['report'], "test=unattributed host=closed.invalid previous=tests/BNetworkTest.php\n"),
        'a closed connection keeps the preceding test of the next connection' => str_contains(
            $closedScan['report'],
            "test=tests/BNetworkTest.php host=open.invalid previous=tests/AStateTest.php\n",
        ),
        'a half-written lifecycle record is parsed once it is complete' => $completeCurrent === 'tests/BNetworkTest.php'
            && $completePrevious === 'tests/AStateTest.php',
        'a half-written lifecycle record waits for its newline' => $partialCurrent === null && $partialPrevious === 'tests/AStateTest.php',
        'child receives a loopback proxy' => parse_url($proxyUrl, PHP_URL_HOST) === '127.0.0.1',
        'suite lifecycle attributes a state-dependent external connection' => $suiteScan['status'] === 4
            && proxyReportHas($suiteScan['report'], 'test=' . $suiteScan['second'], 'host=suite.invalid', 'previous=' . $suiteScan['first']),
        'suite scans raise no PHP warning, suppressed or not' => $warnings->none(),
    ]);
}

if (($argv[1] ?? null) === '--self-test') {
    exit(suiteSelfTest());
}

exit(runSuiteScan(suiteCommand(array_values(array_slice($argv ?? [], 1)))));
