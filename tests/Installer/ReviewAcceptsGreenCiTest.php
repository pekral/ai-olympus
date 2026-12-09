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

test('one section owns the four conditions of a gate skip on green CI (issue #759)', function (): void {
    expect(greenCiSection())
        ->toContain('1. **The skip holds only when all four conditions hold.**')
        ->toContain('- **CI is Green on the exact head, and it proves a run.**')
        ->toContain('read from the pull request\'s current `headRefOid`')
        ->toContain('- **The branch does not control the CI evidence.**')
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

test('a skipped or neutral check is no evidence and a green run needs one passing check (issue #759)', function (): void {
    expect(greenCiSection())
        ->toContain('At least one check exists, and every check has the conclusion `SUCCESS` in `statusCheckRollup[]`.')
        ->toContain('A `SKIPPED` or `NEUTRAL` check counts as not run, never as a pass, so it keeps the gate.')
        ->toContain('no check with a `SUCCESS` conclusion')
        ->toContain('The repository has CI by step 1 of *A repository with CI waits for CI instead of a local pre-push gate*')
        ->toContain('read from the default branch');
});

test('a branch that changes how CI runs keeps the gate (issue #759)', function (): void {
    expect(greenCiSection())
        ->toContain('touches no file under `.github/workflows/` or `.github/actions/`')
        ->toContain('no other file that a workflow reads to choose or define its jobs')
        ->toContain('such as a path filter, a matrix file, or a script a workflow step runs')
        ->toContain('so the gate runs.');
});

test('a billing failure of CI and any non-green state still run the local gate (issue #759)', function (): void {
    expect(greenCiSection())
        ->toContain('A check that failed only on a billing or spending-limit message')
        ->toContain('but it never ran either, so it proves nothing about the code')
        ->toContain('CI that did not run in full means the gate runs locally, as step 5 of')
        ->toContain('A failed check, a pending check, a missing check, no check with a `SUCCESS` conclusion, no CI, a head')
        ->toContain('A commit this run landed that changes the diff, whether a review fix, a scoped-pass fix, or a gate fix,')
        ->toContain('ends the skip');
});

test('a CI acceptance writes no Quality gate line and copies no check name (issue #759)', function (): void {
    expect(greenCiSection())
        ->toContain('A CI acceptance writes no `Quality gate:` line at all')
        ->toContain('The header line reads `Gate basis: CI — <n> checks passed on <full head SHA>, project gate not run`.')
        ->toContain('`<n>` is the number of checks with a `SUCCESS` conclusion.')
        ->toContain('The line copies no check name, because the branch controls those names.');
    expect(greenCiSection())->not->toContain('<each check name>');
    expect(greenCiSection())->not->toContain('not run — every CI check');

    $merge = packageSource('skills/merge-github-pr/SKILL.md');

    expect($merge)
        ->toContain('The `Quality gate:` line must state the gate\'s outcome and it must be green.')
        ->toContain('**The record names this exact commit.**');
    expect($merge)->not->toContain('Gate basis');
    expect($merge)->not->toContain('CI basis');
});

test('the finalization of a review accepts green CI before it runs the gate (issue #759)', function (): void {
    $finalization = packageSource('commands/_shared/orchestration/process-code-review.inc');
    $accept = strpos($finalization, '- **Accept green CI on the reviewed head before you run the gate.**');
    $gate = strpos($finalization, '- **Run the full quality gate now');

    expect($accept)->not->toBeFalse()
        ->and($gate)->not->toBeFalse();
    expect((int) $accept)->toBeLessThan((int) $gate);
    expect($finalization)
        ->toContain(greenCiTitle())
        ->toContain('run no gate: *PR update* renders its `Gate basis:` line and no `Quality gate:` line')
        ->toContain('the handoff reports `gate: passed — CI basis, no local run`')
        ->toContain('Otherwise the next bullet runs as written.')
        ->toContain('A CI acceptance writes none.');
    expect($finalization)->not->toContain('not run — every CI check');
});

test('the review loop keeps the pre-push gate exception and stays under its word cap (issue #759)', function (): void {
    $loop = packageSource('commands/_shared/orchestration/process-code-review.inc');

    expect($loop)->toContain(
        '**Do not run fixers, checkers, or the full build inside the review loop.** Per '
        . '`@skills/resolve-issue/references/quality-gates.md` *Gate placement — deferred to the merge boundary*, '
        . 'only its pre-push gate runs before each push; *Finalization* below runs the full gate once.',
    );

    $body = (string) preg_replace('/\A---\R.*?\R---\R/s', '', $loop);

    expect(count((array) preg_split('/\s+/', trim($body))))->toBeLessThan(5_000);
});

test('leonardo states the basis and never runs the gate in a review-only run (issue #759)', function (): void {
    $leonardo = packageSource('agents/leonardo.md');

    expect($leonardo)
        ->toContain('Run no gate: read the CI result of the head from the loaded `statusCheckRollup[]`')
        ->toContain(greenCiTitle())
        ->toContain('render the `Gate basis:` header line and no `Quality gate:` line')
        ->toContain('Copy no check name into it: the branch controls those names.')
        ->toContain('In every other CI state render neither line.')
        ->toContain('(after a CI acceptance, `gate basis CI on <head SHA>, project gate not run`)')
        ->toContain('When *Finalization* accepted green CI in place of a run, cite that line as the gate result.');
});

test('the review-only mode runs no gate and the code-review rules name the basis (issue #759)', function (): void {
    expect(packageSource('commands/_shared/orchestration/review-only-mode.inc'))
        ->toContain('**The review-only run never runs the project\'s quality gate in the review round.**')
        ->toContain(greenCiTitle())
        ->toContain('in the `Gate basis:` header line')
        ->toContain('with no `Quality gate:` line')
        ->toContain('In every other CI state, a billing failure included, the review renders neither line and runs no gate.');

    expect(packageSource('rules/code-review/review-process.md'))
        ->toContain('- **Quality gate — green CI on the exact reviewed head carries it.**')
        ->toContain('(every check `SUCCESS`, at least one; `SKIPPED` and `NEUTRAL` count as not run), the branch changes no CI definition')
        ->toContain('writes a `Gate basis:` header line with the count of passing checks and the head SHA, copies no check name')
        ->toContain('writes no `Quality gate:` line')
        ->toContain('Any other CI state, a billing failure included, keeps the gate. A review-only run never runs it.')
        ->toContain('The pre-merge gate of `@skills/merge-github-pr/SKILL.md` stays as it is.');

    expect(packageSource('rules/code-review/general.md'))
        ->toContain('a `Gate basis:` line in its place when green CI on the head carried the gate');
});

test('both report templates render a Gate basis line instead of the Quality gate line (issue #759)', function (string $template): void {
    $source = packageSource($template);

    expect($source)
        ->toContain('**Gate basis:** CI — {n} checks passed on {full head SHA}, project gate not run')
        ->toContain('render this line only when green CI on the head carried the gate, in place of the `Quality gate:` line')
        ->toContain('Copy no check name into it.')
        ->toContain('and on a run whose gate green CI carried (the `Gate basis:` line stands instead)');
    expect($source)->not->toContain('not run — every CI check');
    expect($source)->not->toContain('{each check name}');
})->with([
    'GitHub pull-request review' => ['skills/code-review-github/templates/pr-comment-output.md'],
    'standalone review' => ['skills/code-review/templates/review-output.md'],
]);

test('no record that CI accepted carries a Quality gate line (issue #759)', function (): void {
    $corpus = implode("\n", array_filter(
        packageTextFiles(),
        static fn (string $path): bool => preg_match('#^(rules|skills|agents|commands|codex)/#', $path) === 1,
        ARRAY_FILTER_USE_KEY,
    ));

    expect($corpus)->not->toContain('not run — every CI check');
    expect($corpus)->not->toContain('`Quality gate:` line as `not run');
    expect(packageSource('skills/code-review-github/references/cr-wrapper-contract.md'))
        ->toContain('or `Gate basis:` instead of it when green CI carried the gate');
});

test('the carry-forward script knows the Gate basis label (issue #759)', function (): void {
    expect(packageSource('commands/_shared/review-carry-forward.sh'))
        ->toContain('Review independence|Quality gate|Gate basis|Settled points')
        ->toContain('a review whose gate green CI carried (a Gate basis line) carries forward');
});

test('the orchestrator reads the CI acceptance as a finished review and stays inside its size budget (issue #759)', function (): void {
    $krang = packageSource('commands/_shared/krang-workflow.inc');

    expect($krang)
        ->toContain('or *Finalization* accepted green CI on that head — the review is finished.')
        ->toContain('When the gate passed and no new round opened, promote the pull request yourself');
    expect(strlen($krang))->toBeLessThanOrEqual(134_999);
});
