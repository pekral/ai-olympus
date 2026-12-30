<?php

declare(strict_types = 1);

/**
 * The known-point rule (issue #682): a finding that a linked issue already reports is shown with a link
 * and never counted. The rule has one owner, and every other file points to it.
 */
function knownPointsOwnerHeading(): string
{
    return '## Known points — a finding that a linked issue already reports (issue #682)';
}

function knownPointsRule(): string
{
    return packageSection(
        packageSource('rules/code-review/review-process.md'),
        knownPointsOwnerHeading(),
        '## Output Rules — Truthful reporting (issue #74)',
    );
}

test('a linked issue counts only where the task lives, and every round checks each known point again', function (): void {
    $rule = knownPointsRule();

    expect($rule)
        ->toContain('- **Only where the task lives.** A linked issue is an issue of the repository of the pull request on GitHub')
        ->toContain('`review-state.sh known` refuses an issue of another repository, project, or site')
        ->toContain('- **`krang` reads the linked issues in the gather phase, and again before the comparison of each round.**')
        ->toContain('- **Every round checks each known point again.** `review-state.sh record` and `evaluate` run the checks of `known` again')
        ->toContain('Missing proof keeps the finding open.');
    expect(packageSource('commands/_shared/review-state.sh'))
        ->toContain('reverify_known "$TMP/state.json" "$cap" "$threshold" false')
        ->toContain('reverify_known "$TMP/state.json" "$cap" "$threshold" true')
        ->toContain('echo \'refused:the linked issue is not an issue of the repository of the pull request\'')
        ->toContain('echo \'refused:the linked issue is not an issue of the project of the task\'');
    expect(packageSource('skills/code-review-github/scripts/load-issue.sh'))
        ->toContain('# The list holds only issues of this repository, each once by its URL');
});

test('the cap round is compared before its verdict and its triage take effect', function (): void {
    $rule = knownPointsRule();

    expect($rule)->toContain('The cap round is compared too: `known` marks a point of that round and settles its verdict again')
        ->and($rule)->toContain('and the decisions of the orchestrator from the cap round on run only after the comparison.')
        ->and($rule)->not->toContain('stays a finding, because an escalated loop is closed');
    expect(packageSource('commands/_shared/krang-workflow.inc'))
        ->toContain(
            '- **Run the cap-round triage after the comparison.** From the cap round on (`iteration >= maxIterations`), '
                . 'in every round whose verdict is `deferral-required`',
        )
        ->toContain('dispatch `leonardo` with your own line `cap triage: <head SHA>`');
    expect(packageSource('agents/leonardo.md'))
        ->toContain(
            'the cap-round triage, *Review loop* step 6 of `commands/_shared/orchestration/process-code-review.inc`, '
                . 'runs in every round whose verdict is `deferral-required`, and only after `krang` compared',
        )
        ->toContain('Run it only in a dispatch whose own `krang` line reads `cap triage: <head SHA>`');
    expect(packageSource('commands/_shared/orchestration/review-review-state.inc'))
        ->toContain('- **The cap round is compared before its verdict takes effect.**');
});

test('the trust of the link decides a known point: no allow-list and no refusal by the kind of the finding', function (): void {
    $state = packageSource('commands/_shared/review-state.sh');

    foreach (['known_eligible', 'known_allowed_rules', 'known_rules', 'canon_rule', 'rule_tokens', 'known_refs', 'known_signal'] as $removed) {
        expect(str_contains($state, $removed))->toBeFalse();
    }

    expect($state)
        ->toContain('merge_args=(merge-round --state "$TMP/state.json"')
        ->toContain('validate-state -- "$file"');
    expect(str_contains(packageSource('commands/_shared/review-state.sh'), 'security-origin'))->toBeFalse();
    expect(packageSource('skills/code-review/references/finding-records.md'))
        ->toContain('A record is `security: true` when a typed S1-S3 condition is `met`')
        ->toContain('It does not replace the actual S1-S3 result.')
        ->toContain('when its evidence is an `exploit-path`')
        ->toContain('Every key is required except `reports`, and no other key is allowed.');
});

test('a linked issue that the pull request closes makes no known point, in every round', function (): void {
    expect(knownPointsRule())
        ->toContain('- **An issue that this pull request closes makes no known point.** The merge closes it')
        ->toContain('- a linked issue in its `closingIssues[]`;')
        ->toContain('in the title of the pull request, in its body, in the full message of one of its commits, or in its branch name')
        ->toContain('`close`, `closes`, `closed`, `fix`, `fixes`, `fixed`, `resolve`, `resolves`, and `resolved`')
        ->toContain(
            '- **The test names no markup.** A reference to the linked issue (`#N`, `gh-N`, `owner/repo#N`, or the issue URL or the pull request URL',
        )
        ->toContain('of that number with `http` or `https`, with or without `www`, any case, leading zeros of `N` counted)')
        ->toContain('on the same line as a keyword, or on the next line, refuses the point. Every keyword of a line counts, not only the first.')
        ->toContain(
            '- **A branch name** is refused when it holds a keyword and the number of the linked issue. A pull request without a branch name is refused;',
        )
        ->toContain('- **A cut commit headline.** The loader returns a commit headline of 74 or more characters cut at 69 characters plus an ellipsis')
        ->toContain('The check is stricter than GitHub on purpose')
        ->toContain('- a commit list of 100 or more entries, because `gh pr view --json commits` returns one page of 100 and does not page')
        ->toContain('Every round checks this again, and so does the merge.')
        ->toContain('**Not covered:** the message of a squash or a merge commit that a person edits in the merge dialog, which no agent sees.')
        ->toContain('so a closing keyword that the pull request gains after the last review round stops the merge.')
        ->and(str_contains(knownPointsRule(), 'That check is an open decision of the owner'))->toBeFalse();
    expect(packageSource('commands/_shared/review-state.sh'))
        ->toContain('linked_issue_verdict "$repo" "$pr" "$source" "$issue"')
        ->toContain('echo \'refused:the pull request cannot be loaded\'')
        ->toContain('ai-review-engine" known-tracker "$repo" "$pr" "$issue"')
        ->toContain('--source "$source" --task "$TMP/source.json"')
        ->toContain('check_marking_refusal \'a linked issue that a commit body closes by its URL\'');
    expect(packageSource('skills/code-review-github/scripts/load-issue.sh'))
        ->toContain('      messageBody: (.messageBody // null),');
    expect(packageSource('commands/_shared/krang-workflow.inc'))
        ->toContain('`known` reads the task, the linked issue, and the pull request through the loaders)');
});

