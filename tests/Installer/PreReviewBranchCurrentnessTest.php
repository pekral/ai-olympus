<?php

declare(strict_types = 1);

test('every review checks the pull request against the current default branch before a round', function (): void {
    $contract = packageSource('skills/code-review/references/pre-review-branch-currentness.md');
    $reviewOnly = packageSource('commands/_shared/orchestration/review-only-mode.inc');
    $reviewLoop = packageSource('commands/_shared/orchestration/process-code-review.inc');

    expect($contract)
        ->toContain('The canonical GitHub loader supplies the PR author, head and base.')
        ->toContain('Require a verified open PR. Its base is the repository\'s default branch, or another open branch of the same repository')
        ->toContain('The PR\'s recorded `baseRefOid` can lag behind the live ref and does not decide currentness.')
        ->toContain('Confirm that the fetched default tip matches the live GitHub tip')
        ->toContain('The authenticated operator comes only from `gh api user --jq .login`.')
        ->toContain('`git merge-base --is-ancestor <baseRefOid> <headRefOid>`')
        ->toContain('A review never starts on a stale or conflicting pull request.')
        ->toContain('The reviewer consumes the admitted revision and never performs the preflight writes.');
    expect($reviewOnly)
        ->toContain('Pre-review branch currentness')
        ->toContain('before any carry decision or review dispatch')
        ->toContain('preflight proof is missing, stale, or reports a non-current branch');
    expect($reviewLoop)
        ->toContain('Pre-review branch currentness')
        ->toContain('apply `@skills/code-review/references/pre-review-branch-currentness.md` to the fresh PR');
    expect($contract)->toContain('A resolved conflict always starts a fresh code-review round.');
});

test('a stale clean pull request can enter review only after an admitted default tip and a leased push', function (): void {
    $contract = packageSource('skills/code-review/references/pre-review-branch-currentness.md');
    $gate = packageSource('skills/resolve-issue/references/quality-gates.md');

    expect($contract)
        ->toContain('`git merge-tree --write-tree <default tip> <head>`')
        ->toContain(
            'Disable hooks, filters, external diff and merge drivers, filesystem monitoring and submodule updates '
            . 'before any Git operation can use PR contents.',
        )
        ->toContain('Stop when those controls cannot be verified.')
        ->toContain('**Stale and clean, regardless of author:**')
        ->toContain('Wait for pending required checks on that SHA.')
        ->toContain('A red required check blocks the rebase and the review.')
        ->toContain('`git fetch origin <branch>` immediately before rebasing')
        ->toContain('--force-with-lease="refs/heads/<branch>:<old head SHA>"')
        ->toContain('Report `push denied` when the harness denies it.')
        ->toContain('`HEAD` equals the live `headRefOid`')
        ->toContain('the old head, the new head, the base-branch tip and its CI result')
        ->toContain('Apply *Before running local tools* below for every local install or gate.')
        ->toContain('A missing, incomplete, or adverse result stops the affected PR before executing the command.');
    expect($gate)
        ->toContain('A clean pre-review rebase with green CI on the old head skips the entire pre-push gate')
        ->toContain('Verify this exception before selecting a pre-push path, including when required checks come from external CI.');
});

test('a foreign conflicting pull request returns ownership only with verified tracker identities and status', function (): void {
    $contract = packageSource('skills/code-review/references/pre-review-branch-currentness.md');
    $jiraRule = packageSource('rules/jira/general.md');
    $helper = packageSource('skills/code-review-jira/scripts/transition-to-waiting-for-author.sh');

    expect($contract)
        ->toContain('skills/code-review/templates/rebase-required.md')
        ->toContain('`upsert-comment.sh <PR-URL> <body-file> rebase-required`')
        ->toContain('`assign-to-pr-author.sh <KEY> --pr <PR-URL> --pr-author <author> --use-confirmed-match`')
        ->toContain('No confirmed match, no exact available status, or a failed read-back blocks the return route and performs no guessed tracker write.')
        ->toContain('Assign that verified login and set an existing configured waiting-for-feedback label')
        ->toContain('read both back through the canonical loader.')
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

test('a stacked pull request is reviewed against the tip of its own base branch and is never retargeted', function (): void {
    $contract = packageSource('skills/code-review/references/pre-review-branch-currentness.md');
    $template = packageSource('skills/code-review/templates/rebase-required.md');
    $reviewRule = packageSource('rules/code-review/general.md');

    expect($contract)
        ->toContain('## Stacked pull request')
        ->toContain('It is reviewed against its own base branch. The review never retargets it and never rebases it onto the default branch.')
        ->toContain('check it exactly as `@skills/merge-github-pr/references/low-risk-path.md` *Select the candidate* item 1 directs')
        ->toContain('Never read the base through a ref named after it: use the verified base tip SHA wherever this file names `origin/<default>`.')
        ->toContain('A base name that fails the check, or a base branch with no live ref on GitHub, is unsupported here.')
        ->toContain('The conflict routes resolve against the base tip too, never against the default branch.')
        ->toContain('The review diff is `<base tip>...<head>`. It holds only the commits between the base tip and the head.')
        ->toContain('*A stack of pull requests — one JIRA comment for the whole stack*')
        ->toContain('When the base tip has no check run and no commit status, the report names its CI under *Not verified*.')
        ->toContain('The missing result does not block the rebase or the review.')
        ->toContain('A caller that requires the default branch as the base keeps its own base check.')
        ->and($contract)->not->toContain('A stacked or other-base PR is unsupported here.');
    expect($template)
        ->toContain('the current tip of its base branch `<base-branch>`')
        ->and($template)->not->toContain('<default-branch>');
    expect($reviewRule)
        ->toContain('or `<base tip>...<head SHA>` for a stacked pull request')
        ->toContain('Resolve the default-branch base, or the base tip of a stacked pull request,');
});

test('a stacked pull request fetches and reads its base only by object id', function (string $guard): void {
    expect(packageSource('skills/code-review/references/pre-review-branch-currentness.md'))->toContain($guard);
})->with([
    'every origin/<default> read' => ['use the verified base tip SHA wherever this file names `origin/<default>`.'],
    'the base-tip fetch of item 1' => ['Read the base tip with its exact-ref read and fetch that object ID with no destination ref.'],
    'the currentness fetch of step 2' => [
        'Step 2, and every other step that fetches the base, fetches the base tip only by its object ID as item 1 directs, never by the base name.',
    ],
]);

test('a stacked pull request never writes or reads a ref named after its base', function (string $pattern): void {
    expect(packageSource('skills/code-review/references/pre-review-branch-currentness.md'))->not->toMatch($pattern);
})->with([
    'a fetch by the base name' => ['/git fetch origin "?<base/i'],
    'a fetch of the base ref from origin' => ['/fetch(?:es)? the base (?:ref|branch|name) from `?origin/i'],
    'a fetch of the base variable' => ['/git fetch[^`]*BASE_REF/i'],
    'a refspec with a destination ref' => ['/refs\/heads\/[^`\s]*:refs\//'],
    'a remote-tracking ref of the base' => ['/(?:refs\/remotes\/)?origin\/<base[^>]*>/i'],
]);
