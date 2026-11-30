<?php

declare(strict_types = 1);

use Pekral\AiOlympus\AgentGuardOutcome;
use Symfony\Component\Process\Process;

function agentGuardPackageFile(string $relativePath): string
{
    return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $relativePath);
}

test('every confined agent runs the probe first and reports its protection in the handoff', function (string $agent): void {
    $definition = agentGuardPackageFile($agent === 'krang' ? 'commands/_shared/krang-workflow.inc' : 'agents/' . $agent . '.md');
    $section = installerDocsSection($definition, '## Runtime protection');

    expect($section)->toContain('Run `commands/_shared/agent-guard.sh probe claude` before any other command')
        ->and($section)->toContain('`**Protection:** inactive (<reason>)`')
        ->and($section)->toContain('keep temporary files in `$TMPDIR`')
        ->and(strpos($definition, '## Runtime protection'))->toBeLessThan((int) strpos($definition, '## Bash boundary'));
})->with(['leonardo', 'splinter', 'april', 'casey', 'shredder', 'krang']);

test('the dispatching session prepares the review worktree and a confined reviewer only reads in it', function (string $file, string $needle): void {
    expect(agentGuardPackageFile($file))->toContain($needle);
})->with([
    'a confined krang' => ['commands/_shared/krang-workflow.inc', 'The top-level session prepares the review worktrees and fetches their head commits.'],
    'krang' => [
        'commands/_shared/krang-workflow.inc',
        'Before the `leonardo` and `splinter` dispatches, record their runtime protection verdicts and prepare their review worktrees',
    ],
    'leonardo' => [
        'agents/leonardo.md',
        '**The dispatching session prepares the worktree, never you, when the dispatch names a prepared worktree.**',
    ],
    'splinter' => ['agents/splinter.md', 'When the dispatch names a prepared worktree, the dispatching session maintains it and you only read in it.'],
    'the batch' => [
        'commands/_shared/orchestration/batch-preparation.inc',
        'The root session prepares them before each round and removes them in *Run cleanup*.',
    ],
    'the checkout gate' => [
        'skills/code-review/references/branch-checkout-gate.md',
        '**When the dispatch names a prepared review worktree, the reviewer runs steps 1 and 5 only.**',
    ],
    'the cleanup' => ['commands/_shared/orchestration/stale-run-recovery.inc', '**A worktree this session prepared is its own.**'],
]);

test('every confined Codex adapter runs the probe and reports its protection', function (string $agent): void {
    $adapter = agentGuardPackageFile('codex/agents/' . $agent . '.toml');

    expect($adapter)->toContain('runs `.codex/commands/_shared/agent-guard.sh probe codex` and reports `**Protection:**`')
        ->and($adapter)->toContain('The mixed Codex session has no verified all-tool protection.');
})->with(['leonardo', 'splinter', 'april', 'casey', 'shredder', 'krang']);

test('every confined agent stops when strict mode meets an inactive protection', function (string $file): void {
    expect(agentGuardPackageFile($file))->toContain('Blocked: runtime protection inactive — <reason>');
})->with([
    'april' => ['agents/april.md'],
    'casey' => ['agents/casey.md'],
    'krang' => ['commands/_shared/krang-workflow.inc'],
    'krang on Codex' => ['codex/agents/krang.toml'],
    'leonardo' => ['agents/leonardo.md'],
    'leonardo on Codex' => ['codex/agents/leonardo.toml'],
    'shredder' => ['agents/shredder.md'],
    'splinter' => ['agents/splinter.md'],
]);

test('no writing role carries the runtime protection step', function (string $agent): void {
    expect(agentGuardPackageFile('agents/' . $agent . '.md'))->not->toContain('## Runtime protection');
})->with(['donatello', 'michelangelo', 'raphael']);

test('the boundary rule says an agent stopped by the guard reports Blocked and never retries another way', function (): void {
    $boundary = installerDocsSection(agentGuardPackageFile('rules/compound-engineering/orchestration.md'), '## Bash capability boundary');

    expect($boundary)->toContain('**An agent stopped by the guard reports `Blocked` and never retries the action through another tool or interpreter.**');
});

