<?php

declare(strict_types=1);

namespace Pekral\AiOlympus\PHPStan;

use RuntimeException;

final class ChangedLineManifest
{
    /** @var array<string, array{lines: list<int>, sha256: string}>|null */
    private ?array $files = null;

    private ?string $root = null;

    private ?string $error = null;

    public function error(): ?string
    {
        $this->load();

        return $this->error;
    }

    public function intersects(string $file, int $startLine, int $endLine): bool
    {
        $this->load();

        if ($this->error !== null || $this->root === null || $this->files === null) {
            return false;
        }

        $relative = $this->relativePath($file);
        $entry = $this->files[$relative] ?? null;

        if ($entry === null) {
            return false;
        }

        foreach ($entry['lines'] as $line) {
            if ($line >= $startLine && $line <= $endLine) {
                return true;
            }
        }

        return false;
    }

    private function load(): void
    {
        if ($this->files !== null || $this->error !== null) {
            return;
        }

        $path = getenv('AI_OLYMPUS_PHPSTAN_CHANGED_LINES');
        if (!is_string($path) || $path === '') {
            $this->error = 'AI Olympus changed-code rules need AI_OLYMPUS_PHPSTAN_CHANGED_LINES; generate the manifest before PHPStan runs.';

            return;
        }

        $json = @file_get_contents($path);
        if ($json === false) {
            $this->error = 'AI Olympus changed-code rules cannot read the changed-line manifest.';

            return;
        }

        try {
            /** @var mixed $decoded */
            $decoded = json_decode($json, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $this->error = 'AI Olympus changed-code rules received an invalid changed-line manifest.';

            return;
        }

        if (!is_array($decoded) || ($decoded['version'] ?? null) !== 1 || !is_string($decoded['root'] ?? null) || !is_array($decoded['files'] ?? null)) {
            $this->error = 'AI Olympus changed-code rules received an incomplete changed-line manifest.';

            return;
        }

        $root = realpath($decoded['root']);
        if ($root === false) {
            $this->error = 'AI Olympus changed-code rules cannot resolve the manifest root.';

            return;
        }

        $files = [];
        foreach ($decoded['files'] as $path => $entry) {
            if (!is_string($path) || !is_array($entry) || !is_array($entry['lines'] ?? null) || !is_string($entry['sha256'] ?? null)) {
                $this->error = 'AI Olympus changed-code rules received an invalid changed-line entry.';

                return;
            }

            $absolute = $root . '/' . $path;
            if (!is_file($absolute) || hash_file('sha256', $absolute) !== $entry['sha256']) {
                $this->error = 'AI Olympus changed-line manifest is stale; generate it again before PHPStan runs.';

                return;
            }

            $lines = [];
            foreach ($entry['lines'] as $line) {
                if (!is_int($line) || $line < 1) {
                    $this->error = 'AI Olympus changed-code rules received an invalid changed-line number.';

                    return;
                }
                $lines[] = $line;
            }
            $files[$path] = ['lines' => $lines, 'sha256' => $entry['sha256']];
        }

        $this->root = $root;
        $this->files = $files;
    }

    private function relativePath(string $file): string
    {
        if ($this->root === null) {
            throw new RuntimeException('Changed-line manifest root is unavailable.');
        }

        $prefix = $this->root . '/';

        return str_starts_with($file, $prefix) ? substr($file, strlen($prefix)) : $file;
    }
}
