<?php

declare(strict_types = 1);

function judgeRoundsFile(string $relativePath): string
{
    return packageSource($relativePath);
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
        ->toContain('| `fix-round` |');
    expect($contract)->not->toContain('cap-reached-hard-blockers');
    expect($contract)->not->toContain('cap-spent-after-convergence');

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
            '| **Critical outside security** (including every not-fulfilled reviewer instruction, which the fulfillment gate already raises as Critical) '
            . '| **Fixed in this pull request**, in as many rounds as that takes. A finding that is still open after two fix rounds that targeted it '
            . 'goes to the operator (`fix-rounds-spent`) and keeps blocking. Never filed as a follow-up, never judged outside the assignment.',
        )
        ->toContain('Never deferred, never filed as a follow-up, never judged outside the assignment.')
        ->toContain('A Splinter `unknown` assessment is blocking')
        ->toContain('Still open after them → **hard stop**')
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

test('an outside-assignment decision has a published form that the extractor and both templates accept (issue #754)', function (): void {
    foreach (['skills/code-review-github/templates/pr-comment-output.md', 'skills/code-review/templates/review-output.md'] as $template) {
        expect(judgeRoundsFile($template))
            ->toContain('Or `outside the assignment — <reason>` when the orchestrator judged the finding outside the assignment and filed nothing.')
            ->toContain('a sub-issue URL or an outside-assignment decision with its reason');
    }

    expect(judgeRoundsFile('skills/_shared/extract-findings.sh'))
        ->toContain('ai-review-engine" extract-findings')
        ->toContain('a Deferred field with an outside-assignment decision and its reason is accepted without a URL')
        ->toContain('an outside-assignment entry without a reason defers nothing');

    expect(judgeRoundsFile('commands/_shared/orchestration/review-round-three-deferral.inc'))
        ->toContain('`outside the assignment — <reason>` for a finding the judge judged outside the assignment');
});

test('a finding that two fix rounds did not close asks the operator, and an older state still loads (issue #754)', function (): void {
    expect(judgeRoundsFile('commands/_shared/review-state.sh'))
        ->toContain('review_engine_settle')
        ->toContain('.escalation_reason == "fix-rounds-spent" and .counts.remaining_blocking == 1')
        ->toContain('def retired_escalation_reasons:')
        ->toContain('a finding open after two fix rounds that targeted it asks the operator and keeps blocking')
        ->toContain('a retired escalation reason is history only: the loop is open again')
        ->toContain('the old deferral reads as a follow-up and the Moderate stays deferred');
    expect(judgeRoundsFile('commands/_shared/review-state.sh'))->not->toContain('def fix_rounds_limit:');

    expect(judgeRoundsFile('commands/_shared/orchestration/review-review-state.inc'))
        ->toContain('a finding is still open after two fix rounds that targeted it (`fix-rounds-spent`)');

    expect(judgeRoundsFile('commands/_shared/orchestration/process-code-review.inc'))
        ->toContain('or when a finding is still open after two fix rounds that targeted it (`review-state.sh` reason `fix-rounds-spent`)');

    expect(judgeRoundsFile('commands/_shared/krang-workflow.inc'))
        ->toContain('From the cap round on (`iteration >= maxIterations`), in every round whose verdict is `deferral-required`, dispatch `leonardo`');
});
