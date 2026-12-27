<?php

declare(strict_types = 1);

use Symfony\Component\Process\Process;

// `acli` stands in for the real CLI so the loader's contract is exercised without reaching a JIRA
// site. Every invocation is appended to `$FAKE_ACLI_CALLS`, so a test can assert which key the
// loader resolved out of the argument it was given.
const JIRA_LOADER_ACLI_SCRIPT = <<<'BASH'
#!/usr/bin/env bash
set -euo pipefail

printf '%q ' "$@" >> "$FAKE_ACLI_CALLS"
printf '\n' >> "$FAKE_ACLI_CALLS"

if [[ "$3" == "view" ]]; then
  if [[ "${FAKE_ACLI_VIEW_OK:-1}" != "1" ]]; then
    echo 'acli: issue not found' >&2
    exit 1
  fi

  # A subtask is loaded with its own `view` call; FAKE_ACLI_VIEW_JSON_<KEY with _ for -> answers it.
  per_key_view="FAKE_ACLI_VIEW_JSON_${4//-/_}"
  printf '%s\n' "${!per_key_view:-$FAKE_ACLI_VIEW_JSON}"
  exit 0
fi

# `ai-team jira-actor account-id` resolves the operator account through a search; FAKE_ACLI_SEARCH_JSON answers it.
if [[ "$3" == "search" ]]; then
  [[ -n "${FAKE_ACLI_SEARCH_JSON:-}" ]] || exit 1
  printf '%s\n' "$FAKE_ACLI_SEARCH_JSON"
  exit 0
fi

if [[ "$3" == "comment" ]]; then
  if [[ "${FAKE_ACLI_COMMENTS_OK:-1}" != "1" ]]; then
    echo 'acli: comment list failed' >&2
    exit 1
  fi

  printf '%s\n' "$FAKE_ACLI_COMMENTS_JSON"
  exit 0
fi

exit 1
BASH;

function jiraLoaderViewJson(): string
{
    return (string) json_encode([
        'fields' => [
            'assignee' => ['displayName' => 'Maintainer'],
            'attachment' => [],
            'components' => [['name' => 'API']],
            'created' => '2026-01-05T09:00:00.000+0100',
            'creator' => ['displayName' => 'Reporter'],
            // The loader flattens this ADF tree into `descriptionText`; the raw tree stays
            // available under `descriptionAdf`.
            'description' => [
                'content' => [
                    ['content' => [['text' => 'A 2 MB PDF is rejected as too large.', 'type' => 'text']], 'type' => 'paragraph'],
                    ['content' => [['text' => 'Expected: the upload succeeds.', 'type' => 'text']], 'type' => 'paragraph'],
                ],
                'type' => 'doc',
                'version' => 1,
            ],
            'fixVersions' => [],
            'issuelinks' => [],
            'issuetype' => ['name' => 'Bug'],
            'labels' => ['upload'],
            'priority' => ['name' => 'High'],
            'reporter' => ['displayName' => 'Reporter'],
            'status' => ['name' => 'In Progress'],
            'subtasks' => [],
            'summary' => 'Upload validation rejects valid PDFs',
            'updated' => '2026-01-06T09:00:00.000+0100',
            'watches' => ['watchCount' => 2],
        ],
        'key' => 'ACME-1234',
    ]);
}

function jiraLoaderCommentsJson(): string
{
    // Keys are written in the order the project's fixers sort them into, so a fix pass has nothing
    // to reorder — it rewrote an earlier revision of this fixture into invalid PHP.
    return (string) json_encode([
        'comments' => [
            [
                'author' => ['displayName' => 'Maintainer'],
                'body' => [
                    'content' => [
                        ['content' => [['text' => 'Reproduced on staging.', 'type' => 'text']], 'type' => 'paragraph'],
                    ],
                    'type' => 'doc',
                    'version' => 1,
                ],
                'created' => '2026-01-06T08:00:00.000+0100',
                // `id` is not decoration: the loader falls back to `$viewCommentIdx[$c.id]` for
                // `created` and `visibility`, and jq aborts the whole document with
                // "Cannot index object with null" when the key is absent. Real `acli` output
                // always carries it.
                'id' => '10001',
            ],
        ],
    ]);
}

/**
 * The real binaries the loader needs on PATH, `acli` excluded — it is always the fake. `gh` is
 * deliberately absent: the loader treats it as optional and must still produce a document without
 * it.
 *
 * @return list<string>
 */
function jiraLoaderRequiredBinaries(): array
{
    return [
        'bash', 'jq', 'sed', 'awk', 'cat', 'grep', 'head', 'dirname',
        // `ai-team download-attachments` and the scan it hands every file to need these as well.
        'base64', 'basename', 'chmod', 'cp', 'file', 'mkdir', 'mktemp', 'mv', 'rm', 'sha256sum', 'shasum', 'tr', 'wc',
    ];
}

/**
 * @return array{bin: string, calls: string, directory: string}
 */
function createJiraLoaderFixture(bool $withAcli = true): array
{
    $directory = sys_get_temp_dir() . '/ai-olympus-jira-loader-' . bin2hex(random_bytes(6));
    $bin = $directory . '/bin';
    $calls = $directory . '/calls';

    mkdir($bin, 0o700, recursive: true);
    mkdir($directory . '/.local/bin', 0o700, recursive: true);
    symlink(TEST_AI_TEAM_BINARY, $directory . '/.local/bin/ai-team');
    symlink(TEST_AI_POLICY_BINARY, $directory . '/.local/bin/ai-agent-policy');
    file_put_contents($calls, '');

    foreach (jiraLoaderRequiredBinaries() as $binary) {
        $resolved = trim((string) shell_exec('command -v ' . $binary));

        if ($resolved !== '') {
            symlink($resolved, $bin . '/' . $binary);
        }
    }

    if ($withAcli) {
        file_put_contents($bin . '/acli', JIRA_LOADER_ACLI_SCRIPT);
        chmod($bin . '/acli', 0o700);
    }

    return ['bin' => $bin, 'calls' => $calls, 'directory' => $directory];
}

/**
 * @param array{bin: string, calls: string, directory: string} $fixture
 */
function removeJiraLoaderFixture(array $fixture): void
{
    foreach (['acli', ...jiraLoaderRequiredBinaries()] as $binary) {
        if (file_exists($fixture['bin'] . '/' . $binary) || is_link($fixture['bin'] . '/' . $binary)) {
            unlink($fixture['bin'] . '/' . $binary);
        }
    }

    unlink($fixture['directory'] . '/.local/bin/ai-team');
    unlink($fixture['directory'] . '/.local/bin/ai-agent-policy');
    rmdir($fixture['directory'] . '/.local/bin');
    rmdir($fixture['directory'] . '/.local');
    unlink($fixture['calls']);
    rmdir($fixture['bin']);
    rmdir($fixture['directory']);
}

