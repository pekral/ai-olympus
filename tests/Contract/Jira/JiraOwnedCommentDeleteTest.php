<?php

declare(strict_types = 1);

use Symfony\Component\Process\Process;

// `acli` stands in for the real CLI. Every call is appended to `$FAKE_ACLI_CALLS`; a successful
// `comment delete` creates `$FAKE_ACLI_DELETED`, after which `view` serves the post-delete state.
const JIRA_DELETE_ACLI_SCRIPT = <<<'BASH'
#!/usr/bin/env bash
set -euo pipefail

printf '%q ' "$@" >> "$FAKE_ACLI_CALLS"
printf '\n' >> "$FAKE_ACLI_CALLS"

if [[ "$1" == "jira" && "$2" == "auth" && "$3" == "status" ]]; then
  printf '%s\n' 'Site: example.atlassian.net' "Email: ${FAKE_ACLI_EMAIL}"
  exit 0
fi

if [[ "$1" == "jira" && "$2" == "workitem" && "$3" == "view" ]]; then
  if [[ -f "$FAKE_ACLI_DELETED" ]]; then
    printf '%s\n' "$FAKE_ACLI_VIEW_AFTER_JSON"
  else
    printf '%s\n' "$FAKE_ACLI_VIEW_JSON"
  fi
  exit 0
fi

if [[ "$1" == "jira" && "$2" == "workitem" && "$3" == "comment" && "$4" == "delete" ]]; then
  if [[ "${FAKE_ACLI_DELETE_RC:-0}" -ne 0 ]]; then
    exit "$FAKE_ACLI_DELETE_RC"
  fi
  : > "$FAKE_ACLI_DELETED"
  exit 0
fi

exit 1
BASH;

const JIRA_DELETE_EMAIL = 'agent@example.com';

function jiraDeleteMarker(): string
{
    return '_cr-comment:actor=' . substr(hash('sha256', JIRA_DELETE_EMAIL), 0, 16) . '_';
}

/**
 * @return array<string, mixed>
 */
function jiraDeleteComment(string $id, string $accountId, string $text, ?string $email = null): array
{
    $author = ['accountId' => $accountId, 'displayName' => 'Agent'];

    if ($email !== null) {
        $author['emailAddress'] = $email;
    }

    return [
        'author' => $author,
        'body' => [
            'content' => [['content' => [['text' => $text, 'type' => 'text']], 'type' => 'paragraph']],
            'type' => 'doc',
            'version' => 1,
        ],
        'id' => $id,
    ];
}

/**
 * @param list<array<string, mixed>> $comments
 */
function jiraDeleteViewJson(array $comments): string
{
    return (string) json_encode(['fields' => ['comment' => ['comments' => $comments, 'total' => count($comments)]], 'key' => 'ACME-1234']);
}

/**
 * @param list<string> $arguments
 * @param list<array<string, mixed>> $before
 * @param list<array<string, mixed>> $after
 * @param array<string, string> $extraEnv
 * @return array{process: \Symfony\Component\Process\Process, calls: string, deleted: bool}
 */
function runJiraDeleteHelper(array $arguments, array $before, array $after, array $extraEnv = []): array
{
    $packageDir = dirname(__DIR__, 3);
    $root = installerCreateProjectRoot();
    $fakeBin = $root . '/bin';
    $calls = $root . '/calls';
    $deleted = $root . '/deleted';
    $path = getenv('PATH');

    installerWriteFile($fakeBin . '/acli', JIRA_DELETE_ACLI_SCRIPT);
    chmod($fakeBin . '/acli', 0755);
    file_put_contents($calls, '');

    try {
        $process = new Process([
            getenv('HOME') . '/.local/bin/ai-team', 'delete-comment', $packageDir . '/skills', '--', 'jira',
            ...$arguments,
        ], $packageDir, [
            ...$extraEnv,
            'FAKE_ACLI_CALLS' => $calls,
            'FAKE_ACLI_DELETED' => $deleted,
            'FAKE_ACLI_EMAIL' => JIRA_DELETE_EMAIL,
            'FAKE_ACLI_VIEW_AFTER_JSON' => jiraDeleteViewJson($after),
            'FAKE_ACLI_VIEW_JSON' => jiraDeleteViewJson($before),
            'PATH' => $fakeBin . PATH_SEPARATOR . (is_string($path) ? $path : ''),
        ]);
        $process->run();

        return ['calls' => (string) file_get_contents($calls), 'deleted' => is_file($deleted), 'process' => $process];
    } finally {
        installerRemoveDirectory($root);
    }
}

