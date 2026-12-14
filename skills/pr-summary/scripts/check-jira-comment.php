<?php

declare(strict_types = 1);

require __DIR__ . '/../../_shared/report-check-common.php';
require __DIR__ . '/jira-section-status.php';
require __DIR__ . '/jira-link-checks.php';
require __DIR__ . '/jira-mention-placement.php';
require __DIR__ . '/tracked-jira-fixes.php';

const JIRA_SUMMARY_MAX_CHARACTERS = 4_500;

const JIRA_SUMMARY_MAX_CHANGES_CHARACTERS = 600;

const JIRA_SUMMARY_SECTIONS_WITHOUT_CRITERIA = 3;

const JIRA_SUMMARY_ANSWERS = ['Answers since the last review', 'Odpovědi od posledního review'];

const JIRA_SUMMARY_RETIRED_BYLINE = 'AI Olympus · ';

const JIRA_SUMMARY_SCENARIO_TITLE = '/^# \{color:(?<colour>#[0-9a-f]{6})\}\*(?<icon>✅|❌|⚠️) (?<scenario>[^*]+)\*\{color\} '
    . '\{color:(?<localColour>#[0-9a-f]{6})\}(?<local>\((?<locality>lokálně: ano(?:, když \S(?:.*\S)?)?'
    . '|lokálně: ne, protože \S(?:.*\S)?|locally: yes(?:, when \S(?:.*\S)?)?|locally: no, because \S(?:.*\S)?)\))\{color\}$/u';

const JIRA_SUMMARY_SCENARIO_COLOURS = ['✅' => '#216e4e', '❌' => '#ae2e24', '⚠️' => '#946f00'];

const JIRA_SUMMARY_SCENARIO_FINDING = '/^  \*(?:Finding|Nález):\* (?<number>[1-9][0-9]*)$/uD';

const JIRA_SUMMARY_SCENARIO_LABELS = [
    ['Prerequisite', 'Předpoklad'],
    ['Steps', 'Kroky'],
    ['Expected result', 'Očekávaný výsledek'],
    ['Test result', 'Výsledek testu'],
];

const JIRA_SUMMARY_GROUP_HEADING = '/^h3\. PR #(?<number>[1-9][0-9]*) — (?=\S)[^{}\p{C}]+$/uD';

const JIRA_SUMMARY_BLOCK_OPEN = '/^\{expand:(?<title>[^{}]+)\}$/u';

const JIRA_SUMMARY_BLOCK_CLOSE = '{expand}';

const JIRA_SUMMARY_STATUS = '(?:✅|⚠️)';

const JIRA_SUMMARY_FINDING_TYPE = '/^\* (?:(?<icon>🔴|🟡|🟢) \{color:(?<colour>#[0-9a-f]{6})\}\*\((?<type>security|bug|tests|refactor|performance|documentation)\):\*\{color\}'
    . '|(?<question>ℹ️) \*\(question\):\*) \S/u';

const JIRA_SUMMARY_THREAD_ANSWER = '#^  ✅ \*(?:Answer|Odpověď)\* \([^()\[\],]+, [^()\[\]]+\): \S.*(?: '
    . '\[(?:Source reply|Odpověď ve vlákně)\|https://[a-z0-9.-]+/browse/[A-Z][A-Z0-9_]+-[1-9][0-9]*\?focusedCommentId=[1-9][0-9]*\]'
    . '| (?:Kód to splňuje|Kód to zatím nesplňuje|Kód jsem v tomhle bodě neověřil|The code matches|The code still differs|I could not verify the code)'
    . '\. (?:Sloučení to (?:ne)?blokuje|This (?:blocks|does not block) the merge)\.)$#uD';

const JIRA_SUMMARY_QUESTION_CONTEXT = '#^  \*(?:What the documentation says|Co říká dokumentace|Who settles this question|Kdo rozhodne)\*:\s+\S.*$#uD';

const JIRA_SUMMARY_STILL_BLOCKS = '/(?:Sloučení to blokuje|This blocks the merge)\.(?: \[|$)/u';

const JIRA_SUMMARY_CODE_UNCONFIRMED = '/(?:Kód to zatím nesplňuje|Kód jsem v tomhle bodě neověřil|The code still differs|I could not verify the code)\./u';

const JIRA_SUMMARY_SEVERITY_COLOURS = ['🔴' => '#ae2e24', '🟡' => '#946f00', '🟢' => '#216e4e'];

const JIRA_SUMMARY_SEVERITY_ORDER = ['🔴', '🟡', '🟢', 'ℹ️'];

const JIRA_SUMMARY_HOW_TO_FIX = '/^  \*(?:How to fix|Jak opravit):\* \S/u';

const JIRA_SUMMARY_FIX_HERE = '/^  \*(?:Fix in this ticket|Opravit v tomhle ticketu):\* \S/u';

const JIRA_SUMMARY_FOLLOW_UP = '/^  \*(?:Follow-up task|Navazující úkol):\* \S.* '
    . '(?:I am not creating the task yet, I will create it when it is needed\.|Úkol zatím nezakládám, založím ho, až bude potřeba\.)$/u';

const JIRA_SUMMARY_COLOURED = ['/^\* (?:🔴|🟡|🟢) \{color:#[0-9a-f]{6}\}\*\([a-z]+\):\*\{color\}/u', JIRA_SUMMARY_SCENARIO_TITLE];

const JIRA_SUMMARY_JIRA_STATE = '/Nic není sloučené ani nasazené|Nothing is merged or deployed/iu';

const JIRA_SUMMARY_TYPE_ORDER = ['security', 'bug', 'tests', 'refactor', 'performance', 'documentation'];

const JIRA_SUMMARY_LINK_VIOLATION = 'links: a link points into a pull request of the task or to an issue of its JIRA site: ';

const JIRA_SUMMARY_CONVERTER = __DIR__ . '/../../code-review-jira/scripts/wiki-markup-to-adf.php';

const JIRA_SUMMARY_MENTION = '[~accountid:';

const JIRA_SUMMARY_MARKDOWN = '/^(?:#{2,6}\s|>|-\s)|\*\*[^\s*]|`|\]\(/u';

const JIRA_SUMMARY_DEVELOPER_TOKEN = '/' . REPORT_CHECK_DEVELOPER_TOKEN . '/u';

