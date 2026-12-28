<?php

declare(strict_types = 1);

test(
    'the fast checks run once on the converged head, never before a push of the review loop, and keep ci and the pre-merge gate as the final word',
    function (): void {
        $gates = packageSource('skills/resolve-issue/references/quality-gates.md');
    
        expect($gates)->toContain('the implementer runs part 1, and part 3 where CI cannot check.')
            ->and($gates)->toContain('Part 2 never runs before a push of the review loop.')
            ->and($gates)->toContain('2. **The `fast-checks`, once, on the head the code review converged on, on the changed files only.**')
            ->and($gates)->toContain('This part is the one owner of when they run:')
            ->and($gates)->toContain(
                'No push of a pull request runs them while its code review has not yet run or still has an open finding: '
                . 'not the first push, and not the push of a review fix.',
            )
            ->and($gates)->toContain('The `pr-gate` fixers of part 1 still run before every one of those pushes.')
            ->and($gates)->toContain('its *Finalization* runs them once on that head, before the full gate.')
            ->and($gates)->toContain('A run that has no review loop has no open finding to wait for.')
            ->and($gates)->toContain('A `FAST`-tier run runs none before its pushes, because its tier can still rise and start a review loop.')
            ->and($gates)->toContain('(`the command workflow` *Closing a `FAST` run*, step 1a)')
            ->and($gates)->not->toContain('commands/_shared/orchestration/')
            ->and($gates)->toContain('A commit that holds only the verbatim output of the project\'s fixers reopens nothing.')
            ->and($gates)->toContain('Any hand-written fix reopens the code review')
            ->and($gates)->toContain('A path is always its own argument, never part of a shell string.')
            ->and($gates)->toContain('Exit `0` → continue; a passed run leaves no log.')
            ->and($gates)->toContain(
                'Exit `4` → a check failed: read the log the JSON names, delete it, fix what it reports, and commit. '
                . 'Run the script again at once only after a commit that holds only the verbatim output of the fixers, or in a run with no review loop.',
            )
            ->and($gates)->toContain('is named in the handoff with the check, its failure, and why it cannot be fixed.')
            ->and($gates)->toContain('Exit `5` → the manifest sets no `fast-checks`: no fast check runs. Record the missing key.')
            ->and($gates)->toContain('- The fast checks never replace CI or the pre-merge gate: those stay the final word on every merge.')
            ->and($gates)->toContain('| deferred — runs at convergence | not set>`')
            ->and($gates)->not->toContain('fast-checks`, on every repository, on the changed files only');
        expect(strpos($gates, '2. **The `fast-checks`, once, on the head'))
            ->toBeGreaterThan((int) strpos($gates, '1. **The `pr-gate` fixers, on every repository.**'))
            ->toBeLessThan((int) strpos($gates, '3. **The checkers and tests, only where CI cannot check.**'));
    
        expect(packageSource('rules/general/general.md'))->toContain('| `fast-checks` | (string \| object)[] | The project\'s own fast checks:')
            ->toContain('Absent: no fast check runs, and `krang` proposes the key');
        expect(packageSource('docs/installation.md'))->toContain('| `fast-checks` | `~/.local/share/ai-olympus/bin/ai-quality-gate olympus-fast-checks`, the implementer once at convergence;');
        expect(packageSource('rules/compound-engineering/concurrency.md'))
            ->toContain('The `fast-checks` take it through `~/.local/share/ai-olympus/bin/ai-quality-gate olympus-fast-checks`.');
    },
);

test('krang proposes the fast checks the way it proposes the fixers', function (): void {
    $discovery = packageSource('commands/_shared/orchestration/pr-gate-discovery.inc');

    expect($discovery)->toContain('## The fast checks')
        ->and($discovery)->toContain('- **Step 1** runs `~/.local/bin/ai-agent-policy discover-fixers --key fast-checks`')
        ->and($discovery)->toContain('`composer config --json extra.ai-olympus.fast-checks \'<the commands array>\'`')
        ->and($discovery)->toContain('use the branch `chore/ai-olympus-fast-checks`')
        ->and($discovery)->toContain('A refresh keeps every entry the owner added by hand.');
});

test('the shared command library is the one executor and the one ref check of the fast checks', function (): void {
    $library = packageSource('commands/_shared/project-commands.sh');

    expect($library)->toContain('valid_ref() {')
        ->and(packageSource('commands/_shared/gate-record.sh'))
        ->toContain('IFS=\'/\' read -r -d \'\' -a parts < <(printf \'%s\\0\' "$path") || true');
});

