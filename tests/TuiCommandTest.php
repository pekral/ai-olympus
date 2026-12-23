<?php

declare(strict_types = 1);

use Pekral\AiOlympus\TuiCommand;
use Symfony\Component\Process\Process;
use Tests\Support\GraphFixture;

it('opens the bundled catalog outside the package directory and shows invocation hints', function (): void {
    $process = new Process([PHP_BINARY, __DIR__ . '/../bin/ai-olympus-tui'], sys_get_temp_dir(), ['PATH' => '/nonexistent']);
    $process->setInput("1\n1\n/do-it\n1\nb\n2\n/krang\n1\nb\n3\n/redesign-page\n1\nq\n");

    $process->run();

    expect($process->getOutput())->toContain(
        'Skills',
        'Agents',
        'Workflows',
        'Codex: $do-it',
        'Claude Code: claude --agent krang',
        '/redesign-page [page URL]',
    )
        ->and($process->getExitCode())->toBe(0);
});

it('keeps new entries searchable across pages when one agent lacks metadata', function (): void {
    $root = installerCreateProjectRoot();

    foreach (range(10, 22) as $number) {
        installerWriteFile($root . "/skills/task-$number/SKILL.md", "---\nname: task-$number\ndescription: Example $number\n---\n");
    }

    installerWriteFile($root . '/commands/_shared/internal.md', "---\ndescription: Private\n---\n");
    installerWriteFile($root . '/commands/demo.md', "---\ndescription: Public demo\n---\n");
    installerWriteFile($root . '/agents/guide.md', "---\nname: guide\ndescription: New agent\n---\n");
    installerWriteFile($root . '/agents/broken.md', 'Missing metadata');
    $process = new Process(
        [PHP_BINARY, '-r', 'require $argv[1]; Pekral\AiOlympus\TuiCommand::run($argv[2], STDIN);', __DIR__ . '/../vendor/autoload.php', $root],
        $root,
        ['PATH' => $root],
    );
    $process->setInput("1\n9\n1\nn\np\n/missing\n99\n/EXAMPLE 22\n1\nb\n2\n1\n2\nb\n3\n1\nb\nq\n");

    try {
        $process->mustRun();
        $output = $process->getOutput();
    } finally {
        installerRemoveDirectory($root);
    }

    expect($output)->toContain(
        'Page 2',
        'No matches',
        'Codex: $task-22',
        'New agent',
        'Public demo',
        '/demo',
        'Agents',
        'broken',
        'Description unavailable',
    )
        ->not->toContain('internal');
});

it(
    'launches the selected item with literal arguments after confirmation',
    function (string $cli, string $selection, string $file, string $expected): void {
        $root = installerCreateProjectRoot();
        $arguments = 'Fix "A B" $(echo unsafe) & $HOME';
        $binary = $root . '/' . $cli;
        installerWriteFile($binary, <<<'SH'
#!/bin/sh
printf 'received %s:' "$#"
printf ' <%s>' "$@"
printf '\n'
exit 7
SH);
        chmod($binary, 0755);
        installerWriteFile($root . '/' . $file, 'fixture');
        $provider = $cli === 'claude' ? '' : "\e[B\n";
        $process = new Process([PHP_BINARY, __DIR__ . '/../bin/ai-olympus-tui'], $root, ['PATH' => $root, 'AI_OLYMPUS_HOME' => $root . '/preferences']);
        $process->setInput($provider . "\n" . $selection . "\n\n\n" . $arguments . "\ny\n\e\nq\n");

        try {
            $process->run();
        } finally {
            installerRemoveDirectory($root);
        }

        expect($process->getOutput())->toContain('received ' . $expected . $arguments . '>', 'exit code 7')
            ->not->toContain("\e[38;")
            ->and($process->getExitCode())->toBe(0);
    },
)->with([
    'Claude agent' => ['claude', "2\n/april", '.claude/agents/april.md', '4: <--agent> <april> <--> <'],
    'Claude skill' => ['claude', "1\n/agent-voice", '.claude/skills/agent-voice/SKILL.md', '1: </agent-voice '],
    'Claude workflow' => ['claude', "3\n/do-it", '.claude/commands/do-it.md', '1: </do-it '],
    'Codex agent' => ['codex', "2\n/april", '.codex/agents/april.toml', '1: <Use the april subagent for this task: '],
    'Codex orchestrator' => ['codex', "2\n/krang", '.codex/agents/krang.toml',
        '1: '
            . '<Hold the krang role in the root session. Follow .codex/agents/krang.toml for this task: ',
    ],
    'Codex skill' => ['codex', "1\n/agent-voice", '.agents/skills/agent-voice/SKILL.md', '1: <$agent-voice '],
    'Codex workflow' => ['codex', "3\n/do-it", '.codex/commands/do-it.md', '1: <Follow .codex/commands/do-it.md with these arguments: '],
]);

