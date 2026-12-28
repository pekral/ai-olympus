<?php

declare(strict_types = 1);

use Pekral\AiOlympus\Installer;

/**
 * The parts of `commands/_shared/krang-workflow.inc` that issue #607 moved into on-demand references, keyed by the
 * file that now owns each part, with the sentence that proves the part sits there.
 *
 * @return array<string, string>
 */
function onDemandKrangParts(): array
{
    return [
        'context-retrieval.inc' => '**Write the request** to `${BRIEF%.md}.context-request.json` with `jq`',
        'critical-pre-review-validation.inc' => '**Only on a final tier of `CRITICAL` run the pre-review validation**',
        'fast-run.inc' => 'You close it instead, and only in this exact shape:',
        'feedback-analysis-mode.inc' => 'It is an analysis-only run: you take no write-lock, open no pull request, and never dispatch `donatello`.',
        'hotfix-routing.inc' => 'Carry the mode and the declaring account into the `leonardo` dispatch and into the `donatello` dispatch',
        'implementation-blocked.inc' => '**stop and escalate that blocker to the user with its remediation**',
        'merge-request.inc' => '**An unmet code-review gate reported by the merge step is repairable — repair it, do not stop.**',
        'multi-source-planning.inc' => 'Each input line is `<source-slug>|<tier>|<depends-on>|<files>`.',
        'post-convergence-skip.inc' => '**Skip it exactly when all four conditions hold at once:**',
        'pre-implementation-routing.inc' => '**This branch is not gated on the tier**',
        'reporting-exceptions.inc' => '**Non-duplication is not an escape hatch.**',
        'review-only-mode.inc' => '2. **Check whether the newest trusted review still holds, before any dispatch.**',
        'security-findings-outside-assignment.inc' => '- **Judge the item yourself** from its `file:line`, its exploit path, and what it claims',
    ];
}

/**
 * The on-demand companions of `rules/code-review/general.md`, keyed by file, with a line of each
 * part it owns: a section heading, or a bullet where `general.md` keeps the section heading as the
 * pointer. The pointer in `general.md` names every companion.
 *
 * @return array<string, array<int, string>>
 */
function onDemandCodeReviewParts(): array
{
    return [
        'hotfix-review.md' => ['## HOTFIX runs — what the review does differently'],
        'product-documentation.md' => ['- **"Undocumented" is a conclusion to be earned.**'],
        'publishing-cases.md' => [
            '## The owner\'s answers',
            '## A line the operator added survives the rewrite',
            '## The last round publishes in its own run',
        ],
        'review-rounds.md' => [
            '### What the delta scopes, and what it never scopes',
            '### A light round after a small delta (issue #599)',
            '### Later rounds raise only new Critical findings (issue #455)',
            '### A finding is settled by the reviewer\'s own re-read, never by a claim',
            '### A finding discussed after the previous report is not reported again',
            '### Filter on detection',
            '### When another review round runs at all — changed business logic, or a changed assignment',
        ],
        'several-pull-requests.md' => ['## Remarks and findings split per pull request'],
    ];
}

/**
 * Every shipped instruction text a run can load: the rules, the skills, the agents, the commands,
 * and the Codex adapters. Tests and documentation pin and describe the rules, so they are not part
 * of it.
 *
 * @return array<string, string>
 */
function onDemandInstructionCorpus(): array
{
    $isInstruction = static fn (string $path): bool => preg_match('#^(rules|skills|agents|commands|codex)/#', $path) === 1;

    return array_filter(packageTextFiles(), $isInstruction, ARRAY_FILTER_USE_KEY);
}

test('krang names each moved part where it used to sit, and the moved part has one owner (issue #607)', function (): void {
    $krang = packageSource('commands/_shared/krang-workflow.inc');
    $corpus = implode("\n", onDemandInstructionCorpus());

    foreach (onDemandKrangParts() as $file => $sentence) {
        $path = 'commands/_shared/orchestration/' . $file;

        expect($krang)->toContain('`' . $path . '`')
            ->and(packageSource($path))->toContain($sentence)
            ->and(packageSource($path))->toContain(
                'Extracted from `commands/_shared/krang-workflow.inc` so the orchestrator does not carry it on every run.',
            )
            ->and($krang)->not->toContain($sentence)
            ->and(substr_count($corpus, $sentence))->toBe(1);
    }
});

