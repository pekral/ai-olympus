<?php

declare(strict_types = 1);

use Pekral\AiOlympus\InstallerFailure;
use Pekral\AiOlympus\InstallerPath;

test('isFilesystemRoot returns true for root paths', function (): void {
    $reflection = new ReflectionClass(InstallerPath::class);
    $method = $reflection->getMethod('isFilesystemRoot');

    expect($method->invoke(null, ''))->toBeTrue();
    expect($method->invoke(null, DIRECTORY_SEPARATOR))->toBeTrue();
    expect($method->invoke(null, 'C:'))->toBeTrue();
    expect($method->invoke(null, 'D:\\'))->toBeTrue();
    expect($method->invoke(null, '/home/user'))->toBeFalse();
});

test('resolveProjectRoot walks up to the nearest composer.json', function (): void {
    $root = installerCreateProjectRoot();
    $subdir = $root . '/deep/nested/path';
    installerEnsureDirectory($subdir);
    $cwd = getcwd();
    $originalCwd = $cwd !== false ? $cwd : '';

    try {
        chdir($subdir);

        $result = InstallerPath::resolveProjectRoot();
        $expectedRoot = realpath($root);
        $expectedRoot = $expectedRoot !== false ? $expectedRoot : $root;

        expect($result)->toBe($expectedRoot);
    } finally {
        if ($originalCwd !== '') {
            chdir($originalCwd);
        }

        installerRemoveDirectory($root);
    }
});

test('directory creation rejects a file at the requested path or in its ancestors', function (): void {
    $root = installerCreateProjectRoot();
    $conflict = $root . '/composer.json';

    try {
        foreach ([$conflict, $conflict . '/child'] as $directory) {
            expect(static fn () => InstallerPath::ensureDirectory($directory))
                ->toThrow(InstallerFailure::class, 'Cannot create directory: ' . $directory);
        }

        expect(file_get_contents($conflict))->toBe('{}');
    } finally {
        installerRemoveDirectory($root);
    }
});
