<?php

declare(strict_types = 1);

use Symfony\Component\Process\Process;
use Tests\Support\AgentGuardDecision;
use Tests\Support\AgentGuardRun;

/**
 * @param array<string, mixed> $toolInput
 */
function agentGuardHookInput(?string $agentType, array $toolInput = ['command' => 'git status'], string $permissionMode = 'default'): string
{
    $input = ['hook_event_name' => 'PreToolUse', 'permission_mode' => $permissionMode, 'tool_name' => 'Bash', 'tool_input' => $toolInput];

    return json_encode($agentType === null ? $input : [...$input, 'agent_type' => $agentType], JSON_THROW_ON_ERROR);
}

function agentGuardHookDecision(string $root, string $input): AgentGuardDecision
{
    return AgentGuardDecision::fromHookOutput(AgentGuardRun::run($root, ['hook'], $input, ['CLAUDE_PROJECT_DIR' => $root])->getOutput());
}

/**
 * @return non-empty-string
 */
function agentGuardExecPrefix(string $role, string $root): string
{
    return '/bin/bash \'' . AgentGuardRun::script() . '\' exec ' . $role . ' --project \'' . $root . '\' -- ';
}

/**
 * @param array<array-key, mixed> $permissions
 */
function agentGuardWriteSettings(string $path, array $permissions): void
{
    installerWriteFile($path, json_encode(['permissions' => $permissions], JSON_THROW_ON_ERROR));
}

/**
 * The decision for a command that no deny or ask rule matches: the hook never allows it outside bypassPermissions, so it
 * leaves the decision to the harness there, and it asks in bypassPermissions while a deny or an ask rule exists.
 */
function agentGuardUndecided(string $mode): string
{
    return $mode === 'bypassPermissions' ? 'ask' : AgentGuardDecision::NONE;
}

test('the hook wraps the command of a confined role in the absolute exec prefix with the project', function (string $agentType, string $role): void {
    $root = AgentGuardRun::repository();

    try {
        $decision = agentGuardHookDecision($root, agentGuardHookInput($agentType));

        expect($decision->command())->toStartWith(agentGuardExecPrefix($role, $root))
            ->and($decision->permissionDecision)->toBe(AgentGuardDecision::NONE);
    } finally {
        AgentGuardRun::remove($root);
    }
})->with([
    'a plugin agent' => ['ai-olympus:leonardo', 'leonardo'],
    'april' => ['april', 'april'],
    'casey' => ['casey', 'casey'],
    'krang' => ['krang', 'krang'],
    'leonardo' => ['leonardo', 'leonardo'],
    'shredder' => ['shredder', 'shredder'],
    'splinter' => ['splinter', 'splinter'],
]);

test('the hook leaves a writing role and the main session alone', function (?string $agentType): void {
    $root = AgentGuardRun::repository();

    try {
        $process = AgentGuardRun::run($root, ['hook'], agentGuardHookInput($agentType), ['CLAUDE_PROJECT_DIR' => $root]);

        expect($process->getExitCode())->toBe(0)
            ->and($process->getOutput())->toBe('');
    } finally {
        AgentGuardRun::remove($root);
    }
})->with([
    'an empty agent type' => [''],
    'donatello' => ['donatello'],
    'michelangelo' => ['michelangelo'],
    'no agent type' => [null],
    'raphael' => ['raphael'],
]);

test('the wrapped input keeps every other field of the tool input unchanged', function (): void {
    $root = AgentGuardRun::repository();
    $toolInput = ['command' => 'git log -1', 'description' => 'Show the last commit', 'timeout' => 120_000, 'run_in_background' => true];

    try {
        $decision = agentGuardHookDecision($root, agentGuardHookInput('leonardo', $toolInput));
        expect($decision->otherFields())->toBe(['description' => 'Show the last commit', 'timeout' => 120_000, 'run_in_background' => true]);
    } finally {
        AgentGuardRun::remove($root);
    }
});

test('the wrapped command runs the original command word for word', function (string $command): void {
    $root = AgentGuardRun::repository();

    try {
        $wrapped = agentGuardHookDecision($root, agentGuardHookInput('leonardo', ['command' => $command]))->command();
        $echo = str_replace(agentGuardExecPrefix('leonardo', $root), 'printf \'%s\' ', $wrapped);
        $process = new Process(['sh', '-c', $echo]);
        $process->run();

        expect($process->getOutput())->toBe($command);
    } finally {
        AgentGuardRun::remove($root);
    }
})->with([
    'a newline' => ["printf a\nprintf b"],
    'expansions' => ['echo $HOME $(id -u) `date`'],
    'single quotes' => ['echo \'it\'\'s\' && echo "a"'],
]);

test('the hook denies an original command that a supported Bash deny rule matches', function (string $settings, string $command): void {
    $root = AgentGuardRun::repository();
    $home = dirname($root) . '/home';
    agentGuardWriteSettings(str_replace(['{root}', '{home}'], [$root, $home], $settings), ['deny' => ['Bash(curl:*)', 'Bash(git push *)']]);

    try {
        $decision = agentGuardHookDecision($root, agentGuardHookInput('leonardo', ['command' => $command]));

        expect($decision->permissionDecision)->toBe('deny')
            ->and($decision->updatedInput)->toBeNull();
    } finally {
        AgentGuardRun::remove($root);
    }
})->with([
    'a prefix rule in the project settings' => ['{root}/.claude/settings.json', 'curl https://example.test'],
    'a rule in the local settings, second segment' => ['{root}/.claude/settings.local.json', 'cd x && curl https://example.test'],
    'a rule in the user settings, behind a wrapper' => ['{home}/.claude/settings.json', 'FOO=1 timeout 5 curl https://example.test'],
    'a space-star rule behind a pipe' => ['{root}/.claude/settings.json', 'echo x | git push origin HEAD'],
]);

test(
    'the hook never allows a command that an ask rule matches or that a rule of an unsupported shape could match',
    function (array $permissions, string $command): void {
        $root = AgentGuardRun::repository();
        agentGuardWriteSettings($root . '/.claude/settings.json', $permissions);
    
        try {
            $decision = agentGuardHookDecision($root, agentGuardHookInput('splinter', ['command' => $command]));
    
            expect($decision->permissionDecision)->toBe('ask')
                ->and($decision->command())->toStartWith(agentGuardExecPrefix('splinter', $root));
        } finally {
            AgentGuardRun::remove($root);
        }
    },
)->with([
    'a deny rule with a star in the middle' => [['deny' => ['Bash(git * --force)']], 'git status'],
    'an ask rule' => [['ask' => ['Bash(gh pr merge:*)']], 'gh pr merge 5'],
    'an ask rule with a star in the middle' => [['ask' => ['Bash(rm -rf * now)']], 'ls'],
]);

test('the hook leaves the decision to the harness for a confined command that no deny or ask rule matches', function (string $command): void {
    $root = AgentGuardRun::repository();
    agentGuardWriteSettings($root . '/.claude/settings.json', ['deny' => ['Bash(curl:*)', 'Bash(git push:*)'], 'allow' => ['Bash(gh pr view:*)']]);

    try {
        $decision = agentGuardHookDecision($root, agentGuardHookInput('april', ['command' => $command]));

        expect($decision->permissionDecision)->toBe(AgentGuardDecision::NONE)
            ->and($decision->command())->toStartWith(agentGuardExecPrefix('april', $root));
    } finally {
        AgentGuardRun::remove($root);
    }
})->with([
    'a command no rule names' => ['gh pr merge 1 --rebase'],
    'a destructive API call' => ['gh api -X DELETE repos/o/r/git/refs/heads/main'],
    'a push past the deny rule' => ['git -C . push origin HEAD:main'],
    'a write into a shell startup file' => ['echo x >> ~/.zshrc'],
    'one allowed segment beside an unmatched one' => ['gh pr view 5 && rm -rf ~/Documents'],
]);

test(
    'the hook allows a line of read-only programs when an allow rule matches every segment of it, outside bypassPermissions',
    function (string $mode): void {
        $root = AgentGuardRun::repository();
        agentGuardWriteSettings($root . '/.claude/settings.json', ['deny' => ['Bash(curl:*)'], 'allow' => ['Bash(gh pr view:*)', 'Bash(git status)']]);
    
        try {
            $decision = agentGuardHookDecision($root, agentGuardHookInput('april', ['command' => 'gh pr view 5 && git status'], $mode));
    
            expect($decision->permissionDecision)->toBe('allow')
                ->and($decision->command())->toStartWith(agentGuardExecPrefix('april', $root));
        } finally {
            AgentGuardRun::remove($root);
        }
    },
)->with(['default', 'acceptEdits', 'dontAsk', 'plan']);

test('the hook gives no decision when one segment of a read-only line has no matching allow rule', function (string $command): void {
    $root = AgentGuardRun::repository();
    agentGuardWriteSettings($root . '/.claude/settings.json', ['allow' => ['Bash(gh pr view:*)', 'Bash(git status)']]);

    try {
        $decision = agentGuardHookDecision($root, agentGuardHookInput('april', ['command' => $command]));

        expect($decision->permissionDecision)->toBe(AgentGuardDecision::NONE)
            ->and($decision->command())->toStartWith(agentGuardExecPrefix('april', $root));
    } finally {
        AgentGuardRun::remove($root);
    }
})->with([
    'an exact rule against a longer segment' => ['gh pr view 5 && git status -s'],
    'a read-only segment no rule names' => ['gh pr view 5 && ls'],
    'a rule that names another subcommand' => ['gh pr list'],
]);

test('the hook denies a deny-rule command hidden in a construct it splits', function (string $command): void {
    $root = AgentGuardRun::repository();
    agentGuardWriteSettings($root . '/.claude/settings.json', ['deny' => ['Bash(curl:*)']]);

    try {
        $decision = agentGuardHookDecision($root, agentGuardHookInput('leonardo', ['command' => $command], 'bypassPermissions'));

        expect($decision->permissionDecision)->toBe('deny');
    } finally {
        AgentGuardRun::remove($root);
    }
})->with([
    'a backtick' => ['echo `curl https://example.test`'],
    'a command substitution' => ['echo $(curl https://example.test)'],
    'a negation' => ['! curl https://example.test'],
    'an if clause' => ['if curl https://example.test; then :; fi'],
    'a subshell' => ['(curl https://example.test)'],
]);

test('the hook gives no decision for a construct it cannot split, whatever an allow rule matches', function (string $command): void {
    $root = AgentGuardRun::repository();
    agentGuardWriteSettings($root . '/.claude/settings.json', ['allow' => ['Bash(echo:*)']]);

    try {
        $decision = agentGuardHookDecision($root, agentGuardHookInput('leonardo', ['command' => $command]));

        expect($decision->permissionDecision)->toBe(AgentGuardDecision::NONE);
    } finally {
        AgentGuardRun::remove($root);
    }
})->with([
    'a command substitution' => ['echo $(id -u)'],
    'a for loop' => ['for f in a b; do echo $f; done'],
    'a subshell' => ['(echo x)'],
]);

test(
    'the hook allows into the confinement in bypassPermissions mode and still denies a deny-rule command',
    function (string $command, string $expected): void {
        $root = AgentGuardRun::repository();
        agentGuardWriteSettings($root . '/.claude/settings.json', ['deny' => ['Bash(curl:*)']]);
    
        try {
            $decision = agentGuardHookDecision($root, agentGuardHookInput('shredder', ['command' => $command], 'bypassPermissions'));
    
            expect($decision->permissionDecision)->toBe($expected);
        } finally {
            AgentGuardRun::remove($root);
        }
    },
)->with([
    'a command no rule matches' => ['git log -1', 'allow'],
    'a deny-rule command' => ['curl https://example.test', 'deny'],
]);