test('every list of machine lock wrappers names the fast checks', function (string $path, string $pin): void {
    expect(packageSource($path))->toContain($pin);
})->with([
    'concurrency holder file' => [
        'rules/compound-engineering/concurrency.md',
        '`WRAPPER` (`run-gate.sh`, `ai-quality-gate`, or `ai-test-checks`)',
    ],
    'gate-record lock entry' => [
        'commands/_shared/gate-record.sh',
        '# The shell entry into the shared locks of run-gate.sh and ai-quality-gate:',
    ],
    'orchestration machine directory' => [
        'rules/compound-engineering/orchestration.md',
        '`~/.local/share/ai-olympus/bin/ai-quality-gate olympus-validation`, `~/.local/share/ai-olympus/bin/ai-quality-gate olympus-fast-checks`, and `~/.local/bin/ai-test-checks` create and remove them',
    ],
    'quality-gates repair conditions' => [
        'skills/resolve-issue/references/quality-gates.md',
        'the holder file names `run-gate.sh`, `~/.local/share/ai-olympus/bin/ai-quality-gate olympus-validation`, `~/.local/share/ai-olympus/bin/ai-quality-gate olympus-fast-checks`, or `~/.local/bin/ai-test-checks`, the live process',
    ],
    'stale-lock-repair report step' => [
        'commands/_shared/orchestration/stale-lock-repair.inc',
        'the `reason` of a `run-gate.sh`, `~/.local/share/ai-olympus/bin/ai-quality-gate olympus-validation`, `~/.local/share/ai-olympus/bin/ai-quality-gate olympus-fast-checks`, or `~/.local/bin/ai-test-checks olympus-prove` exit `6`',
    ],
    'stale-lock-repair trigger 2' => [
        'commands/_shared/orchestration/stale-lock-repair.inc',
        'or a `run-gate.sh` or `~/.local/share/ai-olympus/bin/ai-quality-gate olympus-fast-checks` call in its handoff exited `6`.',
    ],
    'stale-lock-repair trigger 4' => [
        'commands/_shared/orchestration/stale-lock-repair.inc',
        '4. A `run-gate.sh`, `~/.local/share/ai-olympus/bin/ai-quality-gate olympus-validation`, `~/.local/share/ai-olympus/bin/ai-quality-gate olympus-fast-checks`, or `~/.local/bin/ai-test-checks olympus-prove` call that the harness stopped',
    ],
]);

test('the script of the pre-push step is inside the implementer bash boundary and its handoff summary', function (): void {
    $donatello = packageSource('agents/donatello.md');
    $start = (int) strpos($donatello, '## Bash boundary');
    $boundary = substr($donatello, $start, (int) strpos($donatello, '## Shared task brief') - $start);

    expect($boundary)->toContain('`~/.local/share/ai-olympus/bin/ai-quality-gate olympus-fast-checks` for the project\'s `fast-checks` once at convergence')
        ->and($donatello)->toContain(
            'the `fast-checks` result of `~/.local/share/ai-olympus/bin/ai-quality-gate olympus-fast-checks` '
            . '(`deferred — runs at convergence` when a review loop follows), and the local checks',
        );
});

test('claude code and codex both carry the fast checks at convergence', function (): void {
    expect(packageSource('agents/donatello.md'))
        ->toContain('Run `~/.local/share/ai-olympus/bin/ai-quality-gate olympus-fast-checks` only at the point part 2 of that section states')
        ->toContain('Never run it before a push of the review loop.');
    expect(packageSource('codex/agents/donatello.toml'))->toContain('~/.local/share/ai-olympus/bin/ai-quality-gate olympus-validation')->toContain('~/.local/share/ai-olympus/bin/ai-quality-gate olympus-fast-checks');

    expect(codexPackageHelper(packageSource('codex/agents/donatello.toml'), 'commands/_shared/run-gate.sh'))->toBe('.codex/commands/_shared/run-gate.sh');
    expect(packageSource('CLAUDE.md'))->toContain(
        'The project\'s `fast-checks` run once, on the head the code review converged on, through `~/.local/share/ai-olympus/bin/ai-quality-gate olympus-fast-checks`, '
        . 'never before a push of the review loop',
    );
    expect(packageSource('AGENTS.md'))->toContain(
        'The project\'s `fast-checks` run once, on the head the code review converged on, through `~/.local/share/ai-olympus/bin/ai-quality-gate olympus-fast-checks`, '
        . 'never before a push of the review loop',
    );
    expect(packageSource('commands/_shared/orchestration/batch-preparation.inc'))
        ->toContain('- Run the `fast-checks` only as `~/.local/share/ai-olympus/bin/ai-quality-gate olympus-fast-checks`. When they run is');
    expect(packageSource('CHANGELOG.md'))->toContain('(#605)');
});

