<?php

declare(strict_types = 1);

use Symfony\Component\Process\Process;
use Tests\Support\ReportCheckRun;

const APPROVED_SHAPE_MARKER = 'cr-comment:actor=0123456789abcdef';

function approvedShapeCommit(): string
{
    return str_repeat('a', 40);
}

/**
 * The structure of the template the owner approved, as a Czech Wiki Markup source in the converter syntax, with
 * invented content: the criteria and findings sections, the test scenarios of five paragraphs, and the marker block.
 */
function approvedShapeSource(): string
{
    return implode("\n", [
        'Za mě je to skoro hotové, ale zatím to nejde nasadit. '
            . 'Sloučení blokuje jeden bod z kontroly kódu níž: export objednávek zahrne i smazané objednávky.',
        '',
        ...approvedShapeCriteria(),
        ...approvedShapeFindings(),
        ...approvedShapeScenarios(),
        '{expand:Co se změnilo a co to ovlivní}',
        '* Export objednávek dřív zahrnoval i smazané objednávky, teď je vynechá.',
        '{expand}',
        '{expand:Technická značka pro AI agenty}',
        '{agent-marker}',
        '{expand}',
        '',
    ]);
}

/**
 * @return list<string>
 */
function approvedShapeCriteria(): array
{
    return [
        '{expand:✅ Akceptační kritéria}',
        'Prošel jsem si změnu znovu na stejné verzi a pustil kontrolu kvality i pokrytí testy na změněném kódu, obojí prošlo.',
        'Všechna kritéria kód splňuje. Jednu odchylku od kritéria 2 schválila Jana 24. 11.',
        '{expand}',
    ];
}

/**
 * @return list<string>
 */
function approvedShapeFindings(): array
{
    return [
        '{expand:⚠️ Nálezy z kontroly kódu}',
        'Celou změnu si můžeš projít tady: [kód změny na GitHubu|https://github.com/o/r/pull/7/files]',
        'Nový problém jsem nenašel, pořád platí tenhle bod z minulé kontroly:',
        '* 🔴 {color:#ae2e24}*(bug):*{color} Blokuje sloučení: export zahrne i smazané objednávky. '
            . '[Zobrazit v kódu →|https://github.com/o/r/blob/' . approvedShapeCommit() . '/src/Export/OrderExport.php#L117]',
        '  *Jak opravit:* export musí smazané objednávky vynechat, smazaná objednávka pak v souboru nebude.',
        '  *Opravit v tomhle ticketu:* oprava je rychlá a navazující úkol nenavrhuji.',
        '{expand}',
    ];
}

/**
 * @return list<string>
 */
function approvedShapeScenarios(): array
{
    return [
        '{expand:⚠️ Testovací scénáře}',
        'Pro testera a pro agenta interaktivního testování. Potřeba je účet s několika objednávkami, z nichž jedna je smazaná. '
            . 'U každého scénáře je výsledek interaktivního testu.',
        '# {color:#946f00}*⚠️ Export vynechá smazané objednávky.*{color} {color:#946f00}(lokálně: ano){color}',
        '  *Předpoklad:* Účet se dvěma objednávkami, jedna je smazaná.',
        '  *Kroky:* Otevřít seznam objednávek a spustit export.',
        '  *Očekávaný výsledek:* Soubor obsahuje jen aktivní objednávku.',
        '  *Výsledek testu:* interaktivní test neproběhl, scénář není ověřený.',
        '# {color:#216e4e}*✅ Export aktivních objednávek se stáhne.*{color} {color:#216e4e}(lokálně: ano){color}',
        '  *Předpoklad:* Účet s jednou aktivní objednávkou.',
        '  *Kroky:* Spustit export ze seznamu objednávek.',
        '  *Očekávaný výsledek:* Stáhne se soubor s jednou objednávkou.',
        '  *Výsledek testu:* prošlo, soubor se stáhl a obsahoval jednu objednávku.',
        '{expand}',
    ];
}

function approvedShapeCheck(string $source, string ...$arguments): Process
{
    return ReportCheckRun::over(
        'skills/pr-summary/scripts/check-jira-comment.php',
        $source,
        '--criteria',
        'present',
        '--repository',
        'o/r',
        '--pull-request',
        '7',
        '--jira-issue',
        'https://jira.example.test/browse/TEST-1',
        '--revision',
        approvedShapeCommit(),
        ...$arguments,
    );
}

