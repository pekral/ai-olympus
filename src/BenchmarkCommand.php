<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

use JsonException;

final class BenchmarkCommand
{

    private const USAGE = 'Usage: ai-olympus bench validate <manifest.json> --agent-output <file.json> --private-output <file.json>';

    private const TEST_TIMEOUT_SECONDS = 30;

    /**
     * @param array<int, string> $argv
     */
    public static function run(array $argv): int
    {
        $flags = ($argv[2] ?? null) === 'validate' && isset($argv[3])
            ? CommandOptions::flags(array_slice($argv, 4), ['--agent-output', '--private-output'])
            : null;

        if ($flags === null || !isset($flags['--agent-output'], $flags['--private-output'])) {
            fwrite(STDERR, self::USAGE . PHP_EOL);

            return 1;
        }

        try {
            $manifest = self::manifest($argv[3]);
            $root = InstallerPath::resolveProjectRoot();
            $agentOutput = $flags['--agent-output'][0];
            $privateOutput = $flags['--private-output'][0];
            self::assertOutput($root, $agentOutput, $privateOutput);
            $results = array_map(static fn (array $case): array => self::validate($root, $case), $manifest['cases']);
            self::write($root, $agentOutput, ['version' => 1, 'tasks' => array_values(array_filter(array_column($results, 'agent')))]);
            self::write($root, $privateOutput, ['version' => 1, 'tasks' => array_column($results, 'private')]);
        } catch (InstallerFailure $exception) {
            fwrite(STDERR, $exception->getMessage() . PHP_EOL);

            return 1;
        }

        echo json_encode(['agent_output' => $agentOutput, 'private_output' => $privateOutput], CommandOptions::JSON_FLAGS) . PHP_EOL;

        return 0;
    }

    /**
     * @return array{cases: list<array{id: string, base: string, solution: string, prompt: string, hidden_test: string}>}
     */
    private static function manifest(string $location): array
    {
        $manifest = self::loadManifest($location);

        if (!self::trustedManifest($manifest)) {
            throw new InstallerFailure('The benchmark manifest must be a trusted version 1 JSON object with cases.');
        }

        $cases = [];

        foreach ($manifest['cases'] as $case) {
            if (!self::validCase($case)) {
                throw new InstallerFailure('Each benchmark case needs a safe id, exact base and solution revisions, prompt, and hidden test path.');
            }

            $cases[] = $case;
        }

        return ['cases' => $cases];
    }

    private static function loadManifest(string $location): mixed
    {
        try {
            return is_file($location) ? json_decode((string) file_get_contents($location), associative: true, flags: JSON_THROW_ON_ERROR) : null;
        } catch (JsonException) {
            return null;
        }
    }

    private static function trustedManifest(mixed $manifest): bool
    {
        return is_array($manifest)
            && ($manifest['version'] ?? null) === 1
            && ($manifest['trusted'] ?? null) === true
            && is_array($manifest['cases'] ?? null);
    }

    private static function validCase(mixed $case): bool
    {
        return is_array($case) && self::validCaseValues($case);
    }

    /**
     * @param array<string, mixed> $case
     */
    private static function validCaseValues(array $case): bool
    {
        $values = self::stringCaseValues($case);

        return $values !== null && self::validStringCase(...$values);
    }

    /**
     * @param array<string, mixed> $case
     * @return array{string, string, string, string, string}|null
     */
    private static function stringCaseValues(array $case): ?array
    {
        $id = $case['id'] ?? null;
        $base = $case['base'] ?? null;
        $solution = $case['solution'] ?? null;
        $prompt = $case['prompt'] ?? null;
        $hiddenTest = $case['hidden_test'] ?? null;

        if (!is_string($id) || !is_string($base) || !is_string($solution) || !is_string($prompt) || !is_string($hiddenTest)) {
            return null;
        }

        return [$id, $base, $solution, $prompt, $hiddenTest];
    }

    private static function validStringCase(string $id, string $base, string $solution, string $prompt, string $hiddenTest): bool
    {
        return self::identifier($id)
            && self::revision($base)
            && self::revision($solution)
            && self::hiddenTestPath($hiddenTest)
            && self::agentVisiblePrompt($prompt, $solution, $hiddenTest);
    }

    private static function identifier(string $id): bool
    {
        return preg_match('/\A[a-z0-9][a-z0-9-]{0,62}\z/', $id) === 1;
    }

    private static function revision(string $revision): bool
    {
        return preg_match('/\A[0-9a-f]{40}\z/', $revision) === 1;
    }

    private static function agentVisiblePrompt(string $prompt, string $solution, string $hiddenTest): bool
    {
        return stripos($prompt, $solution) === false && stripos($prompt, $hiddenTest) === false;
    }

    private static function hiddenTestPath(string $path): bool
    {
        return preg_match('~\Abench/tests/[A-Za-z0-9._/-]+\.php\z~', $path) === 1 && !str_contains($path, '..');
    }

    /**
     * @param array{id: string, base: string, solution: string, prompt: string, hidden_test: string} $case
     * @return array{agent: array{id: string, prompt: string, base: string}|null, private: array{id: string, status: string, solution: string, hidden_test: string, reason?: string}}
     */
    private static function validate(string $root, array $case): array
    {
        if (!is_file($root . '/' . $case['hidden_test'])
            || !self::isAncestor($root, $case['base'], $case['solution'])
            || !self::isAncestor($root, $case['solution'], 'HEAD')
        ) {
            return self::rejected($case, 'untrusted revision or unavailable hidden test');
        }

        $outcomes = [];

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $outcomes[] = [self::runTest($root, $case['base'], $case['hidden_test']), self::runTest($root, $case['solution'], $case['hidden_test'])];
        }

