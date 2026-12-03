<?php

declare(strict_types = 1);

use Pekral\AiOlympus\Installer;
use Pekral\AiOlympus\InstallerAntigravity;
use Pekral\AiOlympus\InstallerCursor;
use Pekral\AiOlympus\InstallerFailure;
use Pekral\AiOlympus\InstallerFrontMatter;
use Pekral\AiOlympus\SyncCounts;
use Tests\Support\CursorFilesystemFixture;

test('install generates documented Antigravity rules, manifest, and wrappers', function (): void {
    $root = installerCreateProjectRoot();
    $cwd = getcwd();
    $originalCwd = $cwd !== false ? $cwd : '';

    try {
        chdir($root);
        ob_start();
        $exitCode = Installer::run(['ai-olympus', 'install']);
        ob_end_clean();

        $phpRule = (string) file_get_contents($root . '/.agents/rules/php/core-standards.md');
        $alwaysRule = (string) file_get_contents($root . '/.agents/rules/general/general.md');
        $compatibility = (string) file_get_contents($root . '/.agents/rules/ai-olympus-compatibility.md');
        $agent = (string) file_get_contents($root . '/.agents/agents/krang.md');
        $entries = antigravityManifestEntries($root);

        expect($exitCode)->toBe(0);
        expect($phpRule)->toContain('trigger: glob');
        expect($phpRule)->not->toContain('description:');
        expect(json_decode(antigravityMetadataValue($phpRule, 'globs'), associative: true, depth: 512, flags: JSON_THROW_ON_ERROR))
            ->toBe('**/*.php');
        expect($alwaysRule)->toContain('trigger: always_on');
        expect($entries)->toContain(['path' => '.agents/rules/php/core-standards.md']);
        expect($entries)->not->toContain(['path' => '.agents/rules/ai-olympus-compatibility.md']);
        expect($agent)->toContain('name: "krang"')->toContain('model: inherit');
        expect($agent)->not->toContain('readonly:');
        expect($agent)->toContain('.agents/rules/ai-olympus-compatibility.md')->toContain('.codex/commands/_shared/krang-workflow.inc');
        expect($agent)->toContain('maps canonical `Task` availability and dispatch to documented `invoke_subagent`');
        expect($compatibility)->toContain('trigger: always_on')->toContain('`agents/<name>.md` → `.agents/agents/<name>.md`');
        expect($compatibility)->toContain('`@skills/<path>`, `<skills>/<path>`, `skills/<path>`, and `.claude/skills/<path>`');
        expect($compatibility)->toContain('`.claude/command-support/<path>` → `.codex/commands/<path>`');
        expect($compatibility)->toContain('checks `Task` availability')->toContain('`invoke_subagent`');
        expect($compatibility)->toContain('documented completion notification')->toContain('completed handoff');
        expect($compatibility)->toContain('`run_in_background`')->toContain('Do not pass Claude-only `Task` fields');
        expect($compatibility)->not->toContain('wait_for_subagent');
        expect($compatibility)->not->toContain('model:');
        expect($compatibility)->toContain(
            'gate_scratch_path antigravity-private-run .codex/run .codex/run .codex/run/.antigravity-private-probe "$1" && gate_no_symlink "$1"',
        );
        expect($compatibility)->not->toContain('→ `.agents/run/`');
    } finally {
        if ($originalCwd !== '') {
            chdir($originalCwd);
        }

        installerRemoveDirectory($root);
    }
});

test('Antigravity splits oversized canonical rules without losing UTF-8 content', function (): void {
    $root = installerCreateProjectRoot();
    $cwd = getcwd();
    $originalCwd = $cwd !== false ? $cwd : '';

    try {
        chdir($root);
        ob_start();
        $exitCode = Installer::run(['ai-olympus', 'install']);
        ob_end_clean();

        $sourceRoot = dirname(__DIR__, 2) . '/rules';
        $entries = antigravityManifestEntries($root);
        $manifestPaths = array_column($entries, 'path');
        $sortedManifestPaths = $manifestPaths;
        sort($sortedManifestPaths, SORT_STRING);
        $sources = oversizedAntigravitySources($sourceRoot);

        expect($exitCode)->toBe(0);
        expect($sources)->toHaveCount(13);
        expect($manifestPaths)->toBe($sortedManifestPaths);

        foreach ($manifestPaths as $path) {
            expect($path)->toStartWith('.agents/rules/');
            expect($path)->not->toContain('..');
        }

        foreach ($sources as $source) {
            $relativePath = ltrim(str_replace($sourceRoot, '', $source->getPathname()), '/');
            expectAntigravityRuleParts($root, $relativePath, (string) file_get_contents($source->getPathname()), $manifestPaths);
        }
    } finally {
        if ($originalCwd !== '') {
            chdir($originalCwd);
        }

        installerRemoveDirectory($root);
    }
});