/**
 * @param array{bin: string, calls: string, directory: string} $fixture
 * @param array<string, string> $environment
 */
function runJiraLoader(array $fixture, string $argument, array $environment = [], string $script = 'load-issue.sh'): Process
{
    $packageDir = dirname(__DIR__, 3);
    $command = $script === 'download-attachments'
        ? [TEST_AI_TEAM_BINARY, 'download-attachments', $packageDir . '/skills', 'jira']
        : [$packageDir . '/skills/code-review-jira/scripts/' . $script];
    $process = new Process([
        ...$command,
        $argument,
    ], $packageDir, [
        'FAKE_ACLI_CALLS' => $fixture['calls'],
        'HOME' => $fixture['directory'],
        'PATH' => $fixture['bin'],
    ] + $environment + [
        'FAKE_ACLI_COMMENTS_JSON' => jiraLoaderCommentsJson(),
        'FAKE_ACLI_VIEW_JSON' => jiraLoaderViewJson(),
    ]);

    $process->run();

    return $process;
}

test('a bare issue key is loaded and returned as a stable issue document', function (): void {
    $fixture = createJiraLoaderFixture();

    $process = runJiraLoader($fixture, 'ACME-1234');

    $output = $process->getOutput();
    $calls = (string) file_get_contents($fixture['calls']);
    removeJiraLoaderFixture($fixture);

    expect($process->getExitCode())->toBe(0);
    expect($calls)->toContain('workitem view ACME-1234');
    expect(decodedJsonField($output, 'key'))->toBe('ACME-1234');
    expect(decodedJsonField($output, 'summary'))->toBe('Upload validation rejects valid PDFs');
    expect(decodedJsonField($output, 'status'))->toBe('In Progress');
    expect(decodedJsonField($output, 'assignee'))->toBe('Maintainer');
});

test('a browse URL resolves to the same key as the bare form', function (): void {
    $fixture = createJiraLoaderFixture();

    $process = runJiraLoader($fixture, 'https://acme.atlassian.net/browse/ACME-1234');

    $output = $process->getOutput();
    removeJiraLoaderFixture($fixture);

    expect($process->getExitCode())->toBe(0);
    expect(decodedJsonField($output, 'key'))->toBe('ACME-1234');
    expect(decodedJsonField($output, 'url'))->toContain('acme.atlassian.net');
});

test('a selectedIssue query parameter resolves to the key even with other params present', function (): void {
    $fixture = createJiraLoaderFixture();

    $process = runJiraLoader($fixture, 'https://acme.atlassian.net/jira/software/projects/ACME/boards/7?atlOrigin=abc&selectedIssue=ACME-1234');

    $output = $process->getOutput();
    removeJiraLoaderFixture($fixture);

    expect($process->getExitCode())->toBe(0);
    expect(decodedJsonField($output, 'key'))->toBe('ACME-1234');
});

test('an ADF description is flattened into plain text and the raw tree is preserved', function (): void {
    // The flattening is the loader's own logic, not the CLI's — a consumer reads `descriptionText`
    // and never has to walk an ADF tree itself.
    $fixture = createJiraLoaderFixture();

    $process = runJiraLoader($fixture, 'ACME-1234');

    $output = $process->getOutput();
    removeJiraLoaderFixture($fixture);

    // One newline per ADF block, not the blank line a Markdown reader would expect: `adfText`
    // appends a single "\n" per paragraph and the collapse pass only squeezes runs of two or more.
    expect(decodedJsonField($output, 'descriptionText'))->toBe("A 2 MB PDF is rejected as too large.\nExpected: the upload succeeds.");
    expect(decodedJsonField($output, 'descriptionAdf.type'))->toBe('doc');
    expect(decodedJsonField($output, 'comments.0.author'))->toBe('Maintainer');
    expect(decodedJsonField($output, 'comments.0.body'))->toContain('Reproduced on staging.');
});

/**
 * @return array<string, mixed>
 */
function jiraLoaderDocument(string $text): array
{
    return [
        'content' => [['content' => [['text' => $text, 'type' => 'text']], 'type' => 'paragraph']],
        'type' => 'doc',
        'version' => 1,
    ];
}

/**
 * The answer of the operator-account search: the operator is the account `acc-operator`.
 */
function jiraLoaderOperatorSearchJson(): string
{
    return (string) json_encode([['fields' => ['assignee' => ['accountId' => 'acc-operator']], 'key' => 'ACME-2']]);
}

function jiraLoaderNamingViewJson(string $reporter = 'acc-operator', string $description = ''): string
{
    $description = $description !== ''
        ? $description
        : 'Related: ACME-77, ACME-78 and OTHER-9, again ACME-77, itself ACME-1234, parent ACME-1, and ACME-5 (linked).';
    $linked = ['fields' => ['issuetype' => ['name' => 'Bug'], 'status' => ['name' => 'Open'], 'summary' => 'Linked'], 'key' => 'ACME-5'];

    return (string) json_encode([
        // The operator wrote the description and is the only account that changed it.
        'changelog' => jiraLoaderChangelog([[$reporter, 'description']]),
        'fields' => [
            'assignee' => ['displayName' => 'Maintainer'],
            'attachment' => [],
            'created' => '2026-01-05T09:00:00.000+0100',
            'creator' => ['accountId' => $reporter, 'displayName' => 'Reporter'],
            'description' => jiraLoaderDocument($description),
            'issuelinks' => [
                [
                    'id' => '1',
                    'outwardIssue' => $linked,
                    'type' => ['inward' => 'relates to', 'name' => 'Relates', 'outward' => 'relates to'],
                ],
            ],
            'issuetype' => ['name' => 'Bug'],
            'parent' => ['fields' => ['status' => ['name' => 'Open'], 'summary' => 'Epic'], 'key' => 'ACME-1'],
            'reporter' => ['accountId' => $reporter, 'displayName' => 'Reporter'],
            'status' => ['name' => 'In Progress'],
            'subtasks' => [],
            'summary' => 'Upload validation rejects valid PDFs',
            'updated' => '2026-01-06T09:00:00.000+0100',
        ],
        'key' => 'ACME-1234',
    ]);
}

