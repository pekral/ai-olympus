<?php

declare(strict_types = 1);

use Pekral\AiOlympus\TuiProvider;
use Symfony\Component\Process\Process;

it('restores the saved provider, model and effort without asking again', function (): void {
    $root = installerCreateProjectRoot();
    installerWriteFile($root . '/.agents/skills/agent-voice/SKILL.md', 'fixture');
    installerWriteFile($root . '/codex', <<<'SH'
#!/bin/sh
if [ "$1 $2" = "debug models" ]; then
    echo probe >> probes
    echo '{"models":[{"slug":"saved-codex","visibility":"list","supported_reasoning_levels":[{"effort":"high"}]}]}'
else
    printf 'received:' >> received
    printf ' <%s>' "$@" >> received
fi
SH);
    chmod($root . '/codex', 0755);
    $command = [PHP_BINARY, __DIR__ . '/../bin/ai-olympus-tui'];
    $environment = ['AI_OLYMPUS_HOME' => $root . '/preferences', 'PATH' => $root];
    $first = new Process($command, $root, $environment);
    $second = new Process($command, $root, $environment);
    $first->setInput("2\n2\n2\nq\n");
    $second->setInput("1\n/agent-voice\n1\n\nTask\ny\nq\n");

    try {
        $first->mustRun();
        $saved = (string) file_get_contents($root . '/preferences/tui-provider');
        file_put_contents($root . '/preferences/tui-provider', '{"effort":"high","model":"saved-codex","provider":"codex"}' . PHP_EOL);
        $second->mustRun();
        $received = (string) file_get_contents($root . '/received');
        $probes = (string) file_get_contents($root . '/probes');
    } finally {
        installerRemoveDirectory($root);
    }

    expect($saved)->toContain('"provider":"codex"', '"model":"saved-codex"', '"effort":"high"')
        ->and($second->getOutput())->toContain('Codex · saved-codex · high')
        ->and(str_contains($second->getOutput(), 'Choose AI provider'))->toBeFalse()
        ->and(str_contains($second->getOutput(), 'Choose model'))->toBeFalse()
        ->and($probes)->toBe("probe\n")
        ->and($received)->toContain('<--model> <saved-codex> <-c> <model_reasoning_effort="high"> <$agent-voice Task>');
});

it('uses a legacy provider preference only to preselect the first selection', function (): void {
    $root = installerCreateProjectRoot();
    installerWriteFile($root . '/preferences/tui-provider', "codex\n");
    $process = new Process([PHP_BINARY, __DIR__ . '/../bin/ai-olympus-tui'], $root, [
        'AI_OLYMPUS_HOME' => $root . '/preferences',
        'PATH' => $root,
    ]);
    $process->setInput("\nq\n");

    try {
        $process->mustRun();
    } finally {
        installerRemoveDirectory($root);
    }

    expect($process->getOutput())->toContain('Choose AI provider', '›  2   Codex', 'model list unavailable');
});

it('validates stored model and effort before restoring a session', function (string $model, string $effort, bool $valid): void {
    $root = installerCreateProjectRoot();
    $home = getenv('AI_OLYMPUS_HOME');
    $profile = ['provider' => 'codex', 'model' => $model, 'effort' => $effort];

    try {
        putenv('AI_OLYMPUS_HOME=' . $root);
        installerWriteFile($root . '/tui-provider', json_encode($profile, JSON_THROW_ON_ERROR));
        $preference = TuiProvider::preference();
        expect($preference?->model)->toBe($valid ? $model : null)
            ->and($preference?->effort)->toBe($valid ? $effort : null);
    } finally {
        putenv($home === false ? 'AI_OLYMPUS_HOME' : 'AI_OLYMPUS_HOME=' . $home);
        installerRemoveDirectory($root);
    }
})->with([
    ['gpt-5.4', 'high', true],
    ['--invalid', 'high', false],
    ['model', "high\ninvalid", false],
]);

it('rejects incomplete stored model configuration before starting a provider', function (): void {
    $root = installerCreateProjectRoot();
    installerWriteFile($root . '/preferences/tui-provider', '{"effort":"high","model":null,"provider":"codex"}' . PHP_EOL);
    $home = getenv('AI_OLYMPUS_HOME');

    try {
        putenv('AI_OLYMPUS_HOME=' . $root . '/preferences');

        expect(TuiProvider::preference())->toBeNull();
    } finally {
        putenv($home === false ? 'AI_OLYMPUS_HOME' : 'AI_OLYMPUS_HOME=' . $home);
        installerRemoveDirectory($root);
    }
});

it('keeps the confirmed session provider when a preference is invalid or cannot be saved', function (): void {
    $root = installerCreateProjectRoot();
    installerWriteFile($root . '/preferences/tui-provider', 'unknown');
    $command = [PHP_BINARY, __DIR__ . '/../bin/ai-olympus-tui'];
    $invalid = new Process($command, $root, ['AI_OLYMPUS_HOME' => $root . '/preferences', 'PATH' => $root]);
    $invalid->setInput("2\n1\n1\nq\n");
    $blocked = new Process($command, $root, ['AI_OLYMPUS_HOME' => $root . '/composer.json', 'PATH' => $root]);
    $blocked->setInput("1\n4\n2\n1\n1\nq\n");

    try {
        $invalid->mustRun();
        $blocked->mustRun();
    } finally {
        installerRemoveDirectory($root);
    }

    expect($invalid->getOutput())->toContain('Choose AI provider', 'Codex · CLI default')
        ->and($blocked->getOutput())->toContain('Could not save provider, model and effort.', 'Claude Code · CLI default');
});
