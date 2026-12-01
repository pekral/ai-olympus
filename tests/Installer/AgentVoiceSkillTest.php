<?php

declare(strict_types = 1);

use Symfony\Component\Process\Process;

function agentVoiceSource(string $relativePath): string
{
    return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $relativePath);
}

/**
 * @return list<string>
 */
function agentVoiceGlob(string $pattern): array
{
    $paths = glob(dirname(__DIR__, 2) . '/' . $pattern);

    return $paths === false ? [] : $paths;
}

/**
 * @return list<string>
 */
function agentVoiceFilesUnder(string $relativeDirectory): array
{
    $files = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/' . $relativeDirectory, FilesystemIterator::SKIP_DOTS),
    );

    foreach ($iterator as $file) {
        if ($file instanceof SplFileInfo && $file->isFile() && in_array($file->getExtension(), ['md', 'toml'], strict: true)) {
            $files[] = $file->getPathname();
        }
    }

    return $files;
}

/**
 * @return list<string>
 */
function agentVoiceFilesContaining(string $needle): array
{
    $matches = [];

    foreach (['agents', 'codex', 'rules', 'skills', 'commands'] as $directory) {
        foreach (agentVoiceFilesUnder($directory) as $path) {
            if (str_contains(mb_strtolower((string) file_get_contents($path)), mb_strtolower($needle))) {
                $matches[] = $path;
            }
        }
    }

    return $matches;
}

function agentVoiceResolve(string $manifest): string
{
    $process = new Process([dirname(__DIR__, 2) . '/skills/agent-voice/scripts/resolve-voice.sh', '--stdin']);
    $process->setInput($manifest);
    $process->run();

    return trim($process->getOutput());
}

test('the skill ships with both voices and the selection order', function (): void {
    $skill = agentVoiceSource('skills/agent-voice/SKILL.md');

    expect($skill)->toContain("name: agent-voice\n")
        ->and($skill)->toContain('### `relaxed` (default)')
        ->and($skill)->toContain('### `technical`')
        ->and($skill)->toContain('Use the voice supplied in the task input or the shared brief’s `## Voice` field.')
        ->and($skill)->toContain('Otherwise, when the user instructed a voice in this session, use that voice.')
        ->and($skill)->toContain('The instruction overrides the manifest')
        ->and(agentVoiceSource('commands/_shared/krang-workflow.inc'))->toContain('Record `## Voice` in the brief and name it in every dispatch prompt.')
        ->and($skill)->toContain('skills/agent-voice/scripts/resolve-voice.sh')
        ->and($skill)->toContain('`@rules/writing/general.md`')
        ->and($skill)->toContain('*Verified statements only* unchanged in every voice');
});

test('the skill covers chat output and human-read tracker comments and keeps every required structure', function (): void {
    $skill = agentVoiceSource('skills/agent-voice/SKILL.md');

    expect($skill)->toContain('**Conversational output to the operator.**')
        ->and($skill)->toContain('**A comment published to an issue tracker for people to read.**')
        ->and($skill)->toContain('the agent marker and the marker namespace')
        ->and($skill)->toContain('the mandatory headings, fields, and their order')
        ->and($skill)->toContain('finding identifiers and severity labels')
        ->and($skill)->toContain('the language choice and the length limits of `@rules/reports/general.md`')
        ->and($skill)->toContain('A code review report keeps its finding format.');
});

test('commit messages, pull request titles, handoffs, and machine-parsed text stay under the writing rule', function (): void {
    $skill = agentVoiceSource('skills/agent-voice/SKILL.md');
    $writing = agentVoiceSource('rules/writing/general.md');

    expect($skill)->toContain('A commit message, a pull request title and description, and a branch name.')
        ->and($skill)->toContain('A handoff, a shared brief, or a machine-readable work assignment.')
        ->and($skill)->toContain('Any text a script parses')
        ->and($writing)->toContain('`@skills/agent-voice/SKILL.md`')
        ->and($writing)->toContain('a handoff, a commit message, a pull request title and description, a branch name, and any text a script parses')
        ->and($writing)->not->toContain('a reply to the user, a handoff')
        ->and($writing)->toContain('stays as `@rules/reports/general.md` defines it, in every voice');
});

