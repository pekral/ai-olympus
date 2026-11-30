<?php

declare(strict_types = 1);

use Tests\Support\AgentGuardDecision;
use Tests\Support\AgentGuardRun;

require_once __DIR__ . '/../Support/AgentGuardHelpers.php';

test('a blanket Bash allow rule never lets a read past a Read deny or ask rule, and the hook always gives a decision', function (
    string $blanket,
    string $kind,
    string $command,
): void {
    $root = AgentGuardRun::repository();
    agentGuardWriteSettings($root . '/.claude/settings.json', [$kind => ['Read(./.env)'], 'allow' => [$blanket]]);

    try {
        expect(agentGuardDecisionsOutsideBypass($root, $command))->toBe(agentGuardSameInEveryMode('ask', AGENT_GUARD_MODES_OUTSIDE_BYPASS));
    } finally {
        AgentGuardRun::remove($root);
    }
})->with(['Bash', 'Bash(*)'])->with(['deny', 'ask'])->with([
    'cat' => ['cat .env'],
    'git status' => ['git status'],
    'head' => ['head .env'],
    'sed' => ['sed -n 1p .env'],
    'tail' => ['tail .env'],
    'wc with a redirect' => ['wc < .env'],
]);

test('a file rule with a tool name that differs in case, in whitespace, or by a glob leaves no allow', function (string $rule): void {
    $root = AgentGuardRun::repository();
    agentGuardWriteSettings($root . '/.claude/settings.json', ['deny' => [$rule], 'allow' => ['Bash']]);

    try {
        expect(agentGuardDecisionsOutsideBypass($root, 'cat .env'))->toBe(agentGuardSameInEveryMode('ask', AGENT_GUARD_MODES_OUTSIDE_BYPASS));
    } finally {
        AgentGuardRun::remove($root);
    }
})->with([
    'a glob of the whole name' => ['*'],
    'a glob that ends the name' => ['Rea*'],
    'a glob that starts the name' => ['*ead(./.env)'],
    'a glob with a question mark' => ['Re?d(./.env)'],
    'a glob with one letter' => ['R*'],
    'a leading space and lower case' => [' read(./.env)'],
    'a set the hook does not expand' => ['Re[a]d(./.env)'],
    'a space before the specifier' => ['READ (./.env)'],
    'upper case' => ['READ(./.env)'],
]);

test('a deny rule of a tool that is no file tool leaves a plain read allowed', function (string $rule): void {
    $root = AgentGuardRun::repository();
    agentGuardWriteSettings($root . '/.claude/settings.json', ['deny' => [$rule], 'allow' => ['Bash']]);

    try {
        expect(agentGuardDecisionsOutsideBypass($root, 'git status'))->toEqual([
            '' => 'ask',
            'acceptEdits' => 'allow',
            'auto' => 'ask',
            'default' => 'allow',
            'dontAsk' => 'allow',
            'plan' => 'allow',
            'unknown' => 'ask',
        ]);
    } finally {
        AgentGuardRun::remove($root);
    }
})->with([
    'a glob over the tools of a server' => ['mcp__server__*'],
    'a search tool' => ['Grep'],
    'a web tool' => ['WebFetch(domain:example.test)'],
]);

test('a permissions key the hook does not model, in any settings file the hook reads, leaves no allow', function (string $file, string $key): void {
    $root = AgentGuardRun::repository();
    agentGuardWriteSettings($root . '/.claude/settings.json', ['allow' => ['Bash']]);
    $path = $file === 'user' ? dirname($root) . '/home/.claude/settings.json' : $root . '/.claude/' . $file;
    $existing = $file === 'settings.json' ? ['allow' => ['Bash']] : [];

    try {
        agentGuardWriteSettings($path, [...$existing, $key => true]);

        expect(agentGuardDecisionsOutsideBypass($root, 'git status'))->toBe(agentGuardSameInEveryMode('ask', AGENT_GUARD_MODES_OUTSIDE_BYPASS))
            ->and(agentGuardDecisionAt($root, $root, cwd: null, command: 'git status', mode: 'bypassPermissions'))->toBe('ask');
    } finally {
        AgentGuardRun::remove($root);
    }
})->with([
    'the local settings' => ['settings.local.json'],
    'the project settings' => ['settings.json'],
    'the user settings' => ['user'],
])->with([
    'a key that does not exist yet' => ['aKeyOfALaterRelease'],
    'blockReadsOutsideWorkingDirectories' => ['blockReadsOutsideWorkingDirectories'],
    'disableBypassPermissionsMode' => ['disableBypassPermissionsMode'],
]);

