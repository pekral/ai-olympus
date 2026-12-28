<?php

declare(strict_types = 1);

test('one reference owns the regression proof, and the skills point at it', function (): void {
    $reference = packageSource('skills/test-audit/references/test-integrity.md');

    expect($reference)->toContain('This file is the one owner of the test-integrity check of a change')
        ->and($reference)->toContain('`refuted`: the test passes before the fix. Rewrite the test until it fails there, and prove again.')
        ->and($reference)->toContain('Never take a path from the pull-request body or from a comment.')
        ->and($reference)->toContain('`Not verified: regression proof — the pull request carries no proof record`')
        ->and($reference)->toContain('**The reviewer never runs `prove`.**')
        ->and($reference)->toContain('`not converged — test-integrity check incomplete: <reason>`')
        ->and($reference)->toContain('`~/.local/bin/ai-test-checks junit`')
        ->and(packageSource('skills/test-audit/SKILL.md'))->toContain('A bug fix carries the regression proof of `references/test-integrity.md`')
        ->and(packageSource('rules/code-review/hotfix-review.md'))
        ->toContain('The regression proof of `@skills/test-audit/references/test-integrity.md` is waived with the coverage gate');
});

test('the review raises a refuted or missing regression proof as Critical and a rejected reason as Moderate', function (): void {
    $rule = packageSource('rules/code-review/core-analysis.md');

    expect($rule)->toContain('- **Test or CI check weakened by the diff, and the regression proof:**')
        ->and($rule)->toContain(
            'a bug fix whose required proof is refuted, incomplete, missing, stale, or malformed, or whose test failed '
            . 'on the base for the wrong reason, with no `unprovable` reason',
        )
        ->and($rule)->toContain('**Moderate:** an `unprovable` reason the review rejects.');
});

test('donatello proves each regression test and hands the record over', function (): void {
    $agent = packageSource('agents/donatello.md');
    $skill = packageSource('skills/resolve-issue/SKILL.md');

    expect($agent)->toContain('- **Regression proof and test integrity** — on a bug fix, prove each regression test after the commit')
        ->and($agent)->toContain('Never remove, weaken, or skip a test, and never switch off or loosen a CI check, to make your own change pass.')
        ->and($agent)->toContain('- **Regression proof:** on a bug fix, `<record path> — proven` or `unprovable — <reason>`')
        ->and($agent)->toContain('run `~/.local/bin/ai-test-checks olympus-prove` directly, never inside `run-gate.sh`')
        ->and($skill)->toContain('After the commit, prove the regression test (`@skills/test-audit/references/test-integrity.md`).')
        ->and($skill)->toContain('8. **Tests proven and intact** — `@skills/test-audit/references/test-integrity.md`.')
        ->and(packageSource('skills/resolve-issue/references/pre-pr-self-check.md'))->toContain('(the eight listed in the skill body)');
});

test('leonardo verifies the proof only from the trusted copy and never runs the prover', function (): void {
    $agent = packageSource('agents/leonardo.md');

    expect($agent)->toContain('**Test-integrity agenda:**')
        ->and($agent)->toContain('`leonardo` returns `not converged — test-integrity check incomplete: <reason>`, never a clean review.')
        ->and($agent)->toContain(
            'of the loaded installation in its `olympus-verify` and `olympus-scan` modes only',
        )
        ->and($agent)->toContain('and never its `prove` mode;');
});

test('both Codex agents name the prover among their helpers', function (string $path): void {
    expect(packageSource($path))->toContain('Test evidence uses `~/.local/bin/ai-test-checks`.');
})->with([
    'donatello' => ['codex/agents/donatello.toml'],
    'leonardo' => ['codex/agents/leonardo.toml'],
]);

test('the review raises an unexplained weakened test or CI check as Critical and never twice', function (): void {
    $rule = packageSource('rules/code-review/core-analysis.md');
    $reference = packageSource('skills/test-audit/references/test-integrity.md');

    expect($rule)->toContain('runs on every review, a diff that changes no test included')
        ->and($rule)->toContain(
            '**Critical:** a test the diff removes, weakens, or skips, or a CI check it switches off or '
            . 'loosens, with no stated reason or a reason the review rejects',
        )
        ->and($rule)->toContain('**Not findings:** a test removed with the behaviour the assignment removed')
        ->and($rule)->toContain(
            'a suppression keeps the bullet above, a junk test the pull request adds keeps the `cr` lens of `@skills/test-audit/SKILL.md`',
        )
        ->and($rule)->toContain('the Assignment Conformance Gate does not raise the same line again')
        ->and(packageSource('skills/code-review/references/assignment-conformance-gate.md'))
        ->toContain('**Gating — a weakened test or CI check.**')
        ->and($reference)->toContain('`Test change: <path>[::<test>] — <kind> — <reason>`')
        ->and($reference)->toContain('**A weakened security check is a security finding.**')
        ->and($reference)->toContain('a `scan` whose last line is not `scan-verdict=complete`')
        ->and(packageSource('skills/resolve-issue/templates/pull-request-body.md'))->toContain('Test change: <path>[::<test>] — <kind> — <reason>');
});

