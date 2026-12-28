<?php

declare(strict_types = 1);

// The installed command is exercised with local Git fixtures in planning.rs.

function promotionFile(string $relativePath): string
{
    return packageSource($relativePath);
}

test('the contract is written once and names the states, the facts, the history, and the limits', function (): void {
    expect(workflowWithWorkContract('learning-promotion', 'skills/code-review/references/learning-promotion.md'))
        ->toStartWith('# Learning promotion — from a repeated learning to permanent knowledge, with a human in between')
        ->toContain('`~/.local/bin/ai-team promote-learning` is the only implementation.')
        ->toContain(
            '| `observation` | The class rests on one task. `awaiting: "analysis"` marks a class with a resolved Critical record '
            . 'and no `memory` candidate yet. |',
        )
        ->toContain('| `superseded` | A later, broader candidate was promoted and covers this one. It stays in the history. |')
        ->toContain('A state is derived from the history in order. No record field states it, and no text sets it.')
        ->toContain('| Occurrences | `promotion.min-occurrences` | 3 | at least 2 |')
        ->toContain('| Distinct tasks | `promotion.min-distinct-tasks` | 2 | at least 2 |')
        ->toContain('| Resolved share in percent | `promotion.min-confidence` | 0 | 0 to 100 |')
        ->toContain('| `documentation` | `README.md` |')
        ->toContain('| `memory` | `.claude/run/code-review-memory.sqlite`, `.codex/run/code-review-memory.sqlite` |')
        ->toContain('- **The approver comes from the fact.**')
        ->toContain('- **An approval is bound to the exact text.**')
        ->toContain('- **One label approves one text.**')
        ->toContain(
            'binds the approval to the first proposal text rendered since the last approval by a label, '
            . 'or to the first text of the key when no label approved it yet. '
            . 'An approval by the user\'s instruction and a rejection do not move that point',
        )
        ->toContain('- **A proposal closed as not planned keeps the key suppressed until a human reopens the proposal issue.**')
        ->toContain('- **Named runs record the decisions.**')
        ->toContain('The test reads the pull request, not one of its commits, so a merge commit, a squash, and a rebase merge count alike.')
        ->toContain('- **The history is never read from a branch.**')
        ->toContain(
            'No command of the lifecycle writes `rules/`, `skills/`, `agents/`, `codex/`, `AGENTS.md`, `CLAUDE.md`, '
            . 'or the code-review memory database, and no command commits, pushes, or merges.',
        );

    expect(workflowWithWorkContract('feedback-loop', 'skills/code-review/references/feedback-loop.md'))
        ->toContain(
            '| `promotion.jsonl` | The promotion history: candidates, decisions, and promotions (`learning-promotion.md` *The promotion history*). |',
        )
        ->toContain('An approval holds for the exact text it was given for.')
        ->toContain('5. **Record the promotions.** Run `~/.local/bin/ai-team promote-learning status --dir <dir>`.')
        ->toContain('to `~/.local/bin/ai-team promote-learning promote --dir <dir> --key <key> --pr <URL>`.')
        ->toContain(
            'When the lookup returns a promotion candidate whose `state` is `closed`, skip the approval and the `update`. '
            . 'Run `~/.local/bin/ai-team promote-learning decide --dir <dir> --key <key> --decision reject --fact tracker --issue-url <url> '
            . '--reason "closed as not planned"` instead',
        )
        ->toContain('**A rejection by the user\'s instruction is recorded by this run.**')
        ->toContain('--decision reject --fact instruction --reason "<the user\'s reason>"');

    expect(promotionFile('skills/resolve-issue/references/safeguard-implementation.md'))
        ->toContain('A proposal with a `## Promotion target` section is a promotion candidate, and its approval holds only for the text it was given for.')
        ->toContain('stops `Blocked: proposal awaiting re-approval`');

    expect(promotionFile('rules/compound-engineering/memory.md'))
        ->toContain(
            'A candidate is accepted only under `commands/_shared/orchestration/learning-promotion.inc` *The severity gate*, '
            . 'and the lifecycle itself never writes the database.',
        );
});

test('the three thresholds are documented in the manifest table of the rule and of the installation guide', function (): void {
    expect(promotionFile('rules/general/general.md'))
        ->toContain('| `promotion.min-occurrences` | int |')
        ->toContain('| `promotion.min-distinct-tasks` | int |')
        ->toContain('| `promotion.min-confidence` | int |');

    expect(promotionFile('docs/installation.md'))
        ->toContain('| `promotion.min-occurrences` | `ai-review-engine recurrence <skills> --patterns`, `~/.local/bin/ai-team promote-learning` |')
        ->toContain('| `promotion.min-distinct-tasks` | `ai-review-engine recurrence <skills> --patterns`, `~/.local/bin/ai-team promote-learning` |')
        ->toContain('| `promotion.min-confidence` | `ai-review-engine recurrence <skills> --patterns`, `~/.local/bin/ai-team promote-learning` |');
});

test('filing a promotion proposal reuses the consent row of the feedback run, and a human keeps every decision', function (): void {
    expect(promotionFile('rules/compound-engineering/orchestration.md'))->toContain(
        'A promotion proposal (`commands/_shared/orchestration/learning-promotion.inc`) is filed the same way, '
        . 'and its approval, its rejection, and its merge stay with a human.',
    );
});

test(
    'a resolved Critical or recurring Moderate finding becomes a memory candidate, while lower findings stay excluded',
    function (): void {
        $contract = workflowWithWorkContract('learning-promotion', 'skills/code-review/references/learning-promotion.md');

        expect($contract)
            ->toContain('## The severity gate')
            ->toContain('The gate applies to the `memory` target only.')
            ->toContain('a below-Critical defect class that recurs still becomes a candidate for a rule, a skill, a checklist')
            ->toContain('- **A Critical finding counts at once; a Moderate finding must recur.**')
            ->toContain('A finding of a proposal review, a standalone security audit, or an acceptance test is never a record.')
            ->toContain('A finding below Moderate is never evidence.')
            ->toContain('- **Only a resolved finding counts.**')
            ->toContain('- **The first resolved occurrence is enough.**')
            ->toContain('`propose` with a `memory` target prints `{"status":"none","reason":"below-moderate"}`')
            ->toContain(
                'A candidate of type `memory` is never promoted by a pull request: `promote` exits `4` and names `composer olympus -- memory add`.',
            )
            ->toContain('| Occurrences | `promotion.min-occurrences` | 3 | at least 2 |')
            ->toContain('| Distinct tasks | `promotion.min-distinct-tasks` | 2 | at least 2 |')
            ->toContain('| `memory` | `.claude/run/code-review-memory.sqlite`, `.codex/run/code-review-memory.sqlite` |');
        expect($contract)->not->toContain('docs/memory/PROJECT_MEMORY.md `');

        expect(promotionFile('rules/compound-engineering/memory.md'))
            ->toContain('`commands/_shared/orchestration/learning-promotion.inc` *The severity gate* owns which finding becomes an entry');
    },
);
