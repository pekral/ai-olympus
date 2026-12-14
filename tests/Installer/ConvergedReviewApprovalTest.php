<?php

declare(strict_types = 1);

/**
 * A pull request of a one-owner repository is opened under the owner's account, and GitHub does not
 * let an author approve their own pull request. The owner decided on 2026-11-12 that a converged
 * code review with no findings counts as the approval (issue #420). The tests below pin the rule in
 * its one owner, the block that a human reviewer keeps, and the boundary against a branch protection.
 */
test('the merging rule states once that a converged review counts as the approval', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $rule = (string) file_get_contents($packageDir . '/rules/git/pull-requests.md');

    expect($rule)->toContain(
        '**The approval check is met by a GitHub approval, by the converged code review itself, or on the low-risk path by its confirmed evidence.**',
    )
        ->and($rule)->toContain('**Source 1 — a GitHub approval:** `reviewDecision == "APPROVED"`.')
        ->and($rule)->toContain('**Source 2 — the converged code-review report:**')
        ->and($rule)->toContain('reports `Critical 0` and no open Moderate')
        ->and($rule)->toContain('A deferred Moderate does not withhold it.')
        ->and($rule)->not->toContain('A Minor finding and a deferred Moderate')
        ->and($rule)->toContain('an untrusted comment, a stale comment, and a PR body claim never meet it')
        ->and($rule)->toContain(
            '**The merge report names the source:** `GitHub approval`, `converged code review <URL of the comment>`, or `low-risk evidence`.',
        );
});

test('a changes-requested review decision still blocks and a branch protection is never lifted', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $rule = (string) file_get_contents($packageDir . '/rules/git/pull-requests.md');
    $skill = (string) file_get_contents($packageDir . '/skills/merge-github-pr/SKILL.md');

    expect($rule)->toContain(
        'It also blocks when the latest `APPROVED` or `CHANGES_REQUESTED` review of an author in `reviews[]` has `state == "CHANGES_REQUESTED"`',
    )
        ->and($rule)->toContain(
            'A `COMMENTED` review, and a review that carries an agent marker (`@rules/code-review/general.md` *Authorship trust*), '
                . 'never replaces that review.',
        )
        ->and($rule)->toContain('an `authorAssociation` of `OWNER`, `MEMBER`, or `COLLABORATOR`')
        ->and($skill)->toContain('a trusted author whose latest `APPROVED` or `CHANGES_REQUESTED` review in `reviews[]` is `CHANGES_REQUESTED`')
        ->and($skill)->toContain('A `COMMENTED` review, and a review that carries an agent marker, never replaces that review.')
        ->and($rule)->toContain('**`reviewDecision == "CHANGES_REQUESTED"` always blocks.**')
        ->and($rule)->toContain('The request of a human reviewer is never overridden by the agent\'s own review')
        ->and($rule)->toContain('**A GitHub branch protection is never lifted.**')
        ->and($rule)->toContain('the run stops and reports the refusal. It never uses `--admin`')
        ->and($rule)->toContain(
            'the other gates are unchanged: converged code review, pre-merge quality gate, CI, no conflicts, not a Draft, branch up to date.',
        )
        ->and($skill)->toContain('`CHANGES_REQUESTED` blocks, and a GitHub refusal stops the run — never `--admin`')
        ->and($skill)->toContain('A `CHANGES_REQUESTED` decision, or a trusted author whose latest `APPROVED` or `CHANGES_REQUESTED` review');
});