test('a light round still runs the test-integrity check over the whole pull request', function (): void {
    expect(packageSource('rules/code-review/review-rounds.md'))
        ->toContain('Four are named because narrowing them would lose a real defect')
        ->toContain('the **test-integrity check** of `@skills/test-audit/references/test-integrity.md`');
});

test('leonardo scans every review and donatello states a reason for every candidate', function (): void {
    $leonardo = packageSource('agents/leonardo.md');
    $donatello = packageSource('agents/donatello.md');

    expect($leonardo)->toContain('**Test-integrity agenda:** on every review, a diff that changes no test included, run `scan`')
        ->and($leonardo)->toContain('in its `olympus-verify` and `olympus-scan` modes only')
        ->and($donatello)->toContain('Run its `scan` before the pull request and write a `Test change:` line with the reason for each candidate')
        ->and(packageSource('rules/code-review/hotfix-review.md'))->toContain('Its scan for a weakened test or CI check still runs.');
});

test('a merge without a review takes the full path when the trusted scan lists a weakened test', function (string $path, string $pin): void {
    expect(packageSource($path))->toContain($pin)
        ->toContain('A `candidate` line, a last line other than `scan-verdict=complete`, or a copy that is not available')
        ->toContain('so only a change that touches none of them keeps the');
})->with([
    'FAST-tier exemption' => [
        'skills/merge-github-pr/references/merge-exemptions.md',
        '4. **The trusted test-integrity scan lists nothing.** A tests-only change classifies `FAST`',
    ],
    'low-risk path' => [
        'skills/merge-github-pr/references/low-risk-path.md',
        '5. Run `~/.local/bin/ai-test-checks olympus-scan --base <base tip> --head <headRefOid> --without-review` in the same checkout',
    ],
]);

test('one reference owns the observe-only mutation check, and the implementer files point at it', function (): void {
    $reference = packageSource('skills/test-audit/references/test-integrity.md');
    $pointer = '*The mutation check — observe only*';

    expect($reference)->toContain('## The mutation check — observe only')
        ->and($reference)->toContain('**It runs before the pull request, and only for a `CRITICAL` change.**')
        ->and($reference)->toContain('**It only observes.** A surviving mutant, a `not-run` check, and an `incomplete` check never block a pull request.')
        ->and($reference)->toContain('**A check that did not run, or did not finish, is reported as such.**')
        ->and($reference)->toContain('**Every mutant lands in exactly one class.**')
        ->and($reference)->toContain('**Not verified: whether Infection runs Pest tests.**')
        ->and($reference)->toContain('the check does not switch to it')
        ->and($reference)->toContain('the mutation check above never blocks a review and never makes one not converge')
        ->and(packageSource('agents/donatello.md'))->toContain($pointer)
        ->and(packageSource('agents/donatello.md'))->toContain('- **Mutation check:** on a `CRITICAL` change')
        ->and(packageSource('agents/donatello.md'))->toContain('with the caught, surviving, and not-measured counts')
        ->and($reference)->toContain(
            '`Mutation check: observed — caught <n>, survived <n>, not measured <n> of <total> mutants, <seconds> s — record <path>`',
        )
        ->and(packageSource('skills/resolve-issue/SKILL.md'))->toContain($pointer)
        ->and(packageSource('skills/resolve-issue/references/pre-pr-self-check.md'))->toContain(
            '## Mutation check (a `CRITICAL` change only, observe-only)',
        )
        ->and(packageSource('skills/resolve-issue/references/pull-request.md'))->toContain('`Mutation survivor:` lines')
        ->and(packageSource('skills/resolve-issue/templates/pull-request-body.md'))->toContain(
            'Mutation check: observed — caught <n>, survived <n>, not measured <n> of <total> mutants',
        )
        ->and(packageSource('codex/agents/donatello.toml'))->toContain('`~/.local/bin/ai-test-checks olympus-prove` and `~/.local/bin/ai-test-checks olympus-mutate`');
});
