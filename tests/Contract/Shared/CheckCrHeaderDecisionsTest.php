<?php

declare(strict_types = 1);

use Symfony\Component\Process\Process;

dataset('review bodies whose decision record is refused', [
    'a decision digest in the wrong shape' => [
        "**Review decisions:** not-a-digest\n\n## TL;DR\n- changed one line\n",
        'Review decisions: the decision digest is malformed or repeated',
    ],
    'a tracked security gap row in the wrong shape' => [
        "\n## TL;DR\n- changed one line\n\n## Tracked security gaps\n\n1. the sort parameter reaches the query\n",
        'Tracked security gaps: each row carries the original severity and a fix URL only',
    ],
]);

test('the header check still refuses a broken decision record', function (string $tail, string $problem): void {
    $packageDir = dirname(__DIR__, 3);
    $body = "**Status:** needs-fix\n**Counts:** Critical 0 · Moderate 0\n"
        . "**Merge verdict:** yes — assignment met: yes · open Critical: 0\n"
        . "**Security assessment:** untrusted data: none · public exposure: none · regression test: not required · automatic rule: not applicable\n"
        . "**Reviewed revision:** 0123456789abcdef\n"
        . $tail;

    $process = new Process(['bash', $packageDir . '/skills/_shared/check-cr-header.sh', '--file', '-'], $packageDir, input: $body);
    $process->run();

    expect($process->getExitCode())->toBe(3)
        ->and($process->getOutput())->toContain($problem);
})->with('review bodies whose decision record is refused');
