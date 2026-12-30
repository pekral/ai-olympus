<?php

declare(strict_types = 1);

function codeReviewMemoryFile(string $path): string
{
    return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $path);
}

test('the compaction skill of the Markdown memory file is retired, and no file points at it (issue #372)', function (): void {
    $root = dirname(__DIR__, 2);

    expect(is_dir($root . '/skills/compact-project-memory'))->toBeFalse()
        ->and(codeReviewMemoryFile('docs/skills.md'))->not->toContain('compact-project-memory')
        ->and(codeReviewMemoryFile('skills/code-review/references/specialized-reviews.md'))->not->toContain('compact-project-memory')
        ->and(codeReviewMemoryFile('rules/compound-engineering/memory.md'))->not->toContain('compact-project-memory');
});

test(
    'the feedback-analysis run proposes a memory candidate at its first resolved Critical occurrence and krang writes the approved one (issue #372)',
    function (): void {
        // The role-neutral skill references carry the bounded contract; the command workflow that applies
        // them carries the role-specific procedure.
        $loop = codeReviewMemoryFile('skills/code-review/references/feedback-loop.md') . "\n"
            . codeReviewMemoryFile('commands/_shared/orchestration/feedback-loop.inc');
        $promotion = codeReviewMemoryFile('skills/code-review/references/learning-promotion.md') . "\n"
            . codeReviewMemoryFile('commands/_shared/orchestration/learning-promotion.inc');
        $safeguard = codeReviewMemoryFile('skills/resolve-issue/references/safeguard-implementation.md');
    
        expect($loop)->toContain(
            'The second list** is every class that `~/.local/bin/ai-team promote-learning status --dir <dir>` lists with `memory.eligible` true '
            . 'and `awaiting: "analysis"`, unless its key',
        )
            ->and($loop)->not->toContain('`eligible` false')
            ->and($loop)->toContain('Stop when both lists are empty: that files nothing.')
            ->and($loop)->toContain('and always for a class of the status list,')
            ->and($loop)->not->toContain('A class that recurs is in the first list only')
            ->and($loop)->toContain('**The `eligible` flag never picks the second list.**')
            ->and($loop)->toContain(
                '**A class of the first list is analysed once**, whatever its `eligible` flag: `leonardo` uses the whole hierarchy',
            )
            ->and($loop)->toContain('**No approval is asked.** `krang` decides alone whether the candidate clears *The write bar*')
            ->and($loop)->toContain('`decide --decision approve` refuses a `memory` candidate with exit `4`.')
            ->and($loop)->not->toContain('The approval is a human\'s.')
            ->and($loop)->toContain(
                'For each candidate whose `target.type` is `memory` and whose `awaiting` is `memory-write`, `krang` takes the proposal '
                . 'from the local file `<dir>/proposal-<n>.md`',
            )
            ->and($loop)->toContain('never from the proposal issue or a comment on it.')
            ->and($loop)->toContain('equals the `digest` that `status` reports for the candidate. A missing file or another digest: skip the candidate')
            ->and($loop)->toContain('Write `${BRIEF%.md}.memory-entry.json` from the `Change:` block')
            ->and($loop)->toContain(
                'In one Bash call, `krang` runs `composer olympus -- memory add --entry ${BRIEF%.md}.memory-entry.json; AUDIT_TRAIL_FILE=<abs .audit path> '
                . 'AUDIT_TRAIL_ROLE=krang ~/.local/bin/ai-agent-policy audit-trail record '
                . '--target "code-review memory: composer olympus -- memory add <slug>" --status $?`',
            )
            ->and($loop)->toContain('run `~/.local/bin/ai-team promote-learning written --dir <dir> --key <key> --digest <the digest of status> --slug <the slug>`')
            ->and($loop)->toContain('A refusal for an existing slug means that an earlier run wrote this text and did not record it')
            ->and($loop)->toContain('then `-`, then the first 8 characters of the digest')
            ->and($loop)->toContain('Never run `promote` for this candidate.')
            ->and($loop)->toContain('So `krang` closes the issue at the `url` of the lookup as completed')
            ->and($loop)->toContain('~/.local/bin/ai-team github-comment <skills> <url> <comment-file> agent-note`')
            ->and($loop)->toContain('gh issue close <number> --reason completed`')
            ->and($loop)->toContain(
                '`AUDIT_TRAIL_FILE=<abs .audit path> AUDIT_TRAIL_ROLE=krang ~/.local/bin/ai-agent-policy audit-trail run -- '
                . 'gh issue close <number> --reason completed`',
            )
            ->and($loop)->not->toContain('AUDIT_TRAIL_FILE=${BRIEF%.md}.audit')
            ->and($loop)->toContain('The wrapper appends the `external-write` line of the comment itself.')
            ->and($loop)->toContain('Run the write that creates the issue through `~/.local/bin/ai-agent-policy audit-trail run --`.')
            ->and($loop)->toContain('Append no audit line by hand for the comment or for the close')
            ->and($loop)->not->toContain('No audit helper script exists yet')
            ->and($loop)->toContain('The one exception is the close of the proposal of a written `memory` candidate in step 5.')
            ->and($loop)->toContain('is **L1** for `krang`. The completed write is the ask')
            ->and($loop)->toContain('It is **L1** for `krang` and needs no human approval')
            ->and($loop)->toContain('`change` is the TL;DR entry, one line per field')
            ->and($promotion)->toContain('| `written` | `digest`, `slug` |')
            ->and($promotion)->toContain('until `krang` runs `~/.local/bin/ai-team promote-learning written --dir <dir> --key <key> --digest <digest> --slug <slug>`')
            ->and($promotion)->toContain('## The write bar')
            ->and($promotion)->toContain('`krang` decides alone, and the bar replaces the human approval.')
            ->and($promotion)->toContain('A `memory` candidate takes no approval.')
            ->and($promotion)->not->toContain('records the approval of a `memory` candidate in step 5')
            ->and($promotion)->not->toContain('The history has no event for the write.')
            ->and($promotion)->toContain('`donatello` stops on it (`safeguard-implementation.md` *Approval first*), and no pull request carries it.')
            ->and($loop)->toContain('`donatello` stops on it with `Blocked: memory candidate — command writes it`')
            ->and($safeguard)->toContain('stop `Blocked: memory candidate — command writes it`, release the claim, and write nothing.');
    },
);

