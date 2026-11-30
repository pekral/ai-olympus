<?php

declare(strict_types = 1);

// A host project has no top-level `skills/` directory: the installer copies `skills/` to
// `.claude/skills/` (Claude Code) and `.agents/skills/` (Codex) and rewrites no content
// (`rules/general/general.md` *Installed script paths*). A command that starts with a bare
// `skills/_shared/<script>` therefore fails in every host project, and an agent that follows it
// can skip a step silently (issue #749: the gate ran without the machine lock).

/**
 * A command is an inline code span, or a line of a fenced block, whose first word is the script,
 * after an optional `$ `, environment assignments, `bash`/`sh`/`php`, or a shell operator
 * (`&&`, `||`, `|`, `;`, `$(`, `(`). A span that lists the script with another repository path
 * (`skills/...` or `commands/...`) is a list of clone-relative paths for the verifier, not a
 * command, and a span in the middle of a sentence (`git show <commit>:skills/_shared/<script>`)
 * names a path of the package source layout. Both stay bare on purpose.
 */
function installedScriptPathsCommandPattern(): string
{
    $prefix = '(?:\$ )?(?:[A-Z][A-Z0-9_]*=(?:<[^>]*>|"[^"]*"|\S+) )*(?:(?:bash|sh|php) )?"?';
    $start = '(?:\A\s*|(?:&&|\|\||\||;|\$\(|\()\s*)';

    return '/' . $start . $prefix . '\Kskills\/_shared\/[\w-]+\.(?:sh|php|jq|py)(?!\s+(?:skills|commands)\/)/';
}

/**
 * @return array<string, string> the shipped texts that agents read, by relative path
 */
function installedScriptPathsShippedTexts(): array
{
    return array_filter(
        packageTextFiles(),
        static fn (string $relativePath): bool => preg_match('#^(rules|agents|codex|commands|skills)/.*\.(md|inc|toml)$#', $relativePath) === 1,
        ARRAY_FILTER_USE_KEY,
    );
}

/**
 * These lines state the bare form on purpose: the Codex mapping of a bare `skills/<path>`, and the
 * lines that hand the verifier a path relative to a clone that ships the package.
 */
function installedScriptPathsStatesBareForm(string $line): bool
{
    $markers = [
        'A bare `skills/<path>`',
        '| Default branch ships the package |',
        'The path the verifier checks is `skills/_shared/',
        '- **Verify the seven files the script reads:**',
    ];

    return array_filter($markers, static fn (string $marker): bool => str_contains($line, $marker)) !== [];
}

/**
 * @return array<int, string> the code spans of a prose line, or the whole line inside a fenced block
 */
function installedScriptPathsSegments(string $line, bool $fenced): array
{
    if ($fenced) {
        return [$line];
    }

    preg_match_all('/`([^`]+)`/', $line, $matches);

    return $matches[1];
}

/**
 * @return array<int, array<int, string>> the candidate command spans of each line, by line number
 */
function installedScriptPathsSegmentsByLine(string $contents): array
{
    $byLine = [];
    $fenced = false;

    foreach (explode("\n", $contents) as $index => $line) {
        if (preg_match('/^\s*(```|~~~)/', $line) === 1) {
            $fenced = !$fenced;

            continue;
        }

        $byLine[$index + 1] = installedScriptPathsStatesBareForm($line) ? [] : installedScriptPathsSegments($line, $fenced);
    }

    return $byLine;
}

/**
 * @return array<int, string> `<line>: <command start>` of every bare command in one text
 */
function installedScriptPathsBareCommandsOf(string $contents): array
{
    $found = [];

    foreach (installedScriptPathsSegmentsByLine($contents) as $number => $segments) {
        foreach ($segments as $segment) {
            if (preg_match(installedScriptPathsCommandPattern(), $segment, $hit) === 1) {
                $found[] = $number . ': ' . $hit[0];
            }
        }
    }

    return $found;
}

/**
 * @return array<int, string> `<file>:<line>: <command start>`
 */
function installedScriptPathsBareCommands(): array
{
    $found = [];

    foreach (installedScriptPathsShippedTexts() as $relativePath => $contents) {
        $found = [...$found, ...array_map(static fn (string $hit): string => $relativePath . ':' . $hit, installedScriptPathsBareCommandsOf($contents))];
    }

    return $found;
}

/**
 * @return array<int, string> the file names of the scripts that a shipped text names as `<skills>/_shared/<name>`
 */
function installedScriptPathsNamedScripts(): array
{
    $names = [];

    foreach (installedScriptPathsShippedTexts() as $contents) {
        preg_match_all('#<skills>/_shared/([\w-]+\.(?:sh|php|jq|py))#', $contents, $matches);
        $names = [...$names, ...$matches[1]];
    }

    return array_values(array_unique($names));
}

