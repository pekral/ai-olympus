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

test('the view contract is self-contained and never names the definition of leonardo (issue #763)', function (): void {
    $contract = parallelViewsRaw('commands/_shared/orchestration/review-view-contract.inc');

    expect($contract)->not->toContain('agents/leonardo.md')
        ->and($contract)->toContain('2. Create the worktree detached at the head and lock it at once:')
        ->and($contract)->toContain('3. **A later round reuses the worktree.**')
        ->and($contract)->toContain('under the per-brief append lock, because several agents append at once: `tries=0; until mkdir "$BRIEF.lock"')
        ->and($contract)->toContain('## Security defects a view meets');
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
