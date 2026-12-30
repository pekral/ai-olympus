<?php

declare(strict_types = 1);

test('krang decides each step against the runs in progress through the one planner', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $read = static fn (string $path): string => (string) file_get_contents($packageDir . '/' . $path);

    $rule = $read('rules/compound-engineering/concurrency.md');
    expect($rule)->toContain('## Parallel steps against the runs in progress');
    expect($rule)->toContain('The decision has one owner: `~/.local/share/ai-olympus/bin/ai-agent-router parallel --step`.');
    expect($rule)->toContain('`krang` never judges alone that a step may overlap another run.');
    expect($rule)->toContain('one `live|<id>|<kind>|<tree>|<branch>|<files>` line per run in progress, never one for its own run');
    expect($rule)->toContain(
        'the holder of the write-lock, the worktrees whose lock reason names a live `pid <N>`, and the holder of the gate lock',
    );
    expect($rule)->toContain('`krang` runs no memory read for a step decision.');
    expect($rule)->toContain('When *Critical-finding memory read* (`commands/_shared/krang-workflow.inc`) already ran in this run');
    expect($rule)->toContain('each returned entry whose `paths` names a file every write run changes gives one `shared|<path>|<slug>` line');
    expect($rule)->toContain('Without that read the input carries no `shared` line.');
    expect($rule)->not->toContain('what the project memory recorded');
    expect($rule)->toContain('The memory adds a block and never lifts one.');
    expect($rule)->toContain(
        '`decision=wait` means it does not dispatch and writes the `blocker` and the `reason` into the unit\'s `## Plan & work breakdown`',
    );
    expect($rule)->toContain('It never overwrites, resets, or switches the tree or the branch of another run to get past a wait.');
    expect($rule)->toContain('The planner answers `parallel` with `lock=gate` when no live run is heavy and no live writer holds the gate\'s tree.');
    expect($rule)->toContain('so two gates of one project never run at the same time');
    expect($rule)->toContain('`git worktree add --detach <path> <head-sha>`');
    expect($rule)->toContain('Three sanctioned exceptions exist.');
    expect($rule)->not->toContain('docs/memory/PROJECT_MEMORY.md');

    $krang = krangContractText();
    expect($krang)->toContain('**Decide each step against the runs in progress.**');
    expect($krang)->toContain('`~/.local/share/ai-olympus/bin/ai-agent-router parallel --step`');
    expect($krang)->toContain('`@rules/compound-engineering/concurrency.md` *Parallel steps against the runs in progress* owns the evidence');
    expect($krang)->toContain('On `decision=wait` never dispatch the step.');
    expect($krang)->not->toContain('over the live runs and the project memory');
    expect((string) file_get_contents(dirname(__DIR__, 2) . '/commands/_shared/krang-workflow.inc'))->toContain(
        'commands/_shared/orchestration/analysis-only-routing.inc',
    );
    expect((string) file_get_contents(dirname(__DIR__, 2) . '/docs/agents.md'))->not->toContain('shared-resource entries of the project memory');
    expect($krang)->toContain('**Decide this step first**');

    expect($read('codex/agents/krang.toml'))->toContain('`~/.local/share/ai-olympus/bin/ai-agent-router parallel` for batches and add `--step` for a live step');
    expect($read('agents/donatello.md'))->toContain('**A dispatch that names a gate worktree** runs the pre-push gate there');
    expect($read('rules/git/general.md'))->toContain('*Parallel steps against the runs in progress*');
    expect($read('CHANGELOG.md'))->toContain('(#369)');
});

