<?php

declare(strict_types = 1);

/**
 * Issue #223 — a code review that only checks correctness passes code that works on ten rows and
 * falls over on a million, because ten rows is all the reviewer ever sees.
 *
 * The existing rules already owned DB round-trips issued per row inside a loop. What they did not
 * own is how much data is held at once, and per-item work outside the database. These tests pin
 * the added rules, their severities, the gating that keeps them from double-reporting a line the
 * neighbouring rules already own, and the skill enumeration that makes the walk actually run.
 */
test('the SQL rule requires bounded reads instead of materialising a growing set (issue #223)', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $rule = (string) file_get_contents($packageDir . '/rules/sql/optimalize.md');

    expect($rule)->toContain('## Bounded reads over unbounded materialisation');

    // The three facts that make the section actionable rather than a preference.
    expect($rule)->toContain('`chunkById()`');
    expect($rule)->toContain('`lazyById()`');
    expect($rule)->toContain('`cursor()`');

    // The keyset-vs-offset point is a correctness argument, not a speed one; losing it turns the
    // section into "prefer chunkById because it is faster", which it is not.
    expect($rule)->toContain('silently skips rows');
    expect($rule)->toContain('This is a correctness bug, not only a performance one');

    // The carve-out keeps the rule from flagging every `->get()` in the codebase.
    expect($rule)->toContain('hard, small upper bound');

    // An IN list is the other unbounded statement shape the batching section did not cover.
    expect($rule)->toContain('max_allowed_packet');
});

test('the code-review rule carries the bulk-data walk with its severities and gating (issue #223)', function (): void {
    $rule = codeReviewRuleContents();

    expect($rule)->toContain('## Bulk Data & Batch Processing (issue #223)');

    // Three distinct defects, each with its own fix — collapsing them into one "performance"
    // bullet is what let the gap exist in the first place.
    expect($rule)->toContain('**Unbounded materialisation.**');
    expect($rule)->toContain('**Offset paging while writing to the set being read.**');
    expect($rule)->toContain('**Per-item work in a loop that the platform can do in bulk**');

    // The bulk primitives are named, so a Suggested Fix cannot degrade into "batch this".
    foreach (['`Http::pool()`', '`Notification::send($collection, …)`', '`Bus::batch([...])`', '`Cache::putMany()`'] as $primitive) {
        expect($rule)->toContain($primitive);
    }

    // Severity is declared per defect; the skipped-rows one is Critical because it is a
    // correctness defect, not a slow one.
    expect($rule)->toContain('Severity: **Critical** — this silently processes a subset and reports success');

    // Without the gating these checks would double-report lines the neighbouring rules own.
    expect($rule)->toContain('**Gating — raise one finding per violation, never two.**');
    expect($rule)->toContain('**Every finding here states the volume it fails at.**');
});

test('the code-review skill runs the bulk-data walk it inherits (issue #223)', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $skill = (string) file_get_contents($packageDir . '/skills/code-review/SKILL.md');

    // The skill enumerates the Core Analysis walk-through by name, so a rule section absent from
    // that list is a rule the review never reaches.
    expect($skill)->toContain('**Bulk data & batch processing (issue #223)**');
});

test('the bulk-data walk reports in-memory work that grows faster than the data (issue #680)', function (): void {
    $section = packageSection(
        packageSource('rules/code-review/general.md'),
        '## Bulk Data & Batch Processing (issue #223)',
        '## The author of the changes is the account that pushed the pull request',
    );

    // A fourth check of the same walk, never a second walk: the section owns it and states its shape.
    expect($section)->toContain('Four defects belong here');
    expect($section)->toContain('**Work that grows faster than the data.**');
    expect($section)->toContain('a search through one list');
    expect($section)->toContain('issued once per item of another list');
    expect($section)->toContain('two nested passes over the same list');

    // Only data that grows with the customer's data counts.
    expect($section)->toContain('Both lists must grow with the customer\'s data.');
    expect($section)->toContain('A walk over a small, fixed set (three languages, the days of a week, a handful of settings) is never a finding.');

    // The finding gives the growth as a number and proposes a lookup built once.
    expect($section)->toContain('10 times more records means 100 times more work');
    expect($section)->toContain('build a lookup keyed by the matched value once');

    // It blocks like the other findings of the section, reads only the changed lines, and anchors to the search.
    expect($section)->toContain('Severity: **Moderate**, which blocks the merge as the other findings of this section do.');
    expect($section)->toContain('Only the lines the diff adds or changes are checked');

    // One finding per place, and the database cost stays with the database owners.
    expect($section)->toContain('never the cost of a database query or a measured run time');
    expect($section)->toContain('is never reported a second time as work that grows faster than the data');

    // The comparison inside the inner pass carries the finding, because a finding anchored to a loop is dropped by the `foreach` clause.
    expect($section)->toContain('anchored to the search, or to the comparison inside the inner pass of a nested pass, never to a loop');
    expect($section)->toContain('*A `foreach` is never a code-review finding* below drops a finding anchored to a loop');

    $foreachClause = packageSection(
        packageSource('rules/code-review/general.md'),
        '## A `foreach` is never a code-review finding',
        '## A review comment assigned to somebody else is left alone',
    );
    expect($foreachClause)->toContain('work that grows faster than the data stays a finding under the same section');
    expect($foreachClause)->toContain('to the search or to the comparison inside the inner pass');

    // The new no-double-report sentence yields to the owners of the line and names each of them, while this section still wins against Variable Ordering.
    expect($section)->toContain('when a line matches both, this section wins, because batching is the fix and reordering is not.');
    expect($section)->toContain('A line that **Per-row DB operations in loops**, the **N+1 queries** walk of `@rules/code-review/core-analysis.md`, ');
    expect($section)->toContain('**SQL query performance non-regression**, or one of the other three checks of this section already reports');
    expect($section)->toContain('is never reported a second time as work that grows faster than the data.');

    // The core-analysis walk names the fourth check, so the review actually reaches it.
    expect(packageSource('rules/code-review/core-analysis.md'))
        ->toContain('Apply the four checks in `@rules/code-review/general.md` *Bulk Data & Batch Processing (issue #223)*')
        ->toContain('and in-memory work that grows faster than the data');
});

