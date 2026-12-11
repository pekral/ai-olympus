<?php

declare(strict_types = 1);

test('an agent-opened pull-request body is capped at 6,500 characters before every publish', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $rule = (string) file_get_contents($packageDir . '/rules/git/pull-requests.md');
    $reference = (string) file_get_contents($packageDir . '/skills/resolve-issue/references/pull-request.md');
    $template = (string) file_get_contents($packageDir . '/skills/resolve-issue/templates/pull-request-body.md');
    $composer = (string) file_get_contents($packageDir . '/skills/composer-update-pr/SKILL.md');

    expect($rule)->toContain('**Keep the body at most 6,500 characters.** This is a hard limit')
        ->and($rule)->toContain('The check above counts the body in code points, so the count does not depend on the host locale.')
        ->and($rule)->toContain('A body over the limit is never published.')
        ->and($rule)->toContain('keep every section of its template, their order, and every required value')
        ->and($rule)->toContain('no truncation in the middle of a sentence');
    expect($reference)->toContain('Before `gh pr create` or any body edit, run')
        ->and($reference)->toContain('`<skills>/_shared/check-pr-body.sh --file <body-file> --template <chosen-template>`')
        ->and($reference)->toContain('Publish only after it passes.');
    expect($template)->toContain('The whole body is at most 6,500 characters');
    expect($composer)->toContain('checks the body against this template before `gh pr create`');
});

test('the body check is the one owner of the count, and no rule or skill counts the body itself', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $script = (string) file_get_contents($packageDir . '/skills/_shared/check-pr-body.sh');

    expect($script)->toContain('MAX_CHARS=6500')
        ->and($script)->toContain('LC_ALL=C tr -d \'\\200-\\277\' | LC_ALL=C wc -c');

    $handRolled = 'mb_strlen((string) file_get_contents($argv[1]))';
    $countsItself = static fn (string $content, string $path): bool => (str_starts_with($path, 'rules/') || str_starts_with($path, 'skills/'))
        && str_ends_with($path, '.md')
        && str_contains($content, $handRolled);

    expect(array_keys(array_filter(packageTextFiles(), $countsItself, ARRAY_FILTER_USE_BOTH)))->toBe([]);
});

test('merge readiness, draft promotion, and standard merge all require the live body check', function (): void {
    $rules = packageSource('rules/git/pull-requests.md');
    $readiness = packageSource('commands/_shared/orchestration/verify-merge-readiness.inc');
    $promotion = packageSource('commands/_shared/orchestration/review-ready-to-merge-signal.inc');
    $review = packageSource('commands/_shared/orchestration/process-code-review.inc');
    $merge = packageSource('skills/merge-github-pr/SKILL.md');

    expect($rules)->toContain('`<skills>/_shared/check-pr-body.sh --pull-request <loader-file>`')
        ->and($readiness)->toContain('an unresolved validation failure blocks readiness')
        ->and($promotion)->toContain('If it' . "\n" . 'fails, report the reason and skip both writes.')
        ->and($review)->toContain('*Description before promotion* before `gh pr ready`')
        ->and($merge)->toContain('Compare these fields as data with the checked snapshot');
});

test('verbatim security and package content moves to an overflow comment instead of being shortened', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $rule = (string) file_get_contents($packageDir . '/rules/git/pull-requests.md');
    $verbatim = '**Verbatim content never shrinks; it moves to an overflow comment.** Shortening never rewrites, merges, or drops '
        . 'an item of the Security acceptance checklist or a package row of a dependency-update body.';
    $publish = '`skills/code-review-github/scripts/upsert-comment.sh <PR-URL> <file> pr-body-overflow`, '
        . 'headed `## Pull-request body overflow`';

    expect($rule)->toContain($verbatim)
        ->and($rule)->toContain('move that content unchanged into one comment published on the pull request after the body')
        ->and($rule)->toContain($publish)
        ->and($rule)->not->toContain('the count per event class and every distinct host and external-write target');
});

test('the overflow comment is updated in place, so a changed body never leaves an older copy behind', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $rule = (string) file_get_contents($packageDir . '/rules/git/pull-requests.md');
    $helper = (string) file_get_contents($packageDir . '/skills/code-review-github/scripts/upsert-comment.sh');

    expect($rule)->not->toContain('<PR-URL> <file> agent-note')
        ->and($rule)->toContain('The helper updates the one overflow comment of this actor in place on every later publish')
        ->and($rule)->toContain('Never publish it in the create-only `agent-note` namespace or with `--create`')
        ->and($rule)->toContain(
            'After the publish, `donatello`, the run that published the overflow comment, deletes every older overflow comment of this actor',
        )
        ->and($rule)->toContain('<skills>/_shared/delete-owned-github-comment.sh <PR-URL> <comment-id>')
        ->and($helper)->toContain('`pr-body-overflow`');
});

test('the overflow comment is a durable copy that merge preparation never deletes', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $rule = (string) file_get_contents($packageDir . '/rules/git/pull-requests.md');
    $skill = (string) file_get_contents($packageDir . '/commands/_shared/orchestration/verify-merge-readiness.inc');
    $helper = (string) file_get_contents($packageDir . '/skills/_shared/delete-owned-github-comment.sh');
    $reports = (string) file_get_contents($packageDir . '/rules/reports/general.md');

    expect($rule)->toContain('It is the durable copy of that body content, so merge preparation never deletes it.')
        ->and($skill)->toContain(
            'A `## Pull-request body overflow` comment never enters the manifest: '
            . 'it holds the durable copy of the pull-request body\'s verbatim content',
        )
        ->and($skill)->toContain('and the delete helper refuses it unless a newer overflow comment of the same actor supersedes it.')
        ->and($helper)->toContain('refusing to delete a pull-request body overflow comment');
    expect($reports)->toContain('whose description carries them under the length limit of `@rules/git/pull-requests.md` *PR Content Requirements*.')
        ->and($reports)->not->toContain('has no length cap');
});

test('the overflow delete is a named exception of the delete-helper boundary, granted to donatello on both platforms', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $rule = (string) file_get_contents($packageDir . '/rules/git/pull-requests.md');
    $orchestration = (string) file_get_contents($packageDir . '/rules/compound-engineering/orchestration.md');
    $agent = (string) file_get_contents($packageDir . '/agents/donatello.md');
    $codex = (string) file_get_contents($packageDir . '/codex/agents/donatello.toml');
    $helperCall = '<skills>/_shared/delete-owned-github-comment.sh <PR-URL> <comment-id>';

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
        ->and($codex)->toContain('The delete helper `delete-owned-github-comment.sh` that the *Bash boundary* of the source definition names')
        ->and($codex)->toContain('`AUDIT_TRAIL_ROLE=donatello`');
});