test('a permissions value that is no object leaves no allow', function (): void {
    $root = AgentGuardRun::repository();
    agentGuardWriteSettings($root . '/.claude/settings.json', ['allow' => ['Bash']]);
    installerWriteFile($root . '/.claude/settings.local.json', '{"permissions":"all"}');

    try {
        expect(agentGuardDecisionsOutsideBypass($root, 'git status'))->toBe(agentGuardSameInEveryMode('ask', AGENT_GUARD_MODES_OUTSIDE_BYPASS));
    } finally {
        AgentGuardRun::remove($root);
    }
});

test('the modelled permissions keys and plain Bash rules still give allow for a plain read', function (): void {
    $root = AgentGuardRun::repository();
    agentGuardWriteSettings($root . '/.claude/settings.json', [
        'allow' => ['Bash(git status:*)', 'Bash(ls:*)'],
        'defaultMode' => 'plan',
        'additionalDirectories' => ['../shared'],
        'deny' => ['Bash(curl:*)'],
        'ask' => ['Bash(gh pr merge:*)'],
    ]);

    try {
        $decisions = [];

        foreach (['git status', 'ls', 'git push origin x', 'curl x', 'gh pr merge 1'] as $command) {
            $decisions[$command] = agentGuardDecisionAt($root, $root, cwd: null, command: $command, mode: 'default');
        }

        expect($decisions)->toBe(['git status' => 'allow', 'ls' => 'allow', 'git push origin x' => 'ask', 'curl x' => 'deny', 'gh pr merge 1' => 'ask']);
    } finally {
        AgentGuardRun::remove($root);
    }
});

test(
    'the hook reads the drop-in files of the managed settings directory',
    function (string $dropIn, string $content, string $command, string $expected): void {
        $root = AgentGuardRun::repository();
        $managed = agentGuardManagedCopy($root);
        agentGuardWriteSettings($root . '/.claude/settings.json', ['allow' => ['Bash']]);
        installerWriteFile($managed['directory'] . '/managed-settings.d/' . $dropIn, $content);

        try {
            expect(agentGuardDecisionAt($root, $root, cwd: null, command: $command, mode: 'default', script: $managed['script']))->toBe($expected);
        } finally {
            AgentGuardRun::remove($root);
        }
    },
)->with([
    'a Bash deny rule' => ['20-deny.json', '{"permissions":{"deny":["Bash(curl:*)"]}}', 'curl x', 'deny'],
    'a drop-in file with no rule' => ['50-empty.json', '{}', 'git status', 'allow'],
    'a file that is no JSON object' => ['40-bad.json', 'not json', 'git status', 'ask'],
    'an unmodelled key' => ['30-key.json', '{"permissions":{"blockReadsOutsideWorkingDirectories":true}}', 'git status', 'ask'],
    'a Read deny rule' => ['10-files.json', '{"permissions":{"deny":["Read(./.env)"]}}', 'cat .env', 'ask'],
    'a Read glob deny rule' => ['10-files.json', '{"permissions":{"deny":["Rea*"]}}', 'cat .env', 'ask'],
]);