/**
 * The change log of an issue view: one history per [account, changed field] pair, every one of them returned.
 *
 * @param list<array{0: string, 1: string}> $changes
 * @return array<string, mixed>
 */
function jiraLoaderChangelog(array $changes): array
{
    $histories = array_map(static fn (array $change, int $index): array => [
        'author' => ['accountId' => $change[0]],
        'created' => '2026-01-06T07:00:00.000+0100',
        'id' => (string) ($index + 1),
        'items' => [['field' => $change[1], 'fieldId' => $change[1]]],
    ], $changes, array_keys($changes));

    return ['histories' => $histories, 'maxResults' => 100, 'startAt' => 0, 'total' => count($histories)];
}

/**
 * The naming view of `jiraLoaderNamingViewJson()` with the given top-level keys and fields replaced, and the keys
 * listed in $remove left out.
 *
 * @param array<string, mixed> $replace
 * @param array<string, mixed> $fields
 * @param list<string> $remove
 */
function jiraLoaderTrustViewJson(array $replace = [], array $fields = [], array $remove = []): string
{
    $view = (array) json_decode(jiraLoaderNamingViewJson(), associative: true);
    $view = array_replace($view, $replace);
    $view['fields'] = array_replace((array) $view['fields'], $fields);

    return (string) json_encode(array_diff_key($view, array_flip($remove)));
}

function jiraLoaderNamingCommentsJson(): string
{
    $comment = static fn (string $author, string $text, int $id): array => [
        'author' => ['displayName' => $author],
        'body' => jiraLoaderDocument($text),
        'created' => '2026-01-06T08:00:00.000+0100',
        'id' => (string) $id,
    ];

    return (string) json_encode(['comments' => [
        $comment('Maintainer', 'Also ACME-80.', 10_001),
        $comment('Stranger', 'Look at ACME-81.', 10_002),
        $comment('Maintainer', 'Review of ACME-82. _cr-comment:actor=abc123_', 10_003),
    ],
    ]);
}

test('the issues of the same project that the description and the assignee comments name are listed once, without native links', function (): void {
    $fixture = createJiraLoaderFixture();

    $output = runJiraLoader($fixture, 'ACME-1234', [
        'FAKE_ACLI_COMMENTS_JSON' => jiraLoaderNamingCommentsJson(),
        'FAKE_ACLI_SEARCH_JSON' => jiraLoaderOperatorSearchJson(),
        'FAKE_ACLI_VIEW_JSON' => jiraLoaderNamingViewJson(),
    ])->getOutput();
    removeJiraLoaderFixture($fixture);

    expect(decodedJsonField($output, 'mentionedKeys'))->toBe(['ACME-77', 'ACME-78', 'ACME-80'])
        ->and(decodedJsonField($output, 'reporterAccountId'))->toBe('acc-operator')
        ->and(decodedJsonField($output, 'descriptionTrusted'))->toBeTrue()
        ->and(decodedJsonField($output, 'mentionedKeysComplete'))->toBeTrue();
});

test('the description of a reporter who is not the operator names no issue', function (string $reporter, ?string $search): void {
    $fixture = createJiraLoaderFixture();

    $output = runJiraLoader($fixture, 'ACME-1234', [
        'FAKE_ACLI_COMMENTS_JSON' => jiraLoaderNamingCommentsJson(),
        'FAKE_ACLI_VIEW_JSON' => jiraLoaderNamingViewJson($reporter),
    ] + ($search === null ? [] : ['FAKE_ACLI_SEARCH_JSON' => $search]))->getOutput();
    removeJiraLoaderFixture($fixture);

    // Only the assignee's own comment names an issue; the description of another reporter is data, never task text.
    expect(decodedJsonField($output, 'mentionedKeys'))->toBe(['ACME-80'])
        ->and(decodedJsonField($output, 'descriptionTrusted'))->toBeFalse();
})->with([
    'an operator account that cannot be resolved' => ['acc-operator', null],
    'another reporter' => ['acc-stranger', jiraLoaderOperatorSearchJson()],
]);

test('the description is trusted only when the operator wrote it and no other account changed it', function (string $view, bool $trusted): void {
    $fixture = createJiraLoaderFixture();

    $output = runJiraLoader($fixture, 'ACME-1234', [
        'FAKE_ACLI_COMMENTS_JSON' => jiraLoaderNamingCommentsJson(),
        'FAKE_ACLI_SEARCH_JSON' => jiraLoaderOperatorSearchJson(),
        'FAKE_ACLI_VIEW_JSON' => $view,
    ])->getOutput();
    removeJiraLoaderFixture($fixture);

    // An untrusted description names no issue; the assignee's own comment still does.
    expect(decodedJsonField($output, 'descriptionTrusted'))->toBe($trusted)
        ->and(decodedJsonField($output, 'mentionedKeys'))->toBe($trusted ? ['ACME-77', 'ACME-78', 'ACME-80'] : ['ACME-80']);
})->with([
    'another account changed another field' => [jiraLoaderTrustViewJson(
        ['changelog' => jiraLoaderChangelog([['acc-operator', 'description'], ['acc-stranger', 'status']])],
    ), true,
    ],
    'another account changed the reporter' => [jiraLoaderTrustViewJson(['changelog' => jiraLoaderChangelog([['acc-stranger', 'reporter']])]), false],
    'another account created the issue' => [jiraLoaderTrustViewJson(
        fields: ['creator' => ['accountId' => 'acc-stranger', 'displayName' => 'Stranger']],
    ), false,
    ],
    'another account edited the description' => [jiraLoaderTrustViewJson(
        ['changelog' => jiraLoaderChangelog([['acc-operator', 'description'], ['acc-stranger', 'description']])],
    ), false,
    ],
    'the change log cannot be read' => [jiraLoaderTrustViewJson(['changelog' => ['histories' => 'unreadable']]), false],
    'the change log is cut' => [jiraLoaderTrustViewJson(['changelog' => ['total' => 2] + jiraLoaderChangelog([['acc-operator', 'description']])]), false],
    'the operator wrote it and changed it' => [jiraLoaderTrustViewJson(), true],
    'the view carries no change log' => [jiraLoaderTrustViewJson(remove: ['changelog']), false],
    'the view carries no creator' => [jiraLoaderTrustViewJson(fields: ['creator' => null]), false],
]);

