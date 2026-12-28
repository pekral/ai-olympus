<?php

declare(strict_types = 1);

test('merge verification reuses API access and the loaded parser without copying a repository', function (): void {
    $owner = packageSource('skills/merge-github-pr/references/trusted-record-parser.md');

    expect($owner)->toContain('permissions.push: true')
        ->toContain('Reuse the successful repository API result')
        ->toContain('"<skills>/code-review-github/scripts/load-issue.sh" "<PR-URL>"')
        ->toContain('"$HOME/.local/bin/ai-review-engine" trusted-report focused "<loader-file>"')
        ->toContain('"$HOME/.local/bin/ai-review-engine" trusted-report body "<loader-file>"')
        ->toContain('A failed loader gives no document.')
        ->toContain('every non-zero exit stops work on that repository.');
});

test('API access never replaces review independence or a passing gate on the exact head', function (): void {
    $owner = packageSource('skills/merge-github-pr/references/trusted-record-parser.md');

    expect($owner)->toContain('API access never substitutes for a required review or CI.')
        ->toContain('A `Review independence:` line of the record can only withhold Source 2, never grant it,')
        ->toContain('helper-agents=allowed')
        ->toContain('source=manifest')
        ->toContain('source=default')
        ->toContain('<commands>/_shared/verify-gate.sh --tier full <headRefOid>')
        ->toContain('requires the recorded `sha` to equal the gated head, with `fresh_exit_code` equal to `0`');
});

test('no shipped workflow requires the discarded clone or export verification protocol', function (): void {
    $violations = [];

    foreach (array_keys(packageTextFiles()) as $path) {
        if (preg_match('#^(rules|skills|commands|agents)/.*\.(md|inc)$#', $path) !== 1) {
            continue;
        }

        foreach (['untouched clone', 'verify-installed-copy.sh', 'export-trusted-copy.sh', '<clone>'] as $retired) {
            if (str_contains(packageSource($path), $retired)) {
                $violations[] = $path . ': ' . $retired;
            }
        }
    }

    expect($violations)->toBe([]);
});