test(
    'a top-level settings key outside the closed list leaves no allow in any mode, bypassPermissions included',
    function (string $file, string $key): void {
        $root = AgentGuardRun::repository();
        $managed = agentGuardManagedCopy($root);
        agentGuardWriteSettings($root . '/.claude/settings.json', ['allow' => ['Bash(git status:*)', 'Bash(jq:*)']]);
        $path = match ($file) {
            'managed' => $managed['directory'] . '/managed-settings.json',
            'drop-in' => $managed['directory'] . '/managed-settings.d/10-key.json',
            'user' => dirname($root) . '/home/.claude/settings.json',
            default => $root . '/.claude/' . $file,
        };
    
        try {
            agentGuardWriteSettingsDocument($path, [$key => true]);
            $decisions = [];
    
            foreach ([...AGENT_GUARD_MODES_OUTSIDE_BYPASS, 'bypassPermissions'] as $mode) {
                $decisions[$mode] = [
                    agentGuardDecisionAt($root, $root, cwd: null, command: 'git status', mode: $mode, script: $managed['script']),
                    agentGuardDecisionAt($root, $root, cwd: null, command: 'jq -n x', mode: $mode, script: $managed['script']),
                ];
            }
    
            expect($decisions)->toBe(array_fill_keys([...AGENT_GUARD_MODES_OUTSIDE_BYPASS, 'bypassPermissions'], ['ask', 'ask']));
        } finally {
            AgentGuardRun::remove($root);
        }
    },
)->with([
    'a managed drop-in file' => ['drop-in'],
    'the managed settings' => ['managed'],
    'the project settings' => ['settings.local.json'],
    'the user settings' => ['user'],
])->with([
    'a key of a later release' => ['aKeyOfALaterRelease'],
    'allowManagedHooksOnly' => ['allowManagedHooksOnly'],
    'allowManagedPermissionRulesOnly' => ['allowManagedPermissionRulesOnly'],
]);

test('the top-level keys of the closed list leave allow in place', function (): void {
    $root = AgentGuardRun::repository();
    agentGuardWriteSettingsDocument($root . '/.claude/settings.json', [
        '$schema' => 'https://example.test/schema.json',
        'model' => 'm',
        'env' => ['A' => 'b'],
        'hooks' => [],
        'language' => 'en',
        'permissions' => ['allow' => ['Bash(git status:*)']],
    ]);

    try {
        expect(agentGuardDecisionAt($root, $root, cwd: null, command: 'git status', mode: 'default'))->toBe('allow')
            ->and(agentGuardDecisionAt($root, $root, cwd: null, command: 'git status', mode: 'bypassPermissions'))->toBe('allow');
    } finally {
        AgentGuardRun::remove($root);
    }
});

test('a rule list that is no array of strings leaves no allow', function (array $permissions): void {
    $root = AgentGuardRun::repository();
    agentGuardWriteSettings($root . '/.claude/settings.json', $permissions);

    try {
        expect(agentGuardDecisionAt($root, $root, cwd: null, command: 'git status', mode: 'default'))->toBe('ask')
            ->and(agentGuardDecisionAt($root, $root, cwd: null, command: 'git status', mode: 'bypassPermissions'))->toBe('ask');
    } finally {
        AgentGuardRun::remove($root);
    }
})->with([
    'a deny list with an object' => [['allow' => ['Bash'], 'deny' => [['x' => 1]]]],
    'an allow list that is an object' => [['allow' => ['a' => 'Bash']]],
    'an allow list that is a string' => [['allow' => 'Bash']],
    'an allow list with a number' => [['allow' => ['Bash', 1]]],
    'an ask list that is a string' => [['allow' => ['Bash'], 'ask' => 'Read(x)']],
]);

