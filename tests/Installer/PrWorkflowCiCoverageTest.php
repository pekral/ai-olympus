<?php

declare(strict_types = 1);

test('CI runs the same project-local Skill Checker as composer in a standalone job', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $workflow = (string) file_get_contents($packageDir . '/.github/workflows/pr.yml');
    $job = prWorkflowJobBlock($workflow, 'skill-checker');
    /** @var array{scripts: array<string, list<string>>} $composer */
    $composer = json_decode((string) file_get_contents($packageDir . '/composer.json'), associative: true, flags: JSON_THROW_ON_ERROR);
    $command = './.tools/skill-checker check --config skill-checker.yaml --fail-on warning --format github skills/';

    expect($workflow)->toContain('composer composer-normalize-check', 'composer shell-self-tests');
    expect($job)->toContain('run: sh install-skill-checker.sh', 'run: ' . $command);
    expect($job)->not->toContain('setup-node', 'setup-php', 'npm', 'continue-on-error');
    expect($composer['scripts']['skill-check'])->toContain($command);
    expect($composer['scripts']['fix'])->not->toContain('@skill-check-fix');
});

test('the distribution includes the pinned Skill Checker installer and excludes local tools', function (): void {
    $packageDir = dirname(__DIR__, 2);
    /** @var array{archive: array{exclude: list<string>}, scripts: array<string, list<string>>} $composer */
    $composer = json_decode((string) file_get_contents($packageDir . '/composer.json'), associative: true, flags: JSON_THROW_ON_ERROR);
    $exportIgnored = (string) file_get_contents($packageDir . '/.gitattributes');
    $installer = (string) file_get_contents($packageDir . '/install-skill-checker.sh');

    $job = prWorkflowJobBlock((string) file_get_contents($packageDir . '/.github/workflows/pr.yml'), 'skill-checker');
    $version = '0.1.0';

    expect($composer['scripts']['skill-check'][1])->toStartWith('test "$(./.tools/skill-checker --version)" = "skill-checker ' . $version . '" ||');
    expect($installer)->toContain('version=' . $version);
    expect($job)->toContain('test "$(./.tools/skill-checker --version)" = "skill-checker ' . $version . '"');

    foreach (['darwin', 'linux', 'windows'] as $platform) {
        foreach (['amd64', 'arm64'] as $architecture) {
            expect($installer)->toMatch('/' . $platform . '_' . $architecture . '\) expected=[a-f0-9]{64} ;;/');
            expect($installer)->toMatch('/' . $platform . '_' . $architecture . '\) binary=[a-f0-9]{64} ;;/');
        }
    }

    expect((string) file_get_contents($packageDir . '/.tools/.gitignore'))->toContain('/skill-checker', '/skill-checker.exe');

    expect($composer['scripts']['skill-check'][0])->toBe('sh install-skill-checker.sh --ensure');
    expect($exportIgnored)->not->toContain('/install-skill-checker.sh export-ignore');
    expect($composer['archive']['exclude'])->not->toContain('/install-skill-checker.sh');

    foreach (['/.tools', '/skill-checker.yaml'] as $path) {
        expect($exportIgnored)->toContain($path . ' export-ignore');
        expect($composer['archive']['exclude'])->toContain($path);
    }
});

