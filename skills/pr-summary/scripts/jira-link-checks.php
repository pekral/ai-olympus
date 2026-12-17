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
    . '\[(?:code of the change on GitHub|kód změny na GitHubu)\|https://github\.com/[^\]|]+/pull/(?<number>[1-9][0-9]*)/files\]$#Du';

const JIRA_SUMMARY_CODE_LINK = '~/blob/|\#diff-~';

const JIRA_SUMMARY_DOCUMENTATION_LINK = '~\Ahttps://[a-z0-9]+(?:[.-][a-z0-9]+)+(?:[/?#][^\x00-\x20\x7f<>|\[\]\\\\]*)?\z~i';

/**
 * @param array<mixed> $node
 * @return list<mixed>
 */
function jiraSummaryDocumentationTargets(array $node): array
{
    $children = array_map(jiraSummaryDocumentationTargets(...), jiraSummaryAdfChildren($node));

    return [...jiraSummaryAdfHrefs($node), ...array_merge([], ...$children)];
}

/**
 * @param array<mixed> $adf
 * @param list<string> $links
 * @return list<string>
 */
function jiraSummaryDocumentationLinkViolations(array $adf, array $links): array
{
    if ($links === []) {
        return [];
    }

    $targets = jiraSummaryDocumentationTargets($adf);

    return array_values(array_map(
        static fn (string $url): string => 'links: missing documentation link ' . jiraSummaryJson($url),
        array_filter($links, static fn (string $url): bool => !in_array($url, $targets, strict: true)),
    ));
}

/**
 * Splits the final technical marker block off the source. Its slot is the one place `{agent-marker}` may stand.
 *
 * @param list<string> $lines
 * @return array{visible: list<string>, violations: list<string>}
 */
function jiraSummaryMarkerSplit(array $lines, bool $mergeReadiness): array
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

    if ($mergeReadiness) {
        $tail = array_slice($lines, $start);

        if (count($tail) !== 3 || $tail[2] !== JIRA_SUMMARY_BLOCK_CLOSE
            || preg_match('/^_merge-readiness:actor=[0-9a-f]{16}(?: lines=[0-9a-f]{8}(?:,[0-9a-f]{8})*)?_$/D', $tail[1]) !== 1
        ) {
            $violations[] = 'marker: end the comment with a technical block containing only the merge-readiness actor marker';
        }
    } elseif (array_slice($lines, $start) !== [$lines[$start], JIRA_SUMMARY_MARKER_SLOT, JIRA_SUMMARY_BLOCK_CLOSE]) {
        $violations[] = 'marker: the last block holds only the slot ' . JIRA_SUMMARY_MARKER_SLOT . ' and ends the comment';
    }

    return ['violations' => $violations, 'visible' => array_slice($lines, 0, $start)];
}

/**
 * A paragraph that lists a point discussed after the previous review. It ends with the code link of its evidence
 * (rules/code-review/review-rounds.md *A finding discussed after the previous report is not reported again*).
 */
function jiraSummaryIsDiscussedEntry(string $line): bool
{
    return str_starts_with($line, 'Discussed after the previous review: ') || str_starts_with($line, 'Projednáno po minulém kole: ');
}

/**
 * @param list<string> $documentationLinks
 */
function jiraSummaryMisplacesCodeLink(string $line, array $documentationLinks): bool
{
    preg_match_all(JIRA_SUMMARY_LINK, $line, $links, PREG_SET_ORDER);

    foreach ($links as $index => $link) {
        $last = $index === count($links) - 1 && str_ends_with($line, $link[0]);

        if (preg_match(JIRA_SUMMARY_CODE_LINK, $link['url']) === 1
            && !in_array($link['url'], $documentationLinks, strict: true)
            && (!(str_starts_with($line, '* ') || jiraSummaryIsDiscussedEntry($line)) || !$last)
        ) {
            return true;
        }
    }

    return false;
}

/**
 * @param list<string> $lines
 * @param list<array{title: string, group: int, body: list<string>}> $findings
 * @param list<string> $documentationLinks
 * @return list<string>
 */
