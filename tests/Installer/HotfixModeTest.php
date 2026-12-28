<?php

declare(strict_types = 1);

/**
 * A production outage is the one situation where a review round costs more than it buys. HOTFIX is
 * the package's only path that shortens a review, so the tests below pin both halves of the trade:
 * what the mode actually waives, and the boundaries that stop it becoming a way to merge anything
 * unreviewed — a human declares it, security is never narrowed, and the build still has to pass.
 */
test('the executors carry the mode: implementer, review loop, and route plan', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $gates = (string) file_get_contents($packageDir . '/skills/resolve-issue/references/quality-gates.md');
    $loop = (string) file_get_contents($packageDir . '/commands/_shared/orchestration/review-review-loop-scope.inc');
    $planner = verifiedRouteScenarios();
    $krang = (string) file_get_contents($packageDir . '/commands/_shared/krang-workflow.inc');
    $leonardo = packageSource('agents/leonardo.md');

    // One home for every gate behaviour both skills share. Knowing the bug is gone survives there;
    // the committed test is what becomes optional.
    expect($gates)->toContain('## HOTFIX — what the mode relaxes here');
    expect($gates)->toContain('**Step 3 does not block.**');
    expect($gates)->toContain('**The reproduction stays; the committed test becomes optional.**');

    expect($loop)->toContain('#### HOTFIX runs (the caller declared a production emergency)');
    expect($loop)->toContain('**Never infer the mode.**');

    // The mode travels in the deterministic plan, so a dispatch can neither forget nor invent it.
    expect($planner)->toContain('--hotfix');
    expect($planner)->toContain('review_hotfix');
    expect($krang)->toContain('**A declared HOTFIX is passed to the planner, never applied by hand.**');
    expect($leonardo)->toContain('**When the dispatch carries `review_hotfix`**');
});

/**
 * One label per planned stage — `role:mode` for an LLM dispatch, the bare type for a deterministic
 * one — so a plan can be compared against another plan by what it actually routes.
 *
 * @return list<string>
 */
function hotfixPlanStageLabels(string $json): array
{
    $labels = [];

    foreach ((array) decodedJsonField($json, 'stages') as $stage) {
        $stage = (array) $stage;
        $role = $stage['role'] ?? null;
        $mode = $stage['mode'] ?? null;
        $type = $stage['type'];

        $labels[] = is_string($role) && is_string($mode)
            ? $role . ':' . $mode
            : (is_string($type) ? $type : '');
    }

    return $labels;
}

function hotfixPlanJson(string $args): string
{
    return nativeRoutePlan($args);
}

test('the route planner narrows the review without removing it and never moves the tier', function (): void {
    $hotfix = hotfixPlanJson('--tier STANDARD --hotfix');
    $ordinary = hotfixPlanJson('--tier STANDARD');

    expect(decodedJsonField($hotfix, 'hotfix'))->toBeTrue();
    expect(decodedJsonField($ordinary, 'hotfix'))->toBeFalse();

    // Same stages, one narrowed mode — a plan that dropped the reviewer would ship an unreviewed
    // emergency change, which is the opposite of the trade the mode makes.
    $expected = [];

    foreach (hotfixPlanStageLabels($ordinary) as $label) {
        $expected[] = $label === 'leonardo:review' ? 'leonardo:review_hotfix' : $label;
    }

    expect(hotfixPlanStageLabels($hotfix))->toBe($expected);
});

test('a hotfix on a sensitive area still buys every stage the tier would buy', function (): void {
    $critical = hotfixPlanJson('--tier CRITICAL --hotfix');

    expect(decodedJsonField($critical, 'tier'))->toBe('CRITICAL');
    expect(hotfixPlanStageLabels($critical))->toContain('deterministic_validation');
    expect(hotfixPlanStageLabels($critical))->toContain('leonardo:review_hotfix');
});
