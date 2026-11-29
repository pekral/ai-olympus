<?php

declare(strict_types = 1);

const JIRA_SUMMARY_MARKER_OPEN = '/^\{expand:(?:Technical marker for AI agents|Technická značka pro AI agenty)\}$/u';

const JIRA_SUMMARY_MARKER_SLOT = '{agent-marker}';

const JIRA_SUMMARY_LINK = '/\[(?<label>[^|\]]+)\|(?<url>[^\]]+)\]/u';

const JIRA_SUMMARY_PULL_REQUEST_LINK = '#^https://github\.com/(?<repository>[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+)/pull/(?<number>[1-9][0-9]*)'
    . '/files(?:\#diff-[0-9a-f]{64}R[1-9][0-9]*)?$#D';

const JIRA_SUMMARY_FILE_LINK = '#^https://github\.com/(?<repository>[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+)/blob/(?<commit>[0-9a-f]{40}|[0-9a-f]{64})/'
    . '(?<path>[A-Za-z0-9._~%-]+(?:/[A-Za-z0-9._~%-]+)*)\#L[1-9][0-9]*$#D';

const JIRA_SUMMARY_ISSUE_LINK = '#^https://(?<host>[a-z0-9]+(?:[.-][a-z0-9]+)*)/browse/[A-Z][A-Z0-9_]+-[1-9][0-9]*$#D';

const JIRA_SUMMARY_WHOLE_CHANGE_LINK = '#\|https://github\.com/[^\]]+/pull/[1-9][0-9]*/files\]#u';

const JIRA_SUMMARY_WHOLE_CHANGE_LINE = '#^(?:You can go through the whole change here|Celou změnu si můžeš projít tady): '
    . '\[(?:code in the pull request|kód v pull requestu)\|https://github\.com/[^\]|]+/pull/(?<number>[1-9][0-9]*)/files\]$#Du';

const JIRA_SUMMARY_CODE_LINK = '~/blob/|\#diff-~';

/**
 * Splits the final technical marker block off the source. Its slot is the one place `{agent-marker}` may stand.
 *
 * @param list<string> $lines
 * @return array{visible: list<string>, violations: list<string>}
 */
function jiraSummaryMarkerSplit(array $lines): array
{
    $opens = array_keys(array_filter($lines, static fn (string $line): bool => preg_match(JIRA_SUMMARY_MARKER_OPEN, $line) === 1));
    $start = $opens === [] ? null : $opens[count($opens) - 1];

    if ($start === null) {
        return ['violations' => ['marker: end the comment with the technical marker block'], 'visible' => $lines];
    }

    $violations = [];

    if (count($opens) > 1) {
        $violations[] = 'marker: the comment carries one technical marker block';
    }

    if (array_slice($lines, $start) !== [$lines[$start], JIRA_SUMMARY_MARKER_SLOT, JIRA_SUMMARY_BLOCK_CLOSE]) {
        $violations[] = 'marker: the last block holds only the slot ' . JIRA_SUMMARY_MARKER_SLOT . ' and ends the comment';
    }

    return ['violations' => $violations, 'visible' => array_slice($lines, 0, $start)];
}

function jiraSummaryMisplacesCodeLink(string $line): bool
{
    preg_match_all(JIRA_SUMMARY_LINK, $line, $links, PREG_SET_ORDER);

    foreach ($links as $index => $link) {
        $last = $index === count($links) - 1 && str_ends_with($line, $link[0]);

        if (preg_match(JIRA_SUMMARY_CODE_LINK, $link['url']) === 1 && (!str_starts_with($line, '* ') || !$last)) {
            return true;
        }
    }

    return false;
}

/**
 * @param list<string> $lines
 * @param list<array{title: string, group: int, body: list<string>}> $findings
 * @return list<string>
 */
