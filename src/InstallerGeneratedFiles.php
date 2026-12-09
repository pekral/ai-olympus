<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class InstallerGeneratedFiles
{

    /**
     * @param array<string, string> $files
     */
    public static function sync(string $root, string $target, array $files, GeneratedFilesSyncOptions $options): SyncCounts {
        self::ensureDirectory($root, $target);

        $copied = 0;

        foreach ($files as $relativePath => $content) {
            $destination = $target . '/' . $relativePath;
            $copied += self::writeFile($root, $destination, $content, $options->force) ? 1 : 0;
        }

        $pruned = isset($files['agents/krang.md'])
            ? InstallerAgentMigration::removeKnownGeneratedShredder($target, $files['agents/krang.md'])
            : 0;
        $orphans = self::orphans($root, $target, $options->ownedDirectories, array_keys($files));
        $pruned += $options->prune ? self::prune($target, $orphans) : 0;

        return new SyncCounts(
            copied: $copied,
            pruned: $pruned,
            orphaned: $options->prune ? 0 : count($orphans),
            orphanedTargets: $options->prune || $orphans === [] ? [] : [$target],
        );
    }

    private static function writeFile(string $root, string $destination, string $content, bool $force): bool
    {
        self::ensureDirectory($root, dirname($destination));

        if ((file_exists($destination) || is_link($destination)) && !$force) {
            return false;
        }

        self::removeFile($destination);

        if (file_put_contents($destination, $content) === false) {
            throw InstallerFailure::generatedWriteFailed($destination);
        }

        return true;
    }

    private static function removeFile(string $destination): void
    {
        if (is_dir($destination)) {
            throw InstallerFailure::removalFailed($destination);
        }

        if ((file_exists($destination) || is_link($destination)) && !unlink($destination)) {
            throw InstallerFailure::removalFailed($destination);
        }
    }

    /**
     * @param array<int, string> $ownedDirectories
     * @param array<int, string> $expected
     * @return array<int, string>
     */
    private static function orphans(string $root, string $target, array $ownedDirectories, array $expected): array
    {
        $files = [];

        foreach ($ownedDirectories as $directory) {
            $files = [...$files, ...self::generatedFiles($root, $target, $directory)];
        }

        return array_values(array_diff($files, $expected));
    }

    /**
     * @param array<int, string> $orphans
     */
    private static function prune(string $target, array $orphans): int
    {
        $pruned = 0;

        foreach ($orphans as $relativePath) {
            $destination = $target . '/' . $relativePath;

            if (!unlink($destination)) {
                throw InstallerFailure::removalFailed($destination);
            }

            $pruned++;
        }

        return $pruned;
    }

    /**
     * @return array<int, string>
     */
    private static function generatedFiles(string $root, string $target, string $directory): array
    {
        $path = $target . '/' . $directory;

        if (!is_dir($path)) {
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
