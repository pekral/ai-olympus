<?php

declare(strict_types = 1);

function fail(string $message, int $code = 3): never
{
    fwrite(STDERR, "changed-line-coverage: {$message}\n");
    exit($code);
}

function usage(): never
{
    fail('usage: changed-line-coverage.sh --base <commit-or-ref> --clover <report.xml> [--source <path>]...', 2);
}

/**
 * @param list<string> $arguments
 * @return array{0: int, 1: string, 2: string}
 */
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

/** @param list<string> $arguments */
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

/** @param list<string> $scopes */
function scoped(string $path, array $scopes): bool
{
    foreach ($scopes as $scope) {
        if ($path === $scope || str_starts_with($path, $scope . '/')) {
            return true;
        }
    }

    return $scopes === [];
}

function cloverXml(string $report): string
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

    return $xml;
}

function cloverDocument(string $report): DOMDocument
{
    $xml = cloverXml($report);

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

    return $dom;
}

/** @return array{line: int, count: int} */
function cloverStatement(DOMElement $line): array
{
    if (!$line->hasAttribute('num') || !$line->hasAttribute('count')) {
        fail('Clover report has an incomplete statement record.');
    }

    $number = filter_var($line->getAttribute('num'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $count = $line->getAttribute('count');

    if ($number === false || preg_match('/^-?[0-9]+$/', $count) !== 1) {
        fail('Clover report has an invalid line record.');
    }

    return ['line' => $number, 'count' => (int) $count];
}

/** @return list<DOMElement> */
function cloverFileMetrics(DOMElement $file): array
{
    $metrics = [];

    foreach ($file->childNodes as $child) {
        if ($child instanceof DOMElement && $child->tagName === 'metrics') {
            $metrics[] = $child;
        }
    }

    return $metrics;
}

/**
 * @return array<int, true>
 */
function cloverPromotedEmptyConstructorLines(string $source): array
{
    $lines = [];
    $tokens = token_get_all($source);

    foreach ($tokens as $index => $token) {
        if (!is_array($token) || $token[0] !== T_FUNCTION) {
            continue;
        }

        $line = $token[2];
        $next = $index + 1;

        while (isset($tokens[$next]) && is_array($tokens[$next]) && $tokens[$next][0] === T_WHITESPACE && $tokens[$next][2] === $line) {
            $next++;
        }

        if (($tokens[$next] ?? null) === '&') {
            $next++;
        }

        while (isset($tokens[$next]) && is_array($tokens[$next]) && $tokens[$next][0] === T_WHITESPACE && $tokens[$next][2] === $line) {
            $next++;
        }

        $name = $tokens[$next] ?? null;

        if (!is_array($name) || $name[0] !== T_STRING || strtolower($name[1]) !== '__construct') {
            continue;
        }

        $next++;

        while (isset($tokens[$next]) && is_array($tokens[$next]) && $tokens[$next][0] === T_WHITESPACE && $tokens[$next][2] === $line) {
            $next++;
        }

        if (($tokens[$next] ?? null) !== '(') {
            continue;
        }

        $depth = 0;
        $promoted = false;
        $sameLine = true;

        for (; isset($tokens[$next]); $next++) {
            $parameter = $tokens[$next];

            if (is_array($parameter) && $parameter[2] !== $line) {
                $sameLine = false;

                break;
            }

            if ($parameter === '(') {
                $depth++;
            } elseif ($parameter === ')') {
                $depth--;

                if ($depth === 0) {
                    $next++;

                    break;
                }
            } elseif (is_array($parameter) && $depth > 0 && in_array($parameter[0], [T_PUBLIC, T_PROTECTED, T_PRIVATE], true)) {
                $promoted = true;
            }
        }

        while ($sameLine && isset($tokens[$next]) && is_array($tokens[$next]) && $tokens[$next][0] === T_WHITESPACE && $tokens[$next][2] === $line) {
            $next++;
        }

        if ($sameLine && $promoted && ($tokens[$next] ?? null) === '{' && ($tokens[$next + 1] ?? null) === '}') {
            $lines[$line] = true;
        }
    }

    return $lines;
}

function cloverPromotedEmptyConstructorSource(string $root, string $path): ?string
{
    $source = $root . DIRECTORY_SEPARATOR . $path;

    if (!is_file($source) || is_link($source)) {
        return null;
    }

    $contents = file_get_contents($source);

    return is_string($contents) ? $contents : null;
}

/**
 * @param array<int, int> $statements
 * @param array<int, array{name: string, count: int}> $methods
 * @return array<int, int>|null
 */
function cloverPromotedEmptyConstructorCoverage(DOMElement $metrics, array $statements, array $methods, string $root, string $path): ?array
{
    $statementsTotal = $metrics->getAttribute('statements');
    $coveredStatementsTotal = $metrics->getAttribute('coveredstatements');

    if (preg_match('/^[0-9]+$/', $statementsTotal) !== 1 || preg_match('/^[0-9]+$/', $coveredStatementsTotal) !== 1) {
        return null;
    }

    $source = cloverPromotedEmptyConstructorSource($root, $path);

    if ($source === null) {
        return null;
    }

    $constructors = cloverPromotedEmptyConstructorLines($source);
    $missing = [];

    foreach ($methods as $line => $method) {
        if (array_key_exists($line, $statements)) {
            continue;
        }

        if ($method['name'] !== '__construct' || $method['count'] < 1 || !isset($constructors[$line])) {
            return null;
        }

        $missing[] = $line;
    }

    if ($missing === [] || (int) $statementsTotal !== count($statements) + count($missing)) {
        return null;
    }

    $coveredStatements = count(array_filter($statements, static fn (int $count): bool => $count > 0));

    if ((int) $coveredStatementsTotal !== $coveredStatements + count($missing)) {
        return null;
    }

    return $statements;
}

/** @return array<int, int>|null */
function cloverFileCoverage(DOMElement $file, string $root, string $path): ?array
{
    $statements = [];
    $methods = [];

    foreach ($file->getElementsByTagName('line') as $line) {
        $type = $line->getAttribute('type');

        if ($type !== 'stmt' && $type !== 'method') {
            continue;
        }

        $statement = cloverStatement($line);

        if ($type === 'stmt') {
            $statements[$statement['line']] = $statement['count'];
        } elseif ($line->hasAttribute('name')) {
            $methods[$statement['line']] = ['name' => $line->getAttribute('name'), 'count' => $statement['count']];
        }
    }

    $metrics = cloverFileMetrics($file);

    if ($metrics === []) {
        return $statements === [] ? null : $statements;
    }

    if (count($metrics) !== 1 || preg_match('/^[0-9]+$/', $metrics[0]->getAttribute('statements')) !== 1) {
        return null;
    }

    if ((int) $metrics[0]->getAttribute('statements') === count($statements)) {
        return $statements;
    }

    return cloverPromotedEmptyConstructorCoverage($metrics[0], $statements, $methods, $root, $path);
}

/** @return array<string, array<int, int>|null> */
function cloverCoverage(string $report, string $root): array
{
    $coverage = [];

    foreach (cloverDocument($report)->getElementsByTagName('file') as $file) {
        $name = reportPath($file->getAttribute('name'), $root);

        if ($name !== null && str_ends_with(strtolower($name), '.php')) {
            $coverage[$name] = cloverFileCoverage($file, $root, $name);
        }
    }

    return $coverage;
}

/** @param list<string> $items */
function diffItem(array $items, int $index): string
{
    if (!array_key_exists($index, $items)) {
        fail('git returned an incomplete changed-file record.');
    }

    return $items[$index];
}

/** @param list<string> $items
 * @return array{record: array{path: string, previous: string|null}|null, next: int}
 */
function changedFileRecord(array $items, int $index): array
{
    $status = diffItem($items, $index);
    $index++;

    if ($status === '') {
        return ['record' => null, 'next' => $index];
    }

    $renamed = str_starts_with($status, 'R');
    $previous = $renamed ? cleanRelativePath(diffItem($items, $index)) : null;

    if ($renamed) {
        $index++;
    }

    $path = cleanRelativePath(diffItem($items, $index));
    $index++;

    if ($path === null || ($renamed && $previous === null)) {
        fail('git returned an unsafe changed path.');
    }

    return ['record' => ['path' => $path, 'previous' => $previous], 'next' => $index];
}

/**
 * @param list<string> $scopes
 * @return array<string, string|null>
 */
function changedPhpFiles(string $mergeBase, string $head, string $workingDirectory, array $scopes): array
{
    $raw = git(
        ['diff', '--no-ext-diff', '--no-textconv', '--name-status', '-z', '--find-renames', '--diff-filter=AMR', $mergeBase, $head, '--'],
        $workingDirectory,
    );
    $items = explode("\0", rtrim($raw, "\0"));
    $files = [];
    $index = 0;
    $count = count($items);

    while ($index < $count) {
        $parsed = changedFileRecord($items, $index);
        $index = $parsed['next'];
        $record = $parsed['record'];

        if ($record === null || !str_ends_with(strtolower($record['path']), '.php')) {
            continue;
        }

        if (!scoped($record['path'], $scopes)) {
            fwrite(STDERR, "changed-line-coverage: excluded by source scope: {$record['path']}\n");

            continue;
        }

        $files[$record['path']] = $record['previous'];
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

    $diff = git(
        [
            'diff', '--find-renames', '--text', '--no-ext-diff', '--no-textconv', '--no-color', '--unified=0', $mergeBase, $head,
            '--', ...$paths,
        ],
        $workingDirectory,
    );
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

if (!isset($argv)) {
    usage();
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

$currentDirectory = getcwd();

if ($currentDirectory === false) {
    fail('the current working directory is unreadable.');
}

$workingDirectory = trim(git(['rev-parse', '--show-toplevel'], $currentDirectory));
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