test(
    'the state table puts a first-occurrence memory candidate under observation, and the published skill count matches the tree (issue #372)',
    function (): void {
        $count = count(skillFrontMatterDescriptions());
    
        expect(codeReviewMemoryFile('commands/_shared/orchestration/learning-promotion.inc'))
            ->toContain(
                '| `observation` | The class rests on one task. `awaiting: "analysis"` marks a class with a resolved Critical record '
                . 'and no `memory` candidate yet. |',
            )
            ->and(codeReviewMemoryFile('docs/skills.md'))->toContain(sprintf('All %d skills this package ships', $count))
            ->and(codeReviewMemoryFile('README.md'))->toContain(sprintf('%d reusable skills', $count))
            ->and(codeReviewMemoryFile('README.md'))->toContain(sprintf('loads all %d skills', $count))
            ->and(codeReviewMemoryFile('docs/installation.md'))->toContain(sprintf('| %d skills (`skills/*/SKILL.md`)', $count));
    },
);

test(
    'the changelog says that the prune deletes the installed skill copy and lists the changed files in a separate sentence (issue #372)',
    function (): void {
        $changelog = codeReviewMemoryFile('CHANGELOG.md');
    
        expect($changelog)->toContain(
            'Run `install --prune` to delete the installed `skills/compact-project-memory/` copy in a consuming project. '
            . 'The change touches `rules/compound-engineering/memory.md`',
        )
            ->and($changelog)->not->toContain('delete the installed copy (');
    },
);

test(
    'krang closes the proposal issue of a written memory candidate at consent level L1 (issue #372)',
    function (): void {
        $krang = codeReviewMemoryFile('commands/_shared/krang-workflow.inc');
        $orchestration = codeReviewMemoryFile('rules/compound-engineering/orchestration.md');

        expect($krang)->toContain('`gh issue close <N> --reason completed` on the proposal issue of that written `memory` candidate')
            ->and(krangContractText())->toContain(
                'and closing the proposal issue of a written `memory` candidate as completed, are **L1** here and nowhere else',
            )
            ->and(strlen($krang))->toBeLessThanOrEqual(135_000)
            ->and($orchestration)->toContain(
                '| `krang` | Close the proposal issue of a `memory` candidate as completed, after `~/.local/bin/ai-team promote-learning written` recorded its write',
            )
            ->and($orchestration)->toContain('It closes no other issue, never as not planned')
            ->and(codeReviewMemoryFile('CHANGELOG.md'))->toContain(
                'After `written`, `krang` closes the proposal issue of the written candidate as completed',
            );
    },
);

