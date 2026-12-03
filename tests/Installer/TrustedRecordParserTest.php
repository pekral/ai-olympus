<?php

declare(strict_types = 1);

test('merge verification reuses API access and the loaded parser without copying a repository', function (): void {
    $owner = packageSource('skills/merge-github-pr/references/trusted-record-parser.md');

    expect($owner)->toContain('permissions.push: true')
        ->toContain('Reuse the successful repository API result')
        ->toContain('"<skills>/code-review-github/scripts/load-issue.sh" "<PR-URL>"')
        ->toContain('"<skills>/_shared/cr-header.sh" --focused-marker "<loader-file>"')
        ->toContain('"<skills>/_shared/cr-header.sh" --report "<loader-file>"')
        ->toContain('A failed loader gives no document.')
        ->toContain('Every non-zero exit stops work on that repository.');
});

test('API access never replaces review independence or a passing gate on the exact head', function (): void {
    $owner = packageSource('skills/merge-github-pr/references/trusted-record-parser.md');

    expect($owner)->toContain('API access never substitutes for a required review or CI.')
        ->toContain('A `Review independence:` line can withhold Source 2, never grant it.')
        ->toContain('helper-agents=allowed')
        ->toContain('source=manifest')
        ->toContain('source=default')
        ->toContain('<commands>/_shared/verify-gate.sh --tier full <headRefOid>')
        ->toContain('requires the recorded `sha` to equal the gated head, with `fresh_exit_code` equal to `0`');
});

test('no shipped workflow requires the discarded clone or export verification protocol', function (): void {
    foreach (array_keys(packageTextFiles()) as $path) {
        if (preg_match('#^(rules|skills|commands|agents)/.*\.(md|inc)$#', $path) !== 1) {
            continue;
        }

        expect(packageSource($path))->not->toContain('untouched clone')
            ->not->toContain('verify-installed-copy.sh')
            ->not->toContain('export-trusted-copy.sh')
            ->not->toContain('<clone>');
    }
});
