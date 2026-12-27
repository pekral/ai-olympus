<?php

declare(strict_types = 1);

use Pekral\AiOlympus\Installer;
use Symfony\Component\Process\Process;
use Tests\Support\StderrCapture;

/**
 * @param list<array<string, mixed>> $entries
 */
function metricsWriteStore(string $path, array $entries): void
{
    $lines = array_map(static fn (array $entry): string => (string) json_encode($entry), $entries);
    file_put_contents($path, implode("\n", $lines) . "\n");
}

/**
 * @return array<string, mixed>
 */
function metricsEntry(string $initial, string $final, int $critical = 0, int $moderate = 0, int $rounds = 1): array
{
    return [
        'agent_dispatches' => 2,
        'escalated_dispatches' => 1,
        'final_tier' => $final,
        'findings' => ['critical' => $critical, 'moderate' => $moderate],
        'initial_tier' => $initial,
        'review_rounds' => $rounds,
        'status' => 'success',
        'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
    ];
}

function metricsReadReport(string $path, string $window = 'all'): string
{
    $binary = getenv('HOME') . '/.local/share/ai-olympus/bin/ai-agent-metrics';
    $process = new Process([$binary, 'orchestration', '--file', $path, '--last=' . $window]);
    $process->mustRun();

    return $process->getOutput();
}

/**
 * @param list<array<string, mixed>> $entries
 */
function metricsRenderReport(array $entries, string $window): string
{
    $path = tempnam(sys_get_temp_dir(), 'metrics');
    assert(is_string($path));

    try {
        metricsWriteStore($path, $entries);

        return metricsReadReport($path, $window);
    } finally {
        unlink($path);
    }
}

test('the store reads entries and skips lines that do not parse', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'metrics');
    assert(is_string($path));

    // A crash mid-append leaves a truncated line. One bad line must not make every later report
    // unreadable — the store is append-only operational data, not a transaction log.
    file_put_contents($path, implode("\n", [
        (string) json_encode(metricsEntry('FAST', 'FAST')),
        '{ truncated',
        '',
        '{"no_tier": true}',
        (string) json_encode(metricsEntry('STANDARD', 'STANDARD')),
    ]) . "\n");

    expect(metricsReadReport($path))->toContain('Runs                  2');

    unlink($path);
});

test('the store returns nothing for a missing file rather than failing', function (): void {
    expect(metricsReadReport('/nonexistent/metrics.jsonl'))->toContain('No runs recorded for all time.');
});

test('the store filters by the requested window', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'metrics');
    assert(is_string($path));

    $old = metricsEntry('FAST', 'FAST');
    $old['timestamp'] = gmdate('Y-m-d\TH:i:s\Z', time() - (30 * 86_400));

    metricsWriteStore($path, [$old, metricsEntry('STANDARD', 'STANDARD')]);

    expect(metricsReadReport($path, '7d'))->toContain('Runs                  1');
    expect(metricsReadReport($path))->toContain('Runs                  2');

    // An entry whose timestamp is missing or unparseable cannot be placed in a window, so a windowed
    // read excludes it rather than guessing that it is recent.
    $undated = metricsEntry('FAST', 'FAST');
    unset($undated['timestamp']);
    metricsWriteStore($path, [$undated]);
    expect(metricsReadReport($path, '1d'))->toContain('No runs recorded for the last 1 day(s).');
    expect(metricsReadReport($path))->toContain('Runs                  1');

    unlink($path);
});

test('the store resolves the override, HOME and USERPROFILE without reading the real user log', function (): void {
    $root = installerCreateProjectRoot();

    try {
        installerEnsureDirectory($root . '/.ai-olympus');
        metricsWriteStore($root . '/.ai-olympus/metrics.jsonl', [metricsEntry('FAST', 'FAST')]);
        metricsWriteStore($root . '/metrics.jsonl', [metricsEntry('STANDARD', 'CRITICAL')]);

        foreach ([
            [$root . '/', $root, '', 'CRITICAL              1'],
            ['', $root, '', 'FAST                  1'],
            ['', '', $root, 'FAST                  1'],
        ] as [$override, $home, $profile, $expected]) {
            $environment = ['AI_OLYMPUS_HOME' => $override, 'HOME' => $home, 'USERPROFILE' => $profile];
            $process = new Process([TEST_AI_TEAM_BINARY, 'olympus-stats'], env: $environment);
            $process->mustRun();
            expect($process->getOutput())->toContain($expected);
        }
    } finally {
        installerRemoveDirectory($root);
    }
});

