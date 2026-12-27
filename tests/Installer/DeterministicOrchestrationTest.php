<?php

declare(strict_types = 1);

// Deterministic orchestration: the work that does not need a model no longer buys one.
//
// Per the project's test-isolation rule a Pest test cannot exec a real .sh, so each script's
// behavioural proof lives in its own `--self-test` (the precedent is
// `skills/_shared/assert-current-repo.sh`) and the guards below pin the scenarios those self-tests
// are required to cover, plus the wiring that makes the verdicts actually change what a run does.

test('every deterministic orchestration helper is shipped, executable, and self-testing', function (): void {
    $packageDir = dirname(__DIR__, 2);

    $helpers = [
        'run-validation',
        'plan-route',
        'plan-parallel',
        'check-handoff',
        'implementation-handoff',
        'memory-read',
        'render-report',
        'record-metrics',
        'read-manifest',
        'run-gate',
        'verify-gate',
        'gate-context',
        'pack-context',
    ];

    foreach ($helpers as $helper) {
        $script = $packageDir . '/commands/_shared/' . $helper . '.sh';

        expect(is_file($script))->toBeTrue();
        expect(is_executable($script))->toBeTrue();

        $content = (string) file_get_contents($script);
        expect($content)->toStartWith('#!/usr/bin/env bash');
        expect($content)->toContain('set -euo pipefail');
        expect($content)->toContain('--self-test');
    }

    // A self-test nothing executes is dead weight: it can be mutated to always-pass and the build
    // stays green. This is the same wiring the shared repository guard already depends on.
    /** @var array{scripts: array<string, array<int, string>>} $composer */
    $composer = json_decode((string) file_get_contents($packageDir . '/composer.json'), associative: true, depth: 512, flags: JSON_THROW_ON_ERROR);
    $selfTests = implode(' ', $composer['scripts']['shell-self-tests']);

    foreach ($helpers as $helper) {
        expect($selfTests)->toContain(' commands/_shared/' . $helper . '.sh');
    }
});

test('the validation manifest is executed without a shell and against an allow-list', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $runner = (string) file_get_contents($packageDir . '/commands/_shared/run-validation.sh');
    // The command checks and the executor are shared with the gate scripts (issue #169), so the
    // runner sources them rather than carrying its own copy.
    $commands = (string) file_get_contents($packageDir . '/commands/_shared/project-commands.sh');

    // The manifest is written by an agent whose context carries tracker text anyone can write. A
    // manifest reaching a shell would be arbitrary code execution in the one step no human reviews.
    expect($runner)->toContain('SECURITY — why the manifest is not a shell script');
    expect($runner)->toContain('. "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/project-commands.sh"');
    expect($runner)->toContain('run_command "$command" "$log"');
    expect($commands)->toContain('ALLOWED_EXECUTABLES=(');
    expect($commands)->toContain('SHELL_METACHARACTERS=');

    // No shell: the command is split into argv and executed directly. Measured on the executable
    // half only — the self-test below legitimately carries `/bin/sh -c uname` as a payload it is
    // required to refuse, and a pin that matched it would fail on the very case it wants covered.
    $executable = substr($runner, 0, (int) strpos($runner, 'self_test() {')) . $commands;
    $code = (string) preg_replace('/^\s*#.*$/m', '', $executable);
    expect($code)->not->toContain('eval ');
    expect($code)->not->toContain('sh -c');
    expect($code)->not->toContain('bash -c');
    expect($code)->toContain('"${argv[@]}"');

    // Each of these is a real injection shape the self-test is required to refuse.
    foreach ([
        'a chained command is refused',
        'a piped command is refused',
        'command substitution is refused',
        'a backgrounded command is refused',
        'a redirect is refused',
        'a non-allow-listed executable is refused',
        'rm is refused however it is spelled',
        'an absolute path is refused',
        'traversal out of the project is refused',
        'a quoted argument is refused rather than mis-split',
    ] as $label) {
        expect($runner)->toContain('\'' . $label . '\'');
    }

    // A refused manifest must refuse the whole run, before anything executes: half-executed
    // validation is a state nobody can act on.
    expect($runner)->toContain('one bad command refuses the whole manifest');
    expect($runner)->toContain('refusal happens before execution');
});