it('cancels a workflow with Esc before starting a provider', function (): void {
    $root = installerCreateProjectRoot();
    installerWriteFile($root . '/.claude/commands/merge-next-issue.md', 'fixture');
    $process = new Process([PHP_BINARY, __DIR__ . '/../bin/ai-olympus-tui'], $root, ['PATH' => $root, 'AI_OLYMPUS_HOME' => $root . '/preferences']);
    $process->setInput("1\n3\n/merge-next-issue\n1\n\n\e\nb\nq\n");

    try {
        $process->run();
    } finally {
        installerRemoveDirectory($root);
    }

    expect($process->getOutput())->toContain('/merge-next-issue', 'Run now?', 'Cancelled')
        ->not->toContain('exit code');
});

it('preselects the saved provider but requires a choice on every start', function (): void {
    $root = installerCreateProjectRoot();
    installerWriteFile($root . '/.agents/skills/agent-voice/SKILL.md', 'fixture');
    installerWriteFile($root . '/.claude/agents/april.md', 'fixture');
    installerWriteFile($root . '/.codex/commands/do-it.md', 'fixture');
    $run = static function (string $keys) use ($root): string {
        $process = new Process([PHP_BINARY, __DIR__ . '/../bin/ai-olympus-tui'], $root, [
            'AI_OLYMPUS_HOME' => $root . '/preferences',
            'PATH' => $root,
        ]);
        $process->setInput($keys);
        $process->mustRun();

        return $process->getOutput();
    };

    try {
        $run("1\n4\n2\nq\n");
        $cancelled = $run("9\n\e\n");
        $skill = $run("\n1\n/agent-voice\n1\n\n\nn\nq\n");
        $agent = $run("\e[A\n\n2\n/april\n1\n\nWrite report\nn\nq\n");
        $workflow = $run("\n3\n/do-it\n1\n\nReview changes\nn\nq\n");
        $run("\n4\n3\nq\n");
        $reset = $run("1\n4\n\e\nq\n");
    } finally {
        installerRemoveDirectory($root);
    }

    expect($cancelled)->toContain('Choose AI provider', '›  2   Codex')->not->toContain('QUICK ACTIONS')
        ->and($skill)->toContain('codex $agent-voice', 'Run now?')
        ->and(substr_count($skill, 'Choose AI provider'))->toBe(1)
        ->and($workflow)->toContain('codex Follow .codex/commands/do-it.md with these arguments: Review changes')
        ->and($agent)->toContain('claude --agent april -- Write report')
        ->and($reset)->toContain('No preference', '›  1   Claude Code')->not->toContain('Run now?');
});

it('keeps the confirmed session provider when a preference is invalid or cannot be saved', function (): void {
    $root = installerCreateProjectRoot();
    installerWriteFile($root . '/preferences/tui-provider', 'unknown');
    $command = [PHP_BINARY, __DIR__ . '/../bin/ai-olympus-tui'];
    $invalid = new Process($command, $root, ['AI_OLYMPUS_HOME' => $root . '/preferences', 'PATH' => $root]);
    $invalid->setInput("2\n1\n1\nq\n");
    $blocked = new Process($command, $root, ['AI_OLYMPUS_HOME' => $root . '/composer.json', 'PATH' => $root]);
    $blocked->setInput("1\n4\n2\n1\n1\nq\n");

    try {
        $invalid->mustRun();
        $blocked->mustRun();
    } finally {
        installerRemoveDirectory($root);
    }

    expect($invalid->getOutput())->toContain('Choose AI provider', 'Continue with Codex')
        ->and($blocked->getOutput())->toContain('Could not save the default provider', 'Continue with Claude Code');
});