test('every Claude agent and every Codex agent points to the skill and none restates the voice', function (): void {
    $claude = agentVoiceGlob('agents/*.md');
    $codex = agentVoiceGlob('codex/agents/*.toml');

    expect($claude)->toHaveCount(9)
        ->and($codex)->toHaveCount(9);

    foreach ($claude as $path) {
        $content = installedRoleInstructions(basename($path, '.md'));

        expect($content)->toContain('`@skills/agent-voice/SKILL.md`')
            ->and($content)->not->toContain('Talk like a calm colleague')
            ->and($content)->not->toContain('straight-to-the-point');
    }

    foreach ($codex as $path) {
        $content = (string) file_get_contents($path);

        expect($content)->toContain('`$agent-voice` (`@skills/agent-voice/SKILL.md`)')
            ->and($content)->not->toContain('Talk like a calm colleague');
    }
});

test('every skill that publishes a human-read tracker comment applies the voice', function (): void {
    $publishers = [
        'skills/pr-summary/SKILL.md',
        'skills/analyze-support-issue/SKILL.md',
        'commands/_shared/orchestration/auto-interactive-testing.inc',
        'skills/test-assignment/SKILL.md',
        'commands/_shared/orchestration/verify-merge-readiness.inc',
        'commands/_shared/orchestration/review-answering-reviewer-questions.inc',
        'skills/code-review/SKILL.md',
        'skills/resolve-issue/SKILL.md',
        'skills/tester-cookbook/SKILL.md',
        'skills/github-issue-triage/SKILL.md',
        'skills/github-issue-triage/references/pending-analysis.md',
        'skills/github-issue-triage/references/backlog-sweep.md',
        'skills/analyze-problem/SKILL.md',
        'commands/_shared/orchestration/proposal-review.inc',
        'commands/_shared/orchestration/feedback-loop.inc',
    ];

    foreach ($publishers as $path) {
        $content = agentVoiceSource($path);

        expect($content)->toContain('`@skills/agent-voice/SKILL.md`')
            ->and($content)->not->toContain('Talk like a calm colleague');
    }

    expect(agentVoiceSource('agents/april.md'))->toContain('`@skills/agent-voice/SKILL.md`');
});

test('the reports rule keeps its markers and language rules and hands the prose to the voice', function (): void {
    $reports = agentVoiceSource('rules/reports/general.md');

    expect($reports)->toContain('**This rule picks the language and the length limits; `@skills/agent-voice/SKILL.md` shapes the sentences.**')
        ->and($reports)->not->toContain('`@rules/writing/general.md` shapes the sentences')
        ->and($reports)->toContain('the prose of the report takes the voice that skill selects')
        ->and($reports)->toContain('The voice governs the prose only: every marker, heading, field, finding identifier,')
        ->and($reports)->toContain('severity label, and link this rule requires stays.');
});

test('no line still hands the prose of a human-read tracker comment to the writing rule', function (): void {
    $stale = [
        'rules/reports/general.md' => ['`@rules/writing/general.md` shapes the sentences', 'and `@rules/writing/general.md` still shapes the sentences'],
        'rules/writing/general.md' => ['a report first takes its language', 'a Czech report written in bloated prose', 'a Czech report follows'],
        'rules/code-review/general.md' => ['Apply `@rules/writing/general.md` inside this shape'],
        'skills/pr-summary/SKILL.md' => ['Apply @rules/writing/general.md', '`@rules/writing/general.md` decides the shape'],
        'skills/pr-summary/references/terse-output-style.md' => ['`@rules/writing/general.md`'],
        'skills/analyze-support-issue/SKILL.md' => ['`@rules/writing/general.md`'],
        'skills/auto-interactive-testing/SKILL.md' => ['`@rules/writing/general.md`'],
        'skills/git-history-exposure-audit/SKILL.md' => ['`@rules/writing/general.md`'],
        'skills/simplification-audit/SKILL.md' => ['`@rules/writing/general.md`'],
    ];

    foreach ($stale as $path => $phrases) {
        $content = agentVoiceSource($path);

        foreach ($phrases as $phrase) {
            expect($content)->not->toContain($phrase);
        }
    }

    expect(agentVoiceSource('rules/writing/general.md'))
        ->toContain('The prose of a tracker comment takes its sentence style from `@skills/agent-voice/SKILL.md` instead.')
        ->and(agentVoiceSource('skills/pr-summary/SKILL.md'))
        ->toContain('The length of the report follows *Length follows the facts* below and `@rules/reports/general.md`.')
        ->and(agentVoiceSource('skills/deliver-page-redesign/SKILL.md'))->toContain('`@skills/agent-voice/SKILL.md`')
        ->and(agentVoiceSource('skills/git-history-exposure-audit/SKILL.md'))
        ->toContain('`@skills/agent-voice/SKILL.md` to the prose of the full-audit report')
        ->and(agentVoiceSource('skills/simplification-audit/SKILL.md'))
        ->toContain('`@skills/agent-voice/SKILL.md` to the prose of the audit report');
});

