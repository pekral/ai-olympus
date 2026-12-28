<?php

declare(strict_types = 1);

use Symfony\Component\Process\Process;
use Tests\Support\ReportCheckRun;

function runJiraSummaryCheck(string $source, string $criteria, string $author = 'none', string $productOwner = 'none', string ...$arguments): Process
{
    return ReportCheckRun::over(
        [dirname(TEST_AI_TEAM_BINARY) . '/ai-review-engine', 'jira-comment'],
        $source,
        '--criteria',
        $criteria,
        '--author',
        $author,
        '--product-owner',
        $productOwner,
        ...jiraSummaryTaskArguments(),
        ...$arguments,
    );
}

function runJiraMergeReadinessCheck(string $source, string $criteria = 'present'): Process
{
    return ReportCheckRun::over(
        [dirname(TEST_AI_TEAM_BINARY) . '/ai-review-engine', 'jira-comment'],
        $source,
        '--shape',
        'merge-readiness',
        '--criteria',
        $criteria,
        ...jiraSummaryTaskArguments(),
    );
}

function jiraMergeReadinessSource(string $sections, string $marker = '_merge-readiness:actor=0123456789abcdef_'): string
{
    return "Ready to merge. I updated the retry limit. Nothing is merged or deployed.\n\n"
        . $sections . "\n\n{expand:Technical marker for AI agents}\n" . $marker . "\n{expand}\n";
}

function jiraMergeReadinessCriteria(): string
{
    return "{expand:✅ Acceptance criteria}\nThe retry limit matches the requirement.\n{expand}";
}

test('the Jira merge-readiness shape accepts a summary with just criteria and the marker', function (): void {
    $source = jiraMergeReadinessSource(jiraMergeReadinessCriteria());

    expect(runJiraMergeReadinessCheck($source)->getExitCode())->toBe(0);
});

test('the Jira merge-readiness shape accepts a single sentence when no criteria exist', function (): void {
    $source = jiraMergeReadinessSource("{expand:✅ Acceptance criteria}\nThe assignment states no acceptance criteria.\n{expand}");

    expect(runJiraMergeReadinessCheck($source, 'none')->getExitCode())->toBe(0);
});

test('the default Jira review still requires its full set of sections', function (): void {
    $source = jiraMergeReadinessSource(jiraMergeReadinessCriteria(), '{agent-marker}');
    $source = str_replace(' Nothing is merged or deployed.', '', $source);
    $process = runJiraSummaryCheck($source, 'present');

    expect($process->getExitCode())->toBe(2)
        ->and($process->getOutput())->toContain('expected 4 with a criteria section');
});

test('the Jira merge-readiness shape rejects invalid sections and markers', function (string $case, string $problem): void {
    $criteria = jiraMergeReadinessCriteria();
    $change = "{expand:What changed and what it affects}\n* Users can retry a request later.\n{expand}";
    $source = match ($case) {
        'empty' => jiraMergeReadinessSource($criteria . "\n\n{expand:What changed and what it affects}\n{expand}"),
        'marker' => jiraMergeReadinessSource($criteria, '{agent-marker}'),
        'order' => jiraMergeReadinessSource($change . "\n\n" . $criteria),
        'unknown' => jiraMergeReadinessSource($criteria . "\n\n{expand:Overview}\nOne fact.\n{expand}"),
        'criteria' => jiraMergeReadinessSource($change),
        'quality gate' => jiraMergeReadinessSource($criteria . "\n\n{expand:What changed and what it affects}\n* Quality gate passed.\n{expand}"),
        'placeholder' => jiraMergeReadinessSource($criteria . "\n\n{expand:✅ Findings from the code review}\nNo finding needs action.\n{expand}"),
        default => throw new InvalidArgumentException($case),
    };
    $process = runJiraMergeReadinessCheck($source);

    expect($process->getExitCode())->toBe(2)
        ->and($process->getOutput())->toContain($problem);
})->with([
    ['empty', 'expected a populated section'],
    ['marker', 'merge-readiness actor marker'],
    ['order', 'sections must follow the template order'],
    ['unknown', 'unexpected merge-readiness section'],
    ['criteria', 'requires an acceptance criteria section'],
    ['quality gate', 'merge-readiness summary omits technical merge evidence'],
    ['placeholder', 'merge-readiness findings require an actionable point'],
]);

const JIRA_SUMMARY_TEST_COLOURS = ['🔴' => '#ae2e24', '🟡' => '#946f00', '🟢' => '#216e4e'];

/**
 * The list line of a finding: its severity icon, then its change type in bold and in the muted colour of the icon.
 */
function jiraSummaryFindingLine(string $type, string $text, string $icon = '🔴'): string
{
    return '* ' . $icon . ' {color:' . JIRA_SUMMARY_TEST_COLOURS[$icon] . '}*(' . $type . '):*{color} ' . $text;
}

function jiraSummaryHowToFix(): string
{
    return '  *Jak opravit:* nová verze ji musí umět dokončit.';
}

function jiraSummaryFixHere(string $author = 'none'): string
{
    $request = $author === 'none'
        ? 'oprava je rychlá'
        : '[~accountid:' . $author . '] prosím tě oprav to v tomhle ticketu, oprava je rychlá';

    return '  *Opravit v tomhle ticketu:* ' . $request
        . ' a navazující úkol nenavrhuji.';
}

function jiraSummaryFollowUp(): string
{
    return '  *Navazující úkol:* oprava zabere víc času a sloučení nemusí blokovat. Úkol zatím nezakládám, založím ho, až bude potřeba.';
}

/**
 * A whole finding item: the list line, the paragraph "How to fix", and the decision.
 */
function jiraSummaryFinding(string $type, string $text, string $icon = '🔴', string $author = 'none'): string
{
    return implode("\n", [jiraSummaryFindingLine($type, $text, $icon), jiraSummaryHowToFix(), jiraSummaryFixHere($author)]);
}

/**
 * A question: the mention of the product owner starts its sentence, which then goes on in lower case.
 */
function jiraSummaryQuestion(string $text, string $productOwner = 'none'): string
{
    return '* ℹ️ *(question):* ' . ($productOwner === 'none' ? $text : '[~accountid:' . $productOwner . '] ' . mb_strtolower(
        mb_substr($text, 0, 1),
    ) . mb_substr($text, 1));
}

/**
 * The list line of the first finding of the fixture, the anchor that the tests replace.
 */
function jiraSummaryFirstFinding(): string
{
    return jiraSummaryFindingLine('bug', 'Blokuje sloučení: synchronizace zařazená starou verzí po nasazení selže. ' . jiraSummaryCodeLink());
}

/**
 * The first finding item of the fixture, with its paragraphs.
 */
function jiraSummaryFirstItem(): string
{
    return jiraSummaryFirstFinding() . "\n" . jiraSummaryHowToFix() . "\n" . jiraSummaryFixHere();
}

function jiraSummaryEarlierFinding(): string
{
    return jiraSummaryFindingLine('bug', 'Objednávka bez zákazníka selže.', '🟡');
}

/**
 * @return list<string>
 */
function jiraSummaryTaskArguments(): array
{
    return [
        '--repository',
        'acme/app',
        ...array_merge(...array_map(static fn (int $number): array => ['--pull-request', (string) $number], [27_625, 27_600, 11, 12])),
        '--jira-issue',
        'https://example.atlassian.net/browse/ACME-6720',
        '--revision',
        jiraSummaryRevision(),
    ];
}

function jiraSummaryRevision(): string
{
    return str_repeat('0123456789', 4);
}

function jiraSummaryUsage(): string
{
    return 'Usage: ai-review-engine jira-comment [--repeat-review | --shape merge-readiness] --criteria present|none';
}

function jiraSummaryString(mixed $value): string
{
    return is_string($value) ? $value : '';
}

/**
 * @return array<mixed>
 */
function jiraSummaryNodeField(mixed $node, string $field): array
{
    return is_array($node) && is_array($node[$field] ?? null) ? $node[$field] : [];
}

/**
 * @return list<string>
 */
function jiraSummaryPublishedTargets(mixed $node): array
{
    $links = array_filter(jiraSummaryNodeField($node, 'marks'), static fn (mixed $mark): bool => is_array($mark) && ($mark['type'] ?? null) === 'link');
    $mentionId = jiraSummaryString(jiraSummaryNodeField($node, 'attrs')['id'] ?? null);
    $mentions = is_array($node) && ($node['type'] ?? null) === 'mention' ? ['mention ' . $mentionId] : [];

    return [
        ...array_map(
            static fn (mixed $mark): string => 'link ' . jiraSummaryString(jiraSummaryNodeField($mark, 'attrs')['href'] ?? null),
            array_values($links),
        ),
        ...$mentions,
        ...array_merge([], ...array_map(jiraSummaryPublishedTargets(...), array_values(jiraSummaryNodeField($node, 'content')))),
    ];
}

/**
 * @return array<mixed>
 */
function jiraSummaryPublishedAdf(string $source): array
{
    $packageDir = dirname(__DIR__, 3);
    $process = new Process([TEST_AI_TEAM_BINARY, 'wiki-to-adf'], $packageDir);
    $process->setInput($source);
    $process->mustRun();

    $adf = json_decode($process->getOutput(), associative: true, flags: JSON_THROW_ON_ERROR);

    return is_array($adf) ? $adf : [];
}

function jiraSummaryAuthor(): string
{
    return '712020:a1b2c3d4e5f6-0a1b-4c2d-9e8f-a1b2c3d4e5f6';
}

function jiraSummaryProductOwner(): string
{
    return '712020:f6e5d4c3b2a1-0a1b-4c2d-9e8f-f6e5d4c3b2a1';
}

function jiraSummaryMentionVerdict(string $author, string $productOwner): string
{
    return 'Před sloučením zbývá opravit jeden rychlý bod a potvrdit jednu otázku. [~accountid:' . $author
        . '] prosím tě oprav bod označený „Opravit v tomhle ticketu“, [~accountid:' . $productOwner . '] potřebuju tvoje rozhodnutí k otázce níž.';
}

/**
 * The fixture with the author to fix the first finding and a question for the product owner, both mentioned where they act.
 */
function jiraSummaryWithMentions(string $author = '', string $productOwner = ''): string
{
    $author = $author === '' ? jiraSummaryAuthor() : $author;
    $productOwner = $productOwner === '' ? jiraSummaryProductOwner() : $productOwner;

    return jiraSummaryWithoutCriteria([
        jiraSummaryFirstItem() => jiraSummaryFirstFinding() . "\n" . jiraSummaryHowToFix() . "\n" . jiraSummaryFixHere($author) . "\n"
            . jiraSummaryQuestion('Má synchronizace přeskočit zrušené objednávky?', $productOwner),
        jiraSummaryVerdict() => jiraSummaryMentionVerdict($author, $productOwner),
    ]);
}

/**
 * @param array<string, string> $replace
 */
function jiraSummaryWithoutCriteria(array $replace = []): string
{
    $source = implode("\n", [
        jiraSummaryVerdict(),
        '',
        '{expand:✅ Akceptační kritéria}',
        'Zadání nemá výslovná kritéria, tak jsem změnu zkontroloval podle jeho popisu.',
        '{expand}',
        '{expand:⚠️ Nálezy z kontroly kódu}',
        jiraSummaryWholeChangeLine(27_625),
        '',
        jiraSummaryFirstItem(),
        '',
        'Z minulé kontroly pořád platí tenhle bod:',
        '',
        jiraSummaryEarlierFinding() . ' Autor odpověděl 10. 11. 2026 v komentáři [ACME-1|https://example.atlassian.net/browse/ACME-1]. '
            . '[Zobrazit v kódu →|https://github.com/acme/app/pull/27600/files#diff-ccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccR4]',
        jiraSummaryHowToFix(),
        jiraSummaryFollowUp(),
        '{expand}',
        '',
        '{expand:⚠️ Testovací scénáře}',
        ...jiraSummaryScenarios(),
        '{expand}',
        '{expand:Co se změnilo a co to ovlivní}',
        jiraSummaryChangesLine(),
        '* Připojení obchodu a synchronizace objednávek i kontaktů zůstávají beze změny.',
        '{expand}',
        jiraSummaryMarkerBlock(),
        '',
    ]);

    return str_replace(array_keys($replace), array_values($replace), $source);
}

