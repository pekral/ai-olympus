<?php

declare(strict_types=1);

/**
 * Builds the manifest consumed by phpstan/changed-code-rules.neon.
 *
 * The caller supplies an explicit base revision. With no --head the working
 * tree is compared to the merge base, so staged and unstaged edits are covered.
 */

function usage(): never
{
    fwrite(STDERR, "Usage: php scripts/write-phpstan-changed-lines.php --base <revision> [--head <revision>] [--output <path>]\n");
    exit(2);
}

/** @return array{0: int, 1: string, 2: string} */
function git(array $arguments): array
{
    $process = proc_open(['git', ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start git.');
    }

    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $stdout === false ? '' : $stdout, $stderr === false ? '' : $stderr];
}

/** @return array<string, list<int>> */
function changedLines(string $base, ?string $head): array
{
    $range = $head === null ? [$base] : [$base, $head];
    [$status, $diff, $stderr] = git(['diff', '--no-ext-diff', '--unified=0', '--diff-filter=ACMR', ...$range, '--']);
    if ($status !== 0) {
        throw new RuntimeException('git diff failed: ' . trim($stderr));
    }

    $lines = [];
    $path = null;
    $line = 0;
    $remaining = 0;
    foreach (preg_split('/\R/', $diff) ?: [] as $diffLine) {
        if (str_starts_with($diffLine, '+++ b/')) {
            $path = substr($diffLine, 6);
            continue;
        }
        if (preg_match('/^@@ -\d+(?:,\d+)? \+(\d+)(?:,(\d+))? @@/', $diffLine, $matches) === 1) {
            $line = (int) $matches[1];
            $remaining = isset($matches[2]) ? (int) $matches[2] : 1;
            continue;
        }
        if ($path !== null && $remaining > 0 && str_starts_with($diffLine, '+') && !str_starts_with($diffLine, '+++')) {
            $lines[$path][] = $line;
            $line++;
            $remaining--;
        } elseif ($path !== null && $remaining > 0 && !str_starts_with($diffLine, '-')) {
            $line++;
            $remaining--;
        }
    }

    [$status, $untracked, $stderr] = git(['ls-files', '--others', '--exclude-standard', '-z']);
    if ($status !== 0) {
        throw new RuntimeException('git ls-files failed: ' . trim($stderr));
    }

    foreach (explode("\0", rtrim($untracked, "\0")) as $untrackedPath) {
        if ($untrackedPath === '') {
            continue;
        }

        $contents = file($untrackedPath, flags: FILE_IGNORE_NEW_LINES);
        if ($contents === false) {
            throw new RuntimeException('Cannot read an untracked file for the changed-line manifest.');
        }

        $lines[$untrackedPath] = array_keys($contents);
        $lines[$untrackedPath] = array_map(static fn (int $line): int => $line + 1, $lines[$untrackedPath]);
    }

    return $lines;
}

$arguments = $argv;
array_shift($arguments);
$base = null;
$head = null;
$output = 'build/phpstan/changed-lines.json';
while ($arguments !== []) {
    $flag = array_shift($arguments);
    if (($flag === '--base' || $flag === '--head' || $flag === '--output') && $arguments !== []) {
        $value = array_shift($arguments);
        if ($flag === '--base') {
            $base = $value;
        } elseif ($flag === '--head') {
            $head = $value;
        } else {
            $output = $value;
        }
        continue;
    }
    usage();
}

if (!is_string($base) || $base === '') {
    usage();
}

try {
    [$status, $mergeBase, $stderr] = git(['merge-base', $base, $head ?? 'HEAD']);
    if ($status !== 0) {
        throw new RuntimeException('git merge-base failed: ' . trim($stderr));
    }
    $root = getcwd();
    if ($root === false) {
        throw new RuntimeException('Cannot resolve the project root.');
    }

    $files = [];
    foreach (changedLines(trim($mergeBase), $head) as $path => $lines) {
        $absolute = $root . '/' . $path;
        if (!is_file($absolute)) {
            continue;
        }
        $files[$path] = ['lines' => array_values(array_unique($lines)), 'sha256' => hash_file('sha256', $absolute)];
    }
    $directory = dirname($output);
    if (!is_dir($directory) && !mkdir($directory, 0777, recursive: true) && !is_dir($directory)) {
        throw new RuntimeException('Cannot create the manifest directory.');
    }
    $manifest = ['version' => 1, 'root' => $root, 'base' => trim($mergeBase), 'head' => $head ?? 'WORKTREE', 'files' => $files];
    if (file_put_contents($output, json_encode($manifest, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL) === false) {
        throw new RuntimeException('Cannot write the changed-line manifest.');
    }
} catch (Throwable $exception) {
    fwrite(STDERR, 'write-phpstan-changed-lines: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
