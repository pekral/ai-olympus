<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

use Tests\Support\CursorFilesystemFixture;

use function dirname as nativeDirname;
use function file_get_contents as nativeFileGetContents;
use function file_put_contents as nativeFilePutContents;
use function unlink as nativeUnlink;

/**
 * Pest boots Helpers in each worker before the installer resolves these functions.
 *
 * @param positive-int $levels
 */
function dirname(string $path, int $levels = 1): string
{
    $fixture = CursorFilesystemFixture::$active;

    if ($fixture !== null && $levels === 1 && $path === nativeDirname(__DIR__, 2) . '/src') {
        return $fixture->package;
    }

    return nativeDirname($path, $levels);
}

function file_get_contents(string $filename): string|false
{
    return CursorFilesystemFixture::$active?->unreadable === $filename ? false : nativeFileGetContents($filename);
}

function file_put_contents(string $filename, string $data, int $flags = 0): int|false
{
    return CursorFilesystemFixture::$active?->unwritable === $filename ? false : nativeFilePutContents($filename, $data, $flags);
}

function unlink(string $filename): bool
{
    return CursorFilesystemFixture::$active?->undeletable !== $filename && nativeUnlink($filename);
}
