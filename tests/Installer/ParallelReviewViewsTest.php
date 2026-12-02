<?php

declare(strict_types = 1);

/**
 * The text of one package file exactly as it is on disk. `packageSource()` folds the moved parts back into
 * `agents/leonardo.md` and `specialized-reviews.inc`, so a pin that proves a file stays small or stays free of a
 * sentence has to read the file itself.
 */
function parallelViewsRaw(string $relativePath): string
{
    return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $relativePath);
}

/**
 * The views of a parallel CR round with the lens files each of them reads (issue #763).
 *
 * @return array<string, list<string>>
 */
function parallelViewsLensFiles(): array
{
    return [
        'baxter' => ['commands/_shared/orchestration/review-lenses-tests.inc'],
        'bebop' => ['commands/_shared/orchestration/review-lenses-assignment.inc'],
        'rocksteady' => ['commands/_shared/orchestration/review-lenses-quality.inc'],
    ];
}

test('every view of a parallel CR round has a Claude Code definition and a Codex adapter (issue #763)', function (): void {
    foreach (array_keys(parallelViewsLensFiles()) as $view) {
        $definition = parallelViewsRaw('agents/' . $view . '.md');
        $adapter = parallelViewsRaw('codex/agents/' . $view . '.toml');

        expect($definition)->toContain('name: ' . $view)
            ->and($definition)->toContain('tools: Read, Glob, Grep, Bash')
            ->and($definition)->toContain('disallowedTools: Write, Edit')
            ->and($definition)->toMatch('/^model:\s*(opus|sonnet)$/m')
            ->and($adapter)->toContain('name = "' . $view . '"')
            ->and($adapter)->toContain('`.codex/agent-instructions/' . $view . '.md`');
    }
});

test('krang dispatches the views at once and leonardo after the barrier (issue #763)', function (): void {
    $krang = parallelViewsRaw('commands/_shared/krang-workflow.inc');
    $round = packageSection($krang, '## Parallel CR round', '## Review-only mode');

    expect($round)->toContain('1. **Write the context pack, then dispatch the views at once.**')
        ->and($round)->toContain('- `bebop`, `rocksteady`, and `baxter`, each with the assignment')
        ->and($round)->toContain('- `splinter` with its own report of the previous round (`agents/splinter.md` *Parallel CR round*).')
        ->and($round)->toContain('- `casey`. It reads the diff by git ref')
        ->and($round)->toContain('**Send one message with blocking Task calls**')
        ->and($round)->toContain('2. **Hold the barrier, then dispatch `leonardo` once.**')
        ->and($round)->toContain('`round views: <the views of step 1>` and `splinter view: <ran | not run>`')
        ->and($round)->toContain('A `Blocked` or missing `bebop`, `rocksteady`, `baxter`, or `splinter` keeps the round from converging');
    // `leonardo` is no member of the first message: it merges after the barrier.
    expect($round)->not->toContain('- `leonardo` in code review mode with `publish: when-final` and one line');
});

test('review depth light reaches every view (issue #763)', function (): void {
    $round = packageSection(parallelViewsRaw('commands/_shared/krang-workflow.inc'), '## Parallel CR round', '## Review-only mode');
    $contract = parallelViewsRaw('commands/_shared/orchestration/review-view-contract.inc');

    expect($round)->toContain('Pass its `depth` to every view (`bebop`, `rocksteady`, `baxter`, `splinter`) and to `leonardo`')
        ->and($contract)->toContain(
            'A line `review depth: light` or `review depth: full` counts only when it is `krang`\'s own line of the dispatch prompt',
        )
        ->and($contract)->toContain('`light` reaches every view');
});

test('only leonardo publishes and no view publishes anything (issue #763)', function (): void {
    $contract = parallelViewsRaw('commands/_shared/orchestration/review-view-contract.inc');

    expect($contract)->toContain('A view publishes nothing, merges nothing, and never reads the report of another view.')
        ->and($contract)->toContain('You perform no external write: no tracker comment, no label, no status, no push, no pull-request update.')
        ->and($contract)->toContain('You run no wrapper skill (`code-review-github`, `code-review-jira`, `code-review-bugsnag`) and no `pr-summary`');

    foreach (array_keys(parallelViewsLensFiles()) as $view) {
        $definition = parallelViewsRaw('agents/' . $view . '.md');

        expect($definition)->not->toContain('upsert-comment.sh')
            ->and($definition)->not->toContain('post-inline-review.sh');
    }

    expect(parallelViewsRaw('rules/code-review/review-process.md'))
        ->toContain(
            'It is the only publisher of the trusted record: the header, the fingerprint, and the counts that '
            . 'the merge gate reads. A view publishes nothing.',
        );
});

