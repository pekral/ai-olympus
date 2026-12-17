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
            '**Installed copy check.** Before any other step, run `<commands>/_shared/check-install-current.sh` from the project root.',
        );
    }

    expect(packageSource('commands/_shared/krang-workflow.inc'))
        ->toContain('0. **Check the installed copy.** Run `<commands>/_shared/check-install-current.sh`')
        ->toContain('`<commands>/_shared/check-install-current.sh` (the installed copy against the vendor package; reads files, writes nothing)');
});

test('the installed copy check is executable and its self-test runs in the gate', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $script = packageSource('commands/_shared/check-install-current.sh');

    expect(is_executable($packageDir . '/commands/_shared/check-install-current.sh'))->toBeTrue();

    foreach ([
        'an older shared workflow stops the command',
        'a missing public command stops the command',
        'a missing Codex helper stops the command',
        'a project without the vendor package is skipped',
    ] as $scenario) {
        expect($script)->toContain($scenario);
    }

    /** @var array{scripts: array<string, array<int, string>>} $manifest */
    $manifest = json_decode((string) file_get_contents($packageDir . '/composer.json'), associative: true, depth: 512, flags: JSON_THROW_ON_ERROR);

    expect(implode(' ', $manifest['scripts']['shell-self-tests']))->toContain(' commands/_shared/check-install-current.sh');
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
