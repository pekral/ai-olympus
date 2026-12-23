<?php

declare(strict_types = 1);

use Pekral\AiOlympus\TuiChat;
use Pekral\AiOlympus\TuiPreference;
use Pekral\AiOlympus\TuiProvider;
use Pekral\AiOlympus\TuiSession;
use Pekral\AiOlympus\TuiTerminal;
use Tests\Support\StderrCapture;

it('fails safely without warnings when the selected provider is missing', function (TuiProvider $provider): void {
    $input = fopen('php://memory', 'w+');
    assert(is_resource($input));
    $terminal = new TuiTerminal($input);
    $session = TuiSession::restore(new TuiPreference($provider, 'demo', 'high', complete: true));
    assert($session instanceof TuiSession);

    try {
        [$status, $stderr] = StderrCapture::run(
            static fn (): int => (new TuiChat($session, $terminal))->run(['/not-installed/' . $provider->value, 'Task']),
        );
    } finally {
        fclose($input);
    }

    expect($status)->toBe(127)->and($stderr)->toBe('');
})->with([TuiProvider::Claude, TuiProvider::Codex]);

it('returns after a Claude stream error instead of waiting for another prompt', function (): void {
    $root = installerCreateProjectRoot();
    $binary = $root . '/claude';
    tuiChatFailureProvider($binary, ['type' => 'error', 'error' => ['message' => 'Claude stream failed']]);
    [$status, $output] = tuiChatRun(TuiProvider::Claude, $binary);
    installerRemoveDirectory($root);

    expect($status === 127)->toBeFalse()->and($output)->toContain('Claude stream failed');
});

