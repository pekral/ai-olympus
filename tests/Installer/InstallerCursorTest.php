<?php

declare(strict_types = 1);

use Pekral\AiOlympus\Installer;
use Tests\Support\StderrCapture;

test('install generates Cursor rule files from canonical rules', function (): void {
    $root = installerCreateProjectRoot();
    $cwd = getcwd();
    $originalCwd = $cwd !== false ? $cwd : '';

    try {
        chdir($root);
        ob_start();
        $exitCode = Installer::run(['ai-olympus', 'install']);
        ob_end_clean();

        $phpRule = (string) file_get_contents($root . '/.cursor/rules/php/core-standards.mdc');
        $alwaysRule = (string) file_get_contents($root . '/.cursor/rules/general/general.mdc');
        $orchestrationRule = (string) file_get_contents($root . '/.cursor/rules/compound-engineering/orchestration.mdc');
        $codeReviewRule = (string) file_get_contents($root . '/.cursor/rules/code-review/general.mdc');
        $metadataValue = static function (string $content, string $key): string {
            expect(preg_match('/^' . preg_quote($key, '/') . ': (?<value>".*")$/m', $content, $matches))->toBe(1);

            return $matches['value'] ?? throw new RuntimeException("Generated Cursor {$key} metadata is missing.");
        };

        expect($exitCode)->toBe(0);
        expect(json_decode($metadataValue($phpRule, 'description'), associative: true, depth: 512, flags: JSON_THROW_ON_ERROR))
            ->toBe('Unified coding standards for PHP/Laravel projects');
        expect($phpRule)->toContain('alwaysApply: false');
        expect(json_decode($metadataValue($phpRule, 'globs'), associative: true, depth: 512, flags: JSON_THROW_ON_ERROR))
            ->toBe('**/*.php');
        expect($phpRule)->not->toContain("paths:\n");
        expect($phpRule)->toContain('## Naming');
        expect($alwaysRule)->toContain('alwaysApply: true');
        expect(json_decode($metadataValue($orchestrationRule, 'globs'), associative: true, depth: 512, flags: JSON_THROW_ON_ERROR))
            ->toBe('.codex/run/**');
        expect(json_decode($metadataValue($codeReviewRule, 'globs'), associative: true, depth: 512, flags: JSON_THROW_ON_ERROR))
            ->toBe('.cursor/rules/code-review/**');
    } finally {
        if ($originalCwd !== '') {
            chdir($originalCwd);
        }

        installerRemoveDirectory($root);
    }
});

test('install generates native Cursor agent wrappers from canonical role prompts', function (): void {
    $root = installerCreateProjectRoot();
    $cwd = getcwd();
    $originalCwd = $cwd !== false ? $cwd : '';

    try {
        chdir($root);
        ob_start();
        $exitCode = Installer::run(['ai-olympus', 'install']);
        ob_end_clean();

        $agent = (string) file_get_contents($root . '/.cursor/agents/krang.md');
        $compatibility = (string) file_get_contents($root . '/.cursor/rules/ai-olympus-compatibility.mdc');

        expect($exitCode)->toBe(0);
        expect($agent)->toContain('name: "krang"');
        expect($agent)->toContain('model: inherit');
        expect($agent)->not->toContain('readonly:');
        expect($agent)->toContain('.cursor/rules/compound-engineering/orchestration.mdc');
        expect($agent)->toContain('.codex/commands/_shared/krang-workflow.inc');
        expect($agent)->toContain('.cursor/rules/ai-olympus-compatibility.mdc');
        expect($compatibility)->toContain('alwaysApply: true');
        expect($compatibility)->toContain('`agents/<name>.md` → `.cursor/agents/<name>.md`');
        expect($compatibility)->toContain('`@rules/<path>.md`');
        expect($compatibility)->toContain('`@rules/code-review/general.md` → `.cursor/rules/code-review/general.mdc`');
        expect($compatibility)->toContain('keep a terminal `.mdc` unchanged');
        expect($compatibility)->toContain('`@skills/<path>`, `<skills>/<path>`, `skills/<path>`, and `.claude/skills/<path>`');
        expect($compatibility)->toContain('→ `.agents/skills/<path>`');
        expect($compatibility)->toContain('`@commands/<path>`');
        expect($compatibility)->toContain('`.claude/command-support/<path>` → `.codex/commands/<path>`');
        expect($compatibility)->toContain('`.claude/run/` and `.codex/run/` → `.codex/run/`');
        expect($compatibility)->toContain(
            'gate_scratch_path cursor-private-run .codex/run .codex/run .codex/run/.cursor-private-probe "$1" && gate_no_symlink "$1"',
        );
        expect($compatibility)->not->toContain('→ `.cursor/run/`');
    } finally {
        if ($originalCwd !== '') {
            chdir($originalCwd);
        }

        installerRemoveDirectory($root);
    }
});

