<?php

declare(strict_types = 1);

use Pekral\AiOlympus\Installer;
use Pekral\AiOlympus\InstallerAntigravity;
use Pekral\AiOlympus\InstallerFailure;
use Pekral\AiOlympus\InstallerFrontMatter;
use Pekral\AiOlympus\SyncCounts;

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
        $manifest = json_decode((string) file_get_contents($root . '/.agents/rules.json'), associative: true, depth: 512, flags: JSON_THROW_ON_ERROR);

        expect($exitCode)->toBe(0);
        $metadataValue = static function (string $content, string $key): string {
            expect(preg_match('/^' . preg_quote($key, '/') . ': (?<value>".*")$/m', $content, $matches))->toBe(1);

            return $matches['value'] ?? throw new RuntimeException("Generated Antigravity {$key} metadata is missing.");
        };

        expect($phpRule)->toContain('trigger: glob')->not->toContain('description:');
        expect(json_decode($metadataValue($phpRule, 'globs'), associative: true, depth: 512, flags: JSON_THROW_ON_ERROR))
            ->toBe('**/*.php');
        expect($alwaysRule)->toContain('trigger: always_on');
        expect($manifest)->toHaveKey('entries')->not->toHaveKey('inherits')->not->toHaveKey('exclude')->not->toHaveKey('include_only');
        expect($manifest['entries'])->toContain(['path' => '.agents/rules/php/core-standards.md']);
        expect($manifest['entries'])->not->toContain(['path' => '.agents/rules/ai-olympus-compatibility.md']);
        expect($agent)->toContain('name: "krang"')->toContain('model: inherit')->not->toContain('readonly:');
        expect($agent)->toContain('.agents/rules/ai-olympus-compatibility.md')->toContain('.codex/commands/_shared/krang-workflow.inc');
        expect($agent)->toContain('maps canonical `Task` availability and dispatch to documented `invoke_subagent`');
        expect($compatibility)->toContain('trigger: always_on')->toContain('`agents/<name>.md` → `.agents/agents/<name>.md`');
        expect($compatibility)->toContain('`@skills/<path>`, `<skills>/<path>`, `skills/<path>`, and `.claude/skills/<path>`');
        expect($compatibility)->toContain('`.claude/command-support/<path>` → `.codex/commands/<path>`');
        expect($compatibility)->toContain('checks `Task` availability')->toContain('`invoke_subagent`');
        expect($compatibility)->toContain('documented completion notification')->toContain('completed handoff');
        expect($compatibility)->toContain('`run_in_background`')->toContain('Do not pass Claude-only `Task` fields');
        expect($compatibility)->not->toContain('wait_for_subagent')->not->toContain('model:');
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
        $manifest = json_decode((string) file_get_contents($root . '/.agents/rules.json'), associative: true, depth: 512, flags: JSON_THROW_ON_ERROR);
        $manifestPaths = array_column($manifest['entries'], 'path');
        $sortedManifestPaths = $manifestPaths;
        sort($sortedManifestPaths, SORT_STRING);
        $ruleBody = static fn (string $content): string => preg_replace('/\\A---\\R.*?\\R---\\R/s', '', $content) ?? $content;
        $sources = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($sourceRoot, RecursiveDirectoryIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            if ($file instanceof SplFileInfo && $file->isFile() && $file->getSize() > 24_000) {
                $sources[] = $file;
            }
        }

        expect($exitCode)->toBe(0);
        expect($sources)->toHaveCount(13);
        expect($manifestPaths)->toBe($sortedManifestPaths);

        foreach ($manifestPaths as $path) {
            expect($path)->toStartWith('.agents/rules/')->not->toContain('..');
        }

        foreach ($sources as $source) {
            $relativePath = ltrim(str_replace($sourceRoot, '', $source->getPathname()), '/');
            $index = $root . '/.agents/rules/' . $relativePath;
            $parts = glob(substr($index, 0, -3) . '.part-*.md');
            sort($parts, SORT_STRING);

            expect($parts)->not->toBeEmpty();
            expect($manifestPaths)->toContain('.agents/rules/' . $relativePath);
            expect(strlen((string) file_get_contents($index)))->toBeLessThanOrEqual(24_000);
            expect(preg_match('//u', (string) file_get_contents($index)))->toBe(1);

            $metadataSeparator = strpos((string) file_get_contents($index), "---\n\n");
            expect($metadataSeparator)->not->toBeFalse();

            if ($metadataSeparator === false) {
                throw new RuntimeException('Generated Antigravity rule metadata separator is missing.');
            }

            $metadata = substr((string) file_get_contents($index), 0, $metadataSeparator + strlen("---\n\n"));
            expect($metadata)->toStartWith("---\ntrigger:");
            [$sourceFrontMatter] = InstallerFrontMatter::split((string) file_get_contents($source->getPathname()), $relativePath);
            $sourceGlobs = InstallerFrontMatter::paths($sourceFrontMatter);

            if ($sourceGlobs === []) {
                expect($metadata)->toBe("---\ntrigger: always_on\n---\n\n");
            } else {
                expect(preg_match('/^globs: (?<value>".*")$/m', $metadata, $metadataMatch))->toBe(1);
                $expectedGlobs = array_map(
                    static fn (string $glob): string => str_replace(
                        ['.claude/run/', '.codex/run/', '.claude/rules/', '.codex/rules/'],
                        ['.codex/run/', '.codex/run/', '.agents/rules/', '.agents/rules/'],
                        $glob,
                    ),
                    $sourceGlobs,
                );
                expect(json_decode($metadataMatch['value'], associative: true, depth: 512, flags: JSON_THROW_ON_ERROR))
                    ->toBe(implode(',', $expectedGlobs));
            }

            $bodies = [];

            foreach ($parts as $number => $part) {
                $content = (string) file_get_contents($part);

                expect(strlen($content))->toBeLessThanOrEqual(24_000);
                expect(preg_match('//u', $content))->toBe(1);
                expect($content)->toStartWith($metadata);
                expect((string) file_get_contents($index))->toContain(basename($part));
                expect($manifestPaths)->toContain('.agents/rules/' . ltrim(str_replace($root . '/.agents/rules', '', $part), '/'));
                expect(preg_match('/\\A(?<metadata>---\\n.*?\\n---\\n\\n)/s', $content, $capturedMetadata))->toBe(1);
                $bodies[] = substr($content, strlen($capturedMetadata['metadata']));
            }

            expect(implode('', $bodies))->toBe(InstallerFrontMatter::split(
                (string) file_get_contents($source->getPathname()),
                $relativePath,
            )[1]);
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