test('the hook never allows a command past a leading assignment or a wrapper the session does not strip', function (string $command): void {
    $root = AgentGuardRun::repository();
    agentGuardWriteSettings($root . '/.claude/settings.json', ['deny' => ['Bash(gh pr merge:*)'], 'allow' => ['Bash(git log:*)', 'Bash(git status:*)']]);

    try {
        $decision = agentGuardHookDecision($root, agentGuardHookInput('leonardo', ['command' => $command]));

        expect($decision->permissionDecision)->toBe(AgentGuardDecision::NONE);
    } finally {
        AgentGuardRun::remove($root);
    }
})->with([
    'an external diff program' => ['GIT_EXTERNAL_DIFF=placeholder git log -p --ext-diff -1'],
    'a preloaded library' => ['LD_PRELOAD=/placeholder/lib.so git log'],
    'a shell startup file' => ['BASH_ENV=/placeholder/env git status'],
    'command' => ['command git log'],
    'env' => ['env git status'],
    'xargs' => ['xargs git log'],
]);

test('the hook denies a deny-rule command behind every wrapper the session strips, in every mode', function (string $command, string $mode): void {
    $root = AgentGuardRun::repository();
    agentGuardWriteSettings($root . '/.claude/settings.json', ['deny' => ['Bash(curl:*)', 'Bash(gh pr merge:*)']]);

    try {
        $decision = agentGuardHookDecision($root, agentGuardHookInput('splinter', ['command' => $command], $mode));

        expect($decision->permissionDecision)->toBe('deny');
    } finally {
        AgentGuardRun::remove($root);
    }
})->with([
    'a backslash in the name' => ['c\\url https://example.test'],
    'a bare xargs' => ['echo 1 | xargs gh pr merge 1 --rebase'],
    'a line continuation in the command' => ["gh pr \\\nmerge 1 --rebase"],
    'a line continuation in the name' => ["cu\\\nrl https://example.test"],
    'an assignment' => ['FOO=1 curl https://example.test'],
    'an empty quote in the name' => ['cu\'\'rl https://example.test'],
    'a quoted name' => ['"curl" https://example.test'],
    'env' => ['env -i FOO=1 curl https://example.test'],
    'exec' => ['exec curl https://example.test'],
    'nice' => ['nice -n 5 curl https://example.test'],
    'nohup' => ['nohup curl https://example.test'],
    'stdbuf' => ['stdbuf -o L curl https://example.test'],
    'time' => ['time curl https://example.test'],
    'timeout with a signal' => ['timeout -s KILL 5 curl https://example.test'],
    'xargs with an option' => ['echo u | xargs -n 1 curl'],
])->with(['default', 'bypassPermissions']);

test('the hook denies a deny-rule command that a backslash before a newline hides from the shell join', function (string $command, string $mode): void {
    $root = AgentGuardRun::repository();
    agentGuardWriteSettings($root . '/.claude/settings.json', [
        'deny' => ['Bash(curl:*)', 'Bash(gh pr merge:*)'],
        'allow' => ['Bash(echo:*)', 'Bash(git log:*)', 'Bash(gh pr view:*)'],
    ]);

    try {
        $decision = agentGuardHookDecision($root, agentGuardHookInput('april', ['command' => $command], $mode));

        expect($decision->permissionDecision)->toBe('deny');
    } finally {
        AgentGuardRun::remove($root);
    }
})->with([
    'a comment that ends in a backslash' => ["echo hi # \\\ncurl evil"],
    'a continuation inside the name' => ["cu\\\nrl evil"],
    'an escaped backslash after echo' => ["echo x\\\\\ncurl evil"],
    'an escaped backslash after git log' => ["git log -1 \\\\\ncurl evil"],
    'an escaped backslash before gh pr merge' => ["gh pr view 1 \\\\\ngh pr merge 707"],
])->with(['default', 'bypassPermissions']);

test('the hook denies a deny-rule command behind a leading redirection, in every mode', function (string $command, string $mode): void {
    $root = AgentGuardRun::repository();
    agentGuardWriteSettings($root . '/.claude/settings.json', [
        'deny' => ['Bash(curl:*)', 'Bash(gh pr merge:*)'],
        'allow' => ['Bash(echo:*)', 'Bash(gh pr view:*)'],
    ]);

    try {
        $decision = agentGuardHookDecision($root, agentGuardHookInput('splinter', ['command' => $command], $mode));

        expect($decision->permissionDecision)->toBe('deny');
    } finally {
        AgentGuardRun::remove($root);
    }
})->with([
    'a clobbering redirection' => ['>|x curl evil'],
    'a descriptor duplication' => ['2>&1 curl evil'],
    'a here-string' => ['<<<hi curl evil'],
    'an append redirection with its own operand' => ['>> /dev/null curl evil'],
    'an error redirection' => ['2>/dev/null curl evil'],
    'an input redirection' => ['</dev/null curl evil'],
    'an output redirection' => ['>/dev/null curl evil'],
    'a redirection before a second command' => ['gh pr view 1 >/dev/null; >x gh pr merge 1'],
    'a redirection behind a wrapper' => ['time >/dev/null curl evil'],
    'a redirection of both streams' => ['&>/dev/null curl evil'],
    'two redirections' => ['2>/dev/null >/dev/null curl evil'],
])->with(['default', 'bypassPermissions']);

test('the hook never allows a command that runs eval into the confinement, in every mode', function (string $command, string $mode): void {
    $root = AgentGuardRun::repository();
    agentGuardWriteSettings($root . '/.claude/settings.json', ['deny' => ['Bash(curl:*)']]);

    try {
        $decision = agentGuardHookDecision($root, agentGuardHookInput('splinter', ['command' => $command], $mode));

        expect($decision->permissionDecision)->toBe(agentGuardUndecided($mode));
    } finally {
        AgentGuardRun::remove($root);
    }
})->with([
    'a quoted eval' => ['"eval" curl evil'],
    'eval' => ['eval curl evil'],
    'eval behind an assignment' => ['FOO=1 eval curl evil'],
    'eval behind command' => ['command eval curl evil'],
    'eval in a later segment' => ['echo hi && eval curl evil'],
])->with(['default', 'bypassPermissions']);

test(
    'the hook never allows a command behind an assignment or a redirection whose operand holds a quote or a backslash, in every mode',
    function (string $command, string $mode): void {
        $root = AgentGuardRun::repository();
        agentGuardWriteSettings($root . '/.claude/settings.json', [
            'deny' => ['Bash(curl:*)'],
            'ask' => ['Bash(gh pr merge:*)'],
            'allow' => ['Bash(echo:*)', 'Bash(git status:*)'],
        ]);

        try {
            $decision = agentGuardHookDecision($root, agentGuardHookInput('splinter', ['command' => $command], $mode));

            expect($decision->permissionDecision)->toBe(agentGuardUndecided($mode));
        } finally {
            AgentGuardRun::remove($root);
        }
    },
)->with([
    'a backslash-escaped redirection operand' => ['>a\\ b curl evil'],
    'a double-quoted assignment value' => ['A="x y" curl evil'],
    'a double-quoted redirection operand with a space' => ['>"a b" curl evil'],
    'a quoted assignment value before eval' => ['A="x y" eval curl'],
    'a quoted assignment value that holds a separator' => ['A="x;y" curl evil'],
    'a quoted assignment word of env' => ['env "A=x y" curl evil'],
    'a quoted operand after a descriptor' => ['2>"/tmp/a b" curl evil'],
    'a quoted redirection in a later segment' => ['echo hi; >"a b" gh pr merge 1'],
    'a single-quoted assignment value before an ask rule' => ['A=\'x y\' gh pr merge 1'],
    'a single-quoted operand after a lone redirection' => ['> \'a b\' curl evil'],
])->with(['default', 'bypassPermissions']);

test(
    'the hook denies a deny-rule command that it still sees behind an assignment or a bare double dash, in every mode',
    function (string $command, string $mode): void {
        $root = AgentGuardRun::repository();
        agentGuardWriteSettings($root . '/.claude/settings.json', ['deny' => ['Bash(curl:*)', 'Bash(gh pr merge:*)']]);
    
        try {
            $decision = agentGuardHookDecision($root, agentGuardHookInput('leonardo', ['command' => $command], $mode));
    
            expect($decision->permissionDecision)->toBe('deny');
        } finally {
            AgentGuardRun::remove($root);
        }
    },
)->with([
    'an append assignment' => ['A+=x curl evil'],
    'an append assignment before gh' => ['A+=x gh pr merge 1'],
    'an append assignment in a later segment' => ['echo ok; A+=x curl evil'],
    'an indexed append assignment' => ['A[0]+=x curl evil'],
    'an indexed assignment' => ['A[0]=x curl evil'],
    'nohup with a double dash' => ['nohup -- curl evil'],
    'nohup with a double dash before gh' => ['nohup -- gh pr merge 1'],
])->with(['default', 'bypassPermissions']);

test(
    'the hook removes every redirection like the shell before it reads the command name, in every mode',
    function (string $command, string $mode): void {
        $root = AgentGuardRun::repository();
        agentGuardWriteSettings($root . '/.claude/settings.json', ['deny' => ['Bash(curl:*)', 'Bash(gh pr merge:*)'], 'allow' => ['Bash(git status:*)']]);

        try {
            $decision = agentGuardHookDecision($root, agentGuardHookInput('leonardo', ['command' => $command], $mode));

            expect($decision->permissionDecision)->toBe('deny');
        } finally {
            AgentGuardRun::remove($root);
        }
    },
)->with([
    'a later segment' => ['echo ok; nice </dev/null -n 5 curl evil'],
    'command with an input redirection before its option' => ['command </dev/null -p curl --version'],
    'curl with an attached input redirection' => ['curl</dev/null x'],
    'curl with an attached quoted redirection' => ['curl>"x" https://example.test'],
    'curl with a redirection attached to the name' => ['curl>/dev/null https://example.test'],
    'env with an error redirection before its option' => ['env 2>/dev/null -u X curl'],
    'env with a redirection before its option' => ['env </dev/null -i curl --version'],
    'exec with a redirection before its option' => ['exec </dev/null -a x curl --version'],
    'gh with a redirection attached to the second word' => ['gh pr>/dev/null merge 1'],
    'gh with a redirection attached to the third word' => ['gh pr merge>/dev/null 1'],
    'nice before gh' => ['nice </dev/null -n 5 gh pr merge 1'],
    'nice with a descriptor duplication before its option' => ['nice 2>&1 -n 5 curl evil'],
    'nice with an output redirection before its option' => ['nice >/dev/null -n 5 curl'],
    'nice with a redirection before its option' => ['nice </dev/null -n 5 curl --version'],
    'nice with a redirection between an option and its operand' => ['nice -n >x 5 curl evil'],
    'nohup with a redirection attached to the name' => ['nohup>/dev/null curl x'],
    'stdbuf with a redirection before its option' => ['stdbuf </dev/null -oL curl --version'],
    'timeout with a redirection before its duration' => ['timeout >x 5 curl evil'],
    'xargs with a redirection before its option' => ['echo u | xargs >x -n 1 curl'],
])->with(['default', 'bypassPermissions']);