test('the report answers the three questions a single run cannot', function (): void {
    // A FAST tier that keeps escalating is routing real work to the tier that skips the review; a
    // STANDARD tier whose reviews never find anything is paying for a pass that changes no outcome.
    $report = metricsRenderReport([
        metricsEntry('FAST', 'CRITICAL', critical: 1),
        metricsEntry('FAST', 'FAST', rounds: 0),
        metricsEntry('STANDARD', 'STANDARD'),
    ], '7d');

    expect($report)->toContain('Runs                  3');
    expect($report)->toContain('FAST                  1');
    expect($report)->toContain('CRITICAL              1');
    expect($report)->toContain('Agent dispatches      6');
    expect($report)->toContain('Escalated dispatches  3');
    expect($report)->toContain('FAST escalations      1 / 2');
    expect($report)->toContain('Review zero-findings  1 / 2');
});

test('the report never prints a fabricated token average', function (): void {
    // No runtime here reports token usage reliably. An absent number is honest; an estimated one is
    // a measurement nobody made.
    expect(metricsRenderReport([metricsEntry('FAST', 'FAST')], 'all'))
        ->toContain('Tokens                not reported by this runtime');

    $withTokens = metricsEntry('STANDARD', 'STANDARD');
    $withTokens['input_tokens'] = 1_000;
    $withTokens['output_tokens'] = 500;

    expect(metricsRenderReport([$withTokens], 'all'))
        ->toContain('Avg tokens per run    1500 (over 1 run(s) that reported)');
});

test('the report degrades rather than failing on absent or malformed fields', function (): void {
    $sparse = ['final_tier' => 'FAST', 'initial_tier' => 'STANDARD', 'findings' => 'not-an-array', 'agent_dispatches' => 'many'];

    $report = metricsRenderReport([$sparse], 'all');

    // The same malformed `findings` reaching the zero-findings signal (the entry was reviewed) must
    // count as no findings rather than crashing the whole report.
    $reviewed = $sparse;
    $reviewed['review_rounds'] = 1;
    expect(metricsRenderReport([$reviewed], 'all'))->toContain('Review zero-findings  1 / 1');

    expect($report)->toContain('Runs                  1');
    expect($report)->toContain('Agent dispatches      0');
    // Nothing started FAST and nothing was reviewed, so both derived signals say so explicitly
    // rather than printing a ratio out of zero.
    expect($report)->toContain('FAST escalations      no FAST runs recorded');
    expect($report)->toContain('Review zero-findings  no reviewed runs recorded');
});

test('the report sums every context and graph counter the recorder writes (issue #195)', function (string $expectedLine): void {
    $counters = [
        'context_gate_executed' => 3,
        'context_requested' => 2,
        'context_skipped' => 1,
        'sources_searched' => 4,
        'items_returned' => 5,
        'estimated_tokens_returned' => 548,
        'items_inspected' => 6,
        'context_cache_hits' => 1,
        'context_cache_misses' => 2,
        'retrieval_seconds' => 23,
        'graph_hits' => 1,
        'graph_misses' => 2,
        'items_from_graph' => 3,
        'items_from_search' => 4,
        'files_avoided' => 7,
    ];
    $entries = [
        array_merge(metricsEntry('STANDARD', 'STANDARD'), $counters),
        array_merge(metricsEntry('CRITICAL', 'CRITICAL'), $counters),
    ];

    $report = metricsRenderReport($entries, 'all');

    expect($report)->toContain($expectedLine . PHP_EOL);
})->with([
    'context cache hits' => ['Context cache hits    2'],
    'context cache misses' => ['Context cache misses  4'],
    'context gate runs' => ['Context gate runs     6'],
    'context requested' => ['Context requested     4'],
    'context skipped' => ['Context skipped       2'],
    'estimated tokens returned' => ['Est. tokens returned  1096'],
    'files avoided' => ['Files avoided         14'],
    'graph hits' => ['Graph hits            2'],
    'graph misses' => ['Graph misses          4'],
    'items from graph' => ['Items from graph      6'],
    'items from search' => ['Items from search     8'],
    'items inspected' => ['Items inspected       12'],
    'items returned' => ['Items returned        10'],
    'retrieval seconds' => ['Retrieval seconds     46'],
    'sources searched' => ['Sources searched      8'],
]);

