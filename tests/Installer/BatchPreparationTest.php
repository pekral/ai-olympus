<?php

declare(strict_types = 1);

use Symfony\Component\Process\Process;

function batchPrepPlanStep(string $evidence): string
{
    $process = new Process([TEST_AI_ROUTER_BINARY, 'parallel', '--step']);
    $process->setInput($evidence);
    $process->run();

    return trim(str_replace("\n", ' ', $process->getOutput()));
}

test('the root session runs a manifest file under the lock and never types a manifest command into a shell line', function (): void {
    $batch = packageSource('commands/_shared/orchestration/batch-preparation.inc');

    expect($batch)->toContain('`( cd <worktree> && ~/.local/share/ai-olympus/bin/ai-quality-gate olympus-validation --manifest <file> --exclusive )`')
        ->and($batch)->toContain('`git -C <the unit worktree> rev-parse HEAD` prints the same SHA')
        ->and($batch)->toContain('Run it from inside the unit worktree, in a subshell:')
        ->and($batch)->toContain('The subshell leaves the working directory of the root session in the shared tree.')
        ->and($batch)->toContain('The manifest then tests the unit head and never the checkout of the shared tree.')
        ->and($batch)->toContain('The root session never types, copies, or interpolates a manifest command into a shell line.')
        ->and($batch)->toContain('A command that carries `$(`, a backtick, or another shell metacharacter is refused as `invalid`, and nothing runs.')
        ->and($batch)->toContain('~/.local/share/ai-olympus/bin/ai-quality-gate olympus-validation --manifest <the manifest file of the unit> --exclusive )`.')
        ->and($batch)->not->toContain('`cd <the unit worktree> &&')
        ->and($batch)->toContain('Exit `6` (the lock wait ran out) is `Blocked`.')
        ->and($batch)->toContain('Dispatch `donatello` in *Fast scoped validation mode* only on exit `3` or `4`')
        ->and($batch)->not->toContain('commands/_shared/run-gate.sh --exclusive --command "<command>"` for the commands of a validation manifest')
        ->and($batch)->not->toContain('one command at a time, as `<commands>/_shared/run-gate.sh --exclusive');

    expect(packageSource('commands/_shared/run-gate.sh'))->toContain('gate_lock_enter "$timeout"');
});

test('a manifest command with command substitution is refused as invalid under --exclusive and never runs', function (): void {
    $project = sys_get_temp_dir() . '/batch-prep-exclusive-' . bin2hex(random_bytes(6));
    mkdir($project . '/vendor/bin', 0777, recursive: true);
    file_put_contents($project . '/vendor/bin/pest', "#!/usr/bin/env bash\necho ok\n");
    chmod($project . '/vendor/bin/pest', 0755);
    file_put_contents($project . '/manifest.json', json_encode([
        'head_sha' => 'abc1234',
        'tests' => ['vendor/bin/pest --filter=$(touch ' . $project . '/marker)'],
    ], JSON_THROW_ON_ERROR));

    (new Process(['git', 'init', '-q'], $project))->mustRun();

    $lockDir = $project . '/machine';
    $process = new Process(
        [(string) getenv('HOME') . '/.local/share/ai-olympus/bin/ai-quality-gate', 'olympus-validation', '--manifest', $project . '/manifest.json', '--exclusive'],
        $project,
        ['AI_OLYMPUS_LOCK_DIR' => $lockDir],
    );
    $process->run();

    $markerExists = file_exists($project . '/marker');
    $lockExists = file_exists($lockDir . '/ai-olympus-gate.lock');

    (new Process(['rm', '-rf', $project]))->mustRun();

    expect($process->getExitCode())->toBe(3)
        ->and($process->getOutput())->toContain('"status": "invalid"')
        ->and($process->getOutput())->toContain('"escalate": true')
        ->and($markerExists)->toBeFalse()
        ->and($lockExists)->toBeFalse();
});

test('siblings never block each other in the planner, and the planner shows why', function (): void {
    $batch = packageSource('commands/_shared/orchestration/batch-preparation.inc');

    expect($batch)->toContain('**No `live` line for a sibling.**')
        ->and($batch)->toContain('**No `live` line for the holder of the gate lock.**')
        ->and($batch)->toContain('**A heavy step that the planner still holds back because of a sibling or the gate lock is dispatched anyway.**')
        ->and($batch)->toContain('The command waits inside `run-gate.sh`. Only exit `6` (the lock wait ran out) is `Blocked`.');

    $worktreeA = '.claude/worktrees/agent-batch-gh-1-krang';
    $worktreeB = '.claude/worktrees/agent-batch-gh-2-krang';

    $withSibling = "step|gh-1|write|{$worktreeA}|feat/a||src/A.php\nlive|gh-2|write|{$worktreeB}|feat/b|src/A.php\n";
    $withoutSibling = "step|gh-1|write|{$worktreeA}|feat/a||src/A.php\n";
    $heavyWithSibling = "step|gh-1|heavy|{$worktreeA}|feat/a||\nlive|gh-2|heavy|{$worktreeB}|feat/b|\nlive|gate-lock|heavy|unknown||\n";
    $heavyWithoutSibling = "step|gh-1|heavy|{$worktreeA}|feat/a||\n";

    expect(batchPrepPlanStep($withSibling))->toBe('step=gh-1 decision=wait blocker=gh-2 reason=files-overlap:gh-2:src/A.php')
        ->and(batchPrepPlanStep($withoutSibling))->toBe('step=gh-1 decision=parallel')
        ->and(batchPrepPlanStep($heavyWithSibling))->toBe('step=gh-1 decision=wait lock=gate blocker=gh-2 reason=heavy-job:gh-2')
        ->and(batchPrepPlanStep($heavyWithoutSibling))->toBe('step=gh-1 decision=parallel lock=gate');
});