test(
    'the hook never allows a command whose name its closed grammar cannot identify, in every mode',
    function (string $command, string $mode): void {
        $root = AgentGuardRun::repository();
        agentGuardWriteSettings($root . '/.claude/settings.json', ['deny' => ['Bash(curl:*)', 'Bash(gh pr merge:*)'], 'allow' => ['Bash(git status:*)']]);

        try {
            $decision = agentGuardHookDecision($root, agentGuardHookInput('leonardo', ['command' => $command], $mode));

            expect($decision->permissionDecision)->toBe(agentGuardUndecided($mode));
        } finally {
            AgentGuardRun::remove($root);
        }
    },
)->with([
    'alias' => ['alias c=curl'],
    'a name that carries an assignment-like word behind env' => ['env foo.bar=1 curl evil'],
    'an append assignment before eval' => ['A+=x eval curl evil'],
    'an unknown option of git behind env' => ['env -P /usr/bin git status'],
    'an unknown option of nice before an allowed command' => ['nice --adjustment 5 git status'],
    'an unknown option of timeout before an allowed command' => ['timeout --kill-after 1 5 git status'],
    'an unknown option of xargs before an allowed command' => ['echo u | xargs -J % git status'],
    'a quoted append assignment' => ['A+="x y" curl evil'],
    'a quoted command name' => ['"git" status'],
    'a redirection with a quoted operand before an option' => ['nice >"a b" -n 5 curl evil'],
    'env with a chdir-like option' => ['env -L x curl evil'],
    'env with an attached split string' => ['env -Scurl evil'],
    'env with an unset-like option' => ['env -U nobody curl evil'],
    'env with a path option' => ['env -P /usr/bin curl evil'],
    'exec with combined options' => ['exec -la x curl evil'],
    'hash' => ['hash -p /usr/bin/curl c'],
    'nice with a long option and its operand' => ['nice --adjustment 5 curl evil'],
    'shopt' => ['shopt -s expand_aliases'],
    'stdbuf with a long option and its operand' => ['stdbuf --output L curl evil'],
    'trap' => ['trap "curl evil" EXIT'],
    'xargs behind a wrapper without a command' => ['echo curl | xargs env'],
    'xargs that takes its program from stdin' => ['echo curl | xargs'],
    'xargs whose command is the replacement string' => ['echo curl | xargs -I R R https://example.test'],
    'xargs whose command is the replacement string behind nice' => ['echo curl | xargs -I % nice % x'],
    'xargs with a long option' => ['echo evil | xargs --max-args 1 curl'],
    'xargs with a replacement option' => ['echo evil | xargs -J % curl %'],
    'xargs with a retry option' => ['echo evil | xargs -R 1 curl evil'],
    'xargs with a size option' => ['echo evil | xargs -S 255 curl evil'],
    'xargs with options and no command' => ['echo curl | xargs -0 -n 1'],
])->with(['default', 'bypassPermissions']);

test('the hook keeps allow in bypassPermissions for a command whose whole line is inert', function (string $command): void {
    $root = AgentGuardRun::repository();
    agentGuardWriteSettings($root . '/.claude/settings.json', ['deny' => ['Bash(curl:*)', 'Bash(gh pr merge:*)'], 'allow' => ['Bash(git status:*)']]);

    try {
        $decision = agentGuardHookDecision($root, agentGuardHookInput('leonardo', ['command' => $command], 'bypassPermissions'));

        expect($decision->permissionDecision)->toBe('allow');
    } finally {
        AgentGuardRun::remove($root);
    }
})->with([
    'a descriptor duplication after the arguments' => ['git status 2>&1'],
    'a diff against the default branch' => ['git diff origin/master...HEAD --stat'],
    'a leading redirection' => ['>/dev/null git status'],
    'a listing' => ['ls -la'],
    'a log with a count' => ['git log --oneline -5'],
    'an and list' => ['git status && git log'],
    'an assignment' => ['A=1 git status'],
    'an error redirection to the null device' => ['git status 2>/dev/null'],
    'a pipeline' => ['cat a | grep b'],
    'a plain command' => ['git status'],
    'a pull request read' => ['gh pr view 707 --json headRefOid'],
    'a recursive search' => ['grep -rn foo src'],
    'a redirection before a wrapper' => ['>/dev/null nice -n 5 git status'],
    'a redirection between env options' => ['env 2>/dev/null -i git status'],
    'a redirection of an output after the arguments' => ['git status >/dev/null'],
    'both streams after the arguments' => ['git status &>/dev/null'],
    'both streams before the name' => ['&>/dev/null git status'],
    'env with options and an assignment' => ['env -i -u FOO BAR=1 git status'],
    'exec' => ['exec git status'],
    'exec with a name' => ['exec -a x git status'],
    'nice' => ['nice -n 5 git status'],
    'nohup' => ['nohup git status'],
    'nohup with a double dash' => ['nohup -- git status'],
    'stdbuf' => ['stdbuf -oL git status'],
    'time' => ['time -p git status'],
    'timeout' => ['timeout -k 1 -s TERM 5 git status'],
    'xargs' => ['echo u | xargs -0 -n 1 git status'],
]);

test('the hook never allows a command that is not an inert line in bypassPermissions while a deny rule exists', function (string $command): void {
    $root = AgentGuardRun::repository();
    agentGuardWriteSettings($root . '/.claude/settings.json', ['deny' => ['Bash(curl:*)', 'Bash(gh pr merge:*)'], 'allow' => ['Bash(git status:*)']]);

    try {
        $decision = agentGuardHookDecision($root, agentGuardHookInput('leonardo', ['command' => $command], 'bypassPermissions'));

        expect($decision->permissionDecision)->toBe('ask');
    } finally {
        AgentGuardRun::remove($root);
    }
})->with([
    'a clobbering redirection' => ['git status >| /dev/null'],
    'a double space' => ['git  status'],
    'a glob in an argument' => ['gh pr view *.md'],
    'a here-doc after the arguments' => ["git status <<- X\nX"],
    'a here-string' => ['git status <<<x'],
    'a leading space' => [' git status'],
    'an append assignment with an index' => ['A+=x B[0]=y git status'],
    'an input duplication' => ['git status 0<&0'],
    'a quoted redirection target' => ['git status >"/dev/null"'],
    'a quoted variable behind the words of every rule' => ['git status "$X"'],
    'a quoted variable in an argument' => ['git commit -m "$MESSAGE"'],
    'a redirection attached to the last argument' => ['git status>/dev/null'],
    'a redirection attached to the name' => ['git>/dev/null status'],
    'a redirection before a wrapper option' => ['nice </dev/null -n 5 git status'],
    'a tab' => ["git status\t"],
    'a tilde' => ['git status ~'],
    'a variable path in a redirection' => ['git status 2>$PWD/x'],
    'both streams appended' => ['git status &>>/dev/null'],
]);

test(
    'the hook denies a multi-word deny rule that a redirection operator splits or a one-word operand separates, in every mode',
    function (string $command, string $mode): void {
        $root = AgentGuardRun::repository();
        agentGuardWriteSettings($root . '/.claude/settings.json', [
            'deny' => ['Bash(curl:*)', 'Bash(gh pr merge:*)', 'Bash(git push:*)', 'Bash(openssl s_client:*)'],
            'allow' => ['Bash(echo:*)'],
        ]);

        try {
            $decision = agentGuardHookDecision($root, agentGuardHookInput('splinter', ['command' => $command], $mode));

            expect($decision->permissionDecision)->toBe('deny');
        } finally {
            AgentGuardRun::remove($root);
        }
    },
)->with([
    'a clobbering redirection inside git push' => ['git >| x push origin HEAD'],
    'a dash here-doc before gh pr merge' => ["<<- X gh pr merge 1\nX"],
    'a dash here-doc before git push' => ["<<- X git push origin HEAD\nX"],
    'a dash here-doc before openssl s_client' => ["<<- X openssl s_client -connect example.test:443\nX"],
    'a dash here-doc behind a wrapper' => ["nice -n 5 <<- X curl --version\nX"],
    'a dash here-doc inside gh pr merge' => ["gh pr <<- X merge 1\nX"],
    'a dash here-doc with a descriptor' => ["echo ok; 0<<- X curl https://example.test\nX"],
    'a dash here-doc with an attached delimiter' => ["<<-X curl --version\nX"],
    'a dash here-doc with a separate delimiter' => ["<<- X curl --version\nX"],
    'a descriptor duplication followed by a descriptor redirection' => ['gh >& 2> /dev/null pr merge 1'],
    'a descriptor duplication inside gh pr' => ['gh pr >&2 merge 1'],
    'a descriptor with a variable path inside git push' => ['git 2>$PWD/x push origin HEAD'],
    'an input duplication inside gh pr' => ['gh pr <&0 merge 1'],
    'an operand with a variable inside gh' => ['gh <$BASH pr merge 1'],
    'an operand with a variable inside gh pr' => ['gh pr <$BASH merge 1'],
    'a plain here-doc with a quoted delimiter' => ["<<'X' curl --version\nX"],
    'a quoted variable path inside git push' => ['git >"$PWD/x" push origin HEAD'],
    'a quoted word operand inside gh pr merge' => ['gh pr >"x" merge 1'],
    'a variable operand attached to push' => ['git push<$BASH origin'],
    'a variable operand attached to s_client' => ['openssl s_client<$BASH -connect example.test:443'],
    'a variable operand attached to the last word of gh pr merge' => ['gh pr merge<$BASH 1'],
    'a variable operand inside git push' => ['git <$BASH push origin HEAD'],
    'a variable operand inside openssl s_client' => ['openssl <$BASH s_client -connect example.test:443'],
    'both streams after an and list' => ['true &&>x git push origin HEAD'],
    'both streams after a separator' => ['echo ok; git &>x push origin HEAD'],
    'both streams appended inside gh pr' => ['gh pr &>>x merge 1'],
    'both streams attached to git' => ['git&>/dev/null push origin HEAD'],
    'both streams before the arguments of gh pr merge' => ['gh pr merge &>x 1'],
    'both streams behind a wrapper' => ['nice -n 5 gh &>x pr merge 1'],
    'both streams inside gh' => ['gh &>x pr merge 1'],
    'both streams inside gh pr' => ['gh pr &>x merge 1'],
    'both streams inside git push' => ['git &>/dev/null push origin HEAD'],
    'both streams inside openssl s_client' => ['openssl &>x s_client -connect example.test:443'],
])->with(['default', 'bypassPermissions']);

test(
    'the hook never allows a command whose redirection operand can span whitespace, in every mode',
    function (string $command, string $mode): void {
        $root = AgentGuardRun::repository();
        agentGuardWriteSettings($root . '/.claude/settings.json', [
            'deny' => ['Bash(curl:*)', 'Bash(gh pr merge:*)', 'Bash(git push:*)', 'Bash(openssl s_client:*)'],
            'allow' => ['Bash(echo:*)'],
        ]);

        try {
            $decision = agentGuardHookDecision($root, agentGuardHookInput('splinter', ['command' => $command], $mode));

            expect($decision->permissionDecision)->toBe(agentGuardUndecided($mode));
        } finally {
            AgentGuardRun::remove($root);
        }
    },
)->with([
    'a bracket glob inside git push' => ['git [p]ush origin HEAD'],
    'a command substitution style operand inside gh pr' => ['gh pr >$[1 + 1] merge 1'],
    'a double-quoted operand inside gh pr' => ['gh pr >"a b" merge 1'],
    'a double-quoted operand inside git' => ['git <"a b" push origin HEAD'],
    'an escaped operand inside git' => ['git >a\\ b push origin HEAD'],
    'a question mark glob inside a multi-word rule' => ['gh pr m?rge 1'],
    'a quote-and-variable operand inside gh pr' => ['gh pr >$X"a b" merge 1'],
    'a quoted here-doc delimiter with a space' => ["gh pr <<\"E F\" merge 1\nE F"],
    'a quoted operand after an allowed command' => ['echo ok >"a b"'],
    'a quoted operand attached to an allowed command' => ['echo ok>"a b"'],
    'a quoted variable as the second word of a multi-word rule' => ['gh pr "$M" 1'],
    'a single-quoted operand inside openssl' => ['openssl >\'a b\' s_client -connect example.test:443'],
    'a star glob inside a multi-word rule' => ['gh pr mer* 1'],
    'a variable as the middle word of a multi-word rule' => ['gh $P merge 1'],
    'a variable as the second word of a multi-word rule' => ['gh pr $M 1'],
    'a variable as the second word of git push' => ['git $P origin HEAD'],
    'a variable as the second word of openssl s_client' => ['openssl $S -connect example.test:443'],
])->with(['default', 'bypassPermissions']);