function jiraSummaryStrayCodeLinkViolations(array $lines, array $findings, array $documentationLinks): array
{
    $remaining = jiraSummaryBodyLines($findings);
    $violations = [];

    foreach ($lines as $line) {
        $finding = array_search($line, $remaining, strict: true);

        if ($finding !== false) {
            unset($remaining[$finding]);

            continue;
        }

        $withCodeLinks = preg_replace_callback(
            JIRA_SUMMARY_LINK,
            static fn (array $link): string => in_array($link['url'], $documentationLinks, strict: true) ? $link['label'] : $link[0],
            $line,
        ) ?? $line;

        if (preg_match(JIRA_SUMMARY_CODE_LINK, $withCodeLinks) === 1) {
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
 * @param list<string> $documentationLinks
 * @return list<string>
 */
function jiraSummaryFindingLinkViolations(array $blocks, array $lines, array $documentationLinks): array
{
    $numbers = array_values(array_map(
        static fn (string $heading): string => ltrim(explode(' ', $heading)[2], '#'),
        array_filter($lines, static fn (string $line): bool => preg_match(JIRA_SUMMARY_GROUP_HEADING, $line) === 1),
    ));
    $grouped = $numbers !== [];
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
        if (jiraSummaryMisplacesCodeLink($line, $documentationLinks)) {
            $violations[] = 'links: a code link ends a finding: ' . $line;
        }
    }

    return $violations;
}

final readonly class JiraSummaryTask
{

    /**
     * @param list<string> $knownFixes
     * @param list<string> $pullRequests
     * @param list<string> $trackedFixes
     * @param list<string> $documentationLinks
     */
    public function __construct(
        public string $author,
        public string $repository,
        public array $pullRequests,
        public string $jiraIssue,
        public string $revision,
        public array $trackedFixes,
        public array $documentationLinks,
        public string $productOwner = 'none',
        public string $tester = 'none',
        public array $knownFixes = [],
    ) {
    }

    public function allowsLink(string $href): bool
    {
        if ($href === $this->jiraIssue) {
            return false;
        }

        if (str_starts_with($href, $this->jiraIssue . '?focusedCommentId=')) {
            return preg_match('/^\?focusedCommentId=[1-9][0-9]*$/D', substr($href, strlen($this->jiraIssue))) === 1;
        }

        if (in_array($href, $this->documentationLinks, strict: true)) {
            return true;
        }

        if (jiraSummaryAllowsKnownOrTrackedFix($href, $this->repository, $this->knownFixes, $this->trackedFixes)) {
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

/**
 * @param list<string> $arguments
 * @return array{knownFixes: list<string>, options: array<string, string>, pullRequests: list<string>, trackedFixes: list<string>, documentationLinks: list<string>, rest: list<string>}
 */
function jiraSummaryOptions(array $arguments): array
{
    $options = jiraSummaryDefaultOptions();
    $repeatable = [
        '--documentation-link' => [],
        '--known-fix' => [],
        '--pull-request' => [],
        '--tracked-fix' => [],
    ];

    while (
        count($arguments) > 1
        && (array_key_exists($arguments[0], $options) || array_key_exists($arguments[0], $repeatable))
    ) {
        $name = (string) array_shift($arguments);
        $value = (string) array_shift($arguments);

        if (array_key_exists($name, $repeatable)) {
            $repeatable[$name][] = $value;
        } else {
            $options[$name] = $value;
        }
    }

    return [
        'documentationLinks' => $repeatable['--documentation-link'],
        'knownFixes' => $repeatable['--known-fix'],
        'options' => $options,
        'pullRequests' => $repeatable['--pull-request'],
        'rest' => $arguments,
        'trackedFixes' => $repeatable['--tracked-fix'],
    ];
}

/**
 * @return array<string, string>
 */
function jiraSummaryDefaultOptions(): array
{
    return [
        '--author' => 'none',
        '--criteria' => '',
        '--jira-issue' => '',
        '--product-owner' => 'none',
        '--repository' => '',
        '--revision' => '',
        '--scenario-pull-request' => '',
        '--scenario-report' => '',
        '--tester' => 'none',
    ];
}

/**
 * @param array<string, string> $options
 */
function jiraSummaryValidOptions(array $options): bool
{
    return in_array($options['--criteria'], ['present', 'none'], true)
        && preg_match('/^(?:none|[A-Za-z0-9:_-]+)$/D', $options['--author']) === 1
        && preg_match('/^(?:none|[A-Za-z0-9:_-]+)$/D', $options['--product-owner']) === 1
        && preg_match('/^(?:none|[A-Za-z0-9:_-]+)$/D', $options['--tester']) === 1
        && preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#D', $options['--repository']) === 1
        && preg_match(JIRA_SUMMARY_ISSUE_LINK, $options['--jira-issue']) === 1
        && preg_match('/^(?:|[1-9][0-9]*)$/D', $options['--scenario-pull-request']) === 1
        && preg_match('/^(?:|[0-9a-f]{40}|[0-9a-f]{64})$/D', $options['--revision']) === 1;
}

/**
 * @param list<string> $arguments
 * @return array{criteria: string, scenarioPullRequest: string, scenarioReport: string, source: string, task: \JiraSummaryTask}|null
 */
function jiraSummaryCall(array $arguments): ?array
{
    $parsed = jiraSummaryOptions($arguments);
    $options = $parsed['options'];
    $valid = count($parsed['rest']) === 1
        && jiraSummaryValidOptions($options)
        && $parsed['pullRequests'] !== []
        && preg_grep('/^[1-9][0-9]*$/D', $parsed['pullRequests'], PREG_GREP_INVERT) === []
        && jiraSummaryScenarioSelectionIsValid($options, $parsed['pullRequests'])
        && preg_grep(JIRA_SUMMARY_DOCUMENTATION_LINK, $parsed['documentationLinks'], PREG_GREP_INVERT) === []
        && preg_grep('#^(?:High|Moderate|Low)=https://[^\s<>|\]]+$#D', $parsed['trackedFixes'], PREG_GREP_INVERT) === [];

    if (!$valid || !jiraSummaryKnownFixesAreValid($parsed['knownFixes'], $options, $parsed['pullRequests'])) {
        return null;
    }

    return [
        'criteria' => $options['--criteria'],
        'scenarioPullRequest' => $options['--scenario-pull-request'],
        'scenarioReport' => $options['--scenario-report'],
        'source' => $parsed['rest'][0],
        'task' => new JiraSummaryTask(
            $options['--author'],
            $options['--repository'],
            $parsed['pullRequests'],
            $options['--jira-issue'],
            $options['--revision'],
            $parsed['trackedFixes'],
            $parsed['documentationLinks'],
            $options['--product-owner'],
            $options['--tester'],
            $parsed['knownFixes'],
        ),
    ];
}

/**
 * @param array<string, string> $options
 * @param list<string> $pullRequests
 */
function jiraSummaryScenarioSelectionIsValid(array $options, array $pullRequests): bool
{
    $pullRequest = $options['--scenario-pull-request'];

    return $pullRequest === ''
        || $options['--scenario-report'] !== '' && in_array($pullRequest, $pullRequests, true);
}