/**
 * @param array<int, string> $scripts
 * @return array<int, string> the installed paths below `$skillsRoot` that do not exist
 */
function installedScriptPathsMissing(string $root, array $scripts, string $skillsRoot): array
{
    $paths = array_map(static fn (string $script): string => $skillsRoot . '/_shared/' . $script, $scripts);

    return array_values(array_filter($paths, static fn (string $path): bool => !is_file($root . '/' . $path)));
}

/**
 * @param array<int, string> $scripts
 * @return array<int, string> the installed paths below `$skillsRoot` whose bytes differ from the package source
 */
function installedScriptPathsRewritten(string $root, array $scripts, string $skillsRoot): array
{
    $paths = array_map(static fn (string $script): string => $skillsRoot . '/_shared/' . $script, $scripts);
    $packageDir = dirname(__DIR__, 2);

    return array_values(array_filter(
        $paths,
        static fn (string $path): bool => hash_file('sha256', $root . '/' . $path) !== hash_file(
            'sha256',
            $packageDir . '/skills/_shared/' . basename($path),
        ),
    ));
}

test('no shipped text starts a command with a bare skills/_shared script path', function (): void {
    expect(installedScriptPathsBareCommands())->toBe([]);
});

test('the guard recognises a bare command and lets the path forms of the package source layout pass', function (): void {
    $command = installedScriptPathsCommandPattern();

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
    $heading = "\n## Installed script paths\n";
    $owners = array_keys(array_filter(
        installedScriptPathsShippedTexts(),
        static fn (string $contents): bool => str_contains($contents, $heading),
    ));

    expect($owners)->toBe(['rules/general/general.md']);
    expect(packageSource('rules/general/general.md'))->toContain('`<skills>` is the installed skills directory');
});

test('every script a shipped text names as <skills>/_shared is installed unchanged below both skills roots', function (): void {
    $scripts = installedScriptPathsNamedScripts();

    // Without this the walk could stop finding references and the checks would pass vacuously.
    expect($scripts)->toContain('cr-header.sh');
    expect(count($scripts))->toBeGreaterThan(20);

    globalSkillsRunInstall([], seedHome: null, assert: static function (array $result) use ($scripts): void {
        expect($result['exitCode'])->toBe(0);
        expect(installedScriptPathsMissing($result['root'], $scripts, '.claude/skills'))->toBe([]);
        expect(installedScriptPathsMissing($result['root'], $scripts, '.agents/skills'))->toBe([]);
        expect(installedScriptPathsRewritten($result['root'], $scripts, '.claude/skills'))->toBe([]);
        expect(installedScriptPathsRewritten($result['root'], $scripts, '.agents/skills'))->toBe([]);
    });
});

test('a host project that keeps only one skills root still holds every named script there', function (): void {
    $scripts = installedScriptPathsNamedScripts();

    globalSkillsRunInstall([], seedHome: null, assert: static function (array $result) use ($scripts): void {
        installerRemoveDirectory($result['root'] . '/.agents');

        expect(installedScriptPathsMissing($result['root'], $scripts, '.claude/skills'))->toBe([]);
    });

    globalSkillsRunInstall([], seedHome: null, assert: static function (array $result) use ($scripts): void {
        installerRemoveDirectory($result['root'] . '/.claude');

        expect(installedScriptPathsMissing($result['root'], $scripts, '.agents/skills'))->toBe([]);
    });
});

test('a trusted-copy step never runs the host-root copy of a script', function (): void {
    $rule = packageSource('rules/general/general.md');

    expect($rule)->toContain('**A trusted copy is never the host-root copy.**')
        ->and($rule)->toContain('`<clone>/skills/...`, or `<clone>/<skills>/...` when the default branch ships no `skills/`')
        ->and($rule)->toContain('`skills/merge-github-pr/references/merge-exemptions.md` *The trusted classifier* item 6')
        ->and($rule)->toContain('never the copy of the other harness root');
});

test('the Codex entry points map the <skills> placeholder to the installed Codex skills root', function (): void {
    $mapping = '`<skills>/<path>` means `.agents/skills/<path>` (`.codex/rules/general/general.md` *Installed script paths*)';
    $found = glob(dirname(__DIR__, 2) . '/codex/agents/*.toml');
    $definitions = $found === false ? [] : $found;

    expect(packageSource('AGENTS.md'))->toContain($mapping);
    expect(count($definitions))->toBeGreaterThan(8);

    foreach ($definitions as $definition) {
        expect((string) file_get_contents($definition))->toContain($mapping);
    }
});