test(
    'a deny or ask rule that may name Bash in a form the hook does not support makes the hook ask in every mode',
    function (string $kind, string $rule): void {
        $root = AgentGuardRun::repository();
        agentGuardWriteSettings($root . '/.claude/settings.json', [$kind => [$rule], 'allow' => ['Bash']]);
    
        try {
            $modes = [...AGENT_GUARD_MODES_OUTSIDE_BYPASS, 'bypassPermissions'];
    
            expect(agentGuardDecisionsByMode($root, 'leonardo', 'cat .env', $modes))->toBe(agentGuardSameInEveryMode('ask', $modes));
        } finally {
            AgentGuardRun::remove($root);
        }
    },
)->with(['deny', 'ask'])->with([
    'a brace in the name' => ['B{a}sh(cat:*)'],
    'a glob in the name' => ['B*(cat:*)'],
    'a glob of the whole name' => ['*(cat:*)'],
    'a leading space' => [' Bash(cat:*)'],
    'a question mark in the name' => ['Bas?(cat:*)'],
    'a set in the name' => ['Ba[s]h(cat:*)'],
    'a space before the specifier' => ['Bash (cat:*)'],
    'a specifier that is not closed' => ['Bash(cat:*'],
    'a trailing space' => ['Bash '],
    'a zero-width character in the name' => ["B\u{200B}ash(cat:*)"],
    'lower case' => ['bash(cat:*)'],
    'upper case' => ['BASH(cat:*)'],
]);

test('the exact Bash deny rule still denies, and a rule of another tool leaves a read allowed', function (): void {
    $root = AgentGuardRun::repository();
    agentGuardWriteSettings($root . '/.claude/settings.json', ['deny' => ['Bash(cat:*)'], 'allow' => ['Bash']]);

    try {
        expect(agentGuardDecisionAt($root, $root, cwd: null, command: 'cat x'))->toBe('deny');

        agentGuardWriteSettings($root . '/.claude/settings.json', [
            'allow' => ['Bash'],
            'deny' => ['mcp__x__*', 'WebFetch(domain:example.test)', 'Agent(Explore)'],
        ]);

        expect(agentGuardDecisionAt($root, $root, cwd: null, command: 'git status'))->toBe('allow');
    } finally {
        AgentGuardRun::remove($root);
    }
});

test(
    'a session in a linked worktree takes the rules of the local file of the main checkout',
    function (string $rule, string $command, string $mode, string $expected): void {
        $root = AgentGuardRun::repository();
        $linked = dirname($root) . '/linked';
        AgentGuardRun::git($root, 'worktree', 'add', '-q', '-b', 'linked', $linked);
        installerWriteFile(dirname($root) . '/home/.claude/settings.json', '{"permissions":{"allow":["Bash"]}}');
        agentGuardWriteSettings($root . '/.claude/settings.local.json', ['deny' => [$rule]]);
    
        try {
            expect(agentGuardDecisionAt($root, $linked, $linked, $command, $mode))->toBe($expected);
        } finally {
            AgentGuardRun::remove($root);
        }
    },
)->with([
    'a Bash deny rule' => ['Bash(cat:*)', 'cat .env', 'default', 'deny'],
    'a Bash deny rule in bypassPermissions' => ['Bash(cat:*)', 'cat .env', 'bypassPermissions', 'deny'],
    'a Read deny rule in acceptEdits' => ['Read(./.env)', 'cat .env', 'acceptEdits', 'ask'],
    'a Read deny rule in bypassPermissions' => ['Read(./.env)', 'cat .env', 'bypassPermissions', 'ask'],
    'a Read deny rule in default' => ['Read(./.env)', 'cat .env', 'default', 'ask'],
    'a Read deny rule in dontAsk' => ['Read(./.env)', 'cat .env', 'dontAsk', 'ask'],
    'a Read deny rule in plan' => ['Read(./.env)', 'cat .env', 'plan', 'ask'],
    'a rule that names another program' => ['Bash(curl:*)', 'git status', 'default', 'allow'],
]);

