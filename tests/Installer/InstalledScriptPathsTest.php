<?php

declare(strict_types = 1);

// A host project has no top-level `skills/` or `commands/` directory: the installer copies `skills/` to
// `.claude/skills/` (Claude Code) and `.agents/skills/` (Codex), and `commands/` to
// `.claude/command-support/` (Claude Code) and `.codex/commands/` (Codex), and rewrites no content
// (`rules/general/general.md` *Installed script paths*). A command that starts with a bare
// `skills/_shared/<script>` or `commands/_shared/<script>` therefore fails in every host project, and
// an agent that follows it can skip a step silently (issues #749 and #755: the gate ran without the
// machine lock).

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

    return '/' . $start . $prefix . '\K(?:skills|commands)\/_shared\/(?:[\w-]+\/)?[\w-]+\.(?:sh|php|jq|py)(?!\s+(?:skills|commands)\/)/';
}

/**
 * @return array<string, string> the shipped texts that agents read, by relative path
 */
function installedScriptPathsShippedTexts(): array
{
    return array_filter(
        packageTextFiles(),
        static fn (string $relativePath): bool => $relativePath === 'AGENTS.md'
            || preg_match('#^(rules|agents|codex|commands|skills)/.*\.(md|inc|toml)$#', $relativePath) === 1,
        ARRAY_FILTER_USE_KEY,
    );
}

/**
 * These lines state the bare form on purpose: the Codex mapping of a bare `skills/<path>` or `commands/<path>`, and the
 * lines that hand the verifier a path relative to a clone that ships the package.
 */
