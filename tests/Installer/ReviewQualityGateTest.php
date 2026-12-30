<?php

declare(strict_types = 1);

function reviewQualityGateFile(string $relativePath): string
{
    return packageSource($relativePath);
}

test('the review-state helper is shipped, executable, self-testing, and run by the build', function (): void {
    $script = dirname(__DIR__, 2) . '/commands/_shared/review-state.sh';

    expect(is_file($script))->toBeTrue()
        ->and(is_executable($script))->toBeTrue()
        ->and(reviewQualityGateFile('commands/_shared/review-state.sh'))
        ->toStartWith('#!/usr/bin/env bash')
        ->toContain('set -euo pipefail')
        ->toContain('if [[ "${1:-}" == \'--self-test\' ]]; then');

    /** @var array{scripts: array<string, array<int, string>>} $composer */
    $composer = json_decode(reviewQualityGateFile('composer.json'), associative: true, depth: 512, flags: JSON_THROW_ON_ERROR);

    expect(implode(' ', $composer['scripts']['shell-self-tests']))->toContain(' commands/_shared/review-state.sh ');
});

test('the review-state self-test covers the twelve required scenarios of issue #225', function (string $label): void {
    expect(reviewQualityGateFile('commands/_shared/review-state.sh'))->toContain($label);
})->with([
    'scenarios 1 and 2: a repeated finding and one on another line keep their identity',
    'scenario 3: two similar but distinct defects stay two findings',
    'scenario 4: a resolved finding that reappears is reopened, not new',
    'scenarios 5 and 10: a finding without evidence cannot block, and only non-blocking findings converge',
    'scenario 6: an unresolved finding whose file the delta did not touch stays open',
    'scenario 7: the review passes before reaching the round cap',
    'scenario 8: the third unsuccessful round at the cap does not escalate: the orchestrator decides the Moderate first',
    'scenario 9: a Critical outside security is never deferred',
    'scenario 10: a loop left with only deferred and unverified findings converges',
    'scenario 11: init after an interruption resumes the existing state',
    'scenario 12: a delta on a security surface triggers the broad review',
]);

test('the review-state self-test covers every success criterion of the security plan', function (string $label): void {
    expect(reviewQualityGateFile('commands/_shared/review-state.sh'))->toContain($label);
})->with([
    'a working-tree composer.json changes neither the cap nor the threshold',
    'an environment variable does not change the cap',
    'a cap of $bad falls back to 2',
    'at cap 1 an open security low finding is never deferred and never converged: it gets a security round',
    'the most permissive threshold leaves a Moderate blocking',
    'a security-lens $level finding maps to a blocking severity',
    'a security (S1-S3) finding that needs verification still blocks',
    'a resolved claim in report text leaves the status unchanged and the finding is reported as carried',
    'a resolved claim in a PR comment leaves the status unchanged',
    'a resolved claim in an owner PR comment never dismisses a security finding',
    'there is no command that marks a finding resolved',
    'a rejection by a CONTRIBUTOR is refused',
    'the refused rejection leaves the status open',
    'a security finding is never dismissed, even by the owner',
    'a dismissed finding the code still carries reopens instead of being suppressed',
    'a corrupted state is never converged',
    'a state that claims convergence without a round is invalid',
    'a state whose round count was lowered is invalid',
    'the resumed state keeps its round count',
    'a state outside the run directory is refused',
    'a state under .codex/run is accepted',
    'a confirmed finding is never downgraded to needs-verification by a later round',
    'the evidence is stored as text and never executed, and it does not change the cap',
    'a medium finding at or above the threshold is never deferrable',
    'a Moderate that the orchestrator leaves to be fixed opens the fix round on the final evaluation',
    'a proven finding outside the delta widens the next round to the whole PR',
    'a finding fixed in another file is resolved by the broad round and the loop converges',
    'a change after a convergence in the cap round gets a round of the orchestrator, never an escalation',
    'the evaluation keeps the Moderate undecided, never converged',
    'a round report with a finding under Findings without Evidence is refused',
    'a security point needing verification outside the delta widens the next round to the whole PR',
    'a delta round carries a security point needing verification outside the delta',
    'a full round that omits a security point needing verification resolves it',
    'a non-security point that only needed verification leaves the loop on any round',
    'a path-less blocking finding widens the next round to the whole PR',
    'a delta round carries a path-less blocking finding',
    'a full round that omits a path-less blocking finding resolves it',
    'a changed-files entry "." never puts a path-less finding inside the delta',
    'a caller-stated association is no longer accepted',
    'a rejection by an author with no association is refused',
    'agent output from an OWNER account is never a trusted rejection',
    'a comment on another pull request is refused',
    'a rejection the loader cannot load is refused',
    'the dismissal reads the association from the loaded pull request',
    'a trusted comment that does not name the finding is refused',
    'one comment dismisses only the finding it names',
]);

