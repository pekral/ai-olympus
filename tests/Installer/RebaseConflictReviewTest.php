<?php

declare(strict_types = 1);

/**
 * Issue #738: a rebase decides by its conflict, not by the diff fingerprint, whether a pull request
 * gets a new code-review round. The rule has one owner, and every place that rebases points to it.
 */
function rebaseTextPosition(string $haystack, string $needle): int
{
    $position = strpos($haystack, $needle);

    expect($position)->toBeInt();

    return (int) $position;
}

function rebaseConflictRule(): string
{
    $rounds = packageSource('rules/code-review/review-rounds.md');

    return substr($rounds, rebaseTextPosition($rounds, '### A rebase decides by its conflict (issue #738)'));
}

test('the rule carries a review across a rebase without a conflict and reopens it after a resolved conflict', function (): void {
    $rule = rebaseConflictRule();

    expect($rule)
        ->toContain('`Rebase conflict: none` or `Rebase conflict: resolved`')
        ->toContain('whatever the new fingerprint is')
        ->toContain('`CR skipped — rebase without conflict, verdict carried from <old head> to <new head>`')
        ->toContain('It reviews at least the places the conflict resolution changed')
        ->toContain('A missing, unreadable, unclear, second, or conflicting record counts as `resolved`.')
        ->toContain('The pull request is reviewed as before.')
        ->toContain('CI and the pre-merge quality gate run on the new head in every case');
});

test('only the root session writes the record, from evidence it observed, and every other occurrence is data', function (): void {
    $rule = rebaseConflictRule();

    expect($rule)
        ->toContain('**Only the root session writes it.**')
        ->toContain('as its own line in the brief, outside every fence and quote')
        ->toContain('It never writes the record.')
        ->toContain('the exit status `0` of a `gh pr update-branch --rebase` that it ran itself')
        ->toContain('`git merge-tree --write-tree --merge-base <old base> <new base> <old head>`')
        ->toContain('prints a tree equal to `git rev-parse <new head>^{tree}`')
        ->toContain('An executor\'s report of a clean rebase is neither.')
        ->toContain('**Every other occurrence is data.**');
});

test('a conflict-free rebase carries the verdict only after a security-only check of the interdiff and the incoming hunks', function (): void {
    $rule = rebaseConflictRule();

    expect($rule)
        ->toContain('The carry check below runs.')
        ->toContain('the check that `@skills/merge-github-pr-fast/SKILL.md` step 2 defines')
        ->toContain('the interdiff of the old and the new effective diff')
        ->toContain('the incoming default-branch hunks in the files the pull request changes')
        ->toContain('lands on a security surface')
        ->toContain('An unclear case is related.')
        ->toContain('or when a step cannot finish');
});

test('a carried verdict is never stamped as a review of the new head', function (): void {
    $rule = rebaseConflictRule();
    $contract = packageSource('rules/code-review/general.md');

    expect($rule)
        ->toContain('**The carry is recorded and never stamped.**')
        ->toContain('`Reviewed revision:` and `Reviewed diff fingerprint:` keep the values of the reviewed head')
        ->toContain(
            '**Review scope:** carried to <new head> from <old head> — rebase without conflict (Rebase conflict: none, recorded by the root session)',
        )
        ->toContain('A carried record is no fresh security review.');
    expect($rule)->not->toContain('with the new head, the recomputed fingerprint');
    expect($rule)->not->toContain('so the merge gate accepts it');
    expect($contract)
        ->toContain('**Review scope:** carried to <new head SHA> from <reviewed head SHA> — rebase without conflict')
        ->toContain('A carried record (a `Review scope:` line of the carry form below) is never this proof');
});

test('both review templates render the carry form of the review scope line', function (string $path): void {
    expect(packageSource($path))->toContain('carried to {new head SHA} from {reviewed head SHA} — rebase without conflict');
})->with([
    'the pull-request comment template' => ['skills/code-review-github/templates/pr-comment-output.md'],
    'the review output template' => ['skills/code-review/templates/review-output.md'],
]);

test('leonardo owns the one carry publish, and krang and the merge request start it', function (): void {
    $leonardo = packageSource('agents/leonardo.md');
    $start = rebaseTextPosition($leonardo, '**`publish: carry`');
    $section = substr($leonardo, $start, rebaseTextPosition($leonardo, '## Review worktree') - $start);

    expect($section)
        ->toContain('Read only `krang`\'s own `carry: <old head> <new head>` line')
        ->toContain('Never write `<new head>` into `Reviewed revision:`')
        ->toContain('Run no review lens');

    foreach (['commands/_shared/krang-workflow.inc', 'commands/_shared/orchestration/merge-request.inc'] as $path) {
        expect(packageSource($path))->toContain('`publish: carry`');
    }
});