it('opens a quick action and distinguishes a skill from a workflow in global search', function (): void {
    $root = installerCreateProjectRoot();
    installerWriteFile($root . '/.git/HEAD', "ref: refs/heads/dashboard\n");
    $process = new Process([PHP_BINARY, __DIR__ . '/../bin/ai-olympus-tui'], $root, ['PATH' => $root]);
    $process->setInput("1\n\n\e\n/do-it\n1\n\e\n2\nq\n");

    try {
        $process->mustRun();
    } finally {
        installerRemoveDirectory($root);
    }

    expect($process->getOutput())->toContain(
        'QUICK ACTIONS',
        'EXPLORE',
        'WORKSPACE',
        basename($root),
        'dashboard',
        'Issue URL, assignment link or text',
        'Codex: $do-it',
        '/do-it [free-form instructions]',
    );
});

it('switches categories with the side panel and opens the highlighted agent', function (): void {
    $process = new Process([PHP_BINARY, __DIR__ . '/../bin/ai-olympus-tui'], env: ['PATH' => '/nonexistent']);
    $process->setInput("1\n1\n\e[D\n\e[B\n\e[C\n\nq\n");

    $process->mustRun();

    expect($process->getOutput())->toContain('│', 'Claude Code: claude --agent april');
});

it('shows workspace statistics, graph matches and the empty review memory without leaving the dashboard', function (): void {
    $root = GraphFixture::repository();
    $build = new Process([PHP_BINARY, __DIR__ . '/../bin/ai-olympus', 'graph', 'build'], $root);
    $process = new Process([PHP_BINARY, __DIR__ . '/../bin/ai-olympus-tui'], $root, ['AI_OLYMPUS_HOME' => $root, 'PATH' => '/usr/bin:/bin']);
    $process->setInput("1\n5\n\n6\nUserService\n\n7\n\nq\n");

    try {
        $build->mustRun();
        $process->mustRun();
    } finally {
        installerRemoveDirectory($root);
    }

    expect($process->getOutput())->toContain('No runs recorded', 'src/UserService.php:7', 'No review memory entries');
});

function tuiInstallKrang(string $root, string $cli, string $workflow): void
{
    $base = $root . '/.' . $cli;
    installerWriteFile($base . '/commands/' . $workflow . '.md', 'fixture');
    $support = $cli === 'claude' ? 'command-support' : 'commands';
    installerWriteFile($base . '/' . $support . '/_shared/krang-workflow.inc', 'fixture');

    if ($cli === 'claude') {
        installerWriteFile($base . '/agents/krang.md', 'fixture');
    }
}

it(
    'launches a quick action with the selected model, effort and exact tracker URL',
    function (string $cli, string $url, string $expected, bool $review = false): void {
        $root = installerCreateProjectRoot();
        $claude = $cli === 'claude';
        $file = $root . '/' . $cli;
        tuiInstallKrang($root, $cli, $review ? 'report-code-review' : 'prepare-issue-for-merge');
        installerWriteFile($file, <<<'SH'
#!/bin/sh
if [ "$1 $2" = "debug models" ]; then
	printf '%s%s\n' '{"models":[{"slug":"internal-only","visibility":"hide"},{"slug":"sample-codex","visibility":"list",' \
	'"supported_reasoning_levels":[{"effort":"light"},{"effort":"high"}]}]}'
elif [ "$1" = "--print" ]; then
	read -r message
	case "$message" in *initialize*) ;; *) exit 2 ;; esac
	echo '{"type":"system"}'
	echo '{"type":"control_response","response":{"response":{"models":[{"value":"sample-claude","supportedEffortLevels":["light","high"]}]}}}'
else
	printf 'invoked:'
	printf ' <%s>' "$@"
fi
SH);
        chmod($file, 0755);
        $process = new Process([PHP_BINARY, __DIR__ . '/../bin/ai-olympus-tui'], $root, ['AI_OLYMPUS_HOME' => $root, 'PATH' => $root]);
        $action = $review ? "\e[B\n\nhttps://github.com/acme/demo/issues/42\nhttps://example.com/acme/demo/pull/42" : "\nhttps://";
        $process->setInput(($claude ? '1' : '2') . "\n\e[B\n\n\e[B\n\e[B\n\n" . $action . "\n" . $url . "\ny\nq\n");

        try {
            $process->mustRun();
        } finally {
            installerRemoveDirectory($root);
        }

        expect($process->getOutput())->toContain(
            'Choose model',
            'Effort',
            $review ? 'Invalid pull request URL' : 'Invalid assignment URL',
            'invoked: ' . $expected . $url . '>',
        )
            ->not->toContain('internal-only');
    },
)->with([
    ['claude',
        'https://github.com/acme/demo/issues/42#issuecomment-123',
        '<--model> <sample-claude> <--effort> <high> <--agent> <krang> </prepare-issue-for-merge ',
    ],
    ['codex',
        'https://acme.atlassian.net/jira/software/projects/DEV?selectedIssue=DEV-12&foo=1',
        '<--model> <sample-codex> <-c> <model_reasoning_effort="high"> '
            . '<Hold the krang role in the root session. Follow .codex/commands/prepare-issue-for-merge.md '
            . 'in full and dispatch the registered specialists. Arguments: ',
    ],
    ['claude', 'https://github.com/acme/demo/pull/42', '<--model> <sample-claude> <--effort> <high> <--agent> <krang> </report-code-review ', true],
    ['codex',
        'https://github.com/acme/demo/pull/123/files?diff=split#diff-ab',
        '<--model> <sample-codex> <-c> <model_reasoning_effort="high"> '
            . '<Hold the krang role in the root session. Follow .codex/commands/report-code-review.md '
            . 'in full and dispatch the registered specialists. Arguments: ', true,
    ],
]);