test('a Laravel batch walk over a growing table continues from the last record (issue #696)', function (): void {
    $laravel = packageSection(
        packageSource('rules/laravel/laravel.md'),
        '- **Walk a table that grows with the data from the last processed record, never by offset.**',
        '- Prefer the smallest fitting column types.',
    );

    // One clear rule for the developer, covering the batch form and the lazy form in the same words.
    expect($laravel)->toContain('`chunk()` and `lazy()` ask the database to skip the rows already processed on every batch');
    expect($laravel)->toContain('`chunkById()` and `lazyById()` continue from the last processed `id`, so every batch costs the same');
    expect($laravel)->toContain('for a loop that only reads, and for a loop that writes to the table it reads');

    // The three limits, so the rule does not flag a small table or a walk that cannot continue from the last record.
    expect($laravel)->toContain('A table with a hard, small, fixed size keeps `chunk()` or `lazy()`.');
    expect($laravel)->toContain('Pass that column to `chunkById()` or `lazyById()`.');
    expect($laravel)->toContain('Its order is not by a unique, ordered value. A comment next to the call says why.');

    // The rule extends the existing guidance on reading large sets: the SQL rule and the review point at it, and no second copy exists.
    expect($laravel)->toContain('`@rules/sql/optimalize.md` *Bounded reads over unbounded materialisation*');
    expect(packageSource('rules/sql/optimalize.md'))->toContain('`@rules/laravel/laravel.md` *Database and Eloquent*');
});

test('the review reports a batch walk that skips rows over a growing table once per place (issue #696)', function (): void {
    $review = packageSection(
        packageSource('rules/code-review/general.md'),
        '- **Offset paging while writing to the set being read.**',
        '- **Per-item work in a loop that the platform can do in bulk**',
    );

    // A read-only walk is a Moderate finding of the same section, anchored to the call and never to a loop, on the changed lines only.
    expect($review)->toContain('**The same calls over a growing set that the loop only reads.**');
    expect($review)->toContain('The fix is `chunkById()` / `lazyById()` per `@rules/laravel/laravel.md` *Database and Eloquent*.');
    expect($review)->toContain('Severity: **Moderate**, which blocks the merge as the other findings of this section do.');
    expect($review)->toContain('anchored to the `chunk()` / `lazy()` call, never to a loop that consumes it');
    expect($review)->toContain('Only the lines the diff adds or changes are checked.');

    // The exclusions, and one finding per place: the write case stays the Critical finding.
    expect($review)->toContain('a set with a hard, small upper bound');
    expect($review)->toContain(
        'a walk that cannot continue from the last record because its order is not by a unique, ordered value, when a comment next to the call says why',
    );
    expect($review)->toContain(
        'a call whose loop writes to the set it reads, which the Critical finding above already reports, so the place gets one finding',
    );

    // The walk names the case, so the review reaches it.
    expect(packageSource('rules/code-review/core-analysis.md'))
        ->toContain('offset paging while writing to the set being read or over a growing set the loop only reads');
});

test('one offset-paging call has one owner across the review, the database report, and the latency lens (issue #696)', function (): void {
    $section = packageSection(
        packageSource('rules/code-review/general.md'),
        '## Bulk Data & Batch Processing (issue #223)',
        '## The author of the changes is the account that pushed the pull request',
    );

    // The gating no longer contradicts the check: the section owns the per-batch cost of the offset walk and nothing else of a database query.
    expect($section)->toContain(
        'and never the cost of a database query or a measured run time, except the offset paging of a `chunk()` / `lazy()` walk, '
        . 'which the offset-paging check above owns, also when the diff replaces `chunkById()` or `lazyById()` with it.',
    );

    // Each place that decides the cost of a query or the paging of a walk gives the same call to the same owner.
    $owners = [
        'rules/code-review/core-analysis.md' => 'The offset paging of a `chunk()` / `lazy()` walk stays with the Bulk data walk above, '
            . 'so that call gets one finding.',
        'commands/_shared/orchestration/specialized-reviews.inc' => 'rows examined (except the offset paging of a `chunk()` / `lazy()` walk, '
            . 'which the Bulk Data walk owns)',
        'skills/mysql-problem-solver/SKILL.md' => 'The report raises no item for the offset paging of a `chunk()` / `lazy()` walk, '
            . 'which the review reports as a finding (`@rules/code-review/general.md` *Bulk Data & Batch Processing (issue #223)*), '
            . 'and refers to that finding instead.',
    ];

    foreach ($owners as $path => $sentence) {
        expect(packageSource($path))->toContain($sentence);
    }

    // The latency lens already defers both dimensions, so it never reports the call either.
    expect(packageSource('skills/latency-critical-systems/SKILL.md'))
        ->toContain('offset paging over a growing or written set')
        ->toContain('rows examined');
});