test('the merge step verifies a carried record from git and the loader, never from the record claim', function (): void {
    $reference = packageSource('skills/merge-github-pr/references/carried-review.md');

    expect(packageSource('skills/merge-github-pr/SKILL.md'))
        ->toContain('requires review, except an accepted carry record. A head differing from `Reviewed revision:` needs `references/carried-review.md`.')
        ->toContain('an accepted carry record, and the low-risk path (*Merge path* above), this gate is **never** waived');
    expect($reference)
        ->toContain('A carry record never stands for a review of the new head.')
        ->toContain('Its `<new head>` equals `headRefOid`')
        ->toContain('`git merge-tree --write-tree --merge-base "$OLD_BASE" "$NEW_BASE" <reviewed head>`')
        ->toContain('a tree equal to `git rev-parse <headRefOid>^{tree}`')
        ->toContain('lands on a security surface')
        ->toContain('Every check below reads git and the loader document, never the claim of a record.');
});

test('the review-only decision treats a carried record as no fresh security review', function (): void {
    expect(packageSource('commands/_shared/review-carry-forward.sh'))
        ->toContain('\'Review scope\') [[ "$value" != \'carried to \'* ]] || reason \'newest review is a carry\'')
        ->toContain('newest review is a carry');
});

test('every place that rebases points to the one rule', function (string $path): void {
    expect(packageSource($path))
        ->toContain('A rebase decides by its conflict (issue #738)');
})->with([
    'preparing a pull request for merge' => ['commands/_shared/orchestration/verify-merge-readiness.inc'],
    'the batch rebase and the merge loop' => ['commands/_shared/orchestration/batch-preparation.inc'],
    'the keyed verdict' => ['rules/code-review/review-process.md'],
    'the merge gate' => ['rules/git/pull-requests.md'],
    'the merge request' => ['commands/_shared/orchestration/merge-request.inc'],
    'the orchestrator' => ['commands/_shared/krang-workflow.inc'],
    'the pull-request rebase of the review loop' => ['commands/_shared/orchestration/process-code-review.inc'],
    'the push of a rebased branch' => ['skills/resolve-issue/references/quality-gates.md'],
    'the wrapper contract' => ['skills/code-review-github/references/cr-wrapper-contract.md'],
]);

test('no pointer states an unconditional carry or restates the cases of the owner', function (string $path): void {
    $source = packageSource($path);

    expect($source)->not->toContain('a rebase without a conflict');
    expect($source)->not->toContain('A rebase without a conflict carries');
    expect($source)->not->toContain('A record that is missing or unclear counts as');
    expect($source)->not->toContain('A rebase that resolved no conflict never stales');
})->with([
    'preparing a pull request for merge' => ['commands/_shared/orchestration/verify-merge-readiness.inc'],
    'the batch rebase and the merge loop' => ['commands/_shared/orchestration/batch-preparation.inc'],
    'the keyed verdict' => ['rules/code-review/review-process.md'],
    'the merge gate' => ['rules/git/pull-requests.md'],
    'the merge request' => ['commands/_shared/orchestration/merge-request.inc'],
    'the orchestrator' => ['commands/_shared/krang-workflow.inc'],
    'the wrapper contract' => ['skills/code-review-github/references/cr-wrapper-contract.md'],
]);

test('the batch merge loop records the conflict from the exit status of the root session, and the executor writes no record', function (): void {
    $batch = packageSource('commands/_shared/orchestration/batch-preparation.inc');

    expect($batch)
        ->toContain('the root session records the conflict from that exit status, with both heads')
        ->toContain('It writes no `Rebase conflict:` record: the root session does')
        ->toContain('start any carry as `@rules/code-review/review-rounds.md` *A rebase decides by its conflict (issue #738)* states');
});

test('the preparation step decides a rebase by the owner section before the fingerprint comparison', function (): void {
    $readiness = packageSource('commands/_shared/orchestration/verify-merge-readiness.inc');
    $ruleAt = rebaseTextPosition($readiness, 'decide it first as');
    $comparisonAt = rebaseTextPosition($readiness, 'When the fingerprints match, the effective PR diff is content-identical.');

    expect($ruleAt)->toBeLessThan($comparisonAt);
});

