<?php

declare(strict_types = 1);

/**
 * A bug fix starts from evidence: one command that fails on the symptom, built before any search for
 * the cause. `skills/resolve-issue/references/bug-diagnosis.md` owns the six-step procedure, and the
 * skill body, the TDD skill, and the self-check point to it. These pins fix the owner, the fixed
 * order, and the one gate that keeps a temporary debug tag out of the pull request.
 */
test('the diagnosis reference owns the six steps in fixed order', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $reference = (string) file_get_contents($packageDir . '/skills/resolve-issue/references/bug-diagnosis.md');

    $headings = [
        '## 1. Feedback loop first',
        '## 2. Minimisation',
        '## 3. Hypotheses',
        '## 4. Instrumentation',
        '## 5. Fix and regression test',
        '## 6. Cleanup',
    ];

    $offsets = array_map(static fn (string $heading): int|false => strpos($reference, $heading), $headings);

    expect($offsets)->each->not->toBeFalse();
    expect($offsets)->toBe(array_values(array_unique($offsets)));
    expect($offsets)->toBe((static function () use ($offsets): array {
        $sorted = $offsets;
        sort($sorted);

        return $sorted;
    })());
});
