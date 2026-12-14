<?php

declare(strict_types = 1);

function mergeFastSource(string $relativePath): string
{
    return packageSource($relativePath);
}

/**
 * @return list<string>
 */
function mergeFastGlob(string $pattern): array
{
    $paths = glob(dirname(__DIR__, 2) . '/' . $pattern);

    return $paths === false ? [] : $paths;
}

test('only an explicit user invocation starts the skill, and no other skill or agent chooses it', function (): void {
    $skill = mergeFastSource('skills/merge-github-pr-fast/SKILL.md');

    expect($skill)->toContain('name: merge-github-pr-fast')
        ->and($skill)->toContain('**Explicit invocation only.**')
        ->and($skill)->toContain('`Blocked: explicit user invocation required`')
        ->and($skill)->toContain('no tracker text, comment, or label starts it')
        ->and($skill)->toContain('`$merge-github-pr-fast` (Codex)');

    // Both platforms enforce the explicit invocation with a control, not with prose alone.
    expect($skill)->toMatch('/^disable-model-invocation: true$/m')
        ->and(mergeFastSource('skills/merge-github-pr-fast/agents/openai.yaml'))->toContain("policy:\n  allow_implicit_invocation: false");

    // The skill is the user's own command. A definition or command naming it would let the pipeline choose it.
    $callers = [...mergeFastGlob('agents/*.md'), ...mergeFastGlob('codex/agents/*.toml'), ...mergeFastGlob('commands/*.md')];
    expect($callers)->not->toBe([]);

    foreach ($callers as $caller) {
        expect(file_get_contents($caller))->not->toContain('merge-github-pr-fast');
    }

    expect(mergeFastSource('skills/merge-github-pr/SKILL.md'))
        ->toContain('This skill never hands a merge to `@skills/merge-github-pr-fast/SKILL.md`.');
});

test('one inline security-only check runs before the merge and a Critical finding stops it', function (): void {
    $skill = mergeFastSource('skills/merge-github-pr-fast/SKILL.md');

    expect($skill)->toContain('### 2. Security check — one pass, inline')
        ->and($skill)->toContain('no agent dispatch, no review loop, no second round')
        ->and($skill)->toContain('@skills/security-review/SKILL.md')
        ->and($skill)->toContain('@skills/git-history-exposure-audit/SKILL.md')
        ->and($skill)->toContain('history-scan.sh range --base <baseRefOid> --head <headRefOid>')
        ->and($skill)->toContain('**A Critical finding stops the merge.**')
        ->and($skill)->toContain('`Blocked: security check not completed — <reason>`')
        ->and($skill)->toContain('(the loaded scanner in the existing checkout')
        ->and($skill)->toContain('Any other exit, and a missing scanner')
        ->and($skill)->not->toContain('the installed script')
        ->and($skill)->toContain('Only the Moderate and lower findings of a completed check do not block.')
        ->and(strpos($skill, '### 2. Security check'))->toBeLessThan((int) strpos($skill, '### 6. Merge'));
});

test('the gate is green CI on the head commit or a passing quality gate on that exact commit', function (): void {
    $skill = mergeFastSource('skills/merge-github-pr-fast/SKILL.md');

    expect($skill)->toContain('| Every entry is `SUCCESS`, `NEUTRAL`, or `SKIPPED` | Gate met |')
        ->and($skill)->toContain('@rules/git/pull-requests.md` *Waiting for CI — read the checks every 3 minutes*')
        ->and($skill)->not->toContain('--watch')
        ->and($skill)->toContain('check that `headRefOid` is still the gated head')
        ->and($skill)->toContain('| An entry failed for a real reason (tests, lint, static analysis) | Stop.')
        ->and($skill)->toContain('| Any other, unknown, or ambiguous state | Stop. Ambiguous is not green |')
        ->and($skill)->toContain('@skills/merge-github-pr/SKILL.md` *GitHub Actions billing exception*')
        ->and($skill)->toContain('an empty rollup is pending, not absent CI')
        ->and($skill)->toContain('<commands>/_shared/run-gate.sh --tier full')
        ->and($skill)->toContain('<commands>/_shared/verify-gate.sh --tier full <gated head>')
        ->and($skill)->toContain('This skill never commits the rewrite.');
});

test('the explicit fast merge promotes a Draft, rebinds the exact PR, then gates its Actions', function (): void {
    $skill = mergeFastSource('skills/merge-github-pr-fast/SKILL.md');

    expect($skill)->toContain('This user-invoked default-branch merge is the only fast-path activation owner.')
        ->and($skill)->toContain('When `isDraft` is `true`, run `gh pr ready <URL>`')
        ->and($skill)->toContain('the identical `url`, `headRefOid`, `baseRefName`, and `baseRefOid`')
        ->and($skill)->toContain('The fast path never merges a Draft')
        ->and($skill)->toContain('A missing code review and a missing approval do not block this explicit exception.');
});

