<?php

declare(strict_types = 1);

function quietRunCheckSource(string $relativePath): string
{
    return packageSource($relativePath);
}

test('the loop reference owns the contract: what to run, how to read each exit code, and how to mark the report', function (): void {
    $scope = quietRunCheckSource('commands/_shared/orchestration/review-review-loop-scope.inc');

    expect(substr_count($scope, '#### Prove that a quiet run published nothing'))->toBe(1)
        ->and(
            substr_count(
                $scope,
                'run `~/.local/bin/ai-team quiet-run <skills> record --pr <PR-URL> --state .claude/run/quiet-run/<source-slug>.json` '
                . '(`.codex/run/` under Codex)',
            ),
        )->toBe(
            1,
        )
        ->and(substr_count($scope, 'run `~/.local/bin/ai-team quiet-run <skills> verify --state <the same file>`'))->toBe(1)
        ->and(substr_count($scope, '`Quiet run: verified — nothing published, head <sha> unchanged`'))->toBe(1)
        ->and(substr_count($scope, '`The review covers <before>, the head is now <now>.`'))->toBe(1)
        ->and(substr_count($scope, 'gets ` [not published — quiet run]` appended. The wording is never rewritten'))->toBe(1)
        ->and(substr_count($scope, '   - `1` — a comment was added during the run, by any author.'))->toBe(1)
        ->and(substr_count($scope, 'call it this run\'s publish only when the marker and the account are the run\'s own'))->toBe(1)
        ->and(substr_count($scope, 'A comment body that a later step publishes is stored without them'))->toBe(1)
        ->and($scope)->not->toContain('— the run published.')
        ->and(substr_count($scope, '   - `2` or `4` — the check did not run to its end. Mark nothing as verified'))->toBe(1)
        ->and(substr_count($scope, '4. **On exit `0` or `3`, mark every header line of the report that claims a publish.**'))->toBe(1);
});

test('every quiet review path calls the check and reports its result', function (): void {
    $process = quietRunCheckSource('commands/_shared/orchestration/process-code-review.inc');
    $leonardo = quietRunCheckSource('agents/leonardo.md');
    $contract = quietRunCheckSource('skills/code-review-github/references/cr-wrapper-contract.md');

    // The quiet loop iterations of process-code-review.
    expect(substr_count($process, 'Each quiet iteration is bracketed by `~/.local/bin/ai-team quiet-run <skills> record` and `verify`'))->toBe(1)
        ->and(substr_count($process, 'Bracket the call with `~/.local/bin/ai-team quiet-run <skills> record` and `verify`'))->toBe(1)
        ->and(substr_count($process, '*Prove that a quiet run published nothing*) and report its result with the round.'))->toBe(1);

    // The quiet leonardo round.
    expect(substr_count($leonardo, 'Before the wrapper starts run `~/.local/bin/ai-team quiet-run <skills> record`, and after it returns run `verify`'))->toBe(
        1,
    )
        ->and(substr_count($leonardo, 'the result of `ai-team quiet-run <skills> verify` as its own field beside the body'))->toBe(1)
        ->and(substr_count($leonardo, 'stored without any quiet-run mark (never `Quiet run: verified …`, never ` [not published — quiet run]`)'))->toBe(1)
        ->and(substr_count($leonardo, 'as a comment added during the run by any author and not yet attributed to this run'))->toBe(1)
        ->and(substr_count($leonardo, 'run `~/.local/bin/ai-team quiet-run <skills>` (`record` and `verify`) only as'))->toBe(1)
        ->and(substr_count($leonardo, 'writes only the state file under `.claude/run/quiet-run/`, and never writes to a tracker'))->toBe(1)
        ->and(substr_count($leonardo, 'the quiet-run state `~/.local/bin/ai-team quiet-run <skills>` writes under `.claude/run/quiet-run/`'))->toBe(1);

    // The wrapper that renders the header lines the mark applies to.
    expect(substr_count($contract, 'appends ` [not published — quiet run]` to each header line of the returned report that claims a publish'))->toBe(1);
});

test('record writes its state only where review-state.sh writes its own, through one shared guard', function (): void {
    $reviewState = quietRunCheckSource('commands/_shared/review-state.sh');

    expect(substr_count($reviewState, 'problem="$("$HOME/.local/bin/ai-agent-policy" state-path -- "$1")" || fail 3 "$problem"'))->toBe(1)
        ->and($reviewState)->toContain('"$HOME/.local/bin/ai-agent-policy" state-display --')
        ->and($reviewState)->not->toContain('git -C "$top" ls-files --error-unmatch')
        ->and($reviewState)->not->toContain('safe_display');
});

test('the check needs nothing platform-specific on Codex', function (): void {

    // The Codex adapters load the canonical Markdown and map two things: the run directory and a bare
    // `skills/<path>` script. The native command receives the installed skills directory explicitly.
    foreach (['leonardo', 'donatello'] as $role) {
        $adapter = quietRunCheckSource('codex/agents/' . $role . '.toml');

        expect(substr_count($adapter, '`.claude/run/` means `.codex/run/`.'))->toBe(1)
            ->and(substr_count($adapter, 'A bare `skills/<path>` reference to a shipped script'))->toBe(1);
    }
});