function approvedShapeScenarioReport(): string
{
    return json_encode([
        'head' => approvedShapeCommit(),
        'round' => 'round-1',
        'scenarios' => [
            [
                'channel' => 'browser',
                'exception' => null,
                'id' => 'deleted-orders',
                'input' => 'export objednávek',
                'observation' => 'Neprošlo, soubor obsahoval i smazanou objednávku.',
                'scenario' => 'Export vynechá smazané objednávky.',
                'verdict' => 'Failed',
            ],
            [
                'channel' => 'browser',
                'exception' => null,
                'id' => 'active-orders',
                'input' => 'export aktivních objednávek',
                'observation' => 'prošlo, soubor se stáhl a obsahoval jednu objednávku.',
                'scenario' => 'Export aktivních objednávek se stáhne.',
                'verdict' => 'Passed',
            ],
        ],
    ], JSON_THROW_ON_ERROR);
}

test('the Jira checker binds the native five-paragraph Test scenarios section to the accepted report', function (): void {
    $report = tempnam(sys_get_temp_dir(), 'ai-olympus-scenarios-');
    expect($report)->not->toBeFalse();
    file_put_contents($report, approvedShapeScenarioReport());
    $failure = str_replace(
        [
            '# {color:#946f00}*⚠️ Export vynechá smazané objednávky.*{color} {color:#946f00}(lokálně: ano){color}',
            '  *Výsledek testu:* interaktivní test neproběhl, scénář není ověřený.',
        ],
        [
            '# {color:#ae2e24}*❌ Export vynechá smazané objednávky.*{color} {color:#ae2e24}(lokálně: ano){color}',
            "  *Výsledek testu:* Neprošlo, soubor obsahoval i smazanou objednávku.\n  *Nález:* 1",
        ],
        approvedShapeSource(),
    );

    try {
        $accepted = approvedShapeCheck($failure, '--scenario-report', $report);
        $mutated = approvedShapeCheck(
            str_replace('prošlo, soubor se stáhl a obsahoval jednu objednávku.', 'prošlo, ale jinak.', $failure),
            '--scenario-report',
            $report,
        );
        $renamed = approvedShapeCheck(
            str_replace('Export aktivních objednávek se stáhne.', 'Změněný export aktivních objednávek se stáhne.', $failure),
            '--scenario-report',
            $report,
        );
        $wrongStatus = approvedShapeCheck(approvedShapeSource(), '--scenario-report', $report);
        $yellowFailure = approvedShapeCheck(str_replace(
            [
                '# {color:#ae2e24}*❌ Export vynechá smazané objednávky.*{color} {color:#ae2e24}',
                "\n  *Nález:* 1",
            ],
            ['# {color:#946f00}*⚠️ Export vynechá smazané objednávky.*{color} {color:#946f00}', ''],
            $failure,
        ));
        $missingFinding = approvedShapeCheck(str_replace('  *Nález:* 1', '  *Nález:* 2', $failure), '--scenario-report', $report);
        file_put_contents($report, str_replace('"verdict":"Failed"', '"verdict":"Partial"', approvedShapeScenarioReport()));
        $partial = approvedShapeCheck($failure, '--scenario-report', $report);

        expect($accepted->getExitCode())->toBe(0)
            ->and($mutated->getExitCode())->toBe(2)
            ->and($mutated->getOutput())->toContain('Test result does not match the accepted observation')
            ->and($renamed->getExitCode())->toBe(2)
            ->and($renamed->getOutput())->toContain('title or verdict does not match the accepted report')
            ->and($wrongStatus->getExitCode())->toBe(2)
            ->and($wrongStatus->getOutput())->toContain('title or verdict does not match the accepted report')
            ->and($yellowFailure->getExitCode())->toBe(2)
            ->and($yellowFailure->getOutput())->toContain('and has the colour of its result')
            ->and($missingFinding->getExitCode())->toBe(2)
            ->and($missingFinding->getOutput())->toContain('a failed scenario must reference an existing numbered finding')
            ->and($partial->getExitCode())->toBe(0);
    } finally {
        unlink($report);
    }
});

/**
 * @return array{content: list<array<string, mixed>>}
 */
function approvedShapeAdf(string $source): array
{
    $packageDir = dirname(__DIR__, 3);
    $process = new Process(['php', $packageDir . '/skills/code-review-jira/scripts/wiki-markup-to-adf.php'], $packageDir);
    $process->setInput($source);
    $process->mustRun();

    /** @var array{content: list<array<string, mixed>>} $adf */
    $adf = json_decode($process->getOutput(), associative: true, flags: JSON_THROW_ON_ERROR);

    return $adf;
}

/**
 * @param array<string, mixed> $node
 * @return list<array<string, mixed>>
 */
function approvedShapeChildren(array $node): array
{
    /** @var list<array<string, mixed>> $children */
    $children = $node['content'] ?? [];

    return $children;
}

/**
 * @param array{content: list<array<string, mixed>>} $adf
 * @return array<string, array<string, mixed>>
 */
