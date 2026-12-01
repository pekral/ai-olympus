<?php

declare(strict_types = 1);

use Pekral\AiOlympus\Installer;

test('every canonical agent has a project-scoped Codex adapter', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $agentFiles = glob($packageDir . '/agents/*.md');
    $codexAgentFiles = glob($packageDir . '/codex/agents/*.toml');

    $expectedModels = [
        'april' => ['gpt-6-luna', 'medium'],
        'baxter' => ['gpt-6-luna', 'medium'],
        'bebop' => ['gpt-6-luna', 'high'],
        'casey' => ['gpt-6-luna', 'high'],
        'donatello' => ['gpt-5.6-terra', 'high'],
        'leonardo' => ['gpt-6.1-sol', 'high'],
        'shredder' => ['gpt-6.1-sol', 'high'],
        'michelangelo' => ['gpt-6-astra', 'high'],
        'raphael' => ['gpt-6-luna', 'medium'],
        'rocksteady' => ['gpt-6.1-sol', 'high'],
        'krang' => ['gpt-6.1-sol', 'high'],
        'splinter' => ['gpt-6.1-sol', 'high'],
    ];

    expect($agentFiles)->not->toBeFalse();
    expect($codexAgentFiles)->not->toBeFalse();

    $canonicalNames = array_map(static fn (string $path): string => basename($path, '.md'), is_array($agentFiles) ? $agentFiles : []);
    $codexNames = array_map(static fn (string $path): string => basename($path, '.toml'), is_array($codexAgentFiles) ? $codexAgentFiles : []);
    sort($canonicalNames);
    sort($codexNames);

    expect($codexNames)->toBe($canonicalNames);

    foreach (is_array($codexAgentFiles) ? $codexAgentFiles : [] as $codexAgentFile) {
        $name = basename($codexAgentFile, '.toml');
        $content = (string) file_get_contents($codexAgentFile);
        [$model, $reasoningEffort] = $expectedModels[$name];

        expect($content)->toContain('name = "' . $name . '"');
        expect($content)->toContain('description = "');
        expect($content)->toContain('developer_instructions = """');
        expect($content)->toContain('`.codex/agent-instructions/' . $name . '.md`');
        expect($content)->toContain('`.agents/skills/');
        expect($content)->toContain('`.codex/rules/');

        expect($content)->toContain('model = "' . $model . '"');
        expect($content)->toContain('model_reasoning_effort = "' . $reasoningEffort . '"');
        expect($content)->toContain('Default tier: `' . $model . '` at `' . $reasoningEffort . '` reasoning effort');
    }
});

test('Codex installation uses official project locations and keeps existing AGENTS.md', function (): void {
    $root = installerCreateProjectRoot();
    installerWriteFile($root . '/AGENTS.md', 'project-owned instructions');
    $cwd = getcwd();
    $originalCwd = $cwd !== false ? $cwd : '';

    try {
        chdir($root);
        ob_start();
        $exitCode = Installer::run(['ai-olympus', 'install', '--force']);
        ob_end_clean();

        expect($exitCode)->toBe(0);
        expect(file_get_contents($root . '/AGENTS.md'))->toBe('project-owned instructions');
        expect(is_file($root . '/.agents/skills/code-review/SKILL.md'))->toBeTrue();
        expect(is_file($root . '/.codex/agents/krang.toml'))->toBeTrue();
        expect(is_file($root . '/.codex/agent-instructions/krang.md'))->toBeTrue();
        expect(is_file($root . '/.codex/rules/php/core-standards.md'))->toBeTrue();
    } finally {
        if ($originalCwd !== '') {
            chdir($originalCwd);
        }

        installerRemoveDirectory($root);
    }
});

test('the bundled AGENTS.md teaches Codex how to load AI Olympus artifacts', function (): void {
    $content = (string) file_get_contents(dirname(__DIR__, 2) . '/AGENTS.md');

    expect($content)->toContain('`.codex/rules/`');
    expect($content)->toContain('`.agents/skills/`');
    expect($content)->toContain('`.codex/agents/`');
    expect($content)->toContain('`.codex/run/`');
    expect($content)->toContain('`$skill-name`');
});

test('install delivers every package TOML agent file unchanged and nothing else into the Codex agents directory', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $root = installerCreateProjectRoot();
    $cwd = getcwd();
    $originalCwd = $cwd !== false ? $cwd : '';

    try {
        chdir($root);
        ob_start();
        Installer::run(['ai-olympus', 'install']);
        ob_end_clean();

        $packageToml = glob($packageDir . '/codex/agents/*.toml');
        $installed = glob($root . '/.codex/agents/*');

        expect($packageToml)->not->toBeEmpty();
        expect(array_map(basename(...), is_array($installed) ? $installed : []))
            ->toBe(array_map(basename(...), is_array($packageToml) ? $packageToml : []));

        foreach (is_array($packageToml) ? $packageToml : [] as $source) {
            expect(file_get_contents($root . '/.codex/agents/' . basename($source)))->toBe(file_get_contents($source));
        }
    } finally {
        if ($originalCwd !== '') {
            chdir($originalCwd);
        }

        installerRemoveDirectory($root);
    }
});

test('the package text file listing carries the package TOML files and no TOML file outside the package', function (): void {
    $files = packageTextFiles();

    expect($files)->toHaveKey('codex/agents/krang.toml');
    expect($files['codex/agents/krang.toml'])->toBe(packageSource('codex/agents/krang.toml'));

    foreach (array_keys($files) as $path) {
        expect($path)->not->toStartWith('vendor/')
            ->and($path)->not->toStartWith('.claude/')
            ->and($path)->not->toStartWith('.codex/');
    }
});
