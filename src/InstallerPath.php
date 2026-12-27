<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

final class InstallerPath
{

    public static function resolveProjectRoot(): string
    {
        return self::findProjectRoot();
    }

    /**
     * Splits combined CLI flags (e.g. --force--editor=claude) into separate arguments.
     *
     * The alternation below is hardcoded, so **every new flag must be added to it**. A flag that
     * is missing here survives a spaced argv untouched but is swallowed whole when it arrives
     * concatenated to its neighbour — `ai-team deploy` then never sees it and the
     * flag silently does nothing. For a security flag that failure mode is the worst possible
     * one: the user is told nothing and believes a restriction is in place.
     *
     * @param array<int, string> $argv
     * @return array<int, string>
     */
    public static function normalizeCliArguments(array $argv): array
    {
        $rawArguments = implode(' ', $argv);
        $parts = preg_split(
            '/\s+|(?=--(?:force|symlink|global|prune|allow-bundled-scripts|'
                . 'allow-subagent-writes|deny-network-bash|disable-co-author-attribution|editor=))/',
            trim($rawArguments),
            -1,
            PREG_SPLIT_NO_EMPTY,
        );

        return is_array($parts) && $parts !== [] ? $parts : $argv;
    }

    /**
     * Idempotently create a directory tree. Throws InstallerFailure when the path
     * is occupied by a regular file or when mkdir cannot complete the tree.
     */
    public static function ensureDirectory(string $directory): void
    {
        if (is_dir($directory)) {
            return;
        }

        if (is_file($directory)) {
            throw InstallerFailure::directoryCreationFailed($directory);
        }

        set_error_handler(static fn (): bool => true);
        $created = mkdir($directory, 0777, recursive: true);
        restore_error_handler();

        if (!$created && !is_dir($directory)) {
            throw InstallerFailure::directoryCreationFailed($directory);
        }
    }

    private static function findProjectRoot(): string
    {
        $dir = getcwd();

        if ($dir === false) {
            // @codeCoverageIgnoreStart
            return sys_get_temp_dir();
            // @codeCoverageIgnoreEnd
        }

        while ($dir !== '' && !self::isFilesystemRoot($dir) && !file_exists($dir . '/composer.json')) {
            $dir = dirname($dir);
        }

        return $dir;
    }

    private static function isFilesystemRoot(string $path): bool
    {
        if ($path === '' || $path === DIRECTORY_SEPARATOR) {
            return true;
        }

        return preg_match('/^[A-Za-z]:\\\\?$/', $path) === 1;
    }

}
