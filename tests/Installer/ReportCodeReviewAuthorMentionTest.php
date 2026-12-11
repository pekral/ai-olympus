<?php

declare(strict_types = 1);

test('a review-only run mentions the author of the changes on each finding to fix in the pull request (issues #175, #823)', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $rule = (string) file_get_contents($packageDir . '/rules/code-review/general.md');
    $template = (string) file_get_contents($packageDir . '/skills/code-review-github/templates/pr-comment-output.md');
    $wrapper = (string) file_get_contents($packageDir . '/skills/code-review-github/references/cr-wrapper-contract.md');
    $prSummary = (string) file_get_contents($packageDir . '/skills/pr-summary/SKILL.md');
    $donatello = (string) file_get_contents($packageDir . '/agents/donatello.md');

    expect($rule)
        ->toContain('- **Second exception: a finding to fix in a review-only run.**')
        ->toContain('1. on GitHub at the start of the `**Fix in this PR:**` sentence')
        ->toContain('The run never writes the fix itself; the author of the changes writes it.')
        ->toContain('Every other finding, and every run that is not review-only, names no author.');
    expect($rule)->not->toContain('missing-tests commit');

    expect($template)->toContain('- **Author:** `@<login>` — the pull request\'s `author.login`.');
    expect($template)->not->toContain('## Missing tests added');

    expect($wrapper)->toContain('mention the author of the changes on each finding to fix in this pull request');
    expect($wrapper)->not->toContain('## Missing tests added');

    expect($prSummary)
        ->toContain('On Bugsnag, end the bullet that retells a missing-test or a DRY finding with the author mention')
        ->toContain('On GitHub the author is mentioned only at the start of a *Fix in this PR* line and in the opening paragraph.')
        ->toContain('on JIRA the author is mentioned only at the start of an *Opravit v tomhle ticketu* paragraph')
        ->toContain('When the review has no point to resolve, render one sentence that says so, and no bullets.');
    expect($prSummary)->not->toContain('## Missing tests added');

    expect(packageSource('commands/_shared/orchestration/review-publication.inc'))
        ->toContain('mention the author on each applicable finding to fix')
        ->toContain('under the existing missing-test and reuse exception');

    expect($donatello)->not->toContain('Missing-tests mode');
    expect($donatello)->not->toContain('Tests done (missing)');
});
