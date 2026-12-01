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
        ->and($round)->toContain('- `splinter` (`agents/splinter.md` *Parallel CR round*).')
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
            'It is the only publisher of the trusted record: the header, the fingerprint, and the counts that the merge gate reads. A view publishes nothing.',
        );
});

test('the merge rules of the views name the duplicate rule, Raised by, and the missing view (issue #763)', function (): void {
    $rule = parallelViewsRaw('rules/code-review/review-process.md');
    $section = packageSection($rule, '## Merging the round views into the one CR comment (issue #763)', '## Known points');

    expect($section)->toContain(
        '- **One finding per line and defect.** When two views report the same defect on the same `file:line`, the merged review carries it once, at the stricter severity',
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

    foreach (['security-review', 'security-audit', 'laravel-security', 'security-bounty-hunter', 'security-threat-analysis', 'laravel-authorization-review', 'git-history-exposure-audit'] as $lens) {
        expect($notRun)->toContain('@skills/' . $lens . '/SKILL.md');
    }
});

test('krang writes the context pack once for each head and a view reloads only on a head mismatch (issue #763)', function (): void {
    $round = packageSection(parallelViewsRaw('commands/_shared/krang-workflow.inc'), '## Parallel CR round', '## Review-only mode');
    $contract = parallelViewsRaw('commands/_shared/orchestration/review-view-contract.inc');

    // The write path.
    expect($round)->toContain('**Write the context pack once for the round head**')
        ->and($contract)->toContain('It writes it only when `${BRIEF%.md}.pack/<head SHA>/head` does not already hold that head')
        ->and($contract)->toContain('| `head` | the head SHA the pack was built for |')
        ->and($contract)->toContain('| `diff.patch` | the canonical diff `<base>...<head>` |')
        ->and($contract)->toContain('| `review.md` | the newest trusted review record, as `<skills>/_shared/cr-header.sh --report` printed it');

    // Path 1: the head of the pack equals the pull-request head, so a view loads nothing again.
    expect($contract)->toContain('Run `gh pr view <PR-URL> --json headRefOid` once and compare it with `head` of the pack.')
        ->and($contract)->toContain(
            '**The head equals the pack.** Read the pack. Run no pull-request loader, no diff command for the pull request, and no review-record parser.',
        );

    // Path 2: a head mismatch forces a reload.
    expect($contract)->toContain(
        '**The head differs, the pack is missing, or a file is unreadable.** Reload what you need with the loaders and the diff command, and write `pack stale — reloaded` in your report.',
    )
        ->and($contract)->toContain('A `gh pr view` that fails counts as a mismatch.');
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
    'assignment lens file' => ['commands/_shared/orchestration/review-lenses-assignment.inc', 5_500],
    'baxter definition' => ['agents/baxter.md', 7_500],
    'bebop definition' => ['agents/bebop.md', 7_500],
    'database lens file' => ['commands/_shared/orchestration/review-lenses-database.inc', 20_000],
    'leonardo analysis modes' => ['commands/_shared/orchestration/leonardo-analysis-modes.inc', 15_000],
    'leonardo definition' => ['agents/leonardo.md', 88_000],
    'quality lens file' => ['commands/_shared/orchestration/review-lenses-quality.inc', 45_000],
    'rocksteady definition' => ['agents/rocksteady.md', 10_500],
    'specialized reviews index' => ['commands/_shared/orchestration/specialized-reviews.inc', 29_000],
    'test lens file' => ['commands/_shared/orchestration/review-lenses-tests.inc', 3_500],
    'view contract' => ['commands/_shared/orchestration/review-view-contract.inc', 12_000],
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
