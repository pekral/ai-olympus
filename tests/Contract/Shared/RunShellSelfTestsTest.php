<?php

declare(strict_types = 1);

use Symfony\Component\Process\Process;

final readonly class ShellSelfTestsRun
{

    public function __construct(public Process $process, public string $record) {
    }

}

/**
 * @param array<string, string> $scripts file name => script body, run in this order
 * @param string|null $shard the SHELL_SELF_TESTS_SHARD value, or null to leave it unset
 * @param list<string> $durations lines of the durations file, each `<seconds> <file name> [<part>]`
 * @param bool $record whether the run records its durations
 */
function runShellSelfTestsRunner(array $scripts, ?string $shard = null, array $durations = [], bool $record = false): ShellSelfTestsRun
{
    $packageDir = dirname(__DIR__, 3);
    $dir = sys_get_temp_dir() . '/ai-olympus-self-tests-' . bin2hex(random_bytes(6));
    mkdir($dir);
    $paths = [];

    foreach ($scripts as $name => $body) {
        $paths[] = $dir . '/' . $name;
        file_put_contents($dir . '/' . $name, $body);
    }

    $durationsFile = $dir . '/durations.txt';
    $recordFile = $dir . '/record.txt';
    file_put_contents($durationsFile, durationsFileText($dir, array_keys($scripts), $durations));

    $process = new Process(
        [
            (string) getenv('HOME') . '/.local/bin/ai-team',
            'self-tests',
            '--durations',
            $durationsFile,
            ...$paths,
        ],
        $packageDir,
        [
            'SHELL_SELF_TESTS_DURATIONS' => $durationsFile,
            'SHELL_SELF_TESTS_RECORD' => $record ? $recordFile : false,
            'SHELL_SELF_TESTS_SHARD' => $shard ?? false,
        ],
    );

    try {
        $process->run();
        $recorded = $record && is_file($recordFile) ? (string) file_get_contents($recordFile) : '';
    } finally {
        array_map(unlink(...), $paths);
        array_map(unlink(...), array_filter([$durationsFile, $recordFile], is_file(...)));
        rmdir($dir);
    }

    return new ShellSelfTestsRun($process, str_replace($dir . '/', '', $recorded));
}

/**
 * @param list<string> $names
 * @param list<string> $durations
 */
function durationsFileText(string $dir, array $names, array $durations): string
{
    $search = array_map(static fn (string $name): string => ' ' . $name, $names);
    $replace = array_map(static fn (string $name): string => ' ' . $dir . '/' . $name, $names);

    return implode("\n", str_replace($search, $replace, $durations)) . "\n";
}

function selfTestScriptWithParts(string ...$parts): string
{
    $list = implode(' ', $parts);

    return <<<BASH
        case "\${1:-}" in
          --self-test-parts) printf '%s\\n' {$list} ;;
          --self-test) echo "ok    check \${2:-everything}" ;;
        esac

        BASH;
}

test('the runner passes when every self-test passes and keeps the input order', function (): void {
    $process = runShellSelfTestsRunner([
        'slow.sh' => "sleep 1\necho 'ok    first'\n",
        'fast.sh' => "echo 'ok    second'\n",
    ])->process;

    $output = $process->getOutput();

    expect($process->getExitCode())->toBe(0)
        ->and($output)->toContain('2 jobs, 2 passed, 0 failed, 2 checks')
        ->and(strpos($output, 'slow.sh'))->toBeLessThan((int) strpos($output, 'fast.sh'));
});

test('the runner fails and prints the output of a self-test that exits non-zero', function (): void {
    $process = runShellSelfTestsRunner([
        'pass.sh' => "echo 'ok    a'\n",
        'fail.sh' => "echo 'boom'\nexit 3\n",
    ])->process;

    expect($process->getExitCode())->toBe(1)
        ->and($process->getOutput())->toMatch('/FAIL\s+\S*fail\.sh.*exit 3/')
        ->and($process->getOutput())->toContain('│ boom');
});

test('the runner fails when a job is killed before it records its result', function (string $first, string $second): void {
    $scripts = [
        'pass.sh' => "echo 'ok    a'\n",
        'killer.sh' => "kill -9 \$PPID\n",
    ];
    $process = runShellSelfTestsRunner([$first => $scripts[$first], $second => $scripts[$second]])->process;

    expect($process->getExitCode())->toBe(1)
        ->and($process->getOutput())->toMatch('/FAIL\s+\S*killer\.sh.*exit not run/')
        ->and($process->getOutput())->toContain('1 failed');
})->with([
    'killed job first' => ['killer.sh', 'pass.sh'],
    'killed job last' => ['pass.sh', 'killer.sh'],
]);

test('the shards of a list run every job exactly once and keep the input order', function (): void {
    $scripts = [
        'one.sh' => "echo 'ok    one'\n",
        'two.sh' => "echo 'ok    two'\n",
        'three.sh' => "echo 'ok    three'\n",
    ];

    $first = runShellSelfTestsRunner($scripts, '1/2')->process;
    $second = runShellSelfTestsRunner($scripts, '2/2')->process;

    expect($first->getExitCode())->toBe(0)
        ->and($first->getOutput())->toContain('shard 1/2: 2 of 3 jobs')
        ->and($first->getOutput())->toContain('2 jobs, 2 passed, 0 failed, 2 checks')
        ->and($first->getOutput())->toMatch('/one\.sh.*\n.*three\.sh/')
        ->and($first->getOutput())->not->toContain('two.sh')
        ->and($second->getExitCode())->toBe(0)
        ->and($second->getOutput())->toContain('shard 2/2: 1 of 3 jobs')
        ->and($second->getOutput())->toContain('two.sh')
        ->and($second->getOutput())->not->toContain('one.sh')
        ->and($second->getOutput())->not->toContain('three.sh');
});