test('Composer and CI check the source instructions with the same pinned release', function (): void {
    $packageDir = dirname(__DIR__, 2);
    /** @var array{archive: array{exclude: list<string>}, scripts: array<string, list<string>>} $composer */
    $composer = json_decode((string) file_get_contents($packageDir . '/composer.json'), associative: true, flags: JSON_THROW_ON_ERROR);
    $workflow = (string) file_get_contents($packageDir . '/.github/workflows/pr.yml');
    $installer = (string) file_get_contents($packageDir . '/install-instruction-checker.sh');
    $exportIgnored = (string) file_get_contents($packageDir . '/.gitattributes');
    $command = './.tools/ai-instruction-checker check . --config instruction-checker.toml --fail-on warning --format github';
    $versionCheck = 'test "$(./.tools/ai-instruction-checker --version)" = "ai-instruction-checker 0.2.0"';

    $job = prWorkflowJobBlock($workflow, 'instruction-checker');

    expect($composer['scripts']['check'])->toContain('@instruction-check');
    expect($composer['scripts']['instruction-check'])->toContain($command);
    expect($composer['scripts']['instruction-check'][1])->toStartWith($versionCheck . ' ||');
    expect($job)->toContain('run: sh install-instruction-checker.sh', 'run: ' . $versionCheck, 'run: ' . $command);
    expect($job)->not->toContain('continue-on-error', 'cargo ');
    expect($installer)->toContain("\nversion=0.2.0\n");
    expect((string) file_get_contents($packageDir . '/.tools/.gitignore'))->toContain('/ai-instruction-checker', '/ai-instruction-checker.exe');

    foreach (['macos', 'linux', 'windows'] as $platform) {
        foreach (['x86_64', 'aarch64'] as $architecture) {
            expect($installer)->toMatch('/' . $platform . '-' . $architecture . '\) expected=[a-f0-9]{64} ;;/');
        }
    }

    expect($composer['scripts']['instruction-check'][0])->toBe('sh install-instruction-checker.sh --ensure');
    expect($exportIgnored)->toContain('/instruction-checker.toml export-ignore');
    expect($exportIgnored)->not->toContain('/install-instruction-checker.sh export-ignore');
    expect($composer['archive']['exclude'])->toContain('/instruction-checker.toml');
    expect($composer['archive']['exclude'])->not->toContain('/install-instruction-checker.sh');
});

test('every composer check step runs in a quality job group on every PHP version of the matrix', function (): void {
    $packageDir = dirname(__DIR__, 2);
    /** @var array{scripts: array<string, list<string>>} $composer */
    $composer = json_decode((string) file_get_contents($packageDir . '/composer.json'), associative: true, flags: JSON_THROW_ON_ERROR);
    $workflow = (string) file_get_contents($packageDir . '/.github/workflows/pr.yml');
    $job = prWorkflowJobBlock($workflow, 'quality-checks');

    // The PHP matrix is the only version list: no exclude and no include entry drops or adds a version.
    expect(preg_match_all('/^\s+(?:- )?php:/m', $job))->toBe(1);
    expect($job)->not->toContain('exclude:');
    $groups = prWorkflowMatrixList($workflow, 'quality-checks', 'group');

    $steps = [];

    foreach (explode("\n      - name: ", $job) as $step) {
        if (preg_match('/^        run: composer (\S+)$/m', $step, $run) !== 1) {
            continue;
        }

        expect(preg_match('/^        if: (.+)$/m', $step, $condition))->toBe(1);
        // A condition names groups only, so the step runs on every PHP version of those groups.
        expect($condition[1] ?? '')->toMatch('/^matrix\\.group == \'[^\']+\'(?: \\|\\| matrix\\.group == \'[^\']+\')*$/');
        preg_match_all('/matrix\\.group == \'([^\']+)\'/', $condition[1] ?? '', $named);
        expect(array_diff($named[1], $groups))->toBe([]);
        $steps[] = $run[1];
    }

    $checks = array_map(
        static fn (string $command): string => substr($command, 1),
        array_filter($composer['scripts']['check'], static fn (string $command): bool => str_starts_with($command, '@')),
    );

    // Both project-local checkers run once outside the PHP matrix.
    expect(array_values(array_diff($checks, ['skill-check', 'instruction-check'])))->toEqualCanonicalizing($steps);
});

test('the shell self-test shards cover the whole script list on every PHP version', function (): void {
    $job = prWorkflowJobBlock((string) file_get_contents(dirname(__DIR__, 2) . '/.github/workflows/pr.yml'), 'quality-checks');

    expect(preg_match_all("/^          - group: '([^']+)'\n            shard: '(\\d+)\\/(\\d+)'$/m", $job, $shards))->toBeGreaterThan(1);
    $count = (int) $shards[3][0];

    expect(array_unique($shards[3]))->toBe([(string) $count]);
    expect(array_map(intval(...), $shards[2]))->toEqualCanonicalizing(range(1, $count));
    expect($job)->toContain('SHELL_SELF_TESTS_SHARD: ${{ matrix.shard }}');

    foreach ($shards[1] as $group) {
        expect($job)->toContain('matrix.group == \'' . $group . '\'');
    }
});

