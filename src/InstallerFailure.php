<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

use RuntimeException;

final class InstallerFailure extends RuntimeException
{

    public static function directoryCreationFailed(string $directory): self
    {
        return new self(sprintf('Cannot create directory: %s', $directory));
    }

    public static function graphWriteFailed(string $path): self
    {
        return new self(sprintf('Cannot write the knowledge graph file %s.', $path));
    }

    public static function graphLocationNotIgnored(string $path): self
    {
        return new self(sprintf(
            'Refusing to write the knowledge graph: %1$s is not git-ignored or is tracked. '
            . 'Add `%2$s/` to .gitignore, untrack the file, and run `composer olympus -- graph build --run-dir %2$s` again.',
            $path,
            dirname($path),
        ));
    }

}