test('krang treats unreadable evidence as a wait and gives every wait one end', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $read = static fn (string $path): string => (string) file_get_contents($packageDir . '/' . $path);
    $rule = $read('rules/compound-engineering/concurrency.md');

    expect($rule)->toContain('- **Unreadable evidence is a wait.** A missing `live` line never means an idle machine.');
    expect($rule)->toContain('1. An evidence source it cannot read.');
    expect($rule)->toContain('2. A lock directory with no readable holder file.');
    expect($rule)->toContain('3. A planner that exits non-zero.');
    expect($rule)->toContain('A brief gives the run id (its slug), the tree `unknown`');
    expect($rule)->toContain('`write` for every other role, including a role this rule does not name');

    expect($rule)->toContain('- **A wait has one end.** A wait ends in one of two ways, by the kind of blocker.');
    expect($rule)->toContain('1. **The blocker is a unit of this request.**');
    expect($rule)->toContain('`krang` decides again after that handoff, at most three decisions in total, the first included.');
    expect($rule)->toContain('A step that still waits after the third decision stops with `Blocked`, naming the blocker and the `reason`.');
    expect($rule)->toContain('2. **The blocker is another run, a lock, or unreadable evidence.**');
    expect($rule)->toContain('another top-level session never reports to this one');
    expect($rule)->toContain('`krang` stops with `Blocked` at once, naming the blocker and the `reason`');
    expect($rule)->toContain('In both cases `krang` runs *Run cleanup* (`commands/_shared/krang-workflow.inc` step 7) before the stop');
    expect($rule)->not->toContain('exit `6`, *One gate lock per resource*');
    expect($rule)->not->toContain('at most three times for one step');
    expect($rule)->toContain('- **The write-lock holder is not a second wait.** This applies to a `write` step.');
    expect($rule)->toContain('`krang` does not decide again for it. A `heavy` step first takes the gate-worktree decision of *A gate beside other runs*');
    expect($rule)->toContain('A locked worktree whose reason carries no valid `pid <N>` token counts as live with the kind `write`');
    expect($read('CHANGELOG.md'))->toContain('after at most three decisions in total, the first included, when the blocker is a unit of the request');
    expect($rule)->not->toContain('decides again when the blocker is gone');

    $krang = krangContractText();
    expect($krang)->toContain('owns the evidence, the input, the checks, the wait, and the gate worktree');
    expect($krang)->toContain('Before you dispatch a step, run `~/.local/share/ai-olympus/bin/ai-agent-router parallel --step`');
    expect($krang)->not->toContain('a step that writes or runs a heavy job');
    expect($read('docs/agents.md'))->toContain('Before it dispatches a step, `krang` also decides');
});

test('the ledgers of a run are keyed to its slug and a ledger written beside another run is a collision', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $rule = (string) file_get_contents($packageDir . '/rules/compound-engineering/concurrency.md');

    expect($rule)->toContain('- **Ledgers.** The ledgers of a run (the brief, `.dispatches`, `.audit`, `.routing`) are keyed to its slug');
    expect($rule)->toContain('in the file list of the other run\'s `live` line, so the planner sees the collision');
    expect((string) file_get_contents($packageDir . '/CHANGELOG.md'))->toContain('a file, a branch, a ledger, or a tree of a live run waits');
});

test('the gate worktree runs the pre-push tier only and is removed by krang in Run cleanup', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $read = static fn (string $path): string => (string) file_get_contents($packageDir . '/' . $path);
    $rule = $read('rules/compound-engineering/concurrency.md');

    expect($rule)->toContain('runs the `pr` tier only, never *Finalization*');
    expect($rule)->toContain('every fix is made in the unit\'s own tree');
    expect($rule)->toContain('The run records the worktree path in its handoff and stops `Blocked` when `git worktree add` fails');
    expect($rule)->toContain('The run leaves the worktree in place and records its path in its handoff.');
    expect($rule)->toContain(
        '`krang` removes `.claude/worktrees/agent-gate-<source-slug>` in *Run cleanup* (`commands/_shared/krang-workflow.inc` step 7)',
    );
    expect($rule)->toContain('under the clean check and the confirmed-dead probe');
    expect($rule)->toContain('A subagent hands the path back and removes nothing');
    expect($rule)->not->toContain('The run removes the worktree once it is clean');
    expect($rule)->toContain('- **The record is discarded with the worktree.**');
    expect($rule)->not->toContain('The record stays in the tree that ran.');

    expect(krangContractText())->toContain('any gate worktree (`.claude/worktrees/agent-gate-<source-slug>`)');
    expect($read('agents/donatello.md'))->toContain(
        'record the path in your handoff and leave the worktree in place, because `krang` removes it in *Run cleanup*',
    );
    expect($read('agents/donatello.md'))->not->toContain('remove it once it is clean');
    expect($read('agents/donatello.md'))->toContain(
        'run `git worktree add|lock` for a parallel unit\'s own worktree or the gate worktree a dispatch names;',
    );
    expect($read('rules/git/general.md'))->toContain('and removes a gate worktree once it is clean');
    expect($read('rules/git/general.md'))->toContain('removes the review, parallel-unit, and gate worktrees of an orchestrated run');
});