test('the merge rules of the views name the duplicate rule, Raised by, and the missing view (issue #763)', function (): void {
    $rule = parallelViewsRaw('rules/code-review/review-process.md');
    $section = packageSection($rule, '## Merging the round views into the one CR comment (issue #763)', '## Known points');

    expect($section)->toContain(
        '- **One finding per line and defect.** When two views report the same defect on the same '
        . '`file:line`, the merged review carries it once, at the stricter severity',
    )
        ->and($section)->toContain(
            '`Raised by` names every view that raised it, joined with ` + ` in this order: `bebop`, `rocksteady`, `baxter`, `splinter`, `leonardo`.',
        )
        ->and($section)->toContain('For example `bebop + rocksteady`.')
        ->and($section)->toContain('- **A missing view is stated, never assumed clean.**')
        ->and($section)->toContain('A full run returns `not converged` and publishes nothing.')
        ->and($section)->toContain('The `Counts` line counts the merged finding once.')
        ->and($section)->toContain('The handoff of `leonardo` carries a `Views:` field with the `Timing:` line of each view');

    $publishing = parallelViewsRaw('rules/code-review/publishing-cases.md');

    expect($publishing)->toContain('on a full run it must name `bebop`, `rocksteady`, `baxter`, and `splinter`')
        ->and($publishing)->toContain('- `bebop`, `rocksteady`, and `baxter`: its `Status:` is `View done` and its `Clean:` is `yes`.');
});

test('the Raised by value of several views passes the post helper and keeps the security view recognised (issue #763)', function (): void {
    $helper = parallelViewsRaw('commands/_shared/code-review-github/post-inline-review.sh');
    $delivery = parallelViewsRaw('commands/_shared/security-delivery.inc');

    expect($helper)->toContain('(bebop|rocksteady|baxter|splinter|leonardo)( [+] (bebop|rocksteady|baxter|splinter|leonardo))*')
        ->and($helper)->toContain('((.raised_by // "") | test("splinter|both") | not)')
        ->and($delivery)->toContain('or one or more of `bebop`, `rocksteady`, `baxter`, `splinter`, `leonardo` joined with ` + `')
        ->and(parallelViewsRaw('commands/_shared/security-view.sh'))->toContain('SECURITY_VIEW_RE=\'splinter|both\'');
});

test('leonardo runs no security lens while splinter runs, and gets the full set back when it did not (issue #763)', function (): void {
    $leonardo = parallelViewsRaw('agents/leonardo.md');
    $notRun = parallelViewsRaw('commands/_shared/orchestration/splinter-not-run.inc');
    $reviewOnly = parallelViewsRaw('commands/_shared/orchestration/review-only-mode.inc');

    // Path 1: `splinter` ran and its report has a `Clean` field.
    expect($leonardo)->toContain('**In a round where `splinter` runs, you run none of them.**')
        ->and($leonardo)->toContain('In a *Parallel CR round* where `splinter` runs, run none of them and none of the wrapper\'s security lenses')
        ->and($reviewOnly)->toContain('`leonardo` runs none of them when the `splinter` report of the round has a `Clean` field')
        ->and($notRun)->toContain('With a `splinter` report that has a `Clean` field, `leonardo` runs none of the set');

    // Path 2: `splinter` did not run or is inconclusive.
    expect($leonardo)->toContain('**When `splinter` did not run or is inconclusive**')
        ->and($leonardo)->toContain('`splinter view: not run`')
        ->and($reviewOnly)->toContain('runs the full set once only when it has none')
        ->and($notRun)->toContain('A round must never run with no security view')
        ->and($notRun)->toContain('hands the whole security lens set to `leonardo` for that round');

    $lenses = [
        'security-review',
        'security-audit',
        'laravel-security',
        'security-bounty-hunter',
        'security-threat-analysis',
        'laravel-authorization-review',
        'git-history-exposure-audit',
    ];

    foreach ($lenses as $lens) {
        expect($notRun)->toContain('@skills/' . $lens . '/SKILL.md');
    }
});