test('the report says a counter was not recorded instead of printing zero for older entries (issue #195)', function (): void {
    $older = metricsEntry('FAST', 'FAST');
    $malformed = metricsEntry('FAST', 'FAST');
    $malformed['graph_hits'] = 'many';
    $newer = metricsEntry('STANDARD', 'STANDARD');
    $newer['graph_hits'] = 0;
    $newer['context_gate_executed'] = 2;

    $olderOnly = metricsRenderReport([$older, $malformed], 'all');
    $mixed = metricsRenderReport([$older, $malformed, $newer], 'all');

    expect($olderOnly)->toContain('Context gate runs     not recorded' . PHP_EOL)
        ->and($olderOnly)->toContain('Graph hits            not recorded' . PHP_EOL)
        ->and($olderOnly)->toContain('Files avoided         not recorded' . PHP_EOL)
        ->and($mixed)->toContain('Context gate runs     2' . PHP_EOL)
        ->and($mixed)->toContain('Graph hits            0' . PHP_EOL)
        ->and($mixed)->toContain('Retrieval seconds     not recorded' . PHP_EOL);
});

test('the report sums every review-loop counter the recorder writes and counts the loop results', function (string $expectedLine): void {
    $review = [
        'iterations' => 2,
        'new_per_iteration' => [2, 1],
        'new' => 3,
        'confirmed' => 2,
        'resolved' => 1,
        'dismissed' => 4,
        'reopened' => 5,
        'deferred' => 6,
        'needs_verification' => 7,
        'remaining_blocking' => 8,
        'result' => 'converged',
        'escalation_reason' => null,
    ];
    $escalated = array_merge($review, ['result' => 'escalated', 'escalation_reason' => 'cap-reached-hard-blockers']);
    $entries = [
        array_merge(metricsEntry('STANDARD', 'STANDARD'), ['review' => $review]),
        array_merge(metricsEntry('CRITICAL', 'CRITICAL'), ['review' => $escalated]),
        metricsEntry('FAST', 'FAST'),
    ];

    expect(metricsRenderReport($entries, 'all'))->toContain($expectedLine . PHP_EOL);
})->with([
    'blocking remaining' => ['Blocking remaining    16'],
    'findings confirmed' => ['Findings confirmed    4'],
    'findings deferred' => ['Findings deferred     12'],
    'findings dismissed' => ['Findings dismissed    8'],
    'findings new' => ['Findings new          6'],
    'findings reopened' => ['Findings reopened     10'],
    'findings resolved' => ['Findings resolved     2'],
    'findings unverified' => ['Findings unverified   14'],
    'loop iterations' => ['Loop iterations       4'],
    'loops converged' => ['Loops converged       1 / 2'],
    'loops escalated' => ['Loops escalated       1 / 2'],
]);

test('the report says the review-loop counters were not recorded for entries without a review', function (): void {
    $malformed = metricsEntry('FAST', 'FAST');
    $malformed['review'] = 'broken';

    $report = metricsRenderReport([metricsEntry('FAST', 'FAST'), $malformed], 'all');

    expect($report)->toContain('Loop iterations       not recorded' . PHP_EOL)
        ->and($report)->toContain('Blocking remaining    not recorded' . PHP_EOL)
        ->and($report)->toContain('Loops converged       no review loops recorded' . PHP_EOL)
        ->and($report)->toContain('Loops escalated       no review loops recorded' . PHP_EOL);
});

test('an empty store reports the window rather than an empty table', function (): void {
    expect(metricsRenderReport([], '7d'))->toBe('No runs recorded for the last 7 day(s).' . PHP_EOL);
});