it('requires an explicit Yes to exit with Esc and keeps the current screen on No', function (): void {
    $root = installerCreateProjectRoot();
    $process = new Process([PHP_BINARY, __DIR__ . '/../bin/ai-olympus-tui'], $root, ['PATH' => $root, 'AI_OLYMPUS_HOME' => $root]);
    $process->setInput("\e\n\n2\n1\n\e\n\e\n\e\n\e\n\e[B\n\n4\n");

    try {
        $process->mustRun();
    } finally {
        installerRemoveDirectory($root);
    }

    $output = $process->getOutput();
    expect(substr_count($output, 'QUICK ACTIONS'))->toBe(3)
        ->and($output)->toContain('Exit AI Olympus?', '›  1   No', '›  2   Yes')
        ->not->toContain(' /   Default provider');
});

it('routes text and assignment links through the Krang queue', function (string $cli, string $prefix): void {
    $root = installerCreateProjectRoot();
    tuiInstallKrang($root, $cli, 'do-it');
    installerWriteFile($root . '/' . $cli, <<<'SH'
#!/bin/sh
case "$1" in debug|--print) exit 0 ;; esac
printf 'received: %s\n' "$*"
SH);
    chmod($root . '/' . $cli, 0755);
    $task = 'Fix the $total column & preserve "0" on export';
    $url = 'https://docs.example.org/tasks/123?view=full&tab=1';
    $process = new Process([PHP_BINARY, __DIR__ . '/../bin/ai-olympus-tui'], $root, ['PATH' => $root, 'AI_OLYMPUS_HOME' => $root]);
    $process->setInput(($cli === 'claude' ? '1' : '2') . "\n\n$task\ny\n\n$url\ny\nq\n");

    try {
        $process->mustRun();
    } finally {
        installerRemoveDirectory($root);
    }

    expect($process->getOutput())->toContain("received: $prefix$task", "received: {$prefix}Read the assignment", $url, 'stop and explain')
        ->not->toContain('--merge');
})->with([
    ['claude', '--agent krang /do-it '],
    ['codex', 'Hold the krang role in the root session. Follow .codex/commands/do-it.md in full and dispatch the registered specialists. Arguments: '],
]);

it('does not bypass Krang when the installed workflow is incomplete', function (): void {
    $root = installerCreateProjectRoot();
    installerWriteFile($root . '/.codex/commands/report-code-review.md', 'fixture');
    installerWriteFile($root . '/.agents/skills/code-review/SKILL.md', 'fixture');
    $process = new Process([PHP_BINARY, __DIR__ . '/../bin/ai-olympus-tui'], $root, ['PATH' => $root, 'AI_OLYMPUS_HOME' => $root]);
    $process->setInput("2\nv\nhttps://github.com/acme/demo/pull/42\nq\n");

    try {
        $process->mustRun();
    } finally {
        installerRemoveDirectory($root);
    }

    expect($process->getOutput())->toContain('Missing .codex/commands/_shared/krang-workflow.inc', 'vendor/bin/ai-olympus install')
        ->not->toContain('Run now?', '$code-review');
});