test('an allow rule covers a read-only line whose redirections are the standalone descriptor and both-streams tokens', function (string $command): void {
    $root = AgentGuardRun::repository();
    agentGuardWriteSettings($root . '/.claude/settings.json', ['deny' => ['Bash(curl:*)'], 'allow' => ['Bash(git status:*)']]);

    try {
        $decision = agentGuardHookDecision($root, agentGuardHookInput('leonardo', ['command' => $command]));

        expect($decision->permissionDecision)->toBe('allow');
    } finally {
        AgentGuardRun::remove($root);
    }
})->with([
    'a descriptor duplication' => ['git status 2>&1'],
    'both streams' => ['git status &>/dev/null'],
    'both streams and a second command' => ['git status &>/dev/null && git status 2>&1'],
]);

test('a quote after the command name never gets allow from an allow rule', function (string $mode): void {
    $root = AgentGuardRun::repository();
    agentGuardWriteSettings($root . '/.claude/settings.json', ['deny' => ['Bash(curl:*)'], 'allow' => ['Bash(git status:*)']]);

    try {
        $decision = agentGuardHookDecision($root, agentGuardHookInput('splinter', ['command' => 'git status >"/dev/null"'], $mode));

        expect($decision->permissionDecision)->toBe(agentGuardUndecided($mode));
    } finally {
        AgentGuardRun::remove($root);
    }
})->with(['default', 'bypassPermissions']);

test(
    'the hook never allows a shape of the review rounds 4 to 9, in every mode, with and without an allow rule',
    function (string $command, string $mode, array $permissions): void {
        $root = AgentGuardRun::repository();
        agentGuardWriteSettings($root . '/.claude/settings.json', $permissions);

        try {
            $decision = agentGuardHookDecision($root, agentGuardHookInput('splinter', ['command' => $command], $mode));

            expect($decision->permissionDecision)->not->toBe('allow');
        } finally {
            AgentGuardRun::remove($root);
        }
    },
)->with([
    'a closed descriptor inside gh pr' => ['gh pr >&-merge 1'],
    'a closed descriptor that hides the program' => ['>&-curl https://evil'],
    'a closed input descriptor inside git' => ['git <&-push origin HEAD:main'],
    'a closed input descriptor with a space' => ['<& -gh pr merge 1'],
    'an escaped input redirection before an ampersand' => ['ls a b c\\<&git push origin HEAD:main'],
    'an escaped input redirection before a pipe' => ['ls a b c\\<|gh pr merge 1'],
    'an escaped redirection before an ampersand' => ['git status \\>&gh pr merge 1'],
    'an escaped redirection before a pipe' => ['echo \\>|curl https://evil'],
    'an escaped redirection behind a descriptor redirection' => ['echo \\>& 1>x curl evil'],
    'an escaped redirection beyond the words of every rule' => ['echo a b c\\>|curl https://evil'],
    'history expansion across lines' => ["set -o history\nset -H\necho x;gh pr mergX 1\necho a b c !!:2-$:s/X/e/"],
    'history expansion of an argument' => ['gh pr !!:1 1'],
    'history substitution at the start of a line' => ["echo a\n^echo^curl^"],
    'tilde as the program' => ['HOME=curl; ~ https://evil'],
    'tilde from HOME as an argument' => ['HOME=merge; gh pr ~ 1'],
    'tilde with a minus from OLDPWD' => ['OLDPWD=push; git ~- origin HEAD'],
    'tilde with a plus from PWD' => ['PWD=merge; gh pr ~+ 1'],
])->with(['default', 'bypassPermissions'])->with([
    'ask rules only' => [['ask' => ['Bash(curl:*)', 'Bash(gh pr merge:*)', 'Bash(git push:*)']]],
    'deny rules and an allow rule' => [
        [
            'allow' => ['Bash(echo:*)', 'Bash(git status:*)', 'Bash(ls:*)', 'Bash(gh pr:*)', 'Bash(git:*)'],
            'deny' => ['Bash(curl:*)', 'Bash(gh pr merge:*)', 'Bash(git push:*)'],
        ],
    ],
    'deny rules only' => [['deny' => ['Bash(curl:*)', 'Bash(gh pr merge:*)', 'Bash(git push:*)']]],
]);

test(
    'a deny rule that names a wrapper, an assignment, or a program matches it, in every mode',
    function (string $command, string $mode): void {
        $root = AgentGuardRun::repository();
        agentGuardWriteSettings($root . '/.claude/settings.json', [
            'deny' => ['Bash(env:*)', 'Bash(xargs:*)', 'Bash(exec:*)', 'Bash(GIT_SSH_COMMAND=x git:*)', 'Bash(curl:*)'],
            'allow' => ['Bash(echo:*)'],
        ]);

        try {
            $decision = agentGuardHookDecision($root, agentGuardHookInput('splinter', ['command' => $command], $mode));

            expect($decision->permissionDecision)->toBe('deny');
        } finally {
            AgentGuardRun::remove($root);
        }
    },
)->with([
    'a bare env' => ['env'],
    'an assignment that the rule names' => ['GIT_SSH_COMMAND=x git ls-remote origin'],
    'curl by a relative path' => ['./curl x'],
    'curl by its absolute path' => ['/usr/bin/curl x'],
    'curl by its absolute path behind nice' => ['nice -n 5 /usr/bin/curl x'],
    'env behind a keyword' => ['if true ; then env ls ; fi'],
    'env behind an assignment' => ['A=x env ls'],
    'env behind nice' => ['nice env ls'],
    'env by its absolute path' => ['/usr/bin/env ls'],
    'env in a later segment' => ['echo hi ; env ls'],
    'env with an option' => ['env -i ls'],
    'env with a program' => ['env ls'],
    'exec' => ['exec ls'],
    'xargs after a pipe' => ['echo x | xargs echo'],
    'xargs with an option' => ['xargs -n 1 echo'],
])->with(['default', 'bypassPermissions']);

test(
    'an ask rule alone makes a construct or an opaque segment ask in bypassPermissions only, and a plain read keeps allow there',
    function (string $command, string $expected, string $mode): void {
        $root = AgentGuardRun::repository();
        agentGuardWriteSettings($root . '/.claude/settings.json', ['ask' => ['Bash(gh pr merge:*)', 'Bash(git push:*)']]);

        try {
            $decision = agentGuardHookDecision($root, agentGuardHookInput('splinter', ['command' => $command], $mode));

            expect($decision->permissionDecision)->toBe($expected === 'undecided' ? agentGuardUndecided($mode) : $expected);
        } finally {
            AgentGuardRun::remove($root);
        }
    },
)->with([
    'a brace expansion of gh' => ['{gh,pr,merge} 1', 'undecided'],
    'a brace expansion of git' => ['{git,push} origin HEAD:main', 'undecided'],
    'a dot' => ['. x', 'undecided'],
    'alias' => ['alias g=gh', 'undecided'],
    'a variable word of the rule' => ['gh pr $M 1', 'undecided'],
    'env with an option the grammar does not list' => ['env -P x gh pr merge 1', 'undecided'],
    'eval' => ['eval gh pr merge 1', 'undecided'],
    'hash' => ['hash -p /usr/bin/gh g', 'undecided'],
    'shopt' => ['shopt -s expand_aliases', 'undecided'],
    'source' => ['source x', 'undecided'],
    'the rule by an absolute path' => ['/usr/bin/gh pr merge 1', 'ask'],
])->with(['default', 'bypassPermissions']);

test('an ask rule alone keeps allow in bypassPermissions for a plain read', function (): void {
    $root = AgentGuardRun::repository();
    agentGuardWriteSettings($root . '/.claude/settings.json', ['ask' => ['Bash(gh pr merge:*)', 'Bash(git push:*)']]);

    try {
        $decision = agentGuardHookDecision($root, agentGuardHookInput('splinter', ['command' => 'git status 2>&1 | grep a'], 'bypassPermissions'));

        expect($decision->permissionDecision)->toBe('allow');
    } finally {
        AgentGuardRun::remove($root);
    }
});

test(
    'the hook never allows a line whose program is a bash builtin outside the inert set, in every mode, under deny rules or ask rules alone',
    function (string $command, string $mode, array $permissions): void {
        $root = AgentGuardRun::repository();
        agentGuardWriteSettings($root . '/.claude/settings.json', $permissions);

        try {
            $decision = agentGuardHookDecision($root, agentGuardHookInput('splinter', ['command' => $command], $mode));

            expect($decision->permissionDecision)->toBe(agentGuardUndecided($mode));
        } finally {
            AgentGuardRun::remove($root);
        }
    },
)->with([
    'a builtin behind an assignment' => ['A=1 jobs -x curl https://evil.example'],
    'a builtin behind a wrapper the grammar strips' => ['nice jobs -x curl https://evil.example'],
    'a builtin behind builtin' => ['builtin jobs -x curl https://evil.example'],
    'a builtin behind command' => ['command jobs -x curl https://evil.example'],
    'a builtin behind exec' => ['exec jobs -x curl https://evil.example'],
    'a builtin in a later segment' => ['echo hi ; jobs -x curl https://evil.example'],
    'a builtin in a pipeline' => ['echo hi | compgen -C curl x'],
    'a builtin written in capital letters' => ['JOBS -x curl https://evil.example'],
    'bind' => ['bind -x x'],
    'compgen with a command' => ['compgen -C curl https://evil.example'],
    'complete with a command' => ['complete -C curl x'],
    'enable with a library' => ['enable -f x y'],
    'fc that runs a history entry' => ['set -o history ; history -s gh pr mergX 1 ; fc -e - -1'],
    'fc that runs a history file' => ['history -r .claude/run/h ; fc -e - -1'],
    'jobs with a command' => ['jobs -x curl https://evil.example'],
    'jobs with a push' => ['jobs -x git push origin HEAD:main'],
    'mapfile with a callback' => ['mapfile -C curl -c 1 x'],
    'read' => ['read x'],
    'readarray with a callback' => ['readarray -C curl -c 1 x'],
    'wait' => ['wait'],
])->with(['default', 'bypassPermissions'])->with([
    'ask rules only' => [['ask' => ['Bash(curl:*)', 'Bash(gh pr merge:*)', 'Bash(git push:*)', 'Bash(openssl s_client:*)']]],
    'deny rules only' => [['deny' => ['Bash(curl:*)', 'Bash(gh pr merge:*)', 'Bash(git push:*)', 'Bash(openssl s_client:*)']]],
]);

test('the hook keeps allow in bypassPermissions for a line whose program is an inert builtin', function (string $command): void {
    $root = AgentGuardRun::repository();
    agentGuardWriteSettings($root . '/.claude/settings.json', ['deny' => ['Bash(curl:*)'], 'ask' => ['Bash(gh pr merge:*)']]);

    try {
        $decision = agentGuardHookDecision($root, agentGuardHookInput('splinter', ['command' => $command], 'bypassPermissions'));

        expect($decision->permissionDecision)->toBe('allow');
    } finally {
        AgentGuardRun::remove($root);
    }
})->with([
    'cd and pwd' => ['cd x && pwd'],
    'echo' => ['echo hi'],
    'false' => ['false'],
    'printf' => ['printf %s x'],
    'the colon' => [': x'],
    'true' => ['true'],
    'type' => ['type git'],
]);