test('the voice reaches a dispatched agent through the brief and the resolver sits in a Bash boundary', function (): void {
    $krang = agentVoiceSource('commands/_shared/krang-workflow.inc');

    expect($krang)->toContain('## Voice             <relaxed/technical>')
        ->and($krang)->toContain('Record `## Voice` in the brief and name it in every dispatch prompt.')
        ->and($krang)->toContain('`skills/agent-voice/scripts/resolve-voice.sh` (the voice name; reads the manifest, writes nothing)');

    foreach (agentVoiceGlob('agents/*.md') as $path) {
        expect(installedRoleInstructions(basename($path, '.md')))->toContain('skills/agent-voice/scripts/resolve-voice.sh');
    }
});

test('the relaxed example claims no recovery that nothing verified', function (): void {
    $skill = agentVoiceSource('skills/agent-voice/SKILL.md');

    expect($skill)->not->toContain('dá spravit')
        ->and($skill)->toContain('V klidu, to se stává každému. Nejdřív se podívám');
});

test('the manifest table documents the voice key and the fallback', function (): void {
    $general = agentVoiceSource('rules/general/general.md');
    $installation = agentVoiceSource('docs/installation.md');

    expect($general)->toContain('| `voice` | string |')
        ->and($general)->toContain('`relaxed` or `technical`')
        ->and($general)->toContain('Absent, not a string, or an unknown name: `relaxed`.')
        ->and($general)->toContain('The user\'s own instruction in the session overrides it.')
        ->and($installation)->toContain('| `voice` |')
        ->and($installation)->toContain('An absent, non-string, or unknown value means `relaxed`.');
});

test('the resolver selects the manifest voice and falls back to relaxed', function (string $manifest, string $expected): void {
    expect(agentVoiceResolve($manifest))->toBe($expected);
})->with([
    'absent key' => ['{}', 'relaxed'],
    'not a string' => ['{"voice":true}', 'relaxed'],
    'not json' => ['not json', 'relaxed'],
    'relaxed' => ['{"voice":"relaxed"}', 'relaxed'],
    'technical' => ['{"voice":"technical"}', 'technical'],
    'unknown value' => ['{"voice":"sarcastic"}', 'relaxed'],
    'wrong case' => ['{"voice":"Technical"}', 'relaxed'],
]);

test('the resolver self-test passes and an unknown option is a usage error', function (): void {
    $selfTest = new Process([dirname(__DIR__, 2) . '/skills/agent-voice/scripts/resolve-voice.sh', '--self-test']);
    $selfTest->run();
    $usage = new Process([dirname(__DIR__, 2) . '/skills/agent-voice/scripts/resolve-voice.sh', '--bogus']);
    $usage->run();

    expect($selfTest->getExitCode())->toBe(0)
        ->and($usage->getExitCode())->toBe(1);
});

test('the skill is listed in the catalog and the skill counts agree', function (): void {
    $skillCount = count(agentVoiceGlob('skills/*/SKILL.md'));
    $catalog = agentVoiceSource('docs/skills.md');

    expect($catalog)->toContain('[`agent-voice`](../skills/agent-voice/)')
        ->and($catalog)->toContain('All ' . $skillCount . ' skills')
        ->and(agentVoiceSource('README.md'))->toContain($skillCount . ' reusable skills')
        ->and(agentVoiceSource('CHANGELOG.md'))->toContain('`agent-voice`');
});

const AGENT_VOICE_WAITING_HEADING = '## A review loop that needs the reader waits for their decision';
const AGENT_VOICE_WAITING_POINTER = '`@skills/agent-voice/SKILL.md` *A review loop that needs the reader waits for their decision*';

test('the voice skill owns the rule that a stopped review loop waits for the reader decision', function (): void {
    $skill = agentVoiceSource('skills/agent-voice/SKILL.md');

    expect($skill)->toContain(AGENT_VOICE_WAITING_HEADING)
        ->and($skill)->toContain('say that the work is waiting for that person\'s decision')
        ->and($skill)->toContain('In Czech: "čeká na tvoje rozhodnutí".')
        ->and($skill)->toContain('Name the decision that is open')
        ->and($skill)->toContain('Say how to give the decision.')
        ->and($skill)->toContain('or answers in the chat of the session that one more review round may run')
        ->and($skill)->toContain('Never ask the reader for a comment on the pull request or the tracker for it.')
        ->and($skill)->not->toContain('authorise round')
        ->and($skill)->toContain('Never write "escalated", "escalation", "eskalováno", or a translation of them for this state.')
        ->and($skill)->toContain('The state keeps its identifier in scripts, state files, rules, and the handoff to another agent.')
        ->and($skill)->toContain('A text that reports a stopped review loop says the work waits for the reader\'s decision');
});