test('each required quality check passes only when every quality job passed', function (): void {
    $job = prWorkflowJobBlock((string) file_get_contents(dirname(__DIR__, 2) . '/.github/workflows/pr.yml'), 'quality-checks-result');

    expect($job)->toContain('name: "🔍 Quality Checks (PHP ${{ matrix.php }})"');
    expect($job)->toContain('needs: quality-checks');
    expect($job)->toContain('if: always()');
    expect($job)->toContain('RESULT: ${{ needs.quality-checks.result }}');
    expect($job)->toContain('test "$RESULT" = success');
});

test('coverage collects worker coverage in parallel and retains the full coverage gate', function (string $script): void {
    /** @var array{scripts: array<string, list<string>>} $composer */
    $composer = json_decode(packageSource('composer.json'), associative: true, flags: JSON_THROW_ON_ERROR);
    $command = implode(' ', $composer['scripts'][$script]);

    expect($command)->toContain('vendor/bin/pest --parallel')
        ->toContain('--passthru-php="-d pcov.enabled=1 -d pcov.directory=src -d pcov.exclude=~tests~ -d xdebug.mode=off"')
        ->toContain('--coverage tests')
        ->toContain('--min=100');
})->with(['coverage', 'test:coverage']);

test('the complete check retains each native shell self-test owner once', function (): void {
    /** @var array{scripts: array<string, list<string>>} $composer */
    $composer = json_decode(packageSource('composer.json'), associative: true, flags: JSON_THROW_ON_ERROR);
    $shell = implode(' ', $composer['scripts']['shell-self-tests']);
    $scripts = explode(' ', $shell);

    expect($composer['scripts']['check'])->toContain('@shell-self-tests')
        ->and(array_count_values($scripts))->toMatchArray([
            'skills/_shared/resolve-project-switch.sh' => 1,
            'commands/_shared/helper-agents-guard.sh' => 1,
            'skills/_shared/branch-worktree.sh' => 1,
            'commands/_shared/code-review-github/post-inline-review.sh' => 1,
        ])
        ->and($scripts)->not->toContain('skills/_shared/resolve-interactive-testing.sh');
});

test('long test scripts disable the Composer process timeout before starting tests', function (string $script): void {
    /** @var array{scripts: array<string, list<string>>} $composer */
    $composer = json_decode(packageSource('composer.json'), associative: true, flags: JSON_THROW_ON_ERROR);

    expect($composer['scripts'][$script][0])->toBe('Composer\\Config::disableProcessTimeout');
})->with(['coverage', 'shell-self-tests', 'test:coverage', 'test-redundancy', 'test-redundancy:check', 'test-redundancy:map', 'test-redundancy:verify']);

test('skill entry points fit the checker budget and link to matching procedure headings', function (): void {
    $paths = glob(dirname(__DIR__, 2) . '/skills/*/SKILL.md');

    if ($paths === false) {
        throw new RuntimeException('Cannot enumerate skill entry points.');
    }

    expect($paths)->not->toBeEmpty();

    foreach ($paths as $path) {
        $raw = (string) file_get_contents($path);
        $body = explode('---', $raw, 3)[2];

        expect((int) ceil(mb_strlen($body) / 4))->toBeLessThan(5_000, $path);
        expect(skillContractSource($path))->not->toContain('Read and apply `references/');
    }
});

test('required skill procedures apply before account setup and to all merge paths', function (): void {
    $skills = dirname(__DIR__, 2) . '/skills/';
    $testing = (string) file_get_contents($skills . 'interactive-testing/SKILL.md');

    expect(explode('## Local readiness', $testing)[0])->toContain('inspect the diff for account restrictions as `references/restricted-paths.md` directs');
    expect((string) file_get_contents($skills . 'merge-github-pr/SKILL.md'))->toContain(
        'Read and apply `references/observe-only-candidates.md` for every pull request before promotion',
    );
});