const JIRA_SUMMARY_USAGE = "Usage: check-jira-comment.php --criteria <present|none> [--author <account-id|none>] [--product-owner <account-id|none>]\n"
    . "       --repository <owner/name> --pull-request <number> [--pull-request <number>...] --jira-issue <issue-url> [--revision <commit>]"
    . " [--tester <account-id|none>] <source-file>\n"
    . "  Checks the Wiki source. --known-fix <pending|merged>:<linked|missing>=<issue>|<pr>\n"
    . "  --shape merge-readiness  use before --criteria to check a merge-preparation summary\n"
    . "  --criteria present the issue has explicit requirements; the criteria block is prose, and each open one is a bullet\n"
    . "  --criteria none    the issue states no requirements; the criteria block is one sentence that says so\n"
    . "  --author <id>      the JIRA account ID of the author of the changes; the opening paragraph and every line\n"
    . "                     \"Fix in this ticket\" mention it\n"
    . "  --author none      no JIRA account matches the author, so nobody mentions the author (the default)\n"
    . "  --product-owner <id>  the JIRA account ID of the product owner; the opening paragraph and every question mention it\n"
    . "  --product-owner none  no confirmed product-owner account, so nobody mentions the product owner (the default)\n"
    . "  --tester <id>      the confirmed account that settles a tester question; it may be mentioned only on that question\n"
    . "  --repository       the task repository, from a pull-request URL that assert-current-repo.sh accepted\n"
    . "  --pull-request     a pull request of that repository a link may point into, once per pull request\n"
    . "  --jira-issue       the URL of the task issue; a link may point to an issue of its JIRA site\n"
    . "  --documentation-link  the exact verified HTTPS documentation URL, once per referenced page\n"
    . "  --tracked-fix     approved Severity=https://tracker/fix from the verified review, once per displayed gap\n"
    . "  --revision         the full hash of the reviewed head commit; a file link may point only to that commit, and\n"
    . "                     without it every file link is refused\n"
    . "  --scenario-report  accepted browser scenario JSON; bind its rows to the native Test scenarios section\n"
    . "  --scenario-pull-request  current pull request of a grouped source; required with a scenario report there\n"
    . "  Exit codes: 0 the source passes, 1 usage or read error, 2 at least one violation.\n"
    . "  stdout: one `violation: <check>: <detail>` line per violation.\n";

/**
 * @param list<string> $lines
 * @return array{blocks: list<array{title: string, group: int, body: list<string>}>, groups: int, stray: list<string>, violations: list<string>}
 */
function jiraSummaryLayout(array $lines): array
{
    $state = ['blocks' => [], 'groups' => 0, 'open' => null, 'stray' => [], 'violations' => []];

    foreach (array_slice($lines, 1) as $line) {
        $state = $state['open'] === null ? jiraSummaryLineOutsideBlock($state, $line) : jiraSummaryLineInsideBlock($state, $line);
    }

    if ($state['open'] !== null) {
        $state['violations'][] = 'blocks: a collapsed block without its closing line: ' . $state['open']['title'];
    }

    return ['blocks' => $state['blocks'], 'groups' => $state['groups'], 'stray' => $state['stray'], 'violations' => $state['violations']];
}

/**
 * @param array{blocks: list<array{title: string, group: int, body: list<string>}>, groups: int, open: array{title: string, group: int, body: list<string>}|null, stray: list<string>, violations: list<string>} $state
 * @return array{blocks: list<array{title: string, group: int, body: list<string>}>, groups: int, open: array{title: string, group: int, body: list<string>}|null, stray: list<string>, violations: list<string>}
 */
function jiraSummaryLineOutsideBlock(array $state, string $line): array
{
    if (preg_match(JIRA_SUMMARY_BLOCK_OPEN, $line, $match) === 1) {
        $state['open'] = ['body' => [], 'group' => $state['groups'], 'title' => trim($match['title'])];
    } elseif (preg_match(JIRA_SUMMARY_GROUP_HEADING, $line) === 1) {
        $state['groups']++;
    } else {
        $state['stray'][] = $line;
    }

    return $state;
}

/**
 * @param array{blocks: list<array{title: string, group: int, body: list<string>}>, groups: int, open: array{title: string, group: int, body: list<string>}, stray: list<string>, violations: list<string>} $state
 * @return array{blocks: list<array{title: string, group: int, body: list<string>}>, groups: int, open: array{title: string, group: int, body: list<string>}|null, stray: list<string>, violations: list<string>}
 */
function jiraSummaryLineInsideBlock(array $state, string $line): array
{
    if ($line === JIRA_SUMMARY_BLOCK_CLOSE) {
        $state['blocks'][] = $state['open'];
        $state['open'] = null;
    } elseif (preg_match(JIRA_SUMMARY_BLOCK_OPEN, $line) === 1) {
        $state['violations'][] = 'blocks: a collapsed block inside another one: ' . $line;
    } else {
        $state['open']['body'][] = $line;
    }

    return $state;
}

/**
 * @param list<array{title: string, group: int, body: list<string>}> $blocks
 * @return list<string>
 */
function jiraSummaryChangesViolations(array $blocks, bool $allowPointLabels = true): array
{
    $block = array_slice($blocks, -1)[0] ?? null;

    if ($block === null) {
        return [];
    }

    $violations = [];
    $prose = array_filter($block['body'], static fn (string $line): bool => preg_match('/^\* \S/u', $line) !== 1);
    $length = mb_strlen(implode(' ', $block['body']));

    if (preg_match('/\bTL\W?DR\b/iu', $block['title']) === 1) {
        $violations[] = 'changes: the final section carries no TL;DR label: ' . $block['title'];
    }

    if ($block['body'] === [] || $prose !== []) {
        $violations[] = 'changes: write what changed and what it affects as a few bullets, one fact per bullet';
    }

    foreach ($block['body'] as $line) {
        $point = substr($line, strlen('* '));

        if (preg_match('/^\* \S/u', $line) === 1 && jiraSummaryChangesHasMisplacedBold($point, $allowPointLabels)) {
            $violations[] = 'changes: only a point that breaks backward compatibility is bold, and then the whole point: ' . $line;
        }
    }

    if ($length > JIRA_SUMMARY_MAX_CHANGES_CHARACTERS) {
        $violations[] = sprintf('changes: %d characters, the limit is %d', $length, JIRA_SUMMARY_MAX_CHANGES_CHARACTERS);
    }

    return $violations;
}

function jiraSummaryChangesHasMisplacedBold(string $point, bool $allowPointLabels): bool
{
    if ($allowPointLabels && preg_match('/^\*[^*]+\.\* [^*]+$/uD', $point) === 1) {
        return false;
    }

    return preg_match('/(?<![\p{L}\p{N}])\*[^*\s]/u', $point) === 1 && preg_match('/^\*[^*]+\*$/u', $point) !== 1;
}

/**
 * @return list<string>
 */
function jiraSummaryIconViolations(string $source): array
{
    $withoutScenarioTitles = (string) preg_replace(JIRA_SUMMARY_SCENARIO_TITLE . 'm', '', $source);

    return preg_match('/🤖|❌/u', $withoutScenarioTitles) === 1 ? ['content: use the current summary icons'] : [];
}

/**
 * @param list<array{title: string, group: int, body: list<string>}> $blocks
 * @return list<string>
 */
function jiraSummaryBodyLines(array $blocks): array
{
    return array_merge([], ...array_map(static fn (array $block): array => $block['body'], $blocks));
}

/**
 * @param list<string> $body
 * @return list<string>
 */
function jiraSummaryQuestionLines(array $body, bool $openOnly = false): array
{
    return array_values(array_filter(
        $body,
        static fn (string $line, int $index): bool => preg_match(JIRA_SUMMARY_FINDING_TYPE, $line, $match) === 1
            && ($match['question'] ?? '') !== '' && (!$openOnly || !jiraSummaryQuestionHasAnswer($body, $index)),
        ARRAY_FILTER_USE_BOTH,
    ));
}

/**
 * @param list<string> $body
 */
function jiraSummaryQuestionHasAnswer(array $body, int $index): bool
{
    return preg_match(JIRA_SUMMARY_THREAD_ANSWER, $body[$index + 1] ?? '') === 1 && !str_starts_with($body[$index + 2] ?? '', '  ');
}

