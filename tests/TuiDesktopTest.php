<?php

declare(strict_types = 1);

use Pekral\AiOlympus\TuiDesktop;
use Pekral\AiOlympus\TuiInterrupted;
use Pekral\AiOlympus\TuiProvider;
use Pekral\AiOlympus\TuiTerminal;
use Pekral\AiOlympus\TuiTranscript;

it('routes desktop events and accepts only the answer for the current approval', function (): void {
    $fixture = <<<'PHP'
        $events = [];

        while ($line = fgets(STDIN)) {
            $event = json_decode($line, true);
            $events[] = $event['type'];

            if ($event['type'] === 'prompt') {
                echo '{"id":0,"text":"y"}', PHP_EOL;
                echo json_encode(['id' => $event['id'], 'text' => implode(',', $events)]) . PHP_EOL . '{"id":0,"text":"progress?"}' . PHP_EOL;
                break;
            }
        }
        PHP;
    $terminal = new TuiTerminal(STDIN);
    $terminal->attach(new TuiDesktop([PHP_BINARY, '-r', $fixture]));
    $terminal->beginChat('demo', 'hello');

    try {
        expect($terminal->question())->toBeNull();
        $output = new TuiTranscript('krang', $terminal);
        ob_start();
        $output->start('1', 'leonardo');
        $output->write('Reviewing', '1');
        ob_end_clean();
        expect($terminal->chatReply('Approve?', approval: true))->toBe('open,agents,speaker,text,prompt')
            ->and($terminal->question())->toBe('progress?');
        $terminal->remember(TuiProvider::Claude, 'demo-id');

        expect(function () use ($terminal): void {
            for ($attempt = 0; $attempt < 100; $attempt++) {
                $terminal->question();
                usleep(10_000);
            }
        })->toThrow(TuiInterrupted::class, 'claude --resume demo-id');
    } finally {
        $terminal->endChat();
    }
});

it('registers isolated browser tools for this session only', function (): void {
    $terminal = new TuiTerminal(STDIN);
    expect($terminal->browserOptions(TuiProvider::Claude))->toBe([]);
    $terminal->enableBrowser('http://localhost:8000');
    $claude = $terminal->browserOptions(TuiProvider::Claude);
    $codex = $terminal->browserOptions(TuiProvider::Codex);
    $server = realpath(__DIR__ . '/../src') . '/../browser/server.cjs';
    expect($claude[0])->toBe('--mcp-config')
        ->and(json_decode($claude[1], associative: true))->toBe([
            'mcpServers' => ['cockpit' => ['command' => 'node', 'args' => [$server, 'http://localhost:8000']]],
        ])
        ->and($codex[1])->toBe('mcp_servers.cockpit.command="node"')
        ->and($codex[3])->toContain('/browser/server.cjs', 'http://localhost:8000');
});

it('reports a missing Cockpit executable before launching the provider', function (): void {
    $desktop = new TuiDesktop([__DIR__ . '/missing-cockpit']);
    expect(fn () => $desktop->open('demo', 'hello'))->toThrow(RuntimeException::class, 'Cannot start the Cockpit window.');
});