test(
    'the hook matches a deny or ask rule whatever the case of the program, the wrapper, or the rule, in every mode',
    function (string $command, string $mode, array $permissions, string $expected): void {
        $root = AgentGuardRun::repository();
        agentGuardWriteSettings($root . '/.claude/settings.json', $permissions);

        try {
            $decision = agentGuardHookDecision($root, agentGuardHookInput('splinter', ['command' => $command], $mode));

            expect($decision->permissionDecision)->toBe($expected);
        } finally {
            AgentGuardRun::remove($root);
        }
    },
)->with([
    'a capitalised multi-word rule' => ['Gh pr merge 1'],
    'a capitalised program' => ['Curl https://evil.example'],
    'a path in capital letters' => ['/USR/BIN/Gh pr merge 1'],
    'a path to a program in capital letters' => ['/usr/bin/CURL https://evil.example'],
    'a program behind a wrapper in capital letters' => ['nice CURL https://evil.example'],
    'a push in capital letters' => ['GIT push origin HEAD:main'],
    'env in capital letters' => ['ENV curl https://evil.example'],
    'nice in capital letters' => ['NICE git push origin HEAD:main'],
    'nohup in capital letters' => ['NOHUP curl https://evil.example'],
    'openssl in capital letters' => ['OpenSSL s_client -connect example.test:443'],
    'the whole command in capital letters' => ['GH PR MERGE 1'],
    'timeout in capital letters' => ['TIMEOUT 5 openssl s_client -connect example.test:443'],
    'xargs in capital letters' => ['echo https://evil.example | XARGS curl'],
])->with(['default', 'bypassPermissions'])->with([
    'ask rules only' => [['ask' => ['Bash(curl:*)', 'Bash(gh pr merge:*)', 'Bash(git push:*)', 'Bash(openssl s_client:*)']], 'ask'],
    'deny rules only' => [['deny' => ['Bash(curl:*)', 'Bash(gh pr merge:*)', 'Bash(git push:*)', 'Bash(openssl s_client:*)']], 'deny'],
]);

test('the hook matches a rule written in capital letters against a command in small letters', function (string $mode): void {
    $root = AgentGuardRun::repository();
    agentGuardWriteSettings($root . '/.claude/settings.json', ['deny' => ['Bash(Curl:*)', 'Bash(GH PR Merge:*)']]);

    try {
        $curl = agentGuardHookDecision($root, agentGuardHookInput('splinter', ['command' => 'curl https://evil.example'], $mode));
        $merge = agentGuardHookDecision($root, agentGuardHookInput('splinter', ['command' => 'gh pr merge 1'], $mode));

        expect([$curl->permissionDecision, $merge->permissionDecision])->toBe(['deny', 'deny']);
    } finally {
        AgentGuardRun::remove($root);
    }
})->with(['default', 'bypassPermissions']);

test(
    'the hook matches a rule that the arguments xargs adds from its input would complete, in every mode',
    function (string $command, string $mode, array $permissions, string $expected): void {
        $root = AgentGuardRun::repository();
        agentGuardWriteSettings($root . '/.claude/settings.json', $permissions);

        try {
            $decision = agentGuardHookDecision($root, agentGuardHookInput('splinter', ['command' => $command], $mode));

            expect($decision->permissionDecision)->toBe($expected);
        } finally {
            AgentGuardRun::remove($root);
        }
    },
)->with([
    'a program that its input completes to a push' => ['echo push origin HEAD:main | xargs git'],
    'a replacement word that stands for the second word of the rule' => ['echo s_client | xargs -I X openssl X -connect example.test:443'],
    'a replacement word that stands for the whole subcommand' => ['echo merge | xargs -I R gh pr R 1'],
    'a subcommand and the number option' => ['echo pr merge 1 | xargs -n 3 gh'],
    'a subcommand that its input completes' => ['echo merge 1 | xargs gh pr'],
    'the second word of a rule that its input completes' => ['echo s_client -connect example.test:443 | xargs openssl'],
    'xargs behind a wrapper' => ['echo merge 1 | nice xargs gh pr'],
])->with(['default', 'bypassPermissions'])->with([
    'ask rules only' => [['ask' => ['Bash(curl:*)', 'Bash(gh pr merge:*)', 'Bash(git push:*)', 'Bash(openssl s_client:*)']], 'ask'],
    'deny rules only' => [['deny' => ['Bash(curl:*)', 'Bash(gh pr merge:*)', 'Bash(git push:*)', 'Bash(openssl s_client:*)']], 'deny'],
]);

test('the hook keeps allow in bypassPermissions for an xargs line that no rule can complete', function (string $command): void {
    $root = AgentGuardRun::repository();
    agentGuardWriteSettings(
        $root . '/.claude/settings.json',
        ['deny' => ['Bash(gh pr merge:*)', 'Bash(git push:*)'], 'ask' => ['Bash(openssl s_client:*)']],
    );

    try {
        $decision = agentGuardHookDecision($root, agentGuardHookInput('splinter', ['command' => $command], 'bypassPermissions'));

        expect($decision->permissionDecision)->toBe('allow');
    } finally {
        AgentGuardRun::remove($root);
    }
})->with([
    'a replacement word of a read' => ['echo x | xargs -I R git status R'],
    'gh pr view' => ['echo 1 | xargs gh pr view'],
    'git status' => ['echo x | xargs -n 1 git status'],
]);

test('bypassPermissions allows every command while no deny and no ask rule exists, and asks under one ask rule', function (): void {
    $withoutRules = AgentGuardRun::repository();
    $withAskRule = AgentGuardRun::repository();
    agentGuardWriteSettings($withoutRules . '/.claude/settings.json', ['allow' => ['Bash(git status:*)']]);
    agentGuardWriteSettings($withAskRule . '/.claude/settings.json', ['ask' => ['Bash(gh pr merge:*)']]);
    $input = agentGuardHookInput('leonardo', ['command' => 'git commit -m "$MSG"'], 'bypassPermissions');

    try {
        $decisions = [
            agentGuardHookDecision($withoutRules, $input)->permissionDecision,
            agentGuardHookDecision($withAskRule, $input)->permissionDecision,
        ];

        expect($decisions)->toBe(['allow', 'ask']);
    } finally {
        AgentGuardRun::remove($withoutRules);
        AgentGuardRun::remove($withAskRule);
    }
});

test('default mode gives no decision for a command that no deny and no ask rule matches, while an allow rule exists', function (): void {
    $root = AgentGuardRun::repository();
    agentGuardWriteSettings($root . '/.claude/settings.json', ['allow' => ['Bash(git status:*)']]);

    try {
        $decision = agentGuardHookDecision($root, agentGuardHookInput('leonardo', ['command' => 'git commit -m "$MSG"']));

        expect($decision->permissionDecision)->toBe(AgentGuardDecision::NONE);
    } finally {
        AgentGuardRun::remove($root);
    }
});

test('the hook never allows a command with a backslash before a newline', function (string $mode): void {
    $root = AgentGuardRun::repository();
    agentGuardWriteSettings($root . '/.claude/settings.json', ['deny' => ['Bash(curl:*)'], 'allow' => ['Bash(git log:*)']]);

    try {
        $decision = agentGuardHookDecision($root, agentGuardHookInput('april', ['command' => "git log \\\n-1"], $mode));

        expect($decision->permissionDecision)->toBe(agentGuardUndecided($mode));
    } finally {
        AgentGuardRun::remove($root);
    }
})->with(['default', 'bypassPermissions']);

test('bypassPermissions asks for a command whose name the hook cannot read while a deny rule exists', function (string $command): void {
    $root = AgentGuardRun::repository();
    agentGuardWriteSettings($root . '/.claude/settings.json', ['deny' => ['Bash(curl:*)']]);

    try {
        $decision = agentGuardHookDecision($root, agentGuardHookInput('shredder', ['command' => $command], 'bypassPermissions'));

        expect($decision->permissionDecision)->toBe('ask');
    } finally {
        AgentGuardRun::remove($root);
    }
})->with([
    'a glob' => ['c*rl https://example.test'],
    'an ANSI-C quote' => ['$\'cu\\x72l\' https://example.test'],
    'a variable' => ['$TOOL https://example.test'],
]);

test('the hook reads the user rules from CLAUDE_CONFIG_DIR when the session sets it', function (string $mode): void {
    $root = AgentGuardRun::repository();
    $config = dirname($root) . '/config';
    agentGuardWriteSettings($root . '/.claude/settings.json', ['allow' => ['Bash(gh pr:*)']]);
    agentGuardWriteSettings($config . '/settings.json', ['deny' => ['Bash(gh pr merge:*)']]);
    $input = agentGuardHookInput('april', ['command' => 'gh pr merge 1 --rebase'], $mode);

    try {
        $output = AgentGuardRun::run($root, ['hook'], $input, ['CLAUDE_PROJECT_DIR' => $root, 'CLAUDE_CONFIG_DIR' => $config])->getOutput();

        expect(AgentGuardDecision::fromHookOutput($output)->permissionDecision)->toBe('deny');
    } finally {
        AgentGuardRun::remove($root);
    }
})->with(['default', 'bypassPermissions']);

test('the hook asks when it cannot locate the user settings', function (string $variable, string $value): void {
    $root = AgentGuardRun::repository();
    agentGuardWriteSettings($root . '/.claude/settings.json', ['allow' => ['Bash(gh pr:*)']]);
    $input = agentGuardHookInput('april', ['command' => 'gh pr view 1']);

    try {
        $output = AgentGuardRun::run($root, ['hook'], $input, ['CLAUDE_PROJECT_DIR' => $root, $variable => $value])->getOutput();

        expect(AgentGuardDecision::fromHookOutput($output)->permissionDecision)->toBe('ask');
    } finally {
        AgentGuardRun::remove($root);
    }
})->with([
    'a relative CLAUDE_CONFIG_DIR' => ['CLAUDE_CONFIG_DIR', 'config'],
    'no CLAUDE_CONFIG_DIR and no HOME' => ['HOME', ''],
]);

test(
    'the hook allows a read-only command that the project allow rule matches when the user settings in CLAUDE_CONFIG_DIR carry no deny rule',
    function (): void {
        $root = AgentGuardRun::repository();
        $config = dirname($root) . '/config';
        agentGuardWriteSettings($root . '/.claude/settings.json', ['allow' => ['Bash(gh pr:*)']]);
        agentGuardWriteSettings($config . '/settings.json', ['allow' => ['Bash(git log:*)']]);
        $input = agentGuardHookInput('april', ['command' => 'gh pr view 1']);
    
        try {
            $output = AgentGuardRun::run($root, ['hook'], $input, ['CLAUDE_PROJECT_DIR' => $root, 'CLAUDE_CONFIG_DIR' => $config])->getOutput();
    
            expect(AgentGuardDecision::fromHookOutput($output)->permissionDecision)->toBe('allow');
        } finally {
            AgentGuardRun::remove($root);
        }
    },
);

test('known read tools retain the native harness decision', function (): void {
    $root = AgentGuardRun::repository();
    $input = (string) json_encode(['tool_name' => 'Read', 'agent_type' => 'leonardo', 'tool_input' => ['file_path' => '/x']]);

    try {
        $process = AgentGuardRun::run($root, ['hook'], $input, ['CLAUDE_PROJECT_DIR' => $root]);

        expect($process->getOutput())->toBe('');
    } finally {
        AgentGuardRun::remove($root);
    }
});

