<?php

declare(strict_types = 1);

/**
 * @return list<string>
 */
function caseyReportSurfaceFiles(): array
{
    return [
        'agents/casey.md',
        'codex/agents/casey.toml',
        'commands/_shared/krang-workflow.inc',
        'agents/leonardo.md',
        'skills/code-review/references/specialized-reviews.md',
        'commands/_shared/orchestration/specialized-reviews.inc',
        'commands/_shared/orchestration/tracker-review-lenses.inc',
        'commands/_shared/orchestration/database-report.inc',
        'skills/code-review-github/templates/pr-comment-output.md',
        'skills/code-review-github/references/cr-wrapper-contract.md',
        'skills/process-code-review/SKILL.md',
        'rules/code-review/general.md',
        'rules/compound-engineering/orchestration.md',
        'docs/agents.md',
        'skills/mysql-problem-solver/templates/cr-report.md',
        'skills/mysql-problem-solver/references/explain-reading.md',
        'skills/mysql-problem-solver/SKILL.md',
    ];
}

function caseyReportFile(string $relativePath): string
{
    return packageSource($relativePath);
}

function explainReadingContents(): string
{
    return caseyReportFile('skills/mysql-problem-solver/references/explain-reading.md');
}

function crReportTemplateContents(): string
{
    return caseyReportFile('skills/mysql-problem-solver/templates/cr-report.md');
}

function mysqlProblemSolverSkillContents(): string
{
    return caseyReportFile('skills/mysql-problem-solver/SKILL.md');
}

function caseyReportSurfaceWithout(string $owner): string
{
    return implode("\n", array_map(
        caseyReportFile(...),
        array_values(array_diff(caseyReportSurfaceFiles(), [$owner])),
    ));
}

test(
    'the template carries the DB access values and none of the other thirteen files of the casey report surface carries them (issue #334)',
    function (): void {
        $template = crReportTemplateContents();

        expect($template)->toContain('DB access: <the plain database client | Laravel Tinker | static analysis only — <reason>>')
            ->and(substr_count(caseyReportSurfaceWithout('skills/mysql-problem-solver/templates/cr-report.md'), 'the plain database client |'))->toBe(0);
    },
);

test('the casey handoff points to the DB access line of the report (issue #334)', function (): void {
    $casey = caseyReportFile('agents/casey.md');

    expect($casey)->toContain('the value of the `DB access:` line of the report');
});

test(
    'the skill carries the full fact-source sentence and none of the other thirteen files of the casey report surface carries its phrase '
        . '"a table size the run read" (issue #334)',
    function (): void {
        $skill = mysqlProblemSolverSkillContents();

        expect($skill)->toContain(
            'A fact names its source, and the only sources are a `file:line`, a value read from the `EXPLAIN` output, and a table size the run read.',
        )
            ->and(substr_count(caseyReportSurfaceWithout('skills/mysql-problem-solver/SKILL.md'), 'a table size the run read'))->toBe(0);
    },
);

test('the reading file carries the values `Using filesort` and `index_merge` (issue #334)', function (): void {
    $reading = explainReadingContents();

    expect($reading)->toContain('`Using filesort`')
        ->and($reading)->toContain('`index_merge`');
});

test(
    'the TL;DR pins both places the report is published, the publish and render instructions, and the two ownership sentences (issue #334)',
    function (): void {
        $casey = caseyReportFile('agents/casey.md');
        $reference = caseyReportFile('commands/_shared/orchestration/specialized-reviews.inc');
        $commentTemplate = caseyReportFile('skills/code-review-github/templates/pr-comment-output.md');

        expect($casey)->toContain(
            'Pipe the whole body, its `TL;DR` included, into `~/.local/bin/ai-team github-comment <skills> <PR-URL> - mysql-report`.',
        )
            ->and($casey)->toContain('with the full report and its `TL;DR`. The publishing `leonardo` renders it as the `## Database report` section')
            ->and($casey)->toContain('and `skills/mysql-problem-solver/SKILL.md` `MODE=cr-report` owns when the report carries a `TL;DR`.')
            ->and($reference)->toContain('Include the whole advisory report, its `TL;DR` included, in the one consolidated review.')
            ->and($reference)->toContain(
                '- **The `TL;DR`.** `skills/mysql-problem-solver/SKILL.md` `MODE=cr-report` owns when the report carries a '
                    . '`TL;DR` and its content rules, and `skills/mysql-problem-solver/templates/cr-report.md` owns its shape.',
            )
            ->and($commentTemplate)->toContain(
                '> Render the supplied database report verbatim, its `TL;DR` included, '
                . 'whenever the caller passes one with the status `Database report done`.',
            );
    },
);