test('a comment of the operator account names an issue even when the operator is not the assignee', function (): void {
    $fixture = createJiraLoaderFixture();
    $comments = (string) json_encode(['comments' => [
        [
            'author' => ['accountId' => 'acc-operator', 'displayName' => 'Operator'],
            'body' => jiraLoaderDocument('Also ACME-83.'),
            'created' => '2026-01-06T08:00:00.000+0100',
            'id' => '10004',
        ],
    ],
    ]);

    $output = runJiraLoader($fixture, 'ACME-1234', [
        'FAKE_ACLI_COMMENTS_JSON' => $comments,
        'FAKE_ACLI_SEARCH_JSON' => jiraLoaderOperatorSearchJson(),
        'FAKE_ACLI_VIEW_JSON' => jiraLoaderNamingViewJson('acc-stranger'),
    ])->getOutput();
    removeJiraLoaderFixture($fixture);

    expect(decodedJsonField($output, 'mentionedKeys'))->toBe(['ACME-83']);
});

test('a comment of the reporter names an issue, and a comment of another account or an agent does not', function (): void {
    $fixture = createJiraLoaderFixture();
    $comment = static fn (string $account, string $text, int $id): array => [
        'author' => ['accountId' => $account, 'displayName' => $account],
        'body' => jiraLoaderDocument($text),
        'created' => '2026-01-06T08:00:00.000+0100',
        'id' => (string) $id,
    ];
    $comments = (string) json_encode(['comments' => [
        $comment('acc-reporter', 'Also ACME-84.', 10_005),
        $comment('acc-stranger', 'Look at ACME-85.', 10_006),
        $comment('acc-reporter', 'Review of ACME-86. _cr-comment:actor=abc123_', 10_007),
    ],
    ]);

    $output = runJiraLoader($fixture, 'ACME-1234', [
        'FAKE_ACLI_COMMENTS_JSON' => $comments,
        'FAKE_ACLI_SEARCH_JSON' => jiraLoaderOperatorSearchJson(),
        'FAKE_ACLI_VIEW_JSON' => jiraLoaderNamingViewJson('acc-reporter'),
    ])->getOutput();
    removeJiraLoaderFixture($fixture);

    expect(decodedJsonField($output, 'mentionedKeys'))->toBe(['ACME-84'])
        ->and(decodedJsonField($output, 'descriptionTrusted'))->toBeFalse();
});

test('a list that reaches the cap of 20 named keys says it is not complete', function (int $count, bool $complete): void {
    $fixture = createJiraLoaderFixture();
    $keys = implode(', ', array_map(static fn (int $n): string => 'ACME-' . (100 + $n), range(1, $count)));

    $output = runJiraLoader($fixture, 'ACME-1234', [
        'FAKE_ACLI_COMMENTS_JSON' => (string) json_encode(['comments' => []]),
        'FAKE_ACLI_SEARCH_JSON' => jiraLoaderOperatorSearchJson(),
        'FAKE_ACLI_VIEW_JSON' => jiraLoaderNamingViewJson('acc-operator', 'Related: ' . $keys . '.'),
    ])->getOutput();
    removeJiraLoaderFixture($fixture);

    expect(decodedJsonField($output, 'mentionedKeys'))->toHaveCount(min($count, 20))
        ->and(decodedJsonField($output, 'mentionedKeysComplete'))->toBe($complete);
})->with([
    'one over the limit' => [21, false],
    'the limit' => [20, true],
]);

test('an issue whose text names no other issue has an empty list of named keys', function (): void {
    $fixture = createJiraLoaderFixture();

    $output = runJiraLoader($fixture, 'ACME-1234', ['FAKE_ACLI_SEARCH_JSON' => jiraLoaderOperatorSearchJson()])->getOutput();
    removeJiraLoaderFixture($fixture);

    expect(decodedJsonField($output, 'mentionedKeys'))->toBe([])
        ->and(decodedJsonField($output, 'mentionedKeysComplete'))->toBeTrue();
});

test('an argument that is neither a key nor a URL is rejected before any acli call', function (): void {
    $fixture = createJiraLoaderFixture();

    $process = runJiraLoader($fixture, 'not-a-key');

    $calls = (string) file_get_contents($fixture['calls']);
    removeJiraLoaderFixture($fixture);

    expect($process->getExitCode())->toBe(1);
    expect($process->getErrorOutput())->toContain('must be a bare key or a URL');
    expect($calls)->toBe('');
});

test('a missing acli binary exits with the dedicated missing-tool code', function (): void {
    $fixture = createJiraLoaderFixture(withAcli: false);

    $process = runJiraLoader($fixture, 'ACME-1234');

    removeJiraLoaderFixture($fixture);

    expect($process->getExitCode())->toBe(2);
    expect($process->getErrorOutput())->toContain('required tool not found: acli');
});

test('a failed issue fetch exits with the fetch-failure code and emits no partial document', function (): void {
    $fixture = createJiraLoaderFixture();

    $process = runJiraLoader($fixture, 'ACME-1234', ['FAKE_ACLI_VIEW_OK' => '0']);

    removeJiraLoaderFixture($fixture);

    expect($process->getExitCode())->toBe(3);
    expect($process->getErrorOutput())->toContain('failed to fetch JIRA issue ACME-1234');
    expect($process->getOutput())->toBe('');
});

test('a failed comment fetch degrades to an empty list marked incomplete while the issue still loads', function (): void {
    // `@rules/compound-engineering/tracker.md` *Truncated input is disclosed* rests on this exact
    // behaviour: an empty JIRA `comments[]` is indistinguishable from a failed fetch, so a caller
    // must read it as unverified rather than as "no comments". Pinning it keeps the loader from
    // drifting away from the rule that describes it.
    $fixture = createJiraLoaderFixture();

    $process = runJiraLoader($fixture, 'ACME-1234', ['FAKE_ACLI_COMMENTS_OK' => '0']);

    $output = $process->getOutput();
    removeJiraLoaderFixture($fixture);

    expect($process->getExitCode())->toBe(0);
    expect(decodedJsonField($output, 'comments'))->toBe([]);
    expect(decodedJsonField($output, 'commentsComplete'))->toBeFalse();
    expect(decodedJsonField($output, 'key'))->toBe('ACME-1234');
});

/**
 * The shape of a real decision comment: a mention, a numbered emoji, and the decision itself
 * written as a bullet list. `comment list` flattens it to "ad . AC7 — „open (human)“ ad …",
 * dropping every list item, so an agent reading only that text sees no decision at all.
 *
 * @return array<string, mixed>
 */
