<?php

declare(strict_types = 1);

function lateSecurityFindingFile(string $path): string
{
    return packageSource($path);
}

test('review-state ships a late command that counts a late security finding for the recorded round (issue #620)', function (): void {
    $script = lateSecurityFindingFile('commands/_shared/review-state.sh');

    expect($script)
        ->toContain('review-state.sh late     --state <file> --input <report|->')
        ->toContain('late) cmd_late "$@" ;;')
        ->toContain('cmd_late() {')
        ->toContain('JQ_LATE=')
        ->toContain('def merge_reported($prev; $marks; $fresh):');
});

test('the review-state self-test proves each rule of a late security finding (issue #620)', function (string $label): void {
    expect(lateSecurityFindingFile('commands/_shared/review-state.sh'))->toContain('\'' . $label . '\'');
})->with([
    'a late security finding counts for the cap round and opens a security round',
    'the late finding is counted as new in the round it was reported for',
    'a late report repeated does not count the finding twice',
    'the fix of a late finding converges the loop in the security round',
    'a late report for a round that is no longer the last is refused',
    'a late report that reads another revision than the recorded round is refused',
    'a finding the classifier does not tag as security:F_STRUCT',
    'a finding of the history-exposure lens:F_HIST',
    'a point that needs verification:F_SEC_NOEV',
    'the next round of a late finding the classifier did not tag never escalates',
    'a late finding open in the state makes the next round run every lens',
    'a late report without a finding is refused',
    'a late finding below the cap continues the loop',
    'a late report for a state without a round is refused',
    'a late finding in the last security round escalates with security-rounds-spent, for the operator to decide',
    'a late report for an escalated loop is refused',
]);

test('late reporting preserves view attribution, blocks unknown evidence and accepts a proven security finding', function (): void {
    expect(lateSecurityFindingFile('commands/_shared/review-state.sh'))
        ->toContain('.splinter_provenance = "splinter"')
        ->toContain('the late view alone reopens an ungraded known point and blocks without asserting a met condition')
        ->toContain('a typed late security finding reopens the known point')
        ->toContain('reported late opens a security round and is stored as a security finding');
});

test('the review-state contract owns the late rule and leonardo points at it (issue #620)', function (): void {
    expect(lateSecurityFindingFile('commands/_shared/orchestration/review-review-state.inc'))
        ->toContain('**A security finding reported late counts for its round.**')
        ->toContain('`review-state.sh late --state <file> --input <report>`')
        ->toContain('The two security rounds stay as they are.')
        ->toContain('**Every finding of a late report is a security finding.**')
        ->toContain('so `krang` passes `review depth: full` to the round that fixes it');

    expect(lateSecurityFindingFile('commands/_shared/orchestration/review-review-state.inc'))
        ->not->toContain('a finding that is not security-relevant, and a `Reviewed revision`');

    expect(lateSecurityFindingFile('commands/_shared/krang-workflow.inc'))
        ->toContain('When the `splinter` handoff of the previous round reported `Clean: no`, pass `review depth: full` whatever `scope` printed');

    expect(lateSecurityFindingFile('agents/leonardo.md'))
        ->toContain(
            'Use `review-state.sh late` (`commands/_shared/orchestration/review-review-state.inc` '
            . '*From the cap round on, the orchestrator decides*) only for a `splinter` report that arrived after its round closed',
        );
});