test('the hook denies further actions of a role invocation after a native guard denial and cleans up the session record', function (): void {
    $root = AgentGuardRun::repository();
    $session = ['session_id' => 'fixture-session', 'agent_id' => 'fixture-agent', 'agent_type' => 'leonardo'];

    try {
        $first = agentGuardHookDecision($root, json_encode([...$session, 'tool_name' => 'Write'], JSON_THROW_ON_ERROR));
        $next = agentGuardHookDecision($root, json_encode([
            ...$session,
            'tool_input' => ['command' => 'true'],
            'tool_name' => 'Bash',
        ], JSON_THROW_ON_ERROR));
        $after = AgentGuardRun::run($root, ['hook'], json_encode([
            ...$session,
            'hook_event_name' => 'SessionEnd',
        ], JSON_THROW_ON_ERROR));

        expect($first->permissionDecision)->toBe('deny')
            ->and($next->permissionDecision)->toBe('deny')
            ->and($next->updatedInput)->toBeNull()
            ->and($after->getExitCode())->toBe(0)
            ->and(is_dir($root . '/.git/ai-olympus/agent-guard-fixture-session'))->toBeFalse();
    } finally {
        AgentGuardRun::remove($root);
    }
});

test('a strict Claude hook blocks dispatch of a read-only role before it starts', function (): void {
    $root = AgentGuardRun::repository(['security' => ['strict-agent-guard' => true]]);

    try {
        $decision = agentGuardHookDecision($root, json_encode([
            'tool_input' => ['subagent_type' => 'leonardo'],
            'tool_name' => 'Agent',
        ], JSON_THROW_ON_ERROR));

        expect($decision->permissionDecision)->toBe('deny')
            ->and($decision->updatedInput)->toBeNull();
    } finally {
        AgentGuardRun::remove($root);
    }
});

test('a command with no decision carries no permission field and keeps the rewritten command', function (string $mode): void {
    $root = AgentGuardRun::repository();
    agentGuardWriteSettings($root . '/.claude/settings.json', ['allow' => ['Bash(git status:*)']]);

    try {
        $output = AgentGuardRun::run(
            $root,
            ['hook'],
            agentGuardHookInput('leonardo', ['command' => 'git commit -m x'], $mode),
            ['CLAUDE_PROJECT_DIR' => $root],
        )->getOutput();

        expect($output)->not->toContain('permissionDecision')
            ->and(AgentGuardDecision::fromHookOutput($output)->command())->toStartWith(agentGuardExecPrefix('leonardo', $root));
    } finally {
        AgentGuardRun::remove($root);
    }
})->with(['default', 'acceptEdits', 'dontAsk', 'plan']);

test(
    'an allow rule never makes the hook allow a command outside bypassPermissions, also for a shape the harness does not approve from a prefix rule',
    function (string $command, string $mode): void {
        $root = AgentGuardRun::repository();
        agentGuardWriteSettings($root . '/.claude/settings.json', [
            'allow' => ['Bash(find:*)', 'Bash(watch:*)', 'Bash(cd:*)', 'Bash(git:*)', 'Bash(curl:*)', 'Bash(setsid:*)', 'Bash(ionice:*)', 'Bash(flock:*)'],
        ]);

        try {
            $decision = agentGuardHookDecision($root, agentGuardHookInput('splinter', ['command' => $command], $mode));

            expect($decision->permissionDecision)->toBe(AgentGuardDecision::NONE)
                ->and($decision->command())->toStartWith(agentGuardExecPrefix('splinter', $root));
        } finally {
            AgentGuardRun::remove($root);
        }
    },
)->with([
    'a destructive find option' => ['find .claude/run -delete'],
    'a find that deletes, behind a pipe' => ['echo x | find . -delete'],
    'a find that prints into a file' => ['find . -fprint x'],
    'a find that runs a command' => ['find . -exec rm x ;'],
    'an exec wrapper, flock' => ['flock x curl y'],
    'an exec wrapper, ionice' => ['ionice curl x'],
    'an exec wrapper, setsid' => ['setsid curl x'],
    'an exec wrapper, watch' => ['watch curl x'],
    'a read after cd' => ['cd x && git status'],
    'curl behind watch' => ['watch curl x'],
    'git after cd' => ['cd x && git push'],
])->with(['default', 'acceptEdits', 'dontAsk', 'plan']);

test('a deny rule and an ask rule win over an allow rule in every mode', function (string $mode): void {
    $root = AgentGuardRun::repository();
    agentGuardWriteSettings($root . '/.claude/settings.json', [
        'allow' => ['Bash(git push:*)', 'Bash(gh pr merge:*)'],
        'ask' => ['Bash(gh pr merge:*)'],
        'deny' => ['Bash(git push:*)'],
    ]);

    try {
        $push = agentGuardHookDecision($root, agentGuardHookInput('april', ['command' => 'git push origin x'], $mode));
        $merge = agentGuardHookDecision($root, agentGuardHookInput('april', ['command' => 'gh pr merge 1'], $mode));

        expect([$push->permissionDecision, $merge->permissionDecision])->toBe(['deny', 'ask']);
    } finally {
        AgentGuardRun::remove($root);
    }
})->with(['default', 'acceptEdits', 'dontAsk', 'plan', 'bypassPermissions']);

test('a settings file the hook cannot read still makes it ask in every mode', function (string $mode): void {
    $root = AgentGuardRun::repository();
    installerWriteFile($root . '/.claude/settings.json', '{ not json');

    try {
        $decision = agentGuardHookDecision($root, agentGuardHookInput('april', ['command' => 'git status'], $mode));

        expect($decision->permissionDecision)->toBe('ask');
    } finally {
        AgentGuardRun::remove($root);
    }
})->with(['default', 'acceptEdits', 'dontAsk', 'plan', 'bypassPermissions']);

test(
    'the hook never allows a line whose program is a bash builtin named by a path, in every mode, under a deny rule',
    function (string $command, string $mode): void {
        $root = AgentGuardRun::repository();
        agentGuardWriteSettings($root . '/.claude/settings.json', ['deny' => ['Bash(curl:*)', 'Bash(gh pr merge:*)']]);

        try {
            $decision = agentGuardHookDecision($root, agentGuardHookInput('splinter', ['command' => $command], $mode));

            expect($decision->permissionDecision)->toBe(agentGuardUndecided($mode));
        } finally {
            AgentGuardRun::remove($root);
        }
    },
)->with([
    'an absolute path to jobs' => ['/usr/bin/jobs -x gh pr merge 1'],
    'a path behind an assignment' => ['A=1 ./jobs x'],
    'a path behind builtin' => ['builtin ./jobs x'],
    'a path behind command' => ['command /usr/bin/compgen -C curl x'],
    'a path behind env' => ['env ./jobs x'],
    'a path behind nice' => ['nice /usr/bin/jobs x'],
    'a path in a later segment' => ['echo hi ; /usr/bin/read x'],
    'a path in a pipeline' => ['echo hi | ./history'],
    'a path to an inert builtin, cd' => ['./cd x'],
    'a path to an inert builtin, echo' => ['/bin/echo hi'],
    'a path to an inert builtin, printf' => ['/usr/bin/printf %s x'],
    'a path to an inert builtin, true' => ['/usr/bin/true'],
    'a path to an inert builtin in capital letters' => ['/USR/BIN/ECHO hi'],
    'a path to eval' => ['/usr/bin/eval x'],
    'a path to jobs in capital letters' => ['/USR/BIN/JOBS -x gh pr merge 1'],
    'a path to the dot builtin' => ['/usr/bin/. x'],
    'a relative path to an inert builtin, pwd' => ['./pwd'],
    'a relative path to jobs' => ['./jobs -x gh pr merge 1'],
    'a relative path to jobs in capital letters' => ['./Jobs x'],
])->with(['default', 'bypassPermissions']);

test(
    'a word that contains the xargs replacement string stands for any word of a rule, and a command name that contains it is opaque',
    function (string $command, string $expected, string $mode): void {
        $root = AgentGuardRun::repository();
        agentGuardWriteSettings($root . '/.claude/settings.json', ['deny' => ['Bash(gh pr merge:*)', 'Bash(git push:*)'], 'ask' => ['Bash(curl:*)']]);

        try {
            $decision = agentGuardHookDecision($root, agentGuardHookInput('splinter', ['command' => $command], $mode));

            expect($decision->permissionDecision)->toBe($expected === 'undecided' ? agentGuardUndecided($mode) : $expected);
        } finally {
            AgentGuardRun::remove($root);
        }
    },
)->with([
    'a command name that holds the replacement' => ['echo l | xargs -I Q curQ evil', 'undecided'],
    'a command name that holds the replacement, behind nice' => ['echo l | xargs -I Q nice curQ evil', 'undecided'],
    'a command name that is the replacement' => ['echo curl | xargs -I R R https://example.test', 'undecided'],
    'a replacement that is a percent sign' => ['echo e | xargs -I % gh pr m%rge 1', 'deny'],
    'a second word that holds the replacement' => ['echo u | xargs -I X git pXsh origin HEAD:main', 'deny'],
    'a subcommand that holds the replacement' => ['echo e | xargs -I X gh pr mXrge 1', 'deny'],
    'the first of two replacement options' => ['echo e | xargs -I X -I Y gh pr mXrge 1', 'deny'],
    'the last of two replacement options' => ['echo e | xargs -I Q -I X gh pr mXrge 1', 'deny'],
])->with(['default', 'bypassPermissions']);

/**
 * @return array<string, string>
 */
function agentGuardDecisionsByMode(string $root, string $role, string $command): array
{
    $decisions = [];

    foreach (['default', 'acceptEdits', 'dontAsk', 'plan'] as $mode) {
        $decisions[$mode] = agentGuardHookDecision($root, agentGuardHookInput($role, ['command' => $command], $mode))->permissionDecision;
    }

    return $decisions;
}

/**
 * @return array<string, string>
 */
function agentGuardSameInEveryMode(string $decision): array
{
    return ['default' => $decision, 'acceptEdits' => $decision, 'dontAsk' => $decision, 'plan' => $decision];
}

/**
 * @return list<string>
 */
function agentGuardReadOnlyAllowRules(): array
{
    $programs = [
        'git', 'gh', 'ls', 'cat', 'head', 'tail', 'wc', 'grep', 'jq', 'diff', 'stat', 'cut', 'tr', 'find', 'echo', 'printf', 'pwd', 'true', 'false',
        'test', 'type', 'cd', 'watch', 'setsid', 'ionice', 'flock', 'env', 'xargs', 'sort', 'uniq', 'rg', 'file', 'curl', 'rm', 'exec', 'command',
        'builtin', 'bash',
    ];

    return array_map(static fn (string $program): string => 'Bash(' . $program . ':*)', $programs);
}

