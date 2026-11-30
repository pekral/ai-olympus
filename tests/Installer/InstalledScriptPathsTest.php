<?php

declare(strict_types = 1);

use Pekral\AiOlympus\Installer;
use Tests\Support\StderrCapture;

// A host project has no top-level `skills/` directory: the installer copies `skills/` to
// `.claude/skills/` (Claude Code) and `.agents/skills/` (Codex) and rewrites no content
// (`rules/general/general.md` *Installed script paths*). A command that starts with a bare
// `skills/_shared/<script>` therefore fails in every host project, and an agent that follows it
// can skip a step silently (issue #749: the gate ran without the machine lock).

/**
 * Finds every command of a shipped text that starts with a bare `skills/_shared/<script>`.
 *
 * A command is an inline code span, or a line of a fenced block, whose first word is the script,
 * after an optional `$ `, environment assignments, `bash`/`sh`/`php`, or a shell operator
 * (`&&`, `||`, `|`, `;`, `$(`, `(`). A span that lists the script with another repository path
 * (`skills/...` or `commands/...`) is a list of clone-relative paths for the verifier, not a
 * command, and a span in the middle of a sentence (`git show <commit>:skills/_shared/<script>`)
 * names a path of the package source layout. Both stay bare on purpose.
 *
 * @return array<int, string> `<file>:<line>: <command start>`
 */
function installedScriptPathsBareCommands(): array
{
    $prefix = '(?:\$ )?(?:[A-Z][A-Z0-9_]*=(?:<[^>]*>|"[^"]*"|\S+) )*(?:(?:bash|sh|php) )?"?';
    $command = '/(?:\A\s*|(?:&&|\|\||\||;|\$\(|\()\s*)' . $prefix . '\Kskills\/_shared\/[\w-]+\.(?:sh|php|jq|py)(?!\s+(?:skills|commands)\/)/';
    $found = [];

    foreach (packageTextFiles() as $relativePath => $contents) {
        if (preg_match('#^(rules|agents|codex|commands|skills)/.*\.(md|inc|toml)$#', $relativePath) !== 1) {
            continue;
        }

        $fenced = false;

        foreach (explode("\n", $contents) as $index => $line) {
            if (preg_match('/^\s*(```|~~~)/', $line) === 1) {
                $fenced = !$fenced;

                continue;
            }

            // These lines state the bare form on purpose: the Codex mapping of a bare `skills/<path>`,
            // and the lines that hand the verifier a path relative to a clone that ships the package.
            foreach (['A bare `skills/<path>`', '| Default branch ships the package |', 'The path the verifier checks is `skills/_shared/', '- **Verify the seven files the script reads:**'] as $bareOnPurpose) {
                if (str_contains($line, $bareOnPurpose)) {
                    continue 2;
                }
            }

            $segments = [$line];

            if (!$fenced) {
                preg_match_all('/`([^`]+)`/', $line, $matches);
                $segments = $matches[1];
            }

            foreach ($segments as $segment) {
                if (preg_match($command, $segment, $hit) === 1) {
                    $found[] = $relativePath . ':' . ($index + 1) . ': ' . $hit[0];
                }
            }
        }
    }

    return $found;
}

test('no shipped text starts a command with a bare skills/_shared script path', function (): void {
    expect(installedScriptPathsBareCommands())->toBe([]);
});

