<?php

declare(strict_types = 1);

use Pekral\AiOlympus\Installer;

function publishInLastRoundSection(): string
{
    $rule = packageSource('rules/code-review/publishing-cases.md');
    $start = strpos($rule, '## The last round publishes in its own run');

    expect($start)->not->toBeFalse();

    return substr($rule, (int) $start);
}

test('one rule owns the three conditions of a publish in the last round (issue #606)', function (): void {
    $section = publishInLastRoundSection();

    expect($section)
        ->toContain('April publishes the verified result of the last round.')
        ->toContain('1. **The round converged.**')
        ->toContain('2. **Required evidence is complete for this head.**')
        ->toContain('3. **The head has not moved.**');
    expect($section)->not->toContain('round views: none');

    $isInstruction = static fn (string $path): bool => preg_match('#^(rules|skills|agents|commands|codex)/#', $path) === 1;
    $corpus = implode("\n", array_filter(packageTextFiles(), $isInstruction, ARRAY_FILTER_USE_KEY));

    expect(substr_count($corpus, '**The round converged.**'))->toBe(1)
        ->and(substr_count($corpus, '**The head has not moved.**'))->toBe(1)
        ->and(substr_count($corpus, '## The last round publishes in its own run'))->toBe(1);
});

test('unverified required checks withhold a clean publication', function (): void {
    expect(publishInLastRoundSection())
        ->toContain('precludes publication of a clean verdict.')
        ->toContain('A review-only report uses its separately authorized completed round.');
});

test('the tracker payload cannot close the Gathered context fence (issue #606, review round 2)', function (): void {
    expect(packageSource('commands/_shared/krang-workflow.inc'))
        ->toContain(
            'with a fence longer than every backtick run in the payload, so no line of the payload closes it;'
                . ' `## Gathered context` ends only at your own closing fence',
        );
});

test('a same-head reassessment uses the new round and assignment without discarding history', function (): void {
    $leonardo = packageSource('agents/leonardo.md');
    $workflow = packageSource('commands/_shared/krang-workflow.inc');

    expect($leonardo)->toContain(
        'PR, base, head, dispatch round key and captured assignment fingerprint',
        'Keep older rounds at the same head as history.',
    );
    expect($workflow)->toContain('A same-head reassessment uses a new dispatch round key')
        ->toContain('Pass that binding to April when publishing a stored report.');
    expect(packageSource('agents/raphael.md'))
        ->toContain('Record the PR, base, head, round and assignment fingerprint from the dispatch in the report itself');
});

test('krang decides a round head is already published from GitHub and the ledger, never from the brief (issue #606, review round 2)', function (): void {
    expect(publishInLastRoundSection())
        ->toContain('It reads two pieces of evidence and never the brief:')
        ->toContain('reads the newest trusted report with `~/.local/bin/ai-review-engine trusted-report body <that file>`')
        ->toContain('its header block carries exactly one `**Reviewed revision:**` line whose value is the round head.')
        ->toContain('carries an `external-write` line of `april` whose target is the same review of this pull request (`#pullrequestreview-`)')
        ->toContain('A `### april — CR published` section of the brief is a report a person reads and never this evidence.');
    expect(packageSource('commands/_shared/krang-workflow.inc'))
        ->toContain('On an uncertain publication, verify GitHub and the audit ledger before any retry.');
    expect(packageSource('commands/_shared/orchestration/review-publication.inc'))
        ->toContain('A partially verified write is a blocker.');
});

test('April renders the technical report from verified evidence after the publication barrier', function (): void {
    $publication = packageSource('commands/_shared/orchestration/review-publication.inc');
    $reviewer = packageSource('agents/leonardo.md');
    $reporter = packageSource('agents/april.md');

    expect($publication)
        ->toContain('Dispatch April with `publish: now` and the verified publication entry.')
        ->toContain('repeat only its affected decision or review step')
        ->toContain('Use the publisher\'s record, head, decision-state, reproducer and screenshot checks unchanged.');
    expect($reviewer)->toContain('Leave rendering and publication to April.');
    expect($reporter)->toContain('## Technical CR reporting');
});

test('a review-only run resumes publication without repeating the review', function (): void {
    expect(packageSource('commands/_shared/orchestration/review-only-mode.inc'))
        ->toContain('dispatch April with `publish: now`, the same head and the stored verified evidence');
});

test('Claude Code and Codex install the same publish rule (issue #606)', function (): void {
    $root = installerCreateProjectRoot();
    $cwd = getcwd();
    $originalCwd = $cwd !== false ? $cwd : '';

    try {
        chdir($root);
        ob_start();
        $exitCode = Installer::run(['ai-olympus', 'install', '--force']);
        ob_end_clean();

        expect($exitCode)->toBe(0);

        foreach (['.claude/rules/code-review/publishing-cases.md', '.codex/rules/code-review/publishing-cases.md'] as $rule) {
            expect((string) file_get_contents($root . '/' . $rule))->toContain('## The last round publishes in its own run');
        }

        foreach (['.claude/agents/leonardo.md', '.codex/agent-instructions/leonardo.md'] as $agent) {
            expect((string) file_get_contents($root . '/' . $agent))->toContain('Leave rendering and publication to April.');
        }

        foreach (['.claude/command-support/_shared/krang-workflow.inc', '.codex/commands/_shared/krang-workflow.inc'] as $agent) {
            expect((string) file_get_contents($root . '/' . $agent))
                ->toContain('Start `leonardo` with `review phase: collect`', 'with `review phase: consolidate`');
        }

        foreach (['splinter', 'raphael', 'casey'] as $view) {
            foreach (['.claude/agents/' . $view . '.md', '.codex/agent-instructions/' . $view . '.md'] as $agent) {
                expect((string) file_get_contents($root . '/' . $agent))->toContain('.view-' . $view . '-<head SHA>');
            }
        }
    } finally {
        if ($originalCwd !== '') {
            chdir($originalCwd);
        }

        installerRemoveDirectory($root);
    }
});
