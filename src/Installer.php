<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

use Symfony\Component\Process\Process;

final class Installer
{

    /**
     * @param array<int, string> $argv
     */
    public static function run(array $argv, ?string $teamBinary = null): int
    {
        $normalizedArgv = InstallerPath::normalizeCliArguments($argv);
        $command = $normalizedArgv[1] ?? 'help';

        if ($command === 'help') {
            return self::showHelp();
        }

        if ($command === 'stats') {
            return self::native(['olympus-stats', ...array_slice($normalizedArgv, 2)], $teamBinary);
        }

        if ($command === 'memory') {
            $binary = self::home() . '/.local/share/ai-olympus/bin/ai-agent-memory';

            if (!is_executable($binary)) {
                fwrite(STDERR, 'Missing ai-agent-memory. Run composer install. Continue without memory.' . PHP_EOL);

                return 2;
            }

            return self::native(['olympus-store', ...array_slice($normalizedArgv, 2)], $binary, InstallerPath::resolveProjectRoot());
        }

        if ($command === 'graph') {
            $binary = self::home() . '/.local/share/ai-olympus/bin/ai-code-graph';

            if (!is_executable($binary)) {
                fwrite(STDERR, 'Missing ai-code-graph. Run composer install.' . PHP_EOL);

                return 1;
            }

            return self::native(['olympus', ...array_slice($normalizedArgv, 2)], $binary, InstallerPath::resolveProjectRoot());
        }

        if ($command !== 'install') {
            fwrite(STDERR, sprintf('Unknown command: %s%s', $command, PHP_EOL));

            return 1;
        }

        $arguments = ['deploy', dirname(__DIR__), InstallerPath::resolveProjectRoot(), ...array_slice($normalizedArgv, 2)];

        return self::native($arguments, $teamBinary);
    }

    private static function home(): string
    {
        return (string) (getenv('HOME') !== false && getenv('HOME') !== '' ? getenv('HOME') : getenv('USERPROFILE'));
    }

    private static function showHelp(): int
    {
        echo "Usage:\n";
        echo "  composer olympus -- install [--force] [--symlink] [--prune] [--global] [--prune-global]\n";
        echo "                                 [--allow-bundled-scripts] [--allow-subagent-writes] [--deny-network-bash]\n";
        echo "                                 [--disable-co-author-attribution]\n\n";
        echo "  composer olympus -- stats [--last=7d|30d|all]\n";
        echo "  composer olympus -- graph build | graph query <path|class|symbol>\n";
        echo '  composer olympus -- memory migrate | memory add --entry <file.json> '
            . '| memory query --role <role> [--path <p> --symbol <s>] '
            . '[--category <category> --cause-key <cause-key>] | memory paths [--update <old>=<new>] '
            . '| memory stats [--offer <slug>...] [--use <slug>...]...' . "\n\n";
        echo "Commands:\n";
        echo "  install                 Install rules, skills, agents, and commands for Claude Code and Codex.\n";
        echo "  stats                   Summarise local orchestration metrics (tiers, dispatches, escalations).\n";
        echo "  graph                   Build the repository knowledge graph, or query one slice of it as JSON.\n";
        echo "  memory                  Migrate, extend, or query the per-user code-review memory (SQLite with FTS5).\n\n";
        self::showInstallOptions();

        return 0;
    }

    private static function showInstallOptions(): void
    {
        echo "Options:\n  --force                 Overwrite existing files.\n";
        echo "  --symlink               Create symlinks instead of copying (falls back to copy on Windows).\n";
        echo "  --prune                 Remove files in target that no longer exist in source.\n";
        echo "  --global                Also install skills to ~/.claude/skills and ~/.agents/skills. Off by default: a home\n";
        echo "                          skill can override a project copy and shadow this checkout everywhere.\n";
        echo "  --prune-global          Remove this package's skills from both home locations so project copies load.\n";
        echo "                          Leaves skills from other sources untouched. Cannot be combined with --global.\n";
        echo "  --allow-bundled-scripts Allow the ai-team github-load and jira-load commands in ~/.claude/settings.json. Opt-in.\n";
        echo "  --disable-co-author-attribution Set includeCoAuthoredBy: false in ~/.claude/settings.json when absent. Opt-in.\n";
        echo "  --allow-subagent-writes Allow dispatched-subagent file writes by adding scoped Edit/Write entries for the project\n";
        echo "                          tree to permissions.allow in .claude/settings.local.json. Opt-in.\n";
        echo "  --deny-network-bash     Deny outbound-network Bash commands (curl, wget, nc, ssh, scp, openssl s_client, ...)\n";
        echo "                          via permissions.deny in .claude/settings.local.json. Opt-in. The rule is session-wide\n";
        echo "                          and project-scoped: within this project it applies to every agent AND to your own\n";
        echo "                          interactive Bash, never per agent. Not an egress control - see SECURITY.md.\n";
    }

    /**
     * @param list<string> $arguments
     */
    private static function native(array $arguments, ?string $binary, ?string $cwd = null): int
    {
        $binary ??= self::home() . '/.local/bin/ai-team';
        $environment = [
            'AI_OLYMPUS_HOME' => getenv('AI_OLYMPUS_HOME'),
            'HOME' => getenv('HOME'),
            'USERPROFILE' => getenv('USERPROFILE'),
        ];
        $process = new Process([$binary, ...$arguments], cwd: $cwd, env: $environment, timeout: null);
        $status = $process->run();
        echo $process->getOutput();
        fwrite(STDERR, $process->getErrorOutput());

        return $status;
    }

}
