<?php

declare(strict_types = 1);

// A host project runs the installed copy of the commands, never vendor/. These pins keep every
// command start, the publish dispatch, and the review-only preflight bound to their checks.

test('every public command checks the installed copy before any other step', function (): void {
    $commands = glob(dirname(__DIR__, 2) . '/commands/*.md');

    expect($commands)->toBeArray();
    expect($commands === false ? 0 : count($commands))->toBeGreaterThan(0);

    foreach ($commands === false ? [] : $commands as $command) {
        $text = (string) file_get_contents($command);

        if (basename($command) === 'prepare-pr-for-merge.md') {
            expect($text)->toContain('Load `prepare-issue-for-merge.md` from the same installed command directory');

            continue;
        }

        expect($text)->toContain(
            '**Installed copy check.** Before any other step, run `~/.local/bin/ai-team install-current --commands <commands>` from the project root.',
        );
    }

    expect(packageSource('commands/_shared/krang-workflow.inc'))
        ->toContain('0. **Check the installed copy.** Run `~/.local/bin/ai-team install-current --commands <commands>`')
        ->toContain('`~/.local/bin/ai-team install-current --commands <commands>` (the installed copy against the vendor package; reads files, writes nothing)');
});

test('the publish dispatch waits for the findings check and review-only records the currentness proof', function (): void {
    expect(packageSource('commands/_shared/orchestration/review-publication.inc'))
        ->toContain('post-inline-review.sh check-findings <head SHA> <findings-file>')
        ->toContain('Never dispatch April with refused findings.');

    expect(packageSource('commands/_shared/orchestration/review-only-mode.inc'))
        ->toContain('Append one line per PR to the brief under `## Currentness`')
        ->toContain('A PR without the line, or with a route other than `current` or `rebased`, gets no carry decision and no review dispatch.')
        ->toContain('run `check-findings` as `commands/_shared/orchestration/review-publication.inc` *Evidence for April* directs');

    expect(packageSource('commands/_shared/code-review-github/post-inline-review.sh'))
        ->toContain('evidence must open with its kind')
        ->toContain('check-findings accepts findings that carry evidence, and posts nothing');
});
