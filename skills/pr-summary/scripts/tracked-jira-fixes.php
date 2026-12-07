<?php

declare(strict_types = 1);

const JIRA_SUMMARY_TRACKED_FIX_LINK = '#^https://github\.com/(?<repository>[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+)/(?:issues|pull)/[1-9][0-9]*$#D';

const JIRA_SUMMARY_KNOWN_HEADING = '/^h3\. (?:Already reported in a linked issue|Už nahlášené v propojeném issue)$/uD';

const JIRA_SUMMARY_TRACKED_HEADING = '/^h3\. (?:Tracked security gaps|Sledované bezpečnostní mezery)$/uD';

const JIRA_SUMMARY_TRACKED_ROW = '/^\* (?<icon>🔴|🟡|🟢) \{color:#[0-9a-f]{6}\}\*\(security\):\*\{color\} '
    . '(?:Already on the default branch\.|Už je na výchozí větvi\.) \[[^|\]]+\|(?<url>https:\/\/[^\s\]]+)\]$/uD';

const JIRA_SUMMARY_TRACKED_SEVERITY = ['🔴' => 'High', '🟡' => 'Moderate', '🟢' => 'Low'];

/**
 * @param list<string> $expected
 */
function jiraSummaryAllowsTrackedFix(string $href, string $repository, array $expected): bool
{
    return preg_match(JIRA_SUMMARY_TRACKED_FIX_LINK, $href, $match) === 1
        && strcasecmp($match['repository'], $repository) === 0
        && in_array($href, jiraSummaryTrackedFixUrls($expected), true);
}

/**
 * @param list<string> $knownFixes
 * @param list<string> $trackedFixes
 */
function jiraSummaryAllowsKnownOrTrackedFix(string $href, string $repository, array $knownFixes, array $trackedFixes): bool
{
    return in_array($href, array_map(jiraSummaryKnownFixUrl(...), $knownFixes), true)
        || jiraSummaryAllowsTrackedFix($href, $repository, $trackedFixes);
}

/**
 * @param list<string> $expected
 * @return list<string>
 */
function jiraSummaryTrackedFixUrls(array $expected): array
{
    return array_map(static fn (string $fix): string => explode('=', $fix, 2)[1], $expected);
}

/**
 * @param list<string> $body
 * @return list<string>|null
 */
function jiraSummaryTrackedRows(array $body): ?array
{
    $rows = [];
    $tracked = false;

    foreach ($body as $line) {
        if (str_starts_with($line, 'h3. ')) {
            $tracked = preg_match(JIRA_SUMMARY_TRACKED_HEADING, $line) === 1;
        } elseif ($tracked) {
            if (preg_match(JIRA_SUMMARY_TRACKED_ROW, $line, $match) !== 1) {
                return null;
            }

            $rows[] = JIRA_SUMMARY_TRACKED_SEVERITY[$match['icon']] . '=' . $match['url'];
        }
    }

    return $rows;
}

/**
 * @param list<array{title: string, group: int, body: list<string>}> $findings
 * @param list<string> $lines
 * @param list<string> $expected
 * @return list<string>
 */
function jiraSummaryTrackedFixViolations(array $findings, array $lines, array $expected): array
{
    $groups = array_map(static fn (array $block): ?array => jiraSummaryTrackedRows($block['body']), $findings);

    if (in_array(null, $groups, true)) {
        return ['tracked security gaps: each row shows its original severity by its icon and colour, and one fix link'];
    }

    $observed = array_merge([], ...array_filter($groups, is_array(...)));
    sort($observed);
    sort($expected);

    if ($observed !== $expected) {
        return ['tracked security gaps: the rows differ from the verified review'];
    }

    foreach (array_count_values(jiraSummaryTrackedFixUrls($expected)) as $url => $expectedCount) {
        $observedCount = array_sum(array_map(static fn (string $line): int => substr_count($line, '|' . $url . ']'), $lines));

        if ($observedCount !== $expectedCount) {
            return ['tracked security gaps: a fix link belongs only in its verified rows'];
        }
    }

    return [];
}


