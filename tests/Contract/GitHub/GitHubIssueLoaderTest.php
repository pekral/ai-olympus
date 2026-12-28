<?php

declare(strict_types = 1);

use Symfony\Component\Process\Process;

// `gh` stands in for the real CLI so the loader's contract is exercised without a network call.
// Every invocation is appended to `$FAKE_GH_CALLS`, so a test can assert which command the loader
// chose — `gh issue view` or `gh pr view` — and with which repository and number.
const GITHUB_LOADER_GH_SCRIPT = <<<'BASH'
#!/usr/bin/env bash
set -euo pipefail

printf '%q ' "$@" >> "$FAKE_GH_CALLS"
printf '\n' >> "$FAKE_GH_CALLS"

if [[ "$1" == "issue" && "$2" == "view" ]]; then
  if [[ "${FAKE_GH_ISSUE_OK:-1}" != "1" ]]; then
    echo 'gh: Could not resolve to an Issue (HTTP 404)' >&2
    exit 1
  fi

  printf '%s\n' "$FAKE_GH_ISSUE_JSON"
  exit 0
fi

if [[ "$1" == "pr" && "$2" == "view" ]]; then
  printf '%s\n' "$FAKE_GH_PR_JSON"
  exit 0
fi

if [[ "$1" == "api" && "$2" == "graphql" ]]; then
  if [[ "$*" == *'headRefOid commits{totalCount}'* ]]; then
    printf '%s\n' '{"data":{"repository":{"pullRequest":{"headRefOid":"d4e5f6","commits":{"totalCount":1}}}}}'
    exit 0
  fi
  if [[ "${FAKE_GH_SUBISSUES_OK:-1}" != "1" && "$*" == *"subIssues(first"* ]]; then
    echo 'gh: GraphQL error' >&2
    exit 1
  fi

  if [[ "${FAKE_GH_GRAPHQL_OK:-1}" != "1" ]]; then
    echo 'gh: GraphQL error' >&2
    exit 1
  fi

  printf '%s\n' "$FAKE_GH_GRAPHQL_JSON"
  exit 0
fi

if [[ "$1" == "repo" && "$2" == "view" ]]; then
  [[ "${FAKE_GH_REPO_OK:-1}" == "1" ]] || exit 1
  printf '%s\n' "${FAKE_GH_PRIVATE:-false}"
  exit 0
fi