function approvedShapeExpands(array $adf): array
{
    $expands = [];

    foreach ($adf['content'] as $node) {
        if ($node['type'] === 'expand') {
            /** @var array{title: string} $attributes */
            $attributes = $node['attrs'];
            $expands[$attributes['title']] = $node;
        }
    }

    return $expands;
}

/**
 * The slot replacement `upsert-comment.sh` does for a summary: the italic marker line stands in for the slot line.
 */
function approvedShapeMarked(string $source): string
{
    return str_replace("\n{agent-marker}\n", "\n_" . APPROVED_SHAPE_MARKER . "_\n", $source);
}

test('the approved comment structure passes the check', function (): void {
    $source = str_replace(
        '* Export objednávek dřív zahrnoval i smazané objednávky, teď je vynechá.',
        '* *Export objednávek.* Dřív zahrnoval i smazané objednávky, teď je vynechá.',
        approvedShapeSource(),
    );
    $process = approvedShapeCheck($source);

    expect($process->getOutput())->toBe('')
        ->and($process->getExitCode())->toBe(0);
});

test('a report must retain the exact approved documentation link', function (string $url): void {
    $source = approvedShapeSource();
    $linked = str_replace('[Zobrazit v kódu →|', '[Dokumentace|' . $url . '] [Zobrazit v kódu →|', $source);

    $approved = approvedShapeCheck($linked, '--documentation-link', $url);
    $omitted = approvedShapeCheck($source, '--documentation-link', $url);
    $unapproved = approvedShapeCheck($linked, '--documentation-link', explode('#', $url, 2)[0]);

    expect($approved->getExitCode())->toBe(0)
        ->and($omitted->getExitCode())->toBe(2)
        ->and($omitted->getOutput())->toContain('links: missing documentation link')
        ->and($unapproved->getExitCode())->toBe(2)
        ->and($unapproved->getOutput())->toContain($url);
})->with([
    'documentation in a repository' => 'https://github.com/acme/vendor/blob/v1/docs/orders.md#deleted-orders',
    'documentation site' => 'https://docs.example.test/exports/orders#deleted-orders',
]);

test('the approved structure converts to the opening paragraph and five collapsed sections with their titles', function (): void {
    $adf = approvedShapeAdf(approvedShapeMarked(approvedShapeSource()));

    expect(array_column($adf['content'], 'type'))->toBe(['paragraph', 'expand', 'expand', 'expand', 'expand', 'expand'])
        ->and(array_keys(approvedShapeExpands($adf)))->toBe([
            '✅ Akceptační kritéria',
            '⚠️ Nálezy z kontroly kódu',
            '⚠️ Testovací scénáře',
            'Co se změnilo a co to ovlivní',
            'Technická značka pro AI agenty',
        ]);
});

test('the criteria are prose and the findings open with the whole-change link', function (): void {
    $expands = approvedShapeExpands(approvedShapeAdf(approvedShapeSource()));
    $criteria = approvedShapeChildren($expands['✅ Akceptační kritéria']);
    $findings = approvedShapeChildren($expands['⚠️ Nálezy z kontroly kódu']);
    $opening = approvedShapeChildren($findings[0]);

    expect(array_column($criteria, 'type'))->toBe(['paragraph', 'paragraph'])
        ->and(array_column($findings, 'type'))->toBe(['paragraph', 'paragraph', 'bulletList'])
        ->and($opening[1])->toBe([
            'type' => 'text',
            'text' => 'kód změny na GitHubu',
            'marks' => [['type' => 'link', 'attrs' => ['href' => 'https://github.com/o/r/pull/7/files']]],
        ]);
});

