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
        $reason = self::validationFailure($root, $case, $approvedRef);

        if ($reason !== null) {
            return self::rejected($case, $reason);
        }

        return self::validateOutcomes($root, $case);
    }

    /**
     * @param array{id: string, base: string, solution: string, prompt: string, hidden_test: string} $case
     */
    private static function validationFailure(string $root, array $case, string $approvedRef): ?string
    {
        if (!is_file($root . '/' . $case['hidden_test'])
            || !self::isAncestor($root, $case['base'], $case['solution'])
            || !self::isAncestor($root, $case['solution'], $approvedRef)
        ) {
            return 'untrusted revision or unavailable hidden test';
        }

        return self::revisionHasPath($root, $case['base'], $case['hidden_test'])
            ? 'agent base contains the private hidden test'
            : null;
    }

    /**
     * @param array{id: string, base: string, solution: string, prompt: string, hidden_test: string} $case
     * @return array{agent: array{id: string, prompt: string, base: string}|null, private: array{id: string, status: string, solution: string, hidden_test: string, reason?: string}}
     */
    private static function validateOutcomes(string $root, array $case): array
    {
        $outcomes = self::outcomes($root, $case);

        if (self::executionFailed($outcomes)) {
            return self::rejected($case, 'hidden test execution failed');
        }

        if ($outcomes[0] !== $outcomes[1]) {
            return self::rejected($case, 'unstable hidden test');
        }

        return $outcomes[0] === [false, true]
            ? ['agent' => self::agentTask($case), 'private' => self::acceptedTask($case)]
            : self::rejected($case, 'hidden test does not fail on base and pass on solution');
    }

    /**
     * @param array{id: string, base: string, solution: string, prompt: string, hidden_test: string} $case
     * @return list<array{?bool, ?bool}>
     */
    private static function outcomes(string $root, array $case): array
    {
        $outcomes = [];

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $outcomes[] = [self::runTest($root, $case['base'], $case['hidden_test']), self::runTest($root, $case['solution'], $case['hidden_test'])];
        }

        return $outcomes;
    }

    /**
     * @param list<array{?bool, ?bool}> $outcomes
     */
    private static function executionFailed(array $outcomes): bool
    {
        return in_array(needle: null, haystack: $outcomes[0], strict: true)
            || in_array(needle: null, haystack: $outcomes[1], strict: true);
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
        return BenchmarkProcess::run(['git', '-C', $root, 'merge-base', '--is-ancestor', $ancestor, $descendant], $root, self::TEST_TIMEOUT_SECONDS) === 0;
    }

    private static function revisionHasPath(string $root, string $revision, string $path): bool
    {
        return BenchmarkProcess::run(['git', '-C', $root, 'cat-file', '-e', $revision . ':' . $path], $root, self::TEST_TIMEOUT_SECONDS) === 0;
    }

    private static function runTest(string $root, string $revision, string $test): ?bool
    {
        $directory = sys_get_temp_dir() . '/ai-olympus-bench-' . bin2hex(random_bytes(8));
        $result = null;
        $removed = null;

        try {
            $created = BenchmarkProcess::run(
                ['git', '-C', $root, 'worktree', 'add', '--detach', $directory, $revision],
                $root,
                self::TEST_TIMEOUT_SECONDS,
            );

            if ($created === 0) {
                $result = BenchmarkProcess::testResult(BenchmarkProcess::run([PHP_BINARY, $root . '/' . $test], $directory, self::TEST_TIMEOUT_SECONDS));
            }
        } finally {
            $removed = BenchmarkProcess::run(['git', '-C', $root, 'worktree', 'remove', '--force', $directory], $root, self::TEST_TIMEOUT_SECONDS);
        }

        return $removed === 0 ? $result : null;
    }

}