test('install always copies generated Cursor targets even with symlink mode', function (): void {
    $root = installerCreateProjectRoot();
    $cwd = getcwd();
    $originalCwd = $cwd !== false ? $cwd : '';

    try {
        chdir($root);
        ob_start();
        $exitCode = Installer::run(['ai-olympus', 'install', '--symlink']);
        ob_end_clean();

        expect($exitCode)->toBe(0);
        expect(is_file($root . '/.cursor/rules/php/core-standards.mdc'))->toBeTrue();
        expect(is_link($root . '/.cursor/rules/php/core-standards.mdc'))->toBeFalse();
        expect(is_file($root . '/.cursor/agents/krang.md'))->toBeTrue();
        expect(is_link($root . '/.cursor/agents/krang.md'))->toBeFalse();
    } finally {
        if ($originalCwd !== '') {
            chdir($originalCwd);
        }

        installerRemoveDirectory($root);
    }
});

test('install keeps a user Cursor target until force is requested', function (): void {
    $root = installerCreateProjectRoot();
    $cursorRule = $root . '/.cursor/rules/php/core-standards.mdc';
    installerWriteFile($cursorRule, 'user Cursor rule');
    $cwd = getcwd();
    $originalCwd = $cwd !== false ? $cwd : '';

    try {
        chdir($root);
        ob_start();
        $firstExit = Installer::run(['ai-olympus', 'install']);
        ob_end_clean();
        $preserved = file_get_contents($cursorRule);

        ob_start();
        $forcedExit = Installer::run(['ai-olympus', 'install', '--force']);
        ob_end_clean();

        expect($firstExit)->toBe(0);
        expect($forcedExit)->toBe(0);
        expect($preserved)->toBe('user Cursor rule');
        expect(file_get_contents($cursorRule))->not->toBe('user Cursor rule');
    } finally {
        if ($originalCwd !== '') {
            chdir($originalCwd);
        }

        installerRemoveDirectory($root);
    }
});

test('install prunes obsolete files from Cursor generated directories', function (): void {
    $root = installerCreateProjectRoot();
    $orphan = $root . '/.cursor/rules/obsolete.mdc';
    installerWriteFile($orphan, 'obsolete');
    $cwd = getcwd();
    $originalCwd = $cwd !== false ? $cwd : '';

    try {
        chdir($root);
        ob_start();
        $exitCode = Installer::run(['ai-olympus', 'install', '--prune']);
        ob_end_clean();

        expect($exitCode)->toBe(0);
        expect(file_exists($orphan))->toBeFalse();
    } finally {
        if ($originalCwd !== '') {
            chdir($originalCwd);
        }

        installerRemoveDirectory($root);
    }
});

test('install refuses a Cursor target directory symlink', function (): void {
    $root = installerCreateProjectRoot();
    $outside = installerCreateProjectRoot();
    $cwd = getcwd();
    $originalCwd = $cwd !== false ? $cwd : '';
    symlink($outside, $root . '/.cursor');

    try {
        chdir($root);
        ob_start();
        [$exitCode, $stderr] = StderrCapture::run(static fn (): int => Installer::run(['ai-olympus', 'install']));
        ob_end_clean();

        expect($exitCode)->toBe(1);
        expect($stderr)->toContain('Refusing to write Cursor files through symlinked target path');
        expect(is_dir($outside . '/rules'))->toBeFalse();
        expect(is_dir($outside . '/agents'))->toBeFalse();
    } finally {
        if ($originalCwd !== '') {
            chdir($originalCwd);
        }

        installerRemoveDirectory($root);
        installerRemoveDirectory($outside);
    }
})->skip(installerSymlinkUnsupported());