function jiraSummaryWholeChangeLine(int $pullRequest): string
{
    return 'Celou změnu si můžeš projít tady: [kód změny na GitHubu|https://github.com/acme/app/pull/' . $pullRequest . '/files]';
}

/**
 * @return list<string>
 */
function jiraSummaryScenarios(): array
{
    return [
        'Pro testera a pro agenta interaktivního testování. U každého scénáře je výsledek interaktivního testu.',
        '# {color:#946f00}*⚠️ Nové objednávky se po synchronizaci zobrazí v seznamu.*{color} '
            . '{color:#946f00}(lokálně: ano){color}',
        '  *Předpoklad:* Účet s napojeným obchodem a jednou novou objednávkou.',
        '  *Kroky:* Spusťte synchronizaci a otevřete seznam objednávek.',
        '  *Očekávaný výsledek:* Nová objednávka je v seznamu právě jednou.',
        '  *Výsledek testu:* interaktivní test neproběhl, scénář není ověřený.',
    ];
}

function jiraSummaryScenarioReport(): string
{
    return json_encode([
        'head' => jiraSummaryRevision(),
        'round' => 'round-1',
        'scenarios' => [
            [
                'channel' => 'browser',
                'exception' => null,
                'id' => 'new-orders',
                'input' => 'synchronizace objednávek',
                'observation' => 'Neprošlo, nová objednávka v seznamu chyběla.',
                'scenario' => 'Nové objednávky se po synchronizaci zobrazí v seznamu.',
                'verdict' => 'Failed',
            ],
        ],
    ], JSON_THROW_ON_ERROR);
}

function jiraSummaryCodeLink(): string
{
    return '[Zobrazit v kódu →|https://github.com/acme/app/pull/27625/files#diff-' . hash('sha256', 'src/Sync/OrderSync.php') . 'R42]';
}

function jiraSummaryChangesLine(): string
{
    return '* „Refresh products“ nyní aktualizuje jen produkty.';
}

function jiraSummaryMarkerBlock(): string
{
    return "{expand:Technická značka pro AI agenty}\n{agent-marker}\n{expand}";
}

function jiraSummaryVerdict(): string
{
    return 'Za mě je to skoro hotové, ale zatím to nejde nasadit. '
        . 'Sloučení blokuje jeden bod z kontroly kódu níž: synchronizace po nasazení selže.';
}

function jiraSummaryWithCriteria(): string
{
    return str_replace(
        "{expand:✅ Akceptační kritéria}\nZadání nemá výslovná kritéria, tak jsem změnu zkontroloval podle jeho popisu.",
        "{expand:⚠️ Akceptační kritéria}\nProšel jsem změnu na stejné verzi a pustil kontroly, všechny prošly.\n"
            . '* Hromadné odeslání nad 500 příjemců není ověřené. Kdo může takové odeslání spustit?',
        jiraSummaryWithoutCriteria(),
    );
}

function jiraSummaryTwoPullRequestsCriteria(): string
{
    return "{expand:⚠️ Akceptační kritéria}\nProšel jsem obě části na stejných verzích.\n* Hromadné odeslání vyžaduje opravu.\n{expand}";
}

function jiraSummaryForTwoPullRequests(): string
{
    $group = static fn (int $number): string => implode("\n", [
        'h3. PR #' . $number . ' — Synchronizuje nové objednávky a plní kritérium 1',
        '',
        '{expand:✅ Nálezy z kontroly kódu}',
        jiraSummaryWholeChangeLine($number),
        'Kontrola nenašla žádný bod k vyřešení.',
        '{expand}',
        '',
        '{expand:⚠️ Testovací scénáře}',
        ...jiraSummaryScenarios(),
        '{expand}',
        '{expand:Co se změnilo a co to ovlivní}',
        '* Synchronizace obchodu nově zpracuje jen nové objednávky.',
        '{expand}',

    ]);

    return implode("\n\n", [
        jiraSummaryVerdict(),
        jiraSummaryTwoPullRequestsCriteria(),
        $group(11),
        $group(12),
        jiraSummaryMarkerBlock(),
    ]);
}

test('the scenario report binds only its named pull-request group in a grouped Jira source', function (): void {
    $report = tempnam(sys_get_temp_dir(), 'ai-olympus-scenarios-');
    expect($report)->not->toBeFalse();
    file_put_contents($report, jiraSummaryScenarioReport());
    $failure = str_replace(
        [
            '# {color:#946f00}*⚠️ Nové objednávky se po synchronizaci zobrazí v seznamu.*{color} {color:#946f00}(lokálně: ano){color}',
            '  *Výsledek testu:* interaktivní test neproběhl, scénář není ověřený.',
        ],
        [
            '# {color:#ae2e24}*❌ Nové objednávky se po synchronizaci zobrazí v seznamu.*{color} {color:#ae2e24}(lokálně: ano){color}',
            '  *Výsledek testu:* Neprošlo, nová objednávka v seznamu chyběla.',
        ],
        jiraSummaryForTwoPullRequests(),
    );

    try {
        $accepted = runJiraSummaryCheck(
            $failure,
            'present',
            'none',
            'none',
            '--scenario-report',
            $report,
            '--scenario-pull-request',
            '12',
        );
        $otherGroupChanged = (string) preg_replace(
            '/(h3\. PR #11.*?\*Výsledek testu:\* )Neprošlo, nová objednávka v seznamu chyběla\./su',
            '$1změněný výsledek.',
            $failure,
        );
        $selectedGroupChanged = (string) preg_replace(
            '/(h3\. PR #12.*?\*Výsledek testu:\* )Neprošlo, nová objednávka v seznamu chyběla\./su',
            '$1změněný výsledek.',
            $failure,
        );
        $otherGroupAccepted = runJiraSummaryCheck(
            $otherGroupChanged,
            'present',
            'none',
            'none',
            '--scenario-report',
            $report,
            '--scenario-pull-request',
            '12',
        );
        $rejected = runJiraSummaryCheck(
            $selectedGroupChanged,
            'present',
            'none',
            'none',
            '--scenario-report',
            $report,
            '--scenario-pull-request',
            '12',
        );

        expect($accepted->getExitCode())->toBe(0)
            ->and($otherGroupAccepted->getExitCode())->toBe(0)
            ->and($rejected->getExitCode())->toBe(2)
            ->and($rejected->getOutput())->toContain('Test result does not match the accepted observation');
    } finally {
        unlink($report);
    }
});

test('a grouped summary cannot hide a blocker behind a green findings title', function (): void {
    $source = str_replace('{expand:⚠️ Nálezy z kontroly kódu}', '{expand:✅ Nálezy z kontroly kódu}', jiraSummaryWithCriteria());
    $process = runJiraSummaryCheck($source, 'present');

    expect($process->getExitCode())->toBe(2)->and($process->getOutput())->toContain('warning title for an open finding');
});

test('a general pull request link is refused inside the impact summary', function (string $suffix): void {
    $source = jiraSummaryWithoutCriteria([jiraSummaryChangesLine() => '* [Celá změna|https://github.com/acme/app/pull/27625' . $suffix . ']']);
    $process = runJiraSummaryCheck($source, 'none');

    expect($process->getExitCode())->toBe(2)->and($process->getOutput())->toContain('violation: links:');
})->with(['', '/files']);

test('a question for a human keeps the pending findings title', function (): void {
    $question = jiraSummaryWithoutCriteria([jiraSummaryFirstItem() => jiraSummaryQuestion('Má synchronizace přeskočit zrušené objednávky?')]);
    $green = runJiraSummaryCheck(str_replace('{expand:⚠️ Nálezy', '{expand:✅ Nálezy', $question), 'none');

    expect(runJiraSummaryCheck($question, 'none')->getExitCode())->toBe(0)
        ->and($green->getExitCode())->toBe(2)
        ->and($green->getOutput())->toContain('warning title for an open finding');
});

test('an attributed thread answer closes the question and links the original response', function (): void {
    $reply = 'https://example.atlassian.net/browse/ACME-6720?focusedCommentId=123';
    $question = jiraSummaryQuestion('Má synchronizace přeskočit zrušené objednávky?', jiraSummaryProductOwner());
    $answer = '  ✅ *Odpověď* (Anna Nová, 30. 11.): zrušené objednávky se přeskočí. [Odpověď ve vlákně|' . $reply . ']';
    $source = jiraSummaryWithoutCriteria([
        jiraSummaryVerdict() => 'Otázka k synchronizaci je zodpovězená.',
        jiraSummaryFirstItem() => $question . "\n" . $answer,
    ]);
    $source = (string) preg_replace('/\nZ minulé kontroly pořád platí tenhle bod:.*?(?=\n\{expand\})/su', '', $source);
    $source = str_replace('{expand:⚠️ Nálezy', '{expand:✅ Nálezy', $source);
    $accepted = runJiraSummaryCheck($source, 'none', productOwner: jiraSummaryProductOwner());

    expect($accepted->getExitCode())->toBe(0, $accepted->getOutput())
        ->and(jiraSummaryPublishedTargets(jiraSummaryPublishedAdf($source)))
        ->toContain('link ' . $reply, 'mention ' . jiraSummaryProductOwner());

    $otherIssue = runJiraSummaryCheck(str_replace('ACME-6720?focusedCommentId', 'ACME-6721?focusedCommentId', $source), 'none');
    expect($otherIssue->getExitCode())->toBe(2)
        ->and($otherIssue->getOutput())->toContain('links: a link points into a pull request');

    $unattributed = runJiraSummaryCheck(str_replace(' (Anna Nová, 30. 11.)', '', $source), 'none');
    expect($unattributed->getExitCode())->toBe(2)
        ->and($unattributed->getOutput())->toContain('warning title for an open finding');
});

test('a follow-up keeps closed questions recognizable without keeping their sections open', function (): void {
    $reply = 'https://example.atlassian.net/browse/ACME-6720?focusedCommentId=123';
    $question = jiraSummaryQuestion('Má synchronizace přeskočit zrušené objednávky? Blokuje sloučení.', jiraSummaryProductOwner());
    $answer = '  ✅ *Odpověď* (Anna Nová, 30. 11.): zrušené objednávky se přeskočí. '
        . 'Kód to splňuje. Sloučení to neblokuje. [Odpověď ve vlákně|' . $reply . ']';
    $source = jiraSummaryWithoutCriteria([
        jiraSummaryVerdict() => 'V druhém kole jsem ověřil opravenou synchronizaci. Nic není sloučené ani nasazené.',
        jiraSummaryFirstItem() => $question . "\n" . $answer,
    ]);
    $source = (string) preg_replace('/\nZ minulé kontroly pořád platí tenhle bod:.*?(?=\n\{expand\})/su', '', $source);
    $source = str_replace('{expand:⚠️ Nálezy', '{expand:✅ Nálezy', $source);
    $source = str_replace(
        'Zadání nemá výslovná kritéria, tak jsem změnu zkontroloval podle jeho popisu.',
        "Prošel jsem dohodnuté chování.\n* Má synchronizace přeskočit zrušené objednávky?\n" . $answer,
        $source,
    );

    $accepted = ReportCheckRun::over(
        [dirname(TEST_AI_TEAM_BINARY) . '/ai-review-engine', 'jira-comment'],
        $source,
        '--repeat-review',
        '--criteria',
        'present',
        '--product-owner',
        jiraSummaryProductOwner(),
        ...jiraSummaryTaskArguments(),
    );
    $stillBlocking = ReportCheckRun::over(
        [dirname(TEST_AI_TEAM_BINARY) . '/ai-review-engine', 'jira-comment'],
        str_replace('Sloučení to neblokuje.', 'Sloučení to blokuje.', $source),
        '--repeat-review',
        '--criteria',
        'present',
        '--product-owner',
        jiraSummaryProductOwner(),
        ...jiraSummaryTaskArguments(),
    );

    expect($accepted->getExitCode())->toBe(0, $accepted->getOutput())
        ->and($stillBlocking->getExitCode())->toBe(2)
        ->and($stillBlocking->getOutput())->toContain('warning title for an open finding', 'criteria title must show a warning');
});