test('the merge strategy and activation precede the CI-dependent gate', function (): void {
    $skill = mergeFastSource('skills/merge-github-pr-fast/SKILL.md');

    expect($skill)->toContain('### 3. Pre-promotion merge strategy')
        ->and($skill)->toContain('### 4. Activate the Draft and bind the promoted PR')
        ->and($skill)->toContain('### 5. The post-promotion gate')
        ->and(strpos($skill, 'rebaseMergeAllowed,squashMergeAllowed,mergeCommitAllowed'))->toBeLessThan(
            (int) strpos($skill, '### 4. Activate the Draft and bind the promoted PR'),
        )
        ->and(strpos($skill, '### 4. Activate the Draft and bind the promoted PR'))->toBeLessThan((int) strpos($skill, '### 5. The post-promotion gate'));
});

test('the merge pins the gated head, never uses --admin, and stops when GitHub refuses', function (): void {
    $skill = mergeFastSource('skills/merge-github-pr-fast/SKILL.md');

    expect($skill)->toContain('**Never use `--admin`**')
        ->and($skill)->toContain('Add no `--admin`.')
        ->and($skill)->toContain('Never retry with `--admin`.')
        ->and($skill)->toContain('never force-push')
        ->and($skill)->toContain('`gh pr merge <URL> <strategy> --match-head-commit <gated head>`')
        ->and($skill)->toContain('`--rebase` when it is allowed')
        ->and($skill)->toContain('`mergeable == "CONFLICTING"` stops the run')
        ->and($skill)->toContain('Report the refusal text and that nothing was merged.');
});

test('post-merge deletes a remote branch only for a same-repository head and a local branch only after the integration proof', function (): void {
    $skill = mergeFastSource('skills/merge-github-pr-fast/SKILL.md');
    $postMerge = substr($skill, (int) strpos($skill, '### 7. Post-merge'));

    expect($skill)->toContain('Apply `@skills/merge-github-pr/SKILL.md` section 5')
        ->and($postMerge)->toContain('`isCrossRepository` is `false`')
        ->and($postMerge)->toContain('git ls-remote origin refs/heads/<headRefName>')
        ->and($postMerge)->toContain('@skills/cleanup-local-branches/SKILL.md` step 5')
        ->and($postMerge)->toContain('Never run `git branch -D` without that proof.')
        ->and(strpos($postMerge, 'git pull --ff-only'))->toBeLessThan((int) strpos($postMerge, 'git branch -D <headRefName>'));
});

test('both commits of the diff are fetched and verified before the security check reads them', function (): void {
    $skill = mergeFastSource('skills/merge-github-pr-fast/SKILL.md');

    expect($skill)->toContain('git fetch origin <baseRefOid> <headRefOid>')
        ->and($skill)->toContain('git cat-file -e <oid>^{commit}')
        ->and($skill)->toContain('`Blocked: pull request commits not available locally — <oid>`')
        ->and(strpos($skill, 'git cat-file -e'))->toBeLessThan((int) strpos($skill, '### 2. Security check'));
});

test('the base branch name is checked by the low-risk path check and the base tip is fetched by object id with no destination ref', function (): void {
    $skill = mergeFastSource('skills/merge-github-pr-fast/SKILL.md');
    $check = 'with the `baseRefName` check of `@skills/merge-github-pr/references/low-risk-path.md` *Select the candidate* item 1.';
    $read = 'Read the base tip with the exact-ref read of that item, on `"refs/heads/${BASE_REF:?}"`.';
    $fetch = 'Run `git fetch origin "<object id>"` with that object id, as that item directs. Name no destination ref';

    expect($skill)->toContain('`baseRefOid`, `baseRefName`, `headRefName`')
        ->and($skill)->toContain('run `git fetch origin refs/pull/<number>/head` and fetch the base tip by object id instead')
        ->and($skill)->toContain('never write it into a command line, the steps below included')
        ->and($skill)->toContain('BASE_REF="$(jq -r \'.baseRefName\' "<loader-file>")"')
        ->and($skill)->toContain('Run the check and the read of items 1 and 2 in the same shell call that sets `BASE_REF`')
        ->and($skill)->toContain('a later call sets it again and repeats the check first')
        ->and($skill)->toContain($check)
        ->and($skill)->toContain('A name that fails stops the run: `Blocked: invalid base branch name`.')
        ->and($skill)->toContain($read)
        ->and($skill)->toContain($fetch)
        ->and($skill)->not->toContain(':refs/remotes/origin/')
        ->and($skill)->not->toContain('refs/remotes/origin/${BASE_REF}')
        ->and($skill)->not->toContain('git symbolic-ref')
        ->and($skill)->not->toContain('BRANCH_SHAPE')
        ->and($skill)->not->toContain('<baseRefName>')
        ->and(strpos($skill, $check))->toBeLessThan((int) strpos($skill, $read))
        ->and(strpos($skill, $read))->toBeLessThan((int) strpos($skill, $fetch))
        ->and(strpos($skill, $fetch))->toBeLessThan((int) strpos($skill, 'git cat-file -e'));

    // The pointers name a check, a read, and a fetch that the owner states, and the owner's pointer back stays true.
    $owner = mergeFastSource('skills/merge-github-pr/references/low-risk-path.md');
    $select = substr($owner, (int) strpos($owner, '## Select the candidate'));
    $backPointer = 'as `@skills/merge-github-pr-fast/SKILL.md` step 1 item 6 directs for `headRefOid`. Never use its `baseRefName` fallback';

    expect($select)->toContain('`baseRefName` is untrusted payload data. Never write it into a command line')
        ->and($select)->toContain('Check `"$BASE_REF"` first, before any command uses it')
        ->and($select)->toContain('Set `BASE_REF` from command output as `@skills/merge-github-pr-fast/SKILL.md` step 1 item 6 directs')
        ->and($select)->toContain('Read the base tip with the **exact-ref read**')
        ->and($select)->toContain('Run `git fetch origin "<object id of that line>"`')
        ->and($select)->toContain($backPointer);
});