function jiraLoaderDecisionCommentAdf(): array
{
    $decision = ' tuhle část měření v rámci F1 úplně vynecháme. To by mělo být součástí až F2';
    $link = ['marks' => [['attrs' => ['href' => 'https://example.com/f2'], 'type' => 'link']], 'text' => 'plán F2', 'type' => 'text'];
    $nested = ['attrs' => ['order' => 1], 'content' => [jiraLoaderListItem([$link])], 'type' => 'orderedList'];
    $secondItem = jiraLoaderListItem([['text' => 'v F1 půjde čistě o rozdělování kontaktů', 'type' => 'text']]);
    $secondItem['content'][] = $nested;

    return [
        'content' => [
            jiraLoaderParagraph([
                ['attrs' => ['id' => '712020:a114afbb', 'text' => '@Dominik Vondra'], 'type' => 'mention'],
                ['text' => ' děkuju za dotazy:', 'type' => 'text'],
                ['type' => 'hardBreak'],
                ['text' => 'ad ', 'type' => 'text'],
                ['attrs' => ['shortName' => ':1_one_circle_red:', 'text' => ':1_one_circle_red:'], 'type' => 'emoji'],
                ['text' => ' . ', 'type' => 'text'],
                ['marks' => [['type' => 'strong']], 'text' => 'AC7 — „open (human)“', 'type' => 'text'],
            ]),
            ['content' => [jiraLoaderListItem([['text' => $decision, 'type' => 'text']]), $secondItem], 'type' => 'bulletList'],
            ['type' => 'rule'],
            jiraLoaderParagraph([['attrs' => ['url' => 'https://acme.atlassian.net/browse/ACME-1'], 'type' => 'inlineCard']]),
        ],
        'type' => 'doc',
        'version' => 1,
    ];
}

/**
 * @param list<array<string, mixed>> $inline
 * @return array{content: list<array<string, mixed>>, type: string}
 */
function jiraLoaderParagraph(array $inline): array
{
    return ['content' => $inline, 'type' => 'paragraph'];
}

/**
 * @param list<array<string, mixed>> $inline
 * @return array{content: list<array<string, mixed>>, type: string}
 */
function jiraLoaderListItem(array $inline): array
{
    return ['content' => [jiraLoaderParagraph($inline)], 'type' => 'listItem'];
}

/**
 * @return array<string, string>
 */
function jiraLoaderDecisionEnvironment(): array
{
    $view = json_decode(jiraLoaderViewJson(), associative: true);
    assert(is_array($view) && is_array($view['fields']));
    $view['fields']['comment'] = [
        'comments' => [
            ['body' => jiraLoaderDecisionCommentAdf(), 'created' => '2026-09-12T10:00:00.000+0200', 'id' => '116641'],
        ],
        'total' => 1,
    ];

    return [
        'FAKE_ACLI_COMMENTS_JSON' => (string) json_encode([
            'comments' => [
                ['author' => 'Pavel Manda', 'body' => ' děkuju za dotazy: ad   .  AC7 — „open (human)“', 'id' => '116641'],
                ['author' => 'Maintainer', 'body' => 'Flattened text only.', 'id' => '116700'],
            ],
        ]),
        'FAKE_ACLI_VIEW_JSON' => (string) json_encode($view),
    ];
}

test('a comment body is rendered from the view ADF so a decision written as a bullet survives', function (): void {
    $fixture = createJiraLoaderFixture();

    $process = runJiraLoader($fixture, 'ACME-1234', jiraLoaderDecisionEnvironment());

    $output = $process->getOutput();
    removeJiraLoaderFixture($fixture);

    expect($process->getExitCode())->toBe(0);
    expect(decodedJsonField($output, 'comments.0.id'))->toBe('116641');
    expect(decodedJsonField($output, 'comments.0.author'))->toBe('Pavel Manda');
    expect(decodedJsonField($output, 'comments.0.body'))->toBe(
        "@Dominik Vondra děkuju za dotazy:\n"
        . "ad :1_one_circle_red: . AC7 — „open (human)“\n"
        . "-  tuhle část měření v rámci F1 úplně vynecháme. To by mělo být součástí až F2\n"
        . "- v F1 půjde čistě o rozdělování kontaktů\n"
        . "  1. plán F2 (https://example.com/f2)\n"
        . "---\n"
        . 'https://acme.atlassian.net/browse/ACME-1',
    );
});

test('a comment the view does not embed keeps the flattened comment-list text as its fallback', function (): void {
    $fixture = createJiraLoaderFixture();

    $process = runJiraLoader($fixture, 'ACME-1234', jiraLoaderDecisionEnvironment());

    $output = $process->getOutput();
    removeJiraLoaderFixture($fixture);

    expect(decodedJsonField($output, 'comments.1.id'))->toBe('116700');
    expect(decodedJsonField($output, 'comments.1.body'))->toBe('Flattened text only.');
});

test('a view embedding fewer comments than the issue carries is disclosed on stderr', function (): void {
    $fixture = createJiraLoaderFixture();
    $environment = jiraLoaderDecisionEnvironment();
    $environment['FAKE_ACLI_VIEW_JSON'] = str_replace('"total":1', '"total":2', $environment['FAKE_ACLI_VIEW_JSON']);

    $process = runJiraLoader($fixture, 'ACME-1234', $environment);

    removeJiraLoaderFixture($fixture);

    expect($process->getExitCode())->toBe(0);
    expect($process->getErrorOutput())->toContain('embedded 1 fewer comments than ACME-1234 carries');
});

function projectJiraComments(Process $loader): Process
{
    expect($loader->getExitCode())->toBe(0);
    $process = new Process([getenv('HOME') . '/.local/bin/ai-team', 'comments', 'jira']);
    $process->setInput($loader->getOutput());
    $process->run();

    return $process;
}

test('native comment projection exposes the comment id and the ADF-rendered body', function (): void {
    $fixture = createJiraLoaderFixture();

    $process = projectJiraComments(runJiraLoader($fixture, 'ACME-1234', jiraLoaderDecisionEnvironment()));

    $output = $process->getOutput();
    removeJiraLoaderFixture($fixture);

    expect($process->getExitCode())->toBe(0);
    expect(decodedJsonField($output, '0.id'))->toBe('116641');
    expect(decodedJsonField($output, '0.body'))->toContain('v rámci F1 úplně vynecháme');
    expect(decodedJsonField($output, '1.id'))->toBe('116700');
});

