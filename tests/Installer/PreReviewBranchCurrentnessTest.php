<?php

declare(strict_types = 1);

test('every review checks the pull request against the current default branch before a round', function (): void {
    $contract = packageSource('skills/code-review/references/pre-review-branch-currentness.md');
    $reviewOnly = packageSource('commands/_shared/orchestration/review-only-mode.inc');
    $reviewLoop = packageSource('commands/_shared/orchestration/process-code-review.inc');

    expect($contract)
        ->toContain('The canonical GitHub loader supplies the PR author, head and base.')
        ->toContain('require both `baseRefName` and `baseRefOid` to equal that branch and its fetched tip')
        ->toContain('The authenticated operator comes only from `gh api user --jq .login`.')
        ->toContain('`git merge-base --is-ancestor <baseRefOid> <headRefOid>`')
        ->toContain('A review never starts on a stale or conflicting pull request.')
        ->toContain('A direct read-only route never rebases, pushes, comments, assigns, or changes a tracker status.');
    expect($reviewOnly)
        ->toContain('Pre-review branch currentness')
        ->toContain('preflight proof is missing, stale, or reports a non-current branch');
    expect($reviewLoop)
        ->toContain('Pre-review branch currentness')
        ->toContain('apply `@skills/code-review/references/pre-review-branch-currentness.md` to the fresh PR');
    expect($contract)->toContain('A resolved conflict always starts a fresh code-review round.');
});

test('a foreign conflicting pull request returns ownership only with verified tracker identities and status', function (): void {
    $contract = packageSource('skills/code-review/references/pre-review-branch-currentness.md');
    $jiraRule = packageSource('rules/jira/general.md');
    $helper = packageSource('skills/code-review-jira/scripts/transition-to-waiting-for-author.sh');

    expect($contract)
        ->toContain('`@<verified-login> Your pull request conflicts with the current default branch `<default-branch>`.')
        ->toContain('`upsert-comment.sh <PR-URL> <body-file> rebase-required`')
        ->toContain('`assign-to-pr-author.sh <KEY> --pr <PR-URL> --pr-author <author> --use-confirmed-match`')
        ->toContain('No confirmed match, no exact available status, or a failed read-back blocks the return route and performs no guessed tracker write.')
        ->toContain(
            'Assign that verified login and set an existing configured waiting-for-feedback label only when the repository exposes it; read both back through the canonical loader.',
        )
        ->toContain('The transition target comes only from the tracker’s current available transitions.');
    expect($jiraRule)
        ->toContain('transition-to-waiting-for-author.sh')
        ->toContain('with four exceptions');
    expect($helper)
        ->toContain('Usage: transition-to-waiting-for-author.sh <KEY|URL> <STATUS>')
        ->toContain('The target is supplied only after the caller read the issue\'s current available transitions.')
        ->toContain('action=transitioned')
        ->toContain('audit-trail.sh');
});