test('the questions-only Jira check requires each question to address its owner or PR author', function (string $addition, int $exit): void {
    $owner = jiraSummaryProductOwner();
    $source = '[~accountid:' . $owner . '] údaje se obnovují v poledne. Navrhuju polední obnovu zachovat. Souhlasíš?'
        . "\n\n[~accountid:example-author] Jak ověříme jiný termín u Free účtů?" . $addition . "\n";
    $process = ReportCheckRun::over(
        [dirname(TEST_AI_TEAM_BINARY) . '/ai-review-engine', 'jira-comment'],
        $source,
        '--questions-only',
        '--product-owner',
        $owner,
        '--author',
        'example-author',
    );

    expect($process->getExitCode())->toBe($exit, $process->getOutput());
})->with([
    'a bullet' => ["\n\n* Další krok. Navrhuju pokračovat. Souhlasíš?", 2],
    'a footer or link' => ["\n\n[Odkaz|https://example.com]", 2],
    'a heading' => ["\n\nh2. Závěr", 2],
    'a merge verdict' => ["\n\nAni jedno sloučení neblokuje.", 2],
    'an unconfirmed recipient' => ["\n\n[~accountid:other] Jak ověříme mezní datum?", 2],
    'a summary paragraph' => ["\n\nReport jsem aktualizoval.", 2],
    'one comment with two questions' => ['', 0],
]);

test('the full visible group heading allows 255 Unicode characters in plain text', function (string $suffix, int $expected): void {
    $prefix = 'PR #11 — ';
    $heading = $prefix . str_repeat('ř', 255 - mb_strlen($prefix)) . $suffix;
    $source = str_replace($prefix . 'Synchronizuje nové objednávky a plní kritérium 1', $heading, jiraSummaryForTwoPullRequests());

    expect(runJiraSummaryCheck($source, 'present')->getExitCode())->toBe($expected);
})->with([['', 0], ['ě', 2], ['{{název}}', 2]]);

test('a shared blocker reaches its group without duplicating the finding', function (): void {
    $source = str_replace('h3. PR #11', "{expand:⚠️ Nálezy z kontroly kódu}\n" . jiraSummaryFinding('bug', 'PR #11 a PR #12 sdílejí chybu. '
        . jiraSummaryCodeLink()) . "\nPR #12 — {{Synchronizace}} čeká na samostatnou kontrolu.\n{expand}\nh3. PR #11", jiraSummaryForTwoPullRequests());
    $source = str_replace('{expand:✅ Nálezy z kontroly kódu}', '{expand:⚠️ Nálezy z kontroly kódu}', $source);

    expect(runJiraSummaryCheck($source, 'present')->getExitCode())->toBe(0)
        ->and(
            runJiraSummaryCheck(str_replace('PR #12 — {{Synchronizace}} čeká', 'PR #999 — {{Synchronizace}} čeká', $source), 'present')->getExitCode(),
        )->toBe(
            2,
        );
});

test('a JIRA summary in the shape of the template passes the check', function (string $source, string $criteria): void {
    $process = runJiraSummaryCheck($source, $criteria);

    expect($process->getOutput())->toBe('')
        ->and($process->getExitCode())->toBe(0);
})->with([
    'all criteria met or no criteria stated' => [jiraSummaryWithoutCriteria(), 'none'],
    'an open criterion' => [jiraSummaryWithCriteria(), 'present'],
    'a stack with a shared point above the groups' => [
        str_replace(
            jiraSummaryTwoPullRequestsCriteria(),
            "{expand:⚠️ Akceptační kritéria}\nProšel jsem obě části.\n* Objednávka selže.\n{expand}\n"
                . "{expand:⚠️ Nálezy z kontroly kódu}\n" . jiraSummaryFinding(
                    'bug',
                    'Obě části synchronizace (PR #11 a PR #12) po nasazení selžou.',
                ) . "\n{expand}",
            str_replace('{expand:✅ Nálezy', '{expand:⚠️ Nálezy', jiraSummaryForTwoPullRequests()),
        ),
        'present',
    ],
    'two pull requests' => [jiraSummaryForTwoPullRequests(), 'present'],
]);

test('technical screenshot slots never render in a JIRA summary', function (): void {
    $source = jiraSummaryWithoutCriteria();
    $withSlots = (string) preg_replace(
        '/^(\* 🔴 \{color:#ae2e24\}\*\(bug\):\*\{color\}.*)$/mu',
        "$1\n{screenshot:f-0123456789abcdef:base}\n{screenshot:f-0123456789abcdef:head}",
        $source,
        1,
    );
    $process = runJiraSummaryCheck($withSlots, 'none');

    expect($process->getExitCode())->toBe(2)
        ->and($process->getOutput())->toContain('technical template content');
});

test('a summary that passes the check converts to ADF with no wiki markup left', function (): void {
    $packageDir = dirname(__DIR__, 3);
    $process = new Process([TEST_AI_TEAM_BINARY, 'wiki-to-adf'], $packageDir);
    $process->setInput(jiraSummaryWithMentions());
    $process->mustRun();

    /** @var array{content: list<array{type: string}>} $adf */
    $adf = json_decode($process->getOutput(), associative: true, flags: JSON_THROW_ON_ERROR);

    expect(array_column($adf['content'], 'type')[0])->toBe('paragraph')
        ->and(str_contains($process->getOutput(), 'h2.'))->toBeFalse()
        ->and(str_contains($process->getOutput(), '{expand'))->toBeFalse()
        ->and(str_contains($process->getOutput(), '"type": "expand"'))->toBeTrue()
        ->and(str_contains($process->getOutput(), '"id": "' . jiraSummaryAuthor() . '"'))->toBeTrue();
});

test('the acceptance criteria carry no call to the author of the changes', function (string $source): void {
    $process = runJiraSummaryCheck($source, 'present');

    expect($process->getExitCode())->toBe(2)
        ->and($process->getOutput())->toContain('violation: criteria: the block calls on nobody: ' . jiraSummaryAuthorCall());
})->with([
    'one pull request' => [str_replace(
        "ověřené. Kdo může takové odeslání spustit?\n",
        "ověřené. Kdo může takové odeslání spustit?\n\n" . jiraSummaryAuthorCall() . "\n",
        jiraSummaryWithCriteria(),
    ),
    ],
    'two pull requests' => [str_replace("vyžaduje opravu.\n", "vyžaduje opravu.\n" . jiraSummaryAuthorCall() . "\n", jiraSummaryForTwoPullRequests())],
]);

function jiraSummaryAuthorCall(): string
{
    return '[~accountid:712020:a1b2c3d4e5f6-0a1b-4c2d-9e8f-a1b2c3d4e5f6], potvrď prosím nález a oprav ho, nebo ho v odpovědi vyvrať.';
}

test('every finding opens with its severity icon and its coloured change type, the old plain type is refused', function (string $replacement): void {
    $process = runJiraSummaryCheck(jiraSummaryWithoutCriteria([jiraSummaryFirstFinding() => $replacement]), 'none');

    expect($process->getExitCode())->toBe(2)
        ->and($process->getOutput())->toContain('violation: findings: a finding opens with its severity icon and its coloured type, '
            . 'for example 🔴 {color:#ae2e24}*(bug):*{color}, and a question with ℹ️ *(question):*: ' . $replacement);
})->with([
    'an unknown type' => ['* 🔴 {color:#ae2e24}*(chore):*{color} Blokuje sloučení.'],
    'a question with a colour' => ['* ℹ️ {color:#ae2e24}*(question):*{color} Blokuje sloučení.'],
    'a question without its icon' => ['* *(question):* Blokuje sloučení.'],
    'a type that is not bold' => ['* 🔴 {color:#ae2e24}(bug):{color} Blokuje sloučení.'],
    'a type with no colour' => ['* 🔴 *(bug):* Blokuje sloučení.'],
    'no type' => ['* Blokuje sloučení.'],
    'the icon after the type' => ['* {color:#ae2e24}*(bug):*{color} 🔴 Blokuje sloučení.'],
    'the old plain type' => ['* *(bug):* Blokuje sloučení.'],
]);

test('the type of a finding carries the muted colour of its icon', function (string $icon, string $colour): void {
    $line = '* ' . $icon . ' {color:' . $colour . '}*(bug):*{color} Blokuje sloučení.';
    $process = runJiraSummaryCheck(jiraSummaryWithoutCriteria([jiraSummaryFirstFinding() => $line]), 'none');

    expect($process->getExitCode())->toBe(2)
        ->and($process->getOutput())->toContain(
            'violation: findings: the type of a finding has the colour of its icon, 🔴 #ae2e24, 🟡 #946f00, 🟢 #216e4e: ' . $line,
        );
})->with([
    'a green icon with a loud colour' => ['🟢', '#00ff00'],
    'a red icon with the yellow colour' => ['🔴', '#946f00'],
    'a yellow icon with the green colour' => ['🟡', '#216e4e'],
]);

test('every change type and every severity the shape names passes the check', function (string $type, string $icon): void {
    $process = runJiraSummaryCheck(
        jiraSummaryWithoutCriteria([jiraSummaryFirstFinding() => jiraSummaryFindingLine($type, 'Blokuje sloučení.', $icon)]),
        'none',
    );

    expect($process->getOutput())->toBe('')
        ->and($process->getExitCode())->toBe(0);
})->with(['security', 'bug', 'tests', 'refactor', 'performance', 'documentation'])->with(['🔴', '🟡']);

test('the findings are ordered by severity, then by type, and the questions come last', function (string $replacement): void {
    $process = runJiraSummaryCheck(jiraSummaryWithoutCriteria([jiraSummaryFirstItem() => $replacement]), 'none');

    expect($process->getExitCode())->toBe(2)
        ->and($process->getOutput())->toContain(
            'violation: findings: order the findings by severity, highest first, then by type security, bug, tests, refactor, performance, '
                . 'documentation, and put the questions last: ',
        );
})->with([
    'a bug after a refactor of the same severity' => [
        jiraSummaryFinding('refactor', 'Kód se opakuje.') . "\n" . jiraSummaryFinding('bug', 'Selže.'),
    ],
    'a finding after a question' => [jiraSummaryQuestion('Platí to?') . "\n" . jiraSummaryFinding('bug', 'Selže.', '🟢')],
    'a red finding after a yellow one' => [jiraSummaryFinding('refactor', 'Kód se opakuje.', '🟡') . "\n" . jiraSummaryFinding('bug', 'Selže.')],
    'a security point after a test' => [jiraSummaryFinding('tests', 'Chybí test.') . "\n" . jiraSummaryFinding('security', 'Únik.')],
    'a yellow finding after a green one' => [jiraSummaryFinding('bug', 'Text.', '🟢') . "\n" . jiraSummaryFinding('bug', 'Selže.', '🟡')],
]);

test('findings keep their order inside one severity and type, and the order restarts for the earlier points', function (string $replacement): void {
    $process = runJiraSummaryCheck(jiraSummaryWithoutCriteria([jiraSummaryFirstItem() => $replacement]), 'none');

    expect($process->getOutput())->toBe('')
        ->and($process->getExitCode())->toBe(0);
})->with([
    'a finding and then two questions' => [
        jiraSummaryFinding('bug', 'Selže.', '🟢') . "\n" . jiraSummaryQuestion('Platí to?') . "\n" . jiraSummaryQuestion('A tohle?'),
    ],
    'a green refactor above an earlier yellow bug' => [jiraSummaryFinding('refactor', 'Kód se opakuje.', '🟢')],
    'a red refactor before a yellow bug' => [jiraSummaryFinding('refactor', 'Kód se opakuje.') . "\n" . jiraSummaryFinding('bug', 'Selže.', '🟡')],
    'a yellow security point before a yellow bug' => [
        jiraSummaryFinding('security', 'Citlivé soubory nejsou chráněné.', '🟡') . "\n" . jiraSummaryFinding('bug', 'Selže.', '🟡'),
    ],
    'two bugs in their original order' => [jiraSummaryFinding('bug', 'Druhý bod.') . "\n" . jiraSummaryFinding('bug', 'Selže.')],
]);