test('the boundary rule names the runtime agent guard and no longer says the package ships no runtime component', function (): void {
    $boundary = installerDocsSection(agentGuardPackageFile('rules/compound-engineering/orchestration.md'), '## Bash capability boundary');

    expect($boundary)->toContain('**The runtime agent guard — the enforced layer for the read-only roles (issue #695).**')
        ->and($boundary)->not->toContain('this instructions-only package deliberately does not ship')
        ->and($boundary)->not->toContain('this package ships instructions, never runtime code');
});

test('krang renders one runtime protection line per dispatched confined role', function (): void {
    $data = json_encode([
        'status' => 'completed',
        'summary' => 'Reviewed and merged.',
        'runtime_protection' => [
            ['role' => 'leonardo', 'protection' => 'active'],
            ['role' => 'splinter', 'platform' => 'codex', 'protection' => 'Blocked (session isolation unverified)'],
            ['role' => 'april', 'platform' => 'claude', 'protection' => 'inactive (tool isolation unverified)'],
        ],
    ], JSON_THROW_ON_ERROR);
    $process = new Process(['bash', dirname(__DIR__, 2) . '/commands/_shared/render-report.sh', '--data', '-']);
    $process->setInput($data);
    $process->run();

    $lines = array_values(
        array_filter(explode("\n", $process->getOutput()), static fn (string $line): bool => str_starts_with($line, '- Runtime protection: ')),
    );

    expect($lines)->toBe([
        '- Runtime protection: leonardo — active',
        '- Runtime protection: splinter (Codex) — Blocked (session isolation unverified)',
        '- Runtime protection: april (Claude Code) — inactive (tool isolation unverified)',
    ])->and(agentGuardPackageFile('commands/_shared/krang-workflow.inc'))->toContain(
        'so the completion report carries one `Runtime protection:` line per role',
    );
});

test('SECURITY.md carries one section per platform and every residual of the guard', function (): void {
    $guard = installerDocsSection(agentGuardPackageFile('SECURITY.md'), '## Runtime agent guard');

    expect($guard)->toContain('### Claude Code — what is enforced')
        ->and($guard)->toContain('### Codex — a mixed session')
        ->and($guard)->toContain('### Strict mode')
        ->and($guard)->toContain('### What stays outside the guard')
        ->and($guard)->toContain('A mixed Codex dispatch reports `inactive`')
        ->and($guard)->toContain('Run `vendor/bin/ai-olympus install --no-agent-guard`.')
        ->and($guard)->toContain('**The hook never allows a command only because no deny rule matched it.**')
        ->and($guard)->toContain(
            '**The hook returns `allow` in `bypassPermissions` for an inert command line, '
            . 'and in `default`, `acceptEdits`, and `dontAsk` only for a read-only line.**',
        )
        ->and($guard)->toContain('In `auto`, in `plan`, and in a mode the hook does not know (an absent mode included) it never returns `allow`')
        ->and($guard)->toContain('A session in `plan` mode uses the classifier of the auto mode by default, so the hook treats it like `auto`.')
        ->and($guard)->toContain('**File rules.** A `Read` or `Edit` deny or ask rule of these settings files')
        ->and($guard)->toContain('ends the hook with exit `2`, and so does every other exit status of the hook except `0`')
        ->and($guard)->toContain('**The hook never gives no decision outside `bypassPermissions`**')
        ->and($guard)->not->toContain('A no-decision output')
        ->and($guard)->toContain('`cd`, an assignment, `env`, `xargs`, `exec`, `watch`, `setsid`, `ionice`, `flock`, a path to a program')
        ->and($guard)->toContain('The list is closed, and no project rule extends it.')
        ->and($guard)->toContain(
            '**The cost:** outside `bypassPermissions` the hook approves only a read-only line of the closed list that an allow rule covers.',
        )
        ->and($guard)->toContain('a builtin named by a path, such as `/usr/bin/jobs` or `./jobs`, or in another case, is a builtin construct')
        ->and($guard)->toContain('a word that is, or contains, the `-I` replacement string stands for any one word of the rule')
        ->and($guard)->toContain('**The git object store is not writable.**')
        ->and($guard)->toContain('**Every worktree is read-only.**')
        ->and($guard)->not->toContain('and in `dontAsk` mode such a command is refused')
        ->and($guard)->not->toContain('Add the read-only commands your roles use to `permissions.allow` yourself')
        ->and($guard)->not->toContain('as the same command would without the guard')
        ->and($guard)->toContain('No all-tool host integration is verified by those fixtures.')
        ->and($guard)->not->toContain('hooks are read at session start');

    expect(agentGuardPackageFile('SECURITY.md'))->toContain(
        'a command piped into `sh` or an interpreter that reads it from standard input, '
        . 'and an option before a subcommand (`git -C . push`, `gh pr -R o/r merge`)',
    );

    $residuals = [
        '1. **Codex**',
        '2. **The main session without `--agent`**',
        '3. **A hook that does not run:**',
        '4. **A host without Bash confinement:**',
        '5. **A nested sandbox:**',
        '6. **The network.**',
        '7. **Inter-process channels',
        '8. **Linux only:**',
        '9. **A writing role or the main session can change the guard.**',
        '10. **A changed `composer.lock`**',
        '11. **macOS only: the here-document file of the system bash.**',
        '12. **`.claude/run/**` stays writable**',
        '13. **A confined `krang` does not finish the local steps after a merge.**',
    ];

    foreach ($residuals as $residual) {
        expect($guard)->toContain($residual);
    }
});