const JIRA_SUMMARY_KNOWN_FIX_PREFIX = ['* Tracked in another task.', '* Řeší se v jiném úkolu.'];

function jiraSummaryIsKnownFixRow(string $line): bool
{
    return str_starts_with($line, JIRA_SUMMARY_KNOWN_FIX_PREFIX[0]) || str_starts_with($line, JIRA_SUMMARY_KNOWN_FIX_PREFIX[1]);
}

function jiraSummaryKnownFixUrl(string $fix): string
{
    return explode('|', $fix, 2)[1];
}

/**
 * @param list<string> $pullRequests
 */
function jiraSummaryValidKnownFix(string $spec, string $jiraIssue, string $repository, array $pullRequests): bool
{
    $matches = preg_match('#^(?:pending|merged):(?:linked|missing)=(?<issue>[^|]+)\|(?<pr>https://github\.com/'
        . '(?<repository>[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+)/pull/(?<number>[1-9][0-9]*))$#D', $spec, $match);

    if ($matches !== 1) {
        return false;
    }

    return preg_match(JIRA_SUMMARY_ISSUE_LINK, $match['issue'], $issue) === 1
        && $issue['host'] === parse_url($jiraIssue, PHP_URL_HOST)
        && $match['issue'] !== $jiraIssue
        && strcasecmp($match['repository'], $repository) === 0
        && !in_array($match['number'], $pullRequests, true);
}

/**
 * @param list<string> $knownFixes
 * @param array<string, string> $options
 * @param list<string> $pullRequests
 */
function jiraSummaryKnownFixesAreValid(array $knownFixes, array $options, array $pullRequests): bool
{
    return array_filter(
        $knownFixes,
        static fn (string $fix): bool => !jiraSummaryValidKnownFix($fix, $options['--jira-issue'], $options['--repository'], $pullRequests),
    ) === [];
}

function jiraSummaryKnownFixRow(string $spec, bool $czech): string
{
    [$status, $urls] = explode('=', $spec, 2);
    [$issue, $fix] = explode('|', $urls, 2);
    [$merge, $link] = explode(':', $status);
    $links = ' [' . basename($issue) . '|' . $issue . '] [PR #' . basename($fix) . '|' . $fix . ']';
    $pending = $czech ? ' Tento PR lze sloučit až po sloučení opravy.' : ' This PR can merge once the fix has merged.';
    $missing = $czech ? ' V JIRA chybí vazba. Správce úkolu ji doplní v části Propojené položky.'
        : ' The Jira issue link is missing. The task owner can add it under Linked work items.';

    return JIRA_SUMMARY_KNOWN_FIX_PREFIX[(int) $czech] . $links
        . ($merge === 'pending' ? $pending : '') . ($link === 'missing' ? $missing : '');
}

/**
 * @param list<array{title: string, group: int, body: list<string>}> $findings
 * @param list<string> $lines
 * @param list<string> $expected
 * @return list<string>
 */
function jiraSummaryKnownFixViolations(array $findings, array $lines, array $expected): array
{
    $body = jiraSummaryBodyLines($findings);
    $observed = array_filter($body, jiraSummaryIsKnownFixRow(...));

    $openingViolations = jiraSummaryKnownFixOpeningViolations($expected, $body, $lines);

    if ($openingViolations !== []) {
        return $openingViolations;
    }

    foreach ($expected as $fix) {
        $rows = [jiraSummaryKnownFixRow($fix, false), jiraSummaryKnownFixRow($fix, true)];
        $matches = array_intersect($observed, $rows);

        if (count($matches) !== 1) {
            return ['findings: each verified external fix has one neutral row with its task, pull request and merge order'];
        }

        $observed = array_diff_key($observed, $matches);
    }

    if ($observed !== []) {
        return ['findings: an external fix row must match the verified review'];
    }

    $report = implode("\n", $lines);

    foreach (array_count_values(array_map(jiraSummaryKnownFixUrl(...), $expected)) as $url => $count) {
        if (substr_count($report, '|' . $url . ']') !== $count) {
            return ['findings: an external fix pull request link belongs only in its verified row'];
        }
    }

    return [];
}

