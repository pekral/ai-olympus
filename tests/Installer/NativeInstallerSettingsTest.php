<?php

declare(strict_types = 1);

use Pekral\AiOlympus\Installer;

/**
 * Runs the public PHP entry point. It delegates to the installed Rust `ai-team`
 * binary, so these assertions cover the real cross-language installation path.
 *
 * @param list<string> $arguments
 * @return array{exit: int, output: string}
 */
function nativeInstallerSettingsRun(string $root, array $arguments = []): array
{
    // Keep the installed executable separate from the fixture home used for settings.
    $previousHome = getenv('HOME');
    putenv('HOME=' . $root);
    $cwd = getcwd();

    try {
        chdir($root);
        ob_start();
        $exit = Installer::run(['ai-olympus', 'install', ...$arguments], TEST_AI_TEAM_BINARY);

        return ['exit' => $exit, 'output' => (string) ob_get_clean()];
    } finally {
        if ($previousHome === false || $previousHome === '') {
            putenv('HOME');
        } else {
            putenv('HOME=' . $previousHome);
        }

        if ($cwd !== false) {
            chdir($cwd);
        }
    }
}

test('the native installer leaves Claude settings untouched without an opt-in flag', function (): void {
    $root = installerCreateProjectRoot();

    try {
        $run = nativeInstallerSettingsRun($root);

        expect($run['exit'])->toBe(0)
            ->and($run['output'])->not->toContain('Allowed bundled-script permission')
            ->and($run['output'])->not->toContain('Disabled AI co-author attribution')
            ->and($run['output'])->not->toContain('Allowed subagent file writes')
            ->and($run['output'])->not->toContain('Denied outbound-network Bash commands')
            ->and(is_file($root . '/.claude/settings.json'))->toBeFalse()
            ->and(is_file($root . '/.claude/settings.local.json'))->toBeFalse();
    } finally {
        installerRemoveDirectory($root);
    }
});

test('the native installer applies opted-in settings without overwriting user entries and is idempotent', function (): void {
    $root = installerCreateProjectRoot();
    installerWriteFile(
        $root . '/.claude/settings.json',
        '{"theme":"dark","includeCoAuthoredBy":true,"permissions":{"allow":["Bash(git:*)"]}}',
    );
    installerWriteFile(
        $root . '/.claude/settings.local.json',
        '{"foreign":{},"permissions":{"allow":["Bash(status:*)"],"deny":["Bash(rm:*)"]}'
            . ',"hooks":{"PreToolUse":[{"hooks":[{"command":"/project/vendor/bin/agent-skills bash-guard"},{"command":"project-guard bash-guard"}]}]}}',
    );

    try {
        $first = nativeInstallerSettingsRun($root, [
            '--allow-bundled-scripts',
            '--disable-co-author-attribution',
            '--allow-subagent-writes',
            '--deny-network-bash',
        ]);
        $home = json_decode((string) file_get_contents($root . '/.claude/settings.json'), associative: true, depth: 512, flags: JSON_THROW_ON_ERROR);
        $local = json_decode(
            (string) file_get_contents($root . '/.claude/settings.local.json'),
            associative: true,
            depth: 512,
            flags: JSON_THROW_ON_ERROR,
        );
        assert(is_array($home) && is_array($local));
        assert(is_array($home['permissions']) && is_array($local['permissions']));
        assert(is_array($local['permissions']['allow']) && is_array($local['permissions']['deny']));
        assert(is_array($local['hooks']) && is_array($local['hooks']['PreToolUse']) && is_array($local['hooks']['PreToolUse'][0]));

        expect($first['exit'])->toBe(0)
            ->and($first['output'])->toContain('Allowed 2 bundled-script permission(s)')
            ->and($first['output'])->not->toContain('Disabled AI co-author attribution')
            ->and($first['output'])->toContain('Allowed subagent file writes')
            ->and($first['output'])->toContain('Denied outbound-network Bash commands')
            ->and($first['output'])->toContain('Removed 1 orphaned hook handler(s)')
            ->and($home['theme'])->toBe('dark')
            ->and($home['includeCoAuthoredBy'])->toBeTrue()
            ->and($home['permissions']['allow'])->toBe([
                'Bash(git:*)',
                'Bash(*skills/code-review-github/scripts/load-issue.sh *)',
                'Bash(*skills/code-review-jira/scripts/load-issue.sh *)',
            ])
            ->and($local['foreign'])->toBe([])
            ->and($local['permissions']['allow'][0])->toStartWith('Edit(/')
            ->and($local['permissions']['allow'][1])->toStartWith('Write(/')
            ->and($local['permissions']['allow'][2])->toBe('Bash(status:*)')
            ->and($local['permissions']['deny'][0])->toBe('Bash(rm:*)')
            ->and($local['hooks']['PreToolUse'][0]['hooks'])->toBe([['command' => 'project-guard bash-guard']]);

        $second = nativeInstallerSettingsRun($root, [
            '--allow-bundled-scripts',
            '--disable-co-author-attribution',
            '--allow-subagent-writes',
            '--deny-network-bash',
        ]);

        expect($second['exit'])->toBe(0)
            ->and($second['output'])->not->toContain('Allowed 2 bundled-script permission(s)')
            ->and($second['output'])->not->toContain('Allowed subagent file writes')
            ->and($second['output'])->not->toContain('Denied outbound-network Bash commands')
            ->and($second['output'])->not->toContain('orphaned hook handler');
    } finally {
        installerRemoveDirectory($root);
    }
});

test('the native installer adds the helper-agents default without changing canonical Composer formatting', function (): void {
    $root = installerCreateProjectRoot();
    $composer = "{\n  \"name\": \"acme/app\",\n  \"extra\": {\n    \"ai-olympus\": {\n      \"voice\": \"technical\"\n    }\n  }\n}\n";
    installerWriteFile($root . '/composer.json', $composer);
    installerWriteFile($root . '/composer.lock', '{"content-hash":"old"}');

    try {
        $run = nativeInstallerSettingsRun($root);

        expect($run['exit'])->toBe(0)
            ->and($run['output'])->toContain('Added "helper-agents": true to extra.ai-olympus')
            ->and($run['output'])->toContain('composer.lock is now out of date')
            ->and((string) file_get_contents($root . '/composer.json'))->toBe(
                "{\n  \"name\": \"acme/app\",\n  \"extra\": {\n    \"ai-olympus\": {\n      \"voice\": \"technical\",\n"
                    . "      \"helper-agents\": true\n    }\n  }\n}\n",
            );
    } finally {
        installerRemoveDirectory($root);
    }
});
