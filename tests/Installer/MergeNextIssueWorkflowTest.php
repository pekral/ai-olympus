<?php

declare(strict_types = 1);

use Pekral\AiOlympus\Installer;
use Symfony\Component\Process\Process;

test('the unattended issue workflow selects safely and binds the accepted revision', function (): void {
    $selector = packageSource('commands/_shared/select-next-issue.sh');
    $workflow = packageSource('commands/_shared/orchestration/merge-next-issue.inc');
    $batch = packageSource('commands/_shared/orchestration/batch-preparation.inc');
    $merge = packageSource('skills/merge-github-pr/SKILL.md');

    expect($selector)
        ->toContain('gh api --hostname github.com --paginate')
        ->toContain('jq -sc')
        ->toContain('GitHub API page is not an array')
        ->toContain('Resolve_by_AI:in-progress')
        ->toContain('SELECT_NEXT_FIXTURE=malformed')
        ->toContain('SELECT_NEXT_FIXTURE=failure')
        ->not->toContain('|| true');
    expect($workflow)
        ->toContain('helper-agents.inc')
        ->toContain('--merge --interactive-acceptance')
        ->toContain('operator\'s explicit consent to the one merge')
        ->toContain('It never selects a second issue');
    expect($batch)
        ->toContain('baseRefName')
        ->toContain('at most two repair attempts')
        ->toContain('real invocation of the CLI in a safe fixture')
        ->toContain('same pull request cannot be rebased')
        ->toContain('fails closed when that control line is missing or malformed');
    expect($merge)
        ->toContain('Interactive-acceptance mode is fail-closed')
        ->toContain('`--match-head-commit <accepted SHA>`');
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