/**
 * @param list<string> $body
 */
function jiraSummaryQuestionIsClosed(array $body, int $index): bool
{
    return jiraSummaryQuestionHasAnswer($body, $index)
        && preg_match(JIRA_SUMMARY_STILL_BLOCKS, $body[$index + 1]) === 0;
}

/**
 * @return list<string>
 */
function jiraSummaryMentionedIds(string $line): array
{
    preg_match_all('/\[~accountid:([^\]]+)\]/u', $line, $mentions);

    return $mentions[1];
}

function jiraSummaryStartsWithMention(string $line, string $id): bool
{
    return $id !== 'none'
        && preg_match(
            '/^(?:  \*[^*]+:\*|\* ℹ️ \*\(question\):\*) ' . preg_quote(JIRA_SUMMARY_MENTION . $id . ']', '/') . ' \S/u',
            $line,
        ) === 1
        && jiraSummaryMentionedIds($line) === [$id];
}

/**
 * @param list<string> $recipients
 */
function jiraSummaryQuestionStartsWithApprovedRecipient(string $line, array $recipients): bool
{
    $ids = jiraSummaryMentionedIds($line);

    return count($ids) === 1
        && in_array($ids[0], $recipients, true)
        && jiraSummaryStartsWithMention($line, $ids[0]);
}

/**
 * @return list<string>
 */
function jiraSummaryMentionPlacementViolations(JiraSummaryMentionPlacement $placement): array
{
    $violations = [];

    foreach ($placement->lines as $index => $line) {
        $ids = jiraSummaryMentionedIds($line);
        $permitted = match (true) {
            $index === 0 => array_diff($ids, $placement->openingRecipients) === [] && ($placement->reviewOnly
                || (count($ids) === count(array_unique($ids))
                    && preg_match('/(?<!^)(?<![.!?,] )\[~accountid:/u', $line) !== 1)),
            in_array($line, $placement->fixes, true) => $ids === [] || jiraSummaryStartsWithMention($line, $placement->author),
            in_array($line, $placement->priorQuestions, true) => true,
            in_array($line, $placement->questions, true) => $ids === []
                || jiraSummaryQuestionStartsWithApprovedRecipient($line, $placement->recipients),
            default => $ids === [],
        };

        if (!$permitted) {
            $violations[] = 'mention: only the opening paragraph, a line "Fix in this ticket" and a question mention anyone: ' . $line;
        }
    }

    return $violations;
}

/**
 * @param list<string> $pendingQuestions
 * @return list<string>
 */
function jiraSummaryRequiredMentionViolations(JiraSummaryMentionPlacement $placement, array $pendingQuestions): array
{
    return [
        ...array_map(
            static fn (string $line): string => 'mention: a line "Fix in this ticket" starts with the mention of the author: ' . $line,
            $placement->reviewOnly || $placement->author === 'none'
                ? []
                : array_values(array_filter(
                    $placement->fixes,
                    static fn (string $line): bool => !jiraSummaryStartsWithMention($line, $placement->author),
                )),
        ),
        ...array_map(
            static fn (string $line): string => 'mention: a question starts with its confirmed product owner, author or tester: ' . $line,
            $placement->recipients === [] ? [] : array_values(array_filter(
                $pendingQuestions,
                static fn (string $line): bool => !jiraSummaryQuestionStartsWithApprovedRecipient($line, $placement->recipients),
            )),
        ),
    ];
}

/**
 * Mentions stand only where an action is expected, and each one starts its sentence: the opening paragraph names who
 * acts, a line "Fix in this ticket" starts with the author, and a question starts with its confirmed owner.
 *
 * @param list<array{title: string, group: int, body: list<string>}> $findings
 * @param list<string> $lines
 * @param list<string> $recipients
 * @param list<string> $priorQuestions
 * @return list<string>
 */
function jiraSummaryMentionViolations(array $findings, array $lines, string $author, array $recipients, array $priorQuestions, bool $reviewOnly): array
{
    $body = jiraSummaryBodyLines($findings);
    $fixes = array_values(array_filter($body, static fn (string $line): bool => preg_match(JIRA_SUMMARY_FIX_HERE, $line) === 1));
    $allQuestions = jiraSummaryQuestionLines($body);
    $questions = array_values(array_diff(jiraSummaryQuestionLines($body, openOnly: true), $priorQuestions));
    $expected = array_values(array_unique(array_filter([
        $fixes !== [] ? $author : 'none',
        ...array_merge([], ...array_map(jiraSummaryMentionedIds(...), $questions)),
    ], static fn (string $id): bool => $id !== 'none')));
    $openingRecipients = $reviewOnly ? $recipients : $expected;
    $missing = array_diff($expected, jiraSummaryMentionedIds($lines[0] ?? ''));
    $placement = new JiraSummaryMentionPlacement($lines, $fixes, $priorQuestions, $allQuestions, $openingRecipients, $recipients, $reviewOnly, $author);

    return [
        ...jiraSummaryMentionPlacementViolations($placement),
        ...jiraSummaryRequiredMentionViolations($placement, $questions),
        ...($missing === [] ? [] : [
            'mention: the opening paragraph mentions each person who must act: the author for fixes '
                . 'and every confirmed question recipient',
        ]),
    ];
}

/**
 * @return list<string>
 */
function jiraSummaryConfirmedMentionRecipients(JiraSummaryTask $task): array
{
    return array_values(array_filter(
        [$task->author, $task->productOwner, $task->tester],
        static fn (string $id): bool => $id !== 'none',
    ));
}

/**
 * @return array<mixed>|null
 */
function jiraSummaryAdf(string $source): ?array
{
    $process = proc_open([PHP_BINARY, JIRA_SUMMARY_CONVERTER], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);

    if (!is_resource($process)) {
        return null;
    }

    fwrite($pipes[0], $source);
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $adf = proc_close($process) === 0 && is_string($output) ? json_decode($output, associative: true) : null;

    return is_array($adf) ? $adf : null;
}

/**
 * @return array<mixed>
 */
function jiraSummaryAdfAttributes(mixed $node): array
{
    return is_array($node) && is_array($node['attrs'] ?? null) ? $node['attrs'] : [];
}

/**
 * @param array<mixed> $node
 * @return list<array<mixed>>
 */
function jiraSummaryAdfChildren(array $node): array
{
    return array_values(array_filter(is_array($node['content'] ?? null) ? $node['content'] : [], is_array(...)));
}