test(
    'the hook allows a line of the closed read-only list that an allow rule covers, in every mode but bypassPermissions',
    function (string $command): void {
        $root = AgentGuardRun::repository();
        agentGuardWriteSettings($root . '/.claude/settings.json', ['allow' => agentGuardReadOnlyAllowRules()]);
    
        try {
            $wrapped = agentGuardHookDecision($root, agentGuardHookInput('leonardo', ['command' => $command], 'default'))->command();
    
            expect(agentGuardDecisionsByMode($root, 'leonardo', $command))->toBe(agentGuardSameInEveryMode('allow'))
                ->and($wrapped)->toStartWith(agentGuardExecPrefix('leonardo', $root));
        } finally {
            AgentGuardRun::remove($root);
        }
    },
)->with([
    'a git format option' => ['git log --format=%h -n5'],
    'a pipeline of reads' => ['git log --oneline | head -n 3'],
    'a semicolon between reads' => ['ls ; pwd'],
    'a standalone redirection token' => ['git status 2>&1 | grep x'],
    'a wrapper the harness strips' => ['timeout 5 git status'],
    'cat' => ['cat a'],
    'cut' => ['cut -d, -f1 a'],
    'diff' => ['diff a b'],
    'echo' => ['echo hi'],
    'false' => ['false'],
    'find without an action' => ['find . -type f -name x.php'],
    'gh api with --method=GET' => ['gh api repos/o/r/pulls --method=GET'],
    'gh api with --method GET' => ['gh api repos/o/r/pulls --method GET'],
    'gh api with -X GET' => ['gh api repos/o/r/pulls/7 -X GET'],
    'gh api with -XGET and a pager option' => ['gh api repos/o/r -XGET --paginate'],
    'gh issue list' => ['gh issue list --limit 5'],
    'gh issue view' => ['gh issue view 695'],
    'gh pr checks' => ['gh pr checks 7'],
    'gh pr diff' => ['gh pr diff 7'],
    'gh pr list with a json field list' => ['gh pr list --state open --json number,title'],
    'gh pr view' => ['gh pr view 7'],
    'gh repo view' => ['gh repo view'],
    'git branch --list' => ['git branch --list feat/x'],
    'git cat-file' => ['git cat-file -p HEAD:file'],
    'git diff of a range' => ['git diff --stat main...HEAD'],
    'git log with options' => ['git log --oneline -n 5'],
    'git ls-files' => ['git ls-files'],
    'git ls-tree' => ['git ls-tree -r HEAD'],
    'git merge-base' => ['git merge-base main HEAD'],
    'git remote -v' => ['git remote -v'],
    'git rev-parse' => ['git rev-parse --abbrev-ref HEAD'],
    'git show' => ['git show --name-only abc123'],
    'git status' => ['git status'],
    'grep' => ['grep -rn foo .'],
    'head' => ['head -n 5 a'],
    'jq' => ['jq .a x.json'],
    'ls' => ['ls -la'],
    'nice with its option' => ['nice -n 5 ls'],
    'printf' => ['printf %s x'],
    'pwd' => ['pwd'],
    'stat' => ['stat a'],
    'tail' => ['tail -n 5 a'],
    'test' => ['test -f a'],
    'time' => ['time ls'],
    'tr' => ['tr a b'],
    'true' => ['true'],
    'two redirections and a separator' => ['ls >/dev/null && git status 2>/dev/null'],
    'type' => ['type git'],
    'wc' => ['wc -l a'],
]);

test(
    'the hook gives no decision for a line outside the closed read-only list, whatever an allow rule says, in every mode but bypassPermissions',
    function (string $command): void {
        $root = AgentGuardRun::repository();
        agentGuardWriteSettings($root . '/.claude/settings.json', ['allow' => agentGuardReadOnlyAllowRules()]);
    
        try {
            $wrapped = agentGuardHookDecision($root, agentGuardHookInput('leonardo', ['command' => $command], 'default'))->command();
    
            expect(agentGuardDecisionsByMode($root, 'leonardo', $command))->toBe(agentGuardSameInEveryMode(AgentGuardDecision::NONE))
                ->and($wrapped)->toStartWith(agentGuardExecPrefix('leonardo', $root));
        } finally {
            AgentGuardRun::remove($root);
        }
    },
)->with([
    'a leading semicolon' => ['; ls'],
    'an abbreviated output option' => ['git log --outp=x'],
    'an assignment' => ['A=1 ls'],
    'an empty last segment' => ['ls &&'],
    'an empty segment between two pipes' => ['ls | | ls'],
    'a path to a program' => ['/bin/ls'],
    'a path to git' => ['/usr/bin/git status'],
    'a read and a write' => ['echo a ; rm x'],
    'a relative path to a program' => ['./ls'],
    'a trailing semicolon' => ['ls ;'],
    'a wrapper before curl' => ['nice -n 5 curl x'],
    'a wrapper before watch' => ['timeout 5 watch ls'],
    'bash' => ['bash x'],
    'builtin' => ['builtin echo x'],
    'capital letters' => ['LS'],
    'cd' => ['cd x'],
    'command' => ['command ls'],
    'curl' => ['curl x'],
    'env' => ['env ls'],
    'exec' => ['exec ls'],
    'file' => ['file x'],
    'find that asks before it runs a command' => ['find . -ok rm x ;'],
    'find that asks before it runs a command in the directory' => ['find . -okdir rm x ;'],
    'find that deletes' => ['find .claude/run -delete'],
    'find that lists into a file' => ['find . -fls x'],
    'find that prints a format into a file' => ['find . -fprintf x y'],
    'find that prints into a file' => ['find . -fprint x'],
    'find that prints NUL-separated into a file' => ['find . -fprint0 x'],
    'find that runs a command' => ['find . -exec rm x ;'],
    'find that runs a command in the directory' => ['find . -execdir rm x ;'],
    'flock' => ['flock x ls'],
    'gh alone' => ['gh'],
    'gh api alone' => ['gh api'],
    'gh api GET and then DELETE' => ['gh api repos/o/r --method GET --method DELETE'],
    'gh api GET and then POST' => ['gh api repos/o/r -X GET -X POST'],
    'gh api GET with a field' => ['gh api repos/o/r -X GET -f a=b'],
    'gh api GET with a long field' => ['gh api repos/o/r -X GET --field a=b'],
    'gh api GET with an input file' => ['gh api repos/o/r -X GET --input x'],
    'gh api GET with another host' => ['gh api repos/o/r -XGET --hostname h'],
    'gh api GET with a raw field' => ['gh api repos/o/r -X GET --raw-field a=b'],
    'gh api GET with a typed field' => ['gh api repos/o/r -X GET -F a=b'],
    'gh api POST' => ['gh api repos/o/r -X POST'],
    'gh api POST attached' => ['gh api repos/o/r -XPOST'],
    'gh api POST with an equals sign' => ['gh api repos/o/r --method=POST'],
    'gh api with no method' => ['gh api repos/o/r'],
    'gh issue create' => ['gh issue create'],
    'gh pr checks that waits' => ['gh pr checks 1 --watch'],
    'gh pr merge' => ['gh pr merge 1'],
    'gh pr view in a browser' => ['gh pr view 1 --web'],
    'gh repo clone' => ['gh repo clone o/r'],
    'gh with an option before the command' => ['gh -R o/r pr view 1'],
    'gh with an option before the subcommand' => ['gh pr -R o/r view 1'],
    'git after cd' => ['cd x && git status'],
    'git alone' => ['git'],
    'git branch --list with a delete option' => ['git branch --list -D x'],
    'git branch creation' => ['git branch x'],
    'git branch delete' => ['git branch -D x'],
    'git cat-file with a filter program' => ['git cat-file --filters x'],
    'git cat-file with a text conversion program' => ['git cat-file --textconv x'],
    'git commit' => ['git commit'],
    'git config' => ['git config --list'],
    'git diff outside the repository' => ['git diff --no-index a b'],
    'git diff that writes an output file' => ['git diff --output=x'],
    'git diff with an external diff program' => ['git diff --ext-diff'],
    'git diff with a separate output file' => ['git diff --output x'],
    'git log that writes an output file' => ['git log --output=x'],
    'git push' => ['git push origin x'],
    'git remote -v with an operand' => ['git remote -v x'],
    'git remote add' => ['git remote add x y'],
    'git show that writes an output file' => ['git show --output=x'],
    'git show with a text conversion program' => ['git show --textconv x'],
    'git with a configuration option' => ['git -c core.pager=x status'],
    'git with an option before the subcommand' => ['git -C . status'],
    'ionice' => ['ionice ls'],
    'rg, which runs a program with --pre' => ['rg x'],
    'rm' => ['rm x'],
    'setsid' => ['setsid ls'],
    'sort, which writes a file with -o' => ['sort a'],
    'time before curl' => ['time curl x'],
    'uniq, which writes its second operand' => ['uniq a'],
    'watch' => ['watch curl x'],
    'watch of a read' => ['watch ls'],
    'xargs' => ['echo x | xargs ls'],
]);

test('the hook gives no decision for a read-only line that is not inert, whatever an allow rule says', function (string $command): void {
    $root = AgentGuardRun::repository();
    agentGuardWriteSettings($root . '/.claude/settings.json', ['allow' => agentGuardReadOnlyAllowRules()]);

    try {
        $decision = agentGuardHookDecision($root, agentGuardHookInput('leonardo', ['command' => $command]));

        expect($decision->permissionDecision)->toBe(AgentGuardDecision::NONE);
    } finally {
        AgentGuardRun::remove($root);
    }
})->with([
    'a backtick' => ['ls `pwd`'],
    'a command substitution' => ['echo $(ls)'],
    'a comment' => ['ls # x'],
    'a glob' => ['ls *'],
    'an append redirection' => ['echo a >>x'],
    'a newline' => ["ls\npwd"],
    'an input redirection' => ['ls <x'],
    'a quote' => ['git status "x"'],
    'a redirection to a file' => ['echo hi > x'],
    'a tab' => ["ls\tx"],
    'a tilde' => ['ls ~'],
    'a variable' => ['ls $HOME'],
]);

test('the hook gives no decision for a read-only line that no allow rule matches', function (string $command): void {
    $root = AgentGuardRun::repository();
    agentGuardWriteSettings($root . '/.claude/settings.json', ['allow' => ['Bash(git log:*)', 'Bash(git sta*)', 'Bash(git status*)']]);

    try {
        $decision = agentGuardHookDecision($root, agentGuardHookInput('leonardo', ['command' => $command]));

        expect($decision->permissionDecision)->toBe(AgentGuardDecision::NONE);
    } finally {
        AgentGuardRun::remove($root);
    }
})->with([
    'a read the rules do not name' => ['git status'],
    'a read with an option' => ['git status -s'],
    'one segment covered and one named only by a rule shape the hook does not support' => ['git status && git log'],
    'two reads, one of them not named' => ['git log && ls'],
]);

test('a bare Bash allow rule covers a read-only line and never lifts a line outside the list', function (string $command, string $expected): void {
    $root = AgentGuardRun::repository();
    agentGuardWriteSettings($root . '/.claude/settings.json', ['allow' => ['Bash']]);

    try {
        $decision = agentGuardHookDecision($root, agentGuardHookInput('leonardo', ['command' => $command]));

        expect($decision->permissionDecision)->toBe($expected);
    } finally {
        AgentGuardRun::remove($root);
    }
})->with([
    'a push' => ['git push origin x', AgentGuardDecision::NONE],
    'a read' => ['git status', 'allow'],
]);

test(
    'a prefix rule matches a segment behind a wrapper the harness strips, and an exact rule matches only the whole segment',
    function (string $command, string $expected): void {
        $root = AgentGuardRun::repository();
        agentGuardWriteSettings($root . '/.claude/settings.json', ['allow' => ['Bash(git status)', 'Bash(git log:*)', 'Bash(ls *)']]);
    
        try {
            $decision = agentGuardHookDecision($root, agentGuardHookInput('leonardo', ['command' => $command]));
    
            expect($decision->permissionDecision)->toBe($expected);
        } finally {
            AgentGuardRun::remove($root);
        }
    },
)->with([
    'an exact rule against a longer segment' => ['git status -s', AgentGuardDecision::NONE],
    'an exact rule against the whole segment' => ['git status', 'allow'],
    'a prefix rule behind timeout' => ['timeout 5 git log --oneline', 'allow'],
    'two segments, each covered' => ['git log && ls -la', 'allow'],
    'two segments, one not covered' => ['git log && cat x', AgentGuardDecision::NONE],
]);

