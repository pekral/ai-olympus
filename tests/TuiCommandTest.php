<?php

declare(strict_types = 1);

use Composer\Autoload\ClassLoader;
use Pekral\AiOlympus\TuiCommand;
use Pekral\AiOlympus\TuiInterrupted;
use Pekral\AiOlympus\TuiProvider;
use Pekral\AiOlympus\TuiTerminal;
use Symfony\Component\Process\Process;
use Tests\Support\GraphFixture;
use Tests\Support\TuiChatFixture;

it('opens the bundled catalog outside the package directory and shows invocation hints', function (): void {
    $home = installerCreateProjectRoot();
    $process = new Process([PHP_BINARY, __DIR__ . '/../bin/ai-olympus-tui'], sys_get_temp_dir(), [
        'AI_OLYMPUS_HOME' => $home,
        'PATH' => '/nonexistent',
    ]);
    $process->setInput("1\n1\n/do-it\n1\nb\n2\n/krang\n1\nb\n3\n/redesign-page\n1\nq\n");

    try {
        $process->run();
    } finally {
        installerRemoveDirectory($home);
    }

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
        [
            PHP_BINARY,
            '-r',
            'require $argv[1]; Pekral\AiOlympus\TuiCommand::run($argv[2], new Pekral\AiOlympus\TuiTerminal(STDIN));',
            __DIR__ . '/../vendor/autoload.php',
            $root,
        ],
        $root,
        ['AI_OLYMPUS_HOME' => $root, 'PATH' => $root],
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
        ->and(str_contains($output, 'internal'))->toBeFalse();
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
            ->and(str_contains($process->getOutput(), "\e[38;"))->toBeFalse()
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
        ->and(str_contains($process->getOutput(), 'exit code'))->toBeFalse();
});

it('shows the active model and effort in the workspace and refreshes them after settings', function (): void {
    $root = installerCreateProjectRoot();
    tuiReviewFixture($root);

    try {
        $output = tuiRun($root, "2\n2\n2\n4\n2\n1\nq\n");
    } finally {
        installerRemoveDirectory($root);
    }

    preg_match_all('/WORKSPACE(?<workspace>.*?)↑↓ Move/s', $output, $matches);
    [$initial, $changed] = $matches['workspace'];

    expect($initial)->toContain('Model  fixture   ·   Effort  high')
        ->and($changed)->toContain('Model  CLI default   ·   Effort  Model default')
        ->and(str_contains($changed, 'Model  fixture'))->toBeFalse();
});

it('falls back when a provider executable is unavailable without a PHP warning', function (): void {
    $home = installerCreateProjectRoot();
    $process = new Process([PHP_BINARY, __DIR__ . '/../bin/ai-olympus-tui'], env: [
        'AI_OLYMPUS_HOME' => $home,
        'PATH' => '/nonexistent',
    ]);
    $process->setInput("1\nq\n");

    try {
        $process->mustRun();
    } finally {
        installerRemoveDirectory($home);
    }

    expect($process->getOutput())->toContain('model list unavailable', 'QUICK ACTIONS')
        ->and($process->getErrorOutput())->toBe('');
});