test('every finding but a question carries the paragraph How to fix and then its decision', function (string $replacement, string $line): void {
    $process = runJiraSummaryCheck(jiraSummaryWithoutCriteria([jiraSummaryFirstItem() => $replacement]), 'none');

    expect($process->getExitCode())->toBe(2)
        ->and($process->getOutput())->toContain(
            'violation: findings: a finding of the change has the paragraph "How to fix" and then "Fix in this ticket" or "Follow-up task"',
        )
        ->and($process->getOutput())->toContain($line);
})->with([
    'a follow-up that does not say the task is not created yet' => [
        jiraSummaryFirstFinding() . "\n" . jiraSummaryHowToFix() . "\n  *Navazující úkol:* založím ho hned.",
        jiraSummaryFirstFinding(),
    ],
    'a question with a paragraph How to fix' => [
        jiraSummaryQuestion('Platí to?') . "\n" . jiraSummaryHowToFix(),
        '* ℹ️ *(question):* Platí to?',
    ],
    'no decision' => [jiraSummaryFirstFinding() . "\n" . jiraSummaryHowToFix(), jiraSummaryFirstFinding()],
    'no paragraph How to fix' => [jiraSummaryFirstFinding() . "\n" . jiraSummaryFixHere(), jiraSummaryFirstFinding()],
    'the decision before How to fix' => [jiraSummaryFirstFinding() . "\n" . jiraSummaryFixHere() . "\n" . jiraSummaryHowToFix(), jiraSummaryFirstFinding()],
]);

test('a follow-up task closes with the sentence that the task is not created yet, in either language', function (string $decision): void {
    $process = runJiraSummaryCheck(
        jiraSummaryWithoutCriteria([
            jiraSummaryFirstItem() => str_replace(['🔴', '#ae2e24'], ['🟡', '#946f00'], jiraSummaryFirstFinding())
                . "\n  *How to fix:* keep the order.\n" . $decision,
        ]),
        'none',
    );

    expect($process->getOutput())->toBe('')
        ->and($process->getExitCode())->toBe(0);
})->with([
    'Czech' => [jiraSummaryFollowUp()],
    'English' => ['  *Follow-up task:* the fix takes longer. I am not creating the task yet, I will create it when it is needed.'],
    'English fix in this ticket' => ['  *Fix in this ticket:* the fix is quick.'],
]);

test('a point an existing task already handles is one linked sentence of the opening paragraph and no finding', function (): void {
    $opening = jiraSummaryVerdict() . ' Přesun logiky synchronizace řeší už založený úkol [ACME-77|https://example.atlassian.net/browse/ACME-77].';
    $process = runJiraSummaryCheck(str_replace(jiraSummaryVerdict(), $opening, jiraSummaryWithoutCriteria()), 'none');

    expect($process->getOutput())->toBe('')
        ->and($process->getExitCode())->toBe(0);
});

test('a verified external fix is shown as a neutral dependency in the findings', function (): void {
    $issue = 'https://example.atlassian.net/browse/ACME-77';
    $fix = 'https://github.com/acme/app/pull/42';
    $row = '* Řeší se v jiném úkolu. [ACME-77|' . $issue . '] [PR #42|' . $fix . ']'
        . ' Tento PR lze sloučit až po sloučení opravy.'
        . ' V JIRA chybí vazba. Správce úkolu ji doplní v části Propojené položky.';
    $source = jiraSummaryWithoutCriteria([
        jiraSummaryVerdict() => 'Sloučení čeká na opravu v jiném úkolu.',
        jiraSummaryFirstItem() => $row,
    ]);
    $verified = ['--known-fix', 'pending:missing=' . $issue . '|' . $fix];

    $accepted = ReportCheckRun::over(
        [dirname(TEST_AI_TEAM_BINARY) . '/ai-review-engine', 'jira-comment'],
        $source,
        '--criteria',
        'none',
        ...$verified,
        ...jiraSummaryTaskArguments(),
    );
    $unverified = runJiraSummaryCheck($source, 'none');
    $annotated = ReportCheckRun::over(
        [dirname(TEST_AI_TEAM_BINARY) . '/ai-review-engine', 'jira-comment'],
        str_replace($row, $row . "\n" . jiraSummaryHowToFix(), $source),
        '--criteria',
        'none',
        ...$verified,
        ...jiraSummaryTaskArguments(),
    );

    $misleadingVerdict = ReportCheckRun::over(
        [dirname(TEST_AI_TEAM_BINARY) . '/ai-review-engine', 'jira-comment'],
        str_replace('Sloučení čeká na opravu v jiném úkolu.', 'Před sloučením zbývá opravit jeden rychlý bod.', $source),
        '--criteria',
        'none',
        ...$verified,
        ...jiraSummaryTaskArguments(),
    );

    expect($accepted->getExitCode())->toBe(0)
        ->and($unverified->getExitCode())->toBe(2)
        ->and($annotated->getExitCode())->toBe(2)
        ->and($misleadingVerdict->getExitCode())->toBe(2)
        ->and($misleadingVerdict->getOutput())->toContain('an external fix does not count as a fix in this ticket');
});

test('a finding cannot assign its fix to a different task and tell the author to fix it here', function (): void {
    $source = jiraSummaryWithoutCriteria([
        jiraSummaryHowToFix() => '  *Jak opravit:* Opravu řeší [ACME-77|https://example.atlassian.net/browse/ACME-77].',
    ]);

    $process = runJiraSummaryCheck($source, 'none');

    expect($process->getExitCode())->toBe(2)
        ->and($process->getOutput())->toContain('a fix in this ticket cannot point to another task');
});

test('a defect already on the default branch carries only the follow-up proposal', function (string $paragraphs, int $exit): void {
    $process = runJiraSummaryCheck(jiraSummaryWithoutCriteria([jiraSummaryFirstItem() => jiraSummaryFirstFinding() . $paragraphs]), 'none');

    expect($process->getExitCode())->toBe($exit);
})->with([
    'no paragraph at all' => ['', 2],
    'only a fix in this ticket' => ["\n" . jiraSummaryFixHere(), 2],
    'only the follow-up task' => [
        "\n  *Navazující úkol:* chyba je už v masteru, navrhuji ji řešit samostatně."
            . ' Úkol zatím nezakládám, založím ho, až bude potřeba.',
        0,
    ],
]);

test('the fix stands in its own paragraph and never in the finding text', function (): void {
    $line = jiraSummaryFindingLine('bug', 'Selže. Oprava: nová verze ji musí umět dokončit.');
    $process = runJiraSummaryCheck(jiraSummaryWithoutCriteria([jiraSummaryFirstFinding() => $line]), 'none');

    expect($process->getExitCode())->toBe(2)
        ->and($process->getOutput())->toContain('violation: findings: the fix stands in the paragraph "How to fix", never in the finding text: ' . $line);
});

test('the findings block carries no closing summary', function (): void {
    $process = runJiraSummaryCheck(
        jiraSummaryWithoutCriteria([jiraSummaryFollowUp() . "\n{expand}" => jiraSummaryFollowUp() . "\nCelkově zbývá opravit dva body.\n{expand}"]),
        'none',
    );

    expect($process->getExitCode())->toBe(2)
        ->and($process->getOutput())->toContain(
            'violation: findings: the block carries no closing summary, the opening paragraph holds it: Celkově zbývá opravit dva body.',
        );
});

test('the author and the product owner are mentioned exactly where they act', function (): void {
    $process = runJiraSummaryCheck(jiraSummaryWithMentions(), 'none', jiraSummaryAuthor(), jiraSummaryProductOwner());

    expect($process->getOutput())->toBe('')
        ->and($process->getExitCode())->toBe(0);
});

test('without a confirmed account the person is not mentioned at all', function (): void {
    $source = jiraSummaryWithoutCriteria([
        jiraSummaryFirstItem() => jiraSummaryFirstItem() . "\n" . jiraSummaryQuestion('Platí to?'),
    ]);
    $mentioned = jiraSummaryWithMentions();

    expect(runJiraSummaryCheck($source, 'none')->getExitCode())->toBe(0)
        ->and(runJiraSummaryCheck($mentioned, 'none', jiraSummaryAuthor())->getOutput())
        ->toContain('violation: mention: every mention is the author of the changes or the product owner: "' . jiraSummaryProductOwner() . '"')
        ->and(runJiraSummaryCheck($mentioned, 'none', 'none', jiraSummaryProductOwner())->getOutput())
        ->toContain('violation: mention: every mention is the author of the changes or the product owner: "' . jiraSummaryAuthor() . '"');
});

test('a confirmed tester can own an in-report question without becoming a project-wide recipient', function (): void {
    $tester = '712020:tester';
    $question = jiraSummaryQuestion('Ověří tester obnovení po timeoutu?', $tester);
    $source = jiraSummaryWithoutCriteria([
        jiraSummaryVerdict() => '[~accountid:' . $tester . '] prosím ověř otázku níž.',
        jiraSummaryFirstItem() => jiraSummaryFirstItem() . "\n" . $question,
    ]);
    $accepted = ReportCheckRun::over(
        [dirname(TEST_AI_TEAM_BINARY) . '/ai-review-engine', 'jira-comment'],
        $source,
        '--criteria',
        'none',
        '--tester',
        $tester,
        ...jiraSummaryTaskArguments(),
    );
    $unconfirmed = runJiraSummaryCheck($source, 'none');

    expect($accepted->getExitCode())->toBe(0, $accepted->getOutput())
        ->and($unconfirmed->getExitCode())->toBe(2)
        ->and($unconfirmed->getOutput())->toContain('every mention is the author of the changes or the product owner');
});

test('a mention stands only where an action is expected', function (string $search, string $replacement, string $violation): void {
    $source = str_replace($search, $replacement, jiraSummaryWithMentions());
    $process = runJiraSummaryCheck($source, 'none', jiraSummaryAuthor(), jiraSummaryProductOwner());

    expect($process->getExitCode())->toBe(2)
        ->and($process->getOutput())->toContain('violation: mention: ' . $violation);
})->with([
    'a line Fix in this ticket without the author' => [
        jiraSummaryFixHere(jiraSummaryAuthor()),
        jiraSummaryFixHere(),
        'a line "Fix in this ticket" starts with the mention of the author: ' . jiraSummaryFixHere(),
    ],
    'a mention inside a sentence of the opening paragraph' => [
        ', [~accountid:' . jiraSummaryProductOwner() . '] potřebuju',
        ' a [~accountid:' . jiraSummaryProductOwner() . '] potřebuju',
        'only the opening paragraph, a line "Fix in this ticket" and a question mention anyone: Před',
    ],
    'a mention in the test scenarios' => [
        '  *Kroky:* Spusťte',
        '  *Kroky:* [~accountid:' . jiraSummaryAuthor() . '] Spusťte',
        'only the opening paragraph, a line "Fix in this ticket" and a question mention anyone:   *Kroky:*',
    ],
    'a mention in what changed' => [
        jiraSummaryChangesLine(),
        jiraSummaryChangesLine() . ' [~accountid:' . jiraSummaryProductOwner() . ']',
        'only the opening paragraph, a line "Fix in this ticket" and a question mention anyone: ' . jiraSummaryChangesLine(),
    ],
    'a mention on a follow-up line' => [
        jiraSummaryFollowUp(),
        str_replace(' Úkol zatím', ' [~accountid:' . jiraSummaryAuthor() . '] Úkol zatím', jiraSummaryFollowUp()),
        'only the opening paragraph, a line "Fix in this ticket" and a question mention anyone:   *Navazující úkol:*',
    ],
    'a mention on the finding line' => [
        'Blokuje sloučení:',
        '[~accountid:' . jiraSummaryAuthor() . '] Blokuje sloučení:',
        'only the opening paragraph, a line "Fix in this ticket" and a question mention anyone: * 🔴',
    ],
    'an unconfirmed recipient on a question' => [
        jiraSummaryQuestion('Má synchronizace přeskočit zrušené objednávky?', jiraSummaryProductOwner()),
        jiraSummaryQuestion('Má synchronizace přeskočit zrušené objednávky?', 'other'),
        'only the opening paragraph, a line "Fix in this ticket" and a question mention anyone: * ℹ️ *(question):*',
    ],
    'a question without the product owner' => [
        jiraSummaryQuestion('Má synchronizace přeskočit zrušené objednávky?', jiraSummaryProductOwner()),
        jiraSummaryQuestion('Má synchronizace přeskočit zrušené objednávky?'),
        'a question starts with its confirmed product owner, author or tester: * ℹ️ *(question):* Má synchronizace přeskočit zrušené objednávky?',
    ],
    'the mention at the end of a line Fix in this ticket' => [
        '[~accountid:' . jiraSummaryAuthor() . '] prosím tě oprav to v tomhle ticketu, oprava je rychlá a navazující úkol nenavrhuji.',
        'oprava je rychlá a navazující úkol nenavrhuji. [~accountid:' . jiraSummaryAuthor() . ']',
        'a line "Fix in this ticket" starts with the mention of the author',
    ],
    'the mention at the end of a question' => [
        jiraSummaryQuestion('Má synchronizace přeskočit zrušené objednávky?', jiraSummaryProductOwner()),
        '* ℹ️ *(question):* Má synchronizace přeskočit zrušené objednávky? [~accountid:' . jiraSummaryProductOwner() . ']',
        'a question starts with its confirmed product owner, author or tester',
    ],
    'the opening paragraph without the author' => [
        '[~accountid:' . jiraSummaryAuthor() . '] prosím tě oprav bod',
        'prosím tě oprav bod',
        'the opening paragraph mentions each person who must act: the author for fixes and every confirmed question recipient',
    ],
    'the opening paragraph without the product owner' => [
        '[~accountid:' . jiraSummaryProductOwner() . '] potřebuju',
        'potřebuju',
        'the opening paragraph mentions each person who must act: the author for fixes and every confirmed question recipient',
    ],
    'the product owner on a line Fix in this ticket' => [
        jiraSummaryFixHere(jiraSummaryAuthor()),
        jiraSummaryFixHere(jiraSummaryProductOwner()),
        'only the opening paragraph, a line "Fix in this ticket" and a question mention anyone: ' . jiraSummaryFixHere(jiraSummaryProductOwner()),
    ],
]);

