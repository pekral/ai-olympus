<?php

declare(strict_types = 1);

use Tests\Support\AgentGuardDecision;
use Tests\Support\AgentGuardRun;

const AGENT_GUARD_MODES_OUTSIDE_BYPASS = ['default', 'acceptEdits', 'dontAsk', 'plan', 'auto', 'unknown', ''];

/**
 * @param array<array-key, mixed> $permissions
 */
function agentGuardDeciderWriteSettings(string $path, array $permissions): void
{
    installerWriteFile($path, json_encode(['permissions' => $permissions], JSON_THROW_ON_ERROR));
}

function agentGuardDeciderDecision(string $root, string $command, string $mode): string
{
    $input = json_encode(
        ['hook_event_name' => 'PreToolUse', 'permission_mode' => $mode, 'tool_name' => 'Bash', 'agent_type' => 'leonardo', 'tool_input' => ['command' => $command]],
        JSON_THROW_ON_ERROR,
    );

    // `fromHookOutput` throws when the result carries no `permissionDecision`, so a "no decision" result fails the test.
    return AgentGuardDecision::fromHookOutput(
        AgentGuardRun::run($root, ['hook'], $input, ['CLAUDE_PROJECT_DIR' => $root])->getOutput(),
    )->permissionDecision;
}

/**
 * @return array<string, string>
 */
function agentGuardDeciderDecisions(string $root, string $command): array
{
    $decisions = [];

    foreach (AGENT_GUARD_MODES_OUTSIDE_BYPASS as $mode) {
        $decisions[$mode] = agentGuardDeciderDecision($root, $command, $mode);
    }

    return $decisions;
}

/**
 * @return array<string, string>
 */
function agentGuardDeciderSame(string $decision): array
{
    return array_fill_keys(AGENT_GUARD_MODES_OUTSIDE_BYPASS, $decision);
}

test('a blanket Bash allow rule never lets a read past a Read deny or ask rule, and the hook always gives a decision', function (
    string $blanket,
    string $kind,
    string $command,
): void {
    $root = AgentGuardRun::repository();
    agentGuardDeciderWriteSettings($root . '/.claude/settings.json', [$kind => ['Read(./.env)'], 'allow' => [$blanket]]);

    try {
        expect(agentGuardDeciderDecisions($root, $command))->toBe(agentGuardDeciderSame('ask'));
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
    agentGuardDeciderWriteSettings($root . '/.claude/settings.json', ['deny' => [$rule], 'allow' => ['Bash']]);

    try {
        expect(agentGuardDeciderDecisions($root, 'cat .env'))->toBe(agentGuardDeciderSame('ask'));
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
    agentGuardDeciderWriteSettings($root . '/.claude/settings.json', ['deny' => [$rule], 'allow' => ['Bash']]);

    try {
        expect(agentGuardDeciderDecisions($root, 'git status'))->toEqual([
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
    agentGuardDeciderWriteSettings($root . '/.claude/settings.json', ['allow' => ['Bash']]);
    $path = $file === 'user' ? dirname($root) . '/home/.claude/settings.json' : $root . '/.claude/' . $file;
    $existing = $file === 'settings.json' ? ['allow' => ['Bash']] : [];

    try {
        agentGuardDeciderWriteSettings($path, [...$existing, $key => true]);

        expect(agentGuardDeciderDecisions($root, 'git status'))->toBe(agentGuardDeciderSame('ask'))
            ->and(agentGuardDeciderDecision($root, 'git status', 'bypassPermissions'))->toBe('allow');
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
    agentGuardDeciderWriteSettings($root . '/.claude/settings.json', ['allow' => ['Bash']]);
    installerWriteFile($root . '/.claude/settings.local.json', '{"permissions":"all"}');

    try {
        expect(agentGuardDeciderDecisions($root, 'git status'))->toBe(agentGuardDeciderSame('ask'));
    } finally {
        AgentGuardRun::remove($root);
    }
});

test('the modelled permissions keys and plain Bash rules still give allow for a plain read', function (): void {
    $root = AgentGuardRun::repository();
    agentGuardDeciderWriteSettings($root . '/.claude/settings.json', [
        'allow' => ['Bash(git status:*)', 'Bash(ls:*)'],
        'defaultMode' => 'plan',
        'additionalDirectories' => ['../shared'],
        'deny' => ['Bash(curl:*)'],
        'ask' => ['Bash(gh pr merge:*)'],
    ]);

    try {
        $decisions = [];

        foreach (['git status', 'ls', 'git push origin x', 'curl x', 'gh pr merge 1'] as $command) {
            $decisions[$command] = agentGuardDeciderDecision($root, $command, 'default');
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
        $base = dirname($root);
        $managed = $base . '/managed';
        $copy = $base . '/copy';
        installerEnsureDirectory($managed . '/managed-settings.d');
        installerEnsureDirectory($copy);
        agentGuardDeciderWriteSettings($root . '/.claude/settings.json', ['allow' => ['Bash']]);
        installerWriteFile($managed . '/managed-settings.d/' . $dropIn, $content);
        $script = (string) file_get_contents(AgentGuardRun::script());
        $literal = 'MANAGED_SETTINGS_DIRS=(\'/Library/Application Support/ClaudeCode\' \'/etc/claude-code\')';
        expect(substr_count($script, $literal))->toBe(1);
        file_put_contents($copy . '/agent-guard.sh', str_replace($literal, 'MANAGED_SETTINGS_DIRS=(\'' . $managed . '\')', $script));
        copy(dirname(AgentGuardRun::script()) . '/read-manifest.sh', $copy . '/read-manifest.sh');
        $input = json_encode(
            ['hook_event_name' => 'PreToolUse', 'permission_mode' => 'default', 'tool_name' => 'Bash', 'agent_type' => 'leonardo', 'tool_input' => ['command' => $command]],
            JSON_THROW_ON_ERROR,
        );
    
        try {
            $output = AgentGuardRun::run($root, ['hook'], $input, ['CLAUDE_PROJECT_DIR' => $root], $copy . '/agent-guard.sh')->getOutput();
    
            expect(AgentGuardDecision::fromHookOutput($output)->permissionDecision)->toBe($expected);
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
