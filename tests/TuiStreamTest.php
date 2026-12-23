<?php

declare(strict_types = 1);

use Pekral\AiOlympus\TuiAvatar;
use Pekral\AiOlympus\TuiTerminal;
use Pekral\AiOlympus\TuiTimeline;
use Pekral\AiOlympus\TuiTranscript;
use Symfony\Component\Process\Process;
use Tests\Support\TuiChatFixture;

it('streams progress and accepts a decision without leaving the Olympus screen', function (string $cli, string $choice): void {
    $root = installerCreateProjectRoot();
    TuiChatFixture::krang($root, $cli, 'prepare-issue-for-merge');
    TuiChatFixture::install($root, $cli);
    $process = proc_open(
        [PHP_BINARY, __DIR__ . '/../bin/ai-olympus-tui'],
        [['pty'], ['pty'], ['pty']],
        $pipes,
        $root,
        ['TERM' => 'xterm-256color', 'PATH' => $root, 'AI_OLYMPUS_HOME' => $root],
    );
    assert(is_resource($process));
    $until = static function (string $marker) use ($pipes): string {
        $output = '';

        while (!str_contains($output, $marker)) {
            $read = [$pipes[1]];
            $write = $except = null;

            if (stream_select($read, $write, $except, 3) !== 1) {
                throw new RuntimeException("Timed out waiting for $marker after $output");
            }

            $chunk = fread($pipes[1], 8_192);

            if ((string) $chunk === '') {
                throw new RuntimeException("Terminal closed before $marker");
            }

            $output .= $chunk;
        }

        return $output;
    };

    try {
        $until('Choose AI provider');
        fwrite($pipes[0], $choice);
        $until('QUICK ACTIONS');
        fwrite($pipes[0], "\nhttps://github.com/acme/demo/issues/42\n");
        $until('Run now?');
        fwrite($pipes[0], "y\n");
        $progress = $until('echo check');
        fwrite($pipes[0], "no\n");
        $result = $until('decision: no');
        fwrite($pipes[0], "continue\n");
        $followUp = $until('same session');
        fwrite($pipes[0], "/exit\n");
        $until('Enter Back');
        fwrite($pipes[0], "\n");
        $dashboard = $until('QUICK ACTIONS');
        fwrite($pipes[0], 'q');
    } finally {
        proc_terminate($process);
        proc_close($process);
        installerRemoveDirectory($root);
    }

    expect($progress)->toContain('working', 'krang')->and(str_contains($progress, "\e[?1049l"))->toBeFalse()
        ->and($result)->toContain('decision: no')
        ->and($followUp)->toContain('same session')
        ->and($dashboard)->toContain('QUICK ACTIONS');
})->with([['claude', "1\n1\n"], ['codex', "2\n"]])->skip(PHP_OS_FAMILY === 'Windows' || !is_executable('/bin/stty'));

it('reports a missing CLI without PHP warnings when launching an assignment', function (): void {
    $root = installerCreateProjectRoot();
    TuiChatFixture::krang($root, 'codex', 'do-it');

    try {
        $process = new Process([PHP_BINARY, __DIR__ . '/../bin/ai-olympus-tui'], $root, ['AI_OLYMPUS_HOME' => $root, 'PATH' => $root]);
        $process->setInput("2\nr\nTest\ny\nq\n");
        $process->run();
        expect($process->getOutput())->toContain('Cannot start codex. Check your PATH.')
            ->and(str_contains($process->getOutput(), 'Warning'))->toBeFalse()
            ->and($process->getErrorOutput())->toBe('');
    } finally {
        installerRemoveDirectory($root);
    }
});

it('renders a bundled portrait as six terminal rows only for known agents', function (): void {
    $avatar = TuiAvatar::render('/root/krang');
    expect(substr_count($avatar, "\e[0m\n"))->toBe(6)
        ->and(substr_count($avatar, '▀'))->toBe(72)
        ->and(TuiAvatar::render('unknown'))->toBe('')
        ->and(TuiAvatar::render("krang\e"))->toBe('');
})->skip(!extension_loaded('gd'));

