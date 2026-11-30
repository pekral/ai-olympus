<?php

declare(strict_types = 1);

use Tests\Support\AgentGuardDecision;
use Tests\Support\AgentGuardRun;

const AGENT_GUARD_MODES_READ_ONLY = ['default', 'acceptEdits', 'dontAsk', 'plan'];

const AGENT_GUARD_MODES_OUTSIDE_BYPASS = ['default', 'acceptEdits', 'dontAsk', 'plan', 'auto', 'unknown', ''];

/**
 * @param array<string, mixed> $toolInput
 */
function agentGuardHookInput(
    ?string $agentType,
    array $toolInput = ['command' => 'git status'],
    string $permissionMode = 'default',
    null|string|int $cwd = null,
): string {
    $input = ['hook_event_name' => 'PreToolUse', 'permission_mode' => $permissionMode, 'tool_name' => 'Bash', 'tool_input' => $toolInput];

    if ($cwd !== null) {
        $input['cwd'] = $cwd;
    }

    return json_encode($agentType === null ? $input : [...$input, 'agent_type' => $agentType], JSON_THROW_ON_ERROR);
}

function agentGuardHookDecision(string $root, string $input): AgentGuardDecision
{
    return AgentGuardDecision::fromHookOutput(AgentGuardRun::run($root, ['hook'], $input, ['CLAUDE_PROJECT_DIR' => $root])->getOutput());
}

/**
 * @param array<array-key, mixed> $permissions
 */
function agentGuardWriteSettings(string $path, array $permissions): void
{
    agentGuardWriteSettingsDocument($path, ['permissions' => $permissions]);
}

/**
 * @param array<string, mixed> $document
 */
function agentGuardWriteSettingsDocument(string $path, array $document): void
{
    installerWriteFile($path, json_encode($document, JSON_THROW_ON_ERROR));
}

/**
 * @param list<string> $modes
 * @return array<string, string>
 */
function agentGuardDecisionsByMode(string $root, string $role, string $command, array $modes = AGENT_GUARD_MODES_READ_ONLY): array
{
    $decisions = [];

    foreach ($modes as $mode) {
        $decisions[$mode] = agentGuardHookDecision($root, agentGuardHookInput($role, ['command' => $command], $mode))->permissionDecision;
    }

    return $decisions;
}

/**
 * @param list<string> $modes
 * @return array<string, string>
 */
function agentGuardSameInEveryMode(string $decision, array $modes = AGENT_GUARD_MODES_READ_ONLY): array
{
    return array_fill_keys($modes, $decision);
}

/**
 * The permission decision of the hook for one Bash command of a confined role. `$root` is the directory the hook runs in, `$project`
 * the project root the harness reports, and `$cwd` the working directory the hook input names (null leaves the field out).
 *
 * @param array<string, string> $environment
 */
function agentGuardDecisionAt(
    string $root,
    string $project,
    ?string $cwd,
    string $command,
    string $mode = 'default',
    ?string $script = null,
    array $environment = [],
): string {
    $input = agentGuardHookInput('leonardo', ['command' => $command], $mode, $cwd);
    $output = AgentGuardRun::run($root, ['hook'], $input, [...$environment, 'CLAUDE_PROJECT_DIR' => $project], $script)->getOutput();

    return AgentGuardDecision::fromHookOutput($output)->permissionDecision;
}

/**
 * A copy of the script whose managed settings directory is a directory of the test.
 *
 * @return array{script: string, directory: string}
 */
function agentGuardManagedCopy(string $root): array
{
    $base = dirname($root);
    $directory = $base . '/managed';
    $copy = $base . '/copy';
    installerEnsureDirectory($directory . '/managed-settings.d');
    installerEnsureDirectory($copy);
    $script = (string) file_get_contents(AgentGuardRun::script());
    $literal = 'MANAGED_SETTINGS_DIRS=(\'/Library/Application Support/ClaudeCode\' \'/etc/claude-code\')';
    expect(substr_count($script, $literal))->toBe(1);
    file_put_contents($copy . '/agent-guard.sh', str_replace($literal, 'MANAGED_SETTINGS_DIRS=(\'' . $directory . '\')', $script));
    copy(dirname(AgentGuardRun::script()) . '/read-manifest.sh', $copy . '/read-manifest.sh');

    return ['script' => $copy . '/agent-guard.sh', 'directory' => $directory];
}

/**
 * @return array<string, string>
 */
function agentGuardDecisionsOutsideBypass(string $root, string $command): array
{
    return agentGuardDecisionsByMode($root, 'leonardo', $command, AGENT_GUARD_MODES_OUTSIDE_BYPASS);
}