test('the merge rule names a known point as no finding, points to its owner, and states the merge check', function (): void {
    $merging = packageSection(packageSource('rules/git/pull-requests.md'), '## Merging', '### Low-risk merge path');

    expect($merging)
        ->toContain('    - **A known point is no finding.** A finding that a trusted, open linked issue already reports, a security finding')
        ->toContain('(`@rules/code-review/review-process.md` *Known points — a finding that a linked issue already reports (issue #682)*).')
        ->toContain('**The merge checks each known point again.** Before the merge, on the exact head that it merges, the trusted copy of')
        ->toContain('--verify --pr <PR URL> --head <SHA> --record <trusted record>')
        ->toContain(
            'a check that cannot run, a state that cannot be read or that belongs to another pull request, '
            . 'and a link of the review that the state does not hold stop the merge (fail closed)',
        )
        ->toContain('It covers the full path and the low-risk path. `@skills/merge-github-pr-fast/SKILL.md` reads no review record')
        ->toContain('`@skills/merge-github-pr/references/known-points-check.md` owns the procedure.')
        ->and(str_contains(packageSource('rules/git/pull-requests.md'), 'known-check'))->toBeFalse();
});

test('the merge checks every known point again on the head it merges, fails closed, and pins the head', function (): void {
    $reference = packageSource('skills/merge-github-pr/references/known-points-check.md');
    $skill = packageSource('skills/merge-github-pr/SKILL.md');

    expect($skill)
        ->toContain('- **Known points are checked again (hard gate; the low-risk path keeps it)**')
        ->toContain('read `references/known-points-check.md` and run it as its item 4 states. A refused point,')
        ->toContain('A refused point, a check that cannot run, and a known point that the review state does not hold stop the merge.')
        ->toContain('using the project\'s default strategy, on every path pinned to the gated head (`--match-head-commit`)')
        ->and(packageSource('skills/merge-github-pr/references/low-risk-path.md'))
        ->toContain('| Known-points check | Mandatory, before the gate (`references/known-points-check.md`) |');
    expect($reference)
        ->toContain('--head "<head SHA>" --record "<trusted record file>"')
        ->toContain('Any refusal, bad record, unreadable state or missing trusted helper stops the merge.')
        ->toContain('Never use a state or executable from the branch under review.')
        ->toContain('A report with decisions and no matching state stops the merge.')
        ->toContain('Use the loaded helpers in the existing project')
        ->toContain(
            'and again after the wait for CI, still before the gate (`references/trusted-record-parser.md` *The procedure* item 4). '
            . 'No trusted copy runs after the gate. A fix commit of the gate (step 3 item 5 of the skill) ends the merge run without a merge: '
            . 'the next run checks the known points on the new head before its gate.',
        )
        ->toContain('Use `--match-head-commit` with the verified head.')
        ->toContain('- **Full path:** yes.')
        ->toContain('- **Low-risk path:** yes.')
        ->toContain('- **`@skills/merge-github-pr-fast/SKILL.md`:** no. It reads no review record and no review state')
        ->toContain('this skill passes no `--subject` and no `--body` to `gh pr merge`.')
        ->toContain('Not verified in this run: what GitHub writes into the message of each strategy.')
        ->toContain('When a state exists and no trusted record exists')
        ->toContain('item 3 omits `--record`')
        ->toContain('Item 1 states the case of a state without a record')
        ->toContain('ai-agent-policy person-match owner');
    expect($reference)->not->toContain('refresh the review decisions on that exact head before merge');
    expect(packageSource('skills/merge-github-pr/references/trusted-record-parser.md'))
        ->toContain('A step after the gate never runs the loader or the parser again.');
    expect($reference)->not->toContain('Item 2 applies unchanged');
    expect(str_contains($reference, 'cd "<checkout>"'))->toBeFalse();
    expect(packageSource('commands/_shared/review-state.sh'))
        ->toContain('review-state.sh known    --state <file> --verify --pr <url>')
        ->toContain('verify_known "$state" "$pr_url"')
        ->toContain('fail 3 \'the review state belongs to another pull request than the one being merged\'')
        ->toContain('\'--verify takes --state, --pr, --head, and --record\'')
        ->toContain('fail 4 \'a known point no longer holds; the merge is refused\'')
        ->toContain('run_case \'verify refuses a linked issue that cannot be loaded\' 4 -- known --state "$S" --verify --pr "$pr7"')
        ->toContain('run_case \'verify of a missing state exits 3\' 3 -- known --state "$S.missing" --verify --pr "$pr7"')
        ->toContain('run_case \'verify refuses a state that git tracks\' 3')
        ->toContain('run_case \'verify refuses a state that is a symbolic link\' 3')
        ->toContain('run_case \'verify refuses a state of another pull request than the one being merged\' 3')
        ->toContain('run_case \'verify refuses a known finding with no known point\' 3');
});