it('opens a quick action and distinguishes a skill from a workflow in global search', function (): void {
    $root = installerCreateProjectRoot();
    installerWriteFile($root . '/.git/HEAD', "ref: refs/heads/dashboard\n");
    $process = new Process([PHP_BINARY, __DIR__ . '/../bin/ai-olympus-tui'], $root, ['AI_OLYMPUS_HOME' => $root, 'PATH' => $root]);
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
    $home = installerCreateProjectRoot();
    $process = new Process([PHP_BINARY, __DIR__ . '/../bin/ai-olympus-tui'], env: [
        'AI_OLYMPUS_HOME' => $home,
        'PATH' => '/nonexistent',
    ]);
    $process->setInput("1\n1\n\e[D\n\e[B\n\e[C\n\nq\n");

    try {
        $process->mustRun();
    } finally {
        installerRemoveDirectory($home);
    }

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

it(
    'launches a quick action with the selected model, effort and exact tracker URL',
    function (string $cli, string $url, string $expected, bool $review = false): void {
        $root = installerCreateProjectRoot();
        $claude = $cli === 'claude';
        $file = $root . '/' . $cli;
        TuiChatFixture::krang($root, $cli, $review ? 'report-code-review' : 'prepare-issue-for-merge');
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
            ->and(str_contains($process->getOutput(), 'internal-only'))->toBeFalse();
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
        ->and(str_contains($output, ' /   Default provider'))->toBeFalse();
});

it('routes text and assignment links through the Krang queue', function (string $cli, string $prefix): void {
    $root = installerCreateProjectRoot();
    TuiChatFixture::krang($root, $cli, 'do-it');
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
        ->and(str_contains($process->getOutput(), '--merge'))->toBeFalse();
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
        ->and(str_contains($process->getOutput(), 'Run now?'))->toBeFalse()
        ->and(str_contains($process->getOutput(), '$code-review'))->toBeFalse();
});

it('returns from a cancelled review and keeps the selected session in the catalog', function (): void {
    $root = installerCreateProjectRoot();
    tuiReviewFixture($root);
    $output = tuiRun($root, "2\n2\n2\nv\nbad\nhttps://github.com/acme/demo/pull/42\nn\n/krang\n1\n\e\n\e\n\e\n2\n");
    $started = is_file($root . '/unexpected');
    installerRemoveDirectory($root);

    expect($started)->toBeFalse()
        ->and($output)->toContain('Invalid pull request URL', 'Cancelled', 'Claude Code: claude --agent krang', 'Exit AI Olympus?')
        ->and(substr_count($output, 'Codex · fixture · high'))->toBeGreaterThan(1);
});

function tuiReviewFixture(string $root): void
{
    TuiChatFixture::krang($root, 'codex', 'report-code-review');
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

final readonly class TuiRunOptions
{

    public function __construct(public ?string $package = null, public bool $interactive = false, public bool $allowProcesses = true) {
    }

}

function tuiRun(string $root, string $input, ?TuiRunOptions $options = null): string
{
    if (!is_file($root . '/claude')) {
        installerWriteFile($root . '/claude', "#!/bin/sh\nread -r request\nexit 0\n");
        chmod($root . '/claude', 0755);
    }

    $keys = fopen('php://memory', 'w+');
    assert(is_resource($keys));
    fwrite($keys, $input);
    rewind($keys);

    try {
        $options ??= new TuiRunOptions();
        $terminal = new TuiTerminal($keys, interactive: $options->interactive, allowProcesses: $options->allowProcesses);

        return tuiForeground($root, $terminal, $options->package);
    } finally {
        fclose($keys);
    }
}

function tuiForeground(string $root, TuiTerminal $terminal, ?string $package = null): string
{
    $directory = getcwd();
    $path = getenv('PATH');
    $home = getenv('AI_OLYMPUS_HOME');
    chdir($root);
    putenv('PATH=' . $root);
    putenv('AI_OLYMPUS_HOME=' . $root);
    ob_start();

    try {
        TuiCommand::run($package ?? dirname(__DIR__), $terminal);
        $output = (string) ob_get_contents();
    } finally {
        ob_end_clean();
        putenv($path === false ? 'PATH' : 'PATH=' . $path);
        putenv($home === false ? 'AI_OLYMPUS_HOME' : 'AI_OLYMPUS_HOME=' . $home);
        chdir((string) $directory);
    }

    return $output;
}

it('browses incomplete installations and backs out of missing entries safely', function (): void {
    $root = installerCreateProjectRoot();
    installerWriteFile($root . '/agents/broken.md', 'missing name');
    installerWriteFile($root . '/.git/HEAD', 'ref: refs/heads/dashboard');

    try {
        $output = tuiRun($root, "\e\n\n1\nr\n2\n\n\n/foo\n\e\nq\n", new TuiRunOptions(package: $root));
        $cancel = tuiRun($root, "q\n");
    } finally {
        installerRemoveDirectory($root);
    }

    expect($output)->toContain('dashboard', 'Description unavailable', 'No matches', 'Exit AI Olympus?')
        ->and($cancel)->toContain('Choose AI provider')
        ->and(str_contains($cancel, 'WORKSPACE'))->toBeFalse();
});

it('navigates between pages, panels and settings while keeping cancelled changes out of preferences', function (): void {
    $root = installerCreateProjectRoot();
    tuiReviewFixture($root);

    try {
        $output = tuiRun($root, "2\n\e\n1\n4\n\e\n4\n2\n\e\n4\n2\n1\n1\nn\np\n\e[B\n\e[D\n\e[B\n\e[C\n\nn\np\n\n\e\nb\nq\n");
        $saved = tuiRun($root, "\n1\n\e[B\n\n\e\nq\n");
    } finally {
        installerRemoveDirectory($root);
    }

    expect($output)->toContain(
        'Saved provider, model and effort: Codex · CLI default',
        'Page 2',
        'Claude Code: claude --agent april',
        'Missing .codex/agents/april.toml',
    )
        ->and($saved)->toContain('Codex · CLI default', 'GitHub pull request URL');
});

it('opens local workspace queries and returns to the dashboard after an empty search', function (): void {
    $root = GraphFixture::repository();
    installerWriteFile($root . "/src/\eRenderProbe\x07.php", '<?php class RenderProbe {}');
    symlink('/usr/bin/git', $root . '/git');
    $build = new Process([PHP_BINARY, __DIR__ . '/../bin/ai-olympus', 'graph', 'build'], $root);

    try {
        $build->mustRun();
        $output = tuiRun($root, "1\n5\n\n6\n\n6\nUserService\n\n6\nRenderProbe\n\n6\nDefinitelyMissingSymbol\n\n7\n\nq\n");
    } finally {
        installerRemoveDirectory($root);
    }

    expect($output)->toContain('No runs recorded', 'src/UserService.php:7', 'No matches', 'No review memory entries', 'RenderProbe')
        ->and(str_contains($output, "\e"))->toBeFalse()
        ->and(str_contains($output, "\x07"))->toBeFalse();
});

it('previews the tracker, URL and free-text routes before starting a task', function (): void {
    $root = installerCreateProjectRoot();
    TuiChatFixture::krang($root, 'claude', 'prepare-issue-for-merge');
    TuiChatFixture::krang($root, 'claude', 'do-it');
    installerWriteFile($root . '/claude', <<<'SH'
#!/bin/sh
if [ "$1" = --print ]; then
    read -r request
    echo 'null'
    echo '{"type":"control_response","response":{"response":{"models":[null,{"value":"default"},{"value":"demo","supportsEffort":false}]}}}'
else
    printf '%s' "$*" > received
fi
SH);
    chmod($root . '/claude', 0755);

    try {
        $output = tuiRun($root, "1\n2\nr\nhttps://\nhttps://github.com/acme/demo/issues/2\nn\nr\nhttps://example.org/task\nn\nr\nFix navigation\ny\nq\n");
        $received = file_get_contents($root . '/received');
    } finally {
        installerRemoveDirectory($root);
    }

    expect($output)->toContain('Invalid assignment URL', 'prepare-issue-for-merge', 'Read the assignment', 'exit code 0')
        ->and($received)->toBe('--model demo --agent krang /do-it Fix navigation');
});

it('launches installed catalog entries with the displayed provider and arguments', function (string $cli, string $choice, string $expected): void {
    $root = installerCreateProjectRoot();
    installerWriteFile($root . '/' . $cli, <<<'SH'
#!/bin/sh
case "$1" in
    --print) read -r request; exit 0 ;;
    debug) echo '{"models":[{"slug":"hidden","visibility":"hide"},{"slug":"sample"}]}'; exit 0 ;;
esac
printf '%s\n' "$*" >> received
SH);
    chmod($root . '/' . $cli, 0755);
    installerWriteFile($root . '/.claude/agents/april.md', 'fixture');
    installerWriteFile($root . '/.claude/commands/do-it.md', 'fixture');
    installerWriteFile($root . '/.codex/agents/april.toml', 'fixture');
    installerWriteFile($root . '/.codex/agents/krang.toml', 'fixture');
    installerWriteFile($root . '/.codex/commands/do-it.md', 'fixture');
    installerWriteFile($root . '/.agents/skills/agent-voice/SKILL.md', 'fixture');

    try {
        $agent = "2\n/april\n1\n\n\e\n\nDocument\ny\nb\n";
        $workflow = "3\n/do-it\n1\n\nPrepare\ny\nb\n";
        $extra = $cli === 'claude' ? '' : "2\n/krang\n1\n\nAssign\ny\nb\n1\n/agent-voice\n1\n\nTest\ny\nb\n";
        $output = tuiRun($root, $choice . $agent . $workflow . $extra . "r\nNo workflow\nq\n");
        $received = (string) file_get_contents($root . '/received');
    } finally {
        installerRemoveDirectory($root);
    }

    expect($output)->toContain('Cancelled', 'exit code 0', 'Missing')
        ->and($received)->toContain($expected, 'Document', 'Prepare')
        ->and(str_contains($received, '$agent-voice Test'))->toBe($cli === 'codex');
})->with([['claude', "1\n", '--agent april'], ['codex', "2\n2\n", '--model sample Hold the krang role']]);

it('rejects a provider preference that would overwrite a directory or follow a link', function (): void {
    $root = installerCreateProjectRoot();
    $home = getenv('AI_OLYMPUS_HOME');

    try {
        putenv('AI_OLYMPUS_HOME');
        expect(TuiProvider::load())->toBeInstanceOf(TuiProvider::class);
        putenv('AI_OLYMPUS_HOME=' . $root . '/composer.json');
        expect(TuiProvider::Claude->save())->toBeFalse();
        putenv('AI_OLYMPUS_HOME=' . $root . '/linked');
        mkdir($root . '/linked');
        symlink($root . '/composer.json', $root . '/linked/tui-provider');
        expect(TuiProvider::Claude->save())->toBeFalse();
        expect(TuiProvider::clear())->toBeFalse();
        mkdir($root . '/tui-provider');
        tuiReviewFixture($root);
        $output = tuiRun($root, "1\n4\n2\n1\n4\n3\nq\n");
    } finally {
        putenv($home === false ? 'AI_OLYMPUS_HOME' : 'AI_OLYMPUS_HOME=' . $home);
        installerRemoveDirectory($root);
    }

    expect($output)->toContain('Could not save provider, model and effort.', 'Could not clear the saved provider preference.');
});

it('keeps the menu usable when process execution is disabled', function (): void {
    $root = installerCreateProjectRoot();
    TuiChatFixture::krang($root, 'codex', 'do-it');
    installerWriteFile($root . '/composer/installed.php', <<<'PHP'
<?php
return ['versions' => ['pekral/ai-olympus' => ['pretty_version' => 'v1.2.3']]];
PHP);
    $loader = new ClassLoader($root);
    $term = getenv('TERM');

    try {
        $loader->register(prepend: true);
        putenv('TERM=xterm');
        $output = tuiRun($root, "x\n\e[A\n\e[B\n2\nr\nTest\ny\n1\n\e[D\n\nq\n", new TuiRunOptions(interactive: true, allowProcesses: false));
    } finally {
        putenv($term === false ? 'TERM' : 'TERM=' . $term);
        $loader->unregister();
        installerRemoveDirectory($root);
    }

    expect($output)->toContain('v1.2.3', 'model list unavailable', 'PHP needs proc_open', 'EXPLORE');
});

it('displays the use counts of a stored review lesson', function (): void {
    $root = GraphFixture::repository();
    symlink('/usr/bin/git', $root . '/git');
    installerWriteFile($root . '/.claude/run/entry.json', (string) json_encode([
        'slug' => 'review-rule', 'role' => 'shared', 'trigger' => 'a path is joined', 'lesson' => 'A path escaped the project',
        'rule' => 'Check the prefix.', 'evidence' => 'PR #9', 'paths' => ['src/Example.php'],
        'source' => 'https://example.test/pull/9', 'added' => '2026-11-11',
    ]));

    try {
        $command = [PHP_BINARY, __DIR__ . '/../bin/ai-olympus', 'memory', 'add', '--entry', '.claude/run/entry.json'];
        (new Process($command, $root))->mustRun();
        $output = tuiRun($root, "1\n7\n\nq\n");
    } finally {
        installerRemoveDirectory($root);
    }

    expect($output)->toContain('review-rule', '0 offered', '0 used');
});

it('terminates an unresponsive model probe and offers the CLI default', function (): void {
    $root = installerCreateProjectRoot();
    installerWriteFile($root . '/codex', "#!/bin/sh\nexec /bin/sleep 30\n");
    chmod($root . '/codex', 0755);

    try {
        $output = tuiRun($root, "2\nq\n");
    } finally {
        installerRemoveDirectory($root);
    }

    expect($output)->toContain('model list unavailable', 'QUICK ACTIONS');
});

/**
 * @param callable(resource, resource): void $scenario
 */
function tuiWithTerminal(string $keys, callable $scenario): void
{
    $term = getenv('TERM');
    $command = ['/bin/sh', '-c', 'stty cols 52 rows 22 && printf @ && exec sleep 15'];
    $streams = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
    assert(is_array($streams));
    fwrite($streams[0], $keys);
    $process = proc_open($command, [['pty'], ['pty'], ['pty']], $pipes);
    assert(is_resource($process));

    try {
        expect(fgetc($pipes[1]))->toBe('@');
        putenv('TERM=xterm');
        stream_set_blocking($streams[1], enable: false);
        $scenario($streams[1], $pipes[1]);
    } finally {
        fclose($streams[0]);
        fclose($streams[1]);
        putenv($term === false ? 'TERM' : 'TERM=' . $term);
        proc_terminate($process);
        proc_close($process);
    }
}

it('reads arrows and edited text in a narrow terminal and handles a bare escape and EOF', function (): void {
    tuiWithTerminal("\e[AaX\x7fb\e[D\n\x03\e", static function ($input, $device): void {
        $terminal = new TuiTerminal($input, $device, interactive: true);
        ob_start();

        try {
            expect($terminal->dimensions())->toBe([52, 22])
                ->and($terminal->key())->toBe('up')
                ->and($terminal->read(text: true))->toBe('ab')
                ->and($terminal->key())->toBe('q')
                ->and($terminal->key())->toBe('esc')
                ->and($terminal->read())->toBeNull();
        } finally {
            ob_end_clean();
        }
    });
});

it('returns from a streamed conversation into a narrow catalog and restores terminal state', function (string $cli, string $choice): void {
    $root = installerCreateProjectRoot();
    TuiChatFixture::krang($root, $cli, 'do-it');
    TuiChatFixture::install($root, $cli);
    $previous = getenv('CLAUDE_CODE_DISABLE_ALTERNATE_SCREEN');

    try {
        $keys = $choice . "r\nTest\ny\n/exit\n\n1\n\e[Dq";
        tuiWithTerminal($keys, static function ($input, $device) use ($root): void {
            $output = tuiForeground($root, new TuiTerminal($input, $device, interactive: true));
            expect($output)->toContain("\e[?1049h", 'working', 'Enter Back', 'EXPLORE', 'Find', "\e[?1049l");
        });
        $received = (string) file_get_contents($root . '/received');
    } finally {
        installerRemoveDirectory($root);
    }

    expect($received)->toContain($cli === 'claude' ? '-p' : 'app-server', 'Test')
        ->and($received)->toContain($cli === 'claude' ? '--agent krang' : 'do-it.md')
        ->and($received)->toContain($cli === 'claude' ? '--model demo --effort high' : 'turn/start')
        ->and(getenv('CLAUDE_CODE_DISABLE_ALTERNATE_SCREEN'))->toBe($previous);
})->with([['claude', "1\n2\n2\n"], ['codex', "2\n"]]);

it('checks CLI auth and API connectivity only when Console tools opens and never prints credentials', function (): void {
    $root = installerCreateProjectRoot();

    try {
        foreach (['gh', 'acli'] as $cli) {
            installerWriteFile($root . '/' . $cli, <<<'SH'
#!/bin/sh
echo "$*" >> checks
echo private-token
echo private-error >&2
case "$*" in
  "--version"|"jira auth status"|"api user --silent") exit 0 ;;
  *) exit 1 ;;
esac
SH);
            chmod($root . '/' . $cli, 0755);
        }

        $dashboard = tuiRun($root, "1\nc\n\nq\n");
        expect($dashboard)->toContain('No project settings configured', 'CONSOLE TOOLS', 'Check connections')->and(
            is_file($root . '/checks'),
        )->toBeFalse();
        expect($dashboard)->toMatch('/WORKSPACE\s+Model +[^\n]+ · +Effort +[^\n]+\s+4 +Settings[^\n]+\s+PROJECT/s');
        $output = tuiRun($root, "1\n\e[A\n\n\e\nq\n");
        $checks = (string) file_get_contents($root . '/checks');
    } finally {
        installerRemoveDirectory($root);
    }

    expect($checks)->toContain('auth status --active --no-refresh', 'api user --silent', 'jira auth status', 'jira project list --limit 1 --json')
        ->and($output)->toContain('gh (GitHub)', 'acli (Jira)', 'Auth: failed', 'API: connected', 'Auth: OK', 'API: failed')
        ->and(str_contains($output, 'private-'))->toBeFalse();
});

