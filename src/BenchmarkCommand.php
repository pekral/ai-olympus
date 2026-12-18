<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

use JsonException;

final class BenchmarkCommand
{

    private const USAGE = 'Usage: ai-olympus bench validate <manifest.json>';

    private const TEST_TIMEOUT_SECONDS = 30;

    /**
     * @param array<int, string> $argv
     */
    public static function run(array $argv): int
    {
        if (($argv[2] ?? null) !== 'validate' || !isset($argv[3]) || isset($argv[4])) {
            fwrite(STDERR, self::USAGE . PHP_EOL);

            return 1;
        }

        try {
            $manifest = self::manifest($argv[3]);
            $root = InstallerPath::resolveProjectRoot();
            $results = array_map(static fn (array $case): array => self::validate($root, $case), $manifest['cases']);
        } catch (InstallerFailure $exception) {
            fwrite(STDERR, $exception->getMessage() . PHP_EOL);

            return 1;
        }

        echo json_encode(['version' => 1, 'tasks' => $results], CommandOptions::JSON_FLAGS) . PHP_EOL;

        return 0;
    }

    /**
     * @return array{cases: list<array{id: string, base: string, solution: string, prompt: string, hidden_test: string}>}
     */
    private static function manifest(string $location): array
    {
        try {
            $manifest = is_file($location) ? json_decode((string) file_get_contents($location), associative: true, flags: JSON_THROW_ON_ERROR) : null;
        } catch (JsonException) {
            $manifest = null;
        }

        if (!is_array($manifest)
            || ($manifest['version'] ?? null) !== 1
            || ($manifest['trusted'] ?? null) !== true
            || !is_array($manifest['cases'] ?? null)
        ) {
            throw new InstallerFailure('The benchmark manifest must be a trusted version 1 JSON object with cases.');
        }

        $cases = [];

        foreach ($manifest['cases'] as $case) {
            if (!is_array($case) || !is_string($case['id'] ?? null) || !is_string($case['base'] ?? null)
                || !is_string($case['solution'] ?? null) || !is_string($case['prompt'] ?? null) || !is_string($case['hidden_test'] ?? null)
                || preg_match('/\A[a-z0-9][a-z0-9-]{0,62}\z/', $case['id']) !== 1
                || preg_match('/\A[0-9a-f]{40}\z/', $case['base']) !== 1 || preg_match('/\A[0-9a-f]{40}\z/', $case['solution']) !== 1
                || !self::hiddenTestPath($case['hidden_test'])
            ) {
                throw new InstallerFailure('Each benchmark case needs a safe id, exact base and solution revisions, prompt, and hidden test path.');
            }

            $cases[] = $case;
        }

        return ['cases' => $cases];
    }

    private static function hiddenTestPath(string $path): bool
    {
        return preg_match('~\Abench/tests/[A-Za-z0-9._/-]+\.php\z~', $path) === 1 && !str_contains($path, '..');
    }

    /**
     * @param array{id: string, base: string, solution: string, prompt: string, hidden_test: string} $case
     * @return array{id: string, status: string, reason?: string, prompt?: string, base?: string, solution?: string}
     */
    private static function validate(string $root, array $case): array
    {
        if (!is_file($root . '/' . $case['hidden_test'])
            || !self::isAncestor($root, $case['base'], $case['solution'])
            || !self::isAncestor($root, $case['solution'], 'HEAD')
        ) {
            return ['id' => $case['id'], 'status' => 'rejected', 'reason' => 'untrusted revision or unavailable hidden test'];
        }

        $outcomes = [];

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $outcomes[] = [self::runTest($root, $case['base'], $case['hidden_test']), self::runTest($root, $case['solution'], $case['hidden_test'])];
        }

        if ($outcomes[0] !== $outcomes[1]) {
            return ['id' => $case['id'], 'status' => 'rejected', 'reason' => 'unstable hidden test'];
        }

        if ($outcomes[0] !== [false, true]) {
            return ['id' => $case['id'], 'status' => 'rejected', 'reason' => 'hidden test does not fail on base and pass on solution'];
        }

        return ['id' => $case['id'], 'status' => 'accepted', 'prompt' => $case['prompt'], 'base' => $case['base'], 'solution' => $case['solution']];
    }

    private static function isAncestor(string $root, string $ancestor, string $descendant): bool
    {
        return self::process(['git', '-C', $root, 'merge-base', '--is-ancestor', $ancestor, $descendant], $root) === 0;
    }

    private static function runTest(string $root, string $revision, string $test): bool
    {
        $directory = sys_get_temp_dir() . '/ai-olympus-bench-' . bin2hex(random_bytes(8));

        try {
            if (self::process(['git', '-C', $root, 'worktree', 'add', '--detach', $directory, $revision], $root) !== 0) {
                return false;
            }

            return self::process([PHP_BINARY, $root . '/' . $test], $directory) === 0;
        } finally {
            self::process(['git', '-C', $root, 'worktree', 'remove', '--force', $directory], $root);
        }
    }

    /**
     * @param list<string> $command
     */
    private static function process(array $command, string $directory): int
    {
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $directory, [
            'GIT_CONFIG_GLOBAL' => '/dev/null',
            'GIT_CONFIG_NOSYSTEM' => '1',
            'GIT_TERMINAL_PROMPT' => '0',
            'HOME' => sys_get_temp_dir(),
            'PATH' => '/usr/bin:/bin',
        ]);

        if (!is_resource($process)) {
            return 1;
        }

        foreach ($pipes as $pipe) {
            stream_set_blocking($pipe, enable: false);
        }

        $timedOut = false;
        $startedAt = microtime(as_float: true);

        do {
            foreach ($pipes as $pipe) {
                stream_get_contents($pipe);
            }

            $status = proc_get_status($process);

            if ($status['running'] && microtime(as_float: true) - $startedAt > self::TEST_TIMEOUT_SECONDS) {
                proc_terminate($process);
                $timedOut = true;
            }

            if ($status['running']) {
                usleep(10_000);
            }
        } while ($status['running'] && !$timedOut);

        foreach ($pipes as $pipe) {
            fclose($pipe);
        }

        $code = proc_close($process);

        return $timedOut ? 1 : $code;
    }

}
