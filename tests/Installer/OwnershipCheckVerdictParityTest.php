<?php

declare(strict_types = 1);

// The git-only ownership check of `skills/merge-github-pr/references/trusted-record-parser.md`
// *The trusted ownership check* replaces the confirming run of `assert-current-repo.sh`. The text is
// followed by an agent, so a drift between the text and the script would change a verdict silently.
// This table runs the script against each tricky remote and reference form and checks the verdict that
// the text documents: `match` (exit 0), `other` (exit 4, another repository), `unproven` (exit 5, or
// the script's exit 1 for an input it refuses, which the text reads as not proven and stops as exit 5).

/**
 * @param list<string> $command
 * @param array<string, string> $environment
 * @return array{0: int, 1: string}
 */
function ownershipParityExec(array $command, string $directory, array $environment, string $input = ''): array
{
    $pipes = [];
    $process = proc_open(
        $command,
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $directory,
        $environment,
    );
    assert(is_resource($process));
    fwrite($pipes[0], $input);
    fclose($pipes[0]);
    $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $output];
}

/**
 * @return array{0: int, 1: string}
 */
function ownershipParityRun(string $remoteUrl, string $reference, ?string $globalConfig = null): array
{
    $root = sys_get_temp_dir() . '/ai-olympus-own-' . bin2hex(random_bytes(4));
    $repository = $root . '/repo';
    mkdir($repository, 0777, recursive: true);
    mkdir($root . '/home');

    $environment = [
        'GIT_CONFIG_GLOBAL' => $globalConfig ?? '/dev/null',
        'GIT_CONFIG_NOSYSTEM' => '1',
        'HOME' => $root . '/home',
        'LC_ALL' => 'C',
        'PATH' => (string) getenv('PATH'),
    ];

    ownershipParityExec(['git', 'init', '-q'], $repository, $environment);
    ownershipParityExec(['git', 'remote', 'add', 'origin', $remoteUrl], $repository, $environment);
    $result = ownershipParityExec(
        ['bash', dirname(__DIR__, 2) . '/skills/_shared/assert-current-repo.sh', $reference],
        $repository,
        $environment,
    );

    shell_exec('rm -rf ' . escapeshellarg($root));

    return $result;
}

function ownershipParityVerdict(int $exitCode): string
{
    return match ($exitCode) {
        0 => 'match',
        4 => 'other',
        default => 'unproven',
    };
}

/**
 * Runs the sed expressions that the text documents for the userinfo strip, extracted from the text itself.
 */
function ownershipParityDocumentedStrip(string $remoteUrl): string
{
    $path = dirname(__DIR__, 2) . '/skills/merge-github-pr/references/trusted-record-parser.md';
    $section = installerDocsSection((string) file_get_contents($path), '## The trusted ownership check');

    preg_match('/\\| sed -E((?: -e \'[^\']*\')+)`/', $section, $command);
    preg_match_all('/ -e \'([^\']*)\'/', $command[1] ?? '', $expressions);
    $arguments = ['sed', '-E'];

    foreach ($expressions[1] as $expression) {
        $arguments[] = '-e';
        $arguments[] = $expression;
    }

    [, $output] = ownershipParityExec($arguments, sys_get_temp_dir(), ['LC_ALL' => 'C', 'PATH' => (string) getenv('PATH')], $remoteUrl . "\n");

    return rtrim($output, "\n");
}

/**
 * @return array<string, array{0: string, 1: string, 2: string}>
 */
function ownershipParityRemoteForms(): array
{
    $pull = 'https://github.com/o/r/pull/1';

    return [
        'a look-alike host' => ['https://github.com.evil.example/o/r', $pull, 'unproven'],
        'another repository' => ['https://github.com/o/other', $pull, 'other'],
        'a scheme that is not allowed' => ['ftp://github.com/o/r', $pull, 'unproven'],
        'a user before git+https' => ['x@git+https://github.com/o/r', $pull, 'unproven'],
        'a user before https' => ['x@https://github.com/o/r', $pull, 'unproven'],
        'a user before the ssh scheme' => ['tok@ssh://github.com/o/r', $pull, 'unproven'],
        'a userinfo with a percent sign' => ['https://u%40x:p@github.com/o/r', $pull, 'unproven'],
        'encoded separator in a remote' => ['https://github.com/o%2fr', $pull, 'unproven'],
        'git+https scheme' => ['git+https://github.com/o/r', $pull, 'match'],
        'git+ssh scheme' => ['git+ssh://git@github.com/o/r', $pull, 'match'],
        'git+ssh scheme with a port' => ['git+ssh://git@github.com:22/o/r', $pull, 'match'],
        'github.com in the path of another host' => ['https://evil.example/x@github.com/o/r', $pull, 'unproven'],
        'git scheme' => ['git://github.com/o/r', $pull, 'match'],
        'https remote' => ['https://github.com/o/r.git', $pull, 'match'],
        'port on https' => ['https://github.com:443/o/r', $pull, 'match'],
        'scp-style host before a github.com lookalike' => ['evil.example:x@github.com:o/r', $pull, 'unproven'],
        'scp-style remote' => ['git@github.com:o/r.git', $pull, 'match'],
        'scp-style remote with an empty owner' => ['git@github.com:/o/r', $pull, 'unproven'],
        'scp-style remote with www' => ['git@www.github.com:o/r', $pull, 'match'],
        'scp-style userinfo with a percent sign' => ['%x@github.com:o/r', $pull, 'unproven'],
        'trailing slash' => ['https://github.com/o/r/', $pull, 'match'],
        'traversal in a remote' => ['https://github.com/o/r/../../x/y', $pull, 'unproven'],
        'unresolved ssh alias' => ['git@github-alias:o/r', $pull, 'unproven'],
        'upper-case scheme and host' => ['HTTPS://GitHub.COM/O/R', $pull, 'match'],
        'userinfo with an at sign' => ['https://user@corp.example:tok@github.com/o/r', $pull, 'match'],
        'www prefix on a remote' => ['https://www.github.com/o/r', $pull, 'match'],
    ];
}