test('the manifest table documents the strict-mode key and that only the default branch sets it', function (): void {
    $manifest = installerDocsSection(agentGuardPackageFile('rules/general/general.md'), '## Project manifest');

    expect($manifest)->toContain('| `security.strict-agent-guard` | bool |')
        ->and($manifest)->toContain('The guard reads it from the default branch only, through `commands/_shared/read-manifest.sh`.');
});

test(
    'the boundary rule, SECURITY.md, and the merge skill hand the local post-merge steps to an unconfined session',
    function (string $file, string $needle): void {
        expect(agentGuardPackageFile($file))->toContain($needle);
    },
)->with([
    'SECURITY.md' => ['SECURITY.md', 'The top-level session without `--agent`, which the guard does not confine, runs those steps and the branch cleanup'],
    'the boundary rule' => [
        'rules/compound-engineering/orchestration.md',
        '**The local steps after a merge belong to an unconfined session.**',
    ],
    'the merge skill' => [
        'skills/merge-github-pr/SKILL.md',
        'A session that the runtime agent guard confines hands the local steps to the unconfined top-level session',
    ],
]);

test('the install summary of the guard makes no claim about when a session reads its hooks', function (): void {
    expect(AgentGuardOutcome::Registered->installMessage())->not->toContain('session start');
});

test(
    'a review in a worktree keeps its audit run directory outside the worktree and the cleanup ignores nested repositories',
    function (string $file, string $needle): void {
        expect(agentGuardPackageFile($file))->toContain($needle);
    },
)->with([
    'leonardo' => ['agents/leonardo.md', '**The audit run directory stays outside the worktree.**'],
    'SECURITY.md' => [
        'SECURITY.md',
        'keeps its security-audit run directory under `.claude/run/security-audit/<slug>-<role>/` of the project, outside the worktree',
    ],
    'splinter' => ['agents/splinter.md', '`.claude/run/security-audit/<slug>-splinter/<run-id>/` of the checkout that holds the shared brief'],
    'the clean check' => ['commands/_shared/krang-workflow.inc', 'skills/_shared/branch-worktree.sh remove'],
    'the head check' => ['agents/leonardo.md', 'It checks the head with `commands/_shared/agent-guard.sh review-head <head-sha>`.'],
    'the skill' => ['skills/security-audit/SKILL.md', 'every `scripts/audit-artifacts.sh` call names the worktree with `--tree <path>`'],
]);

