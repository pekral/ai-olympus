<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus\PHPStan;

use PHPStan\Analyser\ResultCache\ResultCacheValueExtension;
use RuntimeException;

/**
 * The comparison and PHPStan's result cache use the same immutable Git base.
 */
final class ChangedLineManifest implements ResultCacheValueExtension
{

    /**
     * @var array<string, list<array{int, int}>>
     */
    private array $ranges = [];

    private ?string $root = null;

    private ?string $error = null;

    public function __construct()
    {
        try {
            $base = getenv('AI_OLYMPUS_PHPSTAN_BASE');

            if (!is_string($base) || preg_match('/\A(?:[a-f0-9]{40}|[a-f0-9]{64})\z/D', $base) !== 1) {
                throw new RuntimeException('Set AI_OLYMPUS_PHPSTAN_BASE to the full commit ID of the trusted target branch.');
            }

            $this->root = rtrim($this->git(['rev-parse', '--show-toplevel']), "\r\n") . '/';
            $mergeBase = trim($this->git(['merge-base', $base, 'HEAD']));
            $diff = $this->git(
                [
                    '-c', 'core.quotePath=true', 'diff', '--no-ext-diff', '--no-textconv', '--no-color', '--text', '--find-renames',
                    '--dst-prefix=b/', '--src-prefix=a/', '--unified=0', '--inter-hunk-context=0', $mergeBase, '--', '*.php',
                ],
            );
            $this->readDiff($diff);

            foreach (explode("\0", $this->git(['ls-files', '--others', '--exclude-standard', '-z', '--', '*.php'])) as $path) {
                if ($path !== '') {
                    $this->ranges[$path] = [[1, PHP_INT_MAX]];
                }
            }
        } catch (RuntimeException $exception) {
            $this->error = $exception->getMessage();
        }
    }

    public function relativePath(string $file): string
    {
        return $this->root !== null && str_starts_with($file, $this->root) ? substr($file, strlen($this->root)) : '';
    }

    public function isTestFile(string $file): bool
    {
        $path = '/' . $this->relativePath($file);

        return str_contains($path, '/tests/') || str_ends_with($path, 'Test.php');
    }

    public function intersects(string $file, int $first, int $last): bool
    {
        foreach ($this->ranges[$this->relativePath($file)] ?? [] as [$start, $end]) {
            if ($end < $start ? $first <= $start && $start < $last : $start <= $last && $first <= $end) {
                return true;
            }
        }

        return false;
    }

    public function error(): ?string
    {
        return $this->error;
    }

    public function getValue(string $key): string
    {
        return $this->error ?? serialize($this->ranges[$key] ?? []);
    }

    public function keyToResultCache(string $key): string
    {
        return $key;
    }

    public function keyFromResultCache(string $storedKey): string
    {
        return $storedKey;
    }

    /**
     * @param list<string> $arguments
     */
    private function git(array $arguments): string
    {
        $command = $this->root === null ? ['git'] : ['git', '-C', $this->root];
        $process = proc_open([...$command, ...$arguments], [1 => ['pipe', 'w']], $pipes);

        if (is_resource($process)) {
            $output = stream_get_contents($pipes[1]);
            fclose($pipes[1]);

            if (proc_close($process) === 0 && $output !== false) {
                return $output;
            }
        }

        throw new RuntimeException('Cannot determine changed PHP lines. Check the Git checkout and fetch the target commit and its history.');
    }

    private function readDiff(string $diff): void
    {
        foreach (explode("\ndiff --git ", $diff) as $patch) {
            if (preg_match('/^\+\+\+ ([^\n]+)$/m', $patch, $header) !== 1) {
                continue;
            }

            $name = rtrim($header[1], "\t");
            $name = str_starts_with($name, '"') ? stripcslashes(substr($name, 1, -1)) : $name;

            if (str_starts_with($name, 'b/')) {
                $this->ranges[substr($name, 2)] = $this->hunks($patch);
            }
        }
    }

    /**
     * @return list<array{int,int}>
     */
    private function hunks(string $patch): array
    {
        preg_match_all('/^@@ -\d+(?:,\d+)? \+(\d+)(?:,(\d+))? @@/m', $patch, $matches, PREG_SET_ORDER);
        $ranges = [];

        foreach ($matches as $match) {
            $start = (int) $match[1];
            $count = (int) ($match[2] ?? 1);
            // A deletion sits between two surviving lines. Both must belong to the callable.
            $ranges[] = [$start, $start + $count - 1];
        }

        return $ranges;
    }

}