test('the batch is a named path in the concurrency, orchestration, and git rules and adds no byte to krang.md', function (): void {
    $concurrency = packageSource('rules/compound-engineering/concurrency.md');
    $orchestration = packageSource('rules/compound-engineering/orchestration.md');
    $git = packageSource('rules/git/general.md');
    $krang = packageSource('commands/_shared/krang-workflow.inc');

    expect($concurrency)->toContain('**A batch the operator starts with `/prepare-issue-for-merge` is a separate path.**')
        ->and($concurrency)->toContain('The root session holds the `krang` role for every unit')
        ->and($concurrency)->toContain('`.claude/worktrees/agent-batch-<source-slug>-krang`')
        ->and($concurrency)->toContain('At most 3 units run at once, or the lower `parallel.max-units`')
        ->and($concurrency)->toContain('`~/.local/share/ai-olympus/bin/ai-agent-router parallel --step` ignores a sibling and the gate-lock holder as evidence')
        ->and($concurrency)->toContain('goes through `<commands>/_shared/run-gate.sh` and the gate locks below')
        ->and($concurrency)->toContain('**Three sanctioned exceptions exist.**')
        ->and($concurrency)->not->toContain('Two sanctioned exceptions exist.')
        ->and($concurrency)->toContain('The third is the operator batch (*Parallel units* below)')
        ->and($concurrency)->toContain('the orchestrator never creates a worktree for a single unit of any other request');

    expect($orchestration)->toContain('The parallel implementation batch remains one blocking `Task` per unit in its own worktree.')
        ->and($orchestration)->toContain('**The operator batch of `/prepare-issue-for-merge` and `/do-it`.**')
        ->and($orchestration)->toContain('(`commands/_shared/orchestration/batch-preparation.inc`)')
        ->and($orchestration)->toContain('- **One exception: the operator batch.** A session that runs `/prepare-issue-for-merge` with several references')
        ->and($orchestration)->toContain('It ends its turn without a result only while every unit waits for a running dispatch.')
        ->and($orchestration)->toContain('**One exception: the operator batch.** A session that holds the `krang` role for several units')
        ->and($orchestration)->toContain('That wait is a valid stopping point only in that state')
        ->and($orchestration)->toContain('The rule applies unchanged in every other state.');

    expect($git)->toContain('**The batch command is an explicit request.**')
        ->and($git)->toContain('the root session holds the `krang` role for all of them')
        ->and($git)->toContain('and the deletion of the branch of a merged unit under item 3 below');

    // The pointer lives in a reference that krang already loads for prepare-only mode.
    expect($krang)->not->toContain('batch-preparation.md')
        ->and($krang)->toContain('(except the operator batch, *Starting the orchestrator*)')
        ->and(strlen($krang))->toBeLessThanOrEqual(135_000 - 1);
});

test('the grant runs every helper for a unit tree in a subshell, so the root session never leaves the shared tree', function (): void {
    $batch = packageSource('commands/_shared/orchestration/batch-preparation.inc');
    $skill = packageSource('commands/_shared/orchestration/verify-merge-readiness.inc');
    $merge = packageSource('skills/merge-github-pr/SKILL.md');

    expect($batch)->toContain('`( cd <worktree> && <shared tree>/<commands>/_shared/verify-gate.sh --tier full <sha> )`')
        ->and($batch)->toContain('The parentheses are required: a bare `cd` persists in the main session')
        ->and($batch)->toContain('`git check-ref-format --branch`')
        ->and($skill)->toContain('tree runs as `( cd <the unit worktree> && … )`, because the unit worktree is the checked-out head')
        ->and($merge)->toContain('In a batch, the unit worktree is the checked-out head: run this step as `( cd <the unit worktree> && … )`');

    // No line of the batch path moves the shell with a bare cd: every cd sits inside parentheses.
    preg_match_all('/`cd [^`]*`/', $batch, $bareCd);

    expect($bareCd[0])->toBe([]);
});