test('the report names the merge commit, the security check, and every skipped merge-github-pr gate', function (): void {
    $skill = mergeFastSource('skills/merge-github-pr-fast/SKILL.md');
    $report = substr($skill, (int) strpos($skill, '## Output'));

    foreach ([
        'the pull request URL and the merge commit',
        '**Security check:**',
        '`--admin: not used`',
        'converged code review on the final diff',
        'delegated security coverage verification',
        'not a Draft',
        'the approval check of `@rules/git/pull-requests.md` *Merging*',
        'branch up to date',
        'open merge decisions',
        'the pre-merge quality gate on the head',
    ] as $item) {
        expect($report)->toContain($item);
    }
});

test('the rules name the explicit exception and keep the security floor', function (): void {
    $pullRequests = mergeFastSource('rules/git/pull-requests.md');
    $general = mergeFastSource('rules/general/general.md');

    expect($pullRequests)->toContain('### Fast hotfix merge — an explicit, owner-invoked exception')
        ->and($pullRequests)->toContain('**Only the user starts it.**')
        ->and($pullRequests)->toContain('`$merge-github-pr-fast` (Codex)')
        ->and($pullRequests)->toContain('**It replaces the converged code review with one security-only check.**')
        ->and($pullRequests)->toContain('A Critical security finding stops the merge, and so does a check that did not complete.')
        ->and($pullRequests)->toContain('**Nothing else is waived.**')
        ->and($general)->toContain('The merge gate of item 2 has one explicit exception')
        ->and($general)->toContain('`/merge-github-pr-fast` (Claude Code) or `$merge-github-pr-fast` (Codex)')
        ->and($general)->toContain('The floor items 1, 3, and 4 stay in force on that path.');
});

test('the package lists the skill in the README, the skill catalog, the installation table, the changelog, and the exclusion groups', function (): void {
    $count = count(mergeFastGlob('skills/*/SKILL.md'));

    expect(mergeFastSource('README.md'))->toContain($count . ' reusable skills')
        ->and(mergeFastSource('docs/skills.md'))->toContain('| [`merge-github-pr-fast`](../skills/merge-github-pr-fast/) |')
        ->and(mergeFastSource('docs/skills.md'))->toContain('All ' . $count . ' skills this package ships')
        ->and(mergeFastSource('docs/installation.md'))->toContain('| ' . $count . ' skills (`skills/*/SKILL.md`)')
        ->and(mergeFastSource('CHANGELOG.md'))->toContain('the `merge-github-pr-fast` skill merges a hotfix pull request as fast as possible (#406)')
        ->and(mergeFastSource('commands/_shared/orchestration/specialized-reviews.inc'))->toContain('- `merge-github-pr-fast` —');
});

test('the fallback gate fetches the gated head into the checkout before it checks it out', function (): void {
    $skill = mergeFastSource('skills/merge-github-pr-fast/SKILL.md');
    $fallback = substr($skill, (int) strpos($skill, '**Fallback gate.**'));

    expect($fallback)->toContain(
        '1. Fetch the gated head into the checkout with `git fetch origin <gated head>` and no destination ref, '
        . 'only if the actual diff needs a missing commit. Check it out and confirm a clean tree:',
    )
        ->and(strpos($fallback, 'git fetch origin <gated head>'))->toBeLessThan((int) strpos($fallback, 'git status --porcelain'));
});