test('the context pack is keyed by base and head, written atomically, and a view reloads on any mismatch (issue #763)', function (): void {
    $round = packageSection(parallelViewsRaw('commands/_shared/krang-workflow.inc'), '## Parallel CR round', '## Review-only mode');
    $contract = parallelViewsRaw('commands/_shared/orchestration/review-view-contract.inc');
    $splinter = parallelViewsRaw('agents/splinter.md');

    // The build path: fetch first, temporary directory, `head` last, rename at the end.
    expect($round)->toContain('with `git fetch origin "pull/<n>/head"` first in round 1')
        ->and(parallelViewsRaw('commands/_shared/krang-workflow.inc'))->toContain('with its `git fetch origin "pull/<n>/head"` of step 1')
        ->and(parallelViewsRaw('rules/compound-engineering/orchestration.md'))->toContain(
            'Fetch `pull/<n>/head` of `origin` into the repository\'s own object store',
        )
        ->and($contract)->toContain('in `${BRIEF%.md}.pack/<base SHA>-<head SHA>/`')
        ->and($contract)->toContain('so a retargeted base is a new pack')
        ->and($contract)->toContain(
            '`diff.patch` (the canonical diff `<base>...<head>`, with the flags of `@rules/code-review/general.md` *Baseline resolution*',
        )
        ->and($contract)->toContain('and last `head` (the head SHA)')
        ->and($contract)->toContain('with every command in one `&&` chain');

    // Case 1: a failed command or an empty diff leaves no pack.
    expect($contract)->toContain('A pack is complete only when every command exited 0 and `diff.patch` and `diff.fingerprint` are not empty.')
        ->and($contract)->toContain('On any failure remove the temporary directory and build no pack');

    // Case 2: a pack with an empty file is a reload.
    expect($contract)->toContain('and `diff.patch` and `diff.fingerprint` are not empty.')
        ->and($contract)->toContain(
            '**Anything else** (a different head or base, a missing pack, an empty or unreadable file, an empty value) **forces a reload.**',
        );

    // Case 3: a retargeted base never reuses the pack of another pair, and the head still decides.
    expect($contract)->toContain('Run `gh pr view <PR-URL> --json headRefOid,baseRefOid` once.')
        ->and($contract)->toContain('its directory name is `<baseRefOid>-<headRefOid>`')
        ->and($contract)->toContain('The pack of another pair never counts.')
        ->and($contract)->toContain('write `pack stale — reloaded` in your report');

    // `splinter` recomputes the fingerprint itself.
    expect($contract)->toContain(
        '**`splinter` also recomputes the fingerprint** of the diff in its own worktree and reloads on any difference or empty value.',
    )
        ->and($splinter)->toContain('recompute the fingerprint of the diff in your own review worktree')
        ->and($splinter)->toContain('empty value');
});

test('the pre-flight runs alone before the round, and its gap report reaches every view through the brief (issue #763)', function (): void {
    $round = packageSection(parallelViewsRaw('commands/_shared/krang-workflow.inc'), '## Parallel CR round', '## Review-only mode');
    $lenses = parallelViewsRaw('commands/_shared/orchestration/review-lenses-assignment.inc');
    $bebop = parallelViewsRaw('agents/bebop.md');

    expect($round)->toContain('**Run the pre-flight alone, then build the context pack.**')
        ->and($round)->toContain('first send one Task call to `bebop` alone with the line `pre-flight: only`')
        ->and($lenses)->toContain('and only when the brief holds no `### bebop — gap report <head SHA>` for this head')
        ->and($lenses)->toContain('Every view of the round reads the gap report from the brief.')
        ->and($bebop)->toContain('In the full run of the round, read the gap report from the brief and run no pre-flight.')
        ->and(parallelViewsRaw('commands/_shared/orchestration/review-view-contract.inc'))->toContain('read it as context');
});

test('the view contract is self-contained and never names the definition of leonardo (issue #763)', function (): void {
    $contract = parallelViewsRaw('commands/_shared/orchestration/review-view-contract.inc');

    expect($contract)->not->toContain('agents/leonardo.md')
        ->and($contract)->toContain('2. Create the worktree detached at the head and lock it at once:')
        ->and($contract)->toContain('3. **A later round reuses the worktree.**')
        ->and($contract)->toContain('under the per-brief append lock, because several agents append at once: `tries=0; until mkdir "$BRIEF.lock"')
        ->and($contract)->toContain('## Security defects a view meets');
});