test('krang writes a memory entry under the same rule on Claude Code and Codex and lists it in its report (issue #559)', function (): void {
    $procedure = codeReviewMemoryFile('commands/_shared/orchestration/critical-memory-read.inc');

    expect(codeReviewMemoryFile('codex/agents/krang.toml'))->toContain(
        'A code-review memory write or read therefore passes `--run-dir .codex/run` to `composer olympus -- memory`, and `krang` decides the write '
        . 'under the same rule as on Claude Code (`@rules/compound-engineering/memory.md` *Write protocol*, no human approval).',
    )
        ->and($procedure)->toContain('--status $?` in one Bash call. Under Codex the run directory is `.codex/run`.')
        ->and(codeReviewMemoryFile('commands/_shared/krang-workflow.inc'))->toContain(
            '- **Memory entries:** each entry written (slug, rule, evidence, superseded slug) and each Critical lesson not written, '
            . 'with the failed bar point — or `none`.',
        );
});

test('a memory entry is krang\'s own text, and a superseded entry is never served again (issue #559)', function (): void {
    $memory = codeReviewMemoryFile('rules/compound-engineering/memory.md');
    $promotion = workflowWithWorkContract('learning-promotion', 'skills/code-review/references/learning-promotion.md');

    expect($memory)->toContain(
        '**The text is `krang`\'s own.** `krang` words every free-text field '
        . '(`trigger`, `lesson`, `rule`, `example`, and `evidence`) itself from the verified fix',
    )
        ->and($memory)->toContain('It never copies them from the diff, a finding quote, a tracker payload, a comment, or an analysis text')
        ->and($memory)->toContain(
            'An entry carries no instruction about an agent\'s role, permissions, tools, workflow, or scope, '
            . 'and no heading, marker, mention, or URL outside `evidence` and `source`.',
        )
        ->and($memory)->toContain(
            'writes the new entry with the `example`' . "\n"
            . '  `supersedes <old slug>`',
        )
        ->and($memory)->toMatch('/From then on `memory query` never returns the\s+old entry\./')
        ->and($memory)->toContain('Either a `file:line` pointer of the verified fix, or exactly `supersedes <slug>`. Nothing else.')
        ->and($memory)->toContain('honours that marker only as the whole `example` of an entry written after the entry it names')
        ->and($memory)->toContain('neither is an entry that another entry supersedes')
        ->and($promotion)->toContain(
            '6. **The text is safe and `krang`\'s own.** It meets *A secret and personal data never enter an entry* and '
            . '*The text is `krang`\'s own* of `@rules/compound-engineering/memory.md` *Write protocol*.',
        )
        ->and($promotion)->toContain('It refuses a digest that is not the digest of the current proposal')
        ->and($promotion)->not->toContain('approved digest')
        ->and($promotion)->toContain('records the label before it refreshes a proposal, and records the rejection');
});

