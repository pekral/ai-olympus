<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

final class InstallerAntigravity
{

    private const MAX_RULE_BYTES = 24_000;

    public static function install(string $root, bool $force, bool $prune): SyncCounts
    {
        $target = $root . '/.agents';
        $rules = self::rules(InstallerPath::resolveRulesSource($root));
        $agentsSource = InstallerPath::resolveAgentsSource();
        $agents = $agentsSource === null ? [] : self::agents($agentsSource);
        $files = $rules + ['rules/ai-olympus-compatibility.md' => self::compatibilityRule()] + $agents;

        return InstallerGeneratedFiles::sync(
            $root,
            $target,
            $files,
            new GeneratedFilesSyncOptions(['rules', 'agents'], $force, $prune),
        );
    }

    /**
     * @return array<string, string>
     */
    private static function rules(string $source): array
    {
        $rules = [];
        $entries = [];

        foreach (InstallerPruner::listSourceFiles($source) as $relativePath) {
            if (!str_ends_with($relativePath, '.md')) {
                continue;
            }

            $content = self::readSource($source . '/' . $relativePath);

            foreach (self::antigravityRules($content, $relativePath) as $targetPath => $generatedRule) {
                $rules[$targetPath] = $generatedRule;

                if (dirname($relativePath) !== '.') {
                    $entries[] = ['path' => '.agents/' . $targetPath];
                }
            }
        }

        usort($entries, static fn (array $left, array $right): int => $left['path'] <=> $right['path']);

        return ['rules.json' => json_encode(['entries' => $entries], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL] + $rules;
    }

    private static function readSource(string $path): string
    {
        $content = file_get_contents($path);

        if ($content === false) {
            throw new InstallerFailure("Cannot read Antigravity source: {$path}.");
        }

        return $content;
    }

    /**
     * @return array<string, string>
     */
    private static function antigravityRules(string $content, string $relativePath): array
    {
        [$frontMatter, $body] = InstallerFrontMatter::split($content, $relativePath);
        $metadata = self::ruleMetadata($frontMatter);
        $target = 'rules/' . $relativePath;

        if (strlen($metadata . $body) <= self::MAX_RULE_BYTES) {
            return [$target => $metadata . $body];
        }

        $budget = self::MAX_RULE_BYTES - strlen($metadata);

        if ($budget <= 0) {
            throw new InstallerFailure("Antigravity metadata leaves no room for rule {$relativePath}.");
        }

        $parts = self::splitRuleBody($body, $budget, $relativePath);
        $index = $metadata . self::ruleIndex($relativePath, count($parts));

        if (strlen($index) > self::MAX_RULE_BYTES) {
            throw new InstallerFailure("Antigravity rule index exceeds 24000 bytes: {$relativePath}.");
        }

        $files = [$target => $index];

        foreach ($parts as $number => $part) {
            $files['rules/' . self::partPath($relativePath, $number + 1)] = $metadata . $part;
        }

        return $files;
    }

    private static function ruleMetadata(string $frontMatter): string
    {
        $globs = self::antigravityGlobs(InstallerFrontMatter::paths($frontMatter));
        $metadata = $globs === []
            ? ['trigger: always_on']
            : ['trigger: glob', 'globs: ' . json_encode(implode(',', $globs), JSON_THROW_ON_ERROR)];

        return "---\n" . implode("\n", $metadata) . "\n---\n\n";
    }

    private static function ruleIndex(string $relativePath, int $parts): string
    {
        $links = [];

        for ($number = 1; $number <= $parts; $number++) {
            $path = self::partPath($relativePath, $number);
            $links[] = '- [Part ' . $number . '](' . basename($path) . ')';
        }

        return "# Generated rule index\n\nRead the parts below in order.\n\n" . implode("\n", $links) . "\n";
    }

    private static function partPath(string $relativePath, int $number): string
    {
        return substr($relativePath, 0, -3) . '.part-' . str_pad((string) $number, 3, '0', STR_PAD_LEFT) . '.md';
    }

    /**
     * @return array<int, string>
     */
    private static function splitRuleBody(string $body, int $limit, string $relativePath): array
    {
        $parts = [];
        $offset = 0;
        $length = strlen($body);

        while ($offset < $length) {
            $window = substr($body, $offset, $limit);
            $end = self::utf8Boundary($body, $offset + self::partLength($window));

            if ($end <= $offset) {
                throw new InstallerFailure("Cannot fit a UTF-8 character in Antigravity rule {$relativePath}.");
            }

            $parts[] = substr($body, $offset, $end - $offset);
            $offset = $end;
        }

        return $parts;
    }

    private static function partLength(string $window): int
    {
        $length = strlen($window);

        foreach (["\n\n", "\n"] as $separator) {
            $boundary = strrpos($window, $separator);

            if ($boundary !== false && $boundary > intdiv($length, 2)) {
                return $boundary + strlen($separator);
            }
        }

        return $length;
    }

    private static function utf8Boundary(string $content, int $offset): int
    {
        while ($offset > 0 && $offset < strlen($content) && (ord($content[$offset]) & 0xc0) === 0x80) {
            $offset--;
        }

        return $offset;
    }

    /**
     * @return array<string, string>
     */
    private static function agents(string $source): array
    {
        $agents = [];

        foreach (InstallerPruner::listSourceFiles($source) as $relativePath) {
            if (dirname($relativePath) !== '.' || !str_ends_with($relativePath, '.md')) {
                continue;
            }

            $content = self::readSource($source . '/' . $relativePath);

            [$frontMatter, $body] = InstallerFrontMatter::split($content, $relativePath);
            $name = InstallerFrontMatter::value($frontMatter, 'name', $relativePath);
            $description = InstallerFrontMatter::value($frontMatter, 'description', $relativePath);
            $agents['agents/' . $relativePath] = "---\nname: " . json_encode($name, JSON_THROW_ON_ERROR)
                . "\ndescription: " . json_encode($description, JSON_THROW_ON_ERROR)
                . "\nmodel: inherit\n---\n\n"
                . self::agentBootstrap()
                . self::antigravityPaths($body);
        }

        return $agents;
    }

    private static function agentBootstrap(): string
    {
        return "## Antigravity compatibility\n\n"
            . "The always-on `.agents/rules/ai-olympus-compatibility.md` defines aliases and the private-write preflight.\n"
            . 'It applies to this wrapper and every imported shared contract. '
            . 'The Task bridge maps canonical `Task` availability and dispatch to documented `invoke_subagent`; '
            . "wait for its completed handoff before the next pipeline step.\n\n";
    }

    private static function compatibilityRule(): string
    {
        return "---\ntrigger: always_on\n---\n\n"
            . "# AI Olympus Antigravity compatibility\n\n"
            . "Apply these aliases in native Antigravity entries and every imported shared role, skill, rule, or command contract:\n"
            . "- `agents/<name>.md` → `.agents/agents/<name>.md`\n"
            . "- `@rules/<path>`, `<rules>/<path>`, `.claude/rules/<path>`, and `.codex/rules/<path>`\n"
            . "  → `.agents/rules/<path>`\n"
            . "- `@skills/<path>`, `<skills>/<path>`, `skills/<path>`, and `.claude/skills/<path>`\n"
            . "  → `.agents/skills/<path>`\n"
            . "- `@commands/<path>`, `<commands>/<path>`, `commands/<path>`, `.claude/commands/<path>`,\n"
            . "  and `.claude/command-support/<path>` → `.codex/commands/<path>`\n"
            . "- `.claude/run/` and `.codex/run/` → `.codex/run/`\n\n"
            . "Native workflows are deprecated; invoke the matching shared skill.\n\n"
            . "## Task bridge\n\n"
            . 'When the canonical `krang` contract checks `Task` availability, check that Antigravity exposes documented `invoke_subagent`; '
            . 'otherwise stop `Blocked: invoke_subagent unavailable`. '
            . 'Map a canonical `Task` dispatch to that native tool, using only fields the native tool documentation exposes for this session. '
            . "Do not pass Claude-only `Task` fields, including `run_in_background`, model names, tool lists, or permission flags.\n\n"
            . '`invoke_subagent` starts work asynchronously. A canonical `run_in_background: false` is a blocking requirement, not a native argument: '
            . 'wait for Antigravity\'s documented completion notification, read the completed handoff, '
            . 'and only then start the next pipeline step. '
            . 'No separate wait-tool name or wait-argument schema is verified here; do not invent one. '
            . "If the completion notification or completed handoff is unavailable, stop `Blocked` instead of treating the start response as completion.\n\n"
            . "## Private run-write preflight\n\n"
            . 'Immediately before every write below `.codex/run`, replace `<target>` with the concrete relative write target. '
            . 'From the consumer repository root, run `bash -c \'. .codex/commands/_shared/gate-record.sh; '
            . 'gate_scratch_path antigravity-private-run .codex/run .codex/run .codex/run/.antigravity-private-probe "$1" '
            . '&& gate_no_symlink "$1"\' -- .codex/run/<target>`. '
            . "This pure guard performs no data access or write. It requires git-ignored root and target paths.\n"
            . "It also requires an untracked root and no symbolic-link component. On failure, do not write private artifacts.\n";
    }

    /**
     * @param array<int, string> $globs
     * @return array<int, string>
     */
    private static function antigravityGlobs(array $globs): array
    {
        return array_map(
            static fn (string $glob): string => str_replace(
                ['.claude/run/', '.codex/run/', '.claude/rules/', '.codex/rules/'],
                ['.codex/run/', '.codex/run/', '.agents/rules/', '.agents/rules/'],
                $glob,
            ),
            $globs,
        );
    }

    private static function antigravityPaths(string $body): string
    {
        $body = str_replace(
            [
                '.claude/run/', '.codex/run/',
                '.claude/rules/', '.codex/rules/', '@rules/', '<rules>/',
                '.claude/skills/', '@skills/', '<skills>/',
                '.claude/commands/', '.claude/command-support/', '@commands/', '<commands>/',
                'agents/<name>.md',
            ],
            [
                '.codex/run/', '.codex/run/',
                '.agents/rules/', '.agents/rules/', '.agents/rules/', '.agents/rules/',
                '.agents/skills/', '.agents/skills/', '.agents/skills/',
                '.codex/commands/', '.codex/commands/', '.codex/commands/', '.codex/commands/',
                '.agents/agents/<name>.md',
            ],
            $body,
        );
        $body = preg_replace('~(?<![./@])skills/~', '.agents/skills/', $body) ?? $body;
        $body = preg_replace('~(?<![./@])commands/~', '.codex/commands/', $body) ?? $body;

        return preg_replace('~(?<![./])agents/([A-Za-z0-9_-]+\\.md)~', '.agents/agents/$1', $body) ?? $body;
    }

}