test('the fast checks of the package run the coding standard of CI on every changed php file of src, tests, and bin', function (): void {
    /** @var array{extra: array{'ai-olympus': array{'fast-checks': array<int, array{command: string, files: string}>}}} $composer */
    $composer = json_decode(packageSource('composer.json'), associative: true, depth: 512, flags: JSON_THROW_ON_ERROR);
    $filesByCommand = [];

    foreach ($composer['extra']['ai-olympus']['fast-checks'] as $check) {
        $filesByCommand[$check['command']] = $check['files'];
    }

    $matches = static fn (string $command, string $path): bool => preg_match('~' . $filesByCommand[$command] . '~', $path) === 1;

    expect(array_keys($filesByCommand))->toContain(
        'vendor/bin/phpcs --standard=ruleset.xml',
        'vendor/bin/pint --test',
        'vendor/bin/rector process --dry-run',
    );

    foreach (['vendor/bin/phpcs --standard=ruleset.xml', 'vendor/bin/pint --test', 'vendor/bin/rector process --dry-run'] as $command) {
        expect($matches($command, 'tests/Installer/FooTest.php'))->toBeTrue()
            ->and($matches($command, 'src/Foo.php'))->toBeTrue()
            ->and($matches($command, 'bin/foo.php'))->toBeTrue();
    }

    foreach (['vendor/bin/pint --test', 'vendor/bin/rector process --dry-run'] as $command) {
        expect($matches($command, 'skills/x/y.php'))->toBeFalse()
            ->and($matches($command, 'rector.php'))->toBeFalse()
            ->and($matches($command, 'src/readme.md'))->toBeFalse();
    }
});

test('finalization runs the fast checks once unless activation-dependent CI defers qualification', function (): void {
    $finalization = packageSource('commands/_shared/orchestration/process-code-review.inc');
    $start = (int) strpos($finalization, '### Finalization (only after Review loop converged)');

    expect(substr($finalization, $start))
        ->toContain('**Activation-dependent CI candidate.**')
        ->toContain(
            '- **When the activation-dependent candidate exception does not apply, run the fast checks once, '
            . 'on the converged head, before the full gate.**',
        )
        ->toContain('*Gate placement — deferred to the merge boundary* part 2, which owns the rule, the exit codes, and the fix after a report')
        ->toContain('A commit of verbatim fixer output reopens nothing, and a hand-written fix reopens the review')
        ->toContain('A fix of a fast-check report counts as a gate fix here.')
        ->and(strpos(substr($finalization, $start), 'Run the fast checks once'))
        ->toBeLessThan((int) strpos(substr($finalization, $start), 'run the full quality gate now'));

    expect(packageSource('commands/_shared/orchestration/fast-run.inc'))
        ->toContain('1a. **The fast checks, once, on the final head.** Dispatch `donatello` once (ledger role `donatello:fast-checks`)')
        ->toContain('No earlier push of this run ran a fast check, because the tier could still rise.')
        ->toContain('then the scoped validation of step 2 on that head: the pull request is never promoted on a head that was not validated.')
        ->toContain('so *Closing a `FAST` run* step 1a below runs the fast checks once on the final head');
    expect(packageSource('skills/composer-update-pr/SKILL.md'))
        ->toContain(
            'the `fast-checks` once through `~/.local/share/ai-olympus/bin/ai-quality-gate olympus-fast-checks` '
            . '(no review loop follows, as part 2 of that section states)',
        );
    expect(packageSource('commands/_shared/orchestration/batch-preparation.inc'))
        ->toContain('It runs no fast check: the resolved conflict reopens the code review, and the fast checks run at its convergence.');
});

test('no shipped text still runs the fast checks before every push', function (string $path): void {
    expect(packageSource($path))->not->toMatch('/(fast[- ]checks?|the checks)[^.\n]{0,80}before (each|every|a) push/i');
})->with([
    'CLAUDE.md',
    'AGENTS.md',
    'agents/donatello.md',
    'rules/general/general.md',
    'rules/git/general.md',
    'docs/installation.md',
    'skills/resolve-issue/references/quality-gates.md',
    'skills/composer-update-pr/SKILL.md',
    'commands/_shared/orchestration/batch-preparation.inc',
    'commands/_shared/orchestration/pr-gate-discovery.inc',
    'commands/_shared/orchestration/fast-run.inc',
]);
