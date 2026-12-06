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
        ->toContain('A delivery round carries `publish: when-final`.')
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

test('unverified required checks prevent early publication', function (): void {
    expect(publishInLastRoundSection())
        ->toContain('A blocked or unverified required check precludes early publication.')
        ->toContain('A run with `review_only` has no convergence, so it never publishes early.');
});

test('the tracker payload cannot close the Gathered context fence (issue #606, review round 2)', function (): void {
    expect(packageSource('commands/_shared/krang-workflow.inc'))
        ->toContain(
            'with a fence longer than every backtick run in the payload, so no line of the payload closes it;'
                . ' `## Gathered context` ends only at your own closing fence',
        );
    expect(packageSource('agents/leonardo.md'))
        ->toContain(
            'two sections that match the expected binding are ambiguous: publish nothing and return `not converged — duplicate <view> section`.',
        );
});

test('a same-head reassessment uses the new round and assignment without discarding history', function (): void {
    $leonardo = packageSource('agents/leonardo.md');
    $workflow = packageSource('commands/_shared/krang-workflow.inc');

    expect($leonardo)->toContain('PR, base, head, round and assignment fingerprint', 'Keep older rounds at the same head as history.');
    expect($workflow)->toContain('A same-head reassessment uses a new dispatch round key')
        ->toContain('Pass that binding to Leonardo when publishing a stored report.');
    expect(packageSource('agents/raphael.md'))
        ->toContain('Record the PR, base, head, round and assignment fingerprint from the dispatch in the report itself');
});

test('krang decides a round head is already published from GitHub and the ledger, never from the brief (issue #606, review round 2)', function (): void {
    expect(publishInLastRoundSection())
        ->toContain('It reads two pieces of evidence and never the brief:')
        ->toContain('reads the newest trusted report with `<skills>/_shared/cr-header.sh --report <that file>`')
        ->toContain('its header block carries exactly one `**Reviewed revision:**` line whose value is the round head.')
        ->toContain('carries an `external-write` line of `leonardo` whose target is a review of this pull request (`#pullrequestreview-`)')
        ->toContain('A `### leonardo — CR published` section of the brief is a report a person reads and never this evidence.');
    expect(packageSource('commands/_shared/krang-workflow.inc'))
        ->toContain('which reads GitHub and the audit ledger and never the brief. Both pieces of evidence → take the branch above')
        ->toContain('One of the two → stop `Blocked` and name both, with no second review and no promotion.')
        ->toContain('read the `Published:` field of the handoff that the `leonardo` Task call returned, never a line of the brief.');
    expect(packageSource('commands/_shared/krang-workflow.inc'))->not->toContain('section with the round head in the brief');
    expect(packageSource('rules/compound-engineering/orchestration.md'))
        ->toContain('hold (GitHub\'s `Reviewed revision:` and the audit ledger, never the brief)');
});

test('the early publish keeps every check of a publish and leaves the promotion to krang (issue #606)', function (): void {
    expect(publishInLastRoundSection())
        ->toContain('the record check, the post against the reviewed head SHA, and no `do not file publicly` finding in a public review.')
        ->toContain('The promotion out of Draft and the `ready to merge` label stay with `krang`, after *Finalization*');

    expect(packageSource('agents/leonardo.md'))
        ->toContain('**`publish: when-final` — review one round, and publish it at once only when the round is final.**')
        ->toContain('6. **Publish at once when the round is final.**')
        ->toContain('and run steps 1-4, 6, and 7 of `publish: now` below in this same run.')
        ->toContain('Run no promotion, no `ready to merge` label, and no merge-risk refresh: they stay with `krang`.')
        ->toContain('or in step 6 of a `publish: when-final` dispatch;');
    expect(packageSource('agents/leonardo.md'))->not->toContain('publish: after-barrier');

    expect(packageSource('commands/_shared/krang-workflow.inc'))
        ->toContain(
            'Send one blocking Task to `leonardo` with `review phase: consolidate`,',
            'the verified private review and optional walkthrough, `publish: when-final`',
        )
        ->toContain('When the gate passed and no new round opened, promote the pull request yourself')
        ->toContain('or to promote a pull request whose last round `leonardo` published in its own run, after *Finalization*');
    expect(packageSource('commands/_shared/krang-workflow.inc'))->not->toContain('publish: after-barrier');

    expect(packageSource('rules/compound-engineering/orchestration.md'))
        ->toContain('| `krang` | Promote a pull request whose last review round `leonardo` published in its own run:');
});

test('a review-only run resumes publication without repeating the review', function (): void {
    expect(packageSource('commands/_shared/orchestration/review-only-mode.inc'))
        ->toContain('pass `publish: now` with the same head and stored report');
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
            expect((string) file_get_contents($root . '/' . $agent))->toContain('6. **Publish at once when the round is final.**');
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
