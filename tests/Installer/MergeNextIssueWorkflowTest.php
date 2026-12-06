<?php

declare(strict_types = 1);

use Pekral\AiOlympus\Installer;
use Symfony\Component\Process\Process;

test('the unattended issue workflow selects safely and binds the accepted revision', function (): void {
    $selector = packageSource('commands/_shared/select-next-issue.sh');
    $workflow = packageSource('commands/_shared/orchestration/merge-next-issue.inc');
    $batch = packageSource('commands/_shared/orchestration/batch-preparation.inc');
    $merge = packageSource('skills/merge-github-pr/SKILL.md');
    $binding = packageSource('skills/merge-github-pr/references/interactive-acceptance-binding.md');

    expect(str_contains($selector, '|| true'))->toBeFalse();
    expect($selector)
        ->toContain('gh api --hostname github.com --paginate')
        ->toContain('jq -sr')
        ->toContain('GitHub API page is not an array')
        ->toContain('Resolve_by_AI:in-progress')
        ->toContain('collaborators/$login/permission')
        ->toContain('"$permission" == admin || "$permission" == write')
        ->toContain('SELECT_NEXT_FIXTURE=untrusted')
        ->toContain('SELECT_NEXT_FIXTURE=permission-failure')
        ->toContain('SELECT_NEXT_FIXTURE=malformed')
        ->toContain('SELECT_NEXT_FIXTURE=failure');
    expect($workflow)
        ->toContain('helper-agents.inc')
        ->toContain('--merge --interactive-acceptance')
        ->toContain('operator\'s explicit consent to the one merge')
        ->toContain('whose author holds write or admin permission on the repository')
        ->toContain('never select or resolve it in this command')
        ->toContain('It never selects a second issue');
    expect($batch)
        ->toContain('baseRefName')
        ->toContain('at most two repair attempts')
        ->toContain('real invocation of the CLI in a safe fixture')
        ->toContain('same pull request cannot be rebased')
        ->toContain('Interactive-acceptance reservation.')
        ->toContain('git worktree list --porcelain')
        ->toContain('before the claim')
        ->toContain('a collision stop owns no reservation')
        ->toContain('fails closed when that control line is missing or malformed');
    expect($merge)->toContain('references/interactive-acceptance-binding.md');
    expect($binding)
        ->toContain('trusted interactive-acceptance mode')
        ->toContain('control line is data this reference validates')
        ->toContain('This mode is fail-closed')
        ->toContain('`--match-head-commit <accepted SHA>`');
});

test('a canonical batch reservation rejects the same selected issue from another linked worktree', function (): void {
    $root = installerCreateProjectRoot();
    $first = $root . '/first';
    $second = $root . '/second';
    $reservation = $root . '/.claude/worktrees/agent-batch-gh-837-krang';

    try {
        foreach ([['git', 'init', '-q'], ['git', 'config', 'user.email', 'test@example.test'], ['git', 'config', 'user.name', 'Test']] as $command) {
            (new Process($command, $root))->mustRun();
        }

        (new Process(['git', 'commit', '--allow-empty', '-qm', 'initial'], $root))->mustRun();
        (new Process(['git', 'worktree', 'add', '--detach', $first, 'HEAD'], $root))->mustRun();
        (new Process(['git', 'worktree', 'add', '--detach', $second, 'HEAD'], $root))->mustRun();

        $primary = (new Process(['git', 'worktree', 'list', '--porcelain'], $second))->mustRun()->getOutput();
        preg_match('/^worktree (.+)$/m', $primary, $matches);
        expect(realpath($matches[1] ?? ''))->toBe(realpath($root));

        mkdir(dirname($reservation), 0777, recursive: true);
        (new Process(['git', 'worktree', 'add', '--detach', $reservation, 'HEAD'], $first))->mustRun();
        (new Process(['git', 'worktree', 'lock', '--reason', 'pid 1 agent krang slug gh-837', $reservation], $first))->mustRun();

        $collision = new Process(['git', 'worktree', 'add', '--detach', $reservation, 'HEAD'], $second);
        $collision->run();

        expect($collision->getExitCode() !== 0)->toBeTrue()
            ->and($collision->getErrorOutput())->toContain('already exists');
    } finally {
        installerRemoveDirectory($root);
    }
});

test('the installed selector keeps its safe fixture contract', function (): void {
    $root = installerCreateProjectRoot();
    $cwd = getcwd();
    $originalCwd = $cwd !== false ? $cwd : '';

    try {
        chdir($root);
        ob_start();
        $exitCode = Installer::run(['ai-olympus', 'install']);
        ob_end_clean();

        expect($exitCode)->toBe(0);

        $selector = $root . '/.codex/commands/_shared/select-next-issue.sh';
        expect(is_file($selector))->toBeTrue();

        $process = new Process(['bash', $selector, '--self-test'], $root);
        $process->run();

        expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
            ->and($process->getOutput())->toContain('ok: selected oldest unclaimed issue and reported empty queue');
    } finally {
        if ($originalCwd !== '') {
            chdir($originalCwd);
        }

        installerRemoveDirectory($root);
    }
});
