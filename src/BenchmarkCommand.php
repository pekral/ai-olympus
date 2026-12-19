<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

use JsonException;

final class BenchmarkCommand
{

    private const USAGE = 'Usage: ai-olympus bench validate <manifest.json> --agent-output <file.json> --private-output <file.json>';

    private const TEST_TIMEOUT_SECONDS = 30;

    private const ASSERTION_FAILURE_EXIT_CODE = 1;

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

            $outputs = self::assertOutput($root, $agentOutput, $privateOutput);
            $results = array_map(static fn (array $case): array => self::validate($root, $case, $manifest['approved_ref']), $manifest['cases']);
            self::write($outputs['agent'], $agentOutput, ['version' => 1, 'tasks' => array_values(array_filter(array_column($results, 'agent')))]);
            self::write($outputs['private'], $privateOutput, ['version' => 1, 'tasks' => array_column($results, 'private')]);
        } catch (InstallerFailure $exception) {
            fwrite(STDERR, $exception->getMessage() . PHP_EOL);

            return 1;
        }

        echo json_encode(['agent_output' => $agentOutput, 'private_output' => $privateOutput], CommandOptions::JSON_FLAGS) . PHP_EOL;

        return 0;
    }

    /**
     * @return array{approved_ref: string, cases: list<array{id: string, base: string, solution: string, prompt: string, hidden_test: string}>}
     */
    private static function manifest(string $location): array
    {
        $manifest = self::loadManifest($location);

        $approvedRef = self::approvedRef($manifest);
        $sourceCases = self::trustedCases($manifest);

        if ($approvedRef === null || $sourceCases === null) {
            throw new InstallerFailure('The benchmark manifest must be a trusted version 1 JSON object with cases.');
        }

        $cases = [];

        foreach ($sourceCases as $sourceCase) {
            $case = self::case($sourceCase);

            if ($case === null) {
                throw new InstallerFailure('Each benchmark case needs a safe id, exact base and solution revisions, prompt, and hidden test path.');
            }

            $cases[] = $case;
        }

        return ['approved_ref' => $approvedRef, 'cases' => $cases];
    }

    private static function loadManifest(string $location): mixed
    {
        try {
            return is_file($location) ? json_decode((string) file_get_contents($location), associative: true, flags: JSON_THROW_ON_ERROR) : null;
        } catch (JsonException) {
            return null;
        }
    }

    private static function approvedRef(mixed $manifest): ?string
    {
        $approvedRef = is_array($manifest) ? $manifest['approved_ref'] ?? null : null;

        return is_string($approvedRef) && self::revision($approvedRef) ? $approvedRef : null;
    }

    /**
     * @return list<mixed>|null
     */
    private static function trustedCases(mixed $manifest): ?array
    {
        $sourceCases = is_array($manifest) ? $manifest['cases'] ?? null : null;

        if (!is_array($manifest)
            || ($manifest['version'] ?? null) !== 1
            || ($manifest['trusted'] ?? null) !== true
            || !is_array($sourceCases)
            || !array_is_list($sourceCases)
        ) {
            return null;
        }

        $cases = [];

        foreach ($sourceCases as $case) {
            $cases[] = $case;
        }

        return $cases;
    }

    /**
     * @return array{id: string, base: string, solution: string, prompt: string, hidden_test: string}|null
     */
    private static function case(mixed $case): ?array
    {
        if (!is_array($case)) {
            return null;
        }

        $values = self::stringCaseValues($case);

        if ($values === null || !self::validStringCase(...$values)) {
            return null;
        }

        [$id, $base, $solution, $prompt, $hiddenTest] = $values;

        return ['id' => $id, 'base' => $base, 'solution' => $solution, 'prompt' => $prompt, 'hidden_test' => $hiddenTest];
    }

    /**
     * @param array<mixed> $case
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
    private static function validate(string $root, array $case, string $approvedRef): array
    {
        if (!is_file($root . '/' . $case['hidden_test'])
            || !self::isAncestor($root, $case['base'], $case['solution'])
            || !self::isAncestor($root, $case['solution'], $approvedRef)
        ) {
            return self::rejected($case, 'untrusted revision or unavailable hidden test');
        }

        if (self::revisionHasPath($root, $case['base'], $case['hidden_test'])) {
            return self::rejected($case, 'agent base contains the private hidden test');
        }

        $outcomes = [];

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $outcomes[] = [self::runTest($root, $case['base'], $case['hidden_test']), self::runTest($root, $case['solution'], $case['hidden_test'])];
        }

        if (in_array(needle: null, haystack: $outcomes[0], strict: true) || in_array(needle: null, haystack: $outcomes[1], strict: true)) {
            return self::rejected($case, 'hidden test execution failed');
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

    /**
     * @return array{agent: string, private: string}
     */
    private static function assertOutput(string $root, string $agentOutput, string $privateOutput): array
    {
        $agentTarget = self::outputTarget($root, $agentOutput);
        $privateTarget = self::outputTarget($root, $privateOutput);

        if ($agentTarget === $privateTarget) {
            throw new InstallerFailure('Benchmark agent and private outputs must be different files.');
        }

        return ['agent' => $agentTarget, 'private' => $privateTarget];
    }

    private static function outputTarget(string $root, string $location): string
    {
        $segments = explode('/', $location);
        $canonicalRoot = realpath($root);

        if (preg_match('~\A\.(?:claude|codex)/run/bench/[A-Za-z0-9._/-]+\.json\z~', $location) !== 1
            || in_array('', $segments, strict: true)
            || in_array('.', $segments, strict: true)
            || in_array('..', $segments, strict: true)
            || CommandOptions::containsLink($root, $location)
            || !CommandOptions::isIgnored($root, $location)
            || $canonicalRoot === false
        ) {
            throw new InstallerFailure('Benchmark outputs must be distinct git-ignored JSON files below .claude/run/bench or .codex/run/bench.');
        }

        return $canonicalRoot . '/' . implode('/', $segments);
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function write(string $target, string $location, array $data): void
    {
        InstallerPath::ensureDirectory(dirname($target));

        if (is_dir($target) || file_put_contents($target, json_encode($data, CommandOptions::JSON_FLAGS | JSON_PRETTY_PRINT) . PHP_EOL) === false) {
            throw new InstallerFailure('Cannot write benchmark output ' . $location . '.');
        }
    }

    private static function isAncestor(string $root, string $ancestor, string $descendant): bool
    {
        return self::process(['git', '-C', $root, 'merge-base', '--is-ancestor', $ancestor, $descendant], $root) === 0;
    }

    private static function revisionHasPath(string $root, string $revision, string $path): bool
    {
        return self::process(['git', '-C', $root, 'cat-file', '-e', $revision . ':' . $path], $root) === 0;
    }

    private static function runTest(string $root, string $revision, string $test): ?bool
    {
        $directory = sys_get_temp_dir() . '/ai-olympus-bench-' . bin2hex(random_bytes(8));
        $result = null;
        $removed = null;

        try {
            if (self::process(['git', '-C', $root, 'worktree', 'add', '--detach', $directory, $revision], $root) === 0) {
                $result = self::assertionResult(self::process([PHP_BINARY, $root . '/' . $test], $directory));
            }
        } finally {
            $removed = self::process(['git', '-C', $root, 'worktree', 'remove', '--force', $directory], $root);
        }

        return $removed === 0 ? $result : null;
    }

    private static function assertionResult(?int $exitCode): ?bool
    {
        return match ($exitCode) {
            0 => true,
            self::ASSERTION_FAILURE_EXIT_CODE => false,
            default => null,
        };
    }

    /**
     * @param list<string> $command
     */
    private static function process(array $command, string $directory): ?int
    {
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $directory, [
            'GIT_CONFIG_GLOBAL' => '/dev/null',
            'GIT_CONFIG_NOSYSTEM' => '1',
            'GIT_TERMINAL_PROMPT' => '0',
            'HOME' => sys_get_temp_dir(),
            'PATH' => '/usr/bin:/bin',
        ]);

        return is_resource($process) ? self::finish($process, $pipes) : null;
    }

    /**
     * @param resource $process
     * @param array<int, resource> $pipes
     */
    private static function finish($process, array $pipes): ?int
    {
        $exitCode = self::wait($process, $pipes);
        self::close($pipes);
        proc_close($process);

        return $exitCode;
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
    private static function wait($process, array $pipes): ?int
    {
        self::nonBlocking($pipes);
        $startedAt = microtime(as_float: true);

        do {
            foreach ($pipes as $pipe) {
                stream_get_contents($pipe);
            }

            $status = proc_get_status($process);
            $running = $status['running'] === true;
            $timedOut = self::terminateTimedOut($process, $running, $startedAt);
            $exitCode = $status['exitcode'];

            if ($running && !$timedOut) {
                usleep(10_000);
            }
        } while ($running && !$timedOut);

        return $timedOut ? null : $exitCode;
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
