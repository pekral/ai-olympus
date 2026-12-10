<?php

declare(strict_types = 1);

/**
 * @param array{blocks: list<array{title: string, group: int, body: list<string>}>, groups: int} $layout
 * @param list<string> $lines
 * @return list<string>
 */
function jiraSummaryTitleViolations(array $layout, array $lines): array
{
    $shared = $layout['groups'] > 0 ? jiraSummaryGroupBlocks($layout['blocks'], 0)[1] ?? null : null;
    $headings = array_filter($lines, static fn (string $line): bool => preg_match(JIRA_SUMMARY_GROUP_HEADING, $line) === 1);
    $numbers = array_values(array_map(static fn (string $heading): string => explode(' ', $heading)[2], $headings));
    $violations = [];

    for ($group = 0; $group <= $layout['groups']; $group++) {
        $blocks = jiraSummaryGroupBlocks($layout['blocks'], $group);
        $number = $numbers[$group - 1] ?? '';
        $sharedBlocker = $shared !== null && str_starts_with($shared['title'], '⚠️ ') && $number !== ''
            && preg_match('/\bPR ' . preg_quote($number, '/') . '(?![0-9])/u', implode(' ', $shared['body'])) === 1;
        $sections = jiraSummarySectionTitles($group, $layout['groups'], count($blocks));

        foreach ($sections as $index => $section) {
            $violations = [...$violations, ...jiraSummarySectionViolations($section, $blocks[$index] ?? null, $sharedBlocker)];
        }
    }

    return $violations;
}

/**
 * @return list<string>
 */
function jiraSummarySectionTitles(int $group, int $groups, int $count): array
{
    $sections = $group === 0 ? ['Acceptance criteria|Akceptační kritéria'] : [];

    if ($group !== 0 || $groups === 0 || $count > 1) {
        $sections[] = 'Findings from the code review|Nálezy z kontroly kódu';
    }

    if ($group !== 0 || $groups === 0) {
        $sections[] = 'Test scenarios|Testovací scénáře';
        $sections[] = 'What changed and what it affects|Co se změnilo a co to ovlivní';
    }

    return $sections;
}

/**
 * @param array{title:string, body:list<string>, group:int}|null $block
 * @return list<string>
 */
function jiraSummarySectionViolations(string $section, ?array $block, bool $sharedBlocker): array
{
    $changes = str_starts_with($section, 'What changed');

    if ($block === null || !jiraSummarySectionMatches($section, $block['title']) || $block['body'] === []) {
        return ['sections: expected a populated section with the prescribed title: ' . $section];
    }

    $icon = explode(' ', $block['title'], 2)[0];

    return match (true) {
        $changes => [],
        str_starts_with($section, 'Findings') => jiraSummaryFindingsStatus($block['body'], $icon, $sharedBlocker),
        str_starts_with($section, 'Acceptance') => jiraSummaryCriteriaStatus($block['body'], $icon),
        default => jiraSummaryScenarioViolations($block['body'], $icon),
    };
}

function jiraSummarySectionMatches(string $section, string $title): bool
{
    $prefix = str_starts_with($section, 'What changed') ? '' : JIRA_SUMMARY_STATUS . ' ';

    return preg_match("/^{$prefix}(?:{$section})$/uD", $title) === 1;
}

/**
 * @param list<string> $body
 * @return array<int, string>
 */
function jiraSummaryActionableFindings(array $body): array
{
    return array_filter(
        $body,
        static fn (string $line, int $index): bool => preg_match(JIRA_SUMMARY_FINDING_TYPE, $line, $match) === 1
            && (($match['question'] ?? '') === '' || !jiraSummaryQuestionIsClosed($body, $index)),
        ARRAY_FILTER_USE_BOTH,
    );
}

/**
 * @param list<string> $body
 * @return list<string>
 */
function jiraSummaryFindingsStatus(array $body, string $icon, bool $sharedBlocker): array
{
    if ((jiraSummaryActionableFindings($body) !== [] || $sharedBlocker) && $icon !== '⚠️') {
        return ['findings: show a warning title for an open finding or shared blocker'];
    }

    return [];
}

/**
 * The criteria title shows a warning when the block holds a bullet, that is an open criterion.
 *
 * @param list<string> $body
 * @return list<string>
 */
