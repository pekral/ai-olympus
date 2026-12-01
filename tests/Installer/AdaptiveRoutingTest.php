<?php

declare(strict_types = 1);

// Adaptive routing: a deterministic classifier decides how much pipeline a task gets, the
// implementer and the reviewer default to sonnet, and the duplicate pre-PR LLM review is gone.
//
// Per the project's test-isolation rule a Pest test cannot exec a real .sh, so the classifier's
// behavioural proof lives in its own `--self-test` (the precedent is
// `skills/_shared/assert-current-repo.sh`) and the guards below pin the scenarios that self-test
// is required to cover, plus the wiring that makes the verdict actually change what a run does.

test('the deterministic risk classifier is shipped and executable', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $script = $packageDir . '/commands/_shared/classify-risk.sh';

    expect(is_file($script))->toBeTrue();
    expect(is_executable($script))->toBeTrue();

    $content = (string) file_get_contents($script);
    expect($content)->toStartWith('#!/usr/bin/env bash');
    expect($content)->toContain('set -euo pipefail');
    expect($content)->toContain('--self-test');
});

test('the classifier emits a tier, a score, and one attributable signal per point', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $content = (string) file_get_contents($packageDir . '/commands/_shared/classify-risk.sh');

    // The whole point of a deterministic router over an LLM one is that the verdict can be argued
    // with. A tier with no printed reason is as unauditable as a model's opinion.
    foreach (['printf \'tier=%s', 'printf \'score=%s', 'printf \'basis=%s', 'printf \'forced=%s', 'printf \'floor=%s'] as $line) {
        expect($content)->toContain($line);
    }

    expect($content)->toContain('signal=${sign}${delta}|${name}|${evidence}');
});

test('classifier self-test covers every routing scenario the contract names', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $content = (string) file_get_contents($packageDir . '/commands/_shared/classify-risk.sh');

    // One label per required scenario. Without the self-test actually asserting these, a mutation
    // to a single regex silently re-routes a whole class of change and nothing notices.
    $scenarios = [
        'README typo is FAST',
        'tests-only change is FAST',
        'small fix with its test is FAST',
        'ordinary feature is STANDARD',
        'authorization middleware is CRITICAL',
        'a migration is CRITICAL',
        'a payment path is CRITICAL',
        'grown diff re-classifies to CRITICAL',
        'floor is never lowered by a later small diff',
        '--thorough forces the full pipeline',
        '--fast is refused on an auth change',
        'assignment text alone can force CRITICAL',
    ];

    foreach ($scenarios as $label) {
        expect($content)->toContain('\'' . $label . '\'');
    }
});

test('quoted text and a class only named for a migration force no tier', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $content = (string) file_get_contents($packageDir . '/commands/_shared/classify-risk.sh');

    // The assignment mode reads prose without its quoted and example parts, and the diff mode
    // reads the migration signal on the path. The false positives of #564 and #414 stay pinned,
    // and so do the true positives that must still force CRITICAL.
    expect($content)->toContain('haystack="$(assignment_prose "$assignment_text")"');
    expect($content)->toContain('[[ "$basis" == "diff" ]] && data_re="$DATA_PATH_RE"');
    expect($content)->toContain('MR_DATA_RE="$DATA_PATH_RE"');

    foreach ([
        'an auth word inside a fenced code block forces nothing',
        'a tilde fence hides its words as well',
        'an auth word inside inline code forces nothing',
        'an admin word inside a block quote forces nothing',
        'an auth word on an example line forces nothing',
        'an auth word under an example heading forces nothing',
        'an assignment with only quoted sensitive words is not CRITICAL',
        'prose after a closed fence still forces auth',
        'a heading ends the example section',
        'a migration named in prose still forces data',
        'a class named Migration outside the migration paths forces nothing',
        'a timestamped migration file outside a migrations directory forces data',
        'a file in a migration directory forces data',
        'an unclosed fence hides nothing',
        'inline code that names code still forces auth',
        'a deeper heading ends an example section',
        'a Doctrine migration directory forces data',
        'a compound migration directory forces data',
        'a git-quoted migration path forces data',
        'an empty down() outside a migration path is no signal',
        'an empty down() in a timestamped migration file is a signal',
        'a destructive Doctrine migration is a signal',
    ] as $label) {
        expect($content)->toContain('\'' . $label . '\'');
    }
});