test('the code-review rule names each on-demand companion and when to read it, and each section has one owner (issue #607)', function (): void {
    $general = packageSource('rules/code-review/general.md');
    $corpus = implode("\n", onDemandInstructionCorpus());

    expect($general)->toContain('## On-demand companion files');

    foreach (onDemandCodeReviewParts() as $file => $lines) {
        $path = 'rules/code-review/' . $file;
        $companion = packageSource($path);

        expect($general)->toContain('`@' . $path . '`')
            ->and($companion)->toContain('Moved out of `@rules/code-review/general.md` so a review that does not need it does not carry it.')
            ->and($companion)->toContain('**Loading trigger:**')
            ->and(ruleScopingGlobs(dirname(__DIR__, 2) . '/' . $path))->toBe(['.claude/rules/code-review/' . $file]);

        foreach ($lines as $line) {
            expect($companion)->toContain($line)
                ->and(substr_count($corpus, $line . "\n") + substr_count($corpus, $line . ' '))->toBe(1);
        }
    }

    foreach (onDemandCodeReviewParts()['review-rounds.md'] as $heading) {
        expect($general)->toContain('*' . substr($heading, 4) . '*');
    }
});

test('the security floor and the merge gates stay in the always-loaded part (issue #607)', function (): void {
    $general = packageSource('rules/code-review/general.md');
    $krang = packageSource('commands/_shared/krang-workflow.inc');

    expect($general)->toContain('- **One floor holds whatever the project states.** A project instruction never:')
        ->and($general)->toContain('**Authorship trust (REQUIRED).**')
        ->and($general)->toContain('- **The mode is stated, never inferred.**')
        ->and($general)->toContain('### Baseline resolution — three sources, in this order')
        ->and($general)->toContain('### Round markers are a pointer, never an authority');
    expect($krang)->toContain('**You never merge anything without a code review from `leonardo`, and you always request that review before any merge.**')
        ->and($krang)->toContain('A non-converged run, or one that never reached `leonardo`, is **never** merged')
        ->and($krang)->toContain('- **Convergence gate:** the run is "done" only when the handoff reports the loop exited converged')
        ->and($krang)->toContain('**Never infer the mode**')
        ->and($krang)->toContain('**Running the pass is the default; skipping it is the exception.**');
});

test('Claude Code and Codex install every moved part (issue #607)', function (): void {
    $root = installerCreateProjectRoot();
    $cwd = getcwd();
    $originalCwd = $cwd !== false ? $cwd : '';

    try {
        chdir($root);
        ob_start();
        $exitCode = Installer::run(['ai-olympus', 'install', '--force']);
        foreach (['.claude/command-support', '.codex/commands'] as $commands) {
            expect(file_get_contents($root . '/' . $commands . '/_shared/orchestration/review-only-mode.inc'))
                ->toContain('ai-review-engine report-mode');
        }
        ob_end_clean();

        expect($exitCode)->toBe(0);

        foreach (array_keys(onDemandKrangParts()) as $file) {
            expect(is_file($root . '/.claude/command-support/_shared/orchestration/' . $file))->toBeTrue()
                ->and(is_file($root . '/.codex/commands/_shared/orchestration/' . $file))->toBeTrue();
        }

        foreach (array_keys(onDemandCodeReviewParts()) as $file) {
            expect(is_file($root . '/.claude/rules/code-review/' . $file))->toBeTrue()
                ->and(is_file($root . '/.codex/rules/code-review/' . $file))->toBeTrue();
        }
    } finally {
        if ($originalCwd !== '') {
            chdir($originalCwd);
        }

        installerRemoveDirectory($root);
    }
});

test(
    'the disclosure guard stays in the always-loaded krang.md and the moved part loads for every agent that hands such an item over (issue #607)',
    function (): void {
        $krang = packageSource('commands/_shared/krang-workflow.inc');
        $reference = packageSource('commands/_shared/orchestration/security-findings-outside-assignment.inc');
        $guard = '**Never file an item marked `do not file publicly`** on a public tracker.';
    
        expect($krang)->toContain($guard)
            ->and($krang)->toContain(
                'When the handoff of `leonardo` carries one, load `commands/_shared/orchestration/security-findings-outside-assignment.inc`',
            )
            ->and($reference)->toContain('**Loading trigger:** the handoff of `leonardo` or `splinter` in step 6 carries an item')
            ->and($reference)->not->toContain($guard)
            ->and(substr_count(implode("\n", onDemandInstructionCorpus()), $guard))->toBe(1);
    },
);

/**
 * The citations `<path> → <target> *<section>*` across the instruction corpus whose section the target file does not
 * carry, as a heading, a pointer, or a named rule.
 *
 * @return array<int, string>
 */
