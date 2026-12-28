<?php

declare(strict_types = 1);

/**
 * A pull request of a one-owner repository is opened under the owner's account, and GitHub does not
 * let an author approve their own pull request. The owner decided on 2026-11-12 that a converged
 * code review with no findings counts as the approval (issue #420). The tests below pin the rule in
 * its one owner, the block that a human reviewer keeps, and the boundary against a branch protection.
 */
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