test('a view reports a security defect it meets and baxter holds the untouched-clone grant (issue #763)', function (): void {
    $contract = parallelViewsRaw('commands/_shared/orchestration/review-view-contract.inc');

    expect($contract)->toContain('Report it as a finding that cites the `rules/security/**` rule it breaks')
        ->and($contract)->toContain('- **Security findings outside the assignment:** as *Security defects a view meets* states, or `none`.')
        ->and($contract)->toContain(
            '(`baxter` only: the untouched clone of `skills/merge-github-pr/references/merge-exemptions.md` *The trusted classifier* item 6',
        )
        ->and(parallelViewsRaw('rules/code-review/general.md'))->toContain(
            '`bebop`, `rocksteady`, and `baxter` run no security lens, and each of them reports a security defect it meets on a changed line as a finding',
        )
        ->and(parallelViewsRaw('rules/compound-engineering/orchestration.md'))->toContain('| `leonardo`, `splinter`, `baxter`, the session that runs');

    foreach (['bebop', 'rocksteady', 'baxter'] as $view) {
        expect(parallelViewsRaw('agents/' . $view . '.md'))->toContain('- **Security findings outside the assignment:**');
    }
});

test('each view keeps one copy of its lens text, in the lens file, and rocksteady skips the gates of other views (issue #763)', function (): void {
    $rocksteady = parallelViewsRaw('agents/rocksteady.md');

    expect($rocksteady)->not->toContain('**DRY agenda')
        ->and($rocksteady)->toContain(
            'Skip the gates that belong to other views: the *Acceptance-Criteria Gate*, the *Assignment '
            . 'Conformance Gate*, *Validation* (the coverage gate)',
        )
        ->and(parallelViewsRaw('commands/_shared/orchestration/review-lenses-quality.inc'))->toContain('**DRY agenda')
        ->and(parallelViewsRaw('agents/bebop.md'))->not->toContain('**Impact agenda:**')
        ->and(parallelViewsRaw('commands/_shared/orchestration/review-lenses-assignment.inc'))->toContain('**Impact agenda:**')
        ->and(parallelViewsRaw('agents/baxter.md'))->not->toContain('**Test-integrity agenda:**')
        ->and(substr_count(parallelViewsRaw('commands/_shared/orchestration/review-lenses-tests.inc'), 'test-integrity check incomplete'))->toBe(2)
        ->and(parallelViewsRaw('skills/code-review/SKILL.md'))->toContain(
            'skips the *Acceptance-Criteria Gate*, the *Assignment Conformance Gate*, *Validation*',
        );
});

test('each view reports its wall-clock time, its context-loading time, and the characters of instructions it loaded (issue #763)', function (): void {
    $contract = parallelViewsRaw('commands/_shared/orchestration/review-view-contract.inc');

    expect($contract)->toContain('7. `Timing:` `wall-clock <s>`, `context loading <s>`, and `instructions loaded <n> characters`.')
        ->and($contract)->toContain('The last value is the sum of `wc -m` over the definition of your agent, this file, and each lens file you read.')
        ->and(parallelViewsRaw('agents/splinter.md'))->toContain('`Timing:`')
        ->and(parallelViewsRaw('agents/leonardo.md'))->toContain('- **Views:** one line for each view of the round');
});

test('no view loads leonardo or the whole specialized-reviews file, and each reads only its own lens file (issue #763)', function (): void {
    $contract = parallelViewsRaw('commands/_shared/orchestration/review-view-contract.inc');

    expect($contract)->not->toContain('specialized-reviews.inc');

    foreach (parallelViewsLensFiles() as $view => $lensFiles) {
        $definition = parallelViewsRaw('agents/' . $view . '.md');

        expect($definition)->toContain('Do not load `agents/leonardo.md`.')
            ->and($definition)->toContain('`commands/_shared/orchestration/review-view-contract.inc`')
            ->and($definition)->not->toContain('specialized-reviews.inc');

        foreach ($lensFiles as $lensFile) {
            expect($definition)->toContain('`' . $lensFile . '`');
        }
    }

    $index = parallelViewsRaw('commands/_shared/orchestration/specialized-reviews.inc');

    expect($index)->toContain('Each view reads only the lens file it runs.');

    foreach (['assignment', 'database', 'quality', 'tests'] as $part) {
        expect($index)->toContain('commands/_shared/orchestration/review-lenses-' . $part . '.inc');
    }
});

