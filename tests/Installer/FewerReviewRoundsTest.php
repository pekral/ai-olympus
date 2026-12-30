<?php

declare(strict_types = 1);

use Pekral\AiOlympus\Installer;

function fewerRoundsFile(string $relativePath): string
{
    return packageSource($relativePath);
}

/**
 * @return list<string>
 */
function fewerRoundsReviewScopeFiles(): array
{
    $root = dirname(__DIR__, 2);
    $patterns = [
        '/commands/_shared/krang-workflow.inc',
        '/agents/leonardo.md',
        '/agents/splinter.md',
        '/codex/agents/*.toml',
        '/rules/code-review/*.md',
        '/skills/code-review*/*.md',
        '/skills/code-review*/*/*.md',
        '/skills/process-code-review/*.md',
        '/skills/process-code-review/*/*.md',
    ];
    $files = [];

    foreach ($patterns as $pattern) {
        $matched = glob($root . $pattern);

        foreach (is_array($matched) ? $matched : [] as $file) {
            $files[] = substr($file, strlen($root) + 1);
        }
    }

    return $files;
}

test('no review-scope command reads the symbolic HEAD of the tree it runs in (issue #599)', function (): void {
    $files = fewerRoundsReviewScopeFiles();
    $script = fewerRoundsFile('commands/_shared/review-state.sh');
    $texts = ['commands/_shared/review-state.sh (header)' => substr($script, 0, (int) strpos($script, "\nset -euo pipefail"))];

    foreach ($files as $file) {
        $texts[$file] = fewerRoundsFile($file);
    }

    $offenders = array_keys(array_filter(
        $texts,
        static fn (string $text): bool => preg_match('/\.\.\.?HEAD\b|is-ancestor <baseline> HEAD\b/', $text) === 1,
    ));

    expect(count($files))->toBeGreaterThan(20)
        ->and($offenders)->toBe([]);
});

test('the documented delta commands select the depth of the dispatched head from a tree on another branch (issue #599)', function (): void {
    $found = preg_match(
        '/The delta paths are `(git diff [^`]+)`, and the delta line counts are `(git diff [^`]+)`/',
        fewerRoundsFile('commands/_shared/orchestration/review-review-state.inc'),
        $matches,
    );
    expect($found)->toBe(1);
    [, $pathsCommand, $numstatCommand] = $matches + ['', '', ''];

    $repo = sys_get_temp_dir() . '/fewer-rounds-delta-' . bin2hex(random_bytes(6));
    $script = dirname(__DIR__, 2) . '/commands/_shared/review-state.sh';
    $run = (static fn (string $command): string => (string) shell_exec('cd ' . escapeshellarg($repo) . ' && ' . $command . ' 2>/dev/null'));
    $git = 'git -c user.name=t -c user.email=t@t';

    try {
        mkdir($repo . '/.claude/run', recursive: true);
        mkdir($repo . '/app/Http/Middleware', recursive: true);
        mkdir($repo . '/src');
        file_put_contents($repo . '/README.md', "base\n");
        $run('git init -q -b master && ' . $git . ' add README.md && ' . $git . ' commit -q -m base');
        file_put_contents($repo . '/src/A.php', "<?php\n");
        $run('git switch -q -c feature && ' . $git . ' add src && ' . $git . ' commit -q -m round-one');
        $reviewed = trim($run('git rev-parse HEAD'));
        file_put_contents($repo . '/app/Http/Middleware/Authenticate.php', "<?php\n");
        $run($git . ' add app && ' . $git . ' commit -q -m fix');
        $head = trim($run('git rev-parse HEAD'));
        // The tree that computes the lists stays on the default branch, as the project root of a batch unit does.
        $run('git switch -q master');
        file_put_contents(
            $repo . '/round-1.md',
            "# Code Review\n\n**Status:** needs-fix\n**Counts:** Critical 0 · Moderate 0\n**Reviewed revision:** " . $reviewed
                . "\n**Last updated:** 2026-10-01T10:00:00Z\n\n## Findings\n\n",
        );
        $state = '.claude/run/review-state.json';
        $run('bash ' . escapeshellarg($script) . ' init --state ' . $state . ' --repo acme/shop --pr 7');
        $run('bash ' . escapeshellarg($script) . ' record --state ' . $state . ' --input round-1.md');

        $scope = static function (string $paths, string $numstat) use ($run, $script, $state): array {
            $command = static fn (string $line): string => implode(' ', array_map(escapeshellarg(...), explode(' ', $line)));
            $run($command($paths) . ' > delta.txt');
            $run($command($numstat) . ' > numstat.txt');

            /** @var array<string, mixed> $verdict */
            $verdict = json_decode(
                $run('bash ' . escapeshellarg($script) . ' scope --state ' . $state . ' --changed-files delta.txt --numstat numstat.txt'),
                associative: true,
                flags: JSON_THROW_ON_ERROR,
            );

            return $verdict;
        };
        $placeholders = ['<reviewedRevision>' => $reviewed, '<head SHA>' => $head];
        $dispatched = $scope(strtr($pathsCommand, $placeholders), strtr($numstatCommand, $placeholders));
        $symbolic = $scope(
            strtr($pathsCommand, ['<head SHA>' => 'HEAD'] + $placeholders),
            strtr($numstatCommand, ['<head SHA>' => 'HEAD'] + $placeholders),
        );

        expect($dispatched['depth'])->toBe('full')
            ->and($dispatched['depth_reasons'])->toContain('security-surface')
            ->and($dispatched['delta'])->toBe(['files' => 1, 'lines' => 1])
            ->and($symbolic['depth'])->toBe('light')
            ->and($symbolic['delta'])->toBe(['files' => 1, 'lines' => 1])
            ->and($pathsCommand)->toContain('<head SHA>')
            ->and($numstatCommand)->toContain('<head SHA>');
    } finally {
        shell_exec('rm -rf ' . escapeshellarg($repo));
    }
});

