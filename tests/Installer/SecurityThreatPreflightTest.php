<?php

declare(strict_types = 1);

test('security threat preflight contracts keep Splinter independent and public output safe', function (): void {
    $root = dirname(__DIR__, 2);
    $workflow = (string) file_get_contents($root . '/commands/_shared/krang-workflow.inc');
    $splinter = (string) file_get_contents($root . '/agents/splinter.md');

    expect($workflow)->toContain('Security-control threat preflight')
        ->and($workflow)->toContain('does not replace the mandatory normal `splinter` view')
        ->and($splinter)->toContain('safe invariants and implementation/proof pointers')
        ->and($splinter)->toContain('Never publish, merge, or ask Leonardo to perform this work');
});
