<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

final class InstallerCursor
{

    public static function install(string $root, bool $force, bool $prune): SyncCounts
    {
        $target = $root . '/.cursor';
        $rules = self::rules(InstallerPath::resolveRulesSource($root));
        $compatibility = ['rules/ai-olympus-compatibility.mdc' => self::compatibilityRule()];
        $agentsSource = InstallerPath::resolveAgentsSource();
        $agents = $agentsSource === null ? [] : self::agents($agentsSource);
        $files = $rules + $compatibility + $agents;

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
        $ruleFiles = array_filter(
            InstallerPruner::listSourceFiles($source),
            static fn (string $relativePath): bool => str_ends_with($relativePath, '.md'),
        );

        foreach ($ruleFiles as $relativePath) {
            $content = file_get_contents($source . '/' . $relativePath);

            if ($content === false) {
                throw InstallerFailure::generatedReadFailed($source . '/' . $relativePath);
            }

            $rules['rules/' . substr($relativePath, 0, -3) . '.mdc'] = self::cursorRule($content, $relativePath);
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    private static function agents(string $source): array
    {
        $agents = [];
        $agentFiles = array_filter(
            InstallerPruner::listSourceFiles($source),
            static fn (string $relativePath): bool => dirname($relativePath) === '.' && str_ends_with($relativePath, '.md'),
        );

        foreach ($agentFiles as $relativePath) {
            $content = file_get_contents($source . '/' . $relativePath);

            if ($content === false) {
                throw InstallerFailure::generatedReadFailed($source . '/' . $relativePath);
            }

            $agents['agents/' . $relativePath] = self::cursorAgent($content, $relativePath);
        }

        return $agents;
    }

    private static function cursorRule(string $content, string $relativePath): string
    {
        [$frontMatter, $body] = InstallerFrontMatter::split($content, $relativePath);
        $description = InstallerFrontMatter::value($frontMatter, 'description', $relativePath);
        $globs = self::cursorGlobs(InstallerFrontMatter::paths($frontMatter));
        $metadata = ['description: ' . json_encode($description, JSON_THROW_ON_ERROR)];

        if ($globs === []) {
            $metadata[] = 'alwaysApply: true';
        } else {
            $metadata[] = 'alwaysApply: false';
            $metadata[] = 'globs: ' . json_encode(implode(',', $globs), JSON_THROW_ON_ERROR);
        }

        return "---\n" . implode("\n", $metadata) . "\n---\n\n" . $body;
    }

    private static function cursorAgent(string $content, string $relativePath): string
    {
        [$frontMatter, $body] = InstallerFrontMatter::split($content, $relativePath);
        $name = InstallerFrontMatter::value($frontMatter, 'name', $relativePath);
        $description = InstallerFrontMatter::value($frontMatter, 'description', $relativePath);

        return "---\nname: " . json_encode($name, JSON_THROW_ON_ERROR)
            . "\ndescription: " . json_encode($description, JSON_THROW_ON_ERROR)
            . "\nmodel: inherit\n---\n\n"
            . self::cursorBootstrap()
            . self::cursorPaths($body);
    }

    private static function cursorBootstrap(): string
    {
        return "## Cursor compatibility\n\n"
            . "The installed always-apply rule `.cursor/rules/ai-olympus-compatibility.mdc` defines aliases and the private-write preflight.\n"
            . "It applies to this wrapper and every imported shared contract.\n\n";
    }

    private static function compatibilityRule(): string
    {
        return "---\ndescription: \"AI Olympus Cursor compatibility aliases\"\nalwaysApply: true\n---\n\n"
            . "# AI Olympus Cursor compatibility\n\n"
            . "Apply these aliases in native Cursor entries and every imported shared role, skill, rule, or command contract:\n"
            . "- `agents/<name>.md` → `.cursor/agents/<name>.md`\n"
            . "- `@rules/<path>.md` and `<rules>/<path>.md` → `.cursor/rules/<path>.mdc`\n"
            . "  `.claude/rules/<path>.md` and `.codex/rules/<path>.md` use the same target.\n"
            . "  Replace a terminal `.md` once and keep a terminal `.mdc` unchanged.\n"
            . "  For example, `@rules/code-review/general.md` → `.cursor/rules/code-review/general.mdc`.\n"
            . "- `@skills/<path>`, `<skills>/<path>`, `skills/<path>`, and `.claude/skills/<path>`\n"
            . "  → `.agents/skills/<path>`\n"
            . "- `@commands/<path>`, `<commands>/<path>`, `commands/<path>`, and `.claude/commands/<path>`\n"
            . "  or `.claude/command-support/<path>` → `.codex/commands/<path>`\n"
            . "- `.claude/run/` and `.codex/run/` → `.codex/run/`\n\n"
            . "Cursor has no documented native project command menu for these workflows; invoke the matching shared skill.\n\n"
            . "## Private run-write preflight\n\n"
            . 'Immediately before every write below `.codex/run`, replace `<target>` with the concrete relative write target. '
            . 'From the consumer repository root, run `bash -c \'. .codex/commands/_shared/gate-record.sh; '
            . 'gate_scratch_path cursor-private-run .codex/run .codex/run .codex/run/.cursor-private-probe "$1" '
            . '&& gate_no_symlink "$1"\' -- .codex/run/<target>`. '
            . "This pure guard performs no data access or write. It requires git-ignored root and target paths.\n"
            . "It also requires an untracked root and no symbolic-link component. On failure, do not write private artifacts.\n";
    }

    private static function cursorPaths(string $body): string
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
                '.cursor/rules/', '.cursor/rules/', '.cursor/rules/', '.cursor/rules/',
                '.agents/skills/', '.agents/skills/', '.agents/skills/',
                '.codex/commands/', '.codex/commands/', '.codex/commands/', '.codex/commands/',
                '.cursor/agents/<name>.md',
            ],
            $body,
        );
        $body = preg_replace('~(?<![./@])skills/~', '.agents/skills/', $body) ?? $body;
        $body = preg_replace('~(?<![./@])commands/~', '.codex/commands/', $body) ?? $body;
        $body = preg_replace('~(?<![./])agents/([A-Za-z0-9_-]+\\.md)~', '.cursor/agents/$1', $body) ?? $body;

        return preg_replace_callback(
            '~\\.cursor/rules/([A-Za-z0-9_./-]+)\\.md~',
            static fn (array $matches): string => '.cursor/rules/' . $matches[1] . '.mdc',
            $body,
        ) ?? $body;
    }

    /**
     * @param array<int, string> $globs
     * @return array<int, string>
     */
    private static function cursorGlobs(array $globs): array
    {
        return array_map(
            static fn (string $glob): string => str_replace(
                ['.claude/run/', '.codex/run/', '.claude/rules/', '.codex/rules/'],
                ['.codex/run/', '.codex/run/', '.cursor/rules/', '.cursor/rules/'],
                $glob,
            ),
            $globs,
        );
    }

}