test('the skills reference the rule and no longer demand a GitHub approval on its own', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $skill = (string) file_get_contents($packageDir . '/skills/merge-github-pr/SKILL.md');
    $readiness = (string) file_get_contents($packageDir . '/commands/_shared/orchestration/verify-merge-readiness.inc');
    $fast = (string) file_get_contents($packageDir . '/skills/merge-github-pr-fast/SKILL.md');
    $exemptions = (string) file_get_contents($packageDir . '/skills/merge-github-pr/references/merge-exemptions.md');
    $orchestration = (string) file_get_contents($packageDir . '/rules/compound-engineering/orchestration.md');

    expect($skill)->toContain('**The approval check is met** — by `reviewDecision == "APPROVED"` or, on a same-repository PR')
        ->and($skill)->toContain('The `@rules/git/pull-requests.md` *Merging* rule owns the source and helper-agent checks')
        ->and($skill)->toContain(
            'a converged-review source counts only when the helper-agents check of `references/trusted-record-parser.md` does not withhold it.',
        )
        ->and($skill)->toContain('GitHub approval and qualified low-risk evidence remain separate approval sources.')
        ->and($skill)->not->toContain('never counts unless the helper-agents check of `references/trusted-record-parser.md` withholds it')
        ->and($skill)->toContain('Keep the review, security, approval, branch freshness, draft and conflict checks.')
        ->and($skill)->not->toContain('Required approvals are present')
        ->and($skill)->not->toContain('`reviewDecision != "APPROVED"`')
        ->and($skill)->toContain('List merged PRs, each with the source that met the approval check')
        ->and($readiness)->toContain('`reviewDecision` is not `CHANGES_REQUESTED`. A GitHub approval is not required')
        ->and($fast)->toContain('the approval check of `@rules/git/pull-requests.md` *Merging*')
        ->and($exemptions)->not->toContain('required approvals')
        ->and($orchestration)->not->toContain('required approvals present');
});

test('an exemption from the code-review gate is not an exemption from the approval check', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $rule = (string) file_get_contents($packageDir . '/rules/git/pull-requests.md');
    $skill = (string) file_get_contents($packageDir . '/skills/merge-github-pr/SKILL.md');
    $exemptions = (string) file_get_contents($packageDir . '/skills/merge-github-pr/references/merge-exemptions.md');

    expect($rule)->toContain('**An exemption from the code-review gate is not an exemption from the approval check.**')
        ->and($rule)->toContain('meets the check only through Source 2')
        ->and($rule)->toContain('verified with the test of the code-review gate above for the current head')
        ->and($rule)->toContain('A same-repository `FAST`-tier or dependency-only pull request without')
        ->and($rule)->toContain('A fork exempt pull request needs Source 1.')
        ->and($skill)->toContain('On a same-repository exempt PR without a GitHub approval')
        ->and($skill)->toContain('report the unmet check as "approval needs a converged code review"')
        ->and($skill)->toContain('report "approval needs a GitHub approval (fork PR)"')
        ->and(substr_count($exemptions, 'an exemption from the code-review gate is not an exemption from the approval check'))->toBe(2);
});

test('a converged review approves only a same-repository pull request', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $rule = (string) file_get_contents($packageDir . '/rules/git/pull-requests.md');
    $skill = (string) file_get_contents($packageDir . '/skills/merge-github-pr/SKILL.md');
    $readiness = (string) file_get_contents($packageDir . '/commands/_shared/orchestration/verify-merge-readiness.inc');

    expect($rule)->toContain(
        'A head branch in the repository needs push access, which a fork pull request does not have, so the rule never covers a pull request from a fork.',
    )
        ->and($rule)->not->toContain('The rationale is that self-approval')
        ->and($rule)->toContain('counts as the approval of a same-repository pull request when it has no blocking finding')
        ->and($rule)->toContain('A missing or `null` `isCrossRepository` counts as a cross-repository pull request (fail closed).')
        ->and($skill)->toContain('A missing or `null` `isCrossRepository` counts as a fork PR (fail closed)')
        ->and($skill)->toContain('Read `isDraft`, `isCrossRepository`, `mergeable`, `mergeStateStatus`, `reviewDecision`, `reviews[]`')
        ->and($rule)->toContain('Source 2 applies only to a same-repository pull request (`isCrossRepository == false`).')
        ->and($rule)->toContain('A cross-repository (fork) pull request needs Source 1.')
        ->and($skill)->toContain('on a same-repository PR (`isCrossRepository == false`)')
        ->and($skill)->toContain('A fork PR needs `reviewDecision == "APPROVED"`.')
        ->and($readiness)->toContain('A fork PR needs a GitHub approval');
});