function jiraSummaryCriteriaStatus(array $body, string $icon): array
{
    $open = array_filter(
        $body,
        static fn (string $line, int $index): bool => preg_match('/^\* \S/u', $line) === 1
            && (!jiraSummaryQuestionIsClosed($body, $index) || preg_match(JIRA_SUMMARY_CODE_UNCONFIRMED, $body[$index + 1]) === 1),
        ARRAY_FILTER_USE_BOTH,
    );
    $expected = $open === [] ? '✅' : '⚠️';

    return $icon === $expected ? [] : ['sections: the criteria title must show a warning for an open criterion and a check mark otherwise'];
}

/**
 * Checks the introduction and the numbered scenarios: each item is a bold title with its status icon in the colour of
 * its result, followed by four paragraphs, the prerequisite, the steps, the expected result and the test result.
 *
 * @param list<string> $body
 * @return list<string>
 */
function jiraSummaryScenarioViolations(array $body, string $icon): array
{
    $introduction = [];
    $items = [];

    foreach ($body as $line) {
        if (preg_match('/^# /u', $line) === 1) {
            $items[] = [$line];
        } elseif ($items === []) {
            $introduction[] = $line;
        } else {
            $items[count($items) - 1][] = $line;
        }
    }

    $malformed = array_filter($items, jiraSummaryScenarioItemIsMalformed(...));

    return [
        ...jiraSummaryScenarioOpeningViolations($introduction, $items),
        ...jiraSummaryAccountRestrictedScenarioViolations($introduction, $items),
        ...array_map(
            static fn (array $item): string => 'sections: write each scenario as a numbered item with a bold title that starts with its status icon '
                . 'and has the colour of its result, ✅ #216e4e, ❌ #ae2e24, ⚠️ #946f00, followed by a complete local testability marker in the same colour, '
                . 'then the paragraphs Prerequisite, Steps, Expected result and '
                . 'Test result: ' . $item[0],
            array_values($malformed),
        ),
        ...jiraSummaryScenarioIconViolations($items, $icon),
    ];
}

/**
 * @param list<string> $introduction
 * @param list<non-empty-list<string>> $items
 * @return list<string>
 */
function jiraSummaryAccountRestrictedScenarioViolations(array $introduction, array $items): array
{
    $opening = implode(' ', $introduction);
    $restriction = jiraSummaryScenarioAccountRestriction($opening, array_column($items, 0));

    if ($restriction === null) {
        return [];
    }

    [$accounts, $locality] = $restriction;
    $pattern = '/' . preg_quote($accounts, '/') . '\s*\((?=[^)]*[\p{L}\p{N}])[^)]+\)/iu';
    $violations = preg_match($pattern, $opening) === 1
        ? []
        : ['sections: list the selected test accounts in the scenarios introduction'];

    foreach ($items as $item) {
        $violations = [...$violations, ...jiraSummaryRestrictedScenarioItemViolations($item, $accounts, $locality)];
    }

    return $violations;
}

/**
 * @param list<string> $titles
 * @return array{string, string}|null
 */
function jiraSummaryScenarioAccountRestriction(string $opening, array $titles): ?array
{
    $titlesText = implode("\n", $titles);
    $localities = [
        'selected test accounts' => 'locally: no, because the change applies only to selected test accounts',
        'vybrané testovací účty' => 'lokálně: ne, protože změna platí jen pro vybrané testovací účty',
    ];

    foreach ($localities as $accounts => $locality) {
        if (preg_match('/' . preg_quote($accounts, '/') . '/iu', $opening) === 1 || str_contains($titlesText, '(' . $locality . '){color}')) {
            return [$accounts, $locality];
        }
    }

    return null;
}

/**
 * @param non-empty-list<string> $item
 * @return list<string>
 */
function jiraSummaryRestrictedScenarioItemViolations(array $item, string $accounts, string $locality): array
{
    $title = [];

    if (preg_match(JIRA_SUMMARY_SCENARIO_TITLE, $item[0], $title) !== 1 || $title['icon'] !== '⚠️') {
        return ['sections: a selected-test-account scenario is locally unavailable and pending: ' . $item[0]];
    }

    $violations = [];

    if ($title['locality'] !== $locality) {
        $violations[] = 'sections: every selected-test-account scenario is locally unavailable because the change applies only to those accounts: '
            . $item[0];
    }

    if (!str_contains($item[4] ?? '', $accounts)) {
        $violations[] = 'sections: the test result of a selected-test-account scenario names why the interactive test did not run: ' . $item[0];
    }

    return $violations;
}

