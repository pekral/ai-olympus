#!/usr/bin/env php
<?php

declare(strict_types = 1);

const IL_USAGE = <<<'TXT'
Usage: check-identifier-length.php --base <sha> --head <sha>

Checks the index and foreign-key names of the Laravel migrations that change between two commits
against the MySQL identifier limit of 64 characters. A name of exactly 64 characters is valid.

The script lists the changed files itself (git diff --name-only -z --no-renames <base> <head>) and
reads each one as a git blob of <head>, never from the disk. It reads config/database.php and
.env.example the same way, never .env. It never includes, requires, or executes a file of the
project, never connects to a database, and writes nothing. It loads only its own identifier-length-*.php
files from its own directory. A symbolic link or a submodule entry is
not read and is reported as not checkable.

A changed .php file is a migration when it declares a class that extends a class named *Migration.
The check covers index(), unique(), fullText(), spatialIndex(), foreign(), rawIndex(), renameIndex()
(the new name), the fluent column modifiers ->index(), ->unique(), ->fullText(), ->spatialIndex(),
the *morphs() family, and foreignId(), foreignUuid(), foreignUlid(), and foreignIdFor() with
->constrained() or ->references(). A primary key is skipped: MySQL always names it PRIMARY.
A generated name is lower-cased {prefix}{table}_{columns joined by _}_{type} with "-" and "." changed
to "_". The table prefix counts only when the connection sets prefix_indexes, and never on an
explicit name. A construct whose name the script cannot compute is reported as not checkable.

--base, --head  Full commit SHAs (40 or 64 hexadecimal characters). No other argument is accepted.

stdout: one JSON document with "status" (clean|finding|not-checkable), "limit", "files",
        "checked", "findings" ({file, file_plain, identifier, kind, length, line, plain}),
        "not_checkable" ({file, file_plain, line, reason}), and "truncated". Every value read from
        the branch is JSON-escaped; "plain" is true only for an identifier of [A-Za-z0-9_$].
exit:   0 clean, 3 at least one identifier is longer than 64 characters (not-checkable entries are
        listed too), 4 no finding but at least one construct is not checkable, 1 usage error,
        2 a commit or a blob cannot be read. Treat any other status as not verified, never clean.

TXT;


require_once __DIR__ . '/identifier-length-parser.php';
require_once __DIR__ . '/identifier-length-sources.php';
require_once __DIR__ . '/identifier-length-migration.php';
require_once __DIR__ . '/identifier-length-call.php';

const IL_SHA = '/^[0-9a-f]{40}([0-9a-f]{24})?$/';

/**
 * @param list<string> $arguments
 * @return array{base: string, head: string}|null
 */
function ilArguments(array $arguments): ?array
{
    if (count($arguments) !== 4) {
        return null;
    }

    $values = [];

    foreach ([0, 2] as $index) {
        $flag = $arguments[$index];

        if (!in_array($flag, ['--base', '--head'], true) || isset($values[$flag]) || preg_match(IL_SHA, $arguments[$index + 1]) !== 1) {
            return null;
        }

        $values[$flag] = $arguments[$index + 1];
    }

    return ['base' => $values['--base'] ?? '', 'head' => $values['--head'] ?? ''];
}

function ilFail(int $code, string $message): int
{
    fwrite(STDERR, 'check-identifier-length.php: ' . $message . "\n");

    return $code;
}

/**
 * @param array{base: string, head: string} $commits
 */
function ilCheck(array $commits, string $changed): ?IlReport
{
    $prefixes = new IlPrefixes(IlGit::blob($commits['head'], 'config/database.php'), IlGit::blob($commits['head'], '.env.example'));
    $report = new IlReport();

    foreach (array_filter(explode("\0", $changed), static fn (string $path): bool => str_ends_with(strtolower($path), '.php')) as $path) {
        $blob = IlGit::blob($commits['head'], $path);

        if ($blob->state === IlBlobState::Unreadable) {
            return null;
        }

        ilCheckBlob($blob, $path, $prefixes, $report);
    }

    return $report;
}

function ilCheckBlob(IlBlob $blob, string $path, IlPrefixes $prefixes, IlReport $report): void
{
    if ($blob->state === IlBlobState::NotRegular || $blob->state === IlBlobState::TooLarge) {
        $reason = $blob->state === IlBlobState::NotRegular ? 'a symbolic link or a submodule is not read' : 'the file is larger than 1 MiB';
        $report->notCheckable($path, 0, $reason);

        return;
    }

    $migration = new IlMigration($blob->text, $path, $prefixes, $report);

    if ($blob->state !== IlBlobState::Text || !$migration->isMigration()) {
        return;
    }

    $report->file($path);
    $migration->check();
}

$arguments = array_values(array_slice($argv ?? [], 1));

if ($arguments === ['--help']) {
    echo IL_USAGE;

    exit(0);
}

$commits = ilArguments($arguments);

if ($commits === null) {
    fwrite(STDERR, IL_USAGE);

    exit(1);
}

foreach ($commits as $commit) {
    if (IlGit::run(['rev-parse', '--verify', '--quiet', $commit . '^{commit}']) === null) {
        exit(ilFail(2, 'a commit does not resolve: ' . $commit));
    }
}

$changed = IlGit::run(['diff', '--name-only', '-z', '--no-renames', '--no-ext-diff', $commits['base'], $commits['head']]);

if ($changed === null) {
    exit(ilFail(2, 'git diff failed'));
}

$report = ilCheck($commits, $changed);

if ($report === null) {
    exit(ilFail(2, 'a changed file cannot be read at head'));
}

echo $report->json(), "\n";

exit($report->exitCode());