test('the validation runner extends its allow-list only from the default-branch project manifest', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $runner = (string) file_get_contents($packageDir . '/commands/_shared/run-validation.sh');
    $commands = (string) file_get_contents($packageDir . '/commands/_shared/project-commands.sh');
    $reader = (string) file_get_contents($packageDir . '/commands/_shared/read-manifest.sh');

    expect($runner)->toContain('load_project_manifest || refuse "$PROJECT_REFUSAL"');
    expect($commands)->toContain('reader="$PROJECT_COMMANDS_DIR/read-manifest.sh"');
    expect($commands)->toContain('"$reader" --env');
    expect($reader)->toContain('PROTECTED_ENV_RE');
    expect($commands)->toContain('^vendor/bin/[A-Za-z0-9_][A-Za-z0-9._-]*$');

    foreach ([
        'a manifest executable runs with the manifest env',
        'without the manifest env the same command fails',
        'an executable only the working tree lists is refused',
        'a manifest executable outside vendor/bin refuses the run',
        'a manifest env that redirects PATH refuses the run',
        'a manifest env value with a space refuses the run',
        'a manifest env that injects git configuration refuses the run',
    ] as $label) {
        expect($runner)->toContain('\'' . $label . '\'');
    }

    expect($reader)->toContain('git show "$ref:$(git rev-parse --show-prefix 2>/dev/null)composer.json"');

    foreach ([
        'without a default-branch ref the manifest is empty',
        'the working tree never overrides the default branch',
        'invalid composer.json yields {} and exit 3',
        'composer.json resolves relative to the current directory',
        '--env prints validated NAME=value lines',
    ] as $label) {
        expect($reader)->toContain('\'' . $label . '\'');
    }
});

test('the validation runner separates a pass, a failure, and an undeterminable scope', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $runner = (string) file_get_contents($packageDir . '/commands/_shared/run-validation.sh');

    // The escalate verdict is the contract: it is the script, not the orchestrator's judgment, that
    // decides whether a model is needed.
    expect($runner)->toContain('"escalate"');
    expect($runner)->toContain('\'a passing manifest passes\'');
    expect($runner)->toContain('\'a failing command fails and escalates\'');

    // An empty manifest must escalate, never pass: "nothing to run" and "I could not work out what
    // to run" are indistinguishable to the reader, and the second is the dangerous one.
    expect($runner)->toContain('\'an empty manifest is invalid, never a pass\'');
    expect($runner)->toContain('validation scope could not be determined');

    expect(substr_count($runner, '\'an uncreatable logs directory still reports\''))->toBe(1);
});

test('the route planner produces each tier plan deterministically', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $planner = (string) file_get_contents($packageDir . '/commands/_shared/plan-route.sh');

    // The routing contract used to be prose the orchestrator re-derived every run. As a plan it is
    // asserted instead of read.
    foreach ([
        'FAST runs one agent and validates deterministically',
        'STANDARD adds the review at the default model tier',
        'CRITICAL escalates the model and validates before review',
        'CRITICAL with a security question analyses first',
        'runtime acceptance adds raphael on CRITICAL',
        'runtime acceptance adds raphael on FAST',
        'runtime acceptance adds raphael on STANDARD',
        '--thorough runs the full pipeline over a FAST verdict',
        'no tracker means no reporting stage to run',
    ] as $label) {
        expect($planner)->toContain('\'' . $label . '\'');
    }

    // A post-implementation escalation owes the stages the lower tier skipped — never a replay of
    // the implementation the run already has, and never a lowered tier.
    expect($planner)->toContain('\'FAST escalated to STANDARD owes the review\'');
    expect($planner)->toContain('\'FAST escalated to CRITICAL owes both validations and the review\'');
    expect($planner)->toContain('\'a tier cannot be lowered by re-classification\'');
    expect($planner)->toContain('\'an escalation never replays the acceptance pass\'');

    // The stage types are what separate an LLM dispatch from a script run.
    foreach (['deterministic_validation', 'deterministic_classification', 'deterministic_reporting'] as $type) {
        expect($planner)->toContain($type);
    }
});