it('returns after a Codex initialization error instead of waiting for a thread', function (): void {
    $root = installerCreateProjectRoot();
    $binary = $root . '/codex';
    tuiChatFailureProvider($binary, ['jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => -32_000, 'message' => 'Codex initialization failed']]);
    [$status, $output] = tuiChatRun(TuiProvider::Codex, $binary);
    installerRemoveDirectory($root);

    expect($status === 127)->toBeFalse()->and($output)->toContain('Codex initialization failed');
});

it('accepts a Codex notification before the initialization response', function (): void {
    $root = installerCreateProjectRoot();
    $binary = $root . '/codex';
    tuiChatProvider($binary, <<<'PHP'
<?php
function send(array $event): void { echo json_encode($event), PHP_EOL; }
$request = json_decode((string) fgets(STDIN), associative: true);
send(['method' => 'thread/started', 'params' => []]);
send(['id' => $request['id'], 'result' => ['userAgent' => 'fixture']]);
fgets(STDIN);
$request = json_decode((string) fgets(STDIN), associative: true);
send(['id' => $request['id'], 'result' => ['thread' => ['id' => 'fixture']]]);
$request = json_decode((string) fgets(STDIN), associative: true);
send(['id' => $request['id'], 'result' => ['turn' => ['id' => 'turn']]]);
send(['method' => 'turn/completed', 'params' => ['threadId' => 'fixture', 'turn' => ['id' => 'turn']]]);
fgets(STDIN);
PHP);
    [$status] = tuiChatRun(TuiProvider::Codex, $binary, "/exit\n");
    installerRemoveDirectory($root);

    expect($status === 127)->toBeFalse();
});

it('returns after a Codex turn start error instead of waiting for stream events', function (): void {
    $root = installerCreateProjectRoot();
    $binary = $root . '/codex';
    tuiChatProvider($binary, <<<'PHP'
<?php
function send(array $event): void { echo json_encode($event), PHP_EOL; }
$request = json_decode((string) fgets(STDIN), associative: true);
send(['id' => $request['id'], 'result' => ['userAgent' => 'fixture']]);
fgets(STDIN);
$request = json_decode((string) fgets(STDIN), associative: true);
send(['id' => $request['id'], 'result' => ['thread' => ['id' => 'fixture']]]);
$request = json_decode((string) fgets(STDIN), associative: true);
send(['id' => $request['id'], 'error' => ['code' => -32_000, 'message' => 'Turn start failed']]);
PHP);
    [$status, $output] = tuiChatRun(TuiProvider::Codex, $binary);
    installerRemoveDirectory($root);

    expect($status === 127)->toBeFalse()->and($output)->toContain('Turn start failed');
});

it('returns when a provider closes the protocol stream before completing a turn', function (TuiProvider $provider): void {
    $root = installerCreateProjectRoot();
    $binary = $root . '/' . $provider->value;
    tuiChatProvider($binary, '<?php' . PHP_EOL . 'fgets(STDIN);' . PHP_EOL);
    [$status, $output] = tuiChatRun($provider, $binary);
    installerRemoveDirectory($root);

    expect($status === 127)->toBeFalse()->and($output)->toBe('');
})->with([TuiProvider::Claude, TuiProvider::Codex]);

it('shows plain output and rejects an unrelated Codex request without leaking another thread', function (): void {
    $root = installerCreateProjectRoot();
    $binary = $root . '/codex';
    tuiChatProvider($binary, <<<'PHP'
<?php
function send(array $event): void { echo json_encode($event), PHP_EOL; }
$request = json_decode((string) fgets(STDIN), associative: true);
send(['id' => $request['id'], 'result' => ['userAgent' => 'fixture']]);
fgets(STDIN);
$request = json_decode((string) fgets(STDIN), associative: true);
send(['id' => $request['id'], 'result' => ['thread' => ['id' => 'mine']]]);
$request = json_decode((string) fgets(STDIN), associative: true);
send(['id' => $request['id'], 'result' => ['turn' => ['id' => 'turn']]]);
echo "plain provider output\n";
send(['method' => 'item/agentMessage/delta', 'params' => ['threadId' => 'other', 'delta' => 'other thread']]);
send(['id' => 77, 'method' => 'item/unknown/requestApproval', 'params' => ['threadId' => 'mine']]);
fgets(STDIN);
send(['method' => 'item/agentMessage/delta', 'params' => ['threadId' => 'mine', 'delta' => 'safe output']]);
send(['method' => 'turn/completed', 'params' => ['threadId' => 'mine', 'turn' => ['id' => 'turn']]]);
fgets(STDIN);
PHP);
    [$status, $output] = tuiChatRun(TuiProvider::Codex, $binary, "/exit\n");
    installerRemoveDirectory($root);

    expect($status === 127)->toBeFalse()->and($output)->toContain('plain provider output', 'safe output')
        ->and(str_contains($output, 'other thread'))->toBeFalse();
});

it('terminates a provider that ignores closed input after leaving the session', function (): void {
    $root = installerCreateProjectRoot();
    $binary = $root . '/claude';
    tuiChatProvider($binary, <<<'PHP'
<?php
fgets(STDIN);
echo json_encode(['type' => 'result', 'result' => 'done']), PHP_EOL;
fgets(STDIN);
sleep(10);
PHP);
    $started = microtime(as_float: true);
    [$status] = tuiChatRun(TuiProvider::Claude, $binary, "/exit\n");
    $duration = microtime(as_float: true) - $started;
    installerRemoveDirectory($root);

    expect($status === 127)->toBeFalse()->and($duration)->toBeLessThan(4.0);
});

/**
 * @param array<string, mixed> $event
 */
function tuiChatFailureProvider(string $path, array $event): void
{
    $source = '<?php' . PHP_EOL . 'fgets(STDIN);' . PHP_EOL;
    $source .= 'echo ' . var_export(json_encode($event, JSON_THROW_ON_ERROR), return: true) . ', PHP_EOL;' . PHP_EOL;
    tuiChatProvider($path, $source);
}

function tuiChatProvider(string $path, string $source): void
{
    installerWriteFile($path . '.php', $source);
    installerWriteFile($path, "#!/bin/sh\nexec " . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($path . '.php') . PHP_EOL);
    chmod($path, 0755);
}

/**
 * @return array{int, string}
 */
function tuiChatRun(TuiProvider $provider, string $binary, string $inputValue = ''): array
{
    $input = fopen('php://memory', 'w+');
    assert(is_resource($input));
    fwrite($input, $inputValue);
    rewind($input);
    $session = TuiSession::restore(new TuiPreference($provider, 'demo', 'high', complete: true));
    assert($session instanceof TuiSession);
    ob_start();

    try {
        $status = (new TuiChat($session, new TuiTerminal($input)))->run([$binary, 'Task']);
        $output = (string) ob_get_contents();
    } finally {
        ob_end_clean();
        fclose($input);
    }

    return [$status, $output];
}
