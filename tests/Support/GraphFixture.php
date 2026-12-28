<?php

declare(strict_types = 1);

namespace Tests\Support;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class GraphFixture
{

    private const DIRECTORY = __DIR__ . '/../Fixtures/';

    public static function project(string $fixture = 'graph-project'): string
    {
        $root = installerCreateProjectRoot();
        $directory = self::DIRECTORY . $fixture;
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            assert($file instanceof SplFileInfo);
            $path = substr($file->getPathname(), strlen($directory));
            installerWriteFile($root . preg_replace('~\.fixture$~', '', $path), (string) file_get_contents($file->getPathname()));
        }

        return $root;
    }

}