test('handoffs are bounded, structured, and keep evidence out of the document', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $validator = (string) file_get_contents($packageDir . '/commands/_shared/check-handoff.sh');

    expect($validator)->toContain('DEFAULT_BUDGET=600');
    expect($validator)->toContain('\'an over-budget handoff is rejected\'');
    expect($validator)->toContain('\'a raised budget accepts the same handoff\'');

    // The budget alone does not catch a short handoff that inlines the wrong kind of content — and
    // the next one will be longer.
    expect($validator)->toContain('\'an inlined diff is rejected\'');
    expect($validator)->toContain('\'inlined test output is rejected\'');
    expect($validator)->toContain('reference the artifact path instead');

    // The implementer's own contract points at the validator rather than restating the budget.
    $donatello = (string) file_get_contents($packageDir . '/agents/donatello.md');
    expect($donatello)->toContain('<commands>/_shared/check-handoff.sh --role implementation');
    expect($donatello)->toContain('never paste a diff, never paste test output');
});

test('the initial implementation consumes the versioned result before advancing to review', function (): void {
    $handoff = packageSource('commands/_shared/orchestration/implementation-handoff.inc');
    $workflow = packageSection(krangContractText(), '## The end-to-end run', '## Output');

    expect($workflow)->toMatch('/run \*Accept the result\*.*After accepting a `completed` result, \*\*re-classify/s')
        ->and($handoff)->toContain('implementation-handoff.sh accept', 'Retain the PR journal through a crash')
        ->and(packageSource('skills/resolve-issue/references/pull-request.md'))->toContain(
            'use its `open-pr` helper with the original title and body file',
        )
        ->and(packageSource('agents/donatello.md'))->toContain('A recovered PR uses that section\'s recovery path');
});

test('the routine report is rendered from run data, and april is reserved for real writing', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $renderer = (string) file_get_contents($packageDir . '/commands/_shared/render-report.sh');
    $april = (string) file_get_contents($packageDir . '/agents/april.md');
    $krang = krangContractText();

    expect($renderer)->toContain('\'a completed run renders every known field\'');
    expect($renderer)->toContain('\'a failed run reports the failure, not a success\'');
    expect($renderer)->toContain('\'observed public batch steps render in English\'');
    expect($renderer)->toContain('\'observed public batch steps render in Czech\'');
    expect($renderer)->toContain('\'absent or malformed batch steps claim no work\'');
    // A line reading "PR: none" is noise; an absent fact is simply absent.
    expect($renderer)->toContain('\'absent fields render no empty lines\'');

    // The report follows the assignment's language. An unsupported language escalates rather than
    // silently emitting English onto a tracker — which is what @rules/reports/general.md forbids.
    expect($renderer)->toContain('\'the report renders in the assignment language\'');
    expect($renderer)->toContain('\'an unsupported language escalates rather than guessing\'');

    // april states where the boundary is, and krang routes around it.
    expect($april)->toContain('## When a model is warranted — and when a template is');
    expect($april)->toContain('you are not dispatched for it');
    expect($krang)->toContain('<commands>/_shared/render-report.sh');
    expect($krang)->toContain('**The completion report is rendered, not written by a model, and it goes to the user only.**');
    expect($krang)->toContain('**This is the run\'s one tracker report, and it is final.**');
    expect($krang)->toContain('state `tracker-report: deferred`');
    expect($krang)->not->toContain('publish its output through the canonical `upsert-comment.sh` wrapper');
});