it('shows the lead portrait once even when the stream resumes after another speaker', function (): void {
    $term = getenv('TERM');
    $noColor = getenv('NO_COLOR');

    try {
        putenv('TERM=xterm-256color');
        putenv('NO_COLOR');
        $terminal = new TuiTerminal(STDIN, interactive: true);
    } finally {
        putenv($term === false ? 'TERM' : 'TERM=' . $term);
        putenv($noColor === false ? 'NO_COLOR' : 'NO_COLOR=' . $noColor);
    }

    $timeline = new TuiTimeline($terminal);
    ob_start();
    $timeline->open('Demo', 'Check the cart');
    $timeline->activity(2);
    $timeline->heading('leonardo', $terminal->avatar('leonardo'), lead: false);
    $timeline->text("Checking.\nNext.");
    $timeline->heading('donatello', '', lead: false);
    $timeline->text(str_repeat('x', 64));
    $timeline->heading('krang', '', lead: true);
    $timeline->close();
    $rendered = (string) ob_get_clean();
    expect($rendered)->toContain('● 2 running', 'leonardo  ·  Review', 'donatello  ·  Implementation', 'krang  ·  Coordination')
        ->toContain("Checking.\n                Next.", '?  Ask while working', 'Ctrl+C', "\e[r")
        ->toMatch('/Review.*[0-9]{2}:[0-9]{2}/')
        ->and(substr_count($rendered, '▀'))->toBe(extension_loaded('gd') ? 72 : 0);

    $output = new TuiTranscript('krang', $terminal);
    ob_start();
    $output->write('First');
    $output->start('child', 'unknown');
    $output->write('Other', 'child');
    $output->write('Last');
    $text = (string) ob_get_clean();

    expect(substr_count($text, '▀'))->toBe(extension_loaded('gd') ? 72 : 0)
        ->and(substr_count($text, 'krang'))->toBe(2);
});

it('opens project settings from the dashboard and returns with Enter', function (): void {
    $root = installerCreateProjectRoot();
    installerWriteFile($root . '/composer.json', '{"extra":{"ai-olympus":{"helper-agents":true}}}');

    try {
        $process = new Process([PHP_BINARY, __DIR__ . '/../bin/ai-olympus-tui'], $root, ['AI_OLYMPUS_HOME' => $root, 'PATH' => $root]);
        $process->setInput("2\nc\n\nq\n");
        $process->mustRun();
        expect($process->getOutput())->toContain('c   Project settings', 'helper-agents')
            ->and(substr_count($process->getOutput(), 'QUICK ACTIONS'))->toBe(2);
    } finally {
        installerRemoveDirectory($root);
    }
});

it('renders unicode messages when the host PHP has no mbstring extension', function (): void {
    $source = <<<'PHP'
require 'src/TuiKeyboard.php';
require 'src/TuiTerminal.php';
require 'src/TuiTimeline.php';
$view = new Pekral\AiOlympus\TuiTimeline(new Pekral\AiOlympus\TuiTerminal(STDIN));
$view->open('Demo', 'Test');
$view->heading(str_repeat('č', 120), '', false);
$view->text('Příliš žluťoučký kůň');
$view->close();
PHP;
    $process = new Process([PHP_BINARY, '-n', '-d', 'disable_functions=mb_strimwidth,mb_strwidth,mb_str_split', '-r', $source], dirname(__DIR__));
    $process->mustRun();
    expect($process->getOutput())->toContain('č…', 'Příliš žluťoučký kůň');
});

it('keeps plain speaker names and spacing without terminal color', function (): void {
    $terminal = new TuiTerminal(STDIN);
    $timeline = new TuiTimeline($terminal);
    ob_start();
    $timeline->heading('leonardo', $terminal->avatar('leonardo'), lead: false);
    $timeline->text("A\tB");
    $output = (string) ob_get_clean();

    expect($output)->toContain('leonardo  ·  Review', 'A    B')
        ->and(str_contains($output, "\e"))->toBeFalse();
});