it('streams progress and accepts a decision without leaving the Olympus screen', function (string $cli, string $choice): void {
    $root = installerCreateProjectRoot();
    tuiInstallKrang($root, $cli, 'prepare-issue-for-merge');
    installerWriteFile($root . '/' . $cli, <<<'SH'
#!/bin/sh
case "$1" in debug|--print) exit 0 ;; esac
test -t 0 && test -t 1 || exit 3
if [ "$1" != --no-alt-screen ] && [ "$CLAUDE_CODE_DISABLE_ALTERNATE_SCREEN" != 1 ]; then exit 4; fi
printf 'working\nApprove change? '
read -r answer
printf 'decision: %s\n' "$answer"
SH);
    chmod($root . '/' . $cli, 0755);
    $process = proc_open(
        [PHP_BINARY, __DIR__ . '/../bin/ai-olympus-tui'],
        [['pty'], ['pty'], ['pty']],
        $pipes,
        $root,
        ['TERM' => 'xterm-256color', 'PATH' => $root, 'AI_OLYMPUS_HOME' => $root],
    );
    assert(is_resource($process));
    $until = static function (string $marker) use ($pipes): string {
        $output = '';

        while (!str_contains($output, $marker)) {
            $read = [$pipes[1]];
            $write = $except = null;

            if (stream_select($read, $write, $except, 3) !== 1) {
                throw new RuntimeException("Timed out waiting for $marker after $output");
            }

            $chunk = fread($pipes[1], 8_192);

            if ((string) $chunk === '') {
                throw new RuntimeException("Terminal closed before $marker");
            }

            $output .= $chunk;
        }

        return $output;
    };

    try {
        $until('Choose AI provider');
        fwrite($pipes[0], "$choice\n");
        $until('QUICK ACTIONS');
        fwrite($pipes[0], "\nhttps://github.com/acme/demo/issues/42\n");
        $until('Run now?');
        fwrite($pipes[0], "y\n");
        $progress = $until('Approve change?');
        fwrite($pipes[0], "no\n");
        $result = $until('Enter Back');
        fwrite($pipes[0], "\n");
        $dashboard = $until('QUICK ACTIONS');
        fwrite($pipes[0], 'q');
    } finally {
        proc_terminate($process);
        proc_close($process);
        installerRemoveDirectory($root);
    }

    expect($progress)->toContain('working')->not->toContain("\e[?1049l")
        ->and($result)->toContain('decision: no')
        ->and($dashboard)->toContain('QUICK ACTIONS');
})->with([['claude', '1'], ['codex', '2']])->skip(PHP_OS_FAMILY === 'Windows' || !is_executable('/bin/stty'));

it('returns from a cancelled review and keeps the selected session in the catalog', function (): void {
    $root = installerCreateProjectRoot();
    $directory = getcwd();
    $path = getenv('PATH');
    $home = getenv('AI_OLYMPUS_HOME');
    tuiReviewFixture($root);
    $keys = fopen('php://memory', 'w+');
    assert(is_resource($keys));
    fwrite($keys, "2\n2\n2\nv\nbad\nhttps://github.com/acme/demo/pull/42\nn\n/krang\n1\n\e\n\e\n\e\n2\n");
    rewind($keys);
    chdir($root);
    putenv('PATH=' . $root);
    putenv('AI_OLYMPUS_HOME=' . $root);
    ob_start();

    try {
        TuiCommand::run(dirname(__DIR__), $keys);
        $output = (string) ob_get_contents();
        $started = is_file($root . '/unexpected');
    } finally {
        ob_end_clean();
        fclose($keys);
        putenv($path === false ? 'PATH' : 'PATH=' . $path);
        putenv($home === false ? 'AI_OLYMPUS_HOME' : 'AI_OLYMPUS_HOME=' . $home);
        chdir((string) $directory);
        installerRemoveDirectory($root);
    }

    expect($started)->toBeFalse()
        ->and($output)->toContain('Invalid pull request URL', 'Cancelled', 'Claude Code: claude --agent krang', 'Exit AI Olympus?')
        ->and(substr_count($output, 'Codex · fixture · high'))->toBeGreaterThan(1);
});

function tuiReviewFixture(string $root): void
{
    tuiInstallKrang($root, 'codex', 'report-code-review');
    installerWriteFile($root . '/codex', <<<'SH'
#!/bin/sh
if [ "$1" = debug ]; then
    echo '{"models":[{"slug":"fixture","supported_reasoning_levels":[{"effort":"high"}]}]}'
else
    echo started > unexpected
fi
SH);
    chmod($root . '/codex', 0755);
}