test('metrics are persisted as counts only, outside the repository', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $recorder = (string) file_get_contents($packageDir . '/commands/_shared/record-metrics.sh');

    expect($recorder)->toContain('PRIVACY — what is never written');
    expect($recorder)->toContain('AI_OLYMPUS_HOME');

    // Asserted rather than promised: the self-test greps the written store for anything that could
    // identify the work, and refuses an unknown flag so a caller cannot smuggle a field in.
    expect($recorder)->toContain('\'no task content is persisted\'');
    expect($recorder)->toContain('\'an unknown flag is refused\'');
    expect($recorder)->toContain('\'token fields are optional\'');

    // The store is JSONL so two runs finishing at once cannot lose each other's entry.
    expect($recorder)->toContain('\'every stored line is valid JSON\'');
});

test('krang records the run metrics that make the next tuning decision evidence-based', function (): void {
    $krang = krangContractText();

    expect($krang)->toContain('<commands>/_shared/record-metrics.sh');
    expect($krang)->toContain('It writes counts only — never source, diffs, prompts, tracker text, branch names, or URLs');
    expect($krang)->toContain('composer olympus -- stats --last=7d');
});

test('krang may run the context relevance gate it is told to run first', function (): void {
    $krang = (string) file_get_contents(dirname(__DIR__, 2) . '/commands/_shared/krang-workflow.inc');

    expect($krang)->toMatch('/^Bash is granted for one purpose:.*`<commands>\/_shared\/gate-context\.sh`/m');
});

test('the deterministic helpers are mapped for Codex, not only for Claude Code', function (): void {
    $packageDir = dirname(__DIR__, 2);

    foreach (['krang', 'donatello', 'leonardo', 'raphael', 'april'] as $agent) {
        $toml = (string) file_get_contents($packageDir . '/codex/agents/' . $agent . '.toml');
        expect($toml)->toContain('run-validation.sh');
        // The shared machine gate record (issue #169) runs through the same helpers on Codex.
        expect(codexPackageHelper($toml, 'commands/_shared/run-gate.sh'))->toBe('.codex/commands/_shared/run-gate.sh');
        expect(codexPackageHelper($toml, 'commands/_shared/verify-gate.sh'))->toBe('.codex/commands/_shared/verify-gate.sh');
        expect($toml)->toContain('`gate-context.sh`');
        expect($toml)->toContain('platform-neutral by construction');
    }

    // AGENTS.md is the entry point for a Codex session with no custom agent registered, so it has to
    // carry the same instruction.
    $agents = (string) file_get_contents($packageDir . '/AGENTS.md');
    expect($agents)->toContain('Deterministic work is not an LLM\'s job.');
    expect($agents)->toContain('a green verdict needs no session');
});

test('the context relevance gate decides cheaply and defaults to false', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $gate = (string) file_get_contents($packageDir . '/commands/_shared/gate-context.sh');

    expect($gate)->toContain('context_required');
    expect($gate)->toContain('confidence');
    expect($gate)->toContain('domains');
    expect($gate)->toContain('sources');
    expect($gate)->toContain('budget');
    expect($gate)->toContain('reason');

    foreach ([
        'default outcome skips retrieval with context_required false',
        'default verdict turns every source off with an empty budget',
        'ambiguous task without paths, symbols, or labels skips retrieval',
        'a concrete class in a known domain returns context_required true',
        'symbol match enables relevant sources and sets domains',
        'each knowledge source can be enabled or disabled independently',
        'deterministic detection is preferred over LLM',
        'insufficient deterministic signals escalate to LLM classification',
        'budget smaller than available evidence still produces valid verdict',
        'task type docs or formatting skips retrieval',
        'quotes and control characters in input still give valid JSON',
        'mixed-case auth words in keywords map to the security domain',
        'a class named for a migration still maps to the database domain',
        'a symbol that maps to no domain escalates to LLM classification',
        'a documentation label with changed files does not skip retrieval',
        'reason never carries a caller input value',
    ] as $label) {
        expect($gate)->toContain('\'' . $label . '\'');
    }

    // One vocabulary for the sensitive domains: the gate and the risk classifier source the same
    // word lists, so a word added for one verdict cannot silently miss the other.
    $vocabulary = (string) file_get_contents($packageDir . '/skills/_shared/domain-vocabulary.sh');
    $classifier = (string) file_get_contents($packageDir . '/commands/_shared/classify-risk.sh');

    foreach (['AUTH_RE', 'DATA_PATH_RE', 'DATA_RE', 'QUEUE_RE'] as $name) {
        $definition = '/^' . $name . '=/m';
        expect($vocabulary)->toMatch($definition);
        expect($gate)->not->toMatch($definition);
        expect($classifier)->not->toMatch($definition);
    }

    foreach ([$gate, $classifier] as $script) {
        expect($script)->toContain('. "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/domain-vocabulary.sh"');
    }

    $recorder = (string) file_get_contents($packageDir . '/commands/_shared/record-metrics.sh');
    expect($recorder)->toContain('\'context gate counters are stored as counts\'');
    expect(krangContractText())->toContain('`--context-gate-executed`, `--context-requested`, `--context-skipped`');
});