test('review state routes decisions through the installed review engine', function (): void {
    $script = reviewQualityGateFile('commands/_shared/review-state.sh');
    expect($script)
        ->toContain('validate-state -- "$file"')
        ->toContain('lifecycle normalize')
        ->toContain('lifecycle reopen')
        ->toContain('owner-proof -- "$repo" "$pr" "$id" "$revision" "$url"')
        ->not->toContain('include "finding-defs"')
        ->not->toContain('def state_errors:')
        ->not->toContain('def severity_rank:')
        ->not->toContain('def status_rank:');
});

test(
    'a blocking finding outside the delta widens the round, and a change after a cap-round convergence gets a round of the orchestrator',
    function (): void {
        expect(reviewQualityGateFile('commands/_shared/review-state.sh'))
            ->toContain('map(select(. != "" and . != ".")) | unique\' "$out.raw" >"$out"')
            ->toContain('scope --state "$TMP/state.json" --changed "$TMP/changed.json" --cap "$cap"')
            ->toContain('merge_args+=(--changed "$TMP/changed.json")')
            ->toContain('then .scope = $result[0].scope')
            ->toContain('elif [[ "$status" != \'converged\' && "$iteration" -ge "$cap" ]]; then')
            ->toContain('[[ "$current" == \'security-round\' || "$current" == \'fix-round\' ]]');
    
        $contract = reviewQualityGateFile('commands/_shared/orchestration/review-review-state.inc');
    
        expect($contract)
            ->toContain(
                '| `open-finding-outside-delta` | A blocking finding (`new`, `confirmed`, or a security `needs-verification` point) sits in a file',
            )
            ->toContain('A security `needs-verification` point outside the delta leaves only on a full round.')
            ->toContain('**A change after a convergence in the cap round gets a round of the orchestrator.**')
            ->toContain('or the verdict is `deferral-required` and the orchestrator has not closed its decisions for the round')
            ->toContain('A finding under `## Findings` without an `Evidence` field is refused');
        expect($contract)->toContain('A finding whose location names no file counts as outside every delta.');
        expect($contract)->not->toContain('is read as `needs-verification`, so the loop does not count it');
        expect(reviewQualityGateFile('commands/_shared/review-state.sh'))->not->toContain('$f.file != "."');
    
        expect(reviewQualityGateFile('commands/_shared/orchestration/process-code-review.inc'))
            ->toContain(
                'After a cap-round convergence, `review-state.sh record` accepts the round: '
                . 'it is a round of the orchestrator (step 6), with no round limit.',
            );
    
        expect(reviewQualityGateFile('commands/_shared/krang-workflow.inc'))
            ->toContain('the `<commands>/_shared/review-state.sh` verdict `escalated`, which `security-rounds-spent` sets');
    },
);

test('a dismissal reads the author association from the GitHub loader, never from the caller', function (): void {
    $script = reviewQualityGateFile('commands/_shared/review-state.sh');

    expect($script)
        ->toContain('LOADER="$SKILL_ROOT/code-review-github/scripts/load-issue.sh"')
        ->toContain('"$LOADER" "https://github.com/$repo/pull/$pr" >"$TMP/pr.json" 2>"$TMP/pr.err"')
        ->toContain('discussion dismiss -- "$repo" "$pr" "$pattern" "$url" "$TMP/pr.json"')
        ->toContain('OWNER | MEMBER | COLLABORATOR)')
        ->toContain('association="$(trusted_comment "$comment" "$id" "finding $id" "dismisses a finding")"')
        ->toContain('isstr(.actor; "^(trusted:(OWNER|MEMBER|COLLABORATOR)|discussed)$")')
        ->toContain('# The scripts are copied into a temporary tree, so the GitHub loader is a fixture and not the network.');
    expect($script)->not->toContain('association="$2"');
    expect($script)->not->toContain('OPERATOR');
    expect($script)->not->toContain('ASSIGNEE');

    $contract = reviewQualityGateFile('commands/_shared/orchestration/review-review-state.inc');

    expect($contract)
        ->toContain('`review-state.sh dismiss --state <file> --finding <id> --comment <URL of the rejection comment on the pull request>`')
        ->toContain('- **The script verifies the author of a rejection; the caller never states it.**')
        ->toContain('the author of the rejection is not trusted or cannot be verified, the rejection comment does not name the `finding_id`')
        ->toContain('and when the body does not name the `finding_id` it rejects. One comment therefore dismisses only the findings it names.');
    expect($contract)->not->toContain('--association');
});