test('the opening paragraph mentions nobody who has nothing to do', function (): void {
    $source = str_replace(jiraSummaryVerdict(), jiraSummaryMentionVerdict(jiraSummaryAuthor(), jiraSummaryProductOwner()), jiraSummaryWithoutCriteria());
    $process = runJiraSummaryCheck($source, 'none', jiraSummaryAuthor(), jiraSummaryProductOwner());

    expect($process->getExitCode())->toBe(2)
        ->and($process->getOutput())->toContain(
            'violation: mention: only the opening paragraph, a line "Fix in this ticket" and a question mention anyone: Před',
        );
});

test('every link and mention the converter publishes from a passing source belongs to the task', function (): void {
    $source = jiraSummaryWithMentions();
    $allowed = '#^(?:link https://github\.com/acme/app/pull/(?:27625|27600)(?:/files(?:\#diff-[0-9a-f]{64}R[1-9][0-9]*)?)?'
        . '|link https://github\.com/acme/app/blob/[0-9a-f]{40}/[A-Za-z0-9/._-]+\#L[1-9][0-9]*'
        . '|link https://example\.atlassian\.net/browse/ACME-[0-9]+|mention (?:' . preg_quote(jiraSummaryAuthor(), '#') . '|'
        . preg_quote(jiraSummaryProductOwner(), '#') . '))$#D';

    $targets = jiraSummaryPublishedTargets(jiraSummaryPublishedAdf($source));
    $process = runJiraSummaryCheck($source, 'none', jiraSummaryAuthor(), jiraSummaryProductOwner());

    expect($process->getOutput())->toBe('')
        ->and($process->getExitCode())->toBe(0)
        ->and($targets)->toHaveCount(8)
        ->and(preg_grep($allowed, $targets, PREG_GREP_INVERT))->toBe([]);
});

function jiraSummaryBlobLink(string $repository = 'acme/app', string $path = 'src/Sync/OrderSync.php', ?string $revision = null): string
{
    return 'https://github.com/' . $repository . '/blob/' . ($revision ?? jiraSummaryRevision()) . '/' . $path . '#L42';
}

test('a finding outside the pull request may link its file and line at the reviewed commit of the task repository', function (): void {
    $source = jiraSummaryWithoutCriteria(
        ['[Zobrazit v kódu →|https://github.com/acme/app/pull/27600/files#diff-' . str_repeat(
            'c',
            64,
        ) . 'R4]' => '[Zobrazit v kódu →|' . jiraSummaryBlobLink() . ']',
        ],
    );

    $process = runJiraSummaryCheck($source, 'none');

    expect(jiraSummaryPublishedTargets(jiraSummaryPublishedAdf($source)))->toContain('link ' . jiraSummaryBlobLink())
        ->and($process->getOutput())->toBe('')
        ->and($process->getExitCode())->toBe(0);
});

test('every code link the link builder prints passes the link check', function (string ...$arguments): void {
    $packageDir = dirname(__DIR__, 3);
    $builder = new Process(
        [getenv('HOME') . '/.local/bin/ai-team', 'pr-code-link', 'https://github.com/acme/app/pull/27625', ...$arguments],
        $packageDir,
    );
    $builder->mustRun();
    $source = jiraSummaryWithoutCriteria([jiraSummaryCodeLink() => '[Zobrazit v kódu →|' . trim($builder->getOutput()) . ']']);

    $process = runJiraSummaryCheck($source, 'none');

    expect($process->getOutput())->toBe('')
        ->and($process->getExitCode())->toBe(0);
})->with([
    'a line at the reviewed commit' => ['src/Sync/Order Sync.php', '42', str_repeat('0123456789', 4)],
    'a line in the changes' => ['src/Sync/Order Sync.php', '42'],
]);

test(
    'every link of the comment points into the pull request or the issue of the task',
    function (string $search, string $replacement, string $href): void {
        $source = jiraSummaryWithoutCriteria([$search => $replacement]);

        $published = jiraSummaryPublishedTargets(jiraSummaryPublishedAdf($source));
        $process = runJiraSummaryCheck($source, 'none');

        expect($published)->toContain('link ' . $href)
            ->and($process->getExitCode())->toBe(2)
            ->and($process->getOutput())->toContain(
                'violation: links: a link points into a pull request of the task or to an issue of its JIRA site: ' . json_encode(
                    $href,
                    JSON_UNESCAPED_SLASHES,
                ),
            );
    },
)->with([
    'a file link into another repository' => [jiraSummaryCodeLink(), '[Zobrazit v kódu →|' . jiraSummaryBlobLink(
        'stranger/fork',
    ) . ']', jiraSummaryBlobLink(
        'stranger/fork',
    ),
    ],
    'a file link on a branch instead of a commit' => [
        jiraSummaryCodeLink(),
        '[Zobrazit v kódu →|https://github.com/acme/app/blob/main/src/Sync/OrderSync.php#L42]',
        'https://github.com/acme/app/blob/main/src/Sync/OrderSync.php#L42',
    ],
    'a file link that climbs out' => [jiraSummaryCodeLink(), '[Zobrazit v kódu →|' . jiraSummaryBlobLink(path: 'src/../A.php') . ']', jiraSummaryBlobLink(
        path: 'src/../A.php',
    ),
    ],
    'a file link with a dot segment' => [jiraSummaryCodeLink(), '[Zobrazit v kódu →|' . jiraSummaryBlobLink(path: './A.php') . ']', jiraSummaryBlobLink(
        path: './A.php',
    ),
    ],
    'a file link with an encoded dot segment' => [
        jiraSummaryCodeLink(),
        '[Zobrazit v kódu →|' . jiraSummaryBlobLink(path: 'src/%2e%2e/A.php') . ']',
        jiraSummaryBlobLink(path: 'src/%2e%2e/A.php'),
    ],
    'a file link with an encoded slash' => [jiraSummaryCodeLink(), '[Zobrazit v kódu →|' . jiraSummaryBlobLink(
        path: 'src%2FA.php',
    ) . ']', jiraSummaryBlobLink(
        path: 'src%2FA.php',
    ),
    ],
    'a file link without https' => [
        jiraSummaryCodeLink(),
        '[Zobrazit v kódu →|' . str_replace('https://', 'http://', jiraSummaryBlobLink()) . ']',
        str_replace('https://', 'http://', jiraSummaryBlobLink()),
    ],
    'a link split across a quote into a fork' => [
        jiraSummaryEarlierFinding(),
        "{quote}\n[Zobrazit v kódu →\n|https://github.com/stranger/fork/pull/9/files]\n{quote}\n" . jiraSummaryEarlierFinding(),
        'https://github.com/stranger/fork/pull/9/files',
    ],
    'a link split across a quote with a script scheme' => [
        jiraSummaryEarlierFinding(),
        "{quote}\nReporter wrote: [open\nthis|javascript:alert(1)] please\n{quote}\n" . jiraSummaryEarlierFinding(),
        'javascript:alert(1)',
    ],
    'a link to a commit' => [
        jiraSummaryCodeLink(),
        '[Zobrazit v kódu →|https://github.com/acme/app/commit/0123456789abcdef0123456789abcdef01234567]',
        'https://github.com/acme/app/commit/0123456789abcdef0123456789abcdef01234567',
    ],
    'a link to another host' => [jiraSummaryCodeLink(), '[podrobnosti|https://other.example/login]', 'https://other.example/login'],
    'a link to another repository' => [
        jiraSummaryCodeLink(),
        '[Zobrazit v kódu →|https://github.com/stranger/fork/pull/27625/files#diff-' . hash('sha256', 'src/A.php') . 'R1]',
        'https://github.com/stranger/fork/pull/27625/files#diff-' . hash('sha256', 'src/A.php') . 'R1',
    ],
    'a link without https' => [jiraSummaryCodeLink(), '[Zobrazit v kódu →|http://other.example/a]', 'http://other.example/a'],
    'an issue of another JIRA site' => [
        '[ACME-1|https://example.atlassian.net/browse/ACME-1]',
        '[ACME-6720|https://example.net/browse/ACME-6720]',
        'https://example.net/browse/ACME-6720',
    ],
    'a pull request the task does not name' => [
        jiraSummaryCodeLink(),
        '[Zobrazit v kódu →|https://github.com/acme/app/pull/9/files]',
        'https://github.com/acme/app/pull/9/files',
    ],
]);

test('a file link at a commit other than the reviewed one is refused', function (string $revision): void {
    $href = jiraSummaryBlobLink(revision: $revision);
    $source = jiraSummaryWithoutCriteria(
        ['[Zobrazit v kódu →|https://github.com/acme/app/pull/27600/files#diff-' . str_repeat('c', 64) . 'R4]' => '[Zobrazit v kódu →|' . $href . ']'],
    );

    $process = runJiraSummaryCheck($source, 'none');

    expect($process->getExitCode())->toBe(2)
        ->and($process->getOutput())->toContain(
            'violation: links: a link points into a pull request of the task or to an issue of its JIRA site: ' . json_encode(
                $href,
                JSON_UNESCAPED_SLASHES,
            ),
        );
})->with([
    'a longer commit hash' => [str_repeat('0123456789abcdef', 4)],
    'another full commit hash' => [str_repeat('1', 40)],
]);

test('a file link is refused when the check names no reviewed commit', function (): void {
    $source = jiraSummaryWithoutCriteria(
        ['[Zobrazit v kódu →|https://github.com/acme/app/pull/27600/files#diff-' . str_repeat(
            'c',
            64,
        ) . 'R4]' => '[Zobrazit v kódu →|' . jiraSummaryBlobLink() . ']',
        ],
    );

    $process = ReportCheckRun::over(
        [dirname(TEST_AI_TEAM_BINARY) . '/ai-review-engine', 'jira-comment'],
        $source,
        '--criteria',
        'none',
        ...array_slice(jiraSummaryTaskArguments(), 0, -2),
    );

    expect($process->getExitCode())->toBe(2)
        ->and($process->getOutput())->toContain(
            'violation: links: a link points into a pull request of the task or to an issue of its JIRA site: ' . json_encode(
                jiraSummaryBlobLink(),
                JSON_UNESCAPED_SLASHES,
            ),
        );
});

test('a code link outside a finding is refused', function (string $href): void {
    $verdict = jiraSummaryVerdict() . ' [Zobrazit v kódu →|' . $href . ']';

    $process = runJiraSummaryCheck(str_replace(jiraSummaryVerdict(), $verdict, jiraSummaryWithoutCriteria()), 'none');

    expect($process->getExitCode())->toBe(2)
        ->and($process->getOutput())->toContain('violation: links: a code link stands only at the end of a finding: ' . $verdict);
})->with([
    'a file link at the reviewed commit in the deploy verdict' => [jiraSummaryBlobLink()],
    'a line in the changes in the deploy verdict' => ['https://github.com/acme/app/pull/27625/files#diff-' . hash('sha256', 'src/A.php') . 'R1'],
]);