if [[ "$1" == "api" && "$2" == "--method" && "$4" == "--paginate" ]]; then
  if [[ "$5" == */issues/*/comments ]]; then
    [[ "${FAKE_GH_REPORT_COMMENTS_OK:-1}" == 1 ]] || exit 1
    printf '%s\n' '[[{"id":17,"user":{"login":"maintainer","type":"User"},"author_association":"MEMBER","body":"Can you check this?"}]]'
    exit 0
  fi
  [[ "${FAKE_GH_REVIEW_COMMENTS_OK:-1}" == "1" ]] || exit 1
  printf '%s' '[[{"user":{"login":"maintainer"},"author_association":"MEMBER","body":"Rename it.","created_at":"2026-01-02T00:00:00Z",'
  printf '%s\n' '"html_url":"https://github.com/acme/widgets/pull/123#discussion_r1"}]]'
  exit 0
fi

exit 1
BASH;

function githubLoaderIssueJson(): string
{
    return (string) json_encode([
        'assignees' => [['login' => 'maintainer']],
        'author' => ['login' => 'reporter'],
        'body' => 'A 2 MB PDF is rejected as too large.',
        'closedAt' => null,
        'closedByPullRequestsReferences' => [],
        'comments' => [
            [
                'author' => ['login' => 'maintainer'],
                'authorAssociation' => 'MEMBER',
                'body' => 'Reproduced on staging.',
                'createdAt' => '2026-01-06T08:00:00Z',
                'updatedAt' => '2026-01-06T08:00:00Z',
                'url' => 'https://github.com/acme/widgets/issues/445#issuecomment-1',
            ],
        ],
        'createdAt' => '2026-01-05T09:00:00Z',
        'labels' => [['name' => 'bug']],
        'milestone' => null,
        'number' => 445,
        'reactionGroups' => [],
        'state' => 'OPEN',
        'stateReason' => null,
        'title' => 'Upload validation rejects valid PDFs',
        'updatedAt' => '2026-01-06T09:00:00Z',
        'url' => 'https://github.com/acme/widgets/issues/445',
    ]);
}

function githubLoaderPullRequestJson(): string
{
    // Only the fields the assertions read. Every other key the loader projects carries a `// null`
    // or `// []` fallback in its native mapper, so omitting them keeps this fixture at the length the
    // test actually needs.
    return (string) json_encode([
        'author' => ['login' => 'contributor'],
        'baseRefName' => 'master',
        'body' => 'Closes #445',
        'closingIssuesReferences' => [
            ['number' => 445, 'title' => 'Upload validation rejects valid PDFs', 'url' => 'https://github.com/acme/widgets/issues/445', 'state' => 'OPEN'],
        ],
        'commits' => [['oid' => 'd4e5f6', 'committedDate' => '2026-01-06T08:00:00Z']],
        'files' => [['path' => 'src/Upload.php', 'additions' => 10, 'deletions' => 2]],
        'headRefName' => 'fix/upload',
        'headRefOid' => 'd4e5f6',
        'reviews' => [['author' => ['login' => 'reviewer'], 'authorAssociation' => 'MEMBER', 'state' => 'APPROVED']],
        // The loader special-cases this field: `$p.isDraft // null` would collapse `false` to
        // `null`, which the merge gate reads as "draft state unknown".
        'isCrossRepository' => false,
        'isDraft' => false,
        'number' => 123,
        'state' => 'OPEN',
        'title' => 'Fix upload validation',
        'url' => 'https://github.com/acme/widgets/pull/123',
    ]);
}

function githubLoaderSubIssuesJson(): string
{
    return (string) json_encode([
        'data' => ['repository' => ['issue' => ['authorAssociation' => 'OWNER', 'issueType' => ['name' => 'Bug'], 'subIssues' => ['nodes' => [
            [
                'author' => ['login' => 'maintainer'],
                'body' => 'Cover the 2 MB boundary.',
                'closedAt' => null,
                'comments' => ['nodes' => []],
                'createdAt' => '2026-01-05T10:00:00Z',
                'labels' => ['nodes' => [['name' => 'test']]],
                'number' => 446,
                'state' => 'OPEN',
                'title' => 'Add the regression test',
                'updatedAt' => '2026-01-05T10:00:00Z',
                'url' => 'https://github.com/acme/widgets/issues/446',
            ],
        ],
        ],
        ],
        ],
        ],
    ]);
}

/**
 * The real binaries the loader needs on PATH, `gh` excluded — it is always the fake.
 *
 * @return list<string>
 */
function githubLoaderRequiredBinaries(): array
{
    return ['bash', 'jq', 'sed', 'awk', 'cat'];
}

/**
 * A bin directory holding the fake `gh` plus links to the real tools the loader shells out to, and
 * nothing else. `PATH` is replaced with this directory alone, so a test that omits the fake `gh`
 * reproduces a host where the tool is genuinely absent — rather than depending on where the host
 * happens to install the real one.
 *
 * @return array{bin: string, calls: string, directory: string}
 */
function createGitHubLoaderFixture(bool $withGh = true): array
{
    $directory = sys_get_temp_dir() . '/ai-olympus-github-loader-' . bin2hex(random_bytes(6));
    $bin = $directory . '/bin';
    $calls = $directory . '/calls';

    mkdir($bin, 0o700, recursive: true);
    file_put_contents($calls, '');

    // `bash` is resolved by the shebang's `env` through PATH, and the loader itself calls out to
    // `jq`, `sed`, `awk` and `cat`. Everything else it uses is a shell builtin.
    foreach (githubLoaderRequiredBinaries() as $binary) {
        $resolved = trim((string) shell_exec('command -v ' . $binary));

        if ($resolved !== '') {
            symlink($resolved, $bin . '/' . $binary);
        }
    }

    if ($withGh) {
        file_put_contents($bin . '/gh', GITHUB_LOADER_GH_SCRIPT);
        chmod($bin . '/gh', 0o700);
    }

    return ['bin' => $bin, 'calls' => $calls, 'directory' => $directory];
}

/**
 * @param array{bin: string, calls: string, directory: string} $fixture
 */
function removeGitHubLoaderFixture(array $fixture): void
{
    foreach (['gh', ...githubLoaderRequiredBinaries()] as $binary) {
        if (file_exists($fixture['bin'] . '/' . $binary) || is_link($fixture['bin'] . '/' . $binary)) {
            unlink($fixture['bin'] . '/' . $binary);
        }
    }

    unlink($fixture['calls']);
    rmdir($fixture['bin']);
    rmdir($fixture['directory']);
}

/**
 * @param array{bin: string, calls: string, directory: string} $fixture
 * @param array<string, string> $environment
 */
function runGitHubLoader(array $fixture, string $url, array $environment = [], bool $reportTimeline = false): Process
{
    $packageDir = dirname(__DIR__, 3);
    $process = new Process([
        $packageDir . '/skills/code-review-github/scripts/load-issue.sh',
        ...($reportTimeline ? ['--report-timeline'] : []),
        $url,
    ], $packageDir, array_merge([
        'FAKE_GH_GRAPHQL_JSON' => githubLoaderSubIssuesJson(),
        'FAKE_GH_ISSUE_JSON' => githubLoaderIssueJson(),
        'FAKE_GH_PR_JSON' => githubLoaderPullRequestJson(),
    ], $environment, [
        'FAKE_GH_CALLS' => $fixture['calls'],
        'PATH' => $fixture['bin'],
    ]));

    $process->run();

    return $process;
}

test('an issue URL is loaded through gh issue view and returned as a stable issue document', function (): void {
    $fixture = createGitHubLoaderFixture();

    $process = runGitHubLoader($fixture, 'https://github.com/acme/widgets/issues/445');

    $output = $process->getOutput();
    $calls = (string) file_get_contents($fixture['calls']);
    removeGitHubLoaderFixture($fixture);

    expect($process->getExitCode())->toBe(0);
    expect($calls)->toContain('issue view 445');
    expect($calls)->toContain('acme/widgets');
    expect(decodedJsonField($output, 'kind'))->toBe('issue');
    expect(decodedJsonField($output, 'number'))->toBe(445);
    expect(decodedJsonField($output, 'repo.nameWithOwner'))->toBe('acme/widgets');
    expect(decodedJsonField($output, 'author'))->toBe('reporter');
    expect(decodedJsonField($output, 'comments.0.authorAssociation'))->toBe('MEMBER');
});

/**
 * A task text that names issues in its body and in three comments of different authors: a trusted one, one
 * with no write access, and one that carries an agent marker.
 */
function githubLoaderNamingIssueJson(): string
{
    $comment = static fn (string $login, string $association, string $body, int $id): array => [
        'author' => ['login' => $login],
        'authorAssociation' => $association,
        'body' => $body,
        'createdAt' => '2026-01-06T08:00:00Z',
        'updatedAt' => '2026-01-06T08:00:00Z',
        'url' => 'https://github.com/acme/widgets/issues/445#issuecomment-' . $id,
    ];

    $base = json_decode(githubLoaderIssueJson(), associative: true, flags: JSON_THROW_ON_ERROR);
    assert(is_array($base));

    return (string) json_encode([
        ...$base,
        'body' => 'Follows #450. See https://github.com/acme/widgets/issues/451 and https://github.com/other/repo/issues/9. '
            . 'Fixes the list of #445.',
        'comments' => [
            $comment('maintainer', 'MEMBER', 'Also #452.', 1),
            $comment('stranger', 'NONE', 'Look at #453.', 2),
            $comment('maintainer', 'OWNER', "Review of #454.\n<!-- cr-comment:actor=maintainer -->", 3),
        ],
    ]);
}

function githubLoaderRelationsJson(string $association = 'OWNER'): string
{
    $issue = static fn (int $number, string $title, string $state): array => [
        'number' => $number,
        'state' => $state,
        'title' => $title,
        'url' => 'https://github.com/acme/widgets/issues/' . $number,
    ];

    return (string) json_encode(['data' => ['repository' => ['issue' => [
        'authorAssociation' => $association,
        'blockedBy' => ['nodes' => [$issue(410, 'Blocker', 'CLOSED')]],
        'blocking' => ['nodes' => [$issue(420, 'Waits', 'OPEN')]],
        'parent' => $issue(400, 'The epic', 'OPEN'),
        'subIssues' => ['nodes' => [
            $issue(446, 'Add the regression test', 'OPEN') + ['comments' => ['nodes' => []], 'labels' => ['nodes' => []]],
        ],
        ],
    ],
    ],
    ],
    ]);
}

test('an issue lists every linked issue once: its native relations first, then the issues its trusted task text names', function (): void {
    $fixture = createGitHubLoaderFixture();

    $output = runGitHubLoader($fixture, 'https://github.com/acme/widgets/issues/445', [
        'FAKE_GH_GRAPHQL_JSON' => githubLoaderRelationsJson(),
        'FAKE_GH_ISSUE_JSON' => githubLoaderNamingIssueJson(),
    ])->getOutput();
    removeGitHubLoaderFixture($fixture);

    $expected = [
        ['parent', 400],
        ['sub-issue', 446],
        ['blocked-by', 410],
        ['blocks', 420],
        ['mentioned', 450],
        ['mentioned', 451],
        ['mentioned', 452],
    ];

    foreach ($expected as $index => [$relation, $number]) {
        expect(decodedJsonField($output, 'linkedIssues.' . $index . '.relation'))->toBe($relation)
            ->and(decodedJsonField($output, 'linkedIssues.' . $index . '.number'))->toBe($number);
    }

    // The issue itself, another repository, a stranger, and an agent comment add no entry.
    expect(decodedJsonField($output, 'linkedIssues'))->toHaveCount(7)
        ->and(decodedJsonField($output, 'linkedIssues.0.title'))->toBe('The epic')
        ->and(decodedJsonField($output, 'linkedIssues.0.url'))->toBe('https://github.com/acme/widgets/issues/400')
        ->and(decodedJsonField($output, 'linkedIssues.0.state'))->toBe('OPEN')
        ->and(decodedJsonField($output, 'linkedIssues.4.title'))->toBeNull()
        ->and(decodedJsonField($output, 'linkedIssues.4.url'))->toBe('https://github.com/acme/widgets/issues/450')
        ->and(decodedJsonField($output, 'linkedIssuesComplete'))->toBeTrue();
});

/**
 * The native relations of a task with issues of other repositories: one with the number of an issue the task text
 * names, one whose repository name starts with the task's, and one of the task repository in another letter case.
 */
function githubLoaderCrossRepositoryRelationsJson(): string
{
    $issue = static fn (string $repository, int $number): array => [
        'number' => $number,
        'state' => 'OPEN',
        'title' => 'Issue ' . $number,
        'url' => 'https://github.com/' . $repository . '/issues/' . $number,
    ];

    return (string) json_encode(['data' => ['repository' => ['issue' => [
        'authorAssociation' => 'OWNER',
        'blockedBy' => ['nodes' => [$issue('other/lib', 450), $issue('acme/widgets', 410)]],
        'blocking' => ['nodes' => [$issue('acme/widgetsx', 420), $issue('ACME/Widgets', 421)]],
        'parent' => $issue('other/lib', 400),
        'subIssues' => ['nodes' => [$issue('other/lib', 446) + ['comments' => ['nodes' => []], 'labels' => ['nodes' => []]]]],
    ],
    ],
    ],
    ]);
}

test('the linked issue list holds only issues of the task repository, each once by its URL', function (): void {
    $fixture = createGitHubLoaderFixture();

    $output = runGitHubLoader($fixture, 'https://github.com/acme/widgets/issues/445', [
        'FAKE_GH_GRAPHQL_JSON' => githubLoaderCrossRepositoryRelationsJson(),
        'FAKE_GH_ISSUE_JSON' => githubLoaderNamingIssueJson(),
    ])->getOutput();
    removeGitHubLoaderFixture($fixture);

    $linked = (array) decodedJsonField($output, 'linkedIssues');
    $pairs = array_map(
        static fn (mixed $entry): string => is_array($entry) && is_string($entry['relation'] ?? null) && is_string($entry['url'] ?? null)
            ? $entry['relation'] . ' ' . $entry['url']
            : '',
        $linked,
    );

    // other/lib#450 never replaces the #450 the task names, and no issue of another repository is listed.
    expect($pairs)->toBe([
        'blocked-by https://github.com/acme/widgets/issues/410',
        'blocks https://github.com/ACME/Widgets/issues/421',
        'mentioned https://github.com/acme/widgets/issues/450',
        'mentioned https://github.com/acme/widgets/issues/451',
        'mentioned https://github.com/acme/widgets/issues/452',
    ]);
});

test('a failed relation read leaves the list short and says it is not complete', function (): void {
    $fixture = createGitHubLoaderFixture();

    $output = runGitHubLoader($fixture, 'https://github.com/acme/widgets/issues/445', [
        'FAKE_GH_GRAPHQL_OK' => '0',
        'FAKE_GH_ISSUE_JSON' => githubLoaderNamingIssueJson(),
    ])->getOutput();
    removeGitHubLoaderFixture($fixture);

    // The author association comes from the failed read too, so the body names nothing; the trusted comment still does.
    expect(decodedJsonField($output, 'linkedIssuesComplete'))->toBeFalse()
        ->and(decodedJsonField($output, 'linkedIssues'))->toHaveCount(1)
        ->and(decodedJsonField($output, 'linkedIssues.0.relation'))->toBe('mentioned')
        ->and(decodedJsonField($output, 'linkedIssues.0.number'))->toBe(452);
});

test('the list is not complete when only the sub-issue read fails', function (): void {
    $fixture = createGitHubLoaderFixture();

    $output = runGitHubLoader($fixture, 'https://github.com/acme/widgets/issues/445', [
        'FAKE_GH_GRAPHQL_JSON' => githubLoaderRelationsJson(),
        'FAKE_GH_ISSUE_JSON' => githubLoaderNamingIssueJson(),
        'FAKE_GH_SUBISSUES_OK' => '0',
    ])->getOutput();
    removeGitHubLoaderFixture($fixture);

    expect(decodedJsonField($output, 'subIssuesComplete'))->toBeFalse()
        ->and(decodedJsonField($output, 'linkedIssuesComplete'))->toBeFalse()
        ->and(decodedJsonField($output, 'linkedIssues.0.relation'))->toBe('parent');
});

test('the body of an author without write access names no linked issue', function (string $association): void {
    $fixture = createGitHubLoaderFixture();

    $output = runGitHubLoader($fixture, 'https://github.com/acme/widgets/issues/445', [
        'FAKE_GH_GRAPHQL_JSON' => githubLoaderRelationsJson($association),
        'FAKE_GH_ISSUE_JSON' => githubLoaderNamingIssueJson(),
    ])->getOutput();
    removeGitHubLoaderFixture($fixture);

    $mentioned = array_values(array_filter(
        (array) decodedJsonField($output, 'linkedIssues'),
        static fn (mixed $entry): bool => is_array($entry) && $entry['relation'] === 'mentioned',
    ));

    expect(array_column($mentioned, 'number'))->toBe([452]);
})->with(['NONE', 'CONTRIBUTOR', 'FIRST_TIME_CONTRIBUTOR']);

test('a pull request carries no linked issue list', function (): void {
    $fixture = createGitHubLoaderFixture();

    $output = runGitHubLoader($fixture, 'https://github.com/acme/widgets/pull/123')->getOutput();
    removeGitHubLoaderFixture($fixture);

    expect(decodedJsonField($output, 'linkedIssues'))->toBe([])
        ->and(decodedJsonField($output, 'linkedIssuesComplete'))->toBeNull();
});

test('a pull request URL is loaded through gh pr view and keeps a non-draft PR reported as false', function (): void {
    $fixture = createGitHubLoaderFixture();

    $process = runGitHubLoader($fixture, 'https://github.com/acme/widgets/pull/123');

    $output = $process->getOutput();
    $calls = (string) file_get_contents($fixture['calls']);
    removeGitHubLoaderFixture($fixture);

    expect($process->getExitCode())->toBe(0);
    expect($calls)->toContain('pr view 123');
    expect(decodedJsonField($output, 'kind'))->toBe('pr');
    // Not `toBeFalsy()`: the whole point of the loader's special case is that `false` survives as
    // `false` instead of collapsing to `null`, and the merge gate distinguishes the two.
    expect(decodedJsonField($output, 'isDraft'))->toBeFalse();
    // A same-repository PR reports `false`; the fast merge deletes the remote branch only on that value.
    expect(decodedJsonField($output, 'isCrossRepository'))->toBeFalse();
    expect(decodedJsonField($output, 'headRefOid'))->toBe('d4e5f6');
    expect(decodedJsonField($output, 'reviews.0.author'))->toBe('reviewer');
    expect(decodedJsonField($output, 'reviews.0.authorAssociation'))->toBe('MEMBER');
    expect(decodedJsonField($output, 'closingIssues.0.number'))->toBe(445);
});

test('a pull request load returns its line-anchored review comments and says when that read failed', function (): void {
    $fixture = createGitHubLoaderFixture();

    $loaded = runGitHubLoader($fixture, 'https://github.com/acme/widgets/pull/123')->getOutput();
    $failed = runGitHubLoader($fixture, 'https://github.com/acme/widgets/pull/123', ['FAKE_GH_REVIEW_COMMENTS_OK' => '0'])->getOutput();
    removeGitHubLoaderFixture($fixture);

    expect(decodedJsonField($loaded, 'reviewComments.0.url'))->toBe('https://github.com/acme/widgets/pull/123#discussion_r1')
        ->and(decodedJsonField($loaded, 'reviewComments.0.authorAssociation'))->toBe('MEMBER')
        ->and(decodedJsonField($loaded, 'reviewCommentsComplete'))->toBeTrue()
        ->and(decodedJsonField($failed, 'reviewComments'))->toBe([])
        ->and(decodedJsonField($failed, 'reviewCommentsComplete'))->toBeFalse();
});

test('the repository visibility is returned as false or true, and an unreadable visibility stays null', function (): void {
    $fixture = createGitHubLoaderFixture();

    $public = runGitHubLoader($fixture, 'https://github.com/acme/widgets/pull/123')->getOutput();
    $private = runGitHubLoader($fixture, 'https://github.com/acme/widgets/pull/123', ['FAKE_GH_PRIVATE' => 'true'])->getOutput();
    $unread = runGitHubLoader($fixture, 'https://github.com/acme/widgets/pull/123', ['FAKE_GH_REPO_OK' => '0'])->getOutput();
    removeGitHubLoaderFixture($fixture);

    expect(decodedJsonField($public, 'repo.isPrivate'))->toBeFalse()
        ->and(decodedJsonField($private, 'repo.isPrivate'))->toBeTrue()
        ->and(decodedJsonField($unread, 'repo.isPrivate'))->toBeNull();
});

test('a www-prefixed URL resolves to the same issue as the bare host', function (): void {
    $fixture = createGitHubLoaderFixture();

    $process = runGitHubLoader($fixture, 'https://www.github.com/acme/widgets/issues/445');

    $output = $process->getOutput();
    removeGitHubLoaderFixture($fixture);

    expect($process->getExitCode())->toBe(0);
    expect(decodedJsonField($output, 'kind'))->toBe('issue');
    expect(decodedJsonField($output, 'number'))->toBe(445);
});

test('a bare issue number is rejected before any gh call is made', function (): void {
    // A bare number would resolve against the caller's cwd git remote and silently load the wrong
    // repository, so the guard has to fire before the fetch, not after it.
    $fixture = createGitHubLoaderFixture();

    $process = runGitHubLoader($fixture, '#445');

    $calls = (string) file_get_contents($fixture['calls']);
    removeGitHubLoaderFixture($fixture);

    expect($process->getExitCode())->toBe(1);
    expect($process->getErrorOutput())->toContain('bare issue/PR numbers are rejected');
    expect($calls)->toBe('');
});

test('a missing gh binary exits with the dedicated missing-tool code', function (): void {
    $fixture = createGitHubLoaderFixture(withGh: false);

    $process = runGitHubLoader($fixture, 'https://github.com/acme/widgets/issues/445');

    removeGitHubLoaderFixture($fixture);

    expect($process->getExitCode())->toBe(2);
    expect($process->getErrorOutput())->toContain('required tool not found: gh');
});

test('a failed issue fetch exits with the fetch-failure code and emits no partial document', function (): void {
    $fixture = createGitHubLoaderFixture();

    $process = runGitHubLoader($fixture, 'https://github.com/acme/widgets/issues/445', ['FAKE_GH_ISSUE_OK' => '0']);

    removeGitHubLoaderFixture($fixture);

    expect($process->getExitCode())->toBe(3);
    expect($process->getErrorOutput())->toContain('failed to fetch or verify issue #445');
    expect($process->getOutput())->toBe('');
});

test('sub-issues and the native issue type are returned when the GraphQL call succeeds', function (): void {
    $fixture = createGitHubLoaderFixture();

    $process = runGitHubLoader($fixture, 'https://github.com/acme/widgets/issues/445');

    $output = $process->getOutput();
    removeGitHubLoaderFixture($fixture);

    expect(decodedJsonField($output, 'issueType'))->toBe('Bug')
        ->and(decodedJsonField($output, 'issueTypeComplete'))->toBeTrue();
    expect(decodedJsonField($output, 'subIssues'))->toHaveCount(1);
    expect(decodedJsonField($output, 'subIssues.0.number'))->toBe(446);
    expect(decodedJsonField($output, 'subIssues.0.labels'))->toBe(['test']);
});

test('the association of the issue author is read by the same GraphQL call', function (): void {
    $fixture = createGitHubLoaderFixture();

    $process = runGitHubLoader($fixture, 'https://github.com/acme/widgets/issues/445');

    $output = $process->getOutput();
    removeGitHubLoaderFixture($fixture);

    expect($process->getExitCode())->toBe(0);
    expect(decodedJsonField($output, 'authorAssociation'))->toBe('OWNER');
});

test('a failed GraphQL call leaves the association of the issue author null, which a caller reads as untrusted', function (): void {
    $fixture = createGitHubLoaderFixture();

    $process = runGitHubLoader($fixture, 'https://github.com/acme/widgets/issues/445', ['FAKE_GH_GRAPHQL_OK' => '0']);

    $output = $process->getOutput();
    removeGitHubLoaderFixture($fixture);

    expect($process->getExitCode())->toBe(0);
    expect(decodedJsonField($output, 'authorAssociation'))->toBeNull();
});

test('a failed sub-issue GraphQL call degrades to an empty list marked incomplete while the issue still loads', function (): void {
    // This degradation is deliberate — a repository without the sub-issue feature must still load
    // — but it makes an empty `subIssues` indistinguishable from a failed fetch, which
    // `@rules/compound-engineering/tracker.md` requires callers to disclose as unverified. Pinning
    // it here keeps the behaviour the rule describes from drifting away from the rule.
    $fixture = createGitHubLoaderFixture();

    $process = runGitHubLoader($fixture, 'https://github.com/acme/widgets/issues/445', ['FAKE_GH_GRAPHQL_OK' => '0']);

    $output = $process->getOutput();
    removeGitHubLoaderFixture($fixture);

    expect($process->getExitCode())->toBe(0);
    expect(decodedJsonField($output, 'subIssues'))->toBe([]);
    expect(decodedJsonField($output, 'subIssuesComplete'))->toBeFalse();
    expect(decodedJsonField($output, 'issueTypeComplete'))->toBeFalse();
    expect(decodedJsonField($output, 'number'))->toBe(445);
});

test('a running check run reports its status as the state instead of the empty conclusion', function (): void {
    $fixture = createGitHubLoaderFixture();
    $pullRequest = (array) json_decode(githubLoaderPullRequestJson(), associative: true, flags: JSON_THROW_ON_ERROR);
    $pullRequest['statusCheckRollup'] = [
        ['conclusion' => '', 'name' => 'Quality Checks', 'status' => 'IN_PROGRESS'],
        ['conclusion' => 'SUCCESS', 'name' => 'Installer', 'status' => 'COMPLETED'],
        ['context' => 'ci/semaphoreci/push', 'state' => 'PENDING'],
    ];

    $process = runGitHubLoader($fixture, 'https://github.com/acme/widgets/pull/123', [
        'FAKE_GH_PR_JSON' => json_encode($pullRequest, JSON_THROW_ON_ERROR),
    ]);

    $output = $process->getOutput();
    removeGitHubLoaderFixture($fixture);

    expect($process->getExitCode())->toBe(0);
    expect(decodedJsonField($output, 'statusCheckRollup.0.state'))->toBe('IN_PROGRESS');
    expect(decodedJsonField($output, 'statusCheckRollup.1.state'))->toBe('SUCCESS');
    expect(decodedJsonField($output, 'statusCheckRollup.2.state'))->toBe('PENDING');
});

test('the association of the pull request author is read by its own GraphQL call, and a failed read stays null', function (): void {
    $fixture = createGitHubLoaderFixture();
    $association = static fn (string $value): string => (string) json_encode(
        ['data' => ['repository' => ['pullRequest' => ['authorAssociation' => $value]]]],
    );

    $member = runGitHubLoader($fixture, 'https://github.com/acme/widgets/pull/123', ['FAKE_GH_GRAPHQL_JSON' => $association('MEMBER')]);
    $stranger = runGitHubLoader($fixture, 'https://github.com/acme/widgets/pull/123', ['FAKE_GH_GRAPHQL_JSON' => $association('NONE')]);
    $failed = runGitHubLoader($fixture, 'https://github.com/acme/widgets/pull/123', ['FAKE_GH_GRAPHQL_OK' => '0']);
    $calls = (string) file_get_contents($fixture['calls']);
    removeGitHubLoaderFixture($fixture);

    expect($member->getExitCode())->toBe(0)
        ->and($calls)->toContain('pullRequest')
        ->and(decodedJsonField($member->getOutput(), 'authorAssociation'))->toBe('MEMBER')
        ->and(decodedJsonField($stranger->getOutput(), 'authorAssociation'))->toBe('NONE')
        ->and($failed->getExitCode())->toBe(0)
        ->and(decodedJsonField($failed->getOutput(), 'authorAssociation'))->toBeNull();
});

test('GitHub report timeline reads flat comments separately from inline review replies and verifies the commit count', function (bool $available): void {
    $fixture = createGitHubLoaderFixture();

    try {
        $process = runGitHubLoader(
            $fixture,
            'https://github.com/acme/widgets/pull/123',
            ['FAKE_GH_REPORT_COMMENTS_OK' => $available ? '1' : '0'],
            reportTimeline: true,
        );
        expect($process->getExitCode())->toBe(0)
            ->and(decodedJsonField($process->getOutput(), 'commentsComplete'))->toBe($available)
            ->and(decodedJsonField($process->getOutput(), 'commentParentsComplete'))->toBe($available)
            ->and(decodedJsonField($process->getOutput(), 'commitsComplete'))->toBeTrue()
            ->and(decodedJsonField($process->getOutput(), 'comments'))->toEqual($available ? [
                [
                    'author' => 'maintainer',
                    'authorAssociation' => 'MEMBER',
                    'authorKind' => 'human',
                    'body' => 'Can you check this?',
                    'id' => '17',
                    'createdAt' => null,
                    'updatedAt' => null,
                    'url' => null,
                    'parentId' => null,
                ],
            ] : []);
    } finally {
        removeGitHubLoaderFixture($fixture);
    }
})->with([true, false]);