test('a sensitive area forces CRITICAL and a lower override is refused, not applied', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $content = (string) file_get_contents($packageDir . '/commands/_shared/classify-risk.sh');

    // A force an override can silence is not a force — it would let `--fast` route an
    // authorization change past every reviewer the tier exists to summon.
    expect($content)->toContain('override_refused="$(tier_name "$override_rank")"');
    expect($content)->toContain('\'a refused override is recorded\'');
    expect($content)->toContain('forced=\'auth-security-secrets\'');
    expect($content)->toContain('forced=\'migrations-data-loss\'');
    expect($content)->toContain('forced=\'payments-billing\'');
    expect($content)->toContain('forced=\'project-critical-path\'');

    foreach ([
        'a project critical path is CRITICAL',
        'the working tree cannot remove a project critical path',
        'an invalid project regex fails towards CRITICAL',
        'without a manifest a deploy descriptor is STANDARD',
        'an unparsable manifest with critical paths fails towards CRITICAL',
    ] as $label) {
        expect($content)->toContain('\'' . $label . '\'');
    }
});

test('deterministic gates are explicitly outside the trade at every tier', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $rule = (string) file_get_contents($packageDir . '/rules/compound-engineering/orchestration.md');

    expect($rule)->toContain('## Adaptive routing — the cheapest reliable execution path');
    expect($rule)->toContain('### Deterministic gates are not part of the trade');
    expect($rule)->toContain('When a classification is genuinely uncertain, the safer tier wins.');

    // Savings mode predates this and claimed "the same reviewer runs" unconditionally, which a
    // FAST run makes false. The two mechanisms must be reconciled, not left contradicting.
    expect($rule)->toContain('Context efficiency and adaptive routing are orthogonal');
    expect($rule)->toContain('whenever the tier calls for one');
});

test('the implementer runs at the default model tier and the reviewer carries the escalated one', function (): void {
    $packageDir = dirname(__DIR__, 2);

    // Default-tier-first is the saving, and the implementer keeps it: a role permanently pinned to
    // the expensive model pays for it on a README typo, which is the fixed overhead adaptive
    // routing exists to remove. `leonardo` is the operator's deliberate exception — the reviewer is
    // the one role whose shallow pass costs a round for every stage downstream, so this roster buys
    // the stronger model outright instead of escalating into it. The escalation contract itself is
    // unchanged on both, which is what the three pins below assert.
    expect(file_get_contents($packageDir . '/agents/donatello.md'))->toContain("\nmodel: sonnet\n");
    expect(file_get_contents($packageDir . '/agents/leonardo.md'))->toContain("\nmodel: opus\n");

    foreach (['donatello', 'leonardo'] as $agent) {
        $content = (string) file_get_contents($packageDir . '/agents/' . $agent . '.md');
        expect($content)->toContain('## Model tier — the default tier, escalated only on a recorded reason');
        expect($content)->toContain('Blocked: needs model escalation');

        // The tier is a role, not a model name, or the contract cannot be applied off Claude Code.
        expect($content)->toContain('The tier is a role, not a model name');
    }
});

/**
 * The agent stages of a plan, as `role:mode`, in order.
 *
 * @return list<string>
 */
function routingAgentStages(string $planJson): array
{
    $roles = [];

    foreach ((array) decodedJsonField($planJson, 'stages') as $stage) {
        $stage = (array) $stage;
        $role = $stage['role'] ?? null;
        $mode = $stage['mode'] ?? null;

        if (is_string($role) && is_string($mode)) {
            $roles[] = $role . ':' . $mode;
        }
    }

    return $roles;
}

function routingPlan(string $args): string
{
    $planner = dirname(__DIR__, 2) . '/commands/_shared/plan-route.sh';

    return (string) shell_exec('bash ' . escapeshellarg($planner) . ' ' . $args . ' 2>/dev/null');
}