it('reports unavailable console tools without starting authentication', function (bool $allowed): void {
    $root = installerCreateProjectRoot();

    try {
        $output = tuiRun($root, "1\n8\n\nq\n", new TuiRunOptions(allowProcesses: $allowed));
    } finally {
        installerRemoveDirectory($root);
    }

    expect($output)->toContain('gh (GitHub)   unavailable', 'acli (Jira)   unavailable')
        ->and(str_contains($output, 'Auth:'))->toBeFalse();
})->with([true, false]);

it('stops a stalled CLI and continues to the other console tool', function (): void {
    $root = installerCreateProjectRoot();

    try {
        installerWriteFile($root . '/gh', "#!/bin/sh\nexec /bin/sleep 60\n");
        chmod($root . '/gh', 0755);
        $output = tuiRun($root, "1\n8\n\nq\n");
    } finally {
        installerRemoveDirectory($root);
    }

    expect($output)->toContain('gh (GitHub)   unavailable', 'acli (Jira)   unavailable');
})->skip(!is_executable('/bin/sleep'));

it('clears a legacy preference from Settings and asks again on restart', function (): void {
    $root = installerCreateProjectRoot();

    try {
        installerWriteFile($root . '/tui-provider', 'codex');
        $output = tuiRun($root, "\n4\n3\nq\n");
        expect(is_file($root . '/tui-provider'))->toBeFalse();
        $restarted = tuiRun($root, "q\n");
        installerWriteFile($root . '/tui-provider', '{"provider":"codex","effort":"high"}');
        $incomplete = tuiRun($root, "q\n");
    } finally {
        installerRemoveDirectory($root);
    }

    expect($output)->toContain('Saved provider preference cleared.')
        ->and($restarted)->toContain('Choose AI provider', '›  1   Claude Code')
        ->and($incomplete)->toContain('Choose AI provider');
});