test('no confined role keeps a write exception inside a review worktree', function (): void {
    expect(agentGuardPackageFile('commands/_shared/agent-guard.sh'))->not->toContain('AUDIT_RE')
        ->and(agentGuardPackageFile('SECURITY.md'))->not->toContain('of their own review worktree')
        ->and(agentGuardPackageFile('agents/leonardo.md'))->not->toContain('the one directory below the worktree that you may write');
});

test('SECURITY.md states that the macOS confinement creates no symbolic link anywhere', function (): void {
    $guard = installerDocsSection(agentGuardPackageFile('SECURITY.md'), '## Runtime agent guard');

    expect($guard)->toContain('On macOS a confined command creates no symbolic link anywhere')
        ->and($guard)->toContain('8. **Linux only:** `bwrap` binds by directory, never by name.')
        ->and(agentGuardPackageFile('commands/_shared/agent-guard.sh'))->toContain('profile+=\'(deny file-write-create (vnode-type SYMLINK))\'');
});

test('the guard states what the tracked run-directory check catches and which head it misses', function (): void {
    $guard = installerDocsSection(agentGuardPackageFile('SECURITY.md'), '## Runtime agent guard');
    $script = agentGuardPackageFile('commands/_shared/agent-guard.sh');

    expect($guard)->toContain('The check runs at the start of each `exec` and catches an entry that a ref or the index tracks at that moment.')
        ->and($guard)->toContain(
            'A head that no ref and no index names at the start of the last `exec` of a role is not caught, however it reached the object store',
        )
        ->and($guard)->toContain('a ref created later, a fetch by object id, or `FETCH_HEAD` alone, which names no ref')
        ->and($guard)->toContain('the next `exec` refuses to start only after that step')
        ->and($guard)->toContain('compared without case and compared through the filesystem')
        ->and($script)->toContain('It does not catch a head that no ref and no index')
        ->and($script)->toContain('or `FETCH_HEAD` alone')
        ->and($script)->not->toContain('never meets a repository a role built');
});

test('the krang Bash boundary grants the review worktree preparation only to the top-level session and the two review paths', function (): void {
    $boundary = installerDocsSection(agentGuardPackageFile('commands/_shared/krang-workflow.inc'), '## Bash boundary');

    expect($boundary)->toContain('prepare the review worktrees of a *Parallel CR round* only as the top-level session')
        ->and($boundary)->toContain('only for `.claude/worktrees/agent-cr-<slug>-leonardo` and `.claude/worktrees/agent-cr-<slug>-splinter`')
        ->and($boundary)->toContain(
            'run `git fetch origin`, the fetch of the pull-request head commit by its `headRefOid` into the repository\'s object store',
        )
        ->and($boundary)->toContain('`commands/_shared/agent-guard.sh review-head <head-sha>`')
        ->and($boundary)->toContain('`skills/_shared/branch-worktree.sh open --path <worktree> --head <head-sha>`')
        ->and($boundary)->toContain('`git worktree lock|unlock` on those two paths')
        ->and($boundary)->toContain('run `commands/_shared/agent-guard.sh preflight` and `verify` as *Runtime protection* directs')
        ->and($boundary)->toContain('the `git fetch origin` and the head fetch of the review worktree preparation above')
        ->and(agentGuardPackageFile('codex/agents/krang.toml'))->toContain('`gate-lock.sh`, `agent-guard.sh`, `pack-context.sh`');
});

