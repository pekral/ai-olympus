<?php

declare(strict_types = 1);

use Symfony\Component\Process\Process;

const JIRA_COMMENT_ACLI_SCRIPT = <<<'BASH'
#!/usr/bin/env bash
set -euo pipefail

printf '%q ' "$@" >> "$FAKE_ACLI_CALLS"
printf '\n' >> "$FAKE_ACLI_CALLS"

if [[ "$1" == "jira" && "$2" == "auth" && "$3" == "status" ]]; then
  printf '%s\n' 'Site: example.atlassian.net'
  if [[ -n "${FAKE_ACLI_EMAIL:-}" ]]; then
    printf '%s\n' "Email: ${FAKE_ACLI_EMAIL}"
  fi
  exit 0
fi

if [[ "$1" == "jira" && "$2" == "workitem" && "$3" == "search" ]]; then
  if [[ -z "${FAKE_ACLI_SEARCH_JSON:-}" ]]; then
    exit 1
  fi

  printf '%s\n' "$FAKE_ACLI_SEARCH_JSON"
  exit 0
fi

if [[ "$1" == "jira" && "$2" == "workitem" && "$3" == "view" ]]; then
  if [[ "${FAKE_ACLI_LIST_OK:-1}" != "1" ]]; then
    exit 1
  fi

  if [[ -f "$FAKE_ACLI_CALLS.updated" ]]; then
    case "${FAKE_ACLI_READBACK:-stored}" in
      fail) exit 1 ;;
      unmarked) body='{"version":1,"type":"doc","content":[{"type":"paragraph","content":[{"type":"text","text":"Flattened."}]}]}' ;;
      drop-first)
        if [[ "$(cat "$FAKE_ACLI_CALLS.updates")" == "1" ]]; then
          body='{"version":1,"type":"doc","content":[{"type":"paragraph","content":[{"type":"text","text":"Flattened."}]}]}'
        else
          body="$(cat "$FAKE_ACLI_ADF")"
        fi
        ;;
      *) body="$(cat "$FAKE_ACLI_ADF")" ;;
    esac
    jq -n --arg id "$(cat "$FAKE_ACLI_CALLS.updated")" --arg email "${FAKE_ACLI_EMAIL:-}" \
      --arg account "${FAKE_ACLI_ACCOUNT_ID:-}" --argjson body "$body" \
      '{comments: [{id: $id, author: {emailAddress: $email, accountId: $account}, body: $body}]}'
    exit 0
  fi

  if [[ -f "$FAKE_ACLI_CALLS.created" && -n "${FAKE_ACLI_LIST_AFTER_JSON:-}" ]]; then
    lagged="$(cat "$FAKE_ACLI_CALLS.lagged" 2>/dev/null || printf '0')"
    if [[ "$lagged" -lt "${FAKE_ACLI_LIST_LAG:-0}" ]]; then
      printf '%s\n' "$((lagged + 1))" > "$FAKE_ACLI_CALLS.lagged"
      printf '%s\n' "${FAKE_ACLI_LIST_LAG_JSON:-${FAKE_ACLI_LIST_JSON:-[]}}"
    else
      jq -c --slurpfile created "$FAKE_ACLI_CREATE_BODY" '
        ($created[0] | walk(if type == "object" and .type? == "text" and ((.text? // "") | test(":actor=")) then .text = "" else . end)) as $unmarked
        # Jira stores every mention with the display name and the access level added.
        | ($created[0] | walk(if type == "object" and .type? == "mention" then .attrs += {accessLevel: "", text: "＠Petr Example"} else . end)) as $enriched
        | walk(if type == "object" and .body? == "@created" then .body = $created[0]
               elif type == "object" and .body? == "@created-unmarked" then .body = $unmarked
               elif type == "object" and .body? == "@created-enriched" then .body = $enriched
               else . end)' <<<"$FAKE_ACLI_LIST_AFTER_JSON"
    fi
  else
    printf '%s\n' "${FAKE_ACLI_LIST_JSON:-[]}"
  fi
  exit 0
fi

if [[ "$1" == "jira" && "$2" == "workitem" && "$3" == "comment" && "$4" == "create" ]]; then
  while [[ $# -gt 0 ]]; do
    if [[ "$1" == "--body-file" ]]; then
      cp "$2" "$FAKE_ACLI_CREATE_BODY"
      touch "$FAKE_ACLI_CALLS.created"
      break
    fi
    shift
  done

  printf '%s\n' "$FAKE_ACLI_CREATE_JSON"
  exit "${FAKE_ACLI_CREATE_RC:-0}"
fi

if [[ "$1" == "jira" && "$2" == "workitem" && "$3" == "comment" && "$4" == "update" ]]; then
  if [[ "$FAKE_ACLI_UPDATE_OK" != "1" ]]; then
    exit 1
  fi

  printf '%s' "$(( $(cat "$FAKE_ACLI_CALLS.updates" 2>/dev/null || printf '0') + 1 ))" > "$FAKE_ACLI_CALLS.updates"

  while [[ $# -gt 0 ]]; do
    if [[ "$1" == "--id" ]]; then
      printf '%s' "$2" > "$FAKE_ACLI_CALLS.updated"
    fi
    if [[ "$1" == "--body-adf" ]]; then
      cp "$2" "$FAKE_ACLI_ADF"
      exit 0
    fi
    shift
  done
fi

if [[ "$1" == "jira" && "$2" == "workitem" && "$3" == "comment" && "$4" == "delete" ]]; then
  exit "${FAKE_ACLI_DELETE_RC:-0}"
fi

exit 1
BASH;

const JIRA_COMMENT_EXPECTED_ADF = <<<'JSON'
{
    "version": 1,
    "type": "doc",
    "content": [
        {
            "type": "heading",
            "attrs": {
                "level": 2
            },
            "content": [
                {
                    "type": "text",
                    "text": "What changed"
                }
            ]
        },
        {
            "type": "paragraph",
            "content": [
                {
                    "type": "text",
                    "text": "Problem:",
                    "marks": [
                        {
                            "type": "strong"
                        }
                    ]
                },
                {
                    "type": "text",
                    "text": " Jira displayed "
                },
                {
                    "type": "text",
                    "text": "h2.",
                    "marks": [
                        {
                            "type": "code"
                        }
                    ]
                },
                {
                    "type": "text",
                    "text": " as plain text."
                }
            ]
        },
        {
            "type": "bulletList",
            "content": [
                {
                    "type": "listItem",
                    "content": [
                        {
                            "type": "paragraph",
                            "content": [
                                {
                                    "type": "text",
                                    "text": "The "
                                },
                                {
                                    "type": "text",
                                    "text": "pull request",
                                    "marks": [
                                        {
                                            "type": "link",
                                            "attrs": {
                                                "href": "https://github.com/pekral/ai-olympus/pull/117"
                                            }
                                        }
                                    ]
                                },
                                {
                                    "type": "text",
                                    "text": " fixes "
                                },
                                {
                                    "type": "text",
                                    "text": "formatting",
                                    "marks": [
                                        {
                                            "type": "em"
                                        }
                                    ]
                                },
                                {
                                    "type": "text",
                                    "text": "."
                                }
                            ]
                        }
                    ]
                }
            ]
        },
        {
            "type": "orderedList",
            "content": [
                {
                    "type": "listItem",
                    "content": [
                        {
                            "type": "paragraph",
                            "content": [
                                {
                                    "type": "text",
                                    "text": "Verify the comment."
                                }
                            ]
                        }
                    ]
                }
            ]
        },
        {
            "type": "blockquote",
            "content": [
                {
                    "type": "paragraph",
                    "content": [
                        {
                            "type": "text",
                            "text": "The comment must render."
                        }
                    ]
                }
            ]
        },
        {
            "type": "codeBlock",
            "content": [
                {
                    "type": "text",
                    "text": "echo 'formatted';"
                }
            ],
            "attrs": {
                "language": "php"
            }
        },
        {
            "type": "rule"
        }
    ]
}
JSON;

/**
 * Jira Cloud hides `author.emailAddress` whenever the account or the instance
 * restricts e-mail visibility, so `$author === null` models the response shape
 * the publisher meets on most real instances.
 *
 * @return array{id: string, created: string, author: array<string, string>, body: array{content: array<int, array{text: string}>}}
 */
function jiraComment(string $id, string $created, ?string $author, string $text, ?string $accountId = null): array
{
    $authorField = $author === null ? ['displayName' => 'CR Bot'] : ['emailAddress' => $author];

    if ($accountId !== null) {
        $authorField['accountId'] = $accountId;
    }

    return ['id' => $id, 'created' => $created, 'author' => $authorField, 'body' => ['content' => [['text' => $text]]]];
}

/**
 * The marker the publisher writes into the comment body. It carries a digest of
 * the account e-mail, never the address itself.
 */
function jiraActorMarker(string $email): string
{
    return 'cr-comment:actor=' . substr(hash('sha256', $email), 0, 16);
}

function jiraCommentSystemPath(): string
{
    $systemPath = getenv('PATH');

    return $systemPath === false ? '/usr/bin:/bin' : $systemPath;
}

/**
 * @return array{adf: string, bin: string, calls: string, created: string, directory: string}
 */
function createJiraCommentPublisherFixture(): array
{
    $directory = sys_get_temp_dir() . '/ai-olympus-jira-comment-' . bin2hex(random_bytes(6));
    $bin = $directory . '/bin';
    $adf = $directory . '/comment.adf.json';
    $calls = $directory . '/calls';
    $created = $directory . '/created-comment.json';

    mkdir($bin, 0o700, recursive: true);
    file_put_contents($adf, '');
    file_put_contents($calls, '');
    file_put_contents($created, '');
    file_put_contents($bin . '/acli', JIRA_COMMENT_ACLI_SCRIPT);
    chmod($bin . '/acli', 0o700);

    return [
        'adf' => $adf,
        'bin' => $bin,
        'calls' => $calls,
        'created' => $created,
        'directory' => $directory,
    ];
}

/**
 * @param array{adf: string, bin: string, calls: string, created: string, directory: string} $fixture
 */
function removeJiraCommentPublisherFixture(array $fixture): void
{
    unlink($fixture['bin'] . '/acli');
    unlink($fixture['adf']);
    unlink($fixture['calls']);

    if (is_file($fixture['calls'] . '.created')) {
        unlink($fixture['calls'] . '.created');
    }

    if (is_file($fixture['calls'] . '.lagged')) {
        unlink($fixture['calls'] . '.lagged');
    }

    if (is_file($fixture['calls'] . '.updated')) {
        unlink($fixture['calls'] . '.updated');
    }

    if (is_file($fixture['calls'] . '.updates')) {
        unlink($fixture['calls'] . '.updates');
    }

    unlink($fixture['created']);
    rmdir($fixture['bin']);
    rmdir($fixture['directory']);
}

test('JIRA comments are published as rendered ADF instead of literal Wiki Markup, marked with the actor digest', function (): void {
    $packageDir = dirname(__DIR__, 3);
    $fixture = createJiraCommentPublisherFixture();
    $systemPath = jiraCommentSystemPath();
    $email = 'bot@example.com';
    $body = <<<'WIKI'
h2. What changed

*Problem:* Jira displayed {{h2.}} as plain text.

* The [pull request|https://github.com/pekral/ai-olympus/pull/117] fixes _formatting_.
# Verify the comment.

{quote}The comment must render.{quote}

{code:php}
echo 'formatted';
{code}

----
WIKI;
    $process = new Process([
        $packageDir . '/skills/code-review-jira/scripts/upsert-comment.sh',
        'TEAM-42',
        '-',
    ], $packageDir, [
        'AUDIT_TRAIL_FILE' => $fixture['directory'] . '/publication.audit',
        'AUDIT_TRAIL_ROLE' => 'publisher',
        'FAKE_ACLI_ADF' => $fixture['adf'],
        'FAKE_ACLI_CALLS' => $fixture['calls'],
        'FAKE_ACLI_CREATE_BODY' => $fixture['created'],
        'FAKE_ACLI_CREATE_JSON' => '{"id":"10001"}',
        'FAKE_ACLI_EMAIL' => $email,
        'FAKE_ACLI_LIST_JSON' => '{"comments":[]}',
        'FAKE_ACLI_UPDATE_OK' => '1',
        'PATH' => $fixture['bin'] . PATH_SEPARATOR . $systemPath,
    ], $body);

    try {
        $process->run();
        $adf = json_decode((string) file_get_contents($fixture['adf']), associative: true, flags: JSON_THROW_ON_ERROR);
        $calls = (string) file_get_contents($fixture['calls']);
        $created = json_decode((string) file_get_contents($fixture['created']), associative: true, flags: JSON_THROW_ON_ERROR);

        // Compared as decoded arrays, never as raw bytes: the marker is appended to the Wiki
        // Markup source before conversion, so the expected ADF gains one more content node,
        // and only the array shape — not the converter's own JSON formatting — is under test.
        $expected = json_decode(JIRA_COMMENT_EXPECTED_ADF, associative: true, flags: JSON_THROW_ON_ERROR);
        $expected['content'][] = [
            'content' => [
                [
                    'marks' => [['type' => 'em']],
                    // The marker also records the fingerprint of the six agent-written nodes, so the
                    // next rewrite can tell an operator-added node from an agent one.
                    'text' => jiraActorMarker($email) . ' lines=1bcbf1dc,6d93965b,feba81db,19618850,9373fcfc,49718f42',
                    'type' => 'text',
                ],
            ],
            'type' => 'paragraph',
        ];

        // toEqual(), never toBe(): the fixer is free to reorder the keys of the array literal
        // above, and a reordered PHP array is no longer `===` to the JSON-decoded one even
        // though both describe the exact same document.
        expect($process->getExitCode())->toBe(0)
            ->and($process->getOutput())->toContain('focusedCommentId=10001')
            ->and((string) file_get_contents($fixture['directory'] . '/publication.audit'))->toContain(
                '|external-write|',
                'focusedCommentId=10001|created (exit 0)',
            )
            ->and($calls)->toContain('comment create --key TEAM-42 --body-file')
            ->and($calls)->toContain('comment update --key TEAM-42 --id 10001 --body-adf')
            ->and($created)->toEqual($expected)
            ->and($adf)->toEqual($expected);
    } finally {
        if (is_file($fixture['directory'] . '/publication.audit')) {
            unlink($fixture['directory'] . '/publication.audit');
        }

        removeJiraCommentPublisherFixture($fixture);
    }
});

test('JIRA ADF publishing fails closed when create omits the new comment ID', function (): void {
    $packageDir = dirname(__DIR__, 3);
    $fixture = createJiraCommentPublisherFixture();
    $systemPath = jiraCommentSystemPath();
    $process = new Process([
        $packageDir . '/skills/code-review-jira/scripts/upsert-comment.sh',
        'TEAM-42',
        '-',
    ], $packageDir, [
        'FAKE_ACLI_ADF' => $fixture['adf'],
        'FAKE_ACLI_CALLS' => $fixture['calls'],
        'FAKE_ACLI_CREATE_BODY' => $fixture['created'],
        'FAKE_ACLI_CREATE_JSON' => '{}',
        'FAKE_ACLI_EMAIL' => 'bot@example.com',
        'FAKE_ACLI_LIST_JSON' => '{"comments":[]}',
        'FAKE_ACLI_UPDATE_OK' => '1',
        'PATH' => $fixture['bin'] . PATH_SEPARATOR . $systemPath,
    ], 'h2. Fallback');

    try {
        $process->run();
        $calls = (string) file_get_contents($fixture['calls']);

        // The before-create snapshot and the post-create re-read both call `workitem view`; neither
        // resolves an ID for the new comment here, so publication fails closed without an update.
        expect($process->getExitCode())->toBe(3)
            ->and($process->getErrorOutput())->toContain('ID is missing; ADF update aborted')
            ->and($calls)->not->toContain('comment update');
    } finally {
        removeJiraCommentPublisherFixture($fixture);
    }
});

test('JIRA publication fails when the newly created comment cannot receive ADF', function (): void {
    $packageDir = dirname(__DIR__, 3);
    $fixture = createJiraCommentPublisherFixture();
    $systemPath = jiraCommentSystemPath();
    $process = new Process([
        $packageDir . '/skills/code-review-jira/scripts/upsert-comment.sh',
        'TEAM-42',
        '-',
    ], $packageDir, [
        'FAKE_ACLI_ADF' => $fixture['adf'],
        'FAKE_ACLI_CALLS' => $fixture['calls'],
        'FAKE_ACLI_CREATE_BODY' => $fixture['created'],
        'FAKE_ACLI_CREATE_JSON' => '{"id":"10003"}',
        'FAKE_ACLI_EMAIL' => 'bot@example.com',
        'FAKE_ACLI_LIST_JSON' => '{"comments":[]}',
        'FAKE_ACLI_UPDATE_OK' => '0',
        'PATH' => $fixture['bin'] . PATH_SEPARATOR . $systemPath,
    ], 'h2. Must render');

    try {
        $process->run();

        expect($process->getExitCode())->toBe(3)
            ->and($process->getErrorOutput())->toContain('ADF update failed');
    } finally {
        removeJiraCommentPublisherFixture($fixture);
    }
});

test('the JIRA publisher exits 3 and publishes nothing when the account e-mail cannot be resolved (issue #156)', function (): void {
    $packageDir = dirname(__DIR__, 3);
    $fixture = createJiraCommentPublisherFixture();
    $systemPath = jiraCommentSystemPath();
    $process = new Process([
        $packageDir . '/skills/code-review-jira/scripts/upsert-comment.sh',
        'TEAM-42',
        '-',
    ], $packageDir, [
        'FAKE_ACLI_ADF' => $fixture['adf'],
        'FAKE_ACLI_CALLS' => $fixture['calls'],
        'FAKE_ACLI_CREATE_BODY' => $fixture['created'],
        'FAKE_ACLI_EMAIL' => '',
        'PATH' => $fixture['bin'] . PATH_SEPARATOR . $systemPath,
    ], 'h2. No resolvable identity');

    try {
        $process->run();
        $calls = (string) file_get_contents($fixture['calls']);

        expect($process->getExitCode())->toBe(3)
            ->and($process->getErrorOutput())->toContain('cannot derive the agent marker')
            ->and($calls)->not->toContain('comment create')
            ->and($calls)->not->toContain('comment update');
    } finally {
        removeJiraCommentPublisherFixture($fixture);
    }
});

test(
    'the JIRA publisher in agent-note mode also exits 3 and publishes nothing when the account e-mail cannot be resolved (issue #156)',
    function (): void {
        $packageDir = dirname(__DIR__, 3);
        $fixture = createJiraCommentPublisherFixture();
        $systemPath = jiraCommentSystemPath();
        $process = new Process([
            $packageDir . '/skills/code-review-jira/scripts/upsert-comment.sh',
            'TEAM-42',
            '-',
            'agent-note',
        ], $packageDir, [
            'FAKE_ACLI_ADF' => $fixture['adf'],
            'FAKE_ACLI_CALLS' => $fixture['calls'],
            'FAKE_ACLI_CREATE_BODY' => $fixture['created'],
            'FAKE_ACLI_EMAIL' => '',
            'PATH' => $fixture['bin'] . PATH_SEPARATOR . $systemPath,
        ], 'h2. No resolvable identity');

        try {
            $process->run();
            $calls = (string) file_get_contents($fixture['calls']);

            expect($process->getExitCode())->toBe(3)
                ->and($process->getErrorOutput())->toContain('cannot derive the agent marker')
                ->and($calls)->not->toContain('comment create')
                ->and($calls)->not->toContain('comment update');
        } finally {
            removeJiraCommentPublisherFixture($fixture);
        }
    },
);

test('agent-note mode never resolves the new comment ID to an older agent note when create omits the ID (issue #156)', function (): void {
    $packageDir = dirname(__DIR__, 3);
    $fixture = createJiraCommentPublisherFixture();
    $systemPath = jiraCommentSystemPath();
    $agentNoteMarker = 'agent-note:actor=' . substr(hash('sha256', 'bot@example.com'), 0, 16);
    $listJson = json_encode([
        'comments' => [
            jiraComment('9001', '2026-01-01T00:00:00.000+0000', 'bot@example.com', $agentNoteMarker),
        ],
    ], JSON_THROW_ON_ERROR);

    $process = new Process([
        $packageDir . '/skills/code-review-jira/scripts/upsert-comment.sh',
        'TEAM-42',
        '-',
        'agent-note',
    ], $packageDir, [
        'FAKE_ACLI_ADF' => $fixture['adf'],
        'FAKE_ACLI_CALLS' => $fixture['calls'],
        'FAKE_ACLI_CREATE_BODY' => $fixture['created'],
        // acli reports no ID from the create — the case the pre-create snapshot exists to guard.
        'FAKE_ACLI_CREATE_JSON' => '{}',
        'FAKE_ACLI_EMAIL' => 'bot@example.com',
        'FAKE_ACLI_LIST_JSON' => $listJson,
        'FAKE_ACLI_UPDATE_OK' => '1',
        'PATH' => $fixture['bin'] . PATH_SEPARATOR . $systemPath,
    ], 'h2. A second runbook note');

    try {
        $process->run();
        $calls = (string) file_get_contents($fixture['calls']);

        // The older note (9001) was in the before-create snapshot, so it never matches "absent
        // before the create" — it is neither the update target nor deleted on a failed update.
        expect($process->getExitCode())->toBe(3)
            ->and($process->getErrorOutput())->toContain('ID is missing; ADF update aborted')
            ->and($calls)->not->toContain('--id 9001');
    } finally {
        removeJiraCommentPublisherFixture($fixture);
    }
});

test(
    'the JIRA publisher chooses the decision marker only in the explicit relay mode',
    function (bool $relay): void {
        $packageDir = dirname(__DIR__, 3);
        $fixture = createJiraCommentPublisherFixture();
        $publisher = $packageDir . '/skills/code-review-jira/scripts/upsert-comment.sh';
        $command = $relay ? [$publisher, '--operator-decision', 'TEAM-42', '-'] : [$publisher, 'TEAM-42', '-', 'agent-note'];
        $namespace = $relay ? 'operator-decision' : 'agent-note';
        $process = new Process($command, $packageDir, [
            'FAKE_ACLI_ADF' => $fixture['adf'],
            'FAKE_ACLI_CALLS' => $fixture['calls'],
            'FAKE_ACLI_CREATE_BODY' => $fixture['created'],
            'FAKE_ACLI_CREATE_JSON' => '{}',
            'FAKE_ACLI_ACCOUNT_ID' => 'acc-1',
            'FAKE_ACLI_EMAIL' => 'bot@example.com',
            'FAKE_ACLI_LIST_AFTER_JSON' => '{"comments":[{"id":"10008","author":{"accountId":"acc-1"},"body":"@created"}]}',
            'FAKE_ACLI_LIST_JSON' => '{"comments":[]}',
            'FAKE_ACLI_SEARCH_JSON' => '{"issues":[{"fields":{"assignee":{"accountId":"acc-1"}}}]}',
            'FAKE_ACLI_UPDATE_OK' => '1',
            'PATH' => $fixture['bin'] . PATH_SEPARATOR . jiraCommentSystemPath(),
        ], 'Keep the header row.');

        try {
            $process->run();
            $body = (string) file_get_contents($fixture['created']);
            $digest = substr(hash('sha256', 'bot@example.com'), 0, 16);

            expect($process->getExitCode())->toBe(0)
                ->and($body)->toContain('Keep the header row.')
                ->and($body)->toContain($namespace . ':actor=' . $digest)
                ->and(substr_count($body, ':actor='))->toBe(1);
        } finally {
            removeJiraCommentPublisherFixture($fixture);
        }
    },
)->with([
    'explicit relay' => [true],
    'ordinary note' => [false],
]);

test('the JIRA publisher updates the comment already carrying this actor\'s marker', function (): void {
    $packageDir = dirname(__DIR__, 3);
    $fixture = createJiraCommentPublisherFixture();
    $systemPath = jiraCommentSystemPath();
    $listJson = json_encode([
        jiraComment('9001', '2026-01-01T00:00:00.000+0000', 'other@example.com', 'someone else'),
        jiraComment('9002', '2026-01-02T00:00:00.000+0000', 'bot@example.com', jiraActorMarker('bot@example.com')),
        jiraComment('9003', '2026-01-03T00:00:00.000+0000', 'other@example.com', jiraActorMarker('other@example.com')),
    ], JSON_THROW_ON_ERROR);

    $process = new Process([
        $packageDir . '/skills/code-review-jira/scripts/upsert-comment.sh',
        'TEAM-42',
        '-',
    ], $packageDir, [
        'FAKE_ACLI_ADF' => $fixture['adf'],
        'FAKE_ACLI_CALLS' => $fixture['calls'],
        'FAKE_ACLI_CREATE_BODY' => $fixture['created'],
        'FAKE_ACLI_CREATE_JSON' => '{"id":"10001"}',
        'FAKE_ACLI_EMAIL' => 'bot@example.com',
        'FAKE_ACLI_LIST_JSON' => $listJson,
        'FAKE_ACLI_UPDATE_OK' => '1',
        'PATH' => $fixture['bin'] . PATH_SEPARATOR . $systemPath,
    ], 'h2. Round two');

    try {
        $process->run();
        $calls = (string) file_get_contents($fixture['calls']);
        $adf = (string) file_get_contents($fixture['adf']);

        expect($process->getExitCode())->toBe(0)
            // The existing comment is updated in place; no second comment is created.
            ->and($calls)->toContain('workitem view TEAM-42 --fields comment --json')
            ->and($calls)->toContain('comment update --key TEAM-42 --id 9002 --body-adf')
            ->and($calls)->not->toContain('comment create')
            ->and($calls)->not->toContain('comment delete')
            ->and($process->getErrorOutput())->toContain('action=updated id=9002')
            ->and($process->getOutput())->toContain('focusedCommentId=9002')
            // The marker travels in the published ADF, so the next run finds this comment again.
            ->and($adf)->toContain(jiraActorMarker('bot@example.com'));
    } finally {
        removeJiraCommentPublisherFixture($fixture);
    }
});

test('a newer comment from another author carrying this account\'s marker is never the update target', function (): void {
    $packageDir = dirname(__DIR__, 3);
    $fixture = createJiraCommentPublisherFixture();
    $systemPath = jiraCommentSystemPath();
    // The JIRA marker is a visible line anyone can copy into their own comment.
    // Matching on the marker alone would make the newer foreign comment the
    // target and overwrite a stranger's content.
    $listJson = json_encode([
        jiraComment('9101', '2026-03-01T00:00:00.000+0000', 'bot@example.com', 'round one _' . jiraActorMarker('bot@example.com') . '_'),
        jiraComment('9102', '2026-03-02T00:00:00.000+0000', 'impostor@example.com', 'quoting _' . jiraActorMarker('bot@example.com') . '_ back at you'),
    ], JSON_THROW_ON_ERROR);

    $process = new Process([
        $packageDir . '/skills/code-review-jira/scripts/upsert-comment.sh',
        'TEAM-42',
        '-',
    ], $packageDir, [
        'FAKE_ACLI_ADF' => $fixture['adf'],
        'FAKE_ACLI_CALLS' => $fixture['calls'],
        'FAKE_ACLI_CREATE_BODY' => $fixture['created'],
        'FAKE_ACLI_CREATE_JSON' => '{"id":"10011"}',
        'FAKE_ACLI_EMAIL' => 'bot@example.com',
        'FAKE_ACLI_LIST_JSON' => $listJson,
        'FAKE_ACLI_UPDATE_OK' => '1',
        'PATH' => $fixture['bin'] . PATH_SEPARATOR . $systemPath,
    ], 'h2. Round two');

    try {
        $process->run();
        $calls = (string) file_get_contents($fixture['calls']);

        expect($process->getExitCode())->toBe(0)
            // This account's own older comment is the match.
            ->and($calls)->toContain('comment update --key TEAM-42 --id 9101 --body-adf')
            // The impostor's newer comment is never touched.
            ->and($calls)->not->toContain('--id 9102')
            ->and($process->getErrorOutput())->toContain('action=updated id=9101');
    } finally {
        removeJiraCommentPublisherFixture($fixture);
    }
});

test('a failed ADF update on an existing JIRA comment never deletes it', function (): void {
    $packageDir = dirname(__DIR__, 3);
    $fixture = createJiraCommentPublisherFixture();
    $systemPath = jiraCommentSystemPath();
    // The delete branch exists to clean up a comment *this run* created. A
    // comment an earlier run published must survive a failed update untouched.
    $listJson = json_encode([
        jiraComment('9201', '2026-04-01T00:00:00.000+0000', 'bot@example.com', 'round one _' . jiraActorMarker('bot@example.com') . '_'),
    ], JSON_THROW_ON_ERROR);

    $process = new Process([
        $packageDir . '/skills/code-review-jira/scripts/upsert-comment.sh',
        'TEAM-42',
        '-',
    ], $packageDir, [
        'FAKE_ACLI_ADF' => $fixture['adf'],
        'FAKE_ACLI_CALLS' => $fixture['calls'],
        'FAKE_ACLI_CREATE_BODY' => $fixture['created'],
        'FAKE_ACLI_CREATE_JSON' => '{"id":"10013"}',
        'FAKE_ACLI_EMAIL' => 'bot@example.com',
        'FAKE_ACLI_LIST_JSON' => $listJson,
        'FAKE_ACLI_UPDATE_OK' => '0',
        'PATH' => $fixture['bin'] . PATH_SEPARATOR . $systemPath,
    ], 'h2. Round two');

    try {
        $process->run();
        $calls = (string) file_get_contents($fixture['calls']);

        expect($process->getExitCode())->toBe(3)
            ->and($calls)->toContain('comment update --key TEAM-42 --id 9201 --body-adf')
            // The existing comment is left in place, not deleted.
            ->and($calls)->not->toContain('comment delete')
            ->and($process->getErrorOutput())->toContain('ADF update failed on TEAM-42 comment 9201')
            ->and($process->getErrorOutput())->toContain('the existing comment was left unchanged');
    } finally {
        removeJiraCommentPublisherFixture($fixture);
    }
});

test('the JIRA publisher creates a marked comment when no marker-carrying comment exists', function (): void {
    $packageDir = dirname(__DIR__, 3);
    $fixture = createJiraCommentPublisherFixture();
    $systemPath = jiraCommentSystemPath();
    $listJson = json_encode([
        'comments' => [
            jiraComment('9001', '2026-01-01T00:00:00.000+0000', 'other@example.com', jiraActorMarker('other@example.com')),
        ],
    ], JSON_THROW_ON_ERROR);

    $process = new Process([
        $packageDir . '/skills/code-review-jira/scripts/upsert-comment.sh',
        'TEAM-42',
        '-',
    ], $packageDir, [
        'FAKE_ACLI_ADF' => $fixture['adf'],
        'FAKE_ACLI_CALLS' => $fixture['calls'],
        'FAKE_ACLI_CREATE_BODY' => $fixture['created'],
        'FAKE_ACLI_CREATE_JSON' => '{"id":"10007"}',
        'FAKE_ACLI_EMAIL' => 'bot@example.com',
        'FAKE_ACLI_LIST_JSON' => $listJson,
        'FAKE_ACLI_UPDATE_OK' => '1',
        'PATH' => $fixture['bin'] . PATH_SEPARATOR . $systemPath,
    ], 'h2. Round one');

    try {
        $process->run();
        $calls = (string) file_get_contents($fixture['calls']);
        $created = (string) file_get_contents($fixture['created']);

        expect($process->getExitCode())->toBe(0)
            // Another actor's marker is never a match, so this run creates its own comment.
            ->and($calls)->toContain('workitem view TEAM-42 --fields comment --json')
            ->and($calls)->toContain('comment create --key TEAM-42 --body-file')
            ->and($calls)->toContain('comment update --key TEAM-42 --id 10007 --body-adf')
            ->and($process->getErrorOutput())->toContain('action=created id=10007')
            ->and($created)->toContain(jiraActorMarker('bot@example.com'));
    } finally {
        removeJiraCommentPublisherFixture($fixture);
    }
});

test('the JIRA publisher writes the marker into the collapsed marker block of a source that carries the slot', function (): void {
    $packageDir = dirname(__DIR__, 3);
    $fixture = createJiraCommentPublisherFixture();
    $body = "It cannot be deployed yet.\n\n{expand:Findings from the code review}\n* One finding.\n{expand}\n\n----\n\n_Generated._\n\n"
        . "{expand:Technical marker for AI agents}\n{agent-marker}\n{expand}";
    $process = new Process([$packageDir . '/skills/code-review-jira/scripts/upsert-comment.sh', '--create', 'TEAM-42', '-'], $packageDir, [
        'FAKE_ACLI_ADF' => $fixture['adf'],
        'FAKE_ACLI_CALLS' => $fixture['calls'],
        'FAKE_ACLI_CREATE_BODY' => $fixture['created'],
        'FAKE_ACLI_CREATE_JSON' => '{"id":"10008"}',
        'FAKE_ACLI_EMAIL' => 'bot@example.com',
        'FAKE_ACLI_LIST_JSON' => '{"comments":[]}',
        'FAKE_ACLI_UPDATE_OK' => '1',
        'PATH' => $fixture['bin'] . PATH_SEPARATOR . jiraCommentSystemPath(),
    ], $body);

    try {
        $process->run();
        /** @var array{content: list<array<string, mixed>>} $adf */
        $adf = json_decode((string) file_get_contents($fixture['adf']), associative: true, flags: JSON_THROW_ON_ERROR);
        $marked = array_values(array_filter(
            $adf['content'],
            static fn (array $node): bool => str_contains(json_encode($node, JSON_THROW_ON_ERROR), jiraActorMarker('bot@example.com')),
        ));

        expect($process->getExitCode())->toBe(0)
            ->and($marked)->toHaveCount(1)
            ->and($marked[0]['type'] ?? null)->toBe('expand')
            ->and($marked[0]['attrs'] ?? null)->toBe(['title' => 'Technical marker for AI agents'])
            ->and(array_slice($adf['content'], -1))->toBe($marked)
            ->and(json_encode($adf, JSON_THROW_ON_ERROR))->not->toContain('{agent-marker}');
    } finally {
        removeJiraCommentPublisherFixture($fixture);
    }
});

test('the JIRA publisher finds and updates its own comment whose marker sits in a collapsed block', function (): void {
    $packageDir = dirname(__DIR__, 3);
    $fixture = createJiraCommentPublisherFixture();
    $listJson = json_encode(['comments' => [
        [
            'id' => '9002',
            'created' => '2026-01-01T00:00:00.000+0000',
            'author' => ['emailAddress' => 'bot@example.com'],
            'body' => ['type' => 'doc', 'version' => 1, 'content' => [
                ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Verdict.']]],
                ['type' => 'expand', 'attrs' => ['title' => 'Technical marker for AI agents'], 'content' => [
                    ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => jiraActorMarker('bot@example.com') . ' lines=']]],
                ],
                ],
            ],
            ],
        ],
    ],
    ], JSON_THROW_ON_ERROR);
    $process = new Process([$packageDir . '/skills/code-review-jira/scripts/upsert-comment.sh', 'TEAM-42', '-'], $packageDir, [
        'FAKE_ACLI_ADF' => $fixture['adf'],
        'FAKE_ACLI_CALLS' => $fixture['calls'],
        'FAKE_ACLI_CREATE_BODY' => $fixture['created'],
        'FAKE_ACLI_CREATE_JSON' => '{"id":"10009"}',
        'FAKE_ACLI_EMAIL' => 'bot@example.com',
        'FAKE_ACLI_LIST_JSON' => $listJson,
        'FAKE_ACLI_UPDATE_OK' => '1',
        'PATH' => $fixture['bin'] . PATH_SEPARATOR . jiraCommentSystemPath(),
    ], "Verdict.\n\n{expand:Technical marker for AI agents}\n{agent-marker}\n{expand}");

    try {
        $process->run();
        $calls = (string) file_get_contents($fixture['calls']);

        expect($process->getExitCode())->toBe(0)
            ->and($calls)->toContain('comment update --key TEAM-42 --id 9002 --body-adf')
            ->and($calls)->not->toContain('comment create')
            ->and($process->getErrorOutput())->toContain('action=updated id=9002')
            ->and($process->getErrorOutput())->toContain('carried_lines=0');
    } finally {
        removeJiraCommentPublisherFixture($fixture);
    }
});

test('a failed JIRA comment lookup publishes nothing instead of risking a duplicate', function (): void {
    $packageDir = dirname(__DIR__, 3);
    $fixture = createJiraCommentPublisherFixture();
    $systemPath = jiraCommentSystemPath();

    $process = new Process([
        $packageDir . '/skills/code-review-jira/scripts/upsert-comment.sh',
        'TEAM-42',
        '-',
    ], $packageDir, [
        'FAKE_ACLI_ADF' => $fixture['adf'],
        'FAKE_ACLI_CALLS' => $fixture['calls'],
        'FAKE_ACLI_CREATE_BODY' => $fixture['created'],
        'FAKE_ACLI_CREATE_JSON' => '{"id":"10009"}',
        'FAKE_ACLI_EMAIL' => 'bot@example.com',
        'FAKE_ACLI_LIST_OK' => '0',
        'FAKE_ACLI_UPDATE_OK' => '1',
        'PATH' => $fixture['bin'] . PATH_SEPARATOR . $systemPath,
    ], 'h2. Lookup down');

    try {
        $process->run();
        $calls = (string) file_get_contents($fixture['calls']);

        expect($process->getExitCode())->toBe(3)
            ->and($process->getErrorOutput())->toContain('comment lookup failed on TEAM-42, nothing was published')
            ->and($process->getErrorOutput())->not->toContain('action=created')
            ->and($process->getOutput())->toBe('')
            ->and($calls)->not->toContain('comment create')
            ->and($calls)->not->toContain('comment update');
    } finally {
        removeJiraCommentPublisherFixture($fixture);
    }
});

test('the JIRA publisher refuses to duplicate a marked comment whose author it cannot verify', function (): void {
    $packageDir = dirname(__DIR__, 3);
    $fixture = createJiraCommentPublisherFixture();
    $systemPath = jiraCommentSystemPath();
    // Jira Cloud omits `author.emailAddress` whenever e-mail visibility is
    // restricted, and no account ID resolves here. The marked comment may be this
    // actor's own, so a create could duplicate it and an update could overwrite a
    // stranger's: the publisher does neither.
    $listJson = json_encode([
        jiraComment('9301', '2026-05-01T00:00:00.000+0000', author: null, text: 'round one _' . jiraActorMarker('bot@example.com') . '_'),
    ], JSON_THROW_ON_ERROR);

    $process = new Process([
        $packageDir . '/skills/code-review-jira/scripts/upsert-comment.sh',
        'TEAM-42',
        '-',
    ], $packageDir, [
        'FAKE_ACLI_ADF' => $fixture['adf'],
        'FAKE_ACLI_CALLS' => $fixture['calls'],
        'FAKE_ACLI_CREATE_BODY' => $fixture['created'],
        'FAKE_ACLI_CREATE_JSON' => '{"id":"10021"}',
        'FAKE_ACLI_EMAIL' => 'bot@example.com',
        'FAKE_ACLI_LIST_JSON' => $listJson,
        'FAKE_ACLI_UPDATE_OK' => '1',
        'PATH' => $fixture['bin'] . PATH_SEPARATOR . $systemPath,
    ], 'h2. Round two');

    try {
        $process->run();
        $calls = (string) file_get_contents($fixture['calls']);

        expect($process->getExitCode())->toBe(3)
            ->and($process->getErrorOutput())->toContain('refusing to create a duplicate — comment 9301 on TEAM-42 carries this actor\'s marker')
            ->and($process->getErrorOutput())->toContain('author identity could not be verified from the acli response')
            ->and($calls)->not->toContain('comment create')
            // The unverifiable comment is never claimed as this actor's own.
            ->and($calls)->not->toContain('--id 9301');
    } finally {
        removeJiraCommentPublisherFixture($fixture);
    }
});

test('the published JIRA comment body carries the actor digest instead of the account e-mail', function (): void {
    $packageDir = dirname(__DIR__, 3);
    $fixture = createJiraCommentPublisherFixture();
    $systemPath = jiraCommentSystemPath();
    // The marker is visible text every reader with browse permission sees, so it
    // must not carry the address Jira itself hides from its API responses.
    $process = new Process([
        $packageDir . '/skills/code-review-jira/scripts/upsert-comment.sh',
        'TEAM-42',
        '-',
    ], $packageDir, [
        'FAKE_ACLI_ADF' => $fixture['adf'],
        'FAKE_ACLI_CALLS' => $fixture['calls'],
        'FAKE_ACLI_CREATE_BODY' => $fixture['created'],
        'FAKE_ACLI_CREATE_JSON' => '{"id":"10023"}',
        'FAKE_ACLI_EMAIL' => 'bot@example.com',
        'FAKE_ACLI_LIST_JSON' => '[]',
        'FAKE_ACLI_UPDATE_OK' => '1',
        'PATH' => $fixture['bin'] . PATH_SEPARATOR . $systemPath,
    ], 'h2. Round one');

    try {
        $process->run();
        $created = (string) file_get_contents($fixture['created']);
        $adf = (string) file_get_contents($fixture['adf']);

        expect($process->getExitCode())->toBe(0)
            ->and($created)->toContain(jiraActorMarker('bot@example.com'))
            ->and($adf)->toContain(jiraActorMarker('bot@example.com'))
            // The source body carries no `@`, so neither published document may.
            ->and($created)->not->toContain('@')
            ->and($adf)->not->toContain('@');
    } finally {
        removeJiraCommentPublisherFixture($fixture);
    }
});

test('the JIRA publisher resolves the new comment ID from the re-read issue when create omits it', function (): void {
    $packageDir = dirname(__DIR__, 3);
    $fixture = createJiraCommentPublisherFixture();
    $systemPath = jiraCommentSystemPath();
    $marker = jiraActorMarker('bot@example.com');
    // acli 1.3.x: `comment create --json` reports a per-work-item status and no comment ID, and the
    // issue view carries each comment's author as an object and its body as ADF.
    $before = json_encode(['fields' => ['comment' => ['comments' => [
        jiraComment('9001', '2026-01-01T00:00:00.000+0000', 'other@example.com', 'someone else'),
    ],
    ],
    ],
    ], JSON_THROW_ON_ERROR);
    $after = json_encode(['fields' => ['comment' => ['comments' => [
        jiraComment('9001', '2026-01-01T00:00:00.000+0000', 'other@example.com', 'someone else'),
        jiraComment('9004', '2026-01-02T00:00:00.000+0000', 'other@example.com', $marker),
        jiraCreatedComment('9005'),
    ],
    ],
    ],
    ], JSON_THROW_ON_ERROR);

    $process = new Process([
        $packageDir . '/skills/code-review-jira/scripts/upsert-comment.sh',
        'TEAM-42',
        '-',
    ], $packageDir, [
        'FAKE_ACLI_ADF' => $fixture['adf'],
        'FAKE_ACLI_CALLS' => $fixture['calls'],
        'FAKE_ACLI_CREATE_BODY' => $fixture['created'],
        'FAKE_ACLI_CREATE_JSON' => '{"results":[{"key":"TEAM-42","status":"success"}]}',
        'FAKE_ACLI_EMAIL' => 'bot@example.com',
        'FAKE_ACLI_LIST_AFTER_JSON' => $after,
        'FAKE_ACLI_LIST_JSON' => $before,
        'FAKE_ACLI_UPDATE_OK' => '1',
        'PATH' => $fixture['bin'] . PATH_SEPARATOR . $systemPath,
    ], 'h2. Hotovo');

    try {
        $process->run();
        $calls = (string) file_get_contents($fixture['calls']);

        expect($process->getExitCode())->toBe(0)
            ->and($calls)->toContain('comment update --key TEAM-42 --id 9005 --body-adf')
            ->and($calls)->not->toContain('comment delete')
            ->and($process->getErrorOutput())->toContain('action=created id=9005')
            ->and($process->getOutput())->toContain('focusedCommentId=9005');
    } finally {
        removeJiraCommentPublisherFixture($fixture);
    }
});

test('the JIRA publisher resolves the new comment ID when the first re-read after create does not show it yet', function (): void {
    $packageDir = dirname(__DIR__, 3);
    $fixture = createJiraCommentPublisherFixture();
    $systemPath = jiraCommentSystemPath();
    $before = json_encode(['fields' => ['comment' => ['comments' => [
        jiraComment('9001', '2026-01-01T00:00:00.000+0000', 'other@example.com', 'someone else'),
    ],
    ],
    ],
    ], JSON_THROW_ON_ERROR);
    $after = json_encode(['fields' => ['comment' => ['comments' => [
        jiraComment('9001', '2026-01-01T00:00:00.000+0000', 'other@example.com', 'someone else'),
        jiraCreatedComment('9005'),
    ],
    ],
    ],
    ], JSON_THROW_ON_ERROR);

    $process = new Process([
        $packageDir . '/skills/code-review-jira/scripts/upsert-comment.sh',
        'TEAM-42',
        '-',
    ], $packageDir, [
        'FAKE_ACLI_ADF' => $fixture['adf'],
        'FAKE_ACLI_CALLS' => $fixture['calls'],
        'FAKE_ACLI_CREATE_BODY' => $fixture['created'],
        'FAKE_ACLI_CREATE_JSON' => '{"results":[{"key":"TEAM-42","status":"success"}]}',
        'FAKE_ACLI_EMAIL' => 'bot@example.com',
        'FAKE_ACLI_LIST_AFTER_JSON' => $after,
        'FAKE_ACLI_LIST_JSON' => $before,
        // Jira Cloud can answer the first read after a create without the new comment.
        'FAKE_ACLI_LIST_LAG' => '1',
        'FAKE_ACLI_UPDATE_OK' => '1',
        'PATH' => $fixture['bin'] . PATH_SEPARATOR . $systemPath,
    ], 'h2. Hotovo');

    try {
        $process->run();
        $calls = (string) file_get_contents($fixture['calls']);

        expect($process->getExitCode())->toBe(0)
            ->and($calls)->toContain('comment update --key TEAM-42 --id 9005 --body-adf')
            ->and(substr_count($calls, 'comment create'))->toBe(1)
            ->and($process->getErrorOutput())->toContain('action=created id=9005');
    } finally {
        removeJiraCommentPublisherFixture($fixture);
    }
});

test('the JIRA publisher treats a display-name author as unverifiable and creates no duplicate', function (): void {
    $packageDir = dirname(__DIR__, 3);
    $fixture = createJiraCommentPublisherFixture();
    $systemPath = jiraCommentSystemPath();
    $listJson = json_encode([
        ['id' => '9002', 'author' => 'CR Bot', 'body' => jiraActorMarker('bot@example.com')],
    ], JSON_THROW_ON_ERROR);

    $process = new Process([
        $packageDir . '/skills/code-review-jira/scripts/upsert-comment.sh',
        'TEAM-42',
        '-',
    ], $packageDir, [
        'FAKE_ACLI_ADF' => $fixture['adf'],
        'FAKE_ACLI_CALLS' => $fixture['calls'],
        'FAKE_ACLI_CREATE_BODY' => $fixture['created'],
        'FAKE_ACLI_CREATE_JSON' => '{"id":"10007"}',
        'FAKE_ACLI_EMAIL' => 'bot@example.com',
        'FAKE_ACLI_LIST_JSON' => $listJson,
        'FAKE_ACLI_UPDATE_OK' => '1',
        'PATH' => $fixture['bin'] . PATH_SEPARATOR . $systemPath,
    ], 'h2. Round two');

    try {
        $process->run();
        $calls = (string) file_get_contents($fixture['calls']);

        expect($process->getExitCode())->toBe(3)
            ->and($calls)->not->toContain('--id 9002')
            ->and($calls)->not->toContain('comment create')
            ->and($process->getErrorOutput())->toContain('author identity could not be verified');
    } finally {
        removeJiraCommentPublisherFixture($fixture);
    }
});

test('the JIRA publisher updates its own comment through the account ID when the acli response hides the e-mail', function (): void {
    $packageDir = dirname(__DIR__, 3);
    $fixture = createJiraCommentPublisherFixture();
    $systemPath = jiraCommentSystemPath();
    $marker = jiraActorMarker('bot@example.com');
    $listJson = json_encode([
        jiraComment('9401', '2026-06-01T00:00:00.000+0000', author: null, text: 'round one _' . $marker . '_', accountId: 'acc-bot'),
        jiraComment('9402', '2026-06-02T00:00:00.000+0000', author: null, text: 'copied _' . $marker . '_', accountId: 'acc-stranger'),
    ], JSON_THROW_ON_ERROR);
    $searchJson = json_encode([['fields' => ['assignee' => ['accountId' => 'acc-bot']]]], JSON_THROW_ON_ERROR);

    $process = new Process([
        $packageDir . '/skills/code-review-jira/scripts/upsert-comment.sh',
        'TEAM-42',
        '-',
    ], $packageDir, [
        'FAKE_ACLI_ADF' => $fixture['adf'],
        'FAKE_ACLI_CALLS' => $fixture['calls'],
        'FAKE_ACLI_CREATE_BODY' => $fixture['created'],
        'FAKE_ACLI_CREATE_JSON' => '{"id":"10031"}',
        'FAKE_ACLI_EMAIL' => 'bot@example.com',
        'FAKE_ACLI_LIST_JSON' => $listJson,
        'FAKE_ACLI_SEARCH_JSON' => $searchJson,
        'FAKE_ACLI_UPDATE_OK' => '1',
        'PATH' => $fixture['bin'] . PATH_SEPARATOR . $systemPath,
    ], 'h2. Round two');

    try {
        $process->run();
        $calls = (string) file_get_contents($fixture['calls']);

        expect($process->getExitCode())->toBe(0)
            ->and($calls)->toContain('comment update --key TEAM-42 --id 9401 --body-adf')
            // The newer copy under another account ID is never the update target.
            ->and($calls)->not->toContain('--id 9402')
            ->and($calls)->not->toContain('comment create')
            ->and($process->getErrorOutput())->toContain('action=updated id=9401');
    } finally {
        removeJiraCommentPublisherFixture($fixture);
    }
});

test('a rerun after a create whose ID was missing updates that comment instead of duplicating it', function (): void {
    $packageDir = dirname(__DIR__, 3);
    $fixture = createJiraCommentPublisherFixture();
    $systemPath = jiraCommentSystemPath();
    $marker = jiraActorMarker('bot@example.com');
    // The comment an earlier run created and could not resolve the ID of is the
    // exact shape acli 1.3.x left behind on a failed publish.
    $listJson = json_encode(['fields' => ['comment' => ['comments' => [
        jiraComment('9501', '2026-07-01T00:00:00.000+0000', 'bot@example.com', 'first attempt _' . $marker . '_', accountId: 'acc-bot'),
    ],
    ],
    ],
    ], JSON_THROW_ON_ERROR);

    $process = new Process([
        $packageDir . '/skills/code-review-jira/scripts/upsert-comment.sh',
        'TEAM-42',
        '-',
    ], $packageDir, [
        'FAKE_ACLI_ADF' => $fixture['adf'],
        'FAKE_ACLI_CALLS' => $fixture['calls'],
        'FAKE_ACLI_CREATE_BODY' => $fixture['created'],
        'FAKE_ACLI_CREATE_JSON' => '{"results":[{"key":"TEAM-42","status":"success"}]}',
        'FAKE_ACLI_EMAIL' => 'bot@example.com',
        'FAKE_ACLI_LIST_JSON' => $listJson,
        'FAKE_ACLI_UPDATE_OK' => '1',
        'PATH' => $fixture['bin'] . PATH_SEPARATOR . $systemPath,
    ], 'h2. Retry');

    try {
        $process->run();
        $calls = (string) file_get_contents($fixture['calls']);

        expect($process->getExitCode())->toBe(0)
            ->and($calls)->toContain('comment update --key TEAM-42 --id 9501 --body-adf')
            ->and($calls)->not->toContain('comment create')
            ->and($process->getErrorOutput())->toContain('action=updated id=9501');
    } finally {
        removeJiraCommentPublisherFixture($fixture);
    }
});

test('agent-note mode always creates a fresh comment, even one carrying its own marker already exists (issue #156)', function (): void {
    $packageDir = dirname(__DIR__, 3);
    $fixture = createJiraCommentPublisherFixture();
    $systemPath = jiraCommentSystemPath();
    $agentNoteMarker = 'agent-note:actor=' . substr(hash('sha256', 'bot@example.com'), 0, 16);
    $listJson = json_encode([
        'comments' => [
            jiraComment('9001', '2026-01-01T00:00:00.000+0000', 'bot@example.com', $agentNoteMarker),
        ],
    ], JSON_THROW_ON_ERROR);

    $process = new Process([
        $packageDir . '/skills/code-review-jira/scripts/upsert-comment.sh',
        'TEAM-42',
        '-',
        'agent-note',
    ], $packageDir, [
        'FAKE_ACLI_ADF' => $fixture['adf'],
        'FAKE_ACLI_CALLS' => $fixture['calls'],
        'FAKE_ACLI_CREATE_BODY' => $fixture['created'],
        'FAKE_ACLI_CREATE_JSON' => '{"id":"10099"}',
        'FAKE_ACLI_EMAIL' => 'bot@example.com',
        'FAKE_ACLI_LIST_JSON' => $listJson,
        'FAKE_ACLI_UPDATE_OK' => '1',
        'PATH' => $fixture['bin'] . PATH_SEPARATOR . $systemPath,
    ], 'h2. A runbook the operator asked for');

    try {
        $process->run();
        $calls = (string) file_get_contents($fixture['calls']);
        $created = (string) file_get_contents($fixture['created']);

        expect($process->getExitCode())->toBe(0)
            // The before-create snapshot still reads the existing comments (issue #156), but
            // agent-note mode never matches against it, so the existing note (9001) is never the
            // update target: creation proceeds and the new comment id (10099) is used instead.
            ->and($calls)->toContain('workitem view TEAM-42 --fields comment --json')
            ->and($calls)->not->toContain('--id 9001')
            ->and($calls)->toContain('comment create --key TEAM-42 --body-file')
            ->and($calls)->toContain('comment update --key TEAM-42 --id 10099 --body-adf')
            ->and($process->getErrorOutput())->toContain('action=created id=10099')
            ->and($created)->toContain($agentNoteMarker);
    } finally {
        removeJiraCommentPublisherFixture($fixture);
    }
});

test('a named MARKER_KEY updates its own comment and never the cr-comment of the same actor', function (): void {
    $packageDir = dirname(__DIR__, 3);
    $fixture = createJiraCommentPublisherFixture();
    $systemPath = jiraCommentSystemPath();
    $digest = substr(hash('sha256', 'bot@example.com'), 0, 16);
    $listJson = json_encode([
        'comments' => [
            jiraComment('9501', '2026-01-01T00:00:00.000+0000', 'bot@example.com', 'support-analysis:actor=' . $digest),
            jiraComment('9502', '2026-01-02T00:00:00.000+0000', 'bot@example.com', jiraActorMarker('bot@example.com')),
        ],
    ], JSON_THROW_ON_ERROR);

    $process = new Process([
        $packageDir . '/skills/code-review-jira/scripts/upsert-comment.sh',
        'TEAM-42',
        '-',
        'support-analysis',
    ], $packageDir, [
        'FAKE_ACLI_ADF' => $fixture['adf'],
        'FAKE_ACLI_CALLS' => $fixture['calls'],
        'FAKE_ACLI_CREATE_BODY' => $fixture['created'],
        'FAKE_ACLI_EMAIL' => 'bot@example.com',
        'FAKE_ACLI_LIST_JSON' => $listJson,
        'FAKE_ACLI_UPDATE_OK' => '1',
        'PATH' => $fixture['bin'] . PATH_SEPARATOR . $systemPath,
    ], 'h2. Round two');

    try {
        $process->run();
        $calls = (string) file_get_contents($fixture['calls']);
        $adf = (string) file_get_contents($fixture['adf']);

        expect($process->getExitCode())->toBe(0)
            ->and($calls)->toContain('comment update --key TEAM-42 --id 9501 --body-adf')
            ->and($calls)->not->toContain('--id 9502')
            ->and($calls)->not->toContain('comment create')
            ->and($process->getErrorOutput())->toContain('action=updated id=9501')
            ->and($adf)->toContain('support-analysis:actor=' . $digest);
    } finally {
        removeJiraCommentPublisherFixture($fixture);
    }
});

test('a namespace that ends another namespace never matches its marker', function (): void {
    $packageDir = dirname(__DIR__, 3);
    $fixture = createJiraCommentPublisherFixture();
    $systemPath = jiraCommentSystemPath();
    $listJson = json_encode([
        'comments' => [
            jiraComment('9601', '2026-01-01T00:00:00.000+0000', 'bot@example.com', jiraActorMarker('bot@example.com')),
        ],
    ], JSON_THROW_ON_ERROR);

    $process = new Process([
        $packageDir . '/skills/code-review-jira/scripts/upsert-comment.sh',
        'TEAM-42',
        '-',
        'comment',
    ], $packageDir, [
        'FAKE_ACLI_ADF' => $fixture['adf'],
        'FAKE_ACLI_CALLS' => $fixture['calls'],
        'FAKE_ACLI_CREATE_BODY' => $fixture['created'],
        'FAKE_ACLI_EMAIL' => 'bot@example.com',
        'FAKE_ACLI_LIST_JSON' => $listJson,
        'FAKE_ACLI_UPDATE_OK' => '1',
        'PATH' => $fixture['bin'] . PATH_SEPARATOR . $systemPath,
    ], 'h2. Note');

    try {
        $process->run();
        $calls = (string) file_get_contents($fixture['calls']);

        expect($calls)->toContain('comment create')
            ->and($calls)->not->toContain('--id 9601');
    } finally {
        removeJiraCommentPublisherFixture($fixture);
    }
});

test('a MARKER_KEY outside the namespace shape is refused before any JIRA call', function (): void {
    $packageDir = dirname(__DIR__, 3);
    $fixture = createJiraCommentPublisherFixture();
    $systemPath = jiraCommentSystemPath();

    $process = new Process([
        $packageDir . '/skills/code-review-jira/scripts/upsert-comment.sh',
        'TEAM-42',
        '-',
        'Some Value',
    ], $packageDir, [
        'FAKE_ACLI_CALLS' => $fixture['calls'],
        'PATH' => $fixture['bin'] . PATH_SEPARATOR . $systemPath,
    ], 'h2. Note');

    try {
        $process->run();

        expect($process->getExitCode())->toBe(1)
            ->and($process->getErrorOutput())->toContain('MARKER_KEY must match')
            ->and((string) file_get_contents($fixture['calls']))->toBe('');
    } finally {
        removeJiraCommentPublisherFixture($fixture);
    }
});

test('the default MARKER_KEY keeps the cr-comment lookup-and-update behaviour (issue #156)', function (): void {
    $packageDir = dirname(__DIR__, 3);
    $fixture = createJiraCommentPublisherFixture();
    $systemPath = jiraCommentSystemPath();
    $listJson = json_encode([
        'comments' => [
            jiraComment('9501', '2026-01-01T00:00:00.000+0000', 'bot@example.com', jiraActorMarker('bot@example.com')),
        ],
    ], JSON_THROW_ON_ERROR);

    $process = new Process([
        $packageDir . '/skills/code-review-jira/scripts/upsert-comment.sh',
        'TEAM-42',
        '-',
        'cr-comment',
    ], $packageDir, [
        'FAKE_ACLI_ADF' => $fixture['adf'],
        'FAKE_ACLI_CALLS' => $fixture['calls'],
        'FAKE_ACLI_CREATE_BODY' => $fixture['created'],
        'FAKE_ACLI_EMAIL' => 'bot@example.com',
        'FAKE_ACLI_LIST_JSON' => $listJson,
        'FAKE_ACLI_UPDATE_OK' => '1',
        'PATH' => $fixture['bin'] . PATH_SEPARATOR . $systemPath,
    ], 'h2. Round two');

    try {
        $process->run();
        $calls = (string) file_get_contents($fixture['calls']);

        expect($process->getExitCode())->toBe(0)
            ->and($calls)->toContain('workitem view TEAM-42 --fields comment --json')
            ->and($calls)->toContain('comment update --key TEAM-42 --id 9501 --body-adf')
            ->and($calls)->not->toContain('comment create')
            ->and($process->getErrorOutput())->toContain('action=updated id=9501');
    } finally {
        removeJiraCommentPublisherFixture($fixture);
    }
});

test('the JIRA publisher carries a node the operator added to its previous comment verbatim and reports it', function (): void {
    $packageDir = dirname(__DIR__, 3);
    $fixture = createJiraCommentPublisherFixture();
    $marker = jiraActorMarker('bot@example.com');
    $fingerprint = static fn (string $line): string => substr(hash('sha256', $line), 0, 8);
    $markerNode = static fn (string $text): array => [
        'type' => 'paragraph',
        'content' => [['type' => 'text', 'text' => $text, 'marks' => [['type' => 'em']]]],
    ];
    $operatorNode = ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Rozhodnuto: limit zůstává 100 položek.']]];
    $listJson = json_encode([
        [
            'author' => ['emailAddress' => 'bot@example.com'],
            'body' => ['version' => 1, 'type' => 'doc', 'content' => [
                ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Round one']]],
                $operatorNode,
                $markerNode($marker . ' lines=' . $fingerprint('Round one')),
            ],
            ],
            'created' => '2026-01-02T00:00:00.000+0000',
            'id' => '9002',
        ],
    ], JSON_THROW_ON_ERROR);

    $process = new Process([
        $packageDir . '/skills/code-review-jira/scripts/upsert-comment.sh',
        'TEAM-42',
        '-',
    ], $packageDir, [
        'FAKE_ACLI_ADF' => $fixture['adf'],
        'FAKE_ACLI_CALLS' => $fixture['calls'],
        'FAKE_ACLI_CREATE_BODY' => $fixture['created'],
        'FAKE_ACLI_CREATE_JSON' => '{"id":"10001"}',
        'FAKE_ACLI_EMAIL' => 'bot@example.com',
        'FAKE_ACLI_LIST_JSON' => $listJson,
        'FAKE_ACLI_UPDATE_OK' => '1',
        'PATH' => $fixture['bin'] . PATH_SEPARATOR . jiraCommentSystemPath(),
    ], 'Round two');

    try {
        $process->run();

        expect($process->getExitCode())->toBe(0)
            ->and((string) file_get_contents($fixture['calls']))->toContain('comment update --key TEAM-42 --id 9002 --body-adf')
            ->and(json_decode((string) file_get_contents($fixture['adf']), associative: true, flags: JSON_THROW_ON_ERROR))->toEqual([
                'content' => [
                    ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Round two']]],
                    $operatorNode,
                    $markerNode($marker . ' lines=' . $fingerprint('Round two')),
                ],
                'type' => 'doc',
                'version' => 1,
            ])
            ->and($process->getErrorOutput())->toContain("carried_lines=1\ncarried: Rozhodnuto: limit zůstává 100 položek.");
    } finally {
        removeJiraCommentPublisherFixture($fixture);
    }
});

test('--create creates a new cr-comment beside this actor\'s marked comment and carries none of its nodes', function (): void {
    $packageDir = dirname(__DIR__, 3);
    $fixture = createJiraCommentPublisherFixture();
    $systemPath = jiraCommentSystemPath();
    $marker = jiraActorMarker('bot@example.com');
    $fingerprint = static fn (string $line): string => substr(hash('sha256', $line), 0, 8);
    $markerText = ['type' => 'text', 'text' => $marker . ' lines=' . $fingerprint('Round one'), 'marks' => [['type' => 'em']]];
    $listJson = json_encode([
        'comments' => [
            [
                'author' => ['emailAddress' => 'bot@example.com'],
                'body' => ['version' => 1, 'type' => 'doc', 'content' => [
                    ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Round one']]],
                    ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Rozhodnuto: limit zůstává 100 položek.']]],
                    ['type' => 'paragraph', 'content' => [$markerText]],
                ],
                ],
                'created' => '2026-01-01T00:00:00.000+0000',
                'id' => '9501',
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    $process = new Process([
        $packageDir . '/skills/code-review-jira/scripts/upsert-comment.sh',
        '--create',
        'TEAM-42',
        '-',
    ], $packageDir, [
        'FAKE_ACLI_ADF' => $fixture['adf'],
        'FAKE_ACLI_CALLS' => $fixture['calls'],
        'FAKE_ACLI_CREATE_BODY' => $fixture['created'],
        'FAKE_ACLI_CREATE_JSON' => '{"id":"10099"}',
        'FAKE_ACLI_EMAIL' => 'bot@example.com',
        'FAKE_ACLI_LIST_JSON' => $listJson,
        'FAKE_ACLI_UPDATE_OK' => '1',
        'PATH' => $fixture['bin'] . PATH_SEPARATOR . $systemPath,
    ], 'h2. Review findings');

    try {
        $process->run();
        $calls = (string) file_get_contents($fixture['calls']);
        $created = (string) file_get_contents($fixture['created']);

        expect($process->getExitCode())->toBe(0)
            ->and($calls)->not->toContain('--id 9501')
            ->and($calls)->toContain('comment create --key TEAM-42 --body-file')
            ->and($calls)->toContain('comment update --key TEAM-42 --id 10099 --body-adf')
            ->and($process->getErrorOutput())->toContain('action=created id=10099')
            ->and($process->getErrorOutput())->not->toContain('carried:')
            ->and($created)->toContain($marker)
            ->and((string) file_get_contents($fixture['adf']))->not->toContain('Rozhodnuto');
    } finally {
        removeJiraCommentPublisherFixture($fixture);
    }
});

/**
 * @return array{process: \Symfony\Component\Process\Process, rows: list<list<string>>}
 */
function runJiraPublisherWithLedger(string $deleteRc, string $updateOk, string $createRc = '0', string $readBack = 'stored'): array
{
    $packageDir = dirname(__DIR__, 3);
    $fixture = createJiraCommentPublisherFixture();
    $ledger = auditLedgerCreate();
    $process = new Process([
        $packageDir . '/skills/code-review-jira/scripts/upsert-comment.sh',
        'TEAM-42',
        '-',
    ], $packageDir, [
        ...$ledger['env'],
        'FAKE_ACLI_ADF' => $fixture['adf'],
        'FAKE_ACLI_CALLS' => $fixture['calls'],
        'FAKE_ACLI_CREATE_BODY' => $fixture['created'],
        'FAKE_ACLI_CREATE_JSON' => '{"id":"10003"}',
        'FAKE_ACLI_CREATE_RC' => $createRc,
        'FAKE_ACLI_DELETE_RC' => $deleteRc,
        'FAKE_ACLI_EMAIL' => 'bot@example.com',
        'FAKE_ACLI_LIST_JSON' => '{"comments":[]}',
        'FAKE_ACLI_READBACK' => $readBack,
        'FAKE_ACLI_UPDATE_OK' => $updateOk,
        'PATH' => $fixture['bin'] . PATH_SEPARATOR . jiraCommentSystemPath(),
    ], 'h2. Must render');

    try {
        $process->run();

        return ['process' => $process, 'rows' => auditLedgerRows($ledger)];
    } finally {
        removeJiraCommentPublisherFixture($fixture);
        auditLedgerRemove($ledger);
    }
}

test('the JIRA publisher records the create as created, then the delete with its own exit status', function (): void {
    $result = runJiraPublisherWithLedger('0', '0');

    expect($result['process']->getExitCode())->toBe(3)
        ->and($result['rows'])->toHaveCount(3)
        ->and($result['rows'][0][2])->toBe('external-write')
        ->and($result['rows'][0][3])->toBe('jira comment 10003 on TEAM-42')
        ->and($result['rows'][0][4])->toContain('created')
        ->and($result['rows'][1][2])->toBe('note')
        ->and($result['rows'][1][3])->toBe('jira comment 10003 ADF update on TEAM-42')
        ->and($result['rows'][1][4])->toContain('write failed (exit 1)')
        ->and($result['rows'][2][2])->toBe('external-write')
        ->and($result['rows'][2][3])->toBe('jira comment 10003 delete on TEAM-42')
        ->and($result['rows'][2][4])->toContain('(exit 0)')
        ->and($result['process']->getErrorOutput())->toContain('the created comment was removed');
});

test('the JIRA publisher names a failed delete as a note and never says the comment was removed', function (): void {
    $result = runJiraPublisherWithLedger('7', '0');

    expect($result['process']->getExitCode())->toBe(3)
        ->and($result['rows'])->toHaveCount(3)
        ->and($result['rows'][2][2])->toBe('note')
        ->and($result['rows'][2][3])->toBe('jira comment 10003 delete on TEAM-42')
        ->and($result['rows'][2][4])->toContain('write failed (exit 7)')
        ->and($result['process']->getErrorOutput())->toContain('could not be removed (acli exit 7)')
        ->and($result['process']->getErrorOutput())->not->toContain('the created comment was removed');
});

test('the JIRA publisher leaves one well-formed external-write line for a created comment', function (): void {
    $result = runJiraPublisherWithLedger('0', '1');

    expect($result['process']->getExitCode())->toBe(0)
        ->and($result['rows'])->toHaveCount(1)
        ->and($result['rows'][0])->toHaveCount(5)
        ->and($result['rows'][0][0])->toBe('donatello')
        ->and($result['rows'][0][1])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/')
        ->and($result['rows'][0][2])->toBe('external-write')
        ->and($result['rows'][0][3])->toBe('https://example.atlassian.net/browse/TEAM-42?focusedCommentId=10003')
        ->and($result['rows'][0][4])->toBe('created (exit 0)');
});

test('the JIRA publisher leaves a note line when the comment create fails', function (): void {
    $result = runJiraPublisherWithLedger('0', '1', '9');

    expect($result['process']->getExitCode())->toBe(3)
        ->and($result['rows'])->toHaveCount(1)
        ->and($result['rows'][0][2])->toBe('note')
        ->and($result['rows'][0][3])->toBe('jira comment create on TEAM-42')
        ->and($result['rows'][0][4])->toContain('write failed (exit 9)');
});

test('the JIRA publisher removes a created comment whose stored body lost the agent marker', function (string $readBack, string $reason): void {
    $result = runJiraPublisherWithLedger('0', '1', readBack: $readBack);

    expect($result['process']->getExitCode())->toBe(3)
        ->and($result['process']->getErrorOutput())->toContain('comment 10003 on TEAM-42 ' . $reason)
        ->and($result['process']->getErrorOutput())->toContain('the created comment was removed')
        ->and(array_column($result['rows'], 3))->toBe(['jira comment 10003 on TEAM-42', 'jira comment 10003 delete on TEAM-42'])
        ->and($result['rows'][1][4])->toContain('(exit 0)');
})->with([
    'the stored body cannot be read back' => ['fail', 'could not be read back to confirm the agent marker'],
    'the stored body carries no marker' => ['unmarked', 'does not carry the agent marker in its stored body'],
]);

test('the JIRA publisher names an unmarked comment it could not remove and its ID', function (): void {
    $result = runJiraPublisherWithLedger('7', '1', readBack: 'unmarked');

    expect($result['process']->getExitCode())->toBe(3)
        ->and($result['rows'][1][2])->toBe('note')
        ->and($result['process']->getErrorOutput())->toContain(
            'comment 10003 stays on TEAM-42 without the agent marker and reads as the operator\'s own; remove it by hand (acli exit 7)',
        )
        ->and($result['process']->getErrorOutput())->not->toContain('the created comment was removed');
});

test('the JIRA publisher reports the published URL only after the stored body shows the agent marker', function (): void {
    $result = runJiraPublisherWithLedger('0', '1');

    expect($result['process']->getExitCode())->toBe(0)
        ->and($result['process']->getOutput())->toBe("https://example.atlassian.net/browse/TEAM-42?focusedCommentId=10003\n")
        ->and($result['rows'])->toHaveCount(1);
});

test('the JIRA publisher reports an updated comment whose stored body lost the agent marker and never deletes it', function (): void {
    $packageDir = dirname(__DIR__, 3);
    $fixture = createJiraCommentPublisherFixture();
    $process = new Process([
        $packageDir . '/skills/code-review-jira/scripts/upsert-comment.sh',
        'TEAM-42',
        '-',
    ], $packageDir, [
        'FAKE_ACLI_ADF' => $fixture['adf'],
        'FAKE_ACLI_CALLS' => $fixture['calls'],
        'FAKE_ACLI_CREATE_BODY' => $fixture['created'],
        'FAKE_ACLI_CREATE_JSON' => '{"id":"10001"}',
        'FAKE_ACLI_EMAIL' => 'bot@example.com',
        'FAKE_ACLI_LIST_JSON' => json_encode(
            [jiraComment('9002', '2026-01-02T00:00:00.000+0000', 'bot@example.com', jiraActorMarker('bot@example.com'))],
            JSON_THROW_ON_ERROR,
        ),
        'FAKE_ACLI_READBACK' => 'unmarked',
        'FAKE_ACLI_UPDATE_OK' => '1',
        'PATH' => $fixture['bin'] . PATH_SEPARATOR . jiraCommentSystemPath(),
    ], 'h2. Round two');

    try {
        $process->run();
        $calls = (string) file_get_contents($fixture['calls']);

        expect($process->getExitCode())->toBe(3)
            ->and($calls)->toContain('comment update --key TEAM-42 --id 9002 --body-adf')
            ->and($calls)->not->toContain('comment delete')
            ->and($process->getOutput())->toBe('')
            ->and($process->getErrorOutput())->toContain('comment 9002 stays on TEAM-42 without the agent marker and reads as the operator\'s own');
    } finally {
        removeJiraCommentPublisherFixture($fixture);
    }
});

/**
 * @return array<string, mixed>
 */
function jiraMarkedStoredBody(): array
{
    return ['content' => [
        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Verdict.']]],
        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => jiraActorMarker('bot@example.com') . ' lines=']]],
    ],
        'type' => 'doc',
        'version' => 1,
    ];
}

/**
 * @return array{process: \Symfony\Component\Process\Process, calls: string, rows: list<list<string>>}
 */
function runJiraPublisherOnStoredComment(string $readBack): array
{
    $packageDir = dirname(__DIR__, 3);
    $fixture = createJiraCommentPublisherFixture();
    $ledger = auditLedgerCreate();
    $process = new Process([$packageDir . '/skills/code-review-jira/scripts/upsert-comment.sh', 'TEAM-42', '-'], $packageDir, [
        ...$ledger['env'],
        'FAKE_ACLI_ADF' => $fixture['adf'],
        'FAKE_ACLI_CALLS' => $fixture['calls'],
        'FAKE_ACLI_CREATE_BODY' => $fixture['created'],
        'FAKE_ACLI_CREATE_JSON' => '{"id":"10001"}',
        'FAKE_ACLI_EMAIL' => 'bot@example.com',
        'FAKE_ACLI_LIST_JSON' => json_encode(['comments' => [
            [
                'author' => ['emailAddress' => 'bot@example.com'],
                'body' => jiraMarkedStoredBody(),
                'created' => '2026-01-02T00:00:00.000+0000',
                'id' => '9002',
            ],
        ],
        ], JSON_THROW_ON_ERROR),
        'FAKE_ACLI_READBACK' => $readBack,
        'FAKE_ACLI_UPDATE_OK' => '1',
        'PATH' => $fixture['bin'] . PATH_SEPARATOR . jiraCommentSystemPath(),
    ], 'h2. Round two');

    try {
        $process->run();

        return ['process' => $process, 'calls' => (string) file_get_contents($fixture['calls']), 'rows' => auditLedgerRows($ledger)];
    } finally {
        removeJiraCommentPublisherFixture($fixture);
        auditLedgerRemove($ledger);
    }
}

test('the JIRA publisher puts the previous marked body back when the updated comment lost the agent marker', function (): void {
    $result = runJiraPublisherOnStoredComment('drop-first');

    expect($result['process']->getExitCode())->toBe(3)
        ->and(substr_count($result['calls'], 'comment update --key TEAM-42 --id 9002 --body-adf'))->toBe(2)
        ->and($result['calls'])->not->toContain('comment delete')
        ->and($result['process']->getOutput())->toBe('')
        ->and($result['process']->getErrorOutput())->toContain(
            'comment 9002 on TEAM-42 has its previous body back, and that body carries the agent marker; the new body was not published',
        )
        ->and(array_column($result['rows'], 3))->toBe([
            'https://example.atlassian.net/browse/TEAM-42?focusedCommentId=9002',
            'jira comment 9002 restore on TEAM-42',
        ]);
});

test('the JIRA publisher names the comment that stays without the agent marker when the restore fails', function (): void {
    $result = runJiraPublisherOnStoredComment('unmarked');

    expect($result['process']->getExitCode())->toBe(3)
        ->and(substr_count($result['calls'], 'comment update --key TEAM-42 --id 9002 --body-adf'))->toBe(2)
        ->and($result['process']->getErrorOutput())->toContain(
            'comment 9002 stays on TEAM-42 without the agent marker and reads as the operator\'s own: putting its previous body back failed',
        )
        ->and($result['process']->getErrorOutput())->not->toContain('has its previous body back');
});

/**
 * @return array{id: string, created: string, author: array<string, string>, body: string}
 */
function jiraCreatedComment(string $id, string $body = '@created'): array
{
    return ['id' => $id, 'created' => '2026-01-02T00:00:02.000+0000', 'author' => ['emailAddress' => 'bot@example.com'], 'body' => $body];
}

/**
 * @param list<array<string, mixed>> $after
 * @param list<array<string, mixed>> $lag
 * @return array{process: \Symfony\Component\Process\Process, calls: string}
 */
function runJiraPublisherCreateWithoutId(array $after, string $readBack, string $deleteRc = '0', array $lag = [], int $lagReads = 0): array
{
    $packageDir = dirname(__DIR__, 3);
    $fixture = createJiraCommentPublisherFixture();
    $before = [jiraComment('9001', '2026-01-01T00:00:00.000+0000', 'other@example.com', 'someone else')];
    $process = new Process([$packageDir . '/skills/code-review-jira/scripts/upsert-comment.sh', 'TEAM-42', '-'], $packageDir, [
        'FAKE_ACLI_ADF' => $fixture['adf'],
        'FAKE_ACLI_CALLS' => $fixture['calls'],
        'FAKE_ACLI_CREATE_BODY' => $fixture['created'],
        'FAKE_ACLI_CREATE_JSON' => '{"results":[{"key":"TEAM-42","status":"success"}]}',
        'FAKE_ACLI_DELETE_RC' => $deleteRc,
        'FAKE_ACLI_EMAIL' => 'bot@example.com',
        'FAKE_ACLI_LIST_AFTER_JSON' => json_encode(['comments' => [...$before, ...$after]], JSON_THROW_ON_ERROR),
        'FAKE_ACLI_LIST_JSON' => json_encode(['comments' => $before], JSON_THROW_ON_ERROR),
        'FAKE_ACLI_LIST_LAG' => (string) $lagReads,
        'FAKE_ACLI_LIST_LAG_JSON' => json_encode(['comments' => [...$before, ...$lag]], JSON_THROW_ON_ERROR),
        'FAKE_ACLI_READBACK' => $readBack,
        'FAKE_ACLI_UPDATE_OK' => '1',
        'PATH' => $fixture['bin'] . PATH_SEPARATOR . jiraCommentSystemPath(),
    ], 'h2. Hotovo');

    try {
        $process->run();

        return ['process' => $process, 'calls' => (string) file_get_contents($fixture['calls'])];
    } finally {
        removeJiraCommentPublisherFixture($fixture);
    }
}

test('the JIRA publisher finds a created comment that lost the marker and publishes it once the update keeps the marker', function (): void {
    $result = runJiraPublisherCreateWithoutId([jiraCreatedComment('9006', '@created-unmarked')], 'stored');

    expect($result['process']->getExitCode())->toBe(0)
        ->and($result['calls'])->toContain('comment update --key TEAM-42 --id 9006 --body-adf')
        ->and($result['process']->getErrorOutput())->toContain('action=created id=9006');
});

test('the JIRA publisher removes a created comment without a returned ID whose stored body keeps no marker', function (): void {
    $result = runJiraPublisherCreateWithoutId([jiraCreatedComment('9006', '@created-unmarked')], 'unmarked');

    expect($result['process']->getExitCode())->toBe(3)
        ->and($result['calls'])->toContain('comment delete --key TEAM-42 --id 9006')
        ->and($result['process']->getErrorOutput())->toContain('the created comment was removed')
        ->and($result['process']->getErrorOutput())->not->toContain('carries this actor\'s marker');
});

test('the JIRA publisher names a created comment without a returned ID that it could not remove', function (): void {
    $result = runJiraPublisherCreateWithoutId(
        [jiraCreatedComment('9006', '@created-unmarked')],
        'unmarked',
        deleteRc: '7',
    );

    expect($result['process']->getExitCode())->toBe(3)
        ->and($result['process']->getErrorOutput())->toContain(
            'comment 9006 stays on TEAM-42 without the agent marker and reads as the operator\'s own; remove it by hand (acli exit 7)',
        );
});

test('the JIRA publisher touches no comment when several new comments of this account carry no marker', function (): void {
    $result = runJiraPublisherCreateWithoutId([
        jiraComment('9006', '2026-01-02T00:00:00.000+0000', 'bot@example.com', 'Flattened.'),
        jiraComment('9007', '2026-01-02T00:00:01.000+0000', 'bot@example.com', 'Another one.'),
    ], 'stored');

    expect($result['process']->getExitCode())->toBe(3)
        ->and($result['calls'])->not->toContain('comment update')
        ->and($result['calls'])->not->toContain('comment delete')
        ->and($result['process']->getErrorOutput())->toContain('new comments 9006 9007 of this account on TEAM-42')
        ->and($result['process']->getErrorOutput())->not->toContain('carries this actor\'s marker');
});

test('the JIRA publisher never claims the marker for a created comment it could not find', function (): void {
    $result = runJiraPublisherCreateWithoutId([], 'stored');

    expect($result['process']->getExitCode())->toBe(3)
        ->and($result['calls'])->not->toContain('comment update')
        ->and($result['process']->getErrorOutput())->toContain('ID is missing; ADF update aborted')
        ->and($result['process']->getErrorOutput())->not->toContain('carries this actor\'s marker');
});

/**
 * @param list<array<string, mixed>> $content
 * @return array{id: string, created: string, author: array<string, string>, body: array<string, mixed>}
 */
function jiraOperatorAdfComment(array $content): array
{
    return [
        'author' => ['emailAddress' => 'bot@example.com'],
        'body' => ['type' => 'doc', 'version' => 1, 'content' => $content],
        'created' => '2026-01-02T00:00:00.000+0000',
        'id' => '9003',
    ];
}

/**
 * @return array{type: string, content: list<array{type: string, text: string}>}
 */
function jiraAdfParagraph(string ...$texts): array
{
    return ['type' => 'paragraph', 'content' => array_values(array_map(static fn (string $text): array => ['type' => 'text', 'text' => $text], $texts))];
}

test('the JIRA publisher never takes a comment written during a lagging re-read as its own created comment', function (array $operator): void {
    /** @var array<string, mixed> $operator */
    $result = runJiraPublisherCreateWithoutId([$operator], 'unmarked', lag: [$operator], lagReads: 3);

    expect($result['process']->getExitCode())->toBe(3)
        ->and($result['calls'])->not->toContain('comment update')
        ->and($result['calls'])->not->toContain('comment delete')
        ->and($result['process']->getErrorOutput())->toContain('new comments 9003 of this account on TEAM-42');
})->with([
    'a comment that quotes the marker' => [
        jiraComment('9003', '2026-01-02T00:00:00.000+0000', 'bot@example.com', 'Deploy it on Monday. _' . jiraActorMarker('bot@example.com') . '_'),
    ],
    'a plain comment' => [jiraComment('9003', '2026-01-02T00:00:00.000+0000', 'bot@example.com', 'Deploy it on Monday.')],
    'no text at all' => [jiraOperatorAdfComment([['type' => 'rule']])],
    'the marker text alone' => [jiraOperatorAdfComment([jiraAdfParagraph(jiraActorMarker('bot@example.com'))])],
    'the sent text followed by text of its own' => [jiraOperatorAdfComment([jiraAdfParagraph('Hotovo', ' Deploy it on Monday.')])],
    'the sent text in another letter case' => [jiraOperatorAdfComment([jiraAdfParagraph('HOTOVO')])],
    'the sent text in a quote above text of its own' => [
        jiraOperatorAdfComment([['type' => 'blockquote', 'content' => [jiraAdfParagraph('Hotovo')]], jiraAdfParagraph('Agreed.')]),
    ],
    'the sent text with a trailing space' => [jiraOperatorAdfComment([jiraAdfParagraph('Hotovo ')])],
]);

test('the JIRA publisher targets its created comment that shows only on the third re-read, beside a new comment of the account', function (): void {
    $operator = jiraComment('9003', '2026-01-02T00:00:00.000+0000', 'bot@example.com', 'Deploy it on Monday.');

    $result = runJiraPublisherCreateWithoutId([$operator, jiraCreatedComment('9005')], 'stored', lag: [$operator], lagReads: 2);

    expect($result['process']->getExitCode())->toBe(0)
        ->and($result['calls'])->toContain('comment update --key TEAM-42 --id 9005 --body-adf')
        ->and($result['calls'])->not->toContain('--id 9003')
        ->and($result['process']->getErrorOutput())->toContain('action=created id=9005');
});

test('the JIRA publisher removes only its created comment whose stored body matches the sent body but lost the marker', function (): void {
    $operator = jiraComment('9003', '2026-01-02T00:00:00.000+0000', 'bot@example.com', 'Deploy it on Monday.');

    $result = runJiraPublisherCreateWithoutId([$operator, jiraCreatedComment('9006', '@created-unmarked')], 'unmarked');

    expect($result['process']->getExitCode())->toBe(3)
        ->and($result['calls'])->toContain('comment update --key TEAM-42 --id 9006 --body-adf')
        ->and($result['calls'])->toContain('comment delete --key TEAM-42 --id 9006')
        ->and($result['calls'])->not->toContain('--id 9003');
});

test('the JIRA publisher touches no comment when two new comments match the sent body', function (string $body): void {
    $result = runJiraPublisherCreateWithoutId([jiraCreatedComment('9006', $body), jiraCreatedComment('9007', $body)], 'stored');

    expect($result['process']->getExitCode())->toBe(3)
        ->and($result['calls'])->not->toContain('comment update')
        ->and($result['calls'])->not->toContain('comment delete')
        ->and($result['process']->getErrorOutput())->toContain('new comments 9006 9007 of this account on TEAM-42');
})->with([
    'both carry the marker' => ['@created'],
    'neither carries the marker' => ['@created-unmarked'],
]);

test('the Jira merge-readiness publisher validates the sparse shape and fingerprints expand children', function (bool $valid): void {
    $packageDir = dirname(__DIR__, 3);
    $fixture = createJiraCommentPublisherFixture();
    $opening = 'Ready to merge. I updated the retry limit. Nothing is merged or deployed.';
    $body = $opening . "\n\n{expand:✅ Acceptance criteria}\n"
        . "The retry limit matches the requirement.\n\nThe regression test passed.\n{expand}\n\n";
    $body .= $valid ? '' : "{expand:What changed and what it affects}\n{expand}\n\n";
    $body .= "{expand:Technical marker for AI agents}\n{agent-marker}\n{expand}\n";
    $process = new Process([
        $packageDir . '/skills/code-review-jira/scripts/upsert-comment.sh',
        '--create',
        '--merge-readiness',
        '--criteria',
        'present',
        '--repository',
        'acme/app',
        '--pull-request',
        '42',
        '--',
        'TEAM-42',
        '-',
        'merge-readiness',
    ], $packageDir, [
        'FAKE_ACLI_ADF' => $fixture['adf'],
        'FAKE_ACLI_CALLS' => $fixture['calls'],
        'FAKE_ACLI_CREATE_BODY' => $fixture['created'],
        'FAKE_ACLI_CREATE_JSON' => '{"id":"10123"}',
        'FAKE_ACLI_EMAIL' => 'bot@example.com',
        'FAKE_ACLI_LIST_AFTER_JSON' => '{"fields":{"comment":{"comments":[{"id":"10123","author":{"accountId":"acc-1",'
            . '"emailAddress":"bot@example.com"},"body":"@created"}],"total":1,"startAt":0}}}',
        'FAKE_ACLI_LIST_JSON' => '{"fields":{"comment":{"comments":[],"total":0,"startAt":0}}}',
        'FAKE_ACLI_SEARCH_JSON' => '{"issues":[{"fields":{"assignee":{"accountId":"acc-1"}}}]}',
        'PATH' => $fixture['bin'] . PATH_SEPARATOR . jiraCommentSystemPath(),
    ], $body);

    try {
        $process->run();
        $calls = (string) file_get_contents($fixture['calls']);

        if (!$valid) {
            expect($process->getExitCode())->toBe(3)
                ->and($calls)->not->toContain('comment create', 'comment update')
                ->and($process->getErrorOutput())->toContain('expected a populated section');

            return;
        }

        expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
            ->and(substr_count($calls, 'comment create'))->toBe(1)
            ->and($calls)->not->toContain('comment update');

        /** @var array{content: list<array<string, mixed>>} $stored */
        $stored = json_decode((string) file_get_contents($fixture['created']), associative: true, flags: JSON_THROW_ON_ERROR);
        expect(array_column($stored['content'], 'type'))->toBe(['paragraph', 'expand', 'expand']);
        expect($stored['content'][2])->toEqual([
            'attrs' => ['title' => 'Technical marker for AI agents'],
            'content' => [
                [
                    'content' => [
                        [
                            'marks' => [['type' => 'em']],
                            'text' => 'merge-readiness:actor=' . substr(hash('sha256', 'bot@example.com'), 0, 16)
                        . ' lines=' . implode(',', array_map(
                            static fn (string $unit): string => substr(hash('sha256', $unit), 0, 8),
                            [$opening, 'The retry limit matches the requirement.', 'The regression test passed.'],
                        )),
                            'type' => 'text',
                        ],
                    ],
                    'type' => 'paragraph',
                ],
            ],
            'type' => 'expand',
        ]);
    } finally {
        removeJiraCommentPublisherFixture($fixture);
    }
})->with([
    'empty section' => [false],
    'only populated sections' => [true],
]);

test('the JIRA publisher accepts the tuned review fixture with the ℹ️ of a question and finds it stored with enriched mentions', function (): void {
    $packageDir = dirname(__DIR__, 3);
    $fixture = createJiraCommentPublisherFixture();
    $source = (string) file_get_contents($packageDir . '/tests/Fixtures/jira-cr-comment/review.wiki');
    $source = str_replace(
        [
            '*{color} Když podpora zamítne doménu',
            '# {color:#216e4e}*✅ Dvě zamítnuté domény.*{color} {color:#216e4e}(lokálně: ano){color}',
            "  *Výsledek testu:* splněno.\n# {color:#946f00}",
        ],
        [
            '*{color} *Zamítnutí ze staré zprávy se neuloží* Když podpora zamítne doménu',
            '# {color:#ae2e24}*❌ Dvě zamítnuté domény.*{color} {color:#ae2e24}(lokálně: ano){color}',
            "  *Výsledek testu:* Neprošlo v automatizovaném testu.\n  *Nález:* 1\n# {color:#946f00}",
        ],
        $source,
    );

    $process = new Process([
        $packageDir . '/skills/code-review-jira/scripts/upsert-comment.sh',
        '--create',
        'TEAM-42',
        '-',
    ], $packageDir, [
        'FAKE_ACLI_ADF' => $fixture['adf'],
        'FAKE_ACLI_CALLS' => $fixture['calls'],
        'FAKE_ACLI_CREATE_BODY' => $fixture['created'],
        'FAKE_ACLI_CREATE_JSON' => '{}',
        'FAKE_ACLI_EMAIL' => 'bot@example.com',
        'FAKE_ACLI_LIST_AFTER_JSON' => '{"fields":{"comment":{"comments":[{"id":"10123","author":{"accountId":"acc-1",'
            . '"emailAddress":"bot@example.com"},"body":"@created-enriched"}],"total":1,"startAt":0}}}',
        'FAKE_ACLI_LIST_JSON' => '{"fields":{"comment":{"comments":[],"total":0,"startAt":0}}}',
        'FAKE_ACLI_SEARCH_JSON' => '{"issues":[{"fields":{"assignee":{"accountId":"acc-1"}}}]}',
        'PATH' => $fixture['bin'] . PATH_SEPARATOR . jiraCommentSystemPath(),
    ], $source);

    try {
        $process->run();

        expect($source)->toContain('ℹ️')
            ->and($source)->toContain('[~accountid:')
            ->and($process->getErrorOutput())->not->toContain('retired icon')
            ->and($process->getExitCode())->toBe(0)
            ->and($process->getErrorOutput())->toContain('action=created id=10123')
            ->and((string) file_get_contents($fixture['created']))->toContain('ℹ️');

        $projection = new Process(['jq', <<<'JQ'
            .content[0].content[1] as $findings
            | $findings.content[0].content as $first
            | $first[2].content as $scenario
            | {
                blocks: [.content[] | .attrs.title // empty],
                list: $findings.type,
                firstTitle: [$first[0].content[].text],
                failureTitle: $scenario[0].text,
                failureColour: ($scenario[0].marks[] | select(.type == "textColor") | .attrs.color),
                outcome: $scenario[2],
                fixLabel: $first[3].content[0].text,
                pendingCount: (.content[1].content[0].content | length),
                finalLink: .content[-1].content[0].text
              }
            JQ,
            $fixture['created'],
        ]);
        $projection->mustRun();

        expect(json_decode($projection->getOutput(), associative: true, flags: JSON_THROW_ON_ERROR))->toEqual([
            'blocks' => [
                '❌ Nálezy z kontroly kódu',
                '⚠️ Co interaktivně otestovat před sloučením',
                'Co se změnilo a co to ovlivní',
                'Technická značka pro AI agenty',
            ],
            'failureColour' => '#ae2e24',
            'failureTitle' => '❌ Dvě zamítnuté domény',
            'finalLink' => 'Celá změna na GitHubu',
            'firstTitle' => ['❌ Zamítnutí ze staré zprávy se neuloží', ' (bug)'],
            'fixLabel' => 'Oprava: ',
            'list' => 'orderedList',
            'outcome' => ['type' => 'text', 'text' => 'Neprošlo v automatizovaném testu', 'marks' => [['type' => 'strong']]],
            'pendingCount' => 1,
        ]);
    } finally {
        removeJiraCommentPublisherFixture($fixture);
    }
});

test('the JIRA publisher still refuses a review comment that carries a retired icon', function (string $icon): void {
    $packageDir = dirname(__DIR__, 3);
    $fixture = createJiraCommentPublisherFixture();
    $source = (string) file_get_contents($packageDir . '/tests/Fixtures/jira-cr-comment/review.wiki');
    $source = preg_replace('/ℹ️/u', $icon, $source, 1);

    $process = new Process([
        $packageDir . '/skills/code-review-jira/scripts/upsert-comment.sh',
        '--create',
        'TEAM-42',
        '-',
    ], $packageDir, [
        'FAKE_ACLI_ADF' => $fixture['adf'],
        'FAKE_ACLI_CALLS' => $fixture['calls'],
        'FAKE_ACLI_CREATE_BODY' => $fixture['created'],
        'FAKE_ACLI_CREATE_JSON' => '{"id":"10124"}',
        'FAKE_ACLI_EMAIL' => 'bot@example.com',
        'FAKE_ACLI_LIST_JSON' => '{"comments":[]}',
        'FAKE_ACLI_UPDATE_OK' => '1',
        'PATH' => $fixture['bin'] . PATH_SEPARATOR . jiraCommentSystemPath(),
    ], $source);

    try {
        $process->run();

        expect($process->getExitCode())->toBe(1)
            ->and($process->getErrorOutput())->toContain('summary contains a retired icon')
            ->and((string) file_get_contents($fixture['calls']))->not->toContain('comment create');
    } finally {
        removeJiraCommentPublisherFixture($fixture);
    }
})->with(['robot' => ['🤖'], 'cross' => ['❌']]);

test('the API publisher confirms a stored comment whose mentions Jira enriched, and still refuses another account', function (): void {
    $scripts = dirname(__DIR__, 3) . '/skills/code-review-jira/scripts';
    $probe = <<<'PY'
import json, jira_comment_api as api
sent = {"type": "doc", "version": 1, "content": [{"type": "paragraph", "content": [
    {"type": "mention", "attrs": {"id": "712020:a"}}, {"type": "text", "text": " please fix it."}]}]}
enriched = json.loads(json.dumps(sent))
enriched["content"][0]["content"][0]["attrs"].update(accessLevel="", text="＠Petr Example")
other = json.loads(json.dumps(enriched))
other["content"][0]["content"][0]["attrs"]["id"] = "712020:b"
stored = lambda body: {"id": "17", "author": {"accountId": "qa"}, "jsdPublic": True, "body": body}
print(json.dumps([api.comment_mismatch(stored(body), "17", "qa", sent, service_desk=True) for body in (enriched, other)]))
PY;
    $process = new Process(['python3', '-B', '-c', $probe], $scripts);
    $process->run();

    expect($process->getExitCode())->toBe(0)
        ->and(trim($process->getOutput()))->toBe('[null, "readback-body"]');
});
