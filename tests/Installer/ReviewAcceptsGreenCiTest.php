<?php

declare(strict_types = 1);

function greenCiSection(): string
{
    $reference = packageSource('skills/resolve-issue/references/quality-gates.md');
    $start = strpos($reference, '### A code review accepts green CI on the reviewed head as its gate result');
    $end = strpos($reference, '## Machine gate record — one run per tree');

    expect($start)->not->toBeFalse()
        ->and($end)->not->toBeFalse();

    return substr($reference, (int) $start, (int) $end - (int) $start);
}

function greenCiTitle(): string
{
    return '*A code review accepts green CI on the reviewed head as its gate result*';
}

function greenCiLine(): string
{
    return '`not run — every CI check passed on <head SHA>: <checks>`';
}

test('one section owns the three conditions of a gate skip on green CI (issue #759)', function (): void {
    expect(greenCiSection())
        ->toContain('1. **The skip holds only when all three conditions hold.**')
        ->toContain('- **CI is Green on the exact head.**')
        ->toContain('read from the pull request\'s current `headRefOid`')
        ->toContain('- **The run changed no diff.**')
        ->toContain('A commit that leaves the fingerprint unchanged, such as a content-identical rebase, keeps it.')
        ->toContain('- **Every check of the head ran.**')
        ->toContain('2. **Any other state keeps the gate.**')
        ->toContain('3. **A review-only run never runs the gate.**')
        ->toContain('5. **The start head is the first round\'s head.**');

    $corpus = implode("\n", array_filter(
        packageTextFiles(),
        static fn (string $path): bool => preg_match('#^(rules|skills|agents|commands|codex)/#', $path) === 1,
        ARRAY_FILTER_USE_KEY,
    ));

    expect(substr_count($corpus, '### A code review accepts green CI on the reviewed head as its gate result'))->toBe(1)
        ->and(substr_count($corpus, '- **The run changed no diff.**'))->toBe(1);
});

test('a billing failure of CI and any non-green state still run the local gate (issue #759)', function (): void {
    expect(greenCiSection())
        ->toContain('A check that failed only on a billing or spending-limit message')
        ->toContain('but it never ran either, so it proves nothing about the code')
        ->toContain(
            'CI that did not run in full means the gate runs locally, as step 5 of *A repository with CI waits for CI instead of a local pre-push gate* states.',
        )
        ->toContain(
            'A failed check, a pending check, a missing check, no CI, a head the CI run did not check out, and a state that cannot be read all run the gate',
        )
        ->toContain('A commit this run landed that changes the diff, whether a review fix, a scoped-pass fix, or a gate fix, ends the skip');
});

test('the skip line is no gate record and the pre-merge gate stays as it is (issue #759)', function (): void {
    expect(greenCiSection())
        ->toContain('`not run — every CI check passed on <full head SHA>: <each check name>`')
        ->toContain('It names no record and no `green`.')
        ->toContain('so the line below is no gate record and the merge accepts a record or runs the gate itself, as before.');

    $merge = packageSource('skills/merge-github-pr/SKILL.md');

    expect($merge)
        ->toContain('The `Quality gate:` line must state the gate\'s outcome and it must be green.')
        ->toContain('**The record names this exact commit.**')
        ->not->toContain('CI basis')
        ->not->toContain('not run — every CI check');
});

test('the finalization of a review accepts green CI before it runs the gate (issue #759)', function (): void {
    $finalization = packageSource('commands/_shared/orchestration/process-code-review.inc');
    $accept = strpos($finalization, '- **Accept green CI on the reviewed head before you run the gate.**');
    $gate = strpos($finalization, '- **Run the full quality gate now');

    expect($accept)->not->toBeFalse()
        ->and($gate)->not->toBeFalse()
        ->and($accept)->toBeLessThan($gate);
    expect($finalization)
        ->toContain(greenCiTitle())
        ->toContain('When all three of its conditions hold, run no gate')
        ->toContain('the handoff reports `gate: passed — CI basis, no local run`')
        ->toContain(
            'In every other state, including a billing failure of CI and a commit of this run that changed the diff, the next bullet runs as written.',
        )
        ->toContain('After a CI acceptance it is the ' . greenCiLine());
});

test('leonardo states the skip and never runs the gate in a review-only run (issue #759)', function (): void {
    $leonardo = packageSource('agents/leonardo.md');

    expect($leonardo)
        ->toContain('Run no gate: read the CI result of the head from the loaded `statusCheckRollup[]`')
        ->toContain(greenCiTitle())
        ->toContain('render the `Quality gate:` line as ' . greenCiLine())
        ->toContain('In every other CI state render no `Quality gate:` line.')
        ->toContain('(after a CI acceptance, `quality gate not run — CI passed on <head SHA>`)')
        ->toContain('When *Finalization* accepted green CI in its place, cite that line as the gate result.');
});

test('the review-only mode runs no gate and the code-review rules name the skip (issue #759)', function (): void {
    expect(packageSource('commands/_shared/orchestration/review-only-mode.inc'))
        ->toContain('**The review-only run never runs the project\'s quality gate.**')
        ->toContain(greenCiTitle())
        ->toContain('In every other CI state, a billing failure included, the run renders no `Quality gate:` line and still runs no gate.');

    expect(packageSource('rules/code-review/review-process.md'))
        ->toContain('- **Quality gate — green CI on the exact reviewed head carries it.**')
        ->toContain('every CI check passed on the exact head SHA that the round reviews and the run landed no commit that changes the diff')
        ->toContain('A failed, pending, or missing check, a billing failure, no CI at all, and a commit of the run that changed the diff keep the gate.')
        ->toContain('A review-only run never runs it.')
        ->toContain('The pre-merge gate of `@skills/merge-github-pr/SKILL.md` stays as it is.');

    expect(packageSource('rules/code-review/general.md'))->toContain(greenCiTitle());
});

test('both report templates render the skip line without a command, a record, or the word green (issue #759)', function (string $template): void {
    expect(packageSource($template))
        ->toContain('render `not run — every CI check passed on {full head SHA}: {each check name}` instead, with no command, no record, and no `green`');
})->with([
    'GitHub pull-request review' => ['skills/code-review-github/templates/pr-comment-output.md'],
    'standalone review' => ['skills/code-review/templates/review-output.md'],
]);

test('the orchestrator reads the CI acceptance as a finished review and stays inside its size budget (issue #759)', function (): void {
    $krang = packageSource('commands/_shared/krang-workflow.inc');

    expect($krang)
        ->toContain('or exits `5` and the textual record is green, or *Finalization* accepted green CI on that head — the review is finished.')
        ->toContain('When the gate passed and no new round opened, promote the pull request yourself');
    expect(strlen($krang))->toBeLessThanOrEqual(134_999);
});
