<?php

declare(strict_types = 1);

test('a run keeps a bounded current snapshot and readable full handoff archive (issue #724)', function (): void {
    $root = dirname(__DIR__, 2);
    $workflow = (string) file_get_contents($root . '/commands/_shared/krang-workflow.inc');
    $rule = (string) file_get_contents($root . '/rules/compound-engineering/orchestration.md');

    expect($rule)->toContain('## Bounded current brief and full archive (issue #724)')
        ->and($rule)->toContain('current open findings')
        ->and($rule)->toContain('current owner decisions')
        ->and($rule)->toContain('one bounded latest-verdict row per fixed `role:mode` key')
        ->and($rule)->toContain('never with review rounds')
        ->and($workflow)->toContain('ARCHIVE="${BRIEF%.md}.archive.md"')
        ->and($workflow)->toContain('The snapshot therefore stays bounded by current state while the archive remains readable.')
        ->and($workflow)->toContain('rm -f "$BRIEF" "${BRIEF%.md}.archive.md"');
});

test('specialists preserve full handoffs in the archive and krang alone updates the snapshot (issue #724)', function (): void {
    $root = dirname(__DIR__, 2);
    $agents = ['april', 'baxter', 'bebop', 'casey', 'donatello', 'leonardo', 'michelangelo', 'raphael', 'rocksteady', 'shredder', 'splinter'];

    foreach ($agents as $agent) {
        $source = (string) file_get_contents($root . '/agents/' . $agent . '.md');

        expect($source)->toContain('${BRIEF%.md}.archive.md')
            ->and($source)->toContain('$BRIEF.lock');
    }

    expect((string) file_get_contents($root . '/commands/_shared/krang-workflow.inc'))
        ->toContain('`krang` alone refreshes the managed snapshot of `$BRIEF`')
        ->toContain('then refresh `$BRIEF` before you read the round\'s findings');
});

test('archive lifecycle follows the same stale recovery and cleanup ownership gate as the brief (issue #724)', function (): void {
    $root = dirname(__DIR__, 2);
    $recovery = (string) file_get_contents($root . '/commands/_shared/orchestration/stale-run-recovery.inc');
    $workflow = (string) file_get_contents($root . '/commands/_shared/krang-workflow.inc');

    expect($recovery)->toContain('delete the current brief and its `${BRIEF%.md}.archive.md` history together')
        ->and($recovery)->toContain('Atomic, PID-first brief and archive creation')
        ->and($recovery)->toContain('Create them only once the probe above has cleared the path')
        ->and($workflow)->toContain('only when that value equals this instance\'s `$PPID`')
        ->and($workflow)->toContain('its `.archive.md` history');
});

test('context packing and cache helpers remain outside the bounded-brief change (issue #724)', function (): void {
    $root = dirname(__DIR__, 2);
    $snapshot = (string) file_get_contents($root . '/commands/_shared/brief-snapshot.sh');

    expect(file_get_contents($root . '/commands/_shared/pack-context.sh'))->not->toBeFalse()
        ->and(file_get_contents($root . '/commands/_shared/gate-context.sh'))->not->toBeFalse()
        ->and($snapshot)->toContain('ASSIGNMENT-724')
        ->and($snapshot)->toContain('R1-BEBOP-BODY')
        ->and($snapshot)->toContain('R2-BEBOP-BODY')
        ->and($snapshot)->toContain('brief-snapshot.sh: self-test passed');
});