test('the boundary rule gives the review worktrees to the top-level session that holds the krang role, as its Bash boundary does', function (): void {
    $rule = agentGuardPackageFile('rules/compound-engineering/orchestration.md');
    $boundary = installerDocsSection(agentGuardPackageFile('commands/_shared/krang-workflow.inc'), '## Bash boundary');
    $paths = '`.claude/worktrees/agent-cr-<slug>-leonardo` and `.claude/worktrees/agent-cr-<slug>-splinter`';
    $prepared = 'when the dispatch names a prepared worktree (`commands/_shared/krang-workflow.inc` *Bash boundary*); '
        . '`leonardo` and `splinter` then write no file in it.';
    $own = '**When the dispatch names no prepared review worktree**, `leonardo` and `splinter` each create, lock, move, and remove only their own '
        . 'review worktree of that path (`agents/leonardo.md` *Review worktree*, `agents/splinter.md`); neither writes a file in it.';

    expect($rule)->toContain('for the session that holds the `krang` role only when it is the top-level session, the review worktrees ' . $paths)
        ->and($rule)->toContain($prepared)
        ->and($rule)->toContain($own)
        ->and($rule)->not->toContain('for `leonardo` and `splinter` only, a review worktree')
        ->and($boundary)->toContain('only for ' . $paths);
});

test('SECURITY.md names the settings sources the hook reads and the ones it does not', function (): void {
    $guard = installerDocsSection(agentGuardPackageFile('SECURITY.md'), '## Runtime agent guard');

    expect($guard)->toContain('the user `settings.json` in `$CLAUDE_CONFIG_DIR` when the variable is set and in `~/.claude` otherwise')
        ->and($guard)->toContain('A settings file the hook cannot read, and a user file it cannot locate, make it ask.')
        ->and($guard)->toContain(
            'and no managed setting outside the two `managed-settings.json` files and their `managed-settings.d` drop-in files above',
        );
});

test('the dispatching session refreshes the default-branch ref with a prepared review worktree', function (string $file, string $needle): void {
    expect(agentGuardPackageFile($file))->toContain($needle);
})->with([
    'krang' => ['commands/_shared/krang-workflow.inc', 'The top-level session prepares the review worktrees and fetches their head commits.'],
    'leonardo' => ['agents/leonardo.md', 'It runs `git fetch origin` in every round, which refreshes `origin/<default branch>` for the review.'],
    'the checkout gate' => [
        'skills/code-review/references/branch-checkout-gate.md',
        'The dispatching session has already run `git fetch origin` in this round, which refreshes `origin/$DEFAULT_BRANCH`',
    ],
]);

test('SECURITY.md distinguishes the native Codex shell policy from whole-role isolation', function (): void {
    expect(installerDocsSection(agentGuardPackageFile('SECURITY.md'), '## Runtime agent guard'))
        ->toContain('The native `--sandbox read-only` option governs shell execution.');
});

test('the boundary rule states the decisions of the hook as the code makes them', function (): void {
    $boundary = installerDocsSection(agentGuardPackageFile('rules/compound-engineering/orchestration.md'), '## Bash capability boundary');
    $script = agentGuardPackageFile('commands/_shared/agent-guard.sh');

    expect($boundary)->toContain(
        'while no deny and no ask rule exists, and never while a file rule '
        . '(a `Read`, `Edit`, `Write`, `MultiEdit`, or `NotebookEdit` deny or ask rule) exists',
    )
        ->and($boundary)->toContain(
            'and only while no file rule exists. In no mode does it return `allow` while it does not fully understand the settings of the session',
        )
        ->and($boundary)->toContain(
            'a top-level key outside a closed list of keys that cannot widen what the hook allows (`allowManagedPermissionRulesOnly`, for example), '
            . 'a settings `env` block that names a variable the hook reads itself',
        )
        ->and($boundary)->toContain(
            'a session directory other than the project root (a subdirectory included). '
            . 'In `auto`, in `plan`, and in any other mode it never returns `allow`.',
        )
        ->and($boundary)->not->toContain('change no permission decision')
        ->and($boundary)->not->toContain('a session directory outside the project root')
        ->and($boundary)->not->toContain('for an inert command line or while no deny, no ask, and no file rule')
        ->and($boundary)->toContain('Every other command gets `deny` or `ask`: the hook is the complete decider and never gives no decision')
        ->and($boundary)->toContain('and otherwise `deny` or `ask`: the hook never gives no decision.')
        ->and($boundary)->not->toContain('or no decision, and the harness applies its own permission rules')
        ->and($script)->toContain('decider: it never leaves a command to the harness')
        ->and($script)->toContain('MANAGED_SETTINGS_DIRS=(\'/Library/Application Support/ClaudeCode\' \'/etc/claude-code\')')
        ->and($script)->not->toContain('gets no decision');
});