test(
    'krang plans parallel batches with the deterministic planner and the gate locks keep a heavy job off every resource another one uses',
    function (): void {
        $packageDir = dirname(__DIR__, 2);
        $read = static fn (string $path): string => skillContractSource($packageDir . '/' . $path);
    
        $krang = krangContractText();
        expect($krang)->toContain('*Plan parallel batches*');
        expect($krang)->toContain('~/.local/share/ai-olympus/bin/ai-agent-router parallel');
        expect($krang)->toContain('a unit with no named file stays empty, which keeps it out of every parallel batch');
        expect($krang)->toContain('dispatch the step-5 `donatello` runs as blocking `Task` calls in **one** message');
        expect($krang)->toContain('**A unit in a `mode.<k>=parallel` batch takes no write-lock**');
        expect($krang)->toContain('**Remove the implementation worktree of a parallel unit**');
    
        $concurrency = $read('rules/compound-engineering/concurrency.md');
        expect($concurrency)->toContain('## One gate lock per resource');
        expect($concurrency)->toContain('**3600** by default');
        expect($concurrency)->toContain('`<commands>/_shared/run-gate.sh --exclusive --command "<command>"`');
        expect($concurrency)->toContain(
            'Gate runs, dependency installs (`composer install`, `npm ci`), and full test suites never run beside another command that uses the same'
            . ' resource',
        );
    
        $donatello = $read('agents/donatello.md');
        expect($donatello)->toContain('run-gate.sh --exclusive --command "<command>"');
        expect($donatello)->toContain('**A parallel unit**');
    
        foreach (['skills/process-code-review/SKILL.md', 'skills/merge-github-pr/SKILL.md', 'AGENTS.md', 'CLAUDE.md'] as $path) {
            expect($read($path))->toContain('run-gate.sh --exclusive --command');
        }
    
        expect($read('skills/resolve-issue/references/quality-gates.md'))->toContain(
            'in the machine directory `${XDG_CACHE_HOME:-$HOME/.cache}/ai-olympus`',
        );
        expect($read('rules/compound-engineering/backlog.md'))->toContain('**State what can run in parallel.**');
    },
);

test('the gate lock wait survives the harness call timeout without a hard stop or an endless loop', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $read = static fn (string $path): string => skillContractSource($packageDir . '/' . $path);

    $owner = $read('skills/resolve-issue/references/quality-gates.md');
    expect($owner)->toContain('### Waiting for the gate lock — the harness call timeout');
    expect($owner)->toContain('run it in the background and wait for its completion notification');
    expect($owner)->toContain('or in the foreground with the maximum tool timeout');
    expect($owner)->toContain('A call the harness stopped while it waited is not exit `3` or `6`');
    expect($owner)->toContain('at most 7 re-runs');
    expect($owner)->toContain('never start a second copy while one still runs');
    expect($owner)->toContain('never a `pgrep -f` or `ps | grep` loop');

    foreach ([
        'agents/donatello.md',
        'commands/_shared/orchestration/process-code-review.inc',
        'skills/merge-github-pr/SKILL.md',
        'rules/compound-engineering/concurrency.md',
    ] as $path) {
        expect($read($path))->toContain('*Waiting for the gate lock*');
    }
});