test('Antigravity generated files preserve user content until force and copy in symlink mode', function (): void {
    $root = installerCreateProjectRoot();
    $rule = $root . '/.agents/rules/php/core-standards.md';
    installerWriteFile($rule, 'user Antigravity rule');
    $cwd = getcwd();
    $originalCwd = $cwd !== false ? $cwd : '';

    try {
        chdir($root);
        ob_start();
        $firstExit = Installer::run(['ai-olympus', 'install', '--symlink']);
        ob_end_clean();
        $preserved = file_get_contents($rule);

        ob_start();
        $forcedExit = Installer::run(['ai-olympus', 'install', '--force']);
        ob_end_clean();

        expect($firstExit)->toBe(0);
        expect($forcedExit)->toBe(0);
        expect($preserved)->toBe('user Antigravity rule');
        expect(file_get_contents($rule))->not->toBe('user Antigravity rule');
        expect(is_file($root . '/.agents/agents/krang.md'))->toBeTrue();
        expect(is_link($root . '/.agents/agents/krang.md'))->toBeFalse();
    } finally {
        if ($originalCwd !== '') {
            chdir($originalCwd);
        }

        installerRemoveDirectory($root);
    }
});

test('Antigravity generated prune only walks native rules and wrappers', function (): void {
    $root = installerCreateProjectRoot();
    $rule = $root . '/.agents/rules/obsolete.md';
    $agent = $root . '/.agents/agents/obsolete.md';
    $skill = $root . '/.agents/skills/custom/SKILL.md';
    installerWriteFile($rule, 'obsolete rule');
    installerWriteFile($agent, 'obsolete agent');
    installerWriteFile($skill, 'user skill');
    $cwd = getcwd();
    $originalCwd = $cwd !== false ? $cwd : '';

    try {
        $counts = InstallerAntigravity::install($root, force: false, prune: true);

        expect($counts->pruned)->toBe(2);
        expect(file_exists($rule))->toBeFalse();
        expect(file_exists($agent))->toBeFalse();
        expect(file_get_contents($skill))->toBe('user skill');
    } finally {
        if ($originalCwd !== '') {
            chdir($originalCwd);
        }

        installerRemoveDirectory($root);
    }
});

test('Antigravity refuses a root target symlink', function (): void {
    $root = installerCreateProjectRoot();
    $outside = installerCreateProjectRoot();
    symlink($outside, $root . '/.agents');

    try {
        expect(static fn (): SyncCounts => InstallerAntigravity::install($root, force: false, prune: false))
            ->toThrow(InstallerFailure::class);
        expect(is_dir($outside . '/rules'))->toBeFalse();
        expect(is_dir($outside . '/agents'))->toBeFalse();
    } finally {
        installerRemoveDirectory($root);
        installerRemoveDirectory($outside);
    }
})->skip(installerSymlinkUnsupported());

test('Antigravity refuses a nested generated target symlink', function (): void {
    $root = installerCreateProjectRoot();
    $outside = installerCreateProjectRoot();
    installerEnsureDirectory($root . '/.agents/rules');
    symlink($outside, $root . '/.agents/rules/code-review');

    try {
        expect(static fn (): SyncCounts => InstallerAntigravity::install($root, force: false, prune: false))
            ->toThrow(InstallerFailure::class);
        expect(is_file($outside . '/core-analysis.md'))->toBeFalse();
    } finally {
        installerRemoveDirectory($root);
        installerRemoveDirectory($outside);
    }
})->skip(installerSymlinkUnsupported());

/**
 * @return list<array{path: string}>
 */
function antigravityManifestEntries(string $root): array
{
    $manifest = json_decode((string) file_get_contents($root . '/.agents/rules.json'), associative: true, depth: 512, flags: JSON_THROW_ON_ERROR);

    if (!is_array($manifest) || !is_array($manifest['entries'] ?? null)) {
        throw new RuntimeException('The generated rules manifest must contain an entries array.');
    }

    expect($manifest)->not->toHaveKey('inherits');
    expect($manifest)->not->toHaveKey('exclude');
    expect($manifest)->not->toHaveKey('include_only');
    $entries = [];

    foreach ($manifest['entries'] as $entry) {
        if (!is_array($entry) || !is_string($entry['path'] ?? null)) {
            throw new RuntimeException('Each generated rules manifest entry must contain a string path.');
        }

        $entries[] = $entry;
    }

    return $entries;
}