test('the guard recognises a bare command and lets the path forms of the package source layout pass', function (): void {
    $command = '/(?:\A\s*|(?:&&|\|\||\||;|\$\(|\()\s*)(?:\$ )?(?:[A-Z][A-Z0-9_]*=(?:<[^>]*>|"[^"]*"|\S+) )*(?:(?:bash|sh|php) )?"?\Kskills\/_shared\/[\w-]+\.(?:sh|php|jq|py)(?!\s+(?:skills|commands)\/)/';

    expect(preg_match($command, 'skills/_shared/assert-current-repo.sh <URL>'))->toBe(1);
    expect(preg_match($command, 'AUDIT_TRAIL_FILE=<abs .audit path> skills/_shared/cr-header.sh --report <file>'))->toBe(1);
    expect(preg_match($command, 'bash skills/_shared/quiet-run-check.sh verify'))->toBe(1);
    expect(preg_match($command, 'x=$(skills/_shared/state-path.sh --key a)'))->toBe(1);
    expect(preg_match($command, '<skills>/_shared/assert-current-repo.sh <URL>'))->toBe(0);
    expect(preg_match($command, '<clone>/skills/_shared/cr-header.sh --report <file>'))->toBe(0);
    expect(preg_match($command, 'git show "${TIP:?}:skills/_shared/verify-installed-copy.sh"'))->toBe(0);
    expect(preg_match($command, 'skills/_shared/cr-header.sh skills/_shared/review-trust.jq'))->toBe(0);
});

test('the resolution rule of the installed script paths is stated once', function (): void {
    $heading = '## Installed script paths';
    $owners = [];

    foreach (packageTextFiles() as $relativePath => $contents) {
        if (preg_match('#^(rules|agents|codex|commands|skills)/.*\.(md|inc|toml)$#', $relativePath) === 1
            && str_contains($contents, "\n" . $heading . "\n")
        ) {
            $owners[] = $relativePath;
        }
    }

    expect($owners)->toBe(['rules/general/general.md']);
    expect(packageSource('rules/general/general.md'))->toContain('`<skills>` is the installed skills directory');
});

test('every script a shipped text names as <skills>/_shared resolves in a host project with either skills root', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $scripts = [];

    foreach (packageTextFiles() as $relativePath => $contents) {
        if (preg_match('#^(rules|agents|codex|commands|skills)/.*\.(md|inc|toml)$#', $relativePath) !== 1) {
            continue;
        }

        preg_match_all('#<skills>/_shared/([\w-]+\.(?:sh|php|jq|py))#', $contents, $matches);

        foreach ($matches[1] as $script) {
            $scripts[$script] = true;
        }
    }

    // Without this the walk could stop finding references and the loop would pass vacuously.
    expect($scripts)->toHaveKey('cr-header.sh');
    expect(count($scripts))->toBeGreaterThan(20);

    $root = installerCreateProjectRoot();
    $home = installerCreateProjectRoot();
    $homeEnv = getenv('HOME');
    $homeBefore = $homeEnv !== false && $homeEnv !== '' ? $homeEnv : getenv('USERPROFILE');
    $cwd = getcwd();
    $originalCwd = $cwd !== false ? $cwd : '';
    putenv('HOME=' . $home);
    putenv('USERPROFILE=' . $home);

    try {
        chdir($root);
        ob_start();
        [$exitCode] = StderrCapture::run(static fn (): int => Installer::run(['ai-olympus', 'install']));
        ob_end_clean();

        expect($exitCode)->toBe(0);

        $missing = [];
        $rewritten = [];

        foreach (array_keys($scripts) as $script) {
            foreach (['.claude/skills', '.agents/skills'] as $skillsRoot) {
                $installed = $root . '/' . $skillsRoot . '/_shared/' . $script;

                if (!is_file($installed)) {
                    $missing[] = $skillsRoot . '/_shared/' . $script;

                    continue;
                }

                // The install copies the file as it is, so the trusted-copy check still verifies it.
                if (hash_file('sha256', $installed) !== hash_file('sha256', $packageDir . '/skills/_shared/' . $script)) {
                    $rewritten[] = $skillsRoot . '/_shared/' . $script;
                }
            }
        }

        expect($missing)->toBe([]);
        expect($rewritten)->toBe([]);

        // A host project that keeps only one skills root still holds every script there.
        installerRemoveDirectory($root . '/.agents');

        foreach (array_keys($scripts) as $script) {
            expect(is_file($root . '/.claude/skills/_shared/' . $script))->toBeTrue();
        }
    } finally {
        installerRestoreEnvAndCleanup($homeBefore, $originalCwd, $root);
        installerRemoveDirectory($home);
    }
});