test('a date node renders its day, and an unrenderable timestamp degrades to its raw value', function (): void {
    $fixture = createJiraLoaderFixture();
    $view = json_decode(jiraLoaderViewJson(), associative: true);
    assert(is_array($view) && is_array($view['fields']));
    $dates = [];

    foreach (['1700000000000', '1e25', '-99999999999999999999'] as $timestamp) {
        $dates[] = ['attrs' => ['timestamp' => $timestamp], 'type' => 'date'];
    }

    $body = ['content' => [jiraLoaderParagraph($dates)], 'type' => 'doc', 'version' => 1];
    $view['fields']['comment'] = ['comments' => [['body' => $body, 'id' => '10001']]];

    $process = runJiraLoader($fixture, 'ACME-1234', ['FAKE_ACLI_VIEW_JSON' => (string) json_encode($view)]);

    $output = $process->getOutput();
    removeJiraLoaderFixture($fixture);

    expect($process->getExitCode())->toBe(0);
    expect(decodedJsonField($output, 'comments.0.body'))->toBe('2023-11-141e25-99999999999999999999');
});

/**
 * The shallow subtask reference the parent view embeds; the loader fetches the subtask itself by key.
 *
 * @return array<string, mixed>
 */
function jiraLoaderSubtaskReference(): array
{
    return ['fields' => ['issuetype' => ['name' => 'Sub-task'], 'status' => ['name' => 'Open'], 'summary' => 'Sub'], 'key' => 'ACME-2'];
}

/**
 * @return array<string, mixed>
 */
function jiraLoaderMediaNode(string $alt): array
{
    return ['attrs' => ['alt' => $alt, 'id' => 'media-' . $alt, 'type' => 'file'], 'type' => 'media'];
}

/**
 * @param list<string> $alts
 * @return array<string, mixed>
 */
function jiraLoaderMediaDoc(array $alts): array
{
    return [
        'content' => array_map(
            static fn (string $alt): array => ['content' => [jiraLoaderMediaNode($alt)], 'type' => 'mediaSingle'],
            $alts,
        ),
        'type' => 'doc',
        'version' => 1,
    ];
}

/**
 * @return array{content: string, filename: string, id: int, mimeType: string}
 */
function jiraLoaderAttachment(int $id, string $filename): array
{
    return [
        'content' => 'https://acme.atlassian.net/rest/api/3/attachment/content/' . $id,
        'filename' => $filename,
        'id' => $id,
        'mimeType' => 'text/plain',
    ];
}

/**
 * The issue view the pasted-file tests share: a comment carrying a screenshot and a log, where the
 * log filename belongs to two attachments and so joins to none.
 *
 * @return array<mixed, mixed>
 */
function jiraLoaderPastedFileView(): array
{
    $view = json_decode(jiraLoaderViewJson(), associative: true);
    assert(is_array($view) && is_array($view['fields']));
    $view['fields']['attachment'] = [
        jiraLoaderAttachment(10_500, 'error.png'),
        jiraLoaderAttachment(10_501, 'log.txt'),
        jiraLoaderAttachment(10_502, 'log.txt'),
    ];
    $body = [
        'content' => [
            jiraLoaderParagraph([['text' => 'The upload fails:', 'type' => 'text']]),
            ['content' => [jiraLoaderMediaNode('error.png')], 'type' => 'mediaSingle'],
            ['content' => [jiraLoaderMediaNode('log.txt')], 'type' => 'mediaGroup'],
        ],
        'type' => 'doc',
        'version' => 1,
    ];
    $view['fields']['comment'] = ['comments' => [['body' => $body, 'id' => '10001']]];

    return $view;
}

test('a file pasted into a comment renders in place and joins to its issue attachment', function (): void {
    $fixture = createJiraLoaderFixture();

    $process = runJiraLoader($fixture, 'ACME-1234', ['FAKE_ACLI_VIEW_JSON' => (string) json_encode(jiraLoaderPastedFileView())]);

    $output = $process->getOutput();
    removeJiraLoaderFixture($fixture);

    expect($process->getExitCode())->toBe(0);
    expect(decodedJsonField($output, 'comments.0.body'))->toBe("The upload fails:\n[attachment: error.png]\n[attachment: log.txt]");
    expect(decodedJsonField($output, 'comments.0.mediaRefs'))->toBe([
        ['adfId' => 'media-error.png', 'altText' => 'error.png', 'attachmentId' => '10500'],
        ['adfId' => 'media-log.txt', 'altText' => 'log.txt', 'attachmentId' => null],
    ]);
});

test('native comment projection passes the media references of a comment through', function (): void {
    $fixture = createJiraLoaderFixture();

    $process = projectJiraComments(runJiraLoader(
        $fixture,
        'ACME-1234',
        ['FAKE_ACLI_VIEW_JSON' => (string) json_encode(jiraLoaderPastedFileView())],
    ));

    $output = $process->getOutput();
    removeJiraLoaderFixture($fixture);

    expect($process->getExitCode())->toBe(0);
    expect(decodedJsonField($output, '0.mediaRefs'))->toBe([
        ['adfId' => 'media-error.png', 'altText' => 'error.png', 'attachmentId' => '10500'],
        ['adfId' => 'media-log.txt', 'altText' => 'log.txt', 'attachmentId' => null],
    ]);
});

test('a file pasted into a subtask description joins to the subtask attachment', function (): void {
    $fixture = createJiraLoaderFixture();
    $view = json_decode(jiraLoaderViewJson(), associative: true);
    assert(is_array($view) && is_array($view['fields']));
    $view['fields']['subtasks'] = [jiraLoaderSubtaskReference()];
    $subtask = ['fields' => [
        'attachment' => [jiraLoaderAttachment(10_600, 'sub-notes.txt')],
        'description' => jiraLoaderMediaDoc(['sub-notes.txt']),
    ],
    ];

    $process = runJiraLoader($fixture, 'ACME-1234', [
        'FAKE_ACLI_VIEW_JSON' => (string) json_encode($view),
        'FAKE_ACLI_VIEW_JSON_ACME_2' => (string) json_encode($subtask),
    ]);

    $output = $process->getOutput();
    removeJiraLoaderFixture($fixture);

    expect($process->getExitCode())->toBe(0);
    expect(decodedJsonField($output, 'subtasks.0.descriptionMediaRefs'))->toBe([
        ['adfId' => 'media-sub-notes.txt', 'altText' => 'sub-notes.txt', 'attachmentId' => '10600'],
    ]);
});

