<?php

declare(strict_types = 1);

use Symfony\Component\Process\Process;

test('the Markdown landing gate checks an exact text-only diff and routes other changes to the full gate', function (string $change, int $expected): void {
    $checkout = sys_get_temp_dir() . '/markdown-gate-' . bin2hex(random_bytes(6));
    mkdir($checkout);
    register_shutdown_function(static fn (): int => (new Process(['rm', '-rf', $checkout]))->run());
    manifestRepositoryGit($checkout, 'init', '-q');

    if ($change === 'binary-with-text-attribute') {
        file_put_contents($checkout . '/.gitattributes', "*.md diff\n");
        manifestRepositoryGit($checkout, 'add', '.gitattributes');
    }

    manifestRepositoryGit($checkout, 'commit', '-q', '--allow-empty', '-m', 'base');
    $base = manifestRepositoryGit($checkout, 'rev-parse', 'HEAD');

    match ($change) {
        'markdown', 'mixed' => file_put_contents($checkout . '/Guide with spaces.md', "# Guide\n"),
        'whitespace' => file_put_contents($checkout . '/README.md', "# Guide \t\n"),
        'symlink' => symlink('README.md', $checkout . '/link.md'),
        'binary', 'binary-with-text-attribute' => file_put_contents($checkout . '/README.md', "\0\x01\x02"),
        default => null,
    };

    if ($change === 'mixed') {
        file_put_contents($checkout . '/source.php', '<?php');
    }

    manifestRepositoryGit($checkout, 'add', '--all');
    manifestRepositoryGit($checkout, 'commit', '-q', '--allow-empty', '-m', 'head');
    $head = manifestRepositoryGit($checkout, 'rev-parse', 'HEAD');
    $script = dirname(__DIR__, 3) . '/commands/_shared/check-markdown-merge.sh';
    $check = new Process(['bash', $script, 'check', $base, $head], $checkout);
    $check->run();
    expect($check->getExitCode())->toBe($expected);

    if ($expected === 0) {
        expect($check->getOutput())->toBe("markdown-gate=check head=$head base=$base\n");
    }
})->with([
    'binary data with a text diff attribute' => ['binary-with-text-attribute', 5],
    'binary data with Markdown suffix' => ['binary', 5],
    'empty diff' => ['empty', 5],
    'Markdown with spaces' => ['markdown', 0],
    'mixed Markdown and PHP' => ['mixed', 5],
    'symbolic link with Markdown suffix' => ['symlink', 5],
    'whitespace failure' => ['whitespace', 4],
]);
