<?php

declare(strict_types=1);

/** @return never */
function fail(string $message, int $code = 3): never
{
    fwrite(STDERR, "changed-line-coverage: {$message}\n");
    exit($code);
}

function usage(): never
{
    fail('usage: changed-line-coverage.sh --base <commit-or-ref> --clover <report.xml> [--source <path>]...', 2);
}

/** @return array{0: int, 1: string, 2: string} */
function command(array $arguments, string $workingDirectory): array
{
    $process = proc_open($arguments, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $workingDirectory);
    if (!is_resource($process)) {
        fail('could not start git.');
    }

    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $stdout === false ? '' : $stdout, $stderr === false ? '' : $stderr];
}

function git(array $arguments, string $workingDirectory): string
{
    [$status, $stdout, $stderr] = command(['git', '-c', 'core.fsmonitor=false', ...$arguments], $workingDirectory);
    if ($status !== 0) {
        fail('git ' . implode(' ', $arguments) . ' failed: ' . trim($stderr));
    }

    return $stdout;
}

function cleanRelativePath(string $path): ?string
{
    if ($path === '' || str_starts_with($path, '/') || preg_match('/[\x00-\x1f\x7f]/', $path) === 1) {
        return null;
    }

    $parts = explode('/', $path);
    foreach ($parts as $part) {
        if ($part === '' || $part === '.' || $part === '..') {
            return null;
        }
    }

    return implode('/', $parts);
}

function reportPath(string $path, string $root): ?string
{
    if (DIRECTORY_SEPARATOR === '\\') {
        $path = str_replace('\\', '/', $path);
        $root = str_replace('\\', '/', $root);
    }
    $prefix = rtrim($root, '/') . '/';

    if (str_starts_with($path, $prefix)) {
        $path = substr($path, strlen($prefix));
    }

    return cleanRelativePath($path);
}

function scoped(string $path, array $scopes): bool
{
    foreach ($scopes as $scope) {
        if ($path === $scope || str_starts_with($path, $scope . '/')) {
            return true;
        }
    }

    return $scopes === [];
}