/**
 * @return non-empty-string
 */
function antigravityMetadataPrefix(string $content): string
{
    expect(preg_match('/\A(?<metadata>---\n.*?\n---\n\n)/s', $content, $matches))->toBe(1);

    return $matches['metadata'] ?? throw new RuntimeException('Generated Antigravity rule metadata is missing.');
}

function antigravityMetadataValue(string $content, string $key): string
{
    expect(preg_match('/^' . preg_quote($key, '/') . ': (?<value>".*")$/m', $content, $matches))->toBe(1);

    return $matches['value'] ?? throw new RuntimeException("Generated Antigravity {$key} metadata is missing.");
}

/**
 * @return list<\SplFileInfo>
 */
function oversizedAntigravitySources(string $sourceRoot): array
{
    $sources = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($sourceRoot, RecursiveDirectoryIterator::SKIP_DOTS));

    foreach ($iterator as $file) {
        if ($file instanceof SplFileInfo && $file->isFile() && $file->getSize() > 24_000) {
            $sources[] = $file;
        }
    }

    return $sources;
}

/**
 * @param array<int, string> $manifestPaths
 */
function expectAntigravityRuleParts(string $root, string $relativePath, string $sourceContent, array $manifestPaths): void
{
    $index = $root . '/.agents/rules/' . $relativePath;
    $parts = glob(substr($index, 0, -3) . '.part-*.md');

    if ($parts === false) {
        throw new RuntimeException("Cannot list the generated rule parts for {$relativePath}.");
    }

    $indexContent = (string) file_get_contents($index);
    sort($parts, SORT_STRING);

    expect($parts)->not->toBeEmpty();
    expect($manifestPaths)->toContain('.agents/rules/' . $relativePath);
    expect(strlen($indexContent))->toBeLessThanOrEqual(24_000);
    expect(preg_match('//u', $indexContent))->toBe(1);

    [$sourceFrontMatter, $sourceBody] = InstallerFrontMatter::split($sourceContent, $relativePath);
    $metadata = expectAntigravityPartMetadata($indexContent, $sourceFrontMatter);
    $bodies = [];

    foreach ($parts as $part) {
        $content = (string) file_get_contents($part);

        expect(strlen($content))->toBeLessThanOrEqual(24_000);
        expect(preg_match('//u', $content))->toBe(1);
        expect($content)->toStartWith($metadata);
        expect($indexContent)->toContain(basename($part));
        expect($manifestPaths)->toContain('.agents/rules/' . ltrim(str_replace($root . '/.agents/rules', '', $part), '/'));
        $bodies[] = substr($content, strlen(antigravityMetadataPrefix($content)));
    }

    expect(implode('', $bodies))->toBe($sourceBody);
}

/**
 * @return non-empty-string
 */
function expectAntigravityPartMetadata(string $indexContent, string $sourceFrontMatter): string
{
    $metadata = antigravityMetadataPrefix($indexContent);
    expect($metadata)->toStartWith("---\ntrigger:");
    $sourceGlobs = InstallerFrontMatter::paths($sourceFrontMatter);

    if ($sourceGlobs === []) {
        expect($metadata)->toBe("---\ntrigger: always_on\n---\n\n");
    } else {
        $expectedGlobs = array_map(
            static fn (string $glob): string => str_replace(
                ['.claude/run/', '.codex/run/', '.claude/rules/', '.codex/rules/'],
                ['.codex/run/', '.codex/run/', '.agents/rules/', '.agents/rules/'],
                $glob,
            ),
            $sourceGlobs,
        );
        expect(json_decode(antigravityMetadataValue($metadata, 'globs'), associative: true, depth: 512, flags: JSON_THROW_ON_ERROR))
            ->toBe(implode(',', $expectedGlobs));
    }

    return $metadata;
}