test(
    'the skill carries the no-TL;DR answer sentence and none of the other thirteen files of the casey report '
        . 'surface carries one of four TL;DR rule phrases or a sentence that matches "report with a/no critical item opens/keeps/carries" '
        . '(issue #334)',
    function (): void {
        $skill = mysqlProblemSolverSkillContents();
        $others = caseyReportSurfaceWithout('skills/mysql-problem-solver/SKILL.md');

        expect($skill)->toContain('That answer carries no `TL;DR`.')
            ->and($others)->not->toContain('carries no `TL;DR`')
            ->and($others)->not->toContain('opens with the `TL;DR`')
            ->and($others)->not->toContain('opens with its `TL;DR`')
            ->and($others)->not->toContain('opens with a `TL;DR`')
            ->and($others)->not->toMatch('/report with (?:a|no) critical item (?:opens|keeps|carries)/i');
    },
);

test(
    'the Codex description pins the TL;DR sentence and the delegation to the Claude definition, and the '
        . 'Claude definition pins its matching sentence (issue #334)',
    function (): void {
        $codex = caseyReportFile('codex/agents/casey.toml');
        $casey = caseyReportFile('agents/casey.md');

        expect($codex)->toContain(
            'Its report follows mysql-problem-solver MODE=cr-report, including the fact-based TL;DR and the plain-language reading of the EXPLAIN result.',
        )
            ->and($codex)->toContain('First read `.codex/agent-instructions/casey.md` in full')
            ->and($casey)->toContain('the `TL;DR`, and the plain-language reading of the plan.');
    },
);

test(
    'the casey tools line, the statements its Bash boundary allows, the casey consent row, and the number '
        . 'of casey consent rows match master (issue #334, criterion 7)',
    function (): void {
        $casey = caseyReportFile('agents/casey.md');
        $orchestration = caseyReportFile('rules/compound-engineering/orchestration.md');

        expect($casey)->toMatch('/^tools: Read, Glob, Grep, Bash$/m')
            ->and($casey)->toContain(
                'Bash is granted to load the context, run plain `EXPLAIN` / `SHOW CREATE TABLE` / `SHOW INDEX` statements '
                    . '(MySQL / MariaDB) and plain `EXPLAIN` statements (PostgreSQL) — and `EXPLAIN ANALYZE` on a `SELECT` only, '
                    . 'because it executes the statement, inside `START TRANSACTION READ ONLY; … ROLLBACK;` (MySQL / MariaDB) or '
                    . '`BEGIN TRANSACTION READ ONLY; … ROLLBACK;` (PostgreSQL), and never on a `SELECT` that calls a stored or '
                    . 'non-aggregate function, which gets plain `EXPLAIN`',
            )
            ->and($orchestration)->toContain(
                '| `casey`, or `leonardo` for the inline database report | Run plain `EXPLAIN` / `SHOW` '
                    . '(and `EXPLAIN ANALYZE` on a `SELECT` only) against a local MySQL / '
                    . 'MariaDB or PostgreSQL database | L1 | `agents/casey.md` *Bash boundary* — a locally started database only; '
                    . 'never a shared test, staging, or production host, and never a statement that writes data or schema |',
            )
            ->and(substr_count($orchestration, '| `casey` |'))->toBe(1);
    },
);