test('attachment ids are strings, the same type as the attachmentId of the media references that join them', function (): void {
    $fixture = createJiraLoaderFixture();
    $view = jiraLoaderPastedFileView();
    assert(is_array($view['fields']));
    $view['fields']['subtasks'] = [jiraLoaderSubtaskReference()];
    $subtask = ['fields' => [
        'attachment' => [jiraLoaderAttachment(10_600, 'sub-notes.txt')],
        'description' => jiraLoaderMediaDoc(['sub-notes.txt']),
    ],
    ];

    $process = runJiraLoader($fixture, 'ACME-1234', [
        'FAKE_ACLI_VIEW_JSON' => (string) json_encode($view),
        'FAKE_ACLI_VIEW_JSON_ACME_2' => (string) json_encode($subtask),
    ]);

    $output = $process->getOutput();
    removeJiraLoaderFixture($fixture);

    expect($process->getExitCode())->toBe(0);
    expect(decodedJsonField($output, 'attachments.0.id'))->toBe('10500');
    expect(decodedJsonField($output, 'comments.0.mediaRefs.0.attachmentId'))->toBe(decodedJsonField($output, 'attachments.0.id'));
    expect(decodedJsonField($output, 'subtasks.0.attachments.0.id'))->toBe('10600');
    expect(decodedJsonField($output, 'subtasks.0.descriptionMediaRefs.0.attachmentId'))->toBe(decodedJsonField($output, 'subtasks.0.attachments.0.id'));
});

/**
 * @param array{bin: string, calls: string, directory: string} $fixture
 * @param array<string, string> $environment
 */
function jiraLoaderAttachmentsFetchOrMissing(array $fixture, string $argument, array $environment): mixed
{
    $document = json_decode(runJiraLoader($fixture, $argument, $environment)->getOutput(), associative: true);

    return is_array($document) && array_key_exists('attachmentsFetch', $document) ? $document['attachmentsFetch'] : 'missing';
}

test('attachmentsFetch names the fetch of the resolved key only when the issue or a subtask has an attachment', function (): void {
    $fixture = createJiraLoaderFixture();
    $withSubtask = json_decode(jiraLoaderViewJson(), associative: true);
    assert(is_array($withSubtask) && is_array($withSubtask['fields']));
    $withSubtask['fields']['subtasks'] = [jiraLoaderSubtaskReference()];
    $subtaskAttachment = ['fields' => ['attachment' => [jiraLoaderAttachment(10_600, 'sub-notes.txt')]]];

    $fetches = [
        jiraLoaderAttachmentsFetchOrMissing(
            $fixture,
            'https://acme.atlassian.net/browse/ACME-1234',
            ['FAKE_ACLI_VIEW_JSON' => (string) json_encode(jiraLoaderPastedFileView())],
        ),
        jiraLoaderAttachmentsFetchOrMissing($fixture, 'ACME-1234', [
            'FAKE_ACLI_VIEW_JSON' => (string) json_encode($withSubtask),
            'FAKE_ACLI_VIEW_JSON_ACME_2' => (string) json_encode($subtaskAttachment),
        ]),
        jiraLoaderAttachmentsFetchOrMissing($fixture, 'ACME-1234', []),
    ];
    removeJiraLoaderFixture($fixture);

    expect($fetches)->toBe([
        '~/.local/bin/ai-team download-attachments <skills> jira ACME-1234',
        '~/.local/bin/ai-team download-attachments <skills> jira ACME-1234',
        null,
    ]);
});

/**
 * @param array{bin: string, calls: string, directory: string} $fixture
 */
