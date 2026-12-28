<?php

declare(strict_types = 1);

test('test-assignment runs the assignment test through krang, donatello, raphael, and april', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $command = (string) file_get_contents($packageDir . '/commands/test-assignment.md');
    $skill = (string) file_get_contents($packageDir . '/commands/_shared/orchestration/test-assignment.inc');
    $krang = (string) file_get_contents($packageDir . '/commands/_shared/krang-workflow.inc');
    $april = (string) file_get_contents($packageDir . '/agents/april.md');
    $raphael = (string) file_get_contents($packageDir . '/agents/raphael.md');

    expect($command)->toContain('$ARGUMENTS')
        ->and($command)->toContain('`commands/_shared/orchestration/test-assignment.inc`')
        ->and($command)->toContain('`report` (the default) or `fix`')
        ->and($command)->toContain('Never merge.')
        ->and($command)->toContain('$test-assignment');

    $assignmentSkill = (string) file_get_contents($packageDir . '/skills/test-assignment/SKILL.md');

    expect($assignmentSkill)->toContain('### 2. Map every input that reaches the changed behaviour')
        ->and($assignmentSkill)->toContain('Use real data only')
        ->and($skill)->toContain('apply the input map and test matrix in `@skills/test-assignment/SKILL.md`')
        ->and($skill)->toContain('It sends the same request set to the base branch.')
        ->and($skill)->toContain('dispatch `april` in *Test report mode*')
        ->and($skill)->toContain('continue with `commands/_shared/orchestration/verify-merge-readiness.inc` from its step 2');

    expect($krang)->toContain('## Test mode — `/test-assignment`')
        ->and($krang)->toContain('`Test report done`');
    expect($april)->toContain('## Test report mode')
        ->and($april)->toContain('~/.local/bin/ai-team github-comment <skills> <PR> - test-report');
    expect($raphael)->toContain('when the dispatch asks for a base-branch comparison (`@skills/test-assignment/SKILL.md`)');
});