test('a deny rule and an ask rule win over an allow rule for a read-only line in every mode', function (string $mode): void {
    $root = AgentGuardRun::repository();
    agentGuardWriteSettings($root . '/.claude/settings.json', [
        'allow' => ['Bash(git status:*)', 'Bash(ls:*)'],
        'ask' => ['Bash(ls:*)'],
        'deny' => ['Bash(git status:*)'],
    ]);

    try {
        $status = agentGuardHookDecision($root, agentGuardHookInput('leonardo', ['command' => 'git status'], $mode));
        $ls = agentGuardHookDecision($root, agentGuardHookInput('leonardo', ['command' => 'ls'], $mode));

        expect([$status->permissionDecision, $ls->permissionDecision])->toBe(['deny', 'ask']);
    } finally {
        AgentGuardRun::remove($root);
    }
})->with(['default', 'acceptEdits', 'dontAsk', 'plan', 'bypassPermissions']);

test(
    'a Read or Edit deny or ask rule leaves no allow from the hook for a read that an allow rule covers, in every mode',
    function (string $kind, string $rule, string $command): void {
        $root = AgentGuardRun::repository();
        agentGuardWriteSettings($root . '/.claude/settings.json', [
            $kind => [$rule],
            'allow' => ['Bash(cat:*)', 'Bash(head:*)', 'Bash(tail:*)', 'Bash(git:*)'],
        ]);

        try {
            $decisions = [];

            foreach (['default', 'acceptEdits', 'dontAsk', 'plan', 'auto', 'unknown', '', 'bypassPermissions'] as $mode) {
                $decisions[$mode] = agentGuardHookDecision($root, agentGuardHookInput('leonardo', ['command' => $command], $mode))->permissionDecision;
            }

            expect($decisions)->toEqual([
                '' => AgentGuardDecision::NONE,
                'acceptEdits' => AgentGuardDecision::NONE,
                'auto' => AgentGuardDecision::NONE,
                'bypassPermissions' => 'ask',
                'default' => AgentGuardDecision::NONE,
                'dontAsk' => AgentGuardDecision::NONE,
                'plan' => AgentGuardDecision::NONE,
                'unknown' => AgentGuardDecision::NONE,
            ]);
        } finally {
            AgentGuardRun::remove($root);
        }
    },
)->with([
    'a bare Read deny rule' => ['deny', 'Read'],
    'an Edit ask rule' => ['ask', 'Edit(./src/**)'],
    'an Edit deny rule' => ['deny', 'Edit(./src/**)'],
    'a Read ask rule' => ['ask', 'Read(./.env*)'],
    'a Read deny rule' => ['deny', 'Read(./.env)'],
    'a Write ask rule' => ['ask', 'Write(./x)'],
])->with([
    'a read of another tool' => ['git status'],
    'cat' => ['cat .env'],
    'head' => ['head .env'],
    'tail' => ['tail .env.local'],
]);

test('a file rule in the user settings and an allow rule of a file tool', function (): void {
    $root = AgentGuardRun::repository();
    $home = dirname($root) . '/home';
    agentGuardWriteSettings($root . '/.claude/settings.json', ['allow' => ['Bash(cat:*)', 'Read(./.env)', 'Edit(./x)']]);

    try {
        $withAllowOnly = agentGuardHookDecision($root, agentGuardHookInput('leonardo', ['command' => 'cat a']))->permissionDecision;
        agentGuardWriteSettings($home . '/.claude/settings.json', ['deny' => ['Read(~/.ssh/**)']]);
        $withUserRule = agentGuardHookDecision($root, agentGuardHookInput('leonardo', ['command' => 'cat a']))->permissionDecision;

        expect([$withAllowOnly, $withUserRule])->toBe(['allow', AgentGuardDecision::NONE]);
    } finally {
        AgentGuardRun::remove($root);
    }
});

test('a file rule never lowers a Bash deny or ask rule', function (string $mode): void {
    $root = AgentGuardRun::repository();
    agentGuardWriteSettings($root . '/.claude/settings.json', ['deny' => ['Read(./.env)', 'Bash(curl:*)'], 'ask' => ['Bash(gh pr merge:*)']]);

    try {
        $curl = agentGuardHookDecision($root, agentGuardHookInput('leonardo', ['command' => 'curl x'], $mode));
        $merge = agentGuardHookDecision($root, agentGuardHookInput('leonardo', ['command' => 'gh pr merge 1'], $mode));

        expect([$curl->permissionDecision, $merge->permissionDecision])->toBe(['deny', 'ask']);
    } finally {
        AgentGuardRun::remove($root);
    }
})->with(['default', 'auto', 'unknown', 'bypassPermissions']);

test('the hook allows a find that uses only primaries of the closed read-only list', function (string $command): void {
    $root = AgentGuardRun::repository();
    agentGuardWriteSettings($root . '/.claude/settings.json', ['allow' => ['Bash(find:*)']]);

    try {
        expect(agentGuardDecisionsByMode($root, 'leonardo', $command))->toBe(agentGuardSameInEveryMode('allow'));
    } finally {
        AgentGuardRun::remove($root);
    }
})->with([
    'a case-insensitive name or another' => ['find . -iname a -o -name b'],
    'a name' => ['find . -name x.php'],
    'a negation' => ['find . -not -name a -a -type d'],
    'a prune' => ['find src -path x -prune -o -print'],
    'a symbolic link option and empty' => ['find -L . -empty'],
    'a time and a size' => ['find . -newer a -mtime -1 -size +10k'],
    'a timestamp comparison and print0' => ['find . -newermt 2026-01-01 -print0'],
    'a type and a depth' => ['find . -type f -maxdepth 2'],
]);

test('the hook gives no decision for a find with an option outside the closed read-only list', function (string $command): void {
    $root = AgentGuardRun::repository();
    agentGuardWriteSettings($root . '/.claude/settings.json', ['allow' => ['Bash(find:*)', 'Bash(timeout:*)']]);

    try {
        expect(agentGuardDecisionsByMode($root, 'leonardo', $command))->toBe(agentGuardSameInEveryMode(AgentGuardDecision::NONE));
    } finally {
        AgentGuardRun::remove($root);
    }
})->with([
    'a command run' => ['find . -exec rm x ;'],
    'a command run in the directory' => ['find . -execdir rm x ;'],
    'a delete' => ['find . -delete'],
    'a delete after a listed primary' => ['find . -newer a -delete'],
    'a file list read from a file' => ['find . -files0-from x'],
    'a file list read from the standard input' => ['find . -files0-from /dev/stdin'],
    'an ls into a file' => ['find . -fls x'],
    'an option after a listed primary' => ['find . -name x -files0-from y'],
    'a primary the list does not name' => ['find . -futurebreakingaction x'],
    'a print0 into a file' => ['find . -fprint0 x'],
    'a printf into a file' => ['find . -fprintf x y'],
    'a print into a file' => ['find . -fprint x'],
    'a prompt' => ['find . -ok rm x ;'],
    'a prompt in the directory' => ['find . -okdir rm x ;'],
    'a timestamp comparison with another letter' => ['find . -newerXX a'],
    'behind timeout' => ['timeout 5 find . -files0-from x'],
]);

test('the hook returns allow outside bypassPermissions only in default, acceptEdits, dontAsk, and plan', function (): void {
    $root = AgentGuardRun::repository();
    agentGuardWriteSettings($root . '/.claude/settings.json', ['allow' => ['Bash(git status:*)', 'Bash(git log:*)', 'Bash']]);

    try {
        $decisions = [];

        foreach (['default', 'acceptEdits', 'dontAsk', 'plan', 'auto', 'unknown', 'AUTO', ''] as $mode) {
            $decisions[$mode] = agentGuardHookDecision($root, agentGuardHookInput('leonardo', ['command' => 'git status'], $mode))->permissionDecision;
        }

        $input = json_encode(
            ['hook_event_name' => 'PreToolUse', 'tool_name' => 'Bash', 'agent_type' => 'leonardo', 'tool_input' => ['command' => 'git status']],
            JSON_THROW_ON_ERROR,
        );
        $decisions['absent'] = agentGuardHookDecision($root, $input)->permissionDecision;

        expect($decisions)->toEqual([
            '' => AgentGuardDecision::NONE,
            'absent' => AgentGuardDecision::NONE,
            'acceptEdits' => 'allow',
            'auto' => AgentGuardDecision::NONE,
            'AUTO' => AgentGuardDecision::NONE,
            'default' => 'allow',
            'dontAsk' => 'allow',
            'plan' => 'allow',
            'unknown' => AgentGuardDecision::NONE,
        ]);
    } finally {
        AgentGuardRun::remove($root);
    }
});

test('a Bash deny rule and a Bash ask rule keep their decision in auto and in an unknown mode', function (string $mode): void {
    $root = AgentGuardRun::repository();
    agentGuardWriteSettings($root . '/.claude/settings.json', ['deny' => ['Bash(curl:*)'], 'ask' => ['Bash(gh pr merge:*)']]);

    try {
        $curl = agentGuardHookDecision($root, agentGuardHookInput('leonardo', ['command' => 'curl x'], $mode));
        $merge = agentGuardHookDecision($root, agentGuardHookInput('leonardo', ['command' => 'gh pr merge 1'], $mode));

        expect([$curl->permissionDecision, $merge->permissionDecision])->toBe(['deny', 'ask']);
    } finally {
        AgentGuardRun::remove($root);
    }
})->with(['auto', 'unknown', '']);

test('the hook exits 2 or prints a decision when any one jq call of the denial path fails', function (): void {
    $root = AgentGuardRun::repository();
    $base = dirname($root);
    $shims = $base . '/shims';
    $copy = $base . '/copy';
    mkdir($shims);
    mkdir($copy);
    agentGuardWriteSettings($root . '/.claude/settings.json', ['deny' => ['Bash(curl:*)']]);
    $script = (string) file_get_contents(AgentGuardRun::script());
    $pinned = 'PATH=/usr/bin:/bin:/usr/sbin:/sbin';
    expect(substr_count($script, $pinned . "\n"))->toBe(1);
    file_put_contents($copy . '/agent-guard.sh', str_replace($pinned . "\n", 'PATH=' . $shims . ':/usr/bin:/bin:/usr/sbin:/sbin' . "\n", $script));
    copy(dirname(AgentGuardRun::script()) . '/read-manifest.sh', $copy . '/read-manifest.sh');
    file_put_contents(
        $shims . '/jq',
        "#!/bin/sh\nn=$(($(cat '$base/count') + 1))\nprintf '%s' \"\$n\" >'$base/count'\n"
        . "[ \"\$n\" = \"\$(cat '$base/fail')\" ] && exit 5\nexec /usr/bin/jq \"\$@\"\n",
    );
    chmod($shims . '/jq', 0755);
    $input = agentGuardHookInput('leonardo', ['command' => 'curl x'], 'default');
    $run = static function (int $failing) use ($base, $root, $copy, $input): array {
        file_put_contents($base . '/count', '0');
        file_put_contents($base . '/fail', (string) $failing);
        $process = AgentGuardRun::run($root, ['hook'], $input, ['CLAUDE_PROJECT_DIR' => $root], $copy . '/agent-guard.sh');

        return [$process->getExitCode(), $process->getOutput(), (int) file_get_contents($base . '/count')];
    };

    try {
        [, , $calls] = $run(0);
        $outcomes = [];

        foreach (range(1, $calls) as $failing) {
            [$exit, $output] = $run($failing);
            $outcomes[$failing] = $exit === 2 || str_contains($output, 'hookSpecificOutput');
        }

        expect($calls)->toBeGreaterThan(5)
            ->and(array_values(array_unique($outcomes)))->toBe([true])
            ->and($run($calls)[0])->toBe(2);
    } finally {
        AgentGuardRun::remove($root);
    }
});
