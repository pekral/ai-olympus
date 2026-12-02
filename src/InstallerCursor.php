<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

use Closure;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

class InstallerCursorAdapter
{

    public function rulesSource(string $root): string
    {
        return InstallerPath::resolveRulesSource($root);
    }

    public function agentsSource(): ?string
    {
        return InstallerPath::resolveAgentsSource();
    }

    public function read(string $filename): string|false
    {
        return file_get_contents($filename);
    }

    public function write(string $filename, string $content): int|false
    {
        return file_put_contents($filename, $content);
    }

    public function directoryExists(string $path): bool
    {
        return is_dir($path);
    }

    public function delete(string $path): bool
    {
        return unlink($path);
    }

}

final class InstallerCursor
{

    public static function install(string $root, bool $force, bool $prune, ?InstallerCursorAdapter $adapter = null): SyncCounts
    {
        $adapter ??= new InstallerCursorAdapter();
        $target = $root . '/.cursor';
        self::ensureDirectory($root, $target);

        $rules = self::rules($adapter->rulesSource($root), $adapter);
        $compatibility = ['rules/ai-olympus-compatibility.mdc' => self::compatibilityRule()];
        $agentsSource = $adapter->agentsSource();
        $agents = $agentsSource === null ? [] : self::agents($agentsSource, $adapter);
        $files = $rules + $compatibility + $agents;
        $copied = self::writeFiles(
            $files,
            static function (string $relativePath, string $content) use ($root, $target, $force, $adapter): bool {
                $destination = $target . '/' . $relativePath;
                self::ensureDirectory($root, dirname($destination));

                if ((file_exists($destination) || is_link($destination)) && !$force) {
                    return false;
                }

                return self::writeFile($destination, $content, $adapter);
            },
        );
        $pruned = $prune ? self::prune($root, $target, array_keys($files), $adapter) : 0;
        $orphans = $prune ? [] : self::orphans($root, $target, array_keys($files), $adapter);

        return new SyncCounts(
            copied: $copied,
            pruned: $pruned,
            orphaned: count($orphans),
            orphanedTargets: $orphans === [] ? [] : [$target],
        );
    }

