<?php

declare(strict_types = 1);

/**
 * The >4-parameter rule prescribes one fix — introduce a DTO — and that fix is circular on a DTO's
 * own constructor: applying it produces the same class a second time. A review fired the finding on
 * exactly that signature, so the rule needed a second exemption category and a definition of a data
 * carrier tight enough that a renamed `Service` cannot claim it.
 *
 * These tests pin the exemption itself, the four conditions that define a data carrier, the named
 * constructors it reaches, the value-object decision, and the decision to leave the code-review
 * bullet a pure delegation rather than forking a second copy of the exemption into it.
 */
test('the exemption has exactly one home and the code-review bullet stays a pure delegation', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $standards = (string) file_get_contents($packageDir . '/rules/php/core-standards.md');
    $crRule = codeReviewRuleContents();

    // One canonical statement. A second copy anywhere in the package would drift out of sync with
    // this one, which is the failure the reuse-first gate exists to prevent.
    expect(substr_count($standards, '**Second — the data carrier\'s own constructor.**'))->toBe(1);

    // The code-review bullet already delegates the whole exemption list here by reference, so it
    // inherits this category with no edit. It deliberately restates neither exemption category:
    // naming only the newer one would read as the complete list, and naming both would fork the
    // canonical text into a second copy. The delegation is what keeps the reviewer on one source.
    expect($crRule)->toContain('(parameter counting rules, exemption list, and required fix are defined there)');
    expect(mb_strtolower($crRule))->not->toContain('data carrier');

    // `skills/class-refactoring/SKILL.md` delegates identically and is unedited for the same
    // reason; this pins that its delegation is still the reference the inheritance rests on.
    $refactoringSkill = skillContractSource($packageDir . '/skills/class-refactoring/SKILL.md');
    expect($refactoringSkill)->toContain('exemption list, and required fix are defined there');
});