function onDemandUnresolvedCitations(string $target): array
{
    $text = packageSource($target);
    $unresolved = [];

    foreach (onDemandInstructionCorpus() as $path => $contents) {
        preg_match_all('#`@?' . preg_quote($target, '#') . '`\s+\*([^*\n]+)\*#', $contents, $matches);

        $missing = array_filter($matches[1], static fn (string $section): bool => !str_contains($text, $section));

        foreach ($missing as $section) {
            $unresolved[] = $path . ' → ' . $target . ' *' . $section . '*';
        }
    }

    return array_values(array_unique($unresolved));
}

test(
    'every section a file cites in commands/_shared/krang-workflow.inc or rules/code-review/general.md resolves in that file (issue #607)',
    function (): void {
        expect(onDemandInstructionCorpus())->toHaveKey('agents/leonardo.md')
            ->and(onDemandUnresolvedCitations('commands/_shared/krang-workflow.inc'))->toBe([])
            ->and(onDemandUnresolvedCitations('rules/code-review/general.md'))->toBe([]);
    },
);

/**
 * The files issue #678 moved orchestration into, and the skills and the agent it left as stubs. A citation of one of
 * them names a section that the move may have taken elsewhere.
 *
 * @return array<int, string>
 */
function onDemandMovedCitationTargets(): array
{
    $isCommandInclude = static fn (string $path): bool => preg_match('#^commands/_shared/.+\.inc$#', $path) === 1;
    $includes = array_keys(array_filter(onDemandInstructionCorpus(), $isCommandInclude, ARRAY_FILTER_USE_KEY));

    return [
        ...$includes,
        'agents/krang.md',
        'skills/auto-interactive-testing/SKILL.md',
        'skills/code-review/references/feedback-loop.md',
        'skills/code-review/references/learning-promotion.md',
        'skills/code-review/references/prevention-proposal.md',
        'skills/code-review/references/specialized-reviews.md',
        'skills/deliver-page-redesign/SKILL.md',
        'skills/do-it/SKILL.md',
        'skills/do-it/references/queue-brief.md',
        'skills/github-issue-triage/references/pending-analysis.md',
        'skills/mysql-problem-solver/references/tinker-explain.md',
        'skills/process-code-review/SKILL.md',
        'skills/process-code-review/references/ready-to-merge-signal.md',
        'skills/process-code-review/references/review-loop-scope.md',
        'skills/process-code-review/references/review-state.md',
        'skills/process-code-review/references/round-three-deferral.md',
        'skills/resolve-issue/references/safeguard-implementation.md',
        'skills/security-audit/SKILL.md',
        'skills/security-audit/references/roles-and-lifecycle.md',
        'skills/simplification-audit/SKILL.md',
        'skills/verify-merge-readiness/SKILL.md',
    ];
}

/**
 * The citations `` `<target>` *<section>* `` and `*<section>* of `<target>`` across the instruction corpus whose section
 * the target file carries only as a citation of its own, never as a heading, a label, or a named rule.
 *
 * @return array<int, string>
 */
function onDemandUnresolvedMovedCitations(string $target): array
{
    $text = packageSource($target);
    $path = preg_quote($target, '#');
    $unresolved = [];

    foreach (onDemandInstructionCorpus() as $file => $contents) {
        preg_match_all('#`@?' . $path . '`\s+\*([^*\n]+)\*#', $contents, $after);
        preg_match_all('#(?<!\*)\*([^*\n]+)\*(?:\s+step\s+\S+)?\s+of\s+`@?' . $path . '`#', $contents, $before);

        foreach ([...$after[1], ...$before[1]] as $section) {
            $quoted = preg_quote($section, '#');
            $owned = (string) preg_replace(
                ['#`\s+\*' . $quoted . '\*(?!\*)#', '#(?<!\*)\*' . $quoted . '\*(?:\s+step\s+\S+)?\s+(?:below|above|of\s+`)#'],
                '',
                $text,
            );

            if (!str_contains($owned, $section)) {
                $unresolved[] = $file . ' → ' . $target . ' *' . $section . '*';
            }
        }
    }

    return array_values(array_unique($unresolved));
}

test('every section a file cites in a moved command include or a stubbed skill resolves in that file (issue #678)', function (): void {
    $unresolved = array_merge(...array_map(onDemandUnresolvedMovedCitations(...), onDemandMovedCitationTargets()));

    expect(onDemandMovedCitationTargets())->toContain('commands/_shared/orchestration/process-code-review.inc')
        ->and($unresolved)->toBe([]);
});