/**
 * The final TL;DR (900) and the orphaned duplicate (123) a failed publish left behind, both
 * published by this actor under its marker.
 *
 * @return list<array<string, mixed>>
 */
function jiraDeleteOwnedComments(string $orphanAccount = 'acc-agent', string $orphanText = 'raw ## Markdown'): array
{
    return [
        jiraDeleteComment('123', $orphanAccount, $orphanText . ' ' . jiraDeleteMarker()),
        jiraDeleteComment('900', 'acc-agent', 'Final TL;DR ' . jiraDeleteMarker()),
    ];
}

test('the JIRA comment delete helper refuses a protected id before contacting JIRA', function (): void {
    $result = runJiraDeleteHelper(['ACME-1234', '900', '900', '900'], jiraDeleteOwnedComments(), []);

    expect($result['process']->getExitCode())->toBe(4);
    expect($result['process']->getErrorOutput())->toContain('protected final comment');
    expect($result['calls'])->toBe('');
});

test('the JIRA comment delete helper deletes an actor-owned duplicate and verifies it is gone', function (): void {
    $after = [jiraDeleteComment('900', 'acc-agent', 'Final TL;DR ' . jiraDeleteMarker())];

    $result = runJiraDeleteHelper(['https://acme.atlassian.net/browse/ACME-1234', '123', '900', '900'], jiraDeleteOwnedComments(), $after);

    expect($result['process']->getExitCode())->toBe(0);
    expect($result['process']->getOutput())->toContain('deleted id=123 key=ACME-1234');
    expect($result['calls'])->toContain('workitem comment delete --key ACME-1234 --id 123');
});

test('the JIRA comment delete helper refuses a comment whose copied marker belongs to another account', function (): void {
    $result = runJiraDeleteHelper(['ACME-1234', '123', '900', '900'], jiraDeleteOwnedComments(orphanAccount: 'acc-stranger'), []);

    expect($result['process']->getExitCode())->toBe(4);
    expect($result['process']->getErrorOutput())->toContain('not owned by the authenticated actor');
    expect($result['deleted'])->toBeFalse();
});

test('the JIRA comment delete helper refuses an unmarked target', function (): void {
    $unmarkedTarget = [
        jiraDeleteComment('123', 'acc-agent', ''),
        jiraDeleteComment('900', 'acc-agent', 'Final TL;DR ' . jiraDeleteMarker()),
    ];

    $result = runJiraDeleteHelper(['ACME-1234', '123', '900', '900'], $unmarkedTarget, []);

    expect($result['process']->getExitCode())->toBe(4);
    expect($result['process']->getErrorOutput())->toContain('comment 123 is not on ACME-1234 or does not carry');
    expect($result['deleted'])->toBeFalse();
});

test('an unmarked TL;DR from the MCP fallback still anchors the cleanup of a marked duplicate', function (): void {
    $before = [
        jiraDeleteComment('123', 'acc-agent', 'orphan ' . jiraDeleteMarker()),
        jiraDeleteComment('900', 'acc-agent', 'Final TL;DR published through the MCP fallback'),
    ];
    $after = [jiraDeleteComment('900', 'acc-agent', 'Final TL;DR published through the MCP fallback')];

    $result = runJiraDeleteHelper(['ACME-1234', '123', '900', '900'], $before, $after);

    expect($result['process']->getExitCode())->toBe(0);
    expect($result['process']->getOutput())->toContain('deleted id=123 key=ACME-1234');
});

test('the JIRA comment delete helper refuses a protected id that is not on the issue', function (): void {
    $result = runJiraDeleteHelper(['ACME-1234', '123', '901', '901'], jiraDeleteOwnedComments(), []);

    expect($result['process']->getExitCode())->toBe(4);
    expect($result['process']->getErrorOutput())->toContain('protected comment 901 is not on ACME-1234 or has no resolvable author account');
    expect($result['deleted'])->toBeFalse();
});

test('a post-delete read that no longer lists the protected comments proves nothing', function (): void {
    $result = runJiraDeleteHelper(['ACME-1234', '123', '900', '900'], jiraDeleteOwnedComments(), []);

    expect($result['process']->getExitCode())->toBe(3);
    expect($result['process']->getErrorOutput())->toContain('lacks protected comment 900');
    expect($result['process']->getOutput())->not->toContain('deleted id=');
});