function installJiraLoaderFakeCurl(array $fixture): void
{
    file_put_contents($fixture['bin'] . '/curl', <<<'BASH'
        #!/usr/bin/env bash
        while [[ $# -gt 0 ]]; do
          if [[ "$1" == "--output" ]]; then printf 'plain text' > "$2"; fi
          shift
        done
        BASH);
    chmod($fixture['bin'] . '/curl', 0o700);
}

function jiraLoaderSoleDefaultDestManifest(string $scratch): string
{
    $manifests = glob($scratch . '/attachments.*/jira/attachments-manifest.json');

    return is_array($manifests) && count($manifests) === 1 ? (string) file_get_contents($manifests[0]) : '';
}

test('the download manifest names the description, comment, or subtask description that references each file', function (): void {
    $fixture = createJiraLoaderFixture();
    $scratch = sys_get_temp_dir() . '/ai-olympus-jira-scratch-' . bin2hex(random_bytes(6));
    installJiraLoaderFakeCurl($fixture);

    $view = json_decode(jiraLoaderViewJson(), associative: true);
    assert(is_array($view) && is_array($view['fields']));
    $view['fields']['attachment'] = [
        jiraLoaderAttachment(10_500, 'notes.txt'),
        jiraLoaderAttachment(10_501, 'log.txt'),
        jiraLoaderAttachment(10_502, 'other.txt'),
    ];
    $view['fields']['description'] = jiraLoaderMediaDoc(['notes.txt']);
    $view['fields']['comment'] = ['comments' => [['body' => jiraLoaderMediaDoc(['log.txt']), 'id' => '10001']]];
    $view['fields']['subtasks'] = [jiraLoaderSubtaskReference()];
    $subtask = ['fields' => [
        'attachment' => [jiraLoaderAttachment(10_600, 'sub-notes.txt')],
        'description' => jiraLoaderMediaDoc(['sub-notes.txt']),
    ],
    ];

    $process = runJiraLoader($fixture, 'ACME-1234', [
        'CLAUDE_SCRATCHPAD_DIR' => $scratch,
        'FAKE_ACLI_VIEW_JSON' => (string) json_encode($view),
        'FAKE_ACLI_VIEW_JSON_ACME_2' => (string) json_encode($subtask),
        'JIRA_API_EMAIL' => 'bot@acme.test',
        'JIRA_API_TOKEN' => 'secret',
        'JIRA_SITE' => 'acme.atlassian.net',
    ], 'download-attachments');

    $manifest = jiraLoaderSoleDefaultDestManifest($scratch);
    (new Process(['rm', '-rf', $scratch]))->run();
    unlink($fixture['bin'] . '/curl');
    removeJiraLoaderFixture($fixture);

    expect($process->getExitCode())->toBe(0);

    $entries = array_map(
        static fn (int $index): array => [
            decodedJsonField($manifest, 'attachments.' . $index . '.name'),
            decodedJsonField($manifest, 'attachments.' . $index . '.referencedBy'),
        ],
        range(0, 3),
    );

    expect($entries)->toBe([
        ['notes.txt', ['description']],
        ['log.txt', ['comment:10001']],
        ['other.txt', []],
        ['sub-notes.txt', ['ACME-2:description']],
    ]);
});

test('a download without --dest writes into a new private folder, never into one that already exists', function (): void {
    $fixture = createJiraLoaderFixture();
    $scratch = sys_get_temp_dir() . '/ai-olympus-jira-scratch-' . bin2hex(random_bytes(6));
    mkdir($scratch . '/attachments/jira/safe', 0o700, recursive: true);
    file_put_contents($scratch . '/attachments/jira/safe/000__notes.txt', 'left behind');
    installJiraLoaderFakeCurl($fixture);

    $view = json_decode(jiraLoaderViewJson(), associative: true);
    assert(is_array($view) && is_array($view['fields']));
    $view['fields']['attachment'] = [jiraLoaderAttachment(10_500, 'notes.txt')];
    $environment = [
        'CLAUDE_SCRATCHPAD_DIR' => $scratch,
        'FAKE_ACLI_VIEW_JSON' => (string) json_encode($view),
        'JIRA_API_EMAIL' => 'bot@acme.test',
        'JIRA_API_TOKEN' => 'secret',
        'JIRA_SITE' => 'acme.atlassian.net',
    ];

    $exitCodes = [
        runJiraLoader($fixture, 'ACME-1234', $environment, 'download-attachments')->getExitCode(),
        runJiraLoader($fixture, 'ACME-1234', $environment, 'download-attachments')->getExitCode(),
    ];
    $globbed = glob($scratch . '/attachments.*');
    $folders = $globbed === false ? [] : $globbed;
    $modes = array_map(static fn (string $folder): int => fileperms($folder) & 0o777, $folders);
    $manifests = array_map(static fn (string $folder): bool => is_file($folder . '/jira/attachments-manifest.json'), $folders);
    $sharedManifest = is_file($scratch . '/attachments/jira/attachments-manifest.json');
    (new Process(['rm', '-rf', $scratch]))->run();
    unlink($fixture['bin'] . '/curl');
    removeJiraLoaderFixture($fixture);

    expect($exitCodes)->toBe([0, 0])
        ->and($modes)->toBe([0o700, 0o700])
        ->and($manifests)->toBe([true, true])
        ->and($sharedManifest)->toBeFalse();
});

/**
 * @return array<string, string>
 */
function jiraLoaderInternalHostAttachmentEnvironment(string $site): array
{
    $view = json_decode(jiraLoaderViewJson(), associative: true);
    assert(is_array($view) && is_array($view['fields']));
    $view['fields']['attachment'] = [
        ['content' => 'https://jira-prod-eu-33-as-3.prod.atl-paas.net/rest/api/3/attachment/content/77223', 'filename' => 'error.png', 'id' => '77223'],
        ['content' => 'https://cdn.example.com/rest/api/3/attachment/content/77224', 'filename' => 'other.png', 'id' => '77224'],
    ];

    return ['FAKE_ACLI_VIEW_JSON' => (string) json_encode($view), 'JIRA_SITE' => $site];
}

test('an internal Atlassian attachment URL is served through the configured site, whatever host the argument names', function (string $argument): void {
    $fixture = createJiraLoaderFixture();

    $process = runJiraLoader($fixture, $argument, jiraLoaderInternalHostAttachmentEnvironment('acme.atlassian.net'));

    $output = $process->getOutput();
    removeJiraLoaderFixture($fixture);

    expect($process->getExitCode())->toBe(0);
    expect(decodedJsonField($output, 'attachments.0.contentUrl'))->toBe('https://acme.atlassian.net/rest/api/3/attachment/content/77223');
    expect(decodedJsonField($output, 'attachments.1.contentUrl'))->toBe('https://cdn.example.com/rest/api/3/attachment/content/77224');
})->with([
    'attacker host' => ['https://evil.example/browse/ACME-1234'],
    'attacker host with port' => ['https://evil.example:8443/browse/ACME-1234'],
    'bare key' => ['ACME-1234'],
    'userinfo trick' => ['https://acme.atlassian.net@evil.example/browse/ACME-1234'],
]);

test('an internal Atlassian attachment URL stays as returned when the configured site is not an atlassian.net host', function (string $site): void {
    $fixture = createJiraLoaderFixture();

    $process = runJiraLoader($fixture, 'ACME-1234', jiraLoaderInternalHostAttachmentEnvironment($site));

    $output = $process->getOutput();
    removeJiraLoaderFixture($fixture);

    expect($process->getExitCode())->toBe(0);
    expect(decodedJsonField($output, 'attachments.0.contentUrl'))->toBe(
        'https://jira-prod-eu-33-as-3.prod.atl-paas.net/rest/api/3/attachment/content/77223',
    );
})->with([
    'foreign host' => ['evil.example'],
    'no site' => [''],
    'port' => ['acme.atlassian.net:8443'],
    'userinfo' => ['acme.atlassian.net@evil.example'],
]);

test('the Jira issue loader keeps native parent IDs and accounts separate from display names', function (): void {
    $fixture = createJiraLoaderFixture();

    try {
        $view = (array) json_decode(jiraLoaderViewJson(), associative: true, flags: JSON_THROW_ON_ERROR);
        $fields = (array) $view['fields'];
        $view['fields'] = [...$fields, 'comment' => ['total' => 2, 'comments' => []]];
        $comment = ['author' => ['accountId' => 'author-1', 'displayName' => 'Author', 'accountType' => 'atlassian'],
            'body' => 'Ready for review.',
            'created' => '2026-01-06T08:00:00.000+0100',

        ];
        $comments = ['comments' => [
            [...$comment, 'id' => '10'],
            [...$comment, 'id' => '11', 'parentId' => 10],
        ],
        ];
        $process = runJiraLoader($fixture, 'ACME-1234', [
            'FAKE_ACLI_COMMENTS_JSON' => json_encode($comments, JSON_THROW_ON_ERROR),
            'FAKE_ACLI_VIEW_JSON' => json_encode($view, JSON_THROW_ON_ERROR),
        ]);
        $output = $process->getOutput();
        $loaded = (array) decodedJsonField($output, 'comments');
        expect($process->getExitCode())->toBe(0)
            ->and(decodedJsonField($output, 'reportTimelineComplete'))->toBeTrue()
            ->and(decodedJsonField($output, 'commentParentsComplete'))->toBeTrue()
            ->and(array_column($loaded, 'parentId'))->toBe([null, '10'])
            ->and(array_column($loaded, 'authorKind'))->toBe(['human', 'human']);
    } finally {
        removeJiraLoaderFixture($fixture);
    }
});