function jiraSummaryJson(mixed $value): string
{
    return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

/**
 * @param array<mixed> $node
 * @return list<mixed>
 */
function jiraSummaryAdfHrefs(array $node): array
{
    $marks = is_array($node['marks'] ?? null) ? $node['marks'] : [];
    $attributes = [...array_map(jiraSummaryAdfAttributes(...), array_values($marks)), jiraSummaryAdfAttributes($node)];

    return array_values(array_filter(
        array_map(static fn (array $attribute): mixed => $attribute['href'] ?? $attribute['url'] ?? null, $attributes),
        static fn (mixed $href): bool => $href !== null,
    ));
}

/**
 * @param array<mixed> $node
 * @param list<string> $priorMentions
 * @return list<string>
 */
function jiraSummaryAdfNodeViolations(array $node, JiraSummaryTask $task, array $priorMentions): array
{
    $refused = array_filter(jiraSummaryAdfHrefs($node), static fn (mixed $href): bool => !is_string($href) || !$task->allowsLink($href));
    $violations = array_map(
        static fn (mixed $href): string => JIRA_SUMMARY_LINK_VIOLATION . jiraSummaryJson($href),
        array_values($refused),
    );
    $mention = jiraSummaryAdfAttributes($node)['id'] ?? null;

    $people = array_diff([$task->author, $task->productOwner, $task->tester, ...$priorMentions], ['none']);

    if (($node['type'] ?? null) === 'mention' && !in_array($mention, $people, true)) {
        $violations[] = 'mention: every mention is the author of the changes or the product owner: ' . jiraSummaryJson($mention);
    }

    if (($node['type'] ?? null) === 'heading' && (jiraSummaryAdfAttributes($node)['level'] ?? null) === 3) {
        $content = jiraSummaryAdfChildren($node);
        $plain = ['type' => 'text', 'text' => $content[0]['text'] ?? ''];

        if ($content !== [$plain]) {
            $violations[] = 'groups: write the pull request summary as plain text';
        }
    }

    return $violations;
}

/**
 * @param array<mixed> $node
 * @param list<string> $priorMentions
 * @return list<string>
 */
function jiraSummaryAdfTargetViolations(array $node, JiraSummaryTask $task, array $priorMentions): array
{
    $childViolations = array_map(static fn (array $child): array => jiraSummaryAdfTargetViolations($child, $task, $priorMentions), jiraSummaryAdfChildren($node));

    return [...jiraSummaryAdfNodeViolations($node, $task, $priorMentions), ...array_merge([], ...$childViolations)];
}

/**
 * @param array<mixed> $node
 */
function jiraSummaryVisibleLength(array $node): int
{
    $attributes = jiraSummaryAdfAttributes($node);
    $mention = ($node['type'] ?? null) === 'mention' && is_string($attributes['id'] ?? null) ? '@' . $attributes['id'] : null;
    $texts = array_filter([$node['text'] ?? null, $attributes['title'] ?? null, $mention], is_string(...));

    return array_sum(array_map(mb_strlen(...), $texts)) + array_sum(array_map(jiraSummaryVisibleLength(...), jiraSummaryAdfChildren($node)));
}

/**
 * @param list<string> $priorMentions
 * @return list<string>
 */
function jiraSummaryPublishedViolations(string $source, JiraSummaryTask $task, array $priorMentions): array
{
    $adf = jiraSummaryAdf($source);

    if ($adf === null) {
        return ['adf: the source does not convert to ADF'];
    }

    $length = jiraSummaryVisibleLength($adf);

    return [
        ...($length > JIRA_SUMMARY_MAX_CHARACTERS ? [sprintf('length: %d characters, the limit is %d', $length, JIRA_SUMMARY_MAX_CHARACTERS)] : []),
        ...jiraSummaryAdfTargetViolations($adf, $task, $priorMentions),
        ...jiraSummaryDocumentationLinkViolations($adf, $task->documentationLinks),
    ];
}

/**
 * Bind the supported Wiki/ADF scenario shape to the accepted report. The source
 * is the exact text the publisher converts to ADF, so this compares the native
 * five-paragraph items rather than a Markdown-only companion table.
 *
 * @param list<array{title: string, group: int, body: list<string>}> $blocks
 * @param list<string> $lines
 * @return list<string>
 */
function jiraSummaryScenarioReportViolations(array $blocks, array $lines, string $reportPath, string $revision, string $pullRequest): array
{
    $report = jiraSummaryAcceptedScenarioReport($reportPath, $revision);

    if ($report === null) {
        return ['scenarios: accepted scenario report is unreadable, malformed, or for another reviewed revision'];
    }

    $selection = jiraSummaryScenarioBlocks($blocks, $lines, $pullRequest);

    if ($selection['violation'] !== null) {
        return [$selection['violation']];
    }

    if (count($selection['blocks']) !== 1) {
        return ['scenarios: the outgoing JIRA source has exactly one native Test scenarios section for the accepted report'];
    }

    $items = jiraSummaryScenarioItems($selection['blocks'][0]['body']);

    if (count($items) !== count($report['scenarios'])) {
        return ['scenarios: the outgoing JIRA Test scenarios rows do not match the accepted report'];
    }

    return jiraSummaryScenarioRowsViolations($report['scenarios'], $items);
}

/**
 * @return array{head: string, round: string, scenarios: list<mixed>}|null
 */
function jiraSummaryAcceptedScenarioReport(string $reportPath, string $revision): ?array
{
    $raw = is_file($reportPath) ? file_get_contents($reportPath) : false;

    return jiraSummaryScenarioReportShape(is_string($raw) ? json_decode($raw, true) : null, $revision);
}

/**
 * @return array{head: string, round: string, scenarios: list<mixed>}|null
 */
function jiraSummaryScenarioReportShape(mixed $report, string $revision): ?array
{
    if (!is_array($report)) {
        return null;
    }

    if (count($report) !== 3 || array_diff(array_keys($report), ['head', 'round', 'scenarios']) !== []) {
        return null;
    }

    $head = $report['head'] ?? null;
    $round = $report['round'] ?? null;
    $scenarios = $report['scenarios'] ?? null;

    if (!is_string($head) || !is_string($round) || !is_array($scenarios)) {
        return null;
    }

    if ($head !== $revision || $round === '' || !array_is_list($scenarios)) {
        return null;
    }

    return [
        'head' => $head,
        'round' => $round,
        'scenarios' => $scenarios,
    ];
}

/**
 * @param list<array{title: string, group: int, body: list<string>}> $blocks
 * @param list<string> $lines
 * @return array{blocks: list<array{title: string, group: int, body: list<string>}>, violation: string|null}
 */
function jiraSummaryScenarioBlocks(array $blocks, array $lines, string $pullRequest): array
{
    $scenarioBlocks = array_values(array_filter(
        $blocks,
        static fn (array $block): bool => preg_match('/^(?:✅|⚠️) (?:Test scenarios|Testovací scénáře)$/u', $block['title']) === 1,
    ));

    if (count(array_unique(array_column($blocks, 'group'))) <= 1) {
        return $pullRequest === ''
            ? ['blocks' => $scenarioBlocks, 'violation' => null]
            : ['blocks' => [], 'violation' => '--scenario-pull-request is only valid for a grouped JIRA source'];
    }

    if ($pullRequest === '') {
        return ['blocks' => [], 'violation' => 'a grouped JIRA source needs --scenario-pull-request for the accepted report'];
    }

    $numbers = [];

    foreach ($lines as $line) {
        if (preg_match(JIRA_SUMMARY_GROUP_HEADING, $line, $match) === 1) {
            $numbers[] = $match['number'];
        }
    }

    $group = array_search($pullRequest, $numbers, true);

    if ($group === false) {
        return ['blocks' => [], 'violation' => '--scenario-pull-request is not a group of the outgoing JIRA source'];
    }

    return [
        'blocks' => array_values(array_filter($scenarioBlocks, static fn (array $block): bool => $block['group'] === $group + 1)),
        'violation' => null,
    ];
}

/**
 * @param list<string> $body
 * @return list<non-empty-list<string>>
 */
function jiraSummaryScenarioItems(array $body): array
{
    $items = [];

    foreach ($body as $index => $line) {
        if (str_starts_with($line, '# ')) {
            $items[] = [$line, ...jiraSummaryItemParagraphs($body, $index)];
        }
    }

    return $items;
}

/**
 * @param list<mixed> $rows
 * @param list<non-empty-list<string>> $items
 * @return list<string>
 */
function jiraSummaryScenarioRowsViolations(array $rows, array $items): array
{
    foreach ($rows as $index => $row) {
        $item = $items[$index] ?? [];

        if ($item === []) {
            return ['scenarios: the outgoing JIRA Test scenarios rows do not match the accepted report'];
        }

        $violation = jiraSummaryScenarioRowViolation($row, $item);

        if ($violation !== null) {
            return [$violation];
        }
    }

    return [];
}

/**
 * @param non-empty-list<string> $item
 */
function jiraSummaryScenarioRowViolation(mixed $row, array $item): ?string
{
    $scenario = jiraSummaryScenarioRow($row);

    if ($scenario === null) {
        return 'accepted scenario report is malformed or still needs follow-up';
    }

    $expectedIcon = match ($scenario['verdict']) {
        'Passed' => '✅',
        'Failed', 'Partial' => '❌',
        default => '⚠️',
    };

    if (preg_match(JIRA_SUMMARY_SCENARIO_TITLE, $item[0], $title) !== 1
        || $title['icon'] !== $expectedIcon
        || $title['scenario'] !== $scenario['scenario']
    ) {
        return 'the outgoing JIRA Test scenarios title or verdict does not match the accepted report';
    }

    if (!array_key_exists(4, $item) || !str_contains($item[4], $scenario['observation'])) {
        return 'the outgoing JIRA Test result does not match the accepted observation';
    }

    return $scenario['verdict'] === 'Not verified'
        ? jiraSummaryScenarioExceptionViolation($scenario['exception'], $item)
        : null;
}

/**
 * @return array{scenario: string, verdict: string, observation: string, exception: mixed}|null
 */
function jiraSummaryScenarioRow(mixed $row): ?array
{
    if (!is_array($row)
        || count($row) !== 7
        || array_diff(array_keys($row), ['id', 'scenario', 'channel', 'input', 'verdict', 'observation', 'exception']) !== []
    ) {
        return null;
    }

    $scenario = $row['scenario'] ?? null;
    $verdict = $row['verdict'] ?? null;
    $observation = $row['observation'] ?? null;

    if (!is_string($scenario) || !in_array($verdict, ['Passed', 'Failed', 'Partial', 'Not verified'], true) || !is_string($observation)) {
        return null;
    }

    return [
        'exception' => $row['exception'] ?? null,
        'observation' => $observation,
        'scenario' => $scenario,
        'verdict' => $verdict,
    ];
}

/**
 * @param non-empty-list<string> $item
 */
function jiraSummaryScenarioExceptionViolation(mixed $exception, array $item): ?string
{
    $reason = is_array($exception) ? $exception['reason'] ?? null : null;
    $prerequisite = is_array($exception) ? $exception['unavailable_prerequisite'] ?? null : null;

    if (!is_string($reason)
        || !is_string($prerequisite)
        || !str_contains(implode("\n", $item), $reason)
        || !str_contains(implode("\n", $item), $prerequisite)
    ) {
        return 'the outgoing JIRA local limitation does not match the accepted report';
    }

    return null;
}

/**
 * @param array{title: string, group: int, body: list<string>}|null $block
 * @param list<string> $priorQuestions
 * @return list<string>
 */
function jiraSummaryCriteriaViolations(?array $block, string $criteria, array $priorQuestions): array
{
    $body = $block['body'] ?? [];
    $calls = array_filter(array_diff($body, $priorQuestions), static fn (string $line): bool => str_contains($line, JIRA_SUMMARY_MENTION));
    $numbered = array_filter($body, static fn (string $line): bool => preg_match('/^# /u', $line) === 1);
    $bullets = array_filter($body, static fn (string $line): bool => preg_match('/^\* \S/u', $line) === 1);
    $violations = array_map(static fn (string $line): string => 'criteria: the block calls on nobody: ' . $line, array_values($calls));

    if ($numbered !== []) {
        $violations[] = 'criteria: write prose and one bullet for each open criterion, never a numbered list of every criterion';
    }

    if ($body !== [] && preg_match('/^(?:\* |# )/u', $body[0]) === 1) {
        $violations[] = 'criteria: open with a paragraph about what the review checked and ran, and the overall verdict';
    }

    if ($criteria === 'none' && ($bullets !== [] || count($body) !== 1)) {
        $violations[] = 'criteria: when the assignment states no criteria, one sentence says so';
    }

    return $violations;
}

/**
 * @param array{blocks: list<array{title: string, group: int, body: list<string>}>, groups: int, stray: list<string>, violations: list<string>} $layout
 * @return list<array{title: string, group: int, body: list<string>}>
 */
function jiraSummaryFindingsBlocks(array $layout): array
{
    if ($layout['groups'] === 0) {
        return array_slice(jiraSummaryGroupBlocks($layout['blocks'], 0), 1, 1);
    }

    $findings = [];

    for ($group = 1; $group <= $layout['groups']; $group++) {
        $findings = [...$findings, ...array_slice(jiraSummaryGroupBlocks($layout['blocks'], $group), 0, 1)];
    }

    $shared = array_slice(jiraSummaryGroupBlocks($layout['blocks'], 0), 1);

    return [...$shared, ...$findings];
}

/**
 * The rank of a finding: its severity icon first, then the order of its change type. A question stands last.
 *
 * @param array<int|string, string> $match
 */
function jiraSummaryFindingRank(array $match): int
{
    $icon = ($match['question'] ?? '') !== '' ? 'ℹ️' : ($match['icon'] ?? '');
    $severity = (int) array_search($icon, JIRA_SUMMARY_SEVERITY_ORDER, strict: true);
    $type = (int) array_search($match['type'] ?? '', JIRA_SUMMARY_TYPE_ORDER, strict: true);

    return $severity * count(JIRA_SUMMARY_TYPE_ORDER) + $type;
}

/**
 * @return list<string>
 */
function jiraSummaryOrderViolations(?int $previous, int $rank, string $line): array
{
    if ($previous === null || $rank >= $previous) {
        return [];
    }

    return ['findings: order the findings by severity, highest first, then by type ' . implode(', ', JIRA_SUMMARY_TYPE_ORDER)
        . ', and put the questions last: ' . $line];
}

/**
 * The paragraphs of a list item: the indented lines that follow its list line.
 *
 * @param list<string> $body
 * @return list<string>
 */
function jiraSummaryItemParagraphs(array $body, int $index): array
{
    $paragraphs = [];

    while (str_starts_with($body[++$index] ?? '', '  ')) {
        $paragraphs[] = $body[$index];
    }

    return $paragraphs;
}

/**
 * @param array<int|string, string> $match
 * @param list<string> $paragraphs
 * @return list<string>
 */
function jiraSummaryFindingItemViolations(string $line, array $match, array $paragraphs, string $group): array
{
    $violations = [];
    $question = ($match['question'] ?? '') !== '';

    if (!$question && JIRA_SUMMARY_SEVERITY_COLOURS[$match['icon']] !== $match['colour']) {
        $violations[] = 'findings: the type of a finding has the colour of its icon, '
            . '🔴 #ae2e24, 🟡 #946f00, 🟢 #216e4e: ' . $line;
    }

    if ($group !== 'open') {
        return $paragraphs === [] ? $violations : [...$violations, 'findings: this item carries only its list line: ' . $line];
    }

    if (!$question && preg_match('/(?:^|\s)(?:Oprava|Fix):\s/u', $line) === 1) {
        $violations[] = 'findings: the fix stands in the paragraph "How to fix", never in the finding text: ' . $line;
    }

    $decision = $paragraphs[1] ?? '';
    // A defect that already exists on the default branch is only mentioned: its one paragraph proposes the follow-up task.
    $preExisting = count($paragraphs) === 1 && preg_match(JIRA_SUMMARY_FOLLOW_UP, $paragraphs[0]) === 1;
    $shaped = $question
        ? jiraSummaryQuestionParagraphsAreShaped($paragraphs)
        : $preExisting || count($paragraphs) === 2 && preg_match(JIRA_SUMMARY_HOW_TO_FIX, $paragraphs[0]) === 1
            && (preg_match(JIRA_SUMMARY_FIX_HERE, $decision) === 1 || preg_match(JIRA_SUMMARY_FOLLOW_UP, $decision) === 1);

    if (!$question && !$preExisting && preg_match(JIRA_SUMMARY_FOLLOW_UP, $decision) === 1
        && ($match['icon'] === '🔴' || $match['type'] === 'security')) {
        $violations[] = 'findings: a Critical or security finding is fixed in this ticket and never becomes a follow-up task: ' . $line;
    }

    return $shaped ? $violations : [
        ...$violations,
        'findings: a finding of the change has the paragraph "How to fix" and then "Fix in this ticket" or "Follow-up task", '
            . 'which ends with the sentence that the task is not created yet; a defect already on the default branch has only "Follow-up task"; '
            . 'an open question has no further paragraph or one approved documentation/resolver paragraph; '
            . 'an answered question has one attributed thread answer: ' . $line,
    ];
}

/**
 * @param list<string> $paragraphs
 */
function jiraSummaryQuestionParagraphsAreShaped(array $paragraphs): bool
{
    return $paragraphs === [] || (count($paragraphs) === 1
        && (preg_match(JIRA_SUMMARY_THREAD_ANSWER, $paragraphs[0]) === 1
            || preg_match(JIRA_SUMMARY_QUESTION_CONTEXT, $paragraphs[0]) === 1));
}

/**
 * @param list<string> $body
 * @return list<string>
 */
function jiraSummaryBlockTypeViolations(array $body): array
{
    $violations = [];
    $previous = null;
    $group = 'open';

    foreach ($body as $index => $line) {
        if (preg_match(JIRA_SUMMARY_KNOWN_HEADING, $line) === 1) {
            $violations[] = 'findings: a finding that an already created task covers is no finding; '
                . 'name it with its link in the opening paragraph only: ' . $line;
            $group = 'known';
            $previous = null;
        } elseif (preg_match(JIRA_SUMMARY_TRACKED_HEADING, $line) === 1) {
            $group = 'tracked';
            $previous = null;
        } elseif (str_starts_with($line, 'h3. ')) {
            $violations[] = 'findings: introduce the points of an earlier review with a sentence, never a heading: ' . $line;
        } elseif (str_starts_with($line, '  ') || $group === 'known' || jiraSummaryIsKnownFixRow($line)) {
            continue;
        } elseif (!str_starts_with($line, '* ')) {
            $previous = null;
        } else {
            if (preg_match(JIRA_SUMMARY_FINDING_TYPE, $line, $match) !== 1) {
                $violations[] = 'findings: a finding opens with its severity icon and its coloured type, for example 🔴 {color:#ae2e24}*(bug):*{color}, '
                    . 'and a question with ℹ️ *(question):*: ' . $line;

                continue;
            }

            $rank = jiraSummaryFindingRank($match);
            $violations = [
                ...$violations,
                ...jiraSummaryOrderViolations($previous, $rank, $line),
                ...jiraSummaryFindingItemViolations($line, $match, jiraSummaryItemParagraphs($body, $index), $group),
            ];
            $previous = $rank;
        }
    }

    $closing = $body[count($body) - 1] ?? '';
    $listed = preg_grep('/^\* /u', $body) !== [];

    // A stack names a part this run did not review after its shared findings (references/several-pull-requests.md).
    if ($listed && preg_match('/^(?:\* |  |h3\. |PR #[1-9])/u', $closing) !== 1) {
        $violations[] = 'findings: the block carries no closing summary, the opening paragraph holds it: ' . $closing;
    }

    return $violations;
}

/**
 * @param list<array{title: string, group: int, body: list<string>}> $blocks
 * @return list<string>
 */
function jiraSummaryFindingsViolations(array $blocks): array
{
    return array_merge([], ...array_map(static fn (array $block): array => jiraSummaryBlockTypeViolations($block['body']), $blocks));
}

/**
 * @param list<array{title: string, group: int, body: list<string>}> $blocks
 * @return list<array{title: string, group: int, body: list<string>}>
 */
function jiraSummaryGroupBlocks(array $blocks, int $group): array
{
    return array_values(array_filter($blocks, static fn (array $block): bool => $block['group'] === $group));
}

/**
 * @param list<array{title: string, group: int, body: list<string>}> $issueBlocks
 * @param list<string> $priorQuestions
 * @return list<string>
 */
function jiraSummarySingleShapeViolations(array $issueBlocks, string $criteria, array $priorQuestions): array
{
    $expected = JIRA_SUMMARY_SECTIONS_WITHOUT_CRITERIA + 1;
    $violations = [];

    if (count($issueBlocks) !== $expected) {
        $violations[] = sprintf('sections: %d collapsed blocks, expected %d with a criteria section', count($issueBlocks), $expected);
    }

    return [
        ...$violations,
        ...jiraSummaryCriteriaViolations($issueBlocks[0] ?? null, $criteria, $priorQuestions),
        ...jiraSummaryChangesViolations($issueBlocks),
    ];
}

/**
 * @param array{blocks: list<array{title: string, group: int, body: list<string>}>, groups: int, stray: list<string>, violations: list<string>} $layout
 * @param list<string> $priorQuestions
 * @return list<string>
 */
function jiraSummaryGroupedShapeViolations(array $layout, string $criteria, array $priorQuestions): array
{
    $issueBlocks = jiraSummaryGroupBlocks($layout['blocks'], 0);
    $criteriaBlocks = array_slice($issueBlocks, 0, 1);
    $violations = jiraSummaryCriteriaViolations($criteriaBlocks[0] ?? null, $criteria, $priorQuestions);

    if (count($criteriaBlocks) !== 1 || count($issueBlocks) - count($criteriaBlocks) > 1) {
        $violations[] = sprintf('sections: %d issue-level blocks, expected 1', count($issueBlocks));
    }

    for ($group = 1; $group <= $layout['groups']; $group++) {
        $groupBlocks = jiraSummaryGroupBlocks($layout['blocks'], $group);

        if (count($groupBlocks) !== JIRA_SUMMARY_SECTIONS_WITHOUT_CRITERIA) {
            $violations[] = sprintf(
                'sections: %d blocks in pull-request group %d, expected %d',
                count($groupBlocks),
                $group,
                JIRA_SUMMARY_SECTIONS_WITHOUT_CRITERIA,
            );
        }

        $violations = [...$violations, ...jiraSummaryChangesViolations($groupBlocks)];
    }

    return $violations;
}

/**
 * @param array{blocks: list<array{title: string, group: int, body: list<string>}>, groups: int, stray: list<string>, violations: list<string>} $layout
 * @param list<string> $priorQuestions
 * @return list<string>
 */
function jiraSummaryShapeViolations(array $layout, string $criteria, array $priorQuestions): array
{
    return [
        ...jiraSummaryLayoutViolations($layout),
        ...($layout['groups'] === 0
            ? jiraSummarySingleShapeViolations(jiraSummaryGroupBlocks($layout['blocks'], 0), $criteria, $priorQuestions)
            : jiraSummaryGroupedShapeViolations($layout, $criteria, $priorQuestions)),
    ];
}

/**
 * @param list<array{title: string, group: int, body: list<string>}> $blocks
 * @return list<string>
 */
function jiraSummaryAnswerViolations(array $blocks): array
{
    if ($blocks === []) {
        return [];
    }

    if (count($blocks) !== 1 || $blocks[0]['group'] !== 0 || $blocks[0]['body'] === []) {
        return ['answers: use one populated issue-level answers section'];
    }

    foreach (array_chunk($blocks[0]['body'], 2) as $answer) {
        if (count($answer) !== 2 || preg_match('/^\* \S/u', $answer[0]) !== 1
            || preg_match('/^  \*(?:No action|Bez akce|Fix in this ticket|Opravit v tomhle ticketu|Follow-up task|Navazující úkol):\* \S/u', $answer[1]) !== 1) {
            return ['answers: each answer needs one bullet and one action paragraph'];
        }
    }

    return [];
}

/**
 * @param list<string> $shared
 */
function jiraSummarySharedPartReason(string $line, array $shared, JiraSummaryTask $task): string
{
    $pattern = '/^PR #([1-9][0-9]*) — \{\{[^{}\p{C}]+\}\} (?<reason>[^{}]+)$/uD';

    if (in_array($line, $shared, true) && preg_match($pattern, $line, $part) === 1 && in_array($part[1], $task->pullRequests, true)) {
        return $part['reason'];
    }

    return $line;
}

/**
 * @param list<string> $lines
 * @return list<string>
 */
function jiraSummaryTextViolations(array $lines, JiraSummaryTask $task, bool $repeatReview, bool $mergeReadiness): array
{
    $violations = [];

    $layout = jiraSummaryLayout($lines);
    $shared = $layout['groups'] > 0 ? jiraSummaryGroupBlocks($layout['blocks'], 0)[1]['body'] ?? [] : [];

    foreach ($lines as $index => $line) {
        if ($line !== '----') {
            $violations = [...$violations, ...reportCheckMarkdownViolations($line, JIRA_SUMMARY_MARKDOWN)];
        }

        if (preg_match('/\{(?:agent-marker|screenshot:)|:actor=|<!--|=== END OF COMMENT BODY/u', $line) === 1) {
            $violations[] = 'content: technical template content in a visible section';
        }

        if (preg_match(JIRA_SUMMARY_JIRA_STATE, $line) === 1
            && !jiraSummaryAllowsOpeningState($index, $line, $repeatReview, $mergeReadiness)
        ) {
            $violations[] = 'content: the comment never states what the JIRA state already shows: ' . $line;
        }

        if (str_contains((string) preg_replace(JIRA_SUMMARY_COLOURED, '', $line), '{color')) {
            $violations[] = 'colour: only the type of a finding and the title of a scenario carry a colour: ' . $line;
        }

        if (str_contains($line, 'ℹ') && (mb_substr_count($line, 'ℹ') !== 1 || !str_starts_with($line, '* ℹ️ *(question):* '))) {
            $violations[] = 'content: ℹ️ opens a question and nothing else: ' . $line;
        }

        if (preg_match(JIRA_SUMMARY_GROUP_HEADING, $line) === 1) {
            $violations = [...$violations, ...reportCheckLengthViolations(substr($line, strlen('h3. ')), 255)];
        }

        $reason = jiraSummarySharedPartReason($line, $shared, $task);
        $violations = [...$violations, ...jiraSummaryTermViolations($reason, $mergeReadiness)];
    }

    return $violations;
}

function jiraSummaryAllowsOpeningState(int $index, string $line, bool $repeatReview, bool $mergeReadiness): bool
{
    return $index === 0 && ($mergeReadiness || ($repeatReview
        && preg_match('/ (?:Nic není sloučené ani nasazené|Nothing is merged or deployed)\.$/uD', $line) === 1));
}

/**
 * @return list<string>
 */
function jiraSummaryTermViolations(string $line, bool $mergeReadiness): array
{
    $withoutLinks = (string) preg_replace('/\[~accountid:[^\]]+\]|\[[^|\]]+\|[^\]]+\]/u', '', $line);
    $violations = reportCheckDeveloperTokenViolations($withoutLinks, JIRA_SUMMARY_DEVELOPER_TOKEN);

    if (!$mergeReadiness) {
        return $violations;
    }

    $technicalEvidence = '/\b(?:quality gate|brána kvality|diff fingerprint|otisk diffu|[0-9a-f]{40}|[0-9a-f]{64})\b/iu';

    return [
        ...$violations,
        ...(preg_match($technicalEvidence, $withoutLinks) === 1 ? ['content: the merge-readiness summary omits technical merge evidence'] : []),
        ...(preg_match('/\bTL\W?DR\b/iu', $withoutLinks) === 1 ? ['content: the merge-readiness summary carries no TL;DR label'] : []),
    ];
}

/**
 * @param list<string> $lines
 * @return list<string>
 */
function jiraSummaryVerdictViolations(array $lines, bool $mergeReadiness): array
{
    $opening = $lines[0] ?? '';
    $next = $lines[1] ?? '';
    $sectionFollows = preg_match(JIRA_SUMMARY_BLOCK_OPEN, $next) === 1 || preg_match(JIRA_SUMMARY_GROUP_HEADING, $next) === 1;
    $paragraph = $opening !== '' && preg_match('/^(?:\{|h[1-6]\.\s|[*#-]\s|----)/u', $opening) !== 1;

    if (str_starts_with($opening, JIRA_SUMMARY_RETIRED_BYLINE)) {
        return ['verdict: open with the deploy verdict alone, the byline is retired'];
    }

    if (!$paragraph || !$sectionFollows) {
        return ['verdict: the comment must open with one deploy-verdict paragraph above the first section'];
    }

    return $mergeReadiness && preg_match(JIRA_SUMMARY_JIRA_STATE, $opening) !== 1
        ? ['verdict: the merge-readiness opening states that nothing is merged or deployed']
        : [];
}

/**
 * @param list<string> $body
 * @return list<string>
 */
function jiraSummaryCriteriaQuestions(array $body): array
{
    return array_values(array_filter($body, static fn (string $line): bool => str_starts_with($line, '* ') && str_contains($line, '?')));
}

/**
 * @param list<string> $lines
 * @param list<string> $pullRequests
 * @return list<string>
 */
function jiraSummaryGroupLinkViolations(array $lines, array $pullRequests): array
{
    $unrelated = array_filter(
        $lines,
        static fn (string $line): bool => preg_match(JIRA_SUMMARY_GROUP_HEADING, $line, $match) === 1
            && !in_array($match['number'], $pullRequests, true),
    );

    return array_values(array_map(static fn (string $line): string => 'groups: a heading names an unrelated pull request: ' . $line, $unrelated));
}

/**
 * @param list<array{title: string, group: int, body: list<string>}> $blocks
 * @return array{list<array{title: string, group: int, body: list<string>}>, list<array{title: string, group: int, body: list<string>}>}
 */
function jiraSummarySplitAnswers(array $blocks, bool $mergeReadiness): array
{
    if ($mergeReadiness) {
        return [$blocks, []];
    }

    $isAnswers = static fn (array $block): bool => in_array($block['title'], JIRA_SUMMARY_ANSWERS, true);

    return [
        array_values(array_filter($blocks, static fn (array $block): bool => !$isAnswers($block))),
        array_values(array_filter($blocks, $isAnswers)),
    ];
}

/**
 * @return list<string>
 */
function jiraSummaryViolations(string $source, JiraSummaryTask $task, string $criteria, bool $repeatReview, bool $mergeReadiness, string $scenarioReport = '', string $scenarioPullRequest = ''): array
{
    $sourceLines = reportCheckLines($source);
    $marker = jiraSummaryMarkerSplit($sourceLines, $mergeReadiness);
    $lines = $marker['visible'];
    $visible = implode("\n", $lines) . "\n";
    $layout = jiraSummaryLayout($lines);
    [$layout['blocks'], $answers] = jiraSummarySplitAnswers($layout['blocks'], $mergeReadiness);
    $sections = $mergeReadiness ? jiraMergeReadinessSections($layout, $criteria, $task->knownFixes) : null;
    $findings = $sections['findings'] ?? jiraSummaryFindingsBlocks($layout);
    $criteriaBlock = $sections === null ? jiraSummaryGroupBlocks($layout['blocks'], 0)[0] ?? null : $sections['criteria'];
    $criteriaQuestions = $repeatReview ? jiraSummaryCriteriaQuestions($criteriaBlock['body'] ?? []) : [];
    // The operator-edit API compares these historical lines against the stored report before it writes.
    $priorQuestions = $repeatReview ? [...$criteriaQuestions, ...jiraSummaryQuestionLines(jiraSummaryBodyLines($findings))] : [];
    $codeLinkBlocks = $criteriaBlock === null ? [...$findings, ...$answers]
        : [...$findings, ...$answers, [...$criteriaBlock, 'body' => $criteriaQuestions]];

    return [
        ...$marker['violations'],
        ...jiraSummaryIconViolations($source),
        ...jiraSummaryPublishedViolations($visible, $task, array_merge([], ...array_map(jiraSummaryMentionedIds(...), $priorQuestions))),
        ...jiraSummaryVerdictViolations($mergeReadiness ? $sourceLines : $lines, $mergeReadiness),
        ...($mergeReadiness ? [] : jiraSummaryTitleViolations($layout, $lines)),
        ...jiraSummaryGroupLinkViolations($lines, $task->pullRequests),

        ...($sections['violations'] ?? jiraSummaryShapeViolations($layout, $criteria, $priorQuestions)),
        ...jiraSummaryAnswerViolations($answers),
        ...jiraSummaryFindingsViolations($findings),
        ...jiraSummaryScenarioFindingViolations($layout['blocks'], $findings, $mergeReadiness),
        ...jiraSummaryExternalFixViolations($findings, $lines, $task->trackedFixes, $task->knownFixes, $task->jiraIssue),
        ...jiraSummaryFindingLinkViolations($findings, $lines, $task->documentationLinks),
        ...jiraSummaryStrayCodeLinkViolations($lines, $codeLinkBlocks, $task->documentationLinks),
        ...jiraSummaryMentionViolations(
            [...$findings, ...$answers],
            $lines,
            $task->author,
            jiraSummaryConfirmedMentionRecipients($task),
            $priorQuestions,
            $repeatReview,
        ),
        ...jiraSummaryTextViolations($lines, $task, $repeatReview, $mergeReadiness),
        ...($scenarioReport === '' ? [] : jiraSummaryScenarioReportViolations(
            $layout['blocks'],
            $lines,
            $scenarioReport,
            $task->revision,
            $scenarioPullRequest,
        )),
    ];
}

/**
 * @param list<string> $recipients
 * @return list<string>
 */
function jiraQuestionsOnlyViolations(string $source, array $recipients): array
{
    $source = str_replace("\r\n", "\n", trim($source));
    $paragraphs = explode("\n\n", $source);
    $text = [];
    $shape = '/^\[~accountid:([A-Za-z0-9:_-]+)\] (?![-+] |h[1-6]\. |(?:Ahoj|Hello|Hi)[!, .])([^\n\[\]{}<>*#_!?]+\?)$/uD';

    foreach ($paragraphs as $paragraph) {
        if (preg_match($shape, $paragraph, $match) !== 1 || !in_array($match[1], $recipients, true)
            || preg_match('/(?:https?:\/\/|www\.|TL;DR)/iu', $paragraph) === 1) {
            return ['questions: each paragraph must start with a confirmed addressee and contain only its question'];
        }
        $text[] = $match[2];
    }

    return reportCheckLengthViolations(implode("\n\n", $text), 3000);
}

$arguments = array_slice($argv ?? [], 1);
if (($arguments[0] ?? '') === '--questions-only') {
    $recipients = match (true) {
        count($arguments) === 6 && $arguments[1] === '--product-owner' && $arguments[3] === '--author' => [$arguments[2], $arguments[4]],
        count($arguments) === 4 && $arguments[1] === '--product-owner' => [$arguments[2]],
        default => [],
    };
    $recipients = array_values(array_filter($recipients, static fn (string $id): bool => $id !== 'none'
        && preg_match('/^[A-Za-z0-9:_-]+$/D', $id) === 1));

    if ($recipients === []) {
        fwrite(STDERR, "Usage: check-jira-comment.php --questions-only --product-owner <id|none> [--author <id|none>] <source-file>\n");
        exit(1);
    }
    $source = reportCheckReadSource('check-jira-comment.php', $arguments[count($arguments) - 1]);
    reportCheckFinish(jiraQuestionsOnlyViolations($source, $recipients));
}

$repeatReview = ($arguments[0] ?? '') === '--repeat-review';
$mergeReadiness = array_slice($arguments, 0, 2) === ['--shape', 'merge-readiness'];
$call = jiraSummaryCall(array_slice($arguments, $mergeReadiness ? 2 : (int) $repeatReview));

if ($call === null) {
    fwrite(STDERR, JIRA_SUMMARY_USAGE);
    exit(1);
}

reportCheckFinish(jiraSummaryViolations(
    reportCheckReadSource('check-jira-comment.php', $call['source']),
    $call['task'],
    $call['criteria'],
    $repeatReview,
    $mergeReadiness,
    $call['scenarioReport'],
    $call['scenarioPullRequest'],
));