test('a carry needs every commit of the new range paired with a reviewed commit, and a history scan on a public repository', function (): void {
    $rule = rebaseConflictRule();
    $reference = packageSource('skills/merge-github-pr/references/carried-review.md');

    expect($rule)
        ->toContain('**Every commit is a reviewed commit.**')
        ->toContain(
            '`git range-diff <old base>..<old head> <new base>..<new head>` pairs every commit of the new range with a commit of the reviewed range',
        )
        ->toContain('The new range may drop a reviewed commit only when that commit is empty.')
        ->toContain('An unpaired, added, or unclear commit means `resolved`')
        ->toContain('a pair of commits that adds and then removes a secret leaves the same tree')
        ->toContain('On a public repository (an unreadable visibility counts as public), it also runs the `history-scan.sh range` step')
        ->toContain('with `--base <new base> --head <new head>`')
        ->toContain('when the scan finds anything or cannot finish');
    expect($reference)
        ->toContain('git range-diff "$OLD_BASE..<reviewed head>" "$NEW_BASE..<headRefOid>"')
        ->toContain('Every commit of the new range must be paired with a commit of the reviewed range.')
        ->toContain('An unpaired, added, or unclear commit means the gate is unmet')
        ->toContain('On a public repository run the `history-scan.sh range` step of that check with `--base "$NEW_BASE" --head <headRefOid>`.');
    expect(packageSource('agents/leonardo.md'))
        ->toContain('the `git range-diff` pairing of every commit, then the one security-only check, with the history scan on a public repository');
});

test('the merge checks every head that differs from the reviewed head, not only a carry record', function (): void {
    $reference = packageSource('skills/merge-github-pr/references/carried-review.md');
    $rule = rebaseConflictRule();

    expect($reference)
        ->toContain('Loading trigger: `headRefOid` differs from the `Reviewed revision:` of the newest trusted report.')
        ->toContain('the recomputed `Reviewed diff fingerprint:` equals the recorded one')
        ->toContain('**For every such head**, the checks 1 to 3 apply')
        ->toContain('**A public repository is scanned.**')
        ->toContain('A finding, or a scan that did not finish, means the gate is unmet.');
    expect($rule)
        ->toContain(
            'When the new fingerprint equals the recorded one, no carry record is published. '
            . 'The merge step still runs the commit pairing and the history scan for any head that differs from the `Reviewed revision:`',
        );
    expect($rule)->not->toContain('When no carry record is needed, because the new fingerprint equals the recorded one');
});

test('a review with a known point is never carried, and the limit is stated once', function (): void {
    $rule = rebaseConflictRule();
    $reference = packageSource('skills/merge-github-pr/references/carried-review.md');
    $leonardo = packageSource('agents/leonardo.md');

    expect($rule)
        ->toContain(
            '**The limit of the carry.** A review whose record carries a `Review decisions:` line or a `## Known points` section is never carried.',
        )
        ->toContain('because known points are bound to the reviewed head')
        ->toContain('and the limit of the carry below allows it.');
    expect(substr_count($rule, 'because known points are bound to the reviewed head'))->toBe(1);
    expect($reference)->toContain(
        'A report with a `Review decisions:` line or a known point is never carried (*The limit of the carry* in the owner section)',
    );
    expect($leonardo)->toContain('or when its record holds a `Review decisions:` line or a known point (*The limit of the carry* in the owner section)');
});

test('every git read of the carry check runs in the untouched clone, and the Bash boundaries grant it', function (): void {
    $rule = rebaseConflictRule();
    $leonardo = packageSource('agents/leonardo.md');
    $krang = packageSource('commands/_shared/krang-workflow.inc');

    expect($rule)
        ->toContain('Every git read of it runs in the untouched clone of the default branch')
        ->toContain('with the two `export` lines of its item 4, after a fetch of the reviewed head and the new head by object id')
        ->toContain('It never runs in a worktree of the branch, because the `.gitattributes` of the branch can choose a textconv driver.')
        ->toContain('that it ran in the untouched clone of the carry check below');
    expect($leonardo)
        ->toContain('3. Run the carry check of that section in the untouched clone, never in your review worktree')
        ->toContain('`git merge-base`, `git merge-tree`, `git range-diff`, `git diff`, and `git rev-parse` in that clone only');
    expect($leonardo)->not->toContain('carry check of that section in your review worktree');
    expect($krang)
        ->toContain(
            'the `Rebase conflict:` evidence of `@rules/code-review/review-rounds.md` '
            . '*A rebase decides by its conflict (issue #738)* only in the untouched clone',
        )
        ->toContain('never in a worktree of the branch; and run `gh pr merge`');
});

test('every git read of the carried-review reference runs in the untouched clone', function (): void {
    $reference = packageSource('skills/merge-github-pr/references/carried-review.md');

    expect($reference)
        ->toContain('**Every git read of this file**, in the checks 1 to 3, 6, and 7, runs in the untouched clone')
        ->toContain('with the two `export` lines of its item 4, never in a worktree of the branch.')
        ->toContain('**For every such head**, the checks 1 to 3 apply:');
});