test('of the files of the main checkout a linked worktree session reads the allow rules only from the local file', function (): void {
    $root = AgentGuardRun::repository();
    $linked = dirname($root) . '/linked';
    AgentGuardRun::git($root, 'worktree', 'add', '-q', '-b', 'linked', $linked);
    agentGuardWriteSettings($root . '/.claude/settings.json', ['allow' => ['Bash(git status:*)'], 'deny' => ['Bash(curl:*)']]);

    try {
        expect(agentGuardDecisionAt($root, $linked, $linked, 'git status'))->toBe('ask')
            ->and(agentGuardDecisionAt($root, $linked, $linked, 'curl x'))->toBe('deny');

        agentGuardWriteSettings($root . '/.claude/settings.local.json', ['allow' => ['Bash(git status:*)']]);

        expect(agentGuardDecisionAt($root, $linked, $linked, 'git status'))->toBe('allow');
    } finally {
        AgentGuardRun::remove($root);
    }
});

test(
    'a session in the project root or below it gets allow, and a session anywhere else gets no allow',
    function (string $mode, string $where, string $expected): void {
        $root = AgentGuardRun::repository();
        $base = dirname($root);
        installerEnsureDirectory($root . '/sub');
        installerEnsureDirectory($base . '/outside');
        AgentGuardRun::git($root, 'worktree', 'add', '-q', '-b', 'linked', $base . '/linked');
        agentGuardWriteSettings($root . '/.claude/settings.json', ['allow' => ['Bash']]);
        $cwd = match ($where) {
            'the root' => $root,
            'a subdirectory' => $root . '/sub',
            'outside' => $base . '/outside',
            'a linked worktree' => $base . '/linked',
            'a missing directory' => $base . '/missing',
            'a relative directory' => 'sub',
            default => '',
        };
    
        try {
            expect(agentGuardDecisionAt($root, $root, $cwd, 'git status', $mode))->toBe($expected);
        } finally {
            AgentGuardRun::remove($root);
        }
    },
)->with(['default', 'plan', 'bypassPermissions'])->with([
    'a linked worktree' => ['a linked worktree', 'ask'],
    'a missing directory' => ['a missing directory', 'ask'],
    'an empty directory' => ['an empty directory', 'ask'],
    'a relative directory' => ['a relative directory', 'ask'],
    'a subdirectory' => ['a subdirectory', 'allow'],
    'outside' => ['outside', 'ask'],
    'the root' => ['the root', 'allow'],
]);

test('a working directory that is no string leaves no allow, and an input without one takes the directory of the hook', function (): void {
    $root = AgentGuardRun::repository();
    installerEnsureDirectory($root . '/sub');
    installerEnsureDirectory(dirname($root) . '/outside');
    agentGuardWriteSettings($root . '/.claude/settings.json', ['allow' => ['Bash']]);
    $input = json_decode(agentGuardHookInput('leonardo'), associative: true, flags: JSON_THROW_ON_ERROR);

    try {
        $decide = static fn (string $directory, array $document): string => AgentGuardDecision::fromHookOutput(
            AgentGuardRun::run($directory, ['hook'], json_encode($document, JSON_THROW_ON_ERROR), ['CLAUDE_PROJECT_DIR' => $root])->getOutput(),
        )->permissionDecision;

        expect($decide($root, [...$input, 'cwd' => 7]))->toBe('ask')
            ->and($decide($root . '/sub', $input))->toBe('allow')
            ->and($decide(dirname($root) . '/outside', $input))->toBe('ask');
    } finally {
        AgentGuardRun::remove($root);
    }
});

test('the project files of the directory the session moved to are read', function (): void {
    $root = AgentGuardRun::repository();
    $outside = dirname($root) . '/outside';
    agentGuardWriteSettings($root . '/.claude/settings.json', ['allow' => ['Bash']]);
    agentGuardWriteSettings($outside . '/.claude/settings.json', ['deny' => ['Bash(curl:*)']]);

    try {
        expect(agentGuardDecisionAt($root, $root, $outside, 'curl x'))->toBe('deny')
            ->and(agentGuardDecisionAt($root, $root, $outside, 'git status'))->toBe('ask');
    } finally {
        AgentGuardRun::remove($root);
    }
});
