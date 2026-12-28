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

    $process = new Process([getenv('HOME') . '/.local/bin/ai-review-engine', 'check-header', '--file', '-'], $packageDir, input: $body);
    $process->run();

    expect($process->getExitCode())->toBe(3)
        ->and($process->getOutput())->toContain($problem);
})->with('review bodies whose decision record is refused');

dataset('review bodies with tracked-old: outside a decision record', [
    'a blocking count above the total beside the row' => [
        "**Security findings:** 0 total · 1 blocking\n\n## Known points\n\n"
            . "1. A known finding\n   **Linked issue:** https://github.com/o/r/issues/tracked-old:1\n",
        ['Security findings: the blocking count exceeds the total'],
    ],
    'a Known points row indented with a tab' => [
        "\n## Known points\n\n1. A known finding\n\t**Linked issue:** https://github.com/o/r/issues/tracked-old:1\n",
        ['Security findings: show a total and a blocking count for the review decisions'],
    ],
    'a Known points row whose URL holds tracked-old:' => [
        "\n## Known points\n\n1. A known finding\n   **Linked issue:** https://github.com/o/r/issues/tracked-old:1\n",
        ['Security findings: show a total and a blocking count for the review decisions'],
    ],
    'a Known points row with tracked-old: in the query of its URL' => [
        "\n## Known points\n\n1. A known finding\n   **Linked issue:** https://example.com/a?b=tracked-old:x\n",
        ['Security findings: show a total and a blocking count for the review decisions'],
    ],
    'a security known point whose URL holds tracked-old:' => [
        "\n## Known points\n\n1. **Security point** — **Linked issue:** https://github.com/o/r/issues/tracked-old:1\n",
        [
            'Known points: a security known point carries only its link: <n>. **Security point** — **Linked issue:** <URL>',
            'Security findings: show a total and a blocking count for the review decisions',
        ],
    ],
    'the literal in upper case' => [
        "\n## Known points\n\n1. A known finding\n   **Linked issue:** https://github.com/o/r/issues/TRACKED-OLD:1\n",
        [],
    ],
    'the row inside a fence' => [
        "\n## Known points\n\n```text\n   **Linked issue:** https://github.com/o/r/issues/tracked-old:1\n```\n",
        [],
    ],
    'the row outside the Known points section' => [
        "\n## Other\n\n1. A known finding\n   **Linked issue:** https://github.com/o/r/issues/tracked-old:1\n",
        [],
    ],
    'the row with a carriage return' => [
        "\n## Known points\n\n1. A known finding\n   **Linked issue:** https://github.com/o/r/issues/tracked-old:1\r\n",
        [],
    ],
    'tracked-old: in prose only' => ["\n## TL;DR\n- the prose names tracked-old: only\n", []],
    'well-formed security counts beside the row' => [
        "**Security findings:** 1 total · 0 blocking\n\n## Known points\n\n"
            . "1. A known finding\n   **Linked issue:** https://github.com/o/r/issues/tracked-old:1\n",
        [],
    ],
]);

test('a Known points row that holds tracked-old: needs the security counts as before', function (string $tail, array $problems): void {
    $packageDir = dirname(__DIR__, 3);
    $body = "**Status:** needs-fix\n**Counts:** Critical 0 · Moderate 0\n"
        . "**Merge verdict:** yes — assignment met: yes · open Critical: 0\n"
        . "**Security assessment:** untrusted data: none · public exposure: none · regression test: not required · automatic rule: not applicable\n"
        . "**Reviewed revision:** 0123456789abcdef\n"
        . $tail;

    $process = new Process([getenv('HOME') . '/.local/bin/ai-review-engine', 'check-header', '--file', '-'], $packageDir, input: $body);
    $process->run();

    expect($process->getExitCode())->toBe($problems === [] ? 0 : 3)
        ->and(json_decode($process->getOutput(), associative: true, flags: JSON_THROW_ON_ERROR))
        ->toBe(['valid' => $problems === [], 'problems' => $problems]);
})->with('review bodies with tracked-old: outside a decision record');