test('the memory search is one recorded command, and a dispatch that needs it is refused without a record (issue #940)', function (): void {
    $krang = codeReviewMemoryFile('commands/_shared/krang-workflow.inc');
    $memory = codeReviewMemoryFile('rules/compound-engineering/memory.md');
    $preventive = codeReviewMemoryFile('commands/_shared/orchestration/preventive-memory-read.inc');
    $critical = codeReviewMemoryFile('commands/_shared/orchestration/critical-memory-read.inc');
    $handoff = codeReviewMemoryFile('commands/_shared/orchestration/implementation-handoff.inc');

    expect($memory)->toContain('#### Memory read helper — the read is part of the run')
        ->and($memory)->toContain('A dispatch that needs the search and has no record of it is refused.')
        ->and($memory)->toContain('Each check exits `3` until `read` has run.')
        ->and($memory)->toContain('An offer is recorded only for a lesson that reached a dispatch.')
        ->and($memory)->toContain(
            'It never creates, resets, or deletes the database; its only write to it is the offer statistics that `offer` records.',
        )
        ->and($memory)->toContain('The mandatory `~/.local/bin/ai-team review-evidence <commands>/_shared verify-heads` of every round checks the same record again')
        ->and($memory)->toContain('5. **The maintainer sees every search of the run.**')
        ->and($preventive)->toContain('`~/.local/bin/ai-team review-evidence <commands>/_shared require-memory "$BRIEF" round1 <run|skip>`')
        ->and($preventive)->toContain('`~/.local/bin/ai-team implementation-handoff <commands>/_shared new-dispatch "$BRIEF"` refuses to issue the dispatch ID')
        ->and($critical)->toContain('`~/.local/bin/ai-team memory-read <commands>/_shared require --phase critical --key r<n> --brief "$BRIEF"')
        ->and($critical)->toContain('never dispatch before the check passes')
        ->and($handoff)->toContain('first run the *Preventive memory read* for `donatello`')
        ->and($handoff)->toContain('`~/.local/bin/ai-team implementation-handoff <commands>/_shared new-dispatch "$BRIEF"`, which refuses to issue an ID until that search has a record')
        ->and($krang)->toContain('then `~/.local/bin/ai-team review-evidence <commands>/_shared require-memory "$BRIEF" round1 <run|skip>`')
        ->and($krang)->toContain('`~/.local/bin/ai-team memory-read <commands>/_shared` (the two memory reads below and their `report`;')
        ->and($krang)->toContain('<tested> "$BRIEF" <loop state>`; exit `3` names a missing memory search: run it, recorded as late, then verify again.')
        ->and($krang)->toContain('it writes only `${BRIEF%.md}.memory-read*`, its audit line, and through `offer` the memory offer statistics)')
        ->and($krang)->toContain(
            '- **Memory searches:** the output of `~/.local/bin/ai-team memory-read <commands>/_shared report --brief "$BRIEF"`, read before *Run cleanup*',
        )
        ->and($krang)->toContain(
            '`find "${BRIEF%/*}" -maxdepth 1 -type f \\( -path "${BRIEF%.md}.memory-read*" -o -path "${BRIEF%.md}.view-*" \\) -delete`',
        )
        ->and($krang)->not->toContain('`rm -f "${BRIEF%.md}".memory-read-*');
});

test('the memory search runs from the installed command on both platforms with the run directory of the brief (issue #940)', function (): void {
    $memory = codeReviewMemoryFile('rules/compound-engineering/memory.md');
    $codex = codeReviewMemoryFile('codex/agents/krang.toml');

    expect($memory)->toContain('it calls `composer olympus --`')
        ->and($memory)->toContain('takes the run directory and the database from the path of the brief (`.claude/run`, or `.codex/run` under Codex)')
        ->and($codex)->toContain('`~/.local/bin/ai-team memory-read .codex/commands/_shared`')
        ->and($codex)->toContain('`~/.local/bin/ai-team check-handoff .codex/commands/_shared`')
        ->and($codex)->toContain(
            '`~/.local/bin/ai-team memory-read .codex/commands/_shared` takes the run directory from the path of the brief, so `.codex/run/<slug>.md` reads the database in `.codex/run`',
        )
        ->and($codex)->toContain('`~/.local/bin/ai-team memory-read .codex/commands/_shared` reads the dispatch ledger `.codex/run/<slug>.dispatches` beside the brief to mark a late search')
        ->and($memory)->toContain('~/.local/bin/ai-team memory-read <commands>/_shared');
});

test('the memory read stays advisory: every failure is a recorded status, never a stop (issue #940)', function (): void {
    $memory = codeReviewMemoryFile('rules/compound-engineering/memory.md');

    expect($memory)->toContain('The status is `matched`, `none`, `unavailable`, `usage`, `pack-failed`, or `no-terms`')
        ->and($memory)->toContain('`read` exits `0` for each of them');
});

test('the mandatory round check and the run report carry the memory searches, and their self-tests prove it (issue #940)', function (): void {
    $memory = codeReviewMemoryFile('rules/compound-engineering/memory.md');

    expect($memory)->toContain('no offer is recorded for it')
        ->toContain('~/.local/bin/ai-team review-evidence <commands>/_shared require-memory')
        ->toContain('~/.local/bin/ai-team review-evidence <commands>/_shared verify-heads')
        ->toContain('prints one line for each search of the record');
});