test('the runner refuses a shard value it cannot read and a shard that holds no job', function (string $shard, string $message): void {
    $process = runShellSelfTestsRunner(['pass.sh' => "echo 'ok    a'\n"], $shard)->process;

    expect($process->getExitCode())->toBe(1)
        ->and($process->getOutput())->not->toContain('PASS')
        ->and($process->getErrorOutput())->toContain($message);
})->with([
    'empty shard' => ['2/2', 'shard 2/2 holds no job of the 1 given'],
    'not a fraction' => ['first', 'must be <k>/<n> with 1 <= k <= n'],
    'shard above the count' => ['3/2', 'must be <k>/<n> with 1 <= k <= n'],
    'shard zero' => ['0/2', 'must be <k>/<n> with 1 <= k <= n'],
]);

test('a script that lists its parts runs each part as its own job', function (): void {
    $process = runShellSelfTestsRunner([
        'split.sh' => selfTestScriptWithParts('alpha', 'beta'),
        'plain.sh' => "echo 'ok    plain'\n",
    ])->process;

    $output = $process->getOutput();

    expect($process->getExitCode())->toBe(0)
        ->and($output)->toContain('3 jobs, 3 passed, 0 failed, 3 checks')
        ->and($output)->toMatch('/split\.sh alpha.*\n.*split\.sh beta.*\n.*plain\.sh/')
        ->and($output)->not->toContain('check everything');
});

test('a part that fails fails the run and prints its own output', function (): void {
    $process = runShellSelfTestsRunner([
        'split.sh' => <<<'BASH'
            case "${1:-}" in
              --self-test-parts) printf '%s\n' alpha beta ;;
              --self-test) [[ "${2:-}" == beta ]] && { echo 'beta broke'; exit 4; }; echo 'ok    alpha' ;;
            esac

            BASH,
    ])->process;

    expect($process->getExitCode())->toBe(1)
        ->and($process->getOutput())->toMatch('/PASS\s+\S*split\.sh alpha/')
        ->and($process->getOutput())->toMatch('/FAIL\s+\S*split\.sh beta.*exit 4/')
        ->and($process->getOutput())->toContain('│ beta broke');
});

test('the runner refuses a script whose parts it cannot read', function (string $body): void {
    $process = runShellSelfTestsRunner(['split.sh' => $body])->process;

    expect($process->getExitCode())->toBe(1)
        ->and($process->getOutput())->not->toContain('PASS')
        ->and($process->getErrorOutput())->toContain('lists no readable self-test parts');
})->with([
    'a listing that fails' => ["# --self-test-parts\nexit 3\n"],
    'a part name with a capital' => ["case \"\${1:-}\" in --self-test-parts) echo Alpha ;; esac\n"],
    'a part name with a space' => ["case \"\${1:-}\" in --self-test-parts) echo 'two words' ;; esac\n"],
    'no part' => ["case \"\${1:-}\" in --self-test-parts) ;; esac # --self-test-parts\n"],
]);

test('the shards split the jobs by their recorded duration and together run every job once', function (): void {
    $scripts = [
        'big.sh' => "echo 'ok    big'\n",
        'split.sh' => selfTestScriptWithParts('one', 'two'),
        'small.sh' => "echo 'ok    small'\n",
    ];
    $durations = ['100 big.sh', '60 split.sh one', '50 split.sh two', '1 small.sh'];

    $first = runShellSelfTestsRunner($scripts, '1/2', $durations)->process->getOutput();
    $second = runShellSelfTestsRunner($scripts, '2/2', $durations)->process->getOutput();

    expect($first)->toContain('shard 1/2: 2 of 4 jobs')
        ->and($first)->toContain('big.sh')
        ->and($first)->toContain('small.sh')
        ->and($first)->not->toContain('split.sh')
        ->and($second)->toContain('shard 2/2: 2 of 4 jobs')
        ->and($second)->toContain('split.sh one')
        ->and($second)->toContain('split.sh two')
        ->and($second)->not->toContain('big.sh');
});

test('a job that the durations file does not list weighs five seconds', function (): void {
    $scripts = [
        'listed.sh' => "echo 'ok    listed'\n",
        'unlisted.sh' => "echo 'ok    unlisted'\n",
        'other.sh' => "echo 'ok    other'\n",
    ];

    $first = runShellSelfTestsRunner($scripts, '1/2', ['6 listed.sh'])->process->getOutput();

    expect($first)->toContain('shard 1/2: 1 of 3 jobs')
        ->and($first)->toContain('listed.sh')
        ->and($first)->not->toContain('unlisted.sh');
});

test('the runner records the measured duration of each job that passed', function (): void {
    $run = runShellSelfTestsRunner([
        'split.sh' => selfTestScriptWithParts('alpha', 'beta'),
        'plain.sh' => "echo 'ok    plain'\n",
    ], record: true);

    $lines = array_values(array_filter(explode("\n", $run->record), static fn (string $line): bool => $line !== ''));

    expect($run->process->getExitCode())->toBe(0)
        ->and($lines)->toHaveCount(3)
        ->and($lines[0])->toMatch('/^\d+ split\.sh alpha$/')
        ->and($lines[1])->toMatch('/^\d+ split\.sh beta$/')
        ->and($lines[2])->toMatch('/^\d+ plain\.sh$/');
});