it('answers a structured question and continues in the same provider conversation', function (string $cli, string $choice): void {
    $root = installerCreateProjectRoot();
    TuiChatFixture::krang($root, $cli, 'prepare-issue-for-merge');
    TuiChatFixture::install($root, $cli);

    try {
        $keys = $choice . "r\nhttps://github.com/acme/demo/issues/42?questions.test\ny\n2\nno\ncontinue\n/exit\n\nq\n";
        $output = tuiRun($root, $keys, new TuiRunOptions(interactive: true));
    } finally {
        installerRemoveDirectory($root);
    }

    expect($output)->toContain('Which plan?', 'selected Second', 'decision: no', 'same session', 'Enter Back');
})->with([['claude', "1\n1\n"], ['codex', "2\n"]]);

it('interrupts a running provider with only its own safe resume command', function (string $cli, string $choice, string $resume): void {
    $root = installerCreateProjectRoot();
    TuiChatFixture::krang($root, $cli, 'do-it');
    TuiChatFixture::install($root, $cli);

    try {
        tuiWithTerminal($choice . "r\nTest\ny\n\x03", static function ($input, $device) use ($root, $resume): void {
            $terminal = new TuiTerminal($input, $device, interactive: true);
            expect(static fn (): string => tuiForeground($root, $terminal))->toThrow(TuiInterrupted::class, $resume);
        });
    } finally {
        installerRemoveDirectory($root);
    }
})->with([['claude', "1\n1\n", 'claude --resume fixture'], ['codex', "2\n", 'codex resume fixture']]);

