<?php

declare(strict_types = 1);

test('the interactive testing skill sends the agent to the input probing reference and reports a row for each input', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $skill = skillContractSource($packageDir . '/skills/interactive-testing/SKILL.md');

    expect($packageDir . '/skills/interactive-testing/references/input-probing.md')->toBeFile()
        ->and($skill)->toContain('3. Probe every input the exercised pages expose, as `@skills/interactive-testing/references/input-probing.md` states')
        ->and($skill)->toContain('Build an inventory of every input and give each input a row in the report.')
        ->and($skill)->toContain('Each input ends as `protected`, `vulnerable`, or `not checked`, with evidence or a reason.')
        ->and($skill)->toContain('A `vulnerable` input is a candidate, and the next items apply to it.')
        ->and($skill)->toContain('client-side validation alone counts as unprotected')
        ->and($skill)->toContain('- **Input probing:** one row for each input of the inventory')
        ->and($skill)->toContain('an input that is `vulnerable`, a candidate that still needs validation')
        ->and($skill)->toContain(
            '- Every input of the exercised pages has a row in the inventory and a result of `protected`, `vulnerable`, or `not checked`',
        );
});