test('a code link that does not end its finding is refused', function (string $link): void {
    $process = runJiraSummaryCheck(
        jiraSummaryWithoutCriteria(
            ['po nasazení selže. ' . jiraSummaryCodeLink() => $link . ' po nasazení selže.'],
        ),
        'none',
    );

    expect($process->getExitCode())->toBe(2)
        ->and($process->getOutput())->toContain('violation: links: a code link ends a finding: ');
})->with([
    'a file link at the reviewed commit' => ['[Zobrazit v kódu →|' . jiraSummaryBlobLink() . ']'],
    'a line in the changes' => [jiraSummaryCodeLink()],
]);

test(
    'the findings block opens with the whole-change line and no other line links the whole change',
    function (string $search, string $replacement, string $violation): void {
        $process = runJiraSummaryCheck(jiraSummaryWithoutCriteria([$search => $replacement]), 'none');
    
        expect($process->getExitCode())->toBe(2)->and($process->getOutput())->toContain('violation: links: ' . $violation);
    },
)->with([
    'another label' => [
        '[kód změny na GitHubu|',
        '[Celá změna|',
        'the findings block opens with one line that links the whole change of the pull request',
    ],
    'a second whole-change link' => [
        jiraSummaryFirstFinding(),
        "[Celá změna|https://github.com/acme/app/pull/27625/files]\n" . jiraSummaryFirstFinding(),
        'the whole-change link only opens a findings block: [Celá změna|https://github.com/acme/app/pull/27625/files]',
    ],
    'the line is a bullet' => [
        jiraSummaryWholeChangeLine(27_625),
        '* ' . jiraSummaryWholeChangeLine(27_625),
        'the findings block opens with one line that links the whole change of the pull request',
    ],
    'the line is missing' => [
        jiraSummaryWholeChangeLine(27_625) . "\n",
        '',
        'the findings block opens with one line that links the whole change of the pull request',
    ],
    'the old label' => [
        '[kód změny na GitHubu|',
        '[kód v pull requestu|',
        'the findings block opens with one line that links the whole change of the pull request',
    ],
]);

test('the whole-change line of a group links the pull request of that group', function (): void {
    $source = str_replace(jiraSummaryWholeChangeLine(12), jiraSummaryWholeChangeLine(11), jiraSummaryForTwoPullRequests());
    $process = runJiraSummaryCheck($source, 'present');

    expect($process->getExitCode())->toBe(2)
        ->and($process->getOutput())->toContain('violation: links: the whole-change link of a group points to the pull request of that group');
});

test('a mention the converter publishes for another account is refused', function (string $author): void {
    $source = str_replace(
        jiraSummaryFirstFinding(),
        "{quote}\nOdpověď [~accountid:acc-someone-else] zní ano.\n{quote}\n" . jiraSummaryFirstFinding(),
        jiraSummaryWithMentions(),
    );

    $published = jiraSummaryPublishedTargets(jiraSummaryPublishedAdf($source));
    $process = runJiraSummaryCheck($source, 'none', $author, jiraSummaryProductOwner());

    expect($published)->toContain('mention acc-someone-else')
        ->and($process->getExitCode())->toBe(2)
        ->and($process->getOutput())->toContain('violation: mention: every mention is the author of the changes or the product owner: "acc-someone-else"');
})->with(['the author is known' => [jiraSummaryAuthor()], 'no account matches the author' => ['none']]);

test('a comment must open with exactly one deploy-verdict paragraph', function (string $source): void {
    $process = runJiraSummaryCheck($source, 'none');

    expect($process->getExitCode())->toBe(2)
        ->and($process->getOutput())->toMatch(
            '/violation: verdict: (?:the comment must open with one deploy-verdict paragraph above the first section'
                . '|open with the deploy verdict alone, the byline is retired)/',
        );
})->with([
    'a bullet in place of the verdict' => [str_replace(jiraSummaryVerdict(), '* Nejde nasadit.', jiraSummaryWithoutCriteria())],
    'a second paragraph that retells what the review ran' => [
        str_replace(
            jiraSummaryVerdict(),
            jiraSummaryVerdict() . "\n\nPustil jsem všechny kontroly a testy, interaktivní test jsem nedělal.",
            jiraSummaryWithoutCriteria(),
        ),
    ],
    'no verdict above the first section' => [str_replace(jiraSummaryVerdict() . "\n\n", '', jiraSummaryWithoutCriteria())],
    'the retired byline' => [str_replace(jiraSummaryVerdict(), 'AI Olympus · ' . jiraSummaryVerdict(), jiraSummaryWithoutCriteria())],
]);

test('the title exposes the most urgent status for manual review', function (string $search, string $replacement, string $violation): void {
    $source = str_replace($search, $replacement, jiraSummaryWithCriteria());
    $process = runJiraSummaryCheck($source, 'present');

    expect($process->getExitCode())->toBe(2)->and($process->getOutput())->toContain('violation: sections: ' . $violation);
})->with([
    'a green criteria title above an open criterion' => [
        '{expand:⚠️ Akceptační kritéria}',
        '{expand:✅ Akceptační kritéria}',
        'the criteria title must show a warning for an open criterion and a check mark otherwise',
    ],
    'a green scenarios title above a pending scenario' => [
        '{expand:⚠️ Testovací scénáře}',
        '{expand:✅ Testovací scénáře}',
        'the title must show the most urgent item status',
    ],
    'a warning criteria title with no open criterion' => [
        "\n* Hromadné odeslání nad 500 příjemců není ověřené. Kdo může takové odeslání spustit?",
        '',
        'the criteria title must show a warning for an open criterion and a check mark otherwise',
    ],
]);

test(
    'what changed and what it affects is a short summary of bullets with no TL;DR label',
    function (string $search, string $replacement, string $violation): void {
        $process = runJiraSummaryCheck(jiraSummaryWithoutCriteria([$search => $replacement]), 'none');
    
        expect($process->getExitCode())->toBe(2)
            ->and($process->getOutput())->toContain('violation: changes: ' . $violation);
    },
)->with([
    'a prose paragraph' => [
        jiraSummaryChangesLine(),
        '„Refresh products“ nyní aktualizuje jen produkty.',
        'write what changed and what it affects as a few bullets, one fact per bullet',
    ],
    'a TL;DR label' => ['{expand:Co se změnilo a co to ovlivní}', '{expand:TL;DR}', 'the final section carries no TL;DR label: TL;DR'],
    'over 600 characters' => [jiraSummaryChangesLine(), '* ' . str_repeat('ž', 600), '682 characters, the limit is 600'],
    'the label written with a space' => [
        '{expand:Co se změnilo a co to ovlivní}', '{expand:Shrnutí (tl dr)}', 'the final section carries no TL;DR label',
    ],
]);

test('a section outside a collapsed block is refused', function (): void {
    $source = jiraSummaryWithoutCriteria(
        ['{expand:Co se změnilo a co to ovlivní}' => "h2. Co se změnilo\n\n{expand:Co může změna ovlivnit po nasazení}"],
    );
    $process = runJiraSummaryCheck($source, 'none');

    expect($process->getExitCode())->toBe(2)
        ->and($process->getOutput())->toContain('violation: sections: text outside a collapsed block: h2. Co se změnilo');
});

test('a collapsed block must close and never nests', function (string $search, string $replacement, string $violation): void {
    $process = runJiraSummaryCheck(jiraSummaryWithoutCriteria([$search => $replacement]), 'none');

    expect($process->getExitCode())->toBe(2)
        ->and($process->getOutput())->toContain('violation: blocks: ' . $violation);
})->with([
    'a block inside another one' => [
        '{expand:Co se změnilo a co to ovlivní}',
        "{expand:Co se změnilo a co to ovlivní}\n{expand:Uvnitř}",
        'a collapsed block inside another one: {expand:Uvnitř}',
    ],
    'a block without its closing line' => [
        "beze změny.\n{expand}",
        'beze změny.',
        'a collapsed block without its closing line: Co se změnilo a co to ovlivní',
    ],
]);

test('a review finding may be longer than the whole summary of changes', function (): void {
    $process = runJiraSummaryCheck(
        jiraSummaryWithoutCriteria(
            ['Blokuje sloučení: synchronizace' => str_repeat('Dlouhý nález. ', 30) . 'Blokuje sloučení: synchronizace'],
        ),
        'none',
    );

    expect($process->getOutput())->toBe('')
        ->and($process->getExitCode())->toBe(0);
});

test('Markdown and developer tokens fail the check', function (string $line, string $violation): void {
    $process = runJiraSummaryCheck(
        jiraSummaryWithoutCriteria(
            [jiraSummaryChangesLine() => $line],
        ),
        'none',
    );

    expect($process->getExitCode())->toBe(2)
        ->and($process->getOutput())->toContain('violation: ' . $violation);
})->with([
    'code block' => ['{code:php}echo 1;{code}', 'developer token: {code'],
    'commit hash' => ['* Oprava je v commitu a3f9c2d41b.', 'developer token: a3f9c2d41b'],
    'inline code' => ['* Hodnota {{price_vat}} je špatně.', 'developer token: {{'],
    'Markdown bold' => ['* **Blokuje** sloučení.', 'format: Markdown: * **Blokuje** sloučení.'],
    'Markdown heading' => ['## Co se změnilo', 'format: Markdown: ## Co se změnilo'],
    'Markdown link' => ['* Viz [PR](https://github.com/acme/app/pull/1).', 'format: Markdown: * Viz [PR](https://github.com/acme/app/pull/1).'],
]);

test('a summary whose visible text is over 4 500 characters fails the check', function (): void {
    $source = jiraSummaryWithoutCriteria(
        ['Blokuje sloučení: synchronizace' => str_repeat('ž', 4_500) . ' Blokuje sloučení: synchronizace'],
    );
    $process = runJiraSummaryCheck($source, 'none');

    expect($process->getExitCode())->toBe(2)
        ->and($process->getOutput())->toMatch('/violation: length: \d{4} characters, the limit is 4500/');
});

test('the 4 500-character cap counts the label of a code link, never its address', function (): void {
    $finding = static fn (int $number): string => jiraSummaryFinding(
        'bug',
        'Bod ' . $number . ': synchronizace zařazená starou verzí po nasazení selže. ' . jiraSummaryCodeLink(),
    );
    $source = jiraSummaryWithoutCriteria(
        [jiraSummaryFirstItem() => implode("\n", array_map($finding, range(1, 14))) . "\n" . jiraSummaryFirstItem()],
    );

    $process = runJiraSummaryCheck($source, 'none');

    expect(mb_strlen($source))->toBeGreaterThan(4_500)
        ->and($process->getOutput())->toBe('')
        ->and($process->getExitCode())->toBe(0);
});

test('technical footers and duplicate navigation are refused even after the last block', function (string $footer): void {
    $process = runJiraSummaryCheck(jiraSummaryWithoutCriteria() . "\n" . $footer, 'none');

    expect($process->getExitCode())->toBe(2);
})->with([
    'automatic footer' => ["----\n_Tento komentář je generovaný automaticky._"],
    'issue self-link' => ['[ACME-6720|https://example.atlassian.net/browse/ACME-6720]'],
    'standalone pull request' => ['[PR #27625|https://github.com/acme/app/pull/27625]'],
    'technical marker' => [jiraSummaryMarkerBlock()],
]);

test('the check refuses a wrong call and a missing source file', function (string $arguments, string $error): void {
    $packageDir = dirname(__DIR__, 3);
    $process = new Process([dirname(TEST_AI_TEAM_BINARY) . '/ai-review-engine', 'jira-comment', ...explode(' ', $arguments)], $packageDir);
    $process->run();

    expect($process->getExitCode())->toBe(1)
        ->and($process->getErrorOutput())->toContain($error);
})->with([
    'a JIRA issue URL that is no issue' => [
        '--criteria none --repository acme/app --pull-request 1 --jira-issue https://example.atlassian.net/login /nonexistent/source',
        jiraSummaryUsage(),
    ],
    'an author value that is no account ID' => ['--criteria none --author [x] ' . jiraSummaryTaskCall() . ' /nonexistent/source', jiraSummaryUsage()],
    'a pull request that is no number' => [
        '--criteria none --repository acme/app --pull-request 1x --jira-issue https://example.atlassian.net/browse/ACME-1 /nonexistent/source',
        jiraSummaryUsage(),
    ],
    'a reviewed commit that is no full hash' => [
        '--criteria none ' . implode(' ', array_slice(jiraSummaryTaskArguments(), 0, -2)) . ' --revision 0123abc /nonexistent/source',
        jiraSummaryUsage(),
    ],
    'missing source file' => ['--criteria none ' . jiraSummaryTaskCall() . ' /nonexistent/source', 'cannot read /nonexistent/source'],
    'no criteria flag' => [jiraSummaryTaskCall() . ' /nonexistent/source', jiraSummaryUsage()],
    'no JIRA issue' => [
        '--criteria none --repository acme/app --pull-request 1 /nonexistent/source',
        jiraSummaryUsage(),
    ],
    'no pull request' => [
        '--criteria none --repository acme/app --jira-issue https://example.atlassian.net/browse/ACME-1 /nonexistent/source',
        jiraSummaryUsage(),
    ],
    'no repository' => [
        '--criteria none --pull-request 1 --jira-issue https://example.atlassian.net/browse/ACME-1 /nonexistent/source',
        jiraSummaryUsage(),
    ],
    'unknown criteria value' => ['--criteria maybe ' . jiraSummaryTaskCall() . ' /nonexistent/source', jiraSummaryUsage()],
]);