test('a page redesign is routed to michelangelo before the implementer, at every tier', function (): void {
    $packageDir = dirname(__DIR__, 2);

    // The stage answers "does somebody design this page before it is built?", which is a property
    // of the task rather than of its risk — so it is not gated on the tier, and it sits ahead of
    // the implementer, or the implementer would be inventing the layout the stage exists to decide.
    foreach (['FAST', 'STANDARD', 'CRITICAL'] as $tier) {
        $roles = routingAgentStages(routingPlan('--tier ' . $tier . ' --redesign'));

        expect($roles[0])->toBe('michelangelo:redesign');
        expect($roles[1])->toBe('donatello:implementation');
    }

    // An escalation owes the stages the lower tier skipped. The redesign already ran, so replaying
    // it would hand the implementer a second, competing specification.
    expect(routingPlan('--tier STANDARD --escalated-from FAST --redesign'))->not->toContain('michelangelo');

    // The orchestrator passes the flag, the rule says when, and the agent states it is dispatched.
    expect(krangContractText())->toContain('Page-redesign task → design with `michelangelo`');
    expect(file_get_contents($packageDir . '/rules/compound-engineering/orchestration.md'))
        ->toContain('### One stage is chosen by the kind of work, not by the tier');
    expect(file_get_contents($packageDir . '/agents/michelangelo.md'))->toContain('## Registration dependency');
});

test('the routing contract binds to OpenAI / Codex, not only to Claude Code', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $rule = (string) file_get_contents($packageDir . '/rules/compound-engineering/orchestration.md');
    $agents = (string) file_get_contents($packageDir . '/AGENTS.md');

    // Writing the contract in vendor model names made it inapplicable on the other platform this
    // package ships to, and wrong on both the first time a vendor renames a model. The rule owns
    // when a step escalates; which model that means belongs to the agent's own definition.
    expect($rule)->toContain('### Default model tier first, escalate with a recorded reason');
    expect($rule)->toContain('**Which model each tier means is declared in the specialist\'s own definition, per platform, and nowhere else.**');
    expect($rule)->not->toContain('model_reasoning_effort');
    expect($agents)->not->toContain('model_reasoning_effort');

    // A platform that cannot switch models for one step records what it did instead. Claiming an
    // escalation that did not happen is a fabricated measurement.
    expect($rule)->toContain('**A platform that offers no per-dispatch model control never fakes one.**');
});

test('every agent declares its own model tiers, per platform, in its own definition', function (): void {
    $packageDir = dirname(__DIR__, 2);

    // Claude Code: the frontmatter plus the tier krang dispatches at. `donatello` carries both
    // tiers; `leonardo` was raised to the stronger model outright, so it declares that there is no
    // higher tier left to escalate to on this platform rather than naming one that does not exist.
    $donatello = (string) file_get_contents($packageDir . '/agents/donatello.md');
    expect($donatello)->toContain('**On Claude Code:** default tier `sonnet`');
    expect($donatello)->toContain('Escalated tier `opus`');

    $leonardo = (string) file_get_contents($packageDir . '/agents/leonardo.md');
    expect($leonardo)->toContain('**On Claude Code:** default tier `opus`');
    expect($leonardo)->toContain('no higher tier to escalate to on this platform');

    foreach (['donatello', 'leonardo'] as $agent) {
        $content = (string) file_get_contents($packageDir . '/agents/' . $agent . '.md');
        expect($content)->toContain('codex/agents/' . $agent . '.toml` declares both');
    }

    // Codex / OpenAI: every shipped adapter declares both tiers for its own role, including the
    // three that never escalate — an absent declaration would read as an undecided one.
    foreach (['krang', 'donatello', 'leonardo', 'raphael', 'april'] as $agent) {
        $toml = (string) file_get_contents($packageDir . '/codex/agents/' . $agent . '.toml');
        expect($toml)->toContain('Model tiers for this role on Codex — this file is where they are declared, not the rules:');
        expect($toml)->toContain('- Default tier:');
        expect($toml)->toContain('- Escalated tier:');

        // The bare script paths the classifier is referenced by — `@skills/<path>` never covered those.
        expect(codexPackageHelper($toml, 'commands/_shared/classify-risk.sh'))->toBe('.codex/commands/_shared/classify-risk.sh');
    }

    // The two roles that derive no new fact must say they never escalate, not leave it open.
    foreach (['krang', 'raphael'] as $agent) {
        $toml = (string) file_get_contents($packageDir . '/codex/agents/' . $agent . '.toml');
        expect($toml)->toContain('- Escalated tier: none —');
    }

    // `april` decides which comments a merge-preparation summary replaces and deletes them, so a failed or
    // unreliable step of it moves up like the other roles (issue #752).
    $april = (string) file_get_contents($packageDir . '/codex/agents/april.toml');
    expect($april)->toContain('- Escalated tier: the strongest model this session can select;');
    expect($april)->not->toContain('- Escalated tier: none —');

    // The Claude Code side of the same tier: a `## Model tier` section, so `krang` can escalate `april` there too.
    $aprilClaude = (string) file_get_contents($packageDir . '/agents/april.md');
    expect($aprilClaude)->toContain('## Model tier');
    expect($aprilClaude)->toContain('**On Claude Code:** default tier `sonnet` at `medium` effort');
    expect($aprilClaude)->toContain('Escalated tier: `opus`');
    expect($aprilClaude)->toContain('`codex/agents/april.toml` declares both tiers.');
});