test('SECURITY.md states the unmodelled keys, the glob file rules, the drop-in files, and the settings sources the hook does not read', function (): void {
    $guard = installerDocsSection(agentGuardPackageFile('SECURITY.md'), '## Runtime agent guard');

    expect($guard)->toContain('with the `managed-settings.d/*.json` drop-in files of each of these directories in alphabetical order')
        ->and($guard)->toContain('a name with a `*` or `?` glob that can match a file tool counts as well (`Rea*`, `R*`)')
        ->and($guard)->toContain(
            'The hook models only the `permissions` keys `allow`, `deny`, `ask`, `defaultMode`, and `additionalDirectories`, '
            . 'and it knows a closed list of top-level keys',
        )
        ->and($guard)->toContain('(`blockReadsOutsideWorkingDirectories`, for example)')
        ->and($guard)->toContain(
            'the MDM profile, the server-managed settings, the managed settings that an embedding host passes (the SDK `managedSettings`)',
        )
        ->and($guard)->toContain('the output of a `policyHelper`, and a file that `--settings` names stay unread')
        ->and($guard)->toContain('**Unmodelled keys and sources.** The hook returns `allow` only from a picture of the settings that it fully understands')
        ->and($guard)->toContain('(`allowManagedPermissionRulesOnly` and `allowManagedHooksOnly` are not on the list)')
        ->and($guard)->toContain('**Rule tool names.** The hook classifies every deny and ask rule by its tool name, with case and whitespace folded.')
        ->and($guard)->toContain(
            'it also reads `.claude/settings.local.json` in the root of the main checkout, because the harness reads the local file there',
        )
        ->and($guard)->not->toContain('or no decision');
});

test('SECURITY.md states the session directory, the env variables, the inert keys, and the residuals of the settings picture', function (): void {
    $guard = installerDocsSection(agentGuardPackageFile('SECURITY.md'), '## Runtime agent guard');

    expect($guard)->toContain('So the hook allows only when the `cwd` is the project root and that root is its git toplevel.')
        ->and($guard)->toContain(
            '(a subdirectory of the root included) it reads the project files of that directory and of its git toplevel '
            . 'for their `deny` and `ask` rules only',
        )
        ->and($guard)->toContain('a closed list of top-level keys that cannot widen what the hook allows')
        ->and($guard)->not->toContain('a closed list of top-level keys that change no permission decision')
        ->and($guard)->toContain(
            '`hooks` and `enabledPlugins` can add another hook, but the decision of the harness takes `deny` over `ask` over `allow` across hooks',
        )
        ->and($guard)->toContain(
            'A settings `env` block of any source that names a variable the hook reads itself (`CLAUDE_CONFIG_DIR`, `CLAUDE_PROJECT_DIR`, `HOME`',
        )
        ->and($guard)->toContain('Other `env` content is inert.')
        ->and($guard)->toContain('A plugin mod that handles `tool.check` can approve a call that the hook denied or asked for')
        ->and($guard)->toContain(
            'A session started with `--setting-sources`, or an SDK `settingSources`, can leave out a source whose `allow` rules the hook still uses.',
        )
        ->and($guard)->toContain('When two `PreToolUse` hooks rewrite the same call with `updatedInput`, the documentation does not say whose input runs.')
        ->and($guard)->toContain(
            'After `/cd` followed by a shell `cd` back to the project root, the hook cannot see that the primary working directory moved',
        )
        ->and($guard)->toContain('the hook cannot find the original home directory');
});