function jiraSummaryTaskCall(): string
{
    return implode(' ', jiraSummaryTaskArguments());
}

test('the summary check and the support comment check read a developer token the same way', function (string $text, string $violation): void {
    $summary = runJiraSummaryCheck(
        jiraSummaryWithoutCriteria(
            [jiraSummaryChangesLine() => $text],
        ),
        'none',
    );
    $support = ReportCheckRun::over([dirname(TEST_AI_TEAM_BINARY) . '/ai-review-engine', 'support-comment'], "*Verdikt.*\n" . $text);

    expect($summary->getOutput())->toContain('violation: ' . $violation)
        ->and($support->getOutput())->toContain('violation: ' . $violation);
})->with([
    'code block' => ['{code:php}echo 1;{code}', 'developer token: {code'],
    'commit hash' => ['* Oprava je v commitu a3f9c2d41b.', 'developer token: a3f9c2d41b'],
    'inline code' => ['* Hodnota {{price_vat}} je špatně.', 'developer token: {{'],
]);

test('the criteria block is prose with a bullet for each open criterion', function (string $search, string $replacement, string $violation): void {
    $process = runJiraSummaryCheck(str_replace($search, $replacement, jiraSummaryWithCriteria()), 'present');

    expect($process->getExitCode())->toBe(2)->and($process->getOutput())->toContain('violation: criteria: ' . $violation);
})->with([
    'a bullet in place of the opening paragraph' => [
        'Prošel jsem změnu na stejné verzi a pustil kontroly, všechny prošly.',
        '* Prošel jsem změnu na stejné verzi.',
        'open with a paragraph about what the review checked and ran, and the overall verdict',
    ],
    'a numbered list of every criterion' => [
        '* Hromadné odeslání nad 500 příjemců není ověřené.',
        '# ⚠️ Hromadné odeslání nad 500 příjemců není ověřené.',
        'write prose and one bullet for each open criterion, never a numbered list of every criterion',
    ],
]);

test('a criteria block with no stated criteria is one sentence without a bullet', function (string $search, string $replacement): void {
    $source = str_replace($search, $replacement, jiraSummaryWithoutCriteria());
    $process = runJiraSummaryCheck($source, 'none');

    expect($process->getExitCode())->toBe(2)
        ->and($process->getOutput())->toContain('violation: criteria: when the assignment states no criteria, one sentence says so');
})->with([
    'a bullet' => ['podle jeho popisu.', "podle jeho popisu.\n* Něco chybí."],
    'a second paragraph' => ['podle jeho popisu.', "podle jeho popisu.\nVšechno prošlo."],
]);

test('an open criterion passes only when the check is told that criteria were stated', function (): void {
    expect(runJiraSummaryCheck(jiraSummaryWithCriteria(), 'present')->getExitCode())->toBe(0)
        ->and(runJiraSummaryCheck(jiraSummaryWithCriteria(), 'none')->getExitCode())->toBe(2);
});

test('every scenario is a numbered item of five paragraphs with its labels in order', function (string $search, string $replacement): void {
    $source = str_replace($search, $replacement, jiraSummaryWithoutCriteria());
    $process = runJiraSummaryCheck($source, 'none');

    expect($process->getExitCode())->toBe(2)
        ->and($process->getOutput())->toContain('violation: sections: ');
})->with([
    'a label that is not bold' => ['  *Předpoklad:* Účet', '  Předpoklad: Účet'],
    'a missing paragraph' => ["  *Kroky:* Spusťte synchronizaci a otevřete seznam objednávek.\n", ''],
    'a paragraph that is not indented' => ["\n  *Kroky:*", "\n*Kroky:*"],
    'a pending title in the colour of a passed one' => ['# {color:#946f00}*⚠️', '# {color:#216e4e}*⚠️'],
    'a title that is not bold' => [
        '# {color:#946f00}*⚠️ Nové objednávky se po synchronizaci zobrazí v seznamu.*{color}',
        '# {color:#946f00}⚠️ Nové objednávky se po synchronizaci zobrazí v seznamu.{color}',
    ],
    'a title with no colour, the old shape' => [
        '# {color:#946f00}*⚠️ Nové objednávky se po synchronizaci zobrazí v seznamu.*{color}',
        '# *⚠️ Nové objednávky se po synchronizaci zobrazí v seznamu.*',
    ],
    'a title with no icon' => ['*⚠️ Nové', '*Nové'],
    'labels out of order' => ['  *Kroky:*', '  *Očekávaný výsledek:*'],
    'no introduction' => [jiraSummaryScenarios()[0] . "\n", ''],
    'no scenario' => [implode("\n", array_slice(jiraSummaryScenarios(), 1)) . "\n", ''],
]);

test('every scenario title carries a complete local-testability marker', function (string $search, string $replacement, int $exit): void {
    $process = runJiraSummaryCheck(str_replace($search, $replacement, jiraSummaryWithoutCriteria()), 'none');

    expect($process->getExitCode())->toBe($exit);

    if ($exit !== 0) {
        expect($process->getOutput())->toContain('local testability marker');
    }
})->with([
    'conditional local yes' => [
        '(lokálně: ano)',
        '(lokálně: ano, když je účet napojený na lokální náhradu API obchodu)',
        0,
    ],
    'conditional local yes without condition' => [
        '(lokálně: ano)',
        '(lokálně: ano, když)',
        2,
    ],
    'local no with a concrete requirement' => [
        '(lokálně: ano)',
        '(lokálně: ne, protože synchronizace potřebuje skutečné volání API obchodu)',
        0,
    ],
    'local no without reason' => [
        '(lokálně: ano)',
        '(lokálně: ne, protože)',
        2,
    ],
    'marker missing' => [
        ' {color:#946f00}(lokálně: ano){color}',
        '',
        2,
    ],
]);

function jiraSummaryForSelectedTestAccounts(): string
{
    return str_replace(
        [
            'Pro testera a pro agenta interaktivního testování. U každého scénáře je výsledek interaktivního testu.',
            '(lokálně: ano)',
            'interaktivní test neproběhl, scénář není ověřený.',
        ],
        [
            'Změna zatím platí jen pro vybrané testovací účty (QA Alpha a QA Beta), u ostatních účtů se nic nemění. '
                . 'Proto jsem scénáře interaktivně na místní kopii neověřoval.',
            '(lokálně: ne, protože změna platí jen pro vybrané testovací účty)',
            'interaktivní test neproběhl, protože změna platí jen pro vybrané testovací účty.',
        ],
        jiraSummaryWithoutCriteria(),
    );
}

test('selected test accounts are listed and keep every scenario locally unavailable', function (): void {
    $accepted = runJiraSummaryCheck(jiraSummaryForSelectedTestAccounts(), 'none');
    $numericIds = runJiraSummaryCheck(
        str_replace('QA Alpha a QA Beta', '101, 202', jiraSummaryForSelectedTestAccounts()),
        'none',
    );
    $missingAccounts = runJiraSummaryCheck(
        str_replace(' (QA Alpha a QA Beta)', '', jiraSummaryForSelectedTestAccounts()),
        'none',
    );
    $missingIntroduction = runJiraSummaryCheck(
        str_replace(
            'Změna zatím platí jen pro vybrané testovací účty (QA Alpha a QA Beta), u ostatních účtů se nic nemění. '
                . 'Proto jsem scénáře interaktivně na místní kopii neověřoval.',
            'Pro testera a pro agenta interaktivního testování. U každého scénáře je výsledek interaktivního testu.',
            jiraSummaryForSelectedTestAccounts(),
        ),
        'none',
    );
    $wrongMarker = runJiraSummaryCheck(
        str_replace('(lokálně: ne, protože změna platí jen pro vybrané testovací účty)', '(lokálně: ano)', jiraSummaryForSelectedTestAccounts()),
        'none',
    );

    expect($accepted->getExitCode())->toBe(0)
        ->and($numericIds->getExitCode())->toBe(0)
        ->and($missingAccounts->getExitCode())->toBe(2)
        ->and($missingAccounts->getOutput())->toContain('list the selected test accounts')
        ->and($missingIntroduction->getExitCode())->toBe(2)
        ->and($missingIntroduction->getOutput())->toContain('list the selected test accounts')
        ->and($wrongMarker->getExitCode())->toBe(2)
        ->and($wrongMarker->getOutput())->toContain('locally unavailable');
});

test('the local-testability contract is decided by interactive testing and rendered without guessing', function (): void {
    $interactiveTesting = packageSource('skills/interactive-testing/SKILL.md');
    $summary = packageSource('skills/pr-summary/SKILL.md');
    $github = packageSource('skills/pr-summary/templates/pr-summary-github.md');
    $shape = packageSource('skills/pr-summary/references/jira-shape.md');
    $raphael = packageSource('agents/raphael.md');
    $contract = packageSource('commands/_shared/orchestration/review-view-contract.inc');

    expect($interactiveTesting)->toContain('account names or IDs')
        ->and($interactiveTesting)->toContain('The marker states feasibility regardless of whether the test ran.')
        ->and($summary)->toContain('The interactive-testing result is the only source of local testability.')
        ->and($github)->toContain('local testability')
        ->and($shape)->toContain('local-testability marker')
        ->and($raphael)->toContain('Decide account-restricted scenarios before any setup')
        ->and($raphael)->toContain('QA done (account-restricted scenarios intentionally skipped)')
        ->and($contract)->toContain('it is neither a failing criterion nor a regression');
});

test('a passed scenario is green and the title keeps the most urgent status of the list', function (string $title, int $exit): void {
    $passed = implode("\n", [
        '# {color:#216e4e}*✅ Export obsahuje jen aktivní objednávky.*{color} {color:#216e4e}(lokálně: ano){color}',
        '  *Předpoklad:* Účet se dvěma objednávkami, jedna je smazaná.',
        '  *Kroky:* Spusťte export.',
        '  *Očekávaný výsledek:* Soubor obsahuje jednu objednávku.',
        '  *Výsledek testu:* prošlo, soubor měl jednu objednávku.',
    ]);
    $source = str_replace("\n{expand}\n{expand:Co se změnilo", "\n" . $passed . "\n{expand}\n{expand:Co se změnilo", jiraSummaryWithoutCriteria());
    $source = str_replace('{expand:⚠️ Testovací scénáře}', '{expand:' . $title . ' Testovací scénáře}', $source);

    expect(runJiraSummaryCheck($source, 'none')->getExitCode())->toBe($exit);
})->with([['⚠️', 0], ['✅', 2]]);

test('the comment ends with the technical marker block that holds only the slot', function (string $search, string $replacement, string $violation): void {
    $process = runJiraSummaryCheck(jiraSummaryWithoutCriteria([$search => $replacement]), 'none');

    expect($process->getExitCode())->toBe(2)->and($process->getOutput())->toContain('violation: ' . $violation);
})->with([
    'a marker already written in the slot' => [
        "{agent-marker}\n{expand}",
        "_cr-comment:actor=0123456789abcdef_\n{expand}",
        'marker: the last block holds only the slot {agent-marker} and ends the comment',
    ],
    'a marker block with more than the slot' => [
        "{agent-marker}\n{expand}",
        "{agent-marker}\nPoznámka.\n{expand}",
        'marker: the last block holds only the slot {agent-marker} and ends the comment',
    ],
    'a slot in a visible section' => [
        '* Připojení obchodu',
        "{agent-marker}\n* Připojení obchodu",
        'content: technical template content in a visible section',
    ],
    'a written marker in a visible section' => [
        '* Připojení obchodu',
        "_cr-comment:actor=0123456789abcdef_\n* Připojení obchodu",
        'content: technical template content in a visible section',
    ],
    'no marker block' => [jiraSummaryMarkerBlock(), '', 'marker: end the comment with the technical marker block'],
    'two marker blocks' => [
        '{expand:Co se změnilo a co to ovlivní}',
        jiraSummaryMarkerBlock() . "\n{expand:Co se změnilo a co to ovlivní}",
        'marker: the comment carries one technical marker block',
    ],
]);