/** @return array<string, array<int, int>|null> */
function cloverCoverage(string $report, string $root): array
{
    if (!is_file($report) || !is_readable($report)) {
        fail('Clover report is missing or unreadable.');
    }

    $xml = file_get_contents($report);
    if ($xml === false || $xml === '') {
        fail('Clover report is empty or unreadable.');
    }
    if (preg_match('/<!DOCTYPE|<!ENTITY/i', $xml) === 1) {
        fail('Clover report must not contain a document type or entity.');
    }
    if (!class_exists(DOMDocument::class)) {
        fail('PHP DOM support is required to read Clover XML.', 2);
    }

    $previous = libxml_use_internal_errors(true);
    $dom = new DOMDocument();
    $loaded = $dom->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    if (!$loaded || $dom->documentElement?->nodeName !== 'coverage') {
        fail('Clover report is malformed.');
    }
    if ($dom->doctype !== null) {
        fail('Clover report must not contain a document type or entity.');
    }

    $coverage = [];
    $files = $dom->getElementsByTagName('file');
    foreach ($files as $file) {
        $name = reportPath($file->getAttribute('name'), $root);
        if ($name === null || !str_ends_with(strtolower($name), '.php')) {
            continue;
        }

        $statements = [];
        foreach ($file->getElementsByTagName('line') as $line) {
            if ($line->getAttribute('type') !== 'stmt') {
                continue;
            }
            if (!$line->hasAttribute('num') || !$line->hasAttribute('count')) {
                fail('Clover report has an incomplete statement record.');
            }
            $number = filter_var($line->getAttribute('num'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($number === false || !preg_match('/^-?[0-9]+$/', $line->getAttribute('count'))) {
                fail('Clover report has an invalid line record.');
            }
            $statements[(int) $number] = (int) $line->getAttribute('count');
        }

        $reportedStatements = [];
        foreach ($file->childNodes as $child) {
            if ($child instanceof DOMElement && $child->nodeName === 'metrics' && $child->hasAttribute('statements')) {
                $reportedStatements[] = $child->getAttribute('statements');
            }
        }

        $expected = [(string) count($statements)];
        $complete = $reportedStatements === $expected || ($reportedStatements === [] && $statements !== []);
        $coverage[$name] = $complete ? $statements : null;
    }

    return $coverage;
}

/** @return array<string, string|null> */
function changedPhpFiles(string $mergeBase, string $head, string $workingDirectory, array $scopes): array
{
    $raw = git(['diff', '--no-ext-diff', '--no-textconv', '--name-status', '-z', '--find-renames', '--diff-filter=AMR', $mergeBase, $head, '--'], $workingDirectory);
    $items = explode("\0", rtrim($raw, "\0"));
    $files = [];

    for ($index = 0; $index < count($items);) {
        $status = $items[$index++] ?? '';
        if ($status === '') {
            continue;
        }
        $type = $status[0];
        $previous = $type === 'R' ? cleanRelativePath($items[$index++] ?? '') : null;
        if ($type === 'R' && $previous === null) {
            fail('git returned an unsafe rename source.');
        }
        $path = $items[$index++] ?? '';
        $path = cleanRelativePath($path);
        if ($path === null) {
            fail('git returned an unsafe changed path.');
        }
        if (!str_ends_with(strtolower($path), '.php')) {
            continue;
        }
        if (!scoped($path, $scopes)) {
            fwrite(STDERR, "changed-line-coverage: excluded by source scope: {$path}\n");
            continue;
        }
        $files[$path] = $previous;
    }

    return $files;
}

/** @return list<int> */
function addedLines(string $mergeBase, string $head, string $path, ?string $previous, string $workingDirectory): array
{
    $paths = [':(literal)' . $path];
    if ($previous !== null) {
        $paths[] = ':(literal)' . $previous;
    }

    $diff = git([
        'diff', '--find-renames', '--text', '--no-ext-diff', '--no-textconv', '--no-color', '--unified=0', $mergeBase, $head, '--', ...$paths,
    ], $workingDirectory);
    $lines = [];
    foreach (explode("\n", $diff) as $line) {
        if (preg_match('/^@@ -[0-9]+(?:,[0-9]+)? \+([0-9]+)(?:,([0-9]+))? @@/', $line, $match) !== 1) {
            continue;
        }
        $first = (int) $match[1];
        $count = isset($match[2]) ? (int) $match[2] : 1;
        for ($offset = 0; $offset < $count; $offset++) {
            $lines[] = $first + $offset;
        }
    }

    return $lines;
}

$arguments = $argv;
array_shift($arguments);
$base = null;
$report = null;
$scopes = [];
while ($arguments !== []) {
    $option = array_shift($arguments);
    if (($option !== '--base' && $option !== '--clover' && $option !== '--source') || $arguments === []) {
        usage();
    }
    $value = array_shift($arguments);
    if (!is_string($value) || $value === '') {
        usage();
    }
    if ($option === '--base') {
        if ($base !== null || preg_match('~^[A-Za-z0-9][A-Za-z0-9._/@^-]{0,255}$~', $value) !== 1 || str_contains($value, '..')) {
            usage();
        }
        $base = $value;
    } elseif ($option === '--clover') {
        if ($report !== null) {
            usage();
        }
        $report = $value;
    } else {
        $scope = cleanRelativePath($value);
        if ($scope === null) {
            usage();
        }
        $scopes[] = $scope;
    }
}
if ($base === null || $report === null) {
    usage();
}

$workingDirectory = trim(git(['rev-parse', '--show-toplevel'], getcwd() ?: '.'));
$root = realpath($workingDirectory);
if ($root === false) {
    fail('the Git working root is unreadable.');
}
$head = trim(git(['rev-parse', '--verify', '--end-of-options', 'HEAD^{commit}'], $root));
$baseCommit = trim(git(['rev-parse', '--verify', '--end-of-options', $base . '^{commit}'], $root));
$mergeBase = trim(git(['merge-base', $baseCommit, $head], $root));
if ($head === '' || $baseCommit === '' || $mergeBase === '') {
    fail('could not resolve the exact base and HEAD commits.');
}
if (git(['status', '--porcelain=v1', '-z', '--untracked-files=no'], $root) !== '') {
    fail('the tracked working tree is dirty; coverage must match the checked-out HEAD.');
}

$coverage = cloverCoverage($report, $root);
$files = changedPhpFiles($mergeBase, $head, $root, array_values(array_unique($scopes)));
$uncovered = [];
foreach ($files as $path => $previous) {
    $changed = addedLines($mergeBase, $head, $path, $previous, $root);
    if ($changed === []) {
        continue;
    }
    if (!array_key_exists($path, $coverage)) {
        fail("Clover report is missing changed PHP source file: {$path}");
    }
    if ($coverage[$path] === null) {
        fail("Clover report has incomplete statement coverage for changed PHP source file: {$path}");
    }
    foreach ($changed as $line) {
        if (array_key_exists($line, $coverage[$path]) && $coverage[$path][$line] <= 0) {
            $uncovered[] = "{$path}:{$line}";
        }
    }
}

fwrite(STDERR, "changed-line-coverage: head={$head} base={$baseCommit} merge-base={$mergeBase}\n");

if ($uncovered !== []) {
    sort($uncovered, SORT_NATURAL);
    fwrite(STDOUT, implode("\n", $uncovered) . "\n");
    exit(1);
}

exit(0);