test('a parallel unit never switches a branch in the shared tree', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $read = static fn (string $path): string => (string) file_get_contents($packageDir . '/' . $path);
    $worktree = '`.claude/worktrees/agent-impl-<source-slug>-donatello`';

    expect(krangContractText())->toContain(
        'For a parallel unit, every dispatch of this step (the rounds, the fixes, *Finalization*, and the publish) '
        . 'names the unit\'s worktree path ' . $worktree . ' and runs there',
    );
    expect(krangContractText())->toContain('a parallel unit still takes no write-lock');
    expect($read('skills/resolve-issue/SKILL.md'))->toContain('Skip this step when the dispatch names a parallel-unit worktree');
    $reviewSkill = $read('commands/_shared/orchestration/process-code-review.inc');
    expect($reviewSkill)->toContain(
        'When the caller names a worktree, run each write step with `git -C <path>`, never in the shared tree.',
    );
    expect($reviewSkill)->toContain(
        'The implementation agent opens the admitted revision in its assigned clean checkout for fixes and finalization.',
    );
    expect($reviewSkill)->not->toContain('switch and pull inside it');
    expect($read('agents/donatello.md'))->toContain('never switch a branch in the shared tree');
    expect($read('rules/compound-engineering/concurrency.md'))->toContain('Git refuses to check out a branch that another worktree holds');
});

test('the gate lock clears a reclaim directory on a confirmed-dead holder, never on its age', function (): void {
    $rule = (string) file_get_contents(dirname(__DIR__, 2) . '/rules/compound-engineering/concurrency.md');
    $script = (string) file_get_contents(dirname(__DIR__, 2) . '/commands/_shared/gate-record.sh');

    expect($rule)->toContain(
        'is removed only when that holder is confirmed dead by the same probe, so no waiter that probes a stopped but alive waiter\'s directory removes it',
    );
    expect($rule)->toContain('One race stays open, because `mkdir` has no compare-and-delete');
    expect($rule)->not->toContain('however long it stays stopped');
    expect($rule)->not->toContain('never removes a live lock');
    expect($script)->toContain('One race stays open: mkdir has no compare-and-delete');
    expect($rule)->toContain('counts as live for one minute');
    expect($rule)->not->toContain('older than a minute belongs to a killed waiter');
    expect($script)->toContain('gate_reclaim_is_stale')->toContain('gate_lock_is_stale "$dir"');
});

test('the startup sweep names the implementation worktrees of a parallel unit as well as the review worktrees', function (): void {
    $sweep = (string) file_get_contents(dirname(__DIR__, 2) . '/commands/_shared/orchestration/stale-run-recovery.inc');

    expect($sweep)->toContain('`agent-impl-*` included');
    expect($sweep)->not->toContain('a peer\'s CR pass');
});