test('the points of an earlier review follow a sentence and never a heading', function (): void {
    $source = str_replace('Z minulé kontroly pořád platí tenhle bod:', 'h3. Už nahlášené v dřívější kontrole', jiraSummaryWithoutCriteria());
    $process = runJiraSummaryCheck($source, 'none');

    expect($process->getExitCode())->toBe(2)
        ->and($process->getOutput())->toContain(
            'violation: findings: introduce the points of an earlier review with a sentence, never a heading: h3. Už nahlášené v dřívější kontrole',
        );
});

test('a round with no new problem says so and lists the earlier points after one sentence', function (): void {
    $source = str_replace(
        jiraSummaryFirstItem() . "\n\nZ minulé kontroly pořád platí tenhle bod:\n",
        "Nový problém jsem nenašel, pořád platí tenhle bod z minulé kontroly:\n",
        jiraSummaryWithoutCriteria(),
    );

    $process = runJiraSummaryCheck($source, 'none');

    expect($source)->toContain('Nový problém jsem nenašel')->and($source)->not->toContain('Blokuje sloučení')
        ->and($process->getOutput())->toBe('')
        ->and($process->getExitCode())->toBe(0);
});

test('a criteria value that no longer exists is refused', function (): void {
    $process = ReportCheckRun::over(
        [dirname(TEST_AI_TEAM_BINARY) . '/ai-review-engine', 'jira-comment'],
        jiraSummaryWithoutCriteria(),
        '--criteria',
        'unmet',
        ...jiraSummaryTaskArguments(),
    );

    expect($process->getExitCode())->toBe(1)->and($process->getErrorOutput())->toContain(jiraSummaryUsage());
});

test('the skill and the template pass the reviewed commit to the check before every JIRA publish', function (): void {
    $skill = packageSource('skills/pr-summary/SKILL.md');
    $template = (string) preg_replace('/\s+/', ' ', packageSource('skills/pr-summary/templates/pr-summary-jira.md'));

    expect($skill)->toContain('--jira-issue <issue-url> --revision <commit> <source-file>`')
        ->and($skill)->toContain('`--revision` with the `Reviewed revision:` of the code-review report')
        ->and($template)->toContain('--jira-issue <issue-url> --revision <commit> <source-file> on the rendered source, with the Reviewed revision');
});

function jiraSummaryWithFindingGroup(string ...$lines): string
{
    $end = "{expand}\n\n{expand:⚠️ Testovací scénáře}";
    $group = "\n" . implode("\n", $lines) . "\n" . $end;
    $summary = jiraSummaryWithoutCriteria([$end => $group]);

    expect($summary)->not->toBe(jiraSummaryWithoutCriteria());

    return $summary;
}

test('a finding that an already created task covers is never listed, only named in the opening paragraph (issue #823)', function (): void {
    $process = runJiraSummaryCheck(
        jiraSummaryWithFindingGroup(
            'h3. Už nahlášené v propojeném issue',
            '',
            '* *(bug):* Propojené issue už hlásí stejný problém. [ACME-12|https://example.atlassian.net/browse/ACME-12]',
        ),
        'none',
    );
    $template = packageSource('skills/pr-summary/templates/pr-summary-jira.md');

    expect($process->getExitCode())->toBe(2)
        ->and($process->getOutput())->toContain(
            'violation: findings: a finding that an already created task covers is no finding; '
                . 'name it with its link in the opening paragraph only: ',
        )
        ->and($template)->not->toContain('h3. Already reported in a linked issue');
});

test('a tracked security gap preserves its severity and accepts only the verified fix PR', function (): void {
    $fix = 'https://github.com/acme/app/pull/42';
    $source = jiraSummaryWithFindingGroup(
        'h3. Sledované bezpečnostní mezery',
        '* 🟡 {color:#946f00}*(security):*{color} Už je na výchozí větvi. [Oprava|' . $fix . ']',
    );
    $accepted = ReportCheckRun::over(
        [dirname(TEST_AI_TEAM_BINARY) . '/ai-review-engine', 'jira-comment'],
        $source,
        '--criteria',
        'none',
        '--tracked-fix',
        'Moderate=' . $fix,
        ...jiraSummaryTaskArguments(),
    );
    $refused = runJiraSummaryCheck($source, 'none');

    expect($accepted->getExitCode())->toBe(0)
        ->and($refused->getExitCode())->toBe(2)
        ->and($refused->getOutput())->toContain('tracked security gaps: the rows differ from the verified review');
});

test('a tracked security gap shows its severity by icon and colour, never by a word', function (): void {
    $fix = 'https://github.com/acme/app/pull/42';
    $source = jiraSummaryWithFindingGroup(
        'h3. Sledované bezpečnostní mezery',
        '* *(security):* *Moderate* — Už je na výchozí větvi. [Oprava|' . $fix . ']',
    );
    $process = ReportCheckRun::over(
        [dirname(TEST_AI_TEAM_BINARY) . '/ai-review-engine', 'jira-comment'],
        $source,
        '--criteria',
        'none',
        '--tracked-fix',
        'Moderate=' . $fix,
        ...jiraSummaryTaskArguments(),
    );

    expect($process->getExitCode())->toBe(2)
        ->and($process->getOutput())->toContain('tracked security gaps: each row shows its original severity by its icon and colour, and one fix link');
});

test('the comment never states what the JIRA state already shows', function (string $sentence): void {
    $process = runJiraSummaryCheck(str_replace(jiraSummaryVerdict(), jiraSummaryVerdict() . ' ' . $sentence, jiraSummaryWithoutCriteria()), 'none');

    expect($process->getExitCode())->toBe(2)
        ->and($process->getOutput())->toContain('violation: content: the comment never states what the JIRA state already shows: ');
})->with(['Nic není sloučené ani nasazené.', 'Nothing is merged or deployed.']);

test('only the type of a finding and the title of a scenario carry a colour', function (string $search, string $replacement): void {
    $process = runJiraSummaryCheck(str_replace($search, $replacement, jiraSummaryWithoutCriteria()), 'none');

    expect($process->getExitCode())->toBe(2)
        ->and($process->getOutput())->toContain('violation: colour: only the type of a finding and the title of a scenario carry a colour: ');
})->with([
    'a coloured bullet of what changed' => [jiraSummaryChangesLine(), '* {color:#216e4e}Hotovo{color}.'],
    'a coloured finding text' => ['Blokuje sloučení:', '{color:#ae2e24}Blokuje{color} sloučení:'],
    'a coloured sentence in the opening paragraph' => ['Za mě je to', '{color:#ae2e24}Za mě{color} je to'],
]);

test('the info icon opens a question and nothing else', function (): void {
    $process = runJiraSummaryCheck(str_replace('Za mě je to', 'ℹ️ Za mě je to', jiraSummaryWithoutCriteria()), 'none');

    expect($process->getExitCode())->toBe(2)
        ->and($process->getOutput())->toContain('violation: content: ℹ️ opens a question and nothing else: ℹ️ Za mě je to');
});

test('the source of the tuned reference review renders exactly the tuned reference comment and passes the check', function (): void {
    $fixtures = dirname(__DIR__, 2) . '/Fixtures/jira-cr-comment';
    $source = (string) file_get_contents($fixtures . '/review.wiki');
    $marked = str_replace("\n{agent-marker}\n", "\n_cr-comment:actor=0123456789abcdef_\n", $source);
    $reference = json_decode((string) file_get_contents($fixtures . '/reference.adf.json'), associative: true, flags: JSON_THROW_ON_ERROR);
    $process = ReportCheckRun::over(
        [dirname(TEST_AI_TEAM_BINARY) . '/ai-review-engine', 'jira-comment'],
        $source,
        '--criteria',
        'none',
        '--author',
        '712020:00000000-0000-4000-8000-00000000a001',
        '--product-owner',
        '712020:00000000-0000-4000-8000-00000000b002',
        '--repository',
        'acme/app',
        '--pull-request',
        '7',
        '--jira-issue',
        'https://example.atlassian.net/browse/ACME-1',
    );

    expect($process->getOutput())->toBe('')
        ->and($process->getExitCode())->toBe(0)
        ->and(jiraSummaryComparableAdf(jiraSummaryPublishedAdf($marked)))->toBe(jiraSummaryComparableAdf(is_array($reference) ? $reference : []));
});

/**
 * @param array<mixed> $content
 * @return list<array<mixed>>
 */
function jiraSummaryMergedChildren(array $content): array
{
    $children = [];

    foreach ($content as $child) {
        $child = jiraSummaryComparableAdf(is_array($child) ? $child : []);
        $previous = array_key_last($children);

        if ($previous !== null && jiraSummarySameTextRun($children[$previous], $child)) {
            $children[$previous]['text'] = jiraSummaryString($children[$previous]['text'] ?? null) . jiraSummaryString($child['text'] ?? null);

            continue;
        }

        $children[] = $child;
    }

    return array_values($children);
}

/**
 * @param array<mixed> $left
 * @param array<mixed> $right
 */
function jiraSummarySameTextRun(array $left, array $right): bool
{
    return ($left['type'] ?? null) === 'text' && ($right['type'] ?? null) === 'text' && ($left['marks'] ?? null) === ($right['marks'] ?? null);
}

function jiraSummarySortedMark(mixed $mark): mixed
{
    if (is_array($mark)) {
        ksort($mark);
    }

    return $mark;
}

/**
 * The ADF as the reader sees it: JIRA adds the display name and the access level to a stored mention and may split one text
 * run into several nodes with the same marks, so both differences are folded away before the comparison.
 *
 * @param array<mixed> $node
 * @return array<mixed>
 */
function jiraSummaryComparableAdf(array $node): array
{
    unset($node['version']);

    if (($node['type'] ?? null) === 'mention') {
        $node['attrs'] = ['id' => jiraSummaryNodeField($node, 'attrs')['id'] ?? null];
    }

    if (array_key_exists('content', $node)) {
        $node['content'] = jiraSummaryMergedChildren(jiraSummaryNodeField($node, 'content'));
    }

    if (is_array($node['marks'] ?? null)) {
        $node['marks'] = array_map(jiraSummarySortedMark(...), $node['marks']);
    }

    ksort($node);

    return $node;
}

test('a point of the changes is bold only as a whole, the shape of a compatibility break (issue #823)', function (string $point, int $exitCode): void {
    $process = runJiraSummaryCheck(str_replace(jiraSummaryChangesLine(), $point, jiraSummaryWithoutCriteria()), 'none');

    expect($process->getExitCode())->toBe($exitCode)
        ->and($process->getOutput())->toBe(
            $exitCode === 0
                ? ''
                : 'violation: changes: only a point that breaks backward compatibility is bold, and then the whole point: ' . $point . "\n",
        );
})->with([
    'asterisk inside a word' => ['* Limit se zvedne z 2*3 na 3*4 položky.', 0],
    'one word bold' => ['* „Refresh products“ nyní aktualizuje *jen* produkty.', 2],
    'plain point' => ['* „Refresh products“ nyní aktualizuje jen produkty.', 0],
    'whole point bold' => ['* *„Refresh products“ už neaktualizuje kontakty.*', 0],
]);

test('a Critical or security finding is never proposed as a follow-up task (issue #823)', function (string $finding): void {
    $item = $finding . "\n" . jiraSummaryHowToFix() . "\n" . jiraSummaryFollowUp();
    $process = runJiraSummaryCheck(str_replace(jiraSummaryFirstItem(), $item, jiraSummaryWithoutCriteria()), 'none');

    expect($process->getExitCode())->toBe(2)
        ->and($process->getOutput())->toContain(
            'violation: findings: a Critical or security finding is fixed in this ticket and never becomes a follow-up task: ' . $finding,
        );
})->with([
    'critical bug' => [jiraSummaryFirstFinding()],
    'moderate security' => [jiraSummaryFindingLine('security', 'Token se zapisuje do logu.', '🟡')],
]);