dataset('instruction size budgets', [
    'assignment lens file' => ['commands/_shared/orchestration/review-lenses-assignment.inc', 7_000],
    'baxter definition' => ['agents/baxter.md', 7_500],
    'bebop definition' => ['agents/bebop.md', 7_500],
    'database lens file' => ['commands/_shared/orchestration/review-lenses-database.inc', 20_000],
    'leonardo analysis modes' => ['commands/_shared/orchestration/leonardo-analysis-modes.inc', 15_000],
    'leonardo definition' => ['agents/leonardo.md', 88_000],
    'quality lens file' => ['commands/_shared/orchestration/review-lenses-quality.inc', 46_000],
    'rocksteady definition' => ['agents/rocksteady.md', 10_500],
    'specialized reviews index' => ['commands/_shared/orchestration/specialized-reviews.inc', 29_000],
    'test lens file' => ['commands/_shared/orchestration/review-lenses-tests.inc', 4_500],
    'view contract' => ['commands/_shared/orchestration/review-view-contract.inc', 15_500],
]);

test('a size budget in characters keeps each view definition and lens file from growing back (issue #763)', function (string $path, int $budget): void {
    expect(mb_strlen(parallelViewsRaw($path)))->toBeLessThanOrEqual($budget);
})->with('instruction size budgets');

test('the instructions a view loads stay far below the instructions leonardo loaded for the whole review (issue #763)', function (): void {
    $leonardoBefore = 101_868 + 87_504;

    foreach (parallelViewsLensFiles() as $view => $lensFiles) {
        $loaded = mb_strlen(parallelViewsRaw('agents/' . $view . '.md'))
            + mb_strlen(parallelViewsRaw('commands/_shared/orchestration/review-view-contract.inc'));

        foreach ($lensFiles as $lensFile) {
            $loaded += mb_strlen(parallelViewsRaw($lensFile));
        }

        expect($loaded)->toBeLessThan($leonardoBefore / 2);
    }
});

test('the Bash capability boundary names the web, read-only, worktree, and audit rosters of the views (issue #763)', function (): void {
    $rule = parallelViewsRaw('rules/compound-engineering/orchestration.md');

    expect($rule)->toContain('(granted only to `leonardo`, `splinter`, and `rocksteady`)')
        ->and($rule)->toContain('**Read-only agents (`leonardo`, `splinter`, `bebop`, `rocksteady`, `baxter`, `april`, `krang`, `casey`, `shredder`)')
        ->and($rule)->toContain(
            'for `leonardo`, `splinter`, `bebop`, `rocksteady`, and `baxter` only, a review worktree under `.claude/worktrees/agent-cr-*-<view>`',
        )
        ->and($rule)->toContain('(`leonardo`, `splinter`, and `rocksteady` only) its `WebFetch` / `WebSearch` calls');
});

test(
    'rocksteady skips the impact walk that bebop owns, the fetch takes digits only, and one copy of the Bash boundary exists (issue #763)',
    function (): void {
        $quality = parallelViewsRaw('commands/_shared/orchestration/review-lenses-quality.inc');
    
        expect(parallelViewsRaw('agents/rocksteady.md'))->toContain('the impact walk *Behaviour changed outside the diff* of *Core Analysis*')
            ->and(parallelViewsRaw('skills/code-review/SKILL.md'))->toContain(
                'the impact walk *Behaviour changed outside the diff* of *Core Analysis*, which another dimension owns',
            )
            ->and(parallelViewsRaw('commands/_shared/orchestration/review-view-contract.inc'))->toContain('digits only: check it against `^[0-9]+$`')
            ->and($quality)->not->toContain('## Bash boundary')
            ->and($quality)->not->toContain('## Output — handoff to the caller')
            ->and(parallelViewsRaw('agents/rocksteady.md'))->toContain('- **Security findings outside the assignment:**')
            ->and(parallelViewsRaw('docs/agents.md'))->toContain('- **How the views merge:**');
    },
);

test('the splinter dispatch carries its own report of the previous round and no finding of leonardo (issue #763)', function (): void {
    $round = packageSection(parallelViewsRaw('commands/_shared/krang-workflow.inc'), '## Parallel CR round', '## Review-only mode');

    expect($round)->toContain(
        '- `splinter` with its own report of the previous round (`agents/splinter.md` *Parallel CR round*). '
        . 'Its prompt never carries a `leonardo` finding.',
    )
        ->and(parallelViewsRaw('agents/splinter.md'))->toContain('your report of the previous round');
});