test('the stats command summarises the store for the requested window', function (): void {
    $home = getenv('AI_OLYMPUS_HOME');
    $directory = sys_get_temp_dir() . '/olympus-stats-' . uniqid();
    mkdir($directory, 0o777, recursive: true);
    metricsWriteStore($directory . '/metrics.jsonl', [metricsEntry('FAST', 'STANDARD')]);

    try {
        putenv('AI_OLYMPUS_HOME=' . $directory);

        ob_start();
        $exitCode = Installer::run(['ai-olympus', 'stats', '--last=7d']);
        $output = (string) ob_get_clean();

        expect($exitCode)->toBe(0);
        expect($output)->toContain('Runs                  1');
        expect($output)->toContain('FAST escalations      1 / 1');

        ob_start();
        $allTime = Installer::run(['ai-olympus', 'stats', '--last=all']);
        $allOutput = (string) ob_get_clean();

        expect($allTime)->toBe(0);
        expect($allOutput)->toContain('Runs                  1');

        // No --last at all is the same as all time, so the command is useful with no arguments.
        ob_start();
        $bare = Installer::run(['ai-olympus', 'stats']);
        ob_get_clean();
        expect($bare)->toBe(0);
    } finally {
        putenv($home === false ? 'AI_OLYMPUS_HOME' : 'AI_OLYMPUS_HOME=' . $home);
        @unlink($directory . '/metrics.jsonl');
        @rmdir($directory);
    }
});

test('the stats command rejects a malformed window instead of guessing one', function (): void {
    $home = getenv('AI_OLYMPUS_HOME');

    try {
        putenv('AI_OLYMPUS_HOME=' . sys_get_temp_dir());

        ob_start();
        [$exitCode, $stderr] = StderrCapture::run(static fn (): int => Installer::run(['ai-olympus', 'stats', '--last=lately']));
        ob_get_clean();

        expect($exitCode)->toBe(1);
        expect($stderr)->toContain('--last takes a number of days');
    } finally {
        putenv($home === false ? 'AI_OLYMPUS_HOME' : 'AI_OLYMPUS_HOME=' . $home);
    }
});

test('the stats command reports an unresolvable home rather than writing into the project', function (): void {
    $home = getenv('HOME');
    $profile = getenv('USERPROFILE');
    $override = getenv('AI_OLYMPUS_HOME');

    try {
        putenv('AI_OLYMPUS_HOME');
        putenv('HOME=');
        putenv('USERPROFILE=');

        ob_start();
        [$exitCode, $stderr] = StderrCapture::run(static fn (): int => Installer::run(['ai-olympus', 'stats'], TEST_AI_TEAM_BINARY));
        ob_get_clean();

        expect($exitCode)->toBe(1);
        expect($stderr)->toContain('Cannot resolve a home directory');
    } finally {
        putenv($home === false ? 'HOME' : 'HOME=' . $home);
        putenv($profile === false ? 'USERPROFILE' : 'USERPROFILE=' . $profile);
        putenv($override === false ? 'AI_OLYMPUS_HOME' : 'AI_OLYMPUS_HOME=' . $override);
    }
});

test('the help text advertises the stats command', function (): void {
    ob_start();
    $exitCode = Installer::run(['ai-olympus']);
    $output = (string) ob_get_clean();

    expect($exitCode)->toBe(0);
    expect($output)->toContain('composer olympus -- stats [--last=7d|30d|all]');
    expect($output)->toContain('Summarise local orchestration metrics');
});

test('stats reports an individual agent run in the console without mixing routing entries', function (): void {
    $home = getenv('AI_OLYMPUS_HOME');
    $directory = sys_get_temp_dir() . '/olympus-run-' . uniqid();
    mkdir($directory, 0o700);
    $path = $directory . '/metrics.jsonl';
    metricsWriteStore($path, [metricsEntry('FAST', 'FAST')]);
    $event = '{"kind":"agent-v1","run":"demo","id":"a","agent":"raphael","model":"small","phase":"qa",'
        . '"iteration":1,"attempt":1,"start":1,"end":10,"outcome":"passed"}';
    file_put_contents($path, PHP_EOL . $event . PHP_EOL, FILE_APPEND);

    try {
        putenv('AI_OLYMPUS_HOME=' . $directory);
        ob_start();
        $code = Installer::run(['ai-olympus', 'stats', '--run=demo']);
        $text = (string) ob_get_clean();

        expect($code)->toBe(0);
        expect($text)->toContain('raphael', 'Wall time (ms)   9');
        expect(metricsReadReport($path))->toContain('Runs                  1');
    } finally {
        putenv($home === false ? 'AI_OLYMPUS_HOME' : 'AI_OLYMPUS_HOME=' . $home);
        unlink($path);
        rmdir($directory);
    }
});