test('Cursor and Antigravity preserve agent metadata text and trim its surrounding tabs and quotes', function (): void {
    CursorFilesystemFixture::run(function (CursorFilesystemFixture $fixture): void {
        installerWriteFile($fixture->package() . '/agents/test.md', "---\nname: test\ndescription: \"text\"\t\n---\nPrompt");
        InstallerCursor::install($fixture->root, force: false, prune: false);
        InstallerAntigravity::install($fixture->root, force: false, prune: false);

        foreach (['.cursor', '.agents'] as $directory) {
            $agent = (string) file_get_contents($fixture->root . '/' . $directory . '/agents/test.md');
            expect($agent)->toContain("\nname: \"test\"\ndescription: \"text\"\n");
        }
    });
});

test('Antigravity ignores non-Markdown sources and nested agent definitions', function (): void {
    CursorFilesystemFixture::run(function (CursorFilesystemFixture $fixture): void {
        foreach (['rules/extra/schema.json', 'agents/schema.json', 'agents/nested/hidden.md'] as $path) {
            installerWriteFile($fixture->package() . '/' . $path, 'asset');
        }

        InstallerAntigravity::install($fixture->root, force: false, prune: false);

        $target = $fixture->root . '/.agents';
        expect(is_file($target . '/rules/api/general.md'))->toBeTrue();
        expect(file_exists($target . '/rules/extra/schema.json'))->toBeFalse();
        expect(file_exists($target . '/agents'))->toBeFalse();
        expect((string) file_get_contents($target . '/rules.json'))->not->toContain('schema.json');
    });
});

test('Antigravity reports an unreadable package source before writing native files', function (string $relativePath): void {
    CursorFilesystemFixture::run(function (CursorFilesystemFixture $fixture) use ($relativePath): void {
        $source = $fixture->package() . '/' . $relativePath;
        installerEnsureDirectory(dirname($source));
        expect(symlink($fixture->package() . '/missing.md', $source))->toBeTrue();
        set_error_handler(static fn (int $severity, string $message): bool => $severity === E_WARNING && str_contains($message, $source));

        try {
            expect(static fn (): SyncCounts => InstallerAntigravity::install($fixture->root, force: false, prune: false))
                ->toThrow(InstallerFailure::class, 'Cannot read Antigravity source: ' . $source . '.');
        } finally {
            restore_error_handler();
        }

        expect(file_exists($fixture->root . '/.agents/rules.json'))->toBeFalse();
    });
})->with(['rule' => ['rules/unreadable.md'], 'agent' => ['agents/unreadable.md']]);

test('Antigravity moves a four-byte character intact to the next rule part at the byte limit', function (): void {
    CursorFilesystemFixture::run(function (CursorFilesystemFixture $fixture): void {
        $metadata = "---\ntrigger: always_on\n---\n\n";
        $prefix = str_repeat('a', 24_000 - strlen($metadata) - 2);
        installerWriteFile($fixture->package() . '/rules/edge.md', "---\ndescription: Byte boundary\n---\n" . $prefix . '🌍end');
        InstallerAntigravity::install($fixture->root, force: false, prune: false);

        $target = $fixture->root . '/.agents/rules/edge';
        expect(file_get_contents($target . '.part-001.md'))->toBe($metadata . $prefix);
        expect(file_get_contents($target . '.part-002.md'))->toBe($metadata . '🌍end');
        expect((string) file_get_contents($target . '.md'))->toContain('edge.part-001.md', 'edge.part-002.md');
    });
});

test('Antigravity refuses a rule that cannot be represented within the native byte limit', function (int $budget, string $body, string $error): void {
    CursorFilesystemFixture::run(function (CursorFilesystemFixture $fixture) use ($budget, $body, $error): void {
        $emptyMetadata = "---\ntrigger: glob\nglobs: \"\"\n---\n\n";
        $glob = str_repeat('g', 24_000 - strlen($emptyMetadata) - $budget);
        installerWriteFile($fixture->package() . '/rules/edge.md', "---\npaths:\n  - \"{$glob}\"\n---\n" . $body);

        expect(static fn (): SyncCounts => InstallerAntigravity::install($fixture->root, force: false, prune: false))
            ->toThrow(InstallerFailure::class, $error);
        expect(file_exists($fixture->root . '/.agents/rules/edge.md'))->toBeFalse();
    });
})->with([
    'a code point needs more bytes than a part holds' => [1, '🌍', 'Cannot fit a UTF-8 character in Antigravity rule edge.md.'],
    'index and metadata exceed the cap' => [100, str_repeat('a', 400), 'Antigravity rule index exceeds 24000 bytes: edge.md.'],
    'metadata fills the entire file' => [0, 'x', 'Antigravity metadata leaves no room for rule edge.md.'],
]);