test('the JIRA comment delete helper refuses a comment whose visible e-mail names another account', function (): void {
    $comments = [
        jiraDeleteComment('123', 'acc-agent', 'orphan ' . jiraDeleteMarker(), 'someone@example.com'),
        jiraDeleteComment('900', 'acc-agent', 'Final TL;DR ' . jiraDeleteMarker(), JIRA_DELETE_EMAIL),
    ];

    $result = runJiraDeleteHelper(['ACME-1234', '123', '900', '900'], $comments, []);

    expect($result['process']->getExitCode())->toBe(4);
    expect($result['process']->getErrorOutput())->toContain('authored by another account');
    expect($result['deleted'])->toBeFalse();
});

test('the JIRA comment delete helper fails when the comment is still readable after the delete', function (): void {
    $result = runJiraDeleteHelper(['ACME-1234', '123', '900', '900'], jiraDeleteOwnedComments(), jiraDeleteOwnedComments());

    expect($result['process']->getExitCode())->toBe(3);
    expect($result['process']->getErrorOutput())->toContain('comment 123 is still on ACME-1234');
});

test('the JIRA publisher and the delete helper derive the actor digest from one shared function', function (): void {
    $scripts = dirname(__DIR__, 3) . '/skills/code-review-jira/scripts/';

    $content = (string) file_get_contents($scripts . 'upsert-comment.sh');
    expect($content)->toContain('"$HOME/.local/bin/ai-team" jira-actor email');
    expect($content)->toContain('"$HOME/.local/bin/ai-team" jira-actor digest');
    $result = runJiraDeleteHelper(['ACME-1234', '123', '900', '900'], jiraDeleteOwnedComments(), [jiraDeleteComment('900', 'acc-agent', 'Final')]);
    expect($result['process']->getExitCode())->toBe(0);
});

test('the JIRA comment delete helper leaves one well-formed external-write line for a delete', function (): void {
    $ledger = auditLedgerCreate();
    $after = [jiraDeleteComment('900', 'acc-agent', 'Final TL;DR ' . jiraDeleteMarker())];

    try {
        $result = runJiraDeleteHelper(['ACME-1234', '123', '900', '900'], jiraDeleteOwnedComments(), $after, $ledger['env']);
        $rows = auditLedgerRows($ledger);

        expect($result['process']->getExitCode())->toBe(0)
            ->and($rows)->toHaveCount(1)
            ->and($rows[0])->toHaveCount(5)
            ->and($rows[0][0])->toBe('donatello')
            ->and($rows[0][2])->toBe('external-write')
            ->and($rows[0][3])->toBe('jira comment 123 delete on ACME-1234')
            ->and($rows[0][4])->toBe('ok (exit 0)');
    } finally {
        auditLedgerRemove($ledger);
    }
});

test('the JIRA comment delete helper leaves a note line with the exit status of a failed delete', function (): void {
    $ledger = auditLedgerCreate();

    try {
        $result = runJiraDeleteHelper(
            ['ACME-1234', '123', '900', '900'],
            jiraDeleteOwnedComments(),
            [],
            [...$ledger['env'], 'FAKE_ACLI_DELETE_RC' => '6'],
        );
        $rows = auditLedgerRows($ledger);

        expect($result['process']->getExitCode())->toBe(3)
            ->and($rows)->toHaveCount(1)
            ->and($rows[0][2])->toBe('note')
            ->and($rows[0][3])->toBe('jira comment 123 delete on ACME-1234')
            ->and($rows[0][4])->toBe('write failed (exit 6); the remote state was not verified');
    } finally {
        auditLedgerRemove($ledger);
    }
});

test('the Jira merge-readiness cleanup deletes only a superseded summary in its own namespace', function (bool $preparation): void {
    $actor = substr(hash('sha256', JIRA_DELETE_EMAIL), 0, 16);
    $readinessMarker = 'merge-readiness:actor=' . $actor . ' lines=12345678';
    $review = jiraDeleteComment('456', 'acc-agent', jiraDeleteMarker());
    $final = jiraDeleteComment('900', 'acc-agent', $readinessMarker);
    $targetId = $preparation ? '123' : '456';
    $before = $preparation ? [jiraDeleteComment($targetId, 'acc-agent', $readinessMarker), $review, $final] : [$review, $final];
    $result = runJiraDeleteHelper(['--merge-readiness', 'ACME-1234', $targetId, '900', '900'], $before, [$review, $final]);

    expect($result['process']->getExitCode())->toBe($preparation ? 0 : 4)
        ->and($result['deleted'])->toBe($preparation);
})->with([
    'code-review marker' => [false],
    'same marker namespace' => [true],
]);
