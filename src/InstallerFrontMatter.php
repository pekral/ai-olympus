<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

final class InstallerFrontMatter
{

    /**
     * @return array{string, string}
     */
    public static function split(string $content, string $relativePath): array
    {
        if (preg_match('/\\A---\\R(.*?)\\R---\\R(.*)\\z/s', $content, $matches) !== 1) {
            throw InstallerFailure::generatedMetadataInvalid($relativePath);
        }

        return [$matches[1], $matches[2]];
    }

    public static function value(string $frontMatter, string $key, string $relativePath): string
    {
        if (preg_match('/^' . preg_quote($key, '/') . ':\\s*(.+)$/m', $frontMatter, $matches) !== 1) {
            throw InstallerFailure::generatedMetadataInvalid($relativePath);
        }

        return trim($matches[1], ' \\t\\"');
    }

    /**
     * @return array<int, string>
     */
    public static function paths(string $frontMatter): array
    {
        if (preg_match('/^paths:\\R((?:[ \\t]+-.*\\R?)*)/m', $frontMatter, $matches) !== 1) {
            return [];
        }

        preg_match_all('/^[ \\t]+-\\s*["\\\']?(.+?)["\\\']?\\s*$/m', $matches[1], $paths);

        return array_map(static fn (string $path): string => trim($path), $paths[1]);
    }

}
