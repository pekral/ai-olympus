<?php

declare(strict_types = 1);

function judgeRoundsFile(string $relativePath): string
{
    return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $relativePath);
}

test('the round cap defaults to two rounds, and three only when no CI runs on the pull request (issue #754)', function (): void {
    expect(judgeRoundsFile('commands/_shared/review-state.sh'))
        ->toContain('DEFAULT_CAP=2')
        ->toContain('NO_CI_CAP=3')
        ->toContain('review-state.sh init     --state <file> --repo <owner/name> --pr <number> [--no-ci]')
        ->toContain('a cap that the manifest sets always wins over the --no-ci default')
        ->toContain('a state marked --no-ci takes the cap of three rounds');

    expect(judgeRoundsFile('commands/_shared/orchestration/review-review-state.inc'))
        ->toContain('**The two-round default holds only while CI runs on the pull request.**')
        ->toContain('a review is never carried forward on a CI that did not run')
        ->toContain('A cap that the manifest sets always wins.');
});

test('from the cap round on the orchestrator decides every finding in every round the same way (issue #754)', function (): void {
    $contract = judgeRoundsFile('commands/_shared/orchestration/review-review-state.inc');

    expect($contract)
        ->toContain('### From the cap round on, the orchestrator decides')
        ->toContain('The orchestrator takes the same decisions in the third round, the fourth round, and every later round')
        ->toContain('The operator is asked only when no path meets the task.')
        ->toContain('the question says what it tried and why each failed.')
        ->toContain('| `fix-round` |')
        ->not->toContain('cap-reached-hard-blockers')
        ->not->toContain('cap-spent-after-convergence');

    expect(judgeRoundsFile('commands/_shared/orchestration/process-code-review.inc'))
        ->toContain('**The cap round — the deferral boundary, decided by the orchestrator.**')
        ->toContain('in the cap round and in every later round the same way')
        ->toContain('**A disagreement is settled by the stricter verdict.**')
        ->toContain('Name each decision in the report of every round after the second: the finding, what the orchestrator decided, and why.');
});

test('the judge never lowers a check and files no weakness on a public repository (issue #754)', function (): void {
    $table = judgeRoundsFile('commands/_shared/orchestration/review-round-three-deferral.inc');

    expect($table)
        ->toContain(
            '| **Critical outside security** (including every not-fulfilled reviewer instruction, which the fulfillment gate already raises as Critical) | **Fixed in this pull request**, in as many rounds as that takes. Never filed as a follow-up, never judged outside the assignment.',
        )
        ->toContain('Never deferred, never filed as a follow-up, never judged outside the assignment. Still open after them')
        ->toContain('**On a public repository a follow-up issue never describes an unfixed weakness.**')
        ->toContain('Whether a non-security Moderate may be deferred is decided by the bar that already exists')
        ->toContain('**The operator is asked only when the judge finds no way to meet the task.**');
});

test('the decision command takes a reason and refuses what the judge may never decide (issue #754)', function (): void {
    expect(judgeRoundsFile('commands/_shared/review-state.sh'))
        ->toContain('defer    --state <file> --finding <id> (--url <https-url> | --outside-assignment) --reason <text>')
        ->toContain('a decision without a reason is a usage error')
        ->toContain('a Critical outside security is never judged outside the assignment')
        ->toContain('a security finding is never judged outside the assignment either')
        ->toContain('the final evaluation opens the fix round and escalates nothing');
});
