<?php

declare(strict_types = 1);

use Pekral\AiOlympus\Installer;

test('install with prune removes files from target that no longer exist in source', function (): void {
    $root = installerCreateProjectRoot();
    $cwd = getcwd();
    $originalCwd = $cwd !== false ? $cwd : '';

    try {
        chdir($root);

        ob_start();
        Installer::run(['ai-olympus', 'install']);
        ob_end_clean();

        installerWriteFile($root . '/.claude/skills/orphaned-skill/SKILL.md', 'orphaned content');

        ob_start();
        Installer::run(['ai-olympus', 'install', '--prune']);
        ob_end_clean();

        expect(is_file($root . '/.claude/skills/code-review/SKILL.md'))->toBeTrue();
        expect(is_file($root . '/.claude/skills/orphaned-skill/SKILL.md'))->toBeFalse();
        expect(is_dir($root . '/.claude/skills/orphaned-skill'))->toBeFalse();
    } finally {
        if ($originalCwd !== '') {
            chdir($originalCwd);
        }

        installerRemoveDirectory($root);
    }
});

test('install without prune keeps orphaned files in target', function (): void {
    $root = installerCreateProjectRoot();
    installerWriteFile($root . '/.claude/skills/orphaned-skill/SKILL.md', 'orphaned content');
    $cwd = getcwd();
    $originalCwd = $cwd !== false ? $cwd : '';

    try {
        chdir($root);
        ob_start();
        Installer::run(['ai-olympus', 'install']);
        $output = ob_get_clean();

        expect(is_file($root . '/.claude/skills/orphaned-skill/SKILL.md'))->toBeTrue();
        expect($output)->toContain('1 file(s) across the target directories no longer exist in source. Re-run with --prune to remove them.');
    } finally {
        if ($originalCwd !== '') {
            chdir($originalCwd);
        }

        installerRemoveDirectory($root);
    }
});

test('the orphan report names which target directory the orphan is in (PR #150 CR fix — Minor 2)', function (): void {
    $root = installerCreateProjectRoot();
    installerWriteFile($root . '/.claude/skills/orphaned-skill/SKILL.md', 'orphaned content');
    $cwd = getcwd();
    $originalCwd = $cwd !== false ? $cwd : '';

    try {
        chdir($root);
        ob_start();
        Installer::run(['ai-olympus', 'install']);
        $output = ob_get_clean();

        // Appended after the pinned sentence (never replacing it) — the reader no longer has to
        // guess which of the (up to six) target directories to inspect before running --prune.
        // realpath(): `getcwd()` (used internally to resolve the project root) canonicalizes
        // symlinks in the path (e.g. macOS's /tmp -> /private/tmp), so the reported target must
        // be compared against the same resolved form, not the raw temp-dir path.
        expect($output)->toContain(
            '1 file(s) across the target directories no longer exist in source. Re-run with --prune to remove them. (' . realpath(
                $root,
            ) . '/.claude/skills)',
        );
    } finally {
        if ($originalCwd !== '') {
            chdir($originalCwd);
        }

        installerRemoveDirectory($root);
    }
});

test('install with prune also removes rules that no longer exist in source', function (): void {
    $root = installerCreateProjectRoot();
    $cwd = getcwd();
    $originalCwd = $cwd !== false ? $cwd : '';

    try {
        chdir($root);

        ob_start();
        Installer::run(['ai-olympus', 'install']);
        ob_end_clean();

        installerWriteFile($root . '/.claude/rules/removed.mdc', 'removed rule');

        ob_start();
        Installer::run(['ai-olympus', 'install', '--prune']);
        ob_end_clean();

        expect(is_file($root . '/.claude/rules/php/core-standards.md'))->toBeTrue();
        expect(is_file($root . '/.claude/rules/removed.mdc'))->toBeFalse();
    } finally {
        if ($originalCwd !== '') {
            chdir($originalCwd);
        }

        installerRemoveDirectory($root);
    }
});

test('install with prune reports pruned file count in output', function (): void {
    $root = installerCreateProjectRoot();
    $cwd = getcwd();
    $originalCwd = $cwd !== false ? $cwd : '';

    try {
        chdir($root);

        ob_start();
        Installer::run(['ai-olympus', 'install']);
        ob_end_clean();

        installerWriteFile($root . '/.claude/skills/drop-skill/SKILL.md', 'drop');

        ob_start();
        Installer::run(['ai-olympus', 'install', '--prune']);
        $output = ob_get_clean();

        expect($output)->toContain('1 pruned');
        expect($output)->not->toContain('Re-run with --prune');
    } finally {
        if ($originalCwd !== '') {
            chdir($originalCwd);
        }

        installerRemoveDirectory($root);
    }
});

test('reportInstallSummary places each counter in its own distinct message (PR #150 CR fix — InstallSummary DTO)', function (): void {
    $root = installerCreateProjectRoot();
    // A distinct HOME (never equal to the project root) keeps `~/.claude/skills` and
    // `<project>/.claude/skills` genuinely separate targets, so the orphaned file created below
    // exists in exactly one of them — an accidental identical-path collision would double-count it.
    $home = installerCreateProjectRoot();
    $homeEnv = getenv('HOME');
    $homeBefore = $homeEnv !== false && $homeEnv !== '' ? $homeEnv : getenv('USERPROFILE');
    putenv('HOME=' . $home);

    if (getenv('USERPROFILE') !== false) {
        putenv('USERPROFILE=' . $home);
    }

    $cwd = getcwd();
    $originalCwd = $cwd !== false ? $cwd : '';

    try {
        chdir($root);
        ob_start();
        Installer::run(['ai-olympus', 'install'], TEST_AI_TEAM_BINARY);
        ob_end_clean();

        // A stale target file makes the orphan count exactly 1, distinct from the pruned count
        // (0, no --prune) and the permission count (2, from --allow-bundled-scripts below) — three
        // simultaneous, distinct counters in one run, each landing in its own sentence. Reverting
        // InstallSummary's named properties back to the old 5-positional-parameter signature would
        // let a reordering silently misreport at least one of these.
        installerWriteFile($root . '/.claude/skills/orphaned-skill/SKILL.md', 'orphaned content');

        ob_start();
        Installer::run(['ai-olympus', 'install', '--allow-bundled-scripts'], TEST_AI_TEAM_BINARY);
        $output = ob_get_clean();

        expect($output)->toContain('0 pruned');
        expect($output)->toContain('1 file(s) across the target directories no longer exist in source. Re-run with --prune to remove them.');
        expect($output)->toContain('Allowed 2 bundled-script permission(s) in ~/.claude/settings.json.');
    } finally {
        installerRestoreEnvAndCleanup($homeBefore, $originalCwd, $root);
        installerRemoveDirectory($home);
    }
});