function installedScriptPathsStatesBareForm(string $line): bool
{
    $markers = [
        'A bare `skills/<path>`',
        'names a shipped script by a **bare** path',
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
 * @return array<int, string> the paths below `_shared/` of the scripts that a shipped text names as `<$placeholder>/_shared/<name>`
 */
function installedScriptPathsNamedScripts(string $placeholder = 'skills'): array
{
    $names = [];

    foreach (installedScriptPathsShippedTexts() as $contents) {
        preg_match_all('#<' . $placeholder . '>/_shared/((?:[\w-]+/)?[\w-]+\.(?:sh|php|jq|py))#', $contents, $matches);
        $names = [...$names, ...$matches[1]];
    }

    return array_values(array_unique($names));
}

/**
 * @param array<int, string> $scripts
 * @return array<int, string> the installed paths below `$installedRoot` that do not exist
 */
function installedScriptPathsMissing(string $root, array $scripts, string $installedRoot): array
{
    $paths = array_map(static fn (string $script): string => $installedRoot . '/_shared/' . $script, $scripts);

    return array_values(array_filter($paths, static fn (string $path): bool => !is_file($root . '/' . $path)));
}

/**
 * @param array<int, string> $scripts
 * @param string $sourceRoot the package directory the installed root is copied from (`skills` or `commands`)
 * @return array<int, string> the installed paths below `$installedRoot` whose bytes differ from the package source
 */
function installedScriptPathsRewritten(string $root, array $scripts, string $installedRoot, string $sourceRoot = 'skills'): array
{
    $packageDir = dirname(__DIR__, 2);
    $rewritten = [];

    foreach ($scripts as $script) {
        $installed = hash_file('sha256', $root . '/' . $installedRoot . '/_shared/' . $script);
        $source = hash_file('sha256', $packageDir . '/' . $sourceRoot . '/_shared/' . $script);

        if ($installed !== $source) {
            $rewritten[] = $installedRoot . '/_shared/' . $script;
        }
    }

    return $rewritten;
}

test('no shipped text starts a command with a bare skills/_shared or commands/_shared script path', function (): void {
    expect(installedScriptPathsBareCommands())->toBe([]);
});

test('the guard recognises a bare command and lets the path forms of the package source layout pass', function (): void {
    $command = installedScriptPathsCommandPattern();

    expect(preg_match($command, 'skills/_shared/assert-current-repo.sh <URL>'))->toBe(1);
    expect(preg_match($command, 'commands/_shared/run-gate.sh --exclusive --command "<command>"'))->toBe(1);
    expect(preg_match($command, 'AUDIT_TRAIL_ROLE=krang commands/_shared/audit-trail.sh run -- gh pr close 5'))->toBe(1);
    expect(preg_match($command, 'x=$(commands/_shared/state-path.sh --key a)'))->toBe(1);
    expect(preg_match($command, '<commands>/_shared/run-gate.sh --exclusive'))->toBe(0);
    expect(preg_match($command, '<clone>/commands/_shared/classify-risk.sh <arguments>'))->toBe(0);
    expect(preg_match($command, 'git show "${TIP:?}:commands/_shared/read-manifest.sh"'))->toBe(0);
    expect(preg_match($command, 'commands/_shared/read-manifest.sh skills/_shared/cr-header.sh'))->toBe(0);
    expect(preg_match($command, 'commands/_shared/krang-workflow.inc'))->toBe(0);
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
    expect(packageSource('rules/general/general.md'))->toContain('`<commands>` is the installed command directory');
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

test('every script a shipped text names as <commands>/_shared is installed unchanged below both command roots', function (): void {
    $scripts = installedScriptPathsNamedScripts('commands');

    // Without this the walk could stop finding references and the checks would pass vacuously.
    expect($scripts)->toContain('run-gate.sh');
    expect(count($scripts))->toBeGreaterThan(20);

    globalSkillsRunInstall([], seedHome: null, assert: static function (array $result) use ($scripts): void {
        expect($result['exitCode'])->toBe(0);
        expect(installedScriptPathsMissing($result['root'], $scripts, '.claude/command-support'))->toBe([]);
        expect(installedScriptPathsMissing($result['root'], $scripts, '.codex/commands'))->toBe([]);
        expect(installedScriptPathsRewritten($result['root'], $scripts, '.claude/command-support', 'commands'))->toBe([]);
        expect(installedScriptPathsRewritten($result['root'], $scripts, '.codex/commands', 'commands'))->toBe([]);
    });
});

test('a trusted-copy step never runs the host-root copy of a script', function (): void {
    $rule = packageSource('rules/general/general.md');

    expect($rule)->toContain('**A trusted copy is never the host-root copy.**')
        ->and($rule)->toContain('`<clone>/skills/...`, or `<clone>/<skills>/...` when the default branch ships no `skills/`')
        ->and($rule)->toContain('`skills/merge-github-pr/references/merge-exemptions.md` *The trusted classifier* item 6')
        ->and($rule)->toContain('never the copy of the other harness root')
        ->and($rule)->toContain('The untouched clone runs `<clone>/commands/_shared/<name>`. When the default branch ships no `commands/`, it runs')
        ->and($rule)->toContain(
            '`<clone>/.claude/command-support/_shared/<name>` or `<clone>/.codex/commands/_shared/<name>`, chosen by the layout the clone holds',
        )
        ->and($rule)->toContain('never by the `<commands>` of the running harness')
        ->and($rule)->toContain('except a trusted-copy step, which never uses `<commands>`');
});

test('the Codex entry points map the <skills> and <commands> placeholders to the installed Codex roots', function (): void {
    $mapping = '`<skills>/<path>` means `.agents/skills/<path>` (`.codex/rules/general/general.md` *Installed script paths*)';
    $commandsMapping = '`<commands>/<path>` means `.codex/commands/<path>`';
    $found = glob(dirname(__DIR__, 2) . '/codex/agents/*.toml');
    $definitions = $found === false ? [] : $found;

    expect(packageSource('AGENTS.md'))->toContain($mapping)->toContain($commandsMapping);
    expect(count($definitions))->toBeGreaterThan(8);

    foreach ($definitions as $definition) {
        expect((string) file_get_contents($definition))->toContain($mapping)->toContain($commandsMapping);
    }
});

test('no shipped text resolves a trusted copy through the placeholder of the running harness', function (): void {
    $found = array_keys(array_filter(
        installedScriptPathsShippedTexts(),
        static fn (string $contents): bool => str_contains($contents, '<clone>/<commands>'),
    ));

    expect($found)->toBe([]);
});