test('the parallel planner pins the rule that lets two units overlap', function (): void {
    $planner = (string) file_get_contents(dirname(__DIR__, 2) . '/commands/_shared/plan-parallel.sh');

    foreach ([
        'two units with disjoint files run in parallel',
        'two units that change the same file run one after the other',
        'a directory entry covers every file below it',
        'a directory entry without the trailing slash covers every file below it',
        'a file below a directory entry without the trailing slash is a collision from the other side',
        'a dependency keeps the dependent in a later batch',
        'a CRITICAL unit never runs beside another unit',
        'a unit without file evidence never runs beside another unit',
        'without a manifest key at most two units run at the same time',
        'a limit of 1 runs every unit alone',
        'a limit of 3 puts three units in one batch',
        'a unit never moves ahead of an earlier unit',
        'a dependency on a later unit is refused',
        'a file entry with a leading dot segment is refused',
        'a file entry with a doubled slash is refused',
        'a file entry with an inner dot segment is refused',
    ] as $label) {
        expect(substr_count($planner, '\'' . $label . '\''))->toBe(1);
    }

    expect($planner)->toContain('DEFAULT_MAX_UNITS=2');
    expect($planner)->toContain('read-manifest.sh');
});

test('the parallel planner decides one step against the live runs and the memory, and pins every blocker', function (): void {
    $planner = (string) file_get_contents(dirname(__DIR__, 2) . '/commands/_shared/plan-parallel.sh');

    foreach ([
        'a step with no live run starts',
        'a gate in its own worktree starts beside a writer on the shared tree and in another worktree',
        'a gate never runs beside a live heavy run, whatever its tree',
        'a gate never runs in a tree that a live writer uses',
        'a write step never takes the tree of a live gate run',
        'a write step on the shared tree never runs beside a live writer on it',
        'a gate holder in an unknown tree counts as using the shared tree',
        'a gate holder in an unknown tree does not block a write step in a worktree',
        'a write step beside a live writer in another worktree with disjoint files starts',
        'a write step never changes a file that a live writer changes',
        'a write step never takes the branch of a live run',
        'a step waits for the live run it depends on',
        'a read step starts beside a live writer on the same tree',
        'a live read run blocks no write step',
        'a write step without file evidence never runs beside a live writer',
        'a live writer without file evidence blocks a write step',
        'a shared resource that the memory records serialises two write steps',
        'a shared resource that the memory records does not block a gate in its own worktree',
        'the first live run that blocks the step is the blocker',
        'one run that holds a tree and the gate lock is two live lines',
        'a step input without a step line is refused',
        'two step lines are refused',
        'a step that is also a live run is refused',
        'a step in an unknown tree is refused',
        'a branch that climbs out is refused',
        'a shared line with a bad slug is refused',
    ] as $label) {
        expect(substr_count($planner, '\'' . $label . '\''))->toBe(1);
    }

    expect($planner)->toContain('plan-parallel.sh --step < evidence');
    expect($planner)->toContain('reason=<why>               only when the decision is wait:');
});