test('every scenario converts to a list item of five paragraphs with a bold title and bold labels', function (): void {
    $expands = approvedShapeExpands(approvedShapeAdf(approvedShapeSource()));
    $scenarios = approvedShapeChildren($expands['⚠️ Testovací scénáře']);
    $items = approvedShapeChildren($scenarios[1]);
    $strong = [['type' => 'strong']];
    $labels = ['Předpoklad:', 'Kroky:', 'Očekávaný výsledek:', 'Výsledek testu:'];

    expect(array_column($scenarios, 'type'))->toBe(['paragraph', 'orderedList'])
        ->and($scenarios[1]['type'])->toBe('orderedList')
        ->and($items)->toHaveCount(2);

    foreach ($items as $item) {
        $paragraphs = approvedShapeChildren($item);

        expect(array_column($paragraphs, 'type'))->toBe(array_fill(0, 5, 'paragraph'));

        $title = approvedShapeChildren($paragraphs[0]);

        expect($title)->toHaveCount(3)
            ->and($title[0]['marks'] ?? null)->toBeIn(array_map(
                static fn (string $colour): array => [$strong[0], ['type' => 'textColor', 'attrs' => ['color' => $colour]]],
                ['#216e4e', '#946f00'],
            ))
            ->and($title[1])->toBe(['type' => 'text', 'text' => ' '])
            ->and($title[2]['marks'] ?? null)->toBeIn(array_map(
                static fn (string $colour): array => [['type' => 'textColor', 'attrs' => ['color' => $colour]]],
                ['#216e4e', '#946f00'],
            ));

        foreach ($labels as $position => $label) {
            $parts = approvedShapeChildren($paragraphs[$position + 1]);

            expect($parts[0])->toBe(['type' => 'text', 'text' => $label, 'marks' => $strong])
                ->and($parts[1])->not->toHaveKey('marks');
        }
    }

    $first = approvedShapeChildren(approvedShapeChildren($items[0])[0]);
    $second = approvedShapeChildren(approvedShapeChildren($items[1])[0]);

    expect($first[0]['text'])->toStartWith('⚠️ ')->and($second[0]['text'])->toStartWith('✅ ');
});

test('the marker paragraph follows the slot replacement and the slot never reaches the document', function (): void {
    $adf = approvedShapeAdf(approvedShapeMarked(approvedShapeSource()));
    $marker = approvedShapeChildren(approvedShapeExpands($adf)['Technická značka pro AI agenty']);

    expect($marker)->toHaveCount(1)
        ->and(approvedShapeChildren($marker[0]))->toBe([['type' => 'text', 'text' => APPROVED_SHAPE_MARKER, 'marks' => [['type' => 'em']]]])
        ->and(json_encode($adf, JSON_THROW_ON_ERROR))->not->toContain('agent-marker');
});

test('a line indented by exactly two spaces after a list item line is one more paragraph of that item', function (string $marker): void {
    $adf = approvedShapeAdf(implode("\n", [$marker . ' První', '  Druhý odstavec', '  *Třetí* odstavec', $marker . ' Další položka', '']));
    $items = approvedShapeChildren($adf['content'][0]);

    expect($adf['content'])->toHaveCount(1)
        ->and(approvedShapeChildren($items[0]))->toHaveCount(3)
        ->and(approvedShapeChildren($items[1]))->toHaveCount(1)
        ->and(approvedShapeChildren(approvedShapeChildren($items[0])[2])[0])->toBe(
            ['type' => 'text', 'text' => 'Třetí', 'marks' => [['type' => 'strong']]],
        );
})->with(['a numbered list' => ['#'], 'a bullet list' => ['*']]);

test('an indented line that does not follow a list item line keeps its old conversion', function (string $source, array $types): void {
    expect(array_column(approvedShapeAdf($source)['content'], 'type'))->toBe($types);
})->with([
    'a tab of indent' => ["# Položka\n\tOdsazený řádek\n", ['orderedList', 'paragraph']],
    'no list above' => ["Odstavec\n  Odsazený řádek\n", ['paragraph', 'paragraph']],
    'three spaces of indent' => ["# Položka\n   Odsazený řádek\n", ['orderedList', 'paragraph']],
]);

test('a colour span converts to the textColor mark beside its other marks, and a code span keeps its code mark alone', function (): void {
    $adf = approvedShapeAdf("* 🟡 {color:#946F00}*(tests):*{color} Text {color:#216e4e}{{kód}} a _důraz_{color}.\n");
    $parts = approvedShapeChildren(approvedShapeChildren(approvedShapeChildren($adf['content'][0])[0])[0]);
    $colour = ['type' => 'textColor', 'attrs' => ['color' => '#946f00']];
    $green = ['type' => 'textColor', 'attrs' => ['color' => '#216e4e']];

    expect($parts)->toBe([
        ['type' => 'text', 'text' => '🟡 '],
        ['type' => 'text', 'text' => '(tests):', 'marks' => [['type' => 'strong'], $colour]],
        ['type' => 'text', 'text' => ' Text '],
        ['type' => 'text', 'text' => 'kód', 'marks' => [['type' => 'code']]],
        ['type' => 'text', 'text' => ' a ', 'marks' => [$green]],
        ['type' => 'text', 'text' => 'důraz', 'marks' => [['type' => 'em'], $green]],
        ['type' => 'text', 'text' => '.'],
    ]);
});

test('a colour that is no six-digit hex value and an unclosed colour span stay literal text', function (string $source): void {
    $adf = approvedShapeAdf($source . "\n");

    expect(approvedShapeChildren($adf['content'][0]))->toBe([['type' => 'text', 'text' => $source]]);
})->with(['{color:red}text{color}', '{color:#ae2e2}text{color}', '{color:#ae2e24}text']);