test(
    'the documented verdict of a remote form equals the verdict of the ownership script',
    function (string $remote, string $reference, string $expected): void {
        [$exitCode] = ownershipParityRun($remote, $reference);

        expect(ownershipParityVerdict($exitCode))->toBe($expected);
    },
)->with(ownershipParityRemoteForms());

test(
    'the documented userinfo strip keeps the verdict of every remote form',
    function (string $remote, string $reference, string $expected): void {
        [$exitCode] = ownershipParityRun(ownershipParityDocumentedStrip($remote), $reference);

        expect(ownershipParityVerdict($exitCode))->toBe($expected);
    },
)->with(ownershipParityRemoteForms());

test('the documented userinfo strip removes a credential and keeps the host of an scp-style user', function (): void {
    expect(ownershipParityDocumentedStrip('https://user:tok@github.com/o/r'))->toBe('https://github.com/o/r')
        ->and(ownershipParityDocumentedStrip('https://user@corp.example:tok@github.com/o/r'))->toBe('https://github.com/o/r')
        ->and(ownershipParityDocumentedStrip('git@github.com:o/r'))->toBe('github.com:o/r')
        ->and(ownershipParityDocumentedStrip('evil.example:x@github.com:o/r'))->toBe('evil.example:x@github.com:o/r')
        ->and(ownershipParityDocumentedStrip('https://u%40tok:p@github.com/o/r'))->toBe('%')
        ->and(ownershipParityDocumentedStrip('tok%@github.com:o/r'))->toBe('%');
});

test(
    'the documented verdict of a reference form equals the verdict of the ownership script',
    function (string $reference, string $expected): void {
        [$exitCode] = ownershipParityRun('https://github.com/o/r', $reference);

        expect(ownershipParityVerdict($exitCode))->toBe($expected);
    },
)->with([
    'another host' => ['https://gitlab.com/o/r/pull/1', 'unproven'],
    'another repository' => ['https://github.com/o/other/pull/1', 'other'],
    'backslash' => ['https://github.com/o/r\\..\\x', 'unproven'],
    'encoded traversal' => ['https://github.com/o/r/%2e%2e/x', 'unproven'],
    'git+https scheme' => ['git+https://github.com/o/r/pull/1', 'match'],
    'host suffix attack' => ['https://github.com.evil.example/o/r', 'unproven'],
    'path userinfo lookalike' => ['https://github.com/x/y/pull/1@github.com/o/r', 'other'],
    'port on https' => ['https://github.com:443/o/r/pull/1', 'match'],
    'pull request' => ['https://github.com/o/r/pull/1', 'match'],
    'query and fragment' => ['https://github.com/o/r/pull/1?x=1#y', 'match'],
    'ssh scheme' => ['ssh://git@github.com/o/r', 'unproven'],
    'traversal' => ['https://github.com/o/r/../../x/y', 'unproven'],
    'upper-case scheme and host' => ['HTTPS://GITHUB.COM/o/r/pull/1', 'match'],
    'www prefix' => ['https://www.github.com/o/r/issues/2', 'match'],
]);

test('a global insteadOf rewrite changes the verdict unless the trusted git environment switches it off', function (): void {
    $root = sys_get_temp_dir() . '/ai-olympus-own-config-' . bin2hex(random_bytes(4));
    mkdir($root);
    file_put_contents(
        $root . '/gitconfig',
        "[url \"https://github.com/o/r\"]\n\tinsteadOf = https://github.com/x/y\n",
    );

    [$ambient] = ownershipParityRun('https://github.com/x/y', 'https://github.com/o/r/pull/1', $root . '/gitconfig');
    [$trusted] = ownershipParityRun('https://github.com/x/y', 'https://github.com/o/r/pull/1');

    shell_exec('rm -rf ' . escapeshellarg($root));

    expect(ownershipParityVerdict($ambient))->toBe('match')
        ->and(ownershipParityVerdict($trusted))->toBe('other');
});
