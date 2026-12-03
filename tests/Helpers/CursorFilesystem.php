<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

use Tests\Support\CursorFilesystemFixture;

use function dirname as nativeDirname;
use function unlink as nativeUnlink;

/**
 * Pest boots Helpers in each worker before the installer resolves these functions.
 *
 * @param positive-int $levels
 */
function dirname(string $path, int $levels = 1): string
{
    $fixture = CursorFilesystemFixture::active();

    if ($fixture instanceof CursorFilesystemFixture && $levels === 1 && $path === nativeDirname(__DIR__, 2) . '/src') {
        return $fixture->package();
    }

    return nativeDirname($path, $levels);
}

/**
 * @param resource|null $context
 */
function unlink(string $filename, mixed $context = null): bool
{
    return (CursorFilesystemFixture::active()?->allowsRemoval($filename) ?? true) && nativeUnlink($filename, $context);
}