/**
 * @param list<string> $expected
 * @param list<string> $body
 * @param list<string> $lines
 * @return list<string>
 */
function jiraSummaryKnownFixOpeningViolations(array $expected, array $body, array $lines): array
{
    $opensWithFixes = preg_match('/^(?:Before the merge,? .*\b(?:points? to fix|must be fixed)\b|Před sloučením zbývá opravit)/iu', $lines[0] ?? '') === 1;

    return $expected !== [] && preg_grep(JIRA_SUMMARY_FIX_HERE, $body) === [] && $opensWithFixes
        ? ['findings: an external fix does not count as a fix in this ticket']
        : [];
}

/**
 * @param list<array{title: string, group: int, body: list<string>}> $findings
 * @return list<string>
 */
function jiraSummaryKnownFixShapeViolations(array $findings): array
{
    foreach ($findings as $finding) {
        $group = 'open';

        foreach ($finding['body'] as $index => $line) {
            $group = jiraSummaryKnownFixGroup($group, $line);

            if (jiraSummaryKnownFixRowIsMalformed($finding['body'], $index, $line, $group)) {
                return ['findings: an externally tracked point has one neutral line and no fix instructions'];
            }
        }
    }

    return [];
}

function jiraSummaryKnownFixGroup(string $group, string $line): string
{
    return match (true) {
        preg_match(JIRA_SUMMARY_KNOWN_HEADING, $line) === 1 => 'known',
        preg_match(JIRA_SUMMARY_TRACKED_HEADING, $line) === 1 => 'tracked',
        default => $group,
    };
}

/**
 * @param list<string> $body
 */
function jiraSummaryKnownFixRowIsMalformed(array $body, int $index, string $line, string $group): bool
{
    return jiraSummaryIsKnownFixRow($line)
        && ($group !== 'open' || str_starts_with($body[$index + 1] ?? '', '  '));
}

/**
 * @param list<array{title: string, group: int, body: list<string>}> $findings
 * @param list<string> $lines
 * @param list<string> $tracked
 * @param list<string> $expected
 * @return list<string>
 */
function jiraSummaryExternalFixViolations(array $findings, array $lines, array $tracked, array $expected, string $jiraIssue): array
{
    return [
        ...jiraSummaryTrackedFixViolations($findings, $lines, $tracked),
        ...jiraSummaryKnownFixShapeViolations($findings),
        ...jiraSummaryKnownFixViolations($findings, $lines, $expected),
        ...jiraSummaryCrossTaskFixViolations(jiraSummaryBodyLines($findings), $jiraIssue),
    ];
}

/**
 * @param list<string> $body
 * @return list<string>
 */
function jiraSummaryCrossTaskFixViolations(array $body, string $jiraIssue): array
{
    foreach ($body as $index => $line) {
        $isFixInThisTicket = preg_match(JIRA_SUMMARY_HOW_TO_FIX, $line) === 1
            && preg_match(JIRA_SUMMARY_FIX_HERE, $body[$index + 1] ?? '') === 1;

        if (!$isFixInThisTicket) {
            continue;
        }

        preg_match_all('~https://[a-z0-9.-]+/(?:browse/[A-Z][A-Z0-9_]+-[1-9][0-9]*|'
            . '[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+/issues/[1-9][0-9]*)(?![A-Za-z0-9_/-])~', $line, $links);

        if (array_diff($links[0], [$jiraIssue]) !== []) {
            return ['findings: a fix in this ticket cannot point to another task'];
        }
    }

    return [];
}
