<?php

declare(strict_types = 1);

test('the fast-checks runner proves every acceptance scenario in its self-test', function (): void {
    $script = packageSource('commands/_shared/run-fast-checks.sh');

    foreach ([
        'a manifest without fast-checks runs nothing and exits 5',
        'a files entry receives each matching changed file as one literal argument, after its own arguments',
        'no character in a changed path runs as a shell operator',
        'a path that starts with a dash is passed as ./<path>',
        'a deleted file is never passed',
        'a command string runs once as written, without the changed files',
        'an entry whose pattern matches no changed file is skipped',
        'the machine lock is released after the run',
        'a failing check exits 4, and every later check still runs',
        'no changed file to check exits 0 with status skipped and takes no lock',
        'fast-checks that is not an array is refused',
        'fast-checks set only on the branch under review never run',
        'uncommitted changes to tracked files exit 7 and run nothing',
        'a live lock holder makes the run wait, then exit 6 without running a check',
        '--base computes the changed files against the named branch',
        'a passed run deletes its log and its file list and reports none',
        'a failed run keeps the log, and the log names every check that ran',
        'no default-branch ref refuses the run with the set-head hint instead of reading no checks',
        'the removed --log option is a usage error',
        'a link to an outside file or directory, an inside link, a glob-shaped link name, and a file turned into a link never reach a checker',
        'a checker that reads its files reads only files inside the worktree, never the outside secret',
        'a path an earlier check replaced with a link is never passed, and the run is refused instead of passing',
        'a path with a .. component is outside the worktree',
        'a default-branch composer.json that is not JSON refuses the run instead of reading no checks',
        'a git status that fails refuses the run instead of reading a clean tree',
        'a git diff that fails refuses the run instead of reading no changed file',
        'a project in a subdirectory checks its changed files relative to its directory, renamed and unusual names included',
    ] as $label) {
        expect($script)->toContain('check \'' . $label . '\'');
    }

    expect($script)->toContain('check "an unacceptable entry refuses the whole run before anything runs: $refusal"');
    expect(is_executable(dirname(__DIR__, 2) . '/commands/_shared/run-fast-checks.sh'))->toBeTrue();

    /** @var array{scripts: array<string, array<int, string>>} $composer */
    $composer = json_decode(packageSource('composer.json'), associative: true, depth: 512, flags: JSON_THROW_ON_ERROR);
    expect(substr_count(implode(' ', $composer['scripts']['shell-self-tests']), ' commands/_shared/run-fast-checks.sh '))->toBe(1);
});

test('the fast-checks runner reads the default-branch manifest, takes the machine lock, and passes a path only as an argv element', function (): void {
    $script = packageSource('commands/_shared/run-fast-checks.sh');
    $end = strpos($script, 'self_test() {');
    $code = (string) preg_replace('/^\s*#.*$/m', '', $end === false ? $script : substr($script, 0, $end));

    expect($code)->toContain('load_project_manifest || stop refused 3 "$PROJECT_REFUSAL"')
        ->and($code)->toContain('if ! reason="$(validate_command "$command" 2>&1 >/dev/null)"; then')
        ->and($code)->toContain('gate_lock_enter "$GATE_LOCK_TIMEOUT" || lock_status=$?')
        ->and($code)->toContain('if ! git diff -z --relative --name-only --no-renames --diff-filter=ACMRT "$BASE" HEAD >"$list" 2>/dev/null; then')
        ->and($code)->toContain('[[ "$path" != -* ]] || path="./$path"')
        ->and($code)->toContain('run_command "${commands[index]}" "$LOG" ${files[@]+"${files[@]}"} || status=$?')
        ->and($code)->toContain('gate_no_symlink "$1" >/dev/null 2>&1')
        ->and($code)->not->toContain('valid_ref() {')
        ->and($code)->not->toContain('"${argv[@]}"')
        ->and($code)->not->toContain('--log')
        ->and($code)->not->toContain('eval ')
        ->and($code)->not->toContain('sh -c')
        ->and($code)->not->toContain('cat composer.json');
});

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
        expect(packageSource('docs/installation.md'))->toContain('| `fast-checks` | `run-fast-checks.sh`, the implementer once at convergence;');
        expect(packageSource('rules/compound-engineering/concurrency.md'))
            ->toContain('The `fast-checks` take it through `<commands>/_shared/run-fast-checks.sh`.');
    },
);

test('krang proposes the fast checks the way it proposes the fixers', function (): void {
    $discovery = packageSource('commands/_shared/orchestration/pr-gate-discovery.inc');
    $script = packageSource('commands/_shared/discover-fixers.sh');

    expect($discovery)->toContain('## The fast checks')
        ->and($discovery)->toContain('- **Step 1** runs `<commands>/_shared/discover-fixers.sh --key fast-checks`')
        ->and($discovery)->toContain('`composer config --json extra.ai-olympus.fast-checks \'<the commands array>\'`')
        ->and($discovery)->toContain('use the branch `chore/ai-olympus-fast-checks`')
        ->and($discovery)->toContain('A refresh keeps every entry the owner added by hand.');

    foreach ([
        'fast-checks proposes each installed checker with the changed files it reads, and never a fixer or a project script',
        'every proposed fast check passes the gate allow-list',
        'a recorded fast-checks is read and nothing is analysed',
        'the pr-gate discovery is unchanged by a recorded fast-checks',
        'a fast-checks refresh keeps the hand-added pin test and adds the new checker in run order',
        'a key other than pr-gate or fast-checks is a usage error',
    ] as $label) {
        expect($script)->toContain('check \'' . $label . '\'');
    }
});