function jiraSummaryStrayCodeLinkViolations(array $lines, array $findings): array
{
    $remaining = jiraSummaryBodyLines($findings);
    $violations = [];

    foreach ($lines as $line) {
        $finding = array_search($line, $remaining, strict: true);

        if ($finding !== false) {
            unset($remaining[$finding]);
        } elseif (preg_match(JIRA_SUMMARY_CODE_LINK, $line) === 1) {
            $violations[] = 'links: a code link stands only at the end of a finding: ' . $line;
        }
    }

    return $violations;
}

/**
 * @param array{title: string, group: int, body: list<string>} $block
 * @param list<string> $numbers the pull-request number of each group, in order
 * @return list<string>
 */
function jiraSummaryWholeChangeViolations(array $block, bool $grouped, array $numbers): array
{
    $opening = $block['body'][0] ?? '';

    if (preg_match(JIRA_SUMMARY_WHOLE_CHANGE_LINE, $opening, $match) !== 1) {
        return ['links: the findings block opens with one line that links the whole change of the pull request'];
    }

    return $grouped && $match['number'] !== ($numbers[$block['group'] - 1] ?? '')
        ? ['links: the whole-change link of a group points to the pull request of that group: ' . $opening]
        : [];
}

/**
 * @param list<array{title: string, group: int, body: list<string>}> $blocks
 * @param list<string> $lines
 * @param list<string> $numbers
 * @return list<string>
 */
function jiraSummaryFindingLinkViolations(array $blocks, array $lines, bool $grouped, array $numbers): array
{
    $opened = array_values(array_filter($blocks, static fn (array $block): bool => !($grouped && $block['group'] === 0)));
    $openers = array_map(static fn (array $block): string => $block['body'][0] ?? '', $opened);
    $violations = array_merge([], ...array_map(
        static fn (array $block): array => jiraSummaryWholeChangeViolations($block, $grouped, $numbers),
        $opened,
    ));

    foreach ($lines as $line) {
        $opener = array_search($line, $openers, strict: true);

        if ($opener !== false) {
            unset($openers[$opener]);
        } elseif (preg_match(JIRA_SUMMARY_WHOLE_CHANGE_LINK, $line) === 1) {
            $violations[] = 'links: the whole-change link only opens a findings block: ' . $line;
        }
    }

    foreach (jiraSummaryBodyLines($blocks) as $line) {
        if (jiraSummaryMisplacesCodeLink($line)) {
            $violations[] = 'links: a code link ends a finding: ' . $line;
        }
    }

    return $violations;
}

final readonly class JiraSummaryTask
{

    /**
     * @param list<string> $pullRequests
     * @param list<string> $trackedFixes
     */
    public function __construct(
        public string $author,
        public string $repository,
        public array $pullRequests,
        public string $jiraIssue,
        public string $revision,
        public array $trackedFixes,
    ) {
    }

    public function allowsLink(string $href): bool
    {
        if ($href === $this->jiraIssue) {
            return false;
        }

        if (jiraSummaryAllowsTrackedFix($href, $this->repository, $this->trackedFixes)) {
            return true;
        }

        if (preg_match(JIRA_SUMMARY_PULL_REQUEST_LINK, $href, $pullRequest) === 1) {
            return strcasecmp($pullRequest['repository'], $this->repository) === 0
                && in_array($pullRequest['number'], $this->pullRequests, strict: true);
        }

        if (preg_match(JIRA_SUMMARY_FILE_LINK, $href, $file) === 1) {
            return strcasecmp($file['repository'], $this->repository) === 0
                && $this->revision !== ''
                && $file['commit'] === $this->revision
                && $this->isCanonicalPath($file['path']);
        }

        return preg_match(JIRA_SUMMARY_ISSUE_LINK, $href, $issue) === 1 && $issue['host'] === parse_url($this->jiraIssue, PHP_URL_HOST);
    }

    private function isCanonicalPath(string $path): bool
    {
        foreach (explode('/', $path) as $segment) {
            $decoded = rawurldecode($segment);

            if (in_array($decoded, ['.', '..'], strict: true) || str_contains($decoded, '/') || rawurlencode($decoded) !== $segment) {
                return false;
            }
        }

        return true;
    }

}
