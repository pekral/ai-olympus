<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

use RuntimeException;

final class InstallerFailure extends RuntimeException
{

    public static function missingSource(string $developmentPath, string $vendorPath): self
    {
        return new self(sprintf('Source not found. Checked %s and %s.', $developmentPath, $vendorPath));
    }

    public static function directoryCreationFailed(string $directory): self
    {
        return new self(sprintf('Cannot create directory: %s', $directory));
    }

    public static function fileCopyFailed(string $source, string $destination): self
    {
        return new self(sprintf('Unable to copy %s to %s.', $source, $destination));
    }

    public static function generatedReadFailed(string $path): self
    {
        return new self(sprintf('Cannot read generated Cursor source: %s.', $path));
    }

    public static function generatedMetadataInvalid(string $path): self
    {
        return new self(sprintf('Invalid generated Cursor metadata: %s.', $path));
    }

    public static function generatedWriteFailed(string $path): self
    {
        return new self(sprintf('Cannot write generated Cursor target: %s.', $path));
    }

    public static function removalFailed(string $path): self
    {
        return new self(sprintf('Cannot remove: %s', $path));
    }

    public static function unsafeTarget(string $path): self
    {
        return new self(sprintf('Refusing to write Cursor files through symlinked target path: %s.', $path));
    }

    public static function settingsJsonInvalid(string $path, string $reason): self
    {
        return new self(sprintf('Cannot parse Claude settings file %s: %s.', $path, $reason));
    }

    public static function settingsJsonWriteFailed(string $path, string $reason): self
    {
        return new self(sprintf('Cannot write Claude settings file %s: %s.', $path, $reason));
    }

    public static function referenceWriteFailed(string $path): self
    {
        return new self(sprintf('Cannot write the installed-copy reference %s.', $path));
    }

    public static function graphWriteFailed(string $path): self
    {
        return new self(sprintf('Cannot write the knowledge graph file %s.', $path));
    }

    public static function graphLocationNotIgnored(string $path): self
    {
        return new self(sprintf(
            'Refusing to write the knowledge graph: %1$s is not git-ignored or is tracked. '
            . 'Add `%2$s/` to .gitignore, untrack the file, and run `ai-olympus graph build --run-dir %2$s` again.',
            $path,
            dirname($path),
        ));
    }

    public static function memoryEntryInvalid(string $reason): self
    {
        return new self(sprintf('Invalid memory entry: %s.', $reason));
    }

    public static function memorySourceInvalid(string $source): self
    {
        return new self(
            sprintf('Cannot read the memory source "%s": give a relative Markdown file inside the project that the default branch holds.', $source),
        );
    }

    public static function memoryDefaultBranchUnresolved(string $diagnostic): self
    {
        return new self(sprintf('Cannot resolve the default branch of the project, so the memory source cannot be read: %s', $diagnostic));
    }

    public static function settingsSubagentWritesInvalid(string $path, string $reason): self
    {
        return new self(sprintf('Invalid subagent-write permissions for %s: %s.', $path, $reason));
    }

    public static function settingsNetworkBashDenyInvalid(string $path, string $reason): self
    {
        return new self(sprintf('Invalid network-Bash deny permissions for %s: %s.', $path, $reason));
    }

}
