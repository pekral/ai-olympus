<?php

declare(strict_types = 1);

test('the always-on general rule owns the verified-statements contract for every output', function (): void {
    $rule = (string) file_get_contents(dirname(__DIR__, 2) . '/rules/general/general.md');

    expect(substr_count($rule, '## Verified statements only'))->toBe(1);
    expect($rule)->toContain('Every output an agent produces states verified facts only.');
    expect($rule)->toContain('**Verified means observed in this run.**');
    expect($rule)->toContain('**Never publish an estimate, an assumption, or a hypothesis.**');
    expect($rule)->toContain('A projection is an estimate too');
    expect($rule)->toContain('**Verify the open point, or report it as not verified.**');
    expect($rule)->toContain('A not-verified point never carries a guessed answer.');
    expect($rule)->toContain('**A choice made without a fact is an open decision.**');
    expect($rule)->toContain('**Verify a claim from another source again, or attribute it.**');
    expect($rule)->toContain('**Report a step that did not run as not done.**');

    // The contract binds every run only while the rule stays always-on.
    expect(ruleExtensionFrontmatter(dirname(__DIR__, 2) . '/rules/general/general.md'))->not->toMatch('/^paths:/m');
});

test('no rule, skill, agent, or command asks an output for a confidence slot, an assumption, or an estimate', function (): void {
    // Each phrase is an output slot the verified-statements contract removed. A new template or
    // skill that reintroduces one would ask the agent for exactly the guess the contract forbids.
    $forbidden = [
        '**Confidence**',
        'Confidence:',
        '| Confidence |',
        'confidence **',
        'Confidence of match',
        'Certainty level',
        'Probable Root Cause',
        'Most probable cause',
        'Assumption:',
        'state the assumption',
        'states the assumption',
        'state assumptions',
        'scheduling assumption',
        'important assumptions',
        'material assumptions',
        'Assumptions and gaps',
        '~tokens',
        '~Tokens',
        'estimated duration',
        'Expected impact',
        'expected impact',
    ];

    $violations = [];

    foreach (packageTextFiles() as $relativePath => $contents) {
        if (preg_match('#^(rules|skills|agents|commands)/.*\.md$#', $relativePath) !== 1) {
            continue;
        }

        foreach ($forbidden as $phrase) {
            if (str_contains($contents, $phrase)) {
                $violations[] = $relativePath . ' :: ' . $phrase;
            }
        }
    }

    expect($violations)->toBe([]);
});