    /**
     * @return array<string, string>
     */
    private static function rules(string $source, InstallerCursorAdapter $adapter): array
    {
        $rules = [];
        $ruleFiles = array_filter(
            InstallerPruner::listSourceFiles($source),
            static fn (string $relativePath): bool => str_ends_with($relativePath, '.md'),
        );

        foreach ($ruleFiles as $relativePath) {
            $content = $adapter->read($source . '/' . $relativePath);

            if ($content === false) {
                throw InstallerFailure::generatedReadFailed($source . '/' . $relativePath);
            }

            $rules['rules/' . substr($relativePath, 0, -3) . '.mdc'] = self::cursorRule($content, $relativePath);
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    private static function agents(string $source, InstallerCursorAdapter $adapter): array
    {
        $agents = [];
        $agentFiles = array_filter(
            InstallerPruner::listSourceFiles($source),
            static fn (string $relativePath): bool => dirname($relativePath) === '.' && str_ends_with($relativePath, '.md'),
        );

        foreach ($agentFiles as $relativePath) {
            $content = $adapter->read($source . '/' . $relativePath);

            if ($content === false) {
                throw InstallerFailure::generatedReadFailed($source . '/' . $relativePath);
            }

            $agents['agents/' . $relativePath] = self::cursorAgent($content, $relativePath);
        }

        return $agents;
    }

    private static function cursorRule(string $content, string $relativePath): string
    {
        [$frontMatter, $body] = self::splitFrontMatter($content, $relativePath);
        $description = self::frontMatterValue($frontMatter, 'description', $relativePath);
        $globs = self::cursorGlobs(self::paths($frontMatter));
        $metadata = ['description: ' . json_encode($description, JSON_THROW_ON_ERROR)];

        if ($globs === []) {
            $metadata[] = 'alwaysApply: true';
        } else {
            $metadata[] = 'alwaysApply: false';
            $metadata[] = 'globs: ' . json_encode(implode(',', $globs), JSON_THROW_ON_ERROR);
        }

        return "---\n" . implode("\n", $metadata) . "\n---\n\n" . $body;
    }

    private static function cursorAgent(string $content, string $relativePath): string
    {
        [$frontMatter, $body] = self::splitFrontMatter($content, $relativePath);
        $name = self::frontMatterValue($frontMatter, 'name', $relativePath);
        $description = self::frontMatterValue($frontMatter, 'description', $relativePath);

        return "---\nname: " . json_encode($name, JSON_THROW_ON_ERROR)
            . "\ndescription: " . json_encode($description, JSON_THROW_ON_ERROR)
            . "\nmodel: inherit\n---\n\n"
            . self::cursorBootstrap()
            . self::cursorPaths($body);
    }

    private static function cursorBootstrap(): string
    {
        return "## Cursor compatibility\n\n"
            . "The installed always-apply rule `.cursor/rules/ai-olympus-compatibility.mdc` defines aliases and the private-write preflight.\n"
            . "It applies to this wrapper and every imported shared contract.\n\n";
    }

    private static function compatibilityRule(): string
    {
        return "---\ndescription: \"AI Olympus Cursor compatibility aliases\"\nalwaysApply: true\n---\n\n"
            . "# AI Olympus Cursor compatibility\n\n"
            . "Apply these aliases in native Cursor entries and every imported shared role, skill, rule, or command contract:\n"
            . "- `agents/<name>.md` → `.cursor/agents/<name>.md`\n"
            . "- `@rules/<path>.md` and `<rules>/<path>.md` → `.cursor/rules/<path>.mdc`\n"
            . "  `.claude/rules/<path>.md` and `.codex/rules/<path>.md` use the same target.\n"
            . "  Replace a terminal `.md` once and keep a terminal `.mdc` unchanged.\n"
            . "  For example, `@rules/code-review/general.md` → `.cursor/rules/code-review/general.mdc`.\n"
            . "- `@skills/<path>`, `<skills>/<path>`, `skills/<path>`, and `.claude/skills/<path>`\n"
            . "  → `.agents/skills/<path>`\n"
            . "- `@commands/<path>`, `<commands>/<path>`, `commands/<path>`, and `.claude/commands/<path>`\n"
            . "  or `.claude/command-support/<path>` → `.codex/commands/<path>`\n"
            . "- `.claude/run/` and `.codex/run/` → `.codex/run/`\n\n"
            . "Cursor has no documented native project command menu for these workflows; invoke the matching shared skill.\n\n"
            . "## Private run-write preflight\n\n"
            . 'Immediately before every write below `.codex/run`, replace `<target>` with the concrete relative write target. '
            . 'From the consumer repository root, run `bash -c \'. .codex/commands/_shared/gate-record.sh; '
            . 'gate_scratch_path cursor-private-run .codex/run .codex/run .codex/run/.cursor-private-probe "$1" '
            . '&& gate_no_symlink "$1"\' -- .codex/run/<target>`. '
            . "This pure guard performs no data access or write. It requires git-ignored root and target paths.\n"
            . "It also requires an untracked root and no symbolic-link component. On failure, do not write private artifacts.\n";
    }

    private static function cursorPaths(string $body): string
    {
        $body = str_replace(
            [
                '.claude/run/', '.codex/run/',
                '.claude/rules/', '.codex/rules/', '@rules/', '<rules>/',
                '.claude/skills/', '@skills/', '<skills>/',
                '.claude/commands/', '.claude/command-support/', '@commands/', '<commands>/',
                'agents/<name>.md',
            ],
            [
                '.codex/run/', '.codex/run/',
                '.cursor/rules/', '.cursor/rules/', '.cursor/rules/', '.cursor/rules/',
                '.agents/skills/', '.agents/skills/', '.agents/skills/',
                '.codex/commands/', '.codex/commands/', '.codex/commands/', '.codex/commands/',
                '.cursor/agents/<name>.md',
            ],
            $body,
        );
        $body = preg_replace('~(?<![./@])skills/~', '.agents/skills/', $body) ?? $body;
        $body = preg_replace('~(?<![./@])commands/~', '.codex/commands/', $body) ?? $body;
        $body = preg_replace('~(?<![./])agents/([A-Za-z0-9_-]+\\.md)~', '.cursor/agents/$1', $body) ?? $body;

        return preg_replace_callback(
            '~\.cursor/rules/([A-Za-z0-9_./-]+)\.md~',
            static fn (array $matches): string => '.cursor/rules/' . $matches[1] . '.mdc',
            $body,
        ) ?? $body;
    }

    /**
     * @param array<int, string> $globs
     * @return array<int, string>
     */
    private static function cursorGlobs(array $globs): array
    {
        return array_map(
            static fn (string $glob): string => str_replace(
                ['.claude/run/', '.codex/run/', '.claude/rules/', '.codex/rules/'],
                ['.codex/run/', '.codex/run/', '.cursor/rules/', '.cursor/rules/'],
                $glob,
            ),
            $globs,
        );
    }

    /**
     * @return array{string, string}
     */
    private static function splitFrontMatter(string $content, string $relativePath): array
    {
        if (preg_match('/\A---\R(.*?)\R---\R(.*)\z/s', $content, $matches) !== 1) {
            throw InstallerFailure::generatedMetadataInvalid($relativePath);
        }

        return [$matches[1], $matches[2]];
    }

    private static function frontMatterValue(string $frontMatter, string $key, string $relativePath): string
    {
        if (preg_match('/^' . preg_quote($key, '/') . ':\\s*(.+)$/m', $frontMatter, $matches) !== 1) {
            throw InstallerFailure::generatedMetadataInvalid($relativePath);
        }

        return trim($matches[1], " \t\\\"");
    }

    /**
     * @return array<int, string>
     */
    private static function paths(string $frontMatter): array
    {
        if (preg_match('/^paths:\R((?:[ \t]+-.*\R?)*)/m', $frontMatter, $matches) !== 1) {
            return [];
        }

        preg_match_all('/^[ \t]+-\s*["\']?(.+?)["\']?\s*$/m', $matches[1], $paths);

        return array_map(static fn (string $path): string => trim($path), $paths[1]);
    }

    /**
     * @param array<string, string> $files
     */
    private static function writeFiles(array $files, Closure $writeFile): int
    {
        $copied = 0;

        foreach ($files as $relativePath => $content) {
            $copied += $writeFile($relativePath, $content) ? 1 : 0;
        }

        return $copied;
    }

    private static function writeFile(string $destination, string $content, InstallerCursorAdapter $adapter): bool
    {
        self::removeFile($destination, $adapter);

        if ($adapter->write($destination, $content) === false) {
            throw InstallerFailure::generatedWriteFailed($destination);
        }

        return true;
    }

    private static function removeFile(string $destination, InstallerCursorAdapter $adapter): void
    {
        if ($adapter->directoryExists($destination)) {
            throw InstallerFailure::removalFailed($destination);
        }

        if ((file_exists($destination) || is_link($destination)) && !$adapter->delete($destination)) {
            throw InstallerFailure::removalFailed($destination);
        }
    }

    /**
     * @param array<int, string> $expected
     */
    private static function prune(string $root, string $target, array $expected, InstallerCursorAdapter $adapter): int
    {
        $pruned = 0;

        foreach (self::orphans($root, $target, $expected, $adapter) as $relativePath) {
            $destination = $target . '/' . $relativePath;

            if (!$adapter->delete($destination)) {
                throw InstallerFailure::removalFailed($destination);
            }

            $pruned++;
        }

        return $pruned;
    }

    /**
     * @param array<int, string> $expected
     * @return array<int, string>
     */
    private static function orphans(string $root, string $target, array $expected, InstallerCursorAdapter $adapter): array
    {
        $files = array_merge(
            self::generatedFiles($root, $target, 'rules', $adapter),
            self::generatedFiles($root, $target, 'agents', $adapter),
        );

        return array_values(array_diff($files, $expected));
    }

    /**
     * @return array<int, string>
     */
    private static function generatedFiles(string $root, string $target, string $directory, InstallerCursorAdapter $adapter): array
    {
        $path = $target . '/' . $directory;

        if (!$adapter->directoryExists($path)) {
            return [];
        }

        self::ensureDirectory($root, $path);
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY,
        );
        $files = [];

        foreach ($iterator as $file) {
            if (!$file instanceof SplFileInfo || (!$file->isFile() && !$file->isLink())) {
                continue;
            }

            $files[] = $directory . '/' . ltrim(str_replace($path, '', $file->getPathname()), '/');
        }

        return $files;
    }

    private static function ensureDirectory(string $root, string $directory): void
    {
        $relative = ltrim(substr($directory, strlen($root)), '/');
        $current = rtrim($root, '/');

        foreach (explode('/', $relative) as $segment) {
            $current .= '/' . $segment;

            if (is_link($current)) {
                throw InstallerFailure::unsafeTarget($current);
            }

            InstallerPath::ensureDirectory($current);
        }
    }

}