/**
 * @param list<string> $introduction
 * @param list<non-empty-list<string>> $items
 * @return list<string>
 */
function jiraSummaryScenarioOpeningViolations(array $introduction, array $items): array
{
    $violations = [];

    if (count($introduction) !== 1 || preg_match('/^(?:\* |- |  )/u', $introduction[0]) === 1) {
        $violations[] = 'sections: open the scenarios with one introduction paragraph above the numbered list';
    }

    return $items === [] ? [...$violations, 'sections: list the scenarios as a numbered list'] : $violations;
}

/**
 * @param list<non-empty-list<string>> $items
 * @return list<string>
 */
function jiraSummaryScenarioIconViolations(array $items, string $icon): array
{
    $icons = array_map(
        static fn (array $item): ?string => preg_match(JIRA_SUMMARY_SCENARIO_TITLE, $item[0], $title) === 1 ? $title['icon'] : null,
        $items,
    );
    $known = array_filter($icons, is_string(...));
    $expected = match (true) {
        in_array('⚠️', $known, true), in_array('❌', $known, true), !in_array('✅', $known, true) => '⚠️',
        default => '✅',
    };

    return $icon === $expected ? [] : ['sections: the title must show the most urgent item status'];
}

/**
 * @param non-empty-list<string> $item
 */
function jiraSummaryScenarioItemIsMalformed(array $item): bool
{
    $coloured = preg_match(JIRA_SUMMARY_SCENARIO_TITLE, $item[0], $title) === 1
        && JIRA_SUMMARY_SCENARIO_COLOURS[$title['icon']] === $title['colour']
        && JIRA_SUMMARY_SCENARIO_COLOURS[$title['icon']] === $title['localColour'];

    if (!$coloured) {
        return true;
    }

    $paragraphs = jiraSummaryScenarioParagraphs($item, $title['icon']);

    if (count($paragraphs) !== count(JIRA_SUMMARY_SCENARIO_LABELS)) {
        return true;
    }

    foreach (JIRA_SUMMARY_SCENARIO_LABELS as $position => $names) {
        if (preg_match('/^  \*(?:' . implode('|', $names) . '):\* \S/u', $paragraphs[$position]) !== 1) {
            return true;
        }
    }

    return jiraSummaryScenarioOutcomeMismatch($paragraphs[3], $title['icon']);
}

/**
 * @param non-empty-list<string> $item
 * @return list<string>
 */
function jiraSummaryScenarioParagraphs(array $item, string $icon): array
{
    $paragraphs = array_slice($item, 1);
    $reference = $paragraphs[4] ?? '';

    if ($icon === '❌' && preg_match(JIRA_SUMMARY_SCENARIO_FINDING, $reference) === 1) {
        array_pop($paragraphs);
    }

    return $paragraphs;
}

function jiraSummaryScenarioOutcomeMismatch(string $result, string $icon): bool
{
    return match (true) {
        preg_match('/^  \*[^*]+:\* (?:Neprošlo|Failed)\b/iu', $result) === 1 => $icon !== '❌',
        preg_match('/^  \*[^*]+:\* (?:Prošlo|Passed)\b/iu', $result) === 1 => $icon !== '✅',
        default => false,
    };
}

/**
 * @param list<string> $lines
 */
function jiraSummaryOrdinaryFindingCount(array $lines): int
{
    $count = 0;

    foreach ($lines as $line) {
        if (preg_match(JIRA_SUMMARY_TRACKED_HEADING, $line) === 1) {
            break;
        }

        if (preg_match(JIRA_SUMMARY_FINDING_TYPE, $line, $match) === 1 && $match['type'] !== '') {
            $count++;
        }
    }

    return $count;
}

/**
 * @param list<array{title: string, group: int, body: list<string>}> $blocks
 * @param list<array{title: string, group: int, body: list<string>}> $findings
 * @return list<string>
 */
