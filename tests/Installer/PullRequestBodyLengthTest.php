<?php

declare(strict_types = 1);

test('the body check is the one owner of the count, and no rule or skill counts the body itself', function (): void {
    $handRolled = 'mb_strlen((string) file_get_contents($argv[1]))';
    $countsItself = static fn (string $content, string $path): bool => (str_starts_with($path, 'rules/') || str_starts_with($path, 'skills/'))
        && str_ends_with($path, '.md')
        && str_contains($content, $handRolled);

    expect(array_keys(array_filter(packageTextFiles(), $countsItself, ARRAY_FILTER_USE_BOTH)))->toBe([]);
});

test('verbatim security and package content moves to an overflow comment instead of being shortened', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $rule = (string) file_get_contents($packageDir . '/rules/git/pull-requests.md');
    $verbatim = '**Verbatim content never shrinks; it moves to an overflow comment.** Shortening never rewrites, merges, or drops '
        . 'an item of the Security acceptance checklist or a package row of a dependency-update body.';
    $publish = '`~/.local/bin/ai-team github-comment <skills> <PR-URL> <file> pr-body-overflow`, '
        . 'headed `## Pull-request body overflow`';

    expect($rule)->toContain($verbatim)
        ->and($rule)->toContain('move that content unchanged into one comment published on the pull request after the body')
        ->and($rule)->toContain($publish)
        ->and($rule)->not->toContain('the count per event class and every distinct host and external-write target');
});

test('the overflow delete is a named exception of the delete-helper boundary, granted to donatello on both platforms', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $rule = (string) file_get_contents($packageDir . '/rules/git/pull-requests.md');
    $orchestration = (string) file_get_contents($packageDir . '/rules/compound-engineering/orchestration.md');
    $agent = (string) file_get_contents($packageDir . '/agents/donatello.md');
    $codex = (string) file_get_contents($packageDir . '/codex/agents/donatello.toml');
    $helperCall = '~/.local/bin/ai-team delete-comment <skills> -- github <PR-URL> <comment-id>';

    expect($rule)->toContain('`donatello`, the run that published the overflow comment')
        ->and($rule)->toContain('named exception of `@rules/compound-engineering/orchestration.md` *Bash capability boundary*')
        ->and($orchestration)->toContain('only `april` in `@skills/verify-merge-readiness/SKILL.md` may invoke them')
        ->and($orchestration)->toContain(
            '**One named exception to the delete-helper limit.** The two-argument form `' . $helperCall
            . '` that `donatello` runs after it published a pull-request body overflow comment',
        )
        ->and($orchestration)->toContain(
            '| `donatello` | Delete an older pull-request body overflow comment of its own account on the pull request it works on, '
            . 'once it published the newer overflow comment | L1 |',
        )
        ->and($agent)->toContain(
            'the one named delete is the two-argument form `AUDIT_TRAIL_FILE=<abs .audit path> AUDIT_TRAIL_ROLE=donatello ' . $helperCall . '`',
        )
        ->and($agent)->toContain('never with the protected-id arguments and never on any other comment')
        ->and($codex)->toContain('The delete helper `~/.local/bin/ai-team delete-comment <skills> -- github` that the *Bash boundary* of the source definition names')
        ->and($codex)->toContain('`AUDIT_TRAIL_ROLE=donatello`');
});
