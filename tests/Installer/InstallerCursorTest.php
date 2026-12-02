<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

use RuntimeException;
use Tests\Support\StderrCapture;

use function file_get_contents as nativeFileGetContents;
use function file_put_contents as nativeFilePutContents;
use function is_dir as nativeIsDir;
use function unlink as nativeUnlink;

class_exists(InstallerCursor::class);

final class CursorFilesystemFixture extends InstallerCursorAdapter
{

    /**
     * @var array<string, string|false>
     */
    private array $readResponses = [];

    /**
     * @var array<string, int|false>
     */
    private array $writeResponses = [];

    /**
     * @var array<string, bool>
     */
    private array $deleteResponses = [];

    private ?string $agentsSource;

    public function __construct(private readonly string $rulesSource, string $agentsSource)
    {
        $this->agentsSource = $agentsSource;
    }

    public function failRead(string $path): void
    {
        $this->readResponses[$path] = false;
    }

    public function replaceRead(string $path, string $content): void
    {
        $this->readResponses[$path] = $content;
    }

    public function failWrite(string $path): void
    {
        $this->writeResponses[$path] = false;
    }

    public function failDelete(string $path): void
    {
        $this->deleteResponses[$path] = false;
    }

    public function withoutAgents(): void
    {
        $this->agentsSource = null;
    }

    public function rulesSource(string $root): string
    {
        return $this->rulesSource;
    }

    public function agentsSource(): ?string
    {
        return $this->agentsSource;
    }

    public function read(string $filename): string|false
    {
        return $this->readResponses[$filename] ?? nativeFileGetContents($filename);
    }

    public function write(string $filename, string $content): int|false
    {
        return $this->writeResponses[$filename] ?? nativeFilePutContents($filename, $content);
    }

    public function directoryExists(string $path): bool
    {
        return nativeIsDir($path);
    }

    public function delete(string $path): bool
    {
        return $this->deleteResponses[$path] ?? nativeUnlink($path);
    }

}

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

function cursorInstallerTest(callable $scenario): void
{
    $root = installerCreateProjectRoot();
    $cwd = getcwd();
    $originalCwd = $cwd !== false ? $cwd : '';
    $filesystem = new CursorFilesystemFixture(dirname(__DIR__, 2) . '/rules', dirname(__DIR__, 2) . '/agents');

    try {
        chdir($root);
        $scenario($root, $filesystem);
    } finally {
        if ($originalCwd !== '') {
            chdir($originalCwd);
        }

        installerRemoveDirectory($root);
    }
}

function cursorInstallerRun(string $root, bool $force, bool $prune, InstallerCursorAdapter $adapter): SyncCounts
{
    return InstallerCursor::install($root, $force, $prune, $adapter);
}

test('install reports inaccessible Cursor sources', function (string $source): void {
    cursorInstallerTest(function (string $root, CursorFilesystemFixture $filesystem) use ($source): void {
        $filesystem->failRead($source);

        expect(static fn (): SyncCounts => cursorInstallerRun($root, force: false, prune: false, adapter: $filesystem))
            ->toThrow(InstallerFailure::class, 'Cannot read generated Cursor source: ' . $source . '.');
    });
})->with([
    'agent' => [dirname(__DIR__, 2) . '/agents/krang.md'],
    'rule' => [dirname(__DIR__, 2) . '/rules/php/core-standards.md'],
]);

test('install rejects invalid Cursor rule metadata', function (string $content): void {
    cursorInstallerTest(function (string $root, CursorFilesystemFixture $filesystem) use ($content): void {
        $filesystem->replaceRead(dirname(__DIR__, 2) . '/rules/php/core-standards.md', $content);

        expect(static fn (): SyncCounts => cursorInstallerRun($root, force: false, prune: false, adapter: $filesystem))
            ->toThrow(InstallerFailure::class, 'Invalid generated Cursor metadata: php/core-standards.md.');
    });
})->with([
    'missing description' => ["---\npaths:\n  - \"**/*.php\"\n---\n\nbody"],
    'missing front matter' => ['invalid'],
]);

test('install reports a Cursor target write failure', function (): void {
    cursorInstallerTest(function (string $root, CursorFilesystemFixture $filesystem): void {
        $target = $root . '/.cursor/rules/api/general.mdc';
        $filesystem->failWrite($target);

        expect(static fn (): SyncCounts => cursorInstallerRun($root, force: false, prune: false, adapter: $filesystem))
            ->toThrow(InstallerFailure::class, 'Cannot write generated Cursor target: ' . $target . '.');
    });
});

test('install leaves an existing Cursor target when force cannot remove it', function (): void {
    cursorInstallerTest(function (string $root, CursorFilesystemFixture $filesystem): void {
        $target = $root . '/.cursor/rules/api/general.mdc';
        cursorInstallerRun($root, force: false, prune: false, adapter: $filesystem);
        $filesystem->failDelete($target);

        expect(static fn (): SyncCounts => cursorInstallerRun($root, force: true, prune: false, adapter: $filesystem))
            ->toThrow(InstallerFailure::class, 'Cannot remove: ' . $target);
        expect(is_file($target))->toBeTrue();
    });
});

test('install refuses to replace a Cursor target directory with force', function (): void {
    cursorInstallerTest(function (string $root, CursorFilesystemFixture $filesystem): void {
        $target = $root . '/.cursor/rules/api/general.mdc';
        installerEnsureDirectory($target);

        expect(static fn (): SyncCounts => cursorInstallerRun($root, force: true, prune: false, adapter: $filesystem))
            ->toThrow(InstallerFailure::class, 'Cannot remove: ' . $target);
        expect(is_dir($target))->toBeTrue();
    });
});

test('install reports an orphaned Cursor target that prune cannot remove', function (): void {
    cursorInstallerTest(function (string $root, CursorFilesystemFixture $filesystem): void {
        $orphan = $root . '/.cursor/rules/obsolete.mdc';
        cursorInstallerRun($root, force: false, prune: false, adapter: $filesystem);
        installerWriteFile($orphan, 'obsolete');
        $filesystem->failDelete($orphan);

        expect(static fn (): SyncCounts => cursorInstallerRun($root, force: false, prune: true, adapter: $filesystem))
            ->toThrow(InstallerFailure::class, 'Cannot remove: ' . $orphan);
        expect(is_file($orphan))->toBeTrue();
    });
});

test('install accepts a package without Cursor agent sources', function (): void {
    cursorInstallerTest(function (string $root, CursorFilesystemFixture $filesystem): void {
        $filesystem->withoutAgents();
        cursorInstallerRun($root, force: false, prune: true, adapter: $filesystem);

        expect(is_dir($root . '/.cursor/rules'))->toBeTrue();
        expect(is_dir($root . '/.cursor/agents'))->toBeFalse();
    });
});

test('install preserves an empty user Cursor directory during prune', function (): void {
    cursorInstallerTest(function (string $root, CursorFilesystemFixture $filesystem): void {
        $directory = $root . '/.cursor/rules/user-directory';
        cursorInstallerRun($root, force: false, prune: false, adapter: $filesystem);
        installerEnsureDirectory($directory);
        cursorInstallerRun($root, force: false, prune: true, adapter: $filesystem);

        expect(is_dir($directory))->toBeTrue();
    });
});