it('ignores unsafe session IDs and keeps the root session at a prompt', function (): void {
    tuiWithTerminal("\x03", static function ($input, $device): void {
        $terminal = new TuiTerminal($input, $device, interactive: true);
        $terminal->remember(TuiProvider::Claude, 'a; whoami');
        $terminal->remember(TuiProvider::Codex, 'main-id');
        $terminal->remember(TuiProvider::Codex, 'child');
        expect(static fn (): ?string => $terminal->read(text: true))->toThrow(TuiInterrupted::class, 'codex resume main-id');
        $terminal->endChat();
    });
});

it('asks the active agent before the provider finishes its turn', function (string $cli, string $choice): void {
    $root = installerCreateProjectRoot();
    TuiChatFixture::krang($root, $cli, 'do-it');
    TuiChatFixture::install($root, $cli);

    try {
        $keys = $choice . "r\nask.test\ny\n?Status?\n/exit\n\nq";
        tuiWithTerminal($keys, static function ($input, $device) use ($root): void {
            $output = tuiForeground($root, new TuiTerminal($input, $device, interactive: true));
            expect($output)->toContain('Ask during this turn', 'Sent to provider.', 'Still working', 'Enter Back');
        });
    } finally {
        installerRemoveDirectory($root);
    }
})->with([['claude', "1\n1\n"], ['codex', "2\n"]]);