test('the interactive-testing skill closes its own browser tabs and cleans up test data through a script', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $skill = skillContractSource($packageDir . '/skills/interactive-testing/SKILL.md');
    $raphael = (string) file_get_contents($packageDir . '/agents/raphael.md');
    $auto = (string) file_get_contents($packageDir . '/skills/auto-interactive-testing/SKILL.md');
    $assignment = (string) file_get_contents($packageDir . '/skills/test-assignment/SKILL.md');

    $tabs = installerDocsSection($skill, '## Browser tabs');
    $cleanup = installerDocsSection($skill, '## Scripted cleanup');
    $missingData = installerDocsSection($skill, '## Missing test data');
    $raphaelBash = installerDocsSection($raphael, '## Bash boundary');

    // Tabs: the run closes only the tabs it opened, on every terminating path, through the browser tool.
    expect($tabs)->toContain('- **Open a tab of your own.**')
        ->toContain('Never navigate, reload, or reuse a tab this run did not open.')
        ->toContain('- **Close every tab you opened when testing ends.**')
        ->toContain('`Passed`, `Failed`, `Partial`, `Blocked`, and an aborted run')
        ->toContain('A failure or a blocked sign-in never keeps the tab open.')
        ->toContain('`tabs_close_mcp` of Claude in Chrome')
        ->toContain('documented tab-close API of the `cua_repl` browser tools')
        ->toContain('Never close the window, never end the browser process, and never use a shell command for this.')
        ->toContain('- **Never close a tab you did not open.**')
        ->toContain('close only an identifier in your record')
        ->toContain('- **A tab that will not close is reported.**');
    expect($skill)->not->toContain('Keep the tab open so the user can sign in there.');
    expect($skill)->not->toContain('Keep the relevant browser tab open when handing a failure');
    expect($skill)->toContain('6. Close every browser tab this run opened, as *Browser tabs* states, on every terminating path.');

    // Cleanup: the project mechanism first, then one scratch script, then the browser, inside the data limits.
    expect($cleanup)->toContain('**Keep a record as you work.**')
        ->toContain('Cleanup acts on this record only.')
        ->toContain('1. **The project\'s own cleanup mechanism.**')
        ->toContain('A mechanism that wipes, resets, or truncates the database is never used.')
        ->toContain('2. **One scratch script.**')
        ->toContain('in one pass through the application console or through parameterized SQL on the same verified local database.')
        ->toContain('3. **The browser.**')
        ->toContain('The report states that the browser fallback ran and why.')
        ->toContain('*Local target only*, *The database is shown to be a development or test database*,')
        ->toContain('*Database writes are scoped to test fixtures*, *Access stays untouched*, *Restore every change*,')
        ->toContain('and *No unauthorized side effects*')
        ->toContain('- **Values are data, never code.**')
        ->toContain('`json_decode(file_get_contents(...), true)`')
        ->toContain('It never writes a value from the record into its own source.')
        ->toContain('Create both files owner-only (for example under `umask 077`) and delete both afterwards, also when the script failed.')
        ->toContain('Use this when no script path exists or when the script failed')
        ->toContain('Never widen the script after it is generated.')
        ->toContain('as new files with unique names')
        ->toContain('never over an existing file and never inside the repository. Run the script once.')
        ->toContain('read the deleted records back through the application\'s code, and in the UI where they are visible.')
        ->toContain('Report each deleted record and each restored attribute under **Cleanup**');
    expect($cleanup)->not->toContain('Use this only when no script path exists');
    expect($cleanup)->not->toContain('It restores an attribute only when the attribute still holds the value this run set');
    expect($cleanup)->not->toContain('and the restored values back');
    expect($skill)->toContain('Keep the record that *Scripted cleanup* requires as you work.')
        ->toContain('Every browser tab this run opened is closed, and no other tab was closed.');

    // The Cleanup report names the mechanism and the tabs.
    expect($skill)->toContain(
        'the cleanup mechanism that ran (project mechanism, scratch script, or browser fallback with its reason), the browser tabs this run closed',
    );

    // The limits the script obeys are named in the data-change section and never restated in the script section.
    $limits = [
        'Local target only',
        'The database is shown to be a development or test database',
        'Database writes are scoped to test fixtures',
        'Access stays untouched',
        'Restore every change',
        'No unauthorized side effects',
    ];

    foreach ($limits as $limit) {
        expect($missingData)->toContain('- **' . $limit . '.**');
    }

    expect($cleanup)->not->toContain('It uses no database client');

    // The scratch script stays inside the scratch or temporary directory, never in an existing file or a repository.
    expect($raphaelBash)->toContain('a new file in the session\'s scratch directory or the operating system\'s temporary directory,')
        ->toContain('never to an existing file and never inside a repository');
    expect($raphaelBash)->not->toContain('to a path outside the repository');

    // Every file that uses the skill references the owner sections and never restates them.
    expect($raphael)->toContain('`@skills/interactive-testing/SKILL.md` *Browser tabs*')
        ->toContain('`@skills/interactive-testing/SKILL.md` *Scripted cleanup*');
    expect($auto)->toContain('`@skills/interactive-testing/SKILL.md` *Scripted cleanup*')
        ->toContain('`@skills/interactive-testing/SKILL.md` *Browser tabs*');
    expect($assignment)->toContain('`@skills/interactive-testing/SKILL.md` *Scripted cleanup*')
        ->toContain('`@skills/interactive-testing/SKILL.md` *Browser tabs*');

    // The tab tools the skill names are the tools raphael holds in Claude Code.
    expect($raphael)->toMatch(
        '/^tools: .*mcp__claude-in-chrome__tabs_context_mcp.*mcp__claude-in-chrome__tabs_create_mcp.*mcp__claude-in-chrome__tabs_close_mcp/m',
    );
    expect($tabs)->toContain('`tabs_create_mcp`')->toContain('`tabs_context_mcp`');
});