test('the routing contract is documented for humans, not only for agents', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $docs = (string) file_get_contents($packageDir . '/docs/agents.md');
    $readme = (string) file_get_contents($packageDir . '/README.md');

    expect($docs)->toContain('## Adaptive routing (always on)');
    expect($docs)->toContain('classify-risk.sh');
    expect($readme)->toContain('### Adaptive routing — how much pipeline a task gets');
    expect($readme)->toContain('`--thorough`');

    // Both surfaces must state the cost of the FAST tier rather than only its benefit.
    expect($docs)->toContain('What this trades away, stated rather than hidden');
    expect($readme)->toContain('Adaptive routing');

    // And both must say the mechanism is not Claude-only, or a Codex reader assumes it is.
    expect($docs)->toContain('It is platform-neutral.');
    expect($readme)->toContain('so Codex / OpenAI sessions route identically');
});

test('no shipped surface claims the implementer reviews its own diff', function (): void {
    // The duplicate review was removed from `resolve-issue`, but `agents/donatello.md` kept telling
    // the agent its pre-PR self-check runs `code-review` + `security-review` and gates on the
    // findings — the opposite of what the skill says, three lines below its own "never review your
    // own work". Two more copies sat in `docs/agents.md` and in krang's leonardo-not-registered
    // fallback, which named a security pass nobody performs any more.
    //
    // Pin the class, not the sentence: any phrasing that has the self-check RUN a review skill.
    // Negative statements ("does not run", "runs no review skill") must keep passing, so the
    // patterns match the positive claim only.
    $claimsReviewRuns = [
        'self-check runs `code-review`',
        'self-check runs `security-review`',
        'self-check with `code-review`',
        'self-check still runs `code-review`',
        'pass running `code-review`',
        'runs `code-review` + `security-review`',
        '`code-review` + `security-review` over its own diff',
        '`code-review` + `security-review` once over its own diff',
    ];

    $violations = [];

    foreach (packageTextFiles() as $relativePath => $contents) {
        if (preg_match('#^(rules|skills|agents|docs)/.+\.md$#', $relativePath) !== 1) {
            continue;
        }

        foreach ($claimsReviewRuns as $claim) {
            if (str_contains($contents, $claim)) {
                $violations[] = $relativePath . ' — "' . $claim . '"';
            }
        }
    }

    expect($violations)->toBe([]);
});

test('donatello points at the lightweight self-check and nothing else', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $donatello = (string) file_get_contents($packageDir . '/agents/donatello.md');
    $krang = krangContractText();

    // The agent must defer to the skill that owns the pass, and the deferral must be visibly
    // consistent with the "never review your own work" boundary stated above it.
    expect($donatello)->toContain('**lightweight pre-PR self-check**');
    expect($donatello)->toContain('it runs **no** review skill over your diff');
    expect($donatello)->toContain('never review your own work');

    // An unregistered leonardo must not silently promote the implementer into the reviewer's place.
    expect($krang)->toContain('leonardo is not registered — no pre-implementation security analysis runs');
    expect($krang)->toContain('**Do not route the analysis into `donatello` instead:**');
});