function jiraSummaryScenarioFindingViolations(array $blocks, array $findings, bool $mergeReadiness): array
{
    $counts = [];

    foreach ($findings as $block) {
        $group = $block['group'];
        $counts[$group] = ($counts[$group] ?? 0) + jiraSummaryOrdinaryFindingCount($block['body']);
    }

    $violations = [];

    foreach ($blocks as $block) {
        $maximum = $mergeReadiness ? 0 : ($counts[$block['group']] ?? 0);
        $violations = [...$violations, ...jiraSummaryExcessScenarioReferences($block['body'], $maximum)];
    }

    return $violations;
}

/**
 * @param list<string> $lines
 * @return list<string>
 */
function jiraSummaryExcessScenarioReferences(array $lines, int $maximum): array
{
    $violations = [];

    foreach ($lines as $line) {
        if (preg_match(JIRA_SUMMARY_SCENARIO_FINDING, $line, $reference) === 1 && (int) $reference['number'] > $maximum) {
            $violations[] = 'scenarios: a failed scenario must reference an existing numbered finding in its pull request: ' . trim($line);
        }
    }

    return $violations;
}

/**
 * @param array{stray: list<string>, violations: list<string>} $layout
 * @return list<string>
 */
function jiraSummaryLayoutViolations(array $layout): array
{
    return [
        ...$layout['violations'],
        ...array_map(static fn (string $line): string => 'sections: text outside a collapsed block: ' . $line, $layout['stray']),
    ];
}

/**
 * @param array{blocks: list<array{title: string, group: int, body: list<string>}>, groups: int, stray: list<string>, violations: list<string>} $layout
 * @param list<string> $knownFixes
 * @return array{criteria: array{title: string, group: int, body: list<string>}|null, findings: list<array{title: string, group: int, body: list<string>}>, violations: list<string>}
 */
function jiraMergeReadinessSections(array $layout, string $criteria, array $knownFixes): array
{
    [$sections, $violations] = jiraMergeReadinessOrderedSections($layout);
    $criteriaBlock = $sections[0] ?? null;
    $findings = isset($sections[1]) ? [$sections[1]] : [];

    if ($criteriaBlock === null && $criteria === 'present') {
        $violations[] = 'sections: merge-readiness requires an acceptance criteria section';
    } elseif ($criteriaBlock !== null) {
        $violations = [...$violations, ...jiraSummaryCriteriaViolations($criteriaBlock, $criteria, [])];
    }

    $pendingFix = array_filter($knownFixes, static fn (string $fix): bool => !str_starts_with($fix, 'merged:linked='));

    if ($findings !== [] && jiraSummaryActionableFindings($findings[0]['body']) === [] && $pendingFix === []) {
        $violations[] = 'findings: merge-readiness findings require an actionable point';
    }

    if (isset($sections[3])) {
        $violations = [...$violations, ...jiraSummaryChangesViolations([$sections[3]], allowPointLabels: false)];
    }

    return ['criteria' => $criteriaBlock, 'findings' => $findings, 'violations' => $violations];
}

/**
 * @param array{blocks: list<array{title: string, group: int, body: list<string>}>, groups: int, stray: list<string>, violations: list<string>} $layout
 * @return array{array<int, array{title: string, group: int, body: list<string>}>, list<string>}
 */
function jiraMergeReadinessOrderedSections(array $layout): array
{
    $violations = jiraSummaryLayoutViolations($layout);
    $titles = jiraSummarySectionTitles(0, 0, 0);
    $sections = [];
    $previous = -1;

    if ($layout['groups'] !== 0) {
        $violations[] = 'sections: a merge-readiness summary uses issue-level sections';
    }

    foreach ($layout['blocks'] as $block) {
        $position = array_key_first(array_filter($titles, static fn (string $title): bool => jiraSummarySectionMatches($title, $block['title'])));

        if ($position === null) {
            $violations[] = 'sections: unexpected merge-readiness section: ' . $block['title'];

            continue;
        }

        if ($position <= $previous) {
            $violations[] = 'sections: merge-readiness sections must follow the template order without duplicates';
        }

        $violations = [...$violations, ...jiraSummarySectionViolations($titles[$position], $block, false)];
        $sections[$position] = $block;
        $previous = $position;
    }

    return [$sections, $violations];
}