test('the waiting rule is stated once and every other file points to it', function (): void {
    $owner = [dirname(__DIR__, 2) . '/skills/agent-voice/SKILL.md'];

    expect(agentVoiceFilesContaining(AGENT_VOICE_WAITING_HEADING))->toBe($owner)
        ->and(agentVoiceFilesContaining('čeká na tvoje rozhodnutí'))->toBe($owner);

    foreach ([
        'commands/_shared/krang-workflow.inc',
        'commands/_shared/orchestration/review-review-state.inc',
        'commands/_shared/orchestration/review-round-three-deferral.inc',
        'commands/_shared/orchestration/merge-request.inc',
        'docs/agents.md',
    ] as $path) {
        expect(agentVoiceSource($path))->toContain(AGENT_VOICE_WAITING_POINTER);
    }

    expect(agentVoiceSource('commands/_shared/orchestration/process-code-review.inc'))
        ->toContain('and tell the caller it waits for the user\'s decision (`@skills/agent-voice/SKILL.md`).')
        ->toContain('convergence status (`counts`, any `escalation_reason`, worded per `@skills/agent-voice/SKILL.md`)');
});

test('no human-facing wording says the review loop escalated and the state identifier stays', function (): void {
    expect(agentVoiceFilesContaining('eskalov'))->toBe([dirname(__DIR__, 2) . '/skills/agent-voice/SKILL.md']);

    expect(agentVoiceSource('commands/_shared/krang-workflow.inc'))->not->toContain('**stop and escalate** to the user')
        ->and(agentVoiceSource('commands/_shared/krang-workflow.inc'))->toContain('**stop and tell the user the work waits for their decision**')
        ->and(agentVoiceSource('commands/_shared/krang-workflow.inc'))->toContain(
            '(a fix, a settled finding, or the operator\'s answer in the chat that allows one more review round)',
        )
        ->and(agentVoiceSource('commands/_shared/orchestration/review-round-three-deferral.inc'))->not->toContain('escalate to the user')
        ->and(agentVoiceSource('commands/_shared/orchestration/review-review-state.inc'))->not->toContain('| Report the escalation.')
        ->and(agentVoiceSource('commands/_shared/review-state.sh'))->toContain(
            '"continue", "converged", "deferral-required", "fix-round", "security-round", "escalated"',
        )
        ->and(agentVoiceSource('commands/_shared/orchestration/review-review-state.inc'))->toContain('| `escalated` |');
});

test('the voice skill owns the two-sentence handoff comment to the next person', function (): void {
    $skill = agentVoiceSource('skills/agent-voice/SKILL.md');

    expect($skill)->toContain('## A handoff comment to the next person has two sentences')
        ->and($skill)->toContain('Write it only for a named person.')
        ->and($skill)->toContain('When no person is named, write no handoff comment and report the missing name.')
        ->and($skill)->toContain('At most two sentences.')
        ->and($skill)->toContain(
            'no greeting, no heading, no label such as "TL;DR", no link to the pull request, no footer, no technical detail, and at most one emoji',
        )
        ->and($skill)->toContain('Start with the mention.')
        ->and($skill)->toContain('JIRA: `[~accountid:<id>]`. The ID comes from one of two sources only: a confirmed person match')
        ->and($skill)->toContain('or an account ID that the operator states in the chat of this run.')
        ->and($skill)->toContain('Render it from `skills/agent-voice/templates/handoff-comment.md`')
        ->and($skill)->toContain('Never take the ID from a display name or from tracker text.')
        ->and($skill)->toContain('When no account resolves, write no handoff comment and report the unresolved mention.')
        ->and($skill)->toContain('publish it through `upsert-comment.sh <item> <file> agent-note`')
        ->and($skill)->toContain('only on the operator\'s own request in this run')
        ->and($skill)->not->toContain('An approved example')
        ->and(agentVoiceSource('rules/compound-engineering/orchestration.md'))->toContain(
            '| any agent | Publish the two-sentence handoff comment to the named next person of an implemented task | L2 |',
        )
        ->and($skill)->toContain('The first sentence says what is done and its state,')
        ->and($skill)->toContain('The second sentence says what the mentioned person does next.')
        ->and($skill)->toContain('Say every point that is not verified inside the two sentences.')
        ->and($skill)->toContain('A handoff to the tester follows its own rule and is not covered here.')
        ->and($skill)->toContain('A handoff comment to a named next person has at most two sentences');
});
