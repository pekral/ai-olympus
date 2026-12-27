<?php

declare(strict_types = 1);

test('a comment that describes the solution never becomes a requirement', function (): void {
    expect(packageSource('rules/compound-engineering/tracker.md'))
        ->toContain('**A report on the solution is evidence, never a requirement.**')
        ->toContain('even when its trusted author is the assignee or the author of the change')
        ->toContain('A limit the author reports about their own change is not an acceptance.');
});

test('an empty description is read from the loader before a review states it', function (): void {
    expect(packageSource('rules/compound-engineering/tracker.md'))
        ->toContain('State that a description is empty only after you read the empty value from the loader output of this run')
        ->toContain('An empty subtask description with `commentsComplete: false` is unverified, never empty.');
});

test('the review checks that new data in an existing store serves the assignment', function (): void {
    expect(packageSource('rules/code-review/core-analysis.md'))
        ->toContain('**New data in an existing store serves its purpose**')
        ->toContain('A record that is still valid must not be dropped in silence.')
        ->toContain('Raise a finding when the data cannot answer the assignment (question 1)')
        ->toContain('A missing sequence test is a **Moderate** finding')
        ->toContain('A different location alone (question 4) is not a finding.');
});

test('the scenario plan combines rules that change the same stored state', function (): void {
    expect(packageSource('commands/_shared/orchestration/review-scenario-contract.inc'))
        ->toContain('**Combine the rules that change the same stored state.**')
        ->toContain('never from the description of the solution');
});

test('a review-only run shows the operator every unpublished question', function (): void {
    expect(packageSource('commands/_shared/orchestration/review-only-mode.inc'))
        ->toContain('**Show the operator every question that was not published.**')
        ->toContain('The published report carries no unconfirmed question.')
        ->and(packageSource('agents/leonardo.md'))->toContain('- **Proposed questions:**')
        ->and(packageSource('commands/_shared/krang-workflow.inc'))->toContain('with `Proposed questions`');
});
