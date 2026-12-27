<?php

declare(strict_types = 1);

test('CI runs the same project-local Skill Checker as composer in a standalone job', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $workflow = (string) file_get_contents($packageDir . '/.github/workflows/pr.yml');
    $job = prWorkflowJobBlock($workflow, 'skill-checker');
    /** @var array{scripts: array<string, list<string>>} $composer */
    $composer = json_decode((string) file_get_contents($packageDir . '/composer.json'), associative: true, flags: JSON_THROW_ON_ERROR);
    $command = './.tools/skill-checker check --config skill-checker.yaml --fail-on warning --format github skills/';

    expect($workflow)->toContain('composer shellcheck', 'composer shell-self-tests');
    expect($job)->toContain('run: ~/.local/bin/ai-team project-tools skill-checker', 'run: ' . $command);
    expect($job)->not->toContain('setup-node', 'setup-php', 'npm', 'continue-on-error');
    expect($composer['scripts']['skill-check'])->toContain($command);
    expect($composer['scripts']['fix'])->not->toContain('@skill-check-fix');
});

test('the distribution includes the pinned Skill Checker installer and excludes local tools', function (): void {
    $packageDir = dirname(__DIR__, 2);
    /** @var array{archive: array{exclude: list<string>}, scripts: array<string, list<string>>} $composer */
    $composer = json_decode((string) file_get_contents($packageDir . '/composer.json'), associative: true, flags: JSON_THROW_ON_ERROR);
    $exportIgnored = (string) file_get_contents($packageDir . '/.gitattributes');
    $installer = (string) file_get_contents($packageDir . '/scripts/components/src/main.rs');

    $job = prWorkflowJobBlock((string) file_get_contents($packageDir . '/.github/workflows/pr.yml'), 'skill-checker');
    $version = '0.1.0';

    expect($composer['scripts']['skill-check'][1])->toStartWith('test "$(./.tools/skill-checker --version)" = "skill-checker ' . $version . '" ||');
    expect($installer)->toMatch('/"ai-team", "[a-f0-9]{40}"/')->toContain('--project-tools');
    expect($job)->toContain('test "$(./.tools/skill-checker --version)" = "skill-checker ' . $version . '"');

    expect((string) file_get_contents($packageDir . '/.tools/.gitignore'))->toContain('/skill-checker', '/skill-checker.exe');

    expect($composer['scripts']['skill-check'][0])->toBe('~/.local/bin/ai-team project-tools skill-checker --ensure');
    expect($exportIgnored)->not->toContain('/scripts/components/src/main.rs export-ignore');
    expect($composer['archive']['exclude'])->not->toContain('/scripts/components/src/main.rs');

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
    $installer = (string) file_get_contents($packageDir . '/scripts/components/src/main.rs');
    $exportIgnored = (string) file_get_contents($packageDir . '/.gitattributes');
    $command = './.tools/ai-instruction-checker check . --config instruction-checker.toml --fail-on warning --format github';
    $versionCheck = 'test "$(./.tools/ai-instruction-checker --version)" = "ai-instruction-checker 0.2.0"';

    $job = prWorkflowJobBlock($workflow, 'instruction-checker');

    expect($composer['scripts']['check'])->toContain('@instruction-check');
    expect($composer['scripts']['instruction-check'])->toContain($command);
    expect($composer['scripts']['instruction-check'][1])->toStartWith($versionCheck . ' ||');
    expect($job)->toContain('run: ~/.local/bin/ai-team project-tools ai-instruction-checker', 'run: ' . $versionCheck, 'run: ' . $command);
    expect($job)->not->toContain('continue-on-error');
    expect($job)->toContain('cargo run --locked --manifest-path scripts/components/Cargo.toml');
    expect($installer)->toMatch('/"ai-team", "[a-f0-9]{40}"/')->toContain('--project-tools');
    expect((string) file_get_contents($packageDir . '/.tools/.gitignore'))->toContain('/ai-instruction-checker', '/ai-instruction-checker.exe');

    expect($composer['scripts']['instruction-check'][0])->toBe('~/.local/bin/ai-team project-tools ai-instruction-checker --ensure');
    expect($exportIgnored)->toContain('/instruction-checker.toml export-ignore');
    expect($exportIgnored)->not->toContain('/scripts/components/src/main.rs export-ignore');
    expect($composer['archive']['exclude'])->toContain('/instruction-checker.toml');
    expect($composer['archive']['exclude'])->not->toContain('/scripts/components/src/main.rs');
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
