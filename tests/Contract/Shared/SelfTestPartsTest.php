<?php

declare(strict_types = 1);

use Symfony\Component\Process\Process;

/**
 * @param list<string> $arguments
 */
function runSelfTestPartsFixture(array $arguments, string $runner = ''): Process
{
    $packageDir = dirname(__DIR__, 3);
    $script = sys_get_temp_dir() . '/ai-olympus-self-test-parts-' . bin2hex(random_bytes(6)) . '.sh';
    $call = $runner === '' ? 'self_test_run_parts "$only"' : 'self_test_run_parts "$only" ' . $runner;

    file_put_contents($script, <<<BASH
        set -euo pipefail
        source "\$HELPER"
        SELF_TEST_PARTS=(alpha beta-two)
        self_test_alpha() { echo 'FAIL  alpha'; failures=\$((failures + 1)); }
        self_test_beta_two() { echo 'ok    beta-two'; }
        named_runner() { echo "runner \$1"; }
        self_test() {
          local only="\${1:-}" failures=0
          self_test_check_part "\$only" || return 2
          echo setup
          {$call}
          [[ "\$failures" -eq 0 ]] || return 4
        }
        case "\${1:-}" in
          --self-test-parts) self_test_list_parts ;;
          --self-test) self_test "\${2:-}" ;;
        esac

        BASH);

    $process = new Process(['bash', $script, ...$arguments], $packageDir, ['HELPER' => $packageDir . '/skills/_shared/self-test-parts.sh']);

    try {
        $process->run();
    } finally {
        unlink($script);
    }

    return $process;
}

test('the part list prints every part in run order', function (): void {
    $process = runSelfTestPartsFixture(['--self-test-parts']);

    expect($process->getExitCode())->toBe(0)
        ->and($process->getOutput())->toBe("alpha\nbeta-two\n");
});

test('an unknown part is refused with exit 2 before any fixture is built', function (): void {
    $process = runSelfTestPartsFixture(['--self-test', 'gamma']);

    expect($process->getExitCode())->toBe(2)
        ->and($process->getOutput())->toBe('')
        ->and($process->getErrorOutput())->toContain('unknown self-test part \'gamma\'');
});

test('a plain self-test runs every part in order, also after a part that failed, and exits non-zero', function (): void {
    $process = runSelfTestPartsFixture(['--self-test']);

    expect($process->getExitCode())->toBe(4)
        ->and($process->getOutput())->toBe("setup\nFAIL  alpha\nok    beta-two\n");
});

test('a named part runs that part only', function (): void {
    $process = runSelfTestPartsFixture(['--self-test', 'beta-two']);

    expect($process->getExitCode())->toBe(0)
        ->and($process->getOutput())->toBe("setup\nok    beta-two\n");
});

test('a runner receives each selected part name', function (): void {
    $process = runSelfTestPartsFixture(['--self-test'], 'named_runner');

    expect($process->getExitCode())->toBe(0)
        ->and($process->getOutput())->toBe("setup\nrunner alpha\nrunner beta-two\n");
});

test('every script that lists its self-test parts uses the shared part contract and keeps no copy of it', function (): void {
    /** @var array{scripts: array<string, array<int, string>>} $composer */
    $composer = json_decode(packageSource('composer.json'), associative: true, depth: 512, flags: JSON_THROW_ON_ERROR);
    preg_match_all('/\S+\.sh/', implode(' ', $composer['scripts']['shell-self-tests']), $matches);
    $split = array_values(array_filter(
        array_filter($matches[0], static fn (string $path): bool => $path !== 'scripts/run-shell-self-tests.sh'),
        static fn (string $path): bool => str_contains(packageSource($path), '--self-test-parts'),
    ));

    expect($split)->toContain('commands/_shared/classify-risk.sh')
        ->toContain('commands/_shared/review-state.sh')
        ->toContain('skills/_shared/check-cr-header.sh');

    foreach ($split as $path) {
        $source = packageSource($path);

        expect($source)
            ->toContain('self-test-parts.sh"')
            ->toContain('self_test_list_parts')
            ->toContain('self_test_check_part "$only" || return 2')
            ->toContain('self_test_run_parts "$only"')
            ->and($source)->not->toContain('for part in "${SELF_TEST_PARTS[@]}"')
            ->and($source)->not->toContain('printf \'%s\n\' "${SELF_TEST_PARTS[@]}"');
    }
});