test('the shared command library is the one executor and the one ref check of the fast checks and the discovery', function (): void {
    $library = packageSource('commands/_shared/project-commands.sh');

    expect($library)->toContain('valid_ref() {')
        ->and(packageSource('commands/_shared/discover-fixers.sh'))->not->toContain('valid_ref() {')
        ->and(packageSource('commands/_shared/gate-record.sh'))
        ->toContain('IFS=\'/\' read -r -d \'\' -a parts < <(printf \'%s\\0\' "$path") || true');
});

test('every list of machine lock wrappers names the fast checks', function (string $path, string $pin): void {
    expect(packageSource($path))->toContain($pin);
})->with([
    'concurrency holder file' => [
        'rules/compound-engineering/concurrency.md',
        '`WRAPPER` (`run-gate.sh`, `run-validation.sh`, `run-fast-checks.sh`, or `test-integrity.sh`)',
    ],
    'gate-record lock entry' => [
        'commands/_shared/gate-record.sh',
        '# The one entry into the locks of run-gate.sh, run-validation.sh, and run-fast-checks.sh:',
    ],
    'orchestration machine directory' => [
        'rules/compound-engineering/orchestration.md',
        '`<commands>/_shared/run-validation.sh`, `<commands>/_shared/run-fast-checks.sh`, and `<skills>/_shared/test-integrity.sh` create and remove them',
    ],
    'quality-gates repair conditions' => [
        'skills/resolve-issue/references/quality-gates.md',
        'the holder file names `run-gate.sh`, `run-validation.sh`, `run-fast-checks.sh`, or `test-integrity.sh`, the live process',
    ],
    'stale-lock-repair report step' => [
        'commands/_shared/orchestration/stale-lock-repair.inc',
        'the `reason` of a `run-gate.sh`, `run-validation.sh`, `run-fast-checks.sh`, or `test-integrity.sh prove` exit `6`',
    ],
    'stale-lock-repair trigger 2' => [
        'commands/_shared/orchestration/stale-lock-repair.inc',
        'or a `run-gate.sh` or `run-fast-checks.sh` call in its handoff exited `6`.',
    ],
    'stale-lock-repair trigger 4' => [
        'commands/_shared/orchestration/stale-lock-repair.inc',
        '4. A `run-gate.sh`, `run-validation.sh`, `run-fast-checks.sh`, or `test-integrity.sh prove` call that the harness stopped',
    ],
]);

test('a stuck fast-check run is a wrapper the lock repair may stop', function (): void {
    $lock = packageSource('commands/_shared/gate-lock.sh');

    expect($lock)->toContain(
        '[[ "$wrapper" != run-gate.sh && "$wrapper" != run-validation.sh && "$wrapper" != '
        . 'run-fast-checks.sh && "$wrapper" != test-integrity.sh ]] || name="$wrapper"',
    )
        ->and($lock)->toContain('check \'a stale heartbeat of run-fast-checks.sh reads as a stuck wrapper of this package\'');
});

test('the script of the pre-push step is inside the implementer bash boundary and its handoff summary', function (): void {
    $donatello = packageSource('agents/donatello.md');
    $start = (int) strpos($donatello, '## Bash boundary');
    $boundary = substr($donatello, $start, (int) strpos($donatello, '## Shared task brief') - $start);

    expect($boundary)->toContain('`<commands>/_shared/run-fast-checks.sh` for the project\'s `fast-checks` once at convergence')
        ->and($donatello)->toContain(
            'the `fast-checks` result of `<commands>/_shared/run-fast-checks.sh` '
            . '(`deferred — runs at convergence` when a review loop follows), and the local checks',
        );
});

test('claude code and codex both carry the fast checks at convergence', function (): void {
    expect(packageSource('agents/donatello.md'))
        ->toContain('Run `<commands>/_shared/run-fast-checks.sh` only at the point part 2 of that section states')
        ->toContain('Never run it before a push of the review loop.');
    expect(codexPackageHelper(packageSource('codex/agents/donatello.toml'), 'commands/_shared/run-validation.sh'))->toBe(
        '.codex/commands/_shared/run-validation.sh',
    );
    expect(codexPackageHelper(packageSource('codex/agents/donatello.toml'), 'commands/_shared/run-fast-checks.sh'))->toBe(
        '.codex/commands/_shared/run-fast-checks.sh',
    );
    expect(codexPackageHelper(packageSource('codex/agents/donatello.toml'), 'commands/_shared/run-gate.sh'))->toBe('.codex/commands/_shared/run-gate.sh');
    expect(packageSource('CLAUDE.md'))->toContain(
        'The project\'s `fast-checks` run once, on the head the code review converged on, through `commands/_shared/run-fast-checks.sh`, '
        . 'never before a push of the review loop',
    );
    expect(packageSource('AGENTS.md'))->toContain(
        'The project\'s `fast-checks` run once, on the head the code review converged on, through `<commands>/_shared/run-fast-checks.sh`, '
        . 'never before a push of the review loop',
    );
    expect(packageSource('commands/_shared/orchestration/batch-preparation.inc'))
        ->toContain('- Run the `fast-checks` only as `<commands>/_shared/run-fast-checks.sh`. When they run is');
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
            'the `fast-checks` once through `<commands>/_shared/run-fast-checks.sh` '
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
    'commands/_shared/run-fast-checks.sh',
    'commands/_shared/discover-fixers.sh',
    'commands/_shared/gate-lock.sh',
    'commands/_shared/orchestration/fast-run.inc',
]);