test('Claude Code and Codex install the same rules, skills, and agent instructions for issue #599', function (): void {
    $root = installerCreateProjectRoot();
    $cwd = getcwd();
    $originalCwd = $cwd !== false ? $cwd : '';

    try {
        chdir($root);
        ob_start();
        $exitCode = Installer::run(['ai-olympus', 'install', '--force']);
        ob_end_clean();

        expect($exitCode)->toBe(0);

        $pairs = [
            ['.claude/rules/compound-engineering/orchestration.md', '.codex/rules/compound-engineering/orchestration.md'],
            ['.claude/rules/code-review/general.md', '.codex/rules/code-review/general.md'],
            ['.claude/rules/code-review/review-rounds.md', '.codex/rules/code-review/review-rounds.md'],
            [
                '.claude/skills/process-code-review/references/close-the-defect-class.md',
                '.agents/skills/process-code-review/references/close-the-defect-class.md',
            ],
            ['.claude/skills/process-code-review/references/review-state.md', '.agents/skills/process-code-review/references/review-state.md'],
            [
                '.claude/command-support/_shared/orchestration/review-review-state.inc',
                '.codex/commands/_shared/orchestration/review-review-state.inc',
            ],
            ['.claude/command-support/_shared/review-state.sh', '.codex/commands/_shared/review-state.sh'],
            ['.claude/command-support/_shared/krang-workflow.inc', '.codex/commands/_shared/krang-workflow.inc'],
            ['.claude/agents/donatello.md', '.codex/agent-instructions/donatello.md'],
            ['.claude/agents/leonardo.md', '.codex/agent-instructions/leonardo.md'],
            ['.claude/agents/splinter.md', '.codex/agent-instructions/splinter.md'],
        ];

        foreach ($pairs as [$claude, $codex]) {
            expect(is_file($root . '/' . $claude))->toBeTrue()
                ->and(is_file($root . '/' . $codex))->toBeTrue();
        }

        $markers = [
            '.claude/command-support/_shared/krang-workflow.inc' => '~/.local/bin/ai-team route --tier',
            '.codex/agent-instructions/donatello.md' => '## Fix round — close the whole class of defect',
            '.codex/agent-instructions/splinter.md' => '- `review depth: light` or `review depth: full` from round 2 on.',
            '.codex/commands/_shared/krang-workflow.inc' => '  - **A `CRITICAL` run is escalated from its first dispatch:**',
            '.codex/commands/_shared/orchestration/review-review-state.inc' => '### From the cap round on, the orchestrator decides',
            '.codex/commands/_shared/review-state.sh' => '$HOME/.local/bin/ai-review-engine',
            '.codex/rules/code-review/review-rounds.md' => '### A light round after a small delta (issue #599)',
            '.codex/rules/compound-engineering/orchestration.md' => '**A `CRITICAL` tier is that evidence, so it escalates from the first dispatch.**',
        ];

        foreach ($markers as $codexPath => $marker) {
            expect((string) file_get_contents($root . '/' . $codexPath))->toContain($marker);
        }
    } finally {
        if ($originalCwd !== '') {
            chdir($originalCwd);
        }

        installerRemoveDirectory($root);
    }
});

test('every Codex adapter of a dispatched role declares the escalated tier and defers the timing to the rule (issue #599)', function (string $role): void {
    expect(fewerRoundsFile('codex/agents/' . $role . '.toml'))
        ->toContain('- Escalated tier: the strongest model this session can select;')
        ->toContain('`@rules/compound-engineering/orchestration.md` *Adaptive routing* decides **when** a step escalates');
})->with(['donatello', 'leonardo', 'splinter']);