        if ($outcomes[0] !== $outcomes[1]) {
            return self::rejected($case, 'unstable hidden test');
        }

        if ($outcomes[0] !== [false, true]) {
            return self::rejected($case, 'hidden test does not fail on base and pass on solution');
        }

        return ['agent' => self::agentTask($case), 'private' => self::acceptedTask($case)];
    }

    /**
     * @param array{id: string, base: string, solution: string, prompt: string, hidden_test: string} $case
     * @return array{agent: null, private: array{id: string, status: string, solution: string, hidden_test: string, reason: string}}
     */
    private static function rejected(array $case, string $reason): array
    {
        return ['agent' => null, 'private' => self::rejectedTask($case, $reason)];
    }

    /**
     * @param array{id: string, base: string, solution: string, prompt: string, hidden_test: string} $case
     * @return array{id: string, prompt: string, base: string}
     */
    private static function agentTask(array $case): array
    {
        return ['id' => $case['id'], 'prompt' => $case['prompt'], 'base' => $case['base']];
    }

    /**
     * @param array{id: string, base: string, solution: string, prompt: string, hidden_test: string} $case
     * @return array{id: string, status: string, solution: string, hidden_test: string, reason?: string}
     */
    private static function acceptedTask(array $case): array
    {
        return ['id' => $case['id'], 'status' => 'accepted', 'solution' => $case['solution'], 'hidden_test' => $case['hidden_test']];
    }

    /**
     * @param array{id: string, base: string, solution: string, prompt: string, hidden_test: string} $case
     * @return array{id: string, status: string, solution: string, hidden_test: string, reason: string}
     */
    private static function rejectedTask(array $case, string $reason): array
    {
        return ['id' => $case['id'], 'status' => 'rejected', 'solution' => $case['solution'], 'hidden_test' => $case['hidden_test'], 'reason' => $reason];
    }

    private static function assertOutput(string $root, string $agentOutput, string $privateOutput): void
    {
        foreach ([$agentOutput, $privateOutput] as $location) {
            if (!preg_match('~\A\.(?:claude|codex)/run/bench/[A-Za-z0-9._/-]+\.json\z~', $location)
                || str_contains($location, '..')
                || CommandOptions::containsLink($root, $location)
                || !CommandOptions::isIgnored($root, $location)
            ) {
                throw new InstallerFailure('Benchmark outputs must be distinct git-ignored JSON files below .claude/run/bench or .codex/run/bench.');
            }
        }

        if ($agentOutput === $privateOutput) {
            throw new InstallerFailure('Benchmark agent and private outputs must be different files.');
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function write(string $root, string $location, array $data): void
    {
        InstallerPath::ensureDirectory(dirname($root . '/' . $location));
        $target = $root . '/' . $location;

        if (is_dir($target) || file_put_contents($target, json_encode($data, CommandOptions::JSON_FLAGS | JSON_PRETTY_PRINT) . PHP_EOL) === false) {
            throw new InstallerFailure('Cannot write benchmark output ' . $location . '.');
        }
    }

    private static function isAncestor(string $root, string $ancestor, string $descendant): bool
    {
        return self::process(['git', '-C', $root, 'merge-base', '--is-ancestor', $ancestor, $descendant], $root) === 0;
    }

    private static function runTest(string $root, string $revision, string $test): bool
    {
        $directory = sys_get_temp_dir() . '/ai-olympus-bench-' . bin2hex(random_bytes(8));

        try {
            return self::process(['git', '-C', $root, 'worktree', 'add', '--detach', $directory, $revision], $root) === 0
                && self::process([PHP_BINARY, $root . '/' . $test], $directory) === 0;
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

        return is_resource($process) ? self::finish($process, $pipes) : 1;
    }

    /**
     * @param resource $process
     * @param array<int, resource> $pipes
     */
    private static function finish($process, array $pipes): int
    {
        self::nonBlocking($pipes);
        $timedOut = self::wait($process, $pipes);
        self::close($pipes);

        return $timedOut ? 1 : proc_close($process);
    }

    /**
     * @param array<int, resource> $pipes
     */
    private static function nonBlocking(array $pipes): void
    {
        foreach ($pipes as $pipe) {
            stream_set_blocking($pipe, enable: false);
        }
    }

    /**
     * @param resource $process
     * @param array<int, resource> $pipes
     */
    private static function wait($process, array $pipes): bool
    {
        $startedAt = microtime(as_float: true);

        do {
            foreach ($pipes as $pipe) {
                stream_get_contents($pipe);
            }

            $status = proc_get_status($process);
            $running = $status['running'];
            $timedOut = self::terminateTimedOut($process, $running, $startedAt);

            if ($running && !$timedOut) {
                usleep(10_000);
            }
        } while ($running && !$timedOut);

        return $timedOut;
    }

    /**
     * @param resource $process
     */
    private static function terminateTimedOut($process, bool $running, float $startedAt): bool
    {
        return $running && microtime(as_float: true) - $startedAt > self::TEST_TIMEOUT_SECONDS && proc_terminate($process);
    }

    /**
     * @param array<int, resource> $pipes
     */
    private static function close(array $pipes): void
    {
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }
    }

}
