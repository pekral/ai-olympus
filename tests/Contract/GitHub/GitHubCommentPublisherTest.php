<?php

declare(strict_types = 1);

use Symfony\Component\Process\Process;

const GITHUB_COMMENT_GH_SCRIPT = <<<'BASH'
#!/usr/bin/env bash
set -euo pipefail

printf '%q ' "$@" >> "$FAKE_GH_CALLS"
printf '\n' >> "$FAKE_GH_CALLS"

if [[ "$1" == "api" && "$2" == "user" ]]; then
  printf '%s\n' "$FAKE_GH_ACTOR"
  exit 0
fi

# Comment lookup: `gh api repos/<nwo>/issues/<n>/comments --paginate`.
if [[ "$1" == "api" && "$2" == *"/comments" && "$*" == *"--paginate"* ]]; then
  if [[ "${FAKE_GH_LIST_OK:-1}" != "1" ]]; then
    echo 'gh: Not Found (HTTP 404)' >&2
    exit 1
  fi

  printf '%s\n' "${FAKE_GH_LIST_JSON:-[]}"
  exit 0
fi

if [[ "$1" == api && "$2" == */issues/comments/959 && "$*" != *"-X PATCH"* && -n "${FAKE_GH_MAIN_REPORT:-}" ]]; then
  jq -n --arg body "$FAKE_GH_MAIN_REPORT" '{id:959,user:{login:"bot"},issue_url:"https://api.github.com/repos/acme/widgets/issues/42",body:$body}'
  exit 0
fi
if [[ "$1" == api && "$2" == */issues/comments/960 && -n "${FAKE_GH_MAIN_REPORT:-}" ]]; then
  jq '. + {id:960,user:{login:"bot"},issue_url:"https://api.github.com/repos/acme/widgets/issues/42"}' "$FAKE_GH_BODY"
  exit 0
fi

# Publish: either a PATCH on an existing comment or a POST of a new one. A
# rejected write still prints the API's error JSON on stdout before exiting
# non-zero, which is what `FAKE_GH_PUBLISH_OK=0` reproduces.
if [[ "$1" == "api" ]]; then
  cat > "$FAKE_GH_BODY"
  printf '%s\n' "$FAKE_GH_RESPONSE"
  if [[ "${FAKE_GH_PUBLISH_OK:-1}" != "1" ]]; then
    exit 1
  fi

  exit 0
fi

exit 1
BASH;

/**
 * @return array{id: int, created_at: string, user: array{login: string}, body: string}
 */
function githubComment(int $id, string $createdAt, string $author, string $body): array
{
    return ['id' => $id, 'created_at' => $createdAt, 'user' => ['login' => $author], 'body' => $body];
}

function githubCommentSystemPath(): string
{
    $systemPath = getenv('PATH');

    return $systemPath === false ? '/usr/bin:/bin' : $systemPath;
}

/**
 * @return array{bin: string, body: string, calls: string, directory: string}
 */
function createGitHubCommentPublisherFixture(): array
{
    $directory = sys_get_temp_dir() . '/ai-olympus-github-comment-' . bin2hex(random_bytes(6));
    $bin = $directory . '/bin';
    $body = $directory . '/payload.json';
    $calls = $directory . '/calls';

    mkdir($bin, 0o700, recursive: true);
    file_put_contents($body, '');
    file_put_contents($calls, '');
    file_put_contents($bin . '/gh', GITHUB_COMMENT_GH_SCRIPT);
    chmod($bin . '/gh', 0o700);

    return [
        'bin' => $bin,
        'body' => $body,
        'calls' => $calls,
        'directory' => $directory,
    ];
}

/**
 * @param array{bin: string, body: string, calls: string, directory: string} $fixture
 */
function removeGitHubCommentPublisherFixture(array $fixture): void
{
    unlink($fixture['bin'] . '/gh');
    unlink($fixture['body']);
    unlink($fixture['calls']);
    rmdir($fixture['bin']);
    rmdir($fixture['directory']);
}

/**
 * @param array{bin: string, body: string, calls: string, directory: string} $fixture
 * @param array<string, string> $environment
 * @param list<string> $options
 */
function runGitHubCommentPublisher(array $fixture, array $environment, string $body, string $markerKey = '', array $options = []): Process
{
    $packageDir = dirname(__DIR__, 3);
    $process = new Process([
        $packageDir . '/skills/code-review-github/scripts/upsert-comment.sh',
        ...$options,
        'https://github.com/acme/widgets/pull/42',
        '-',
        ...($markerKey === '' ? [] : [$markerKey]),
    ], $packageDir, [
        'FAKE_GH_ACTOR' => 'bot',
        'FAKE_GH_BODY' => $fixture['body'],
        'FAKE_GH_CALLS' => $fixture['calls'],
        'PATH' => $fixture['bin'] . PATH_SEPARATOR . githubCommentSystemPath(),
        ...$environment,
    ], $body);

    $process->run();

    return $process;
}

test('the GitHub publisher PATCHes the comment already carrying this actor\'s marker', function (): void {
    $fixture = createGitHubCommentPublisherFixture();
    $listJson = json_encode([
        githubComment(501, '2026-01-01T00:00:00Z', 'someone', 'unrelated'),
        githubComment(502, '2026-01-02T00:00:00Z', 'bot', "old round\n\n<!-- cr-comment:actor=bot -->"),
        githubComment(503, '2026-01-03T00:00:00Z', 'someone', "other actor\n\n<!-- cr-comment:actor=someone -->"),
    ], JSON_THROW_ON_ERROR);

    try {
        $process = runGitHubCommentPublisher($fixture, [
            'AUDIT_TRAIL_FILE' => $fixture['directory'] . '/publication.audit',
            'AUDIT_TRAIL_ROLE' => 'publisher',
            'FAKE_GH_LIST_JSON' => $listJson,
            'FAKE_GH_RESPONSE' => '{"id":502,"html_url":"https://github.com/acme/widgets/pull/42#issuecomment-502"}',
        ], 'Round two body');

        $calls = (string) file_get_contents($fixture['calls']);
        $payload = (string) file_get_contents($fixture['body']);

        expect($process->getExitCode())->toBe(0)
            ->and((string) file_get_contents($fixture['directory'] . '/publication.audit'))->toContain(
                '|external-write|https://github.com/acme/widgets/pull/42#issuecomment-502|updated (exit 0)',
            )
            // The newest comment carrying this actor's marker is updated in place.
            ->and($calls)->toContain('repos/acme/widgets/issues/comments/502 -X PATCH')
            ->and($calls)->not->toContain('-X POST')
            ->and($process->getErrorOutput())->toContain('action=updated id=502')
            ->and($process->getOutput())->toContain('#issuecomment-502')
            // The marker travels in the published body, so the next run finds it again.
            ->and($payload)->toContain('<!-- cr-comment:actor=bot -->');
    } finally {
        if (is_file($fixture['directory'] . '/publication.audit')) {
            unlink($fixture['directory'] . '/publication.audit');
        }

        removeGitHubCommentPublisherFixture($fixture);
    }
});

test('a second pull-request body overflow publish updates the first comment instead of adding a duplicate', function (): void {
    $fixture = createGitHubCommentPublisherFixture();
    $listJson = json_encode([
        githubComment(801, '2026-03-01T00:00:00Z', 'bot', "## Pull-request body overflow\n\nAudit lines\n\n<!-- pr-body-overflow:actor=bot -->"),
    ], JSON_THROW_ON_ERROR);

    try {
        $process = runGitHubCommentPublisher($fixture, [
            'FAKE_GH_LIST_JSON' => $listJson,
            'FAKE_GH_RESPONSE' => '{"id":801,"html_url":"https://github.com/acme/widgets/pull/42#issuecomment-801"}',
        ], "## Pull-request body overflow\n\nAudit lines and one more", 'pr-body-overflow');

        $calls = (string) file_get_contents($fixture['calls']);
        $payload = (string) file_get_contents($fixture['body']);

        expect($process->getExitCode())->toBe(0)
            ->and($calls)->toContain('repos/acme/widgets/issues/comments/801 -X PATCH')
            ->and($calls)->not->toContain('-X POST')
            ->and($process->getErrorOutput())->toContain('action=updated id=801')
            ->and($payload)->toContain('Audit lines and one more');
    } finally {
        removeGitHubCommentPublisherFixture($fixture);
    }
});

test('a newer comment from another author quoting this actor\'s marker is never the PATCH target', function (): void {
    $fixture = createGitHubCommentPublisherFixture();
    // The marker is text: a quote reply, or a hand-written comment, carries it
    // verbatim under a different author. Newest-match-wins on the marker alone
    // would make that comment the target and overwrite a stranger's content.
    $listJson = json_encode([
        githubComment(401, '2026-02-01T00:00:00Z', 'bot', "round one\n\n<!-- cr-comment:actor=bot -->"),
        githubComment(402, '2026-02-02T00:00:00Z', 'impostor', "> round one\n>\n> <!-- cr-comment:actor=bot -->\n\nMy reply."),
    ], JSON_THROW_ON_ERROR);

    try {
        $process = runGitHubCommentPublisher($fixture, [
            'FAKE_GH_LIST_JSON' => $listJson,
            'FAKE_GH_RESPONSE' => '{"id":401,"html_url":"https://github.com/acme/widgets/pull/42#issuecomment-401"}',
        ], 'Round two body');

        $calls = (string) file_get_contents($fixture['calls']);

        expect($process->getExitCode())->toBe(0)
            // This actor's own older comment is the match.
            ->and($calls)->toContain('repos/acme/widgets/issues/comments/401 -X PATCH')
            // The impostor's newer comment is never touched.
            ->and($calls)->not->toContain('repos/acme/widgets/issues/comments/402')
            ->and($process->getErrorOutput())->toContain('action=updated id=401');
    } finally {
        removeGitHubCommentPublisherFixture($fixture);
    }
});

test('the GitHub publisher POSTs a new comment when no marker-carrying comment exists', function (): void {
    $fixture = createGitHubCommentPublisherFixture();
    $listJson = json_encode([
        githubComment(601, '2026-01-01T00:00:00Z', 'someone', "other actor\n\n<!-- cr-comment:actor=someone -->"),
    ], JSON_THROW_ON_ERROR);

    try {
        $process = runGitHubCommentPublisher($fixture, [
            'FAKE_GH_LIST_JSON' => $listJson,
            'FAKE_GH_RESPONSE' => '{"id":700,"html_url":"https://github.com/acme/widgets/pull/42#issuecomment-700"}',
        ], 'Round one body');

        $calls = (string) file_get_contents($fixture['calls']);

        expect($process->getExitCode())->toBe(0)
            // Another actor's marker is never a match, so this run posts its own comment.
            ->and($calls)->toContain('repos/acme/widgets/issues/42/comments -X POST')
            ->and($calls)->not->toContain('-X PATCH')
            ->and($process->getErrorOutput())->toContain('action=created id=700');
    } finally {
        removeGitHubCommentPublisherFixture($fixture);
    }
});

test('a rejected GitHub publish fails loudly instead of reporting a null comment id', function (): void {
    $fixture = createGitHubCommentPublisherFixture();

    try {
        $process = runGitHubCommentPublisher($fixture, [
            'FAKE_GH_PUBLISH_OK' => '0',
            // `gh api` writes the API's error body to stdout, so the response is
            // non-empty even though nothing was published.
            'FAKE_GH_RESPONSE' => '{"message":"Resource not accessible by integration"}',
        ], 'Rejected body');

        expect($process->getExitCode())->toBe(3)
            ->and($process->getErrorOutput())->toContain('created request failed on acme/widgets#42: Resource not accessible by integration')
            // Never a success line carrying a missing id.
            ->and($process->getErrorOutput())->not->toContain('action=created id=null')
            ->and($process->getOutput())->toBe('');
    } finally {
        removeGitHubCommentPublisherFixture($fixture);
    }
});

test('a failed GitHub comment lookup publishes nothing instead of risking a duplicate', function (): void {
    $fixture = createGitHubCommentPublisherFixture();

    try {
        $process = runGitHubCommentPublisher($fixture, [
            'FAKE_GH_LIST_OK' => '0',
            'FAKE_GH_RESPONSE' => '{"id":800,"html_url":"https://github.com/acme/widgets/pull/42#issuecomment-800"}',
        ], 'Lookup down body');

        $calls = (string) file_get_contents($fixture['calls']);

        expect($process->getExitCode())->toBe(3)
            ->and($process->getErrorOutput())->toContain('comment lookup failed on acme/widgets#42, nothing was published')
            ->and($process->getErrorOutput())->toContain('gh: Not Found (HTTP 404)')
            ->and($process->getErrorOutput())->not->toContain('action=created')
            ->and($process->getOutput())->toBe('')
            ->and($calls)->not->toContain('-X POST');
    } finally {
        removeGitHubCommentPublisherFixture($fixture);
    }
});

test('a combined GitHub report publishes one comment with the template options for every merge decision', function (): void {
    $fixture = createGitHubCommentPublisherFixture();
    $body = <<<'MARKDOWN'
    Ready after the open decisions have an answer.

    ## Decisions before merge

    ### 1. Link type
    Options: **A** implement in this PR · **B** file as a follow-up issue · **C** drop
    Recommendation: **B** — The example is outside the assignment.

    ### 2. Usage note
    Options: **A** implement in this PR · **B** file as a follow-up issue · **C** drop
    Recommendation: **C** — The page already covers this.
    MARKDOWN;

    try {
        $process = runGitHubCommentPublisher($fixture, [
            'FAKE_GH_RESPONSE' => '{"id":950,"html_url":"https://github.com/acme/widgets/pull/42#issuecomment-950"}',
        ], $body, 'merge-readiness', ['--merge-decision-count', '2']);

        expect($process->getExitCode())->toBe(0);
        $payload = json_decode((string) file_get_contents($fixture['body']), associative: true, flags: JSON_THROW_ON_ERROR);
        $publishedBody = is_array($payload) ? ($payload['body'] ?? null) : null;
        $calls = (string) file_get_contents($fixture['calls']);

        expect($publishedBody)->toBeString()
            ->toStartWith($body . "\n")
            ->toContain('<!-- merge-readiness:actor=bot -->')
            ->and(substr_count($calls, '-X POST'))->toBe(1);
    } finally {
        removeGitHubCommentPublisherFixture($fixture);
    }
});

test('a combined GitHub report refuses malformed merge decision options before publication', function (string $decisions): void {
    $fixture = createGitHubCommentPublisherFixture();

    try {
        $body = "Ready after the open decision has an answer.\n\n## Decisions before merge\n\n" . $decisions;
        $process = runGitHubCommentPublisher($fixture, [], $body, 'merge-readiness', ['--merge-decision-count', '1']);

        expect($process->getExitCode())->toBe(3)
            ->and($process->getErrorOutput())->toContain('each merge decision must use the template A/B/C options')
            ->and((string) file_get_contents($fixture['body']))->toBe('');
    } finally {
        removeGitHubCommentPublisherFixture($fixture);
    }
})->with([
    'open decision omitted' => ['No decision required.'],
    'options copied from the ticket' => ["### 1. Link type\nOptions: **A** GitHub issue link · **B** pull-request link"],
    'options in a fenced quote' => ["### 1. Link type\n```text\nOptions: **A** implement in this PR · **B** file as a follow-up issue · **C** drop\n```"],
    'three letters with the wrong meanings' => ["### 1. Link type\nOptions: **A** file as a follow-up issue · **B** implement in this PR · **C** drop"],
]);

test('a Czech combined GitHub report publishes the template and Czech choices in the first write', function (string $answered): void {
    $fixture = createGitHubCommentPublisherFixture();
    $body = <<<'MARKDOWN'
    Připraveno ke sloučení po zodpovězení otázky.

    ## Co se změnilo

    **Problém:** Chyběl příklad použití.

    **Příčina:** Dokumentace popisovala jen jednotlivé příkazy.

    **Výsledek:** Dokumentace teď ukazuje společný běh.

    ## Rozhodnutí před sloučením

    ### 1. Druh odkazu
    Má druhý příklad odkazovat na úkol, nebo na pull request?
    Možnosti: **A** zapracovat v tomto PR · **B** založit navazující úkol · **C** bod vypustit
    Doporučení: **B** — Druhý příklad je mimo zadání.
    MARKDOWN;
    $body .= $answered;

    try {
        $process = runGitHubCommentPublisher($fixture, [
            'FAKE_GH_RESPONSE' => '{"id":950,"html_url":"https://github.com/acme/widgets/pull/42#issuecomment-950"}',
        ], $body, 'merge-readiness', ['--merge-decision-count', '1', '--merge-decision-language', 'cs']);

        expect($process->getExitCode())->toBe(0);
        $payload = json_decode((string) file_get_contents($fixture['body']), associative: true, flags: JSON_THROW_ON_ERROR);
        $publishedBody = is_array($payload) ? ($payload['body'] ?? null) : null;
        $calls = (string) file_get_contents($fixture['calls']);

        expect($publishedBody)->toBeString()
            ->toStartWith($body . "\n")
            ->and(substr_count($calls, '-X POST'))->toBe(1)
            ->and($calls)->not->toContain('-X PATCH');
    } finally {
        removeGitHubCommentPublisherFixture($fixture);
    }
})->with([
    'an answered decision with its source' => [
        "\n\n### Už rozhodnuto\n- Ukázková věta — C — maintainer — "
        . '[odpověď](https://github.com/acme/widgets/issues/42#issuecomment-286)',
    ],
    'no answered decision' => [''],
]);

test('Czech draft validation blocks an invalid first write', function (string $summary, string $answered): void {
    $fixture = createGitHubCommentPublisherFixture();
    $body = $summary . "\n\n## Rozhodnutí před sloučením\n\n### 1. Druh odkazu\n"
        . 'Možnosti: **A** zapracovat v tomto PR · **B** založit navazující úkol · **C** bod vypustit'
        . $answered;

    try {
        $process = runGitHubCommentPublisher($fixture, [
            'FAKE_GH_RESPONSE' => '{"id":950,"html_url":"https://github.com/acme/widgets/pull/42#issuecomment-950"}',
        ], $body, 'merge-readiness', ['--merge-decision-count', '1', '--merge-decision-language', 'cs']);
        $calls = (string) file_get_contents($fixture['calls']);

        expect($process->getExitCode())->toBe(3)
            ->and($process->getErrorOutput())->toContain('Czech report needs one visible Příčina')
            ->and($calls)->not->toContain('-X POST', '-X PATCH');
    } finally {
        removeGitHubCommentPublisherFixture($fixture);
    }
})->with([
    'answered subsection with a placeholder' => ["## Co se změnilo\n\n**Příčina:** Chyběl popis společného běhu.", "\n\n### Už rozhodnuto\n- nic"],
    'blank cause' => ["## Co se změnilo\n\n**Příčina:**", ''],
    'cause shown only in a code block' => ["## Co se změnilo\n\n```text\n**Příčina:** Chyběl popis společného běhu.\n```", ''],
    'empty answered subsection' => ["## Co se změnilo\n\n**Příčina:** Chyběl popis společného běhu.", "\n\n### Už rozhodnuto"],
    'extra overview' => ["## Přehled\n\nKontroly prošly.\n\n## Co se změnilo\n\n**Příčina:** Chyběl popis společného běhu.", ''],
    'missing cause' => ["## Co se změnilo\n\n**Výsledek:** Dokumentace má příklad.", ''],
]);

test('a Czech combined GitHub report refuses English choices before any write', function (string $options): void {
    $fixture = createGitHubCommentPublisherFixture();
    $body = "## Co se změnilo\n\n**Příčina:** Chyběl popis společného běhu.\n\n## Rozhodnutí před sloučením\n\n### 1. Druh odkazu\n" . $options;

    try {
        $process = runGitHubCommentPublisher($fixture, [], $body, 'merge-readiness', ['--merge-decision-count', '1', '--merge-decision-language', 'cs']);
        $calls = (string) file_get_contents($fixture['calls']);

        expect($process->getExitCode())->toBe(3)
            ->and($process->getErrorOutput())->toContain('each merge decision must use the template A/B/C options')
            ->and($calls)->not->toContain('-X POST', '-X PATCH');
    } finally {
        removeGitHubCommentPublisherFixture($fixture);
    }
})->with([
    'English row' => ['Options: **A** implement in this PR · **B** file as a follow-up issue · **C** drop'],
    'two rows in different languages' => [
        "Možnosti: **A** zapracovat v tomto PR · **B** založit navazující úkol · **C** bod vypustit\n"
        . 'Options: **A** implement in this PR · **B** file as a follow-up issue · **C** drop',
    ],
]);

test('a combined GitHub report refuses an invalid options row carried from the previous comment', function (): void {
    $fixture = createGitHubCommentPublisherFixture();
    $previous = "Old report\nOptions: **A** GitHub issue link · **B** pull-request link\n\n"
        . '<!-- merge-readiness:lines=' . substr(hash('sha256', 'Old report'), 0, 8) . " -->\n"
        . '<!-- merge-readiness:actor=bot -->';
    $body = "## Decisions before merge\n\n### 1. Usage note\n"
        . "Options: **A** implement in this PR · **B** file as a follow-up issue · **C** drop\n\n"
        . "## Assignment Compliance\n\nAll criteria met.";

    try {
        $process = runGitHubCommentPublisher($fixture, [
            'FAKE_GH_LIST_JSON' => json_encode([githubComment(502, '2026-01-02T00:00:00Z', 'bot', $previous)], JSON_THROW_ON_ERROR),
            'FAKE_GH_RESPONSE' => '{"id":502,"html_url":"https://github.com/acme/widgets/pull/42#issuecomment-502"}',
        ], $body, 'merge-readiness', ['--merge-decision-count', '1']);

        expect($process->getExitCode())->toBe(3)
            ->and($process->getErrorOutput())->toContain('each merge decision must use the template A/B/C options')
            ->and((string) file_get_contents($fixture['body']))->toBe('');
    } finally {
        removeGitHubCommentPublisherFixture($fixture);
    }
});

test('a marker namespace other than cr-comment matches only its own comment', function (): void {
    $fixture = createGitHubCommentPublisherFixture();
    $listJson = json_encode([
        githubComment(901, '2026-01-01T00:00:00Z', 'bot', "cr\n\n<!-- cr-comment:actor=bot -->"),
    ], JSON_THROW_ON_ERROR);

    $packageDir = dirname(__DIR__, 3);
    $process = new Process([
        $packageDir . '/skills/code-review-github/scripts/upsert-comment.sh',
        'https://github.com/acme/widgets/pull/42',
        '-',
        'other-namespace',
    ], $packageDir, [
        'FAKE_GH_ACTOR' => 'bot',
        'FAKE_GH_BODY' => $fixture['body'],
        'FAKE_GH_CALLS' => $fixture['calls'],
        'FAKE_GH_LIST_JSON' => $listJson,
        'FAKE_GH_RESPONSE' => '{"id":950,"html_url":"https://github.com/acme/widgets/pull/42#issuecomment-950"}',
        'PATH' => $fixture['bin'] . PATH_SEPARATOR . githubCommentSystemPath(),
    ], 'Namespaced body');

    try {
        $process->run();
        $payload = (string) file_get_contents($fixture['body']);

        expect($process->getExitCode())->toBe(0)
            // The cr-comment comment belongs to a different namespace, so it is not the match.
            ->and($process->getErrorOutput())->toContain('action=created id=950')
            ->and($payload)->toContain('<!-- other-namespace:actor=bot -->');
    } finally {
        removeGitHubCommentPublisherFixture($fixture);
    }
});

test('agent-note mode always POSTs a fresh comment, even one carrying its own marker already exists (issue #156)', function (): void {
    $fixture = createGitHubCommentPublisherFixture();
    $listJson = json_encode([
        githubComment(901, '2026-01-01T00:00:00Z', 'bot', "note\n\n<!-- agent-note:actor=bot -->"),
    ], JSON_THROW_ON_ERROR);

    $packageDir = dirname(__DIR__, 3);
    $process = new Process([
        $packageDir . '/skills/code-review-github/scripts/upsert-comment.sh',
        'https://github.com/acme/widgets/pull/42',
        '-',
        'agent-note',
    ], $packageDir, [
        'FAKE_GH_ACTOR' => 'bot',
        'FAKE_GH_BODY' => $fixture['body'],
        'FAKE_GH_CALLS' => $fixture['calls'],
        'FAKE_GH_LIST_JSON' => $listJson,
        'FAKE_GH_RESPONSE' => '{"id":960,"html_url":"https://github.com/acme/widgets/pull/42#issuecomment-960"}',
        'PATH' => $fixture['bin'] . PATH_SEPARATOR . githubCommentSystemPath(),
    ], 'A runbook the operator asked for');

    try {
        $process->run();
        $calls = (string) file_get_contents($fixture['calls']);
        $payload = (string) file_get_contents($fixture['body']);

        expect($process->getExitCode())->toBe(0)
            // No lookup at all: agent-note mode never lists the existing comments, so an
            // existing agent-note comment is never picked up or PATCHed.
            ->and($calls)->not->toContain('--paginate')
            ->and($process->getErrorOutput())->toContain('action=created id=960')
            ->and($payload)->toContain('<!-- agent-note:actor=bot -->');
    } finally {
        removeGitHubCommentPublisherFixture($fixture);
    }
});

test('the GitHub publisher carries a line the operator added to its previous comment verbatim and reports it', function (): void {
    $fixture = createGitHubCommentPublisherFixture();
    $fingerprint = static fn (string $line): string => substr(hash('sha256', $line), 0, 8);
    $previous = "Round one body\nRozhodnuto: merge až po vydání 2.4.\n"
        . "\n<!-- cr-comment:lines=" . $fingerprint('Round one body') . " -->\n<!-- cr-comment:actor=bot -->";
    $listJson = json_encode([githubComment(502, '2026-01-02T00:00:00Z', 'bot', $previous)], JSON_THROW_ON_ERROR);

    try {
        $process = runGitHubCommentPublisher($fixture, [
            'FAKE_GH_LIST_JSON' => $listJson,
            'FAKE_GH_RESPONSE' => '{"id":502,"html_url":"https://github.com/acme/widgets/pull/42#issuecomment-502"}',
        ], 'Round two body');

        $expectedBody = "Round two body\n\nRozhodnuto: merge až po vydání 2.4.\n"
        . "\n<!-- cr-comment:lines=" . $fingerprint('Round two body') . " -->\n\n<!-- cr-comment:actor=bot -->";

        expect($process->getExitCode())->toBe(0)
            ->and(json_decode((string) file_get_contents($fixture['body']), associative: true, flags: JSON_THROW_ON_ERROR))->toBe(
                ['body' => $expectedBody],
            )
            ->and($process->getErrorOutput())->toContain("carried_lines=1\ncarried: Rozhodnuto: merge až po vydání 2.4.")
            ->and($process->getErrorOutput())->toContain('action=updated id=502');
    } finally {
        removeGitHubCommentPublisherFixture($fixture);
    }
});

test('--create POSTs a new cr-comment beside this actor\'s marked comment and carries none of its lines', function (): void {
    $fixture = createGitHubCommentPublisherFixture();
    $fingerprint = static fn (string $line): string => substr(hash('sha256', $line), 0, 8);
    $listJson = json_encode([
        githubComment(901, '2026-01-01T00:00:00Z', 'bot', "review\nRozhodnuto: merge až po vydání 2.4.\n"
            . "\n<!-- cr-comment:lines=" . $fingerprint('review') . " -->\n<!-- cr-comment:actor=bot -->"),
    ], JSON_THROW_ON_ERROR);

    $packageDir = dirname(__DIR__, 3);
    $process = new Process([
        $packageDir . '/skills/code-review-github/scripts/upsert-comment.sh',
        '--create',
        'https://github.com/acme/widgets/pull/42',
        '-',
    ], $packageDir, [
        'FAKE_GH_ACTOR' => 'bot',
        'FAKE_GH_BODY' => $fixture['body'],
        'FAKE_GH_CALLS' => $fixture['calls'],
        'FAKE_GH_LIST_JSON' => $listJson,
        'FAKE_GH_RESPONSE' => '{"id":960,"html_url":"https://github.com/acme/widgets/pull/42#issuecomment-960"}',
        'PATH' => $fixture['bin'] . PATH_SEPARATOR . githubCommentSystemPath(),
    ], 'Review findings');

    try {
        $process->run();
        $calls = (string) file_get_contents($fixture['calls']);
        $payload = (string) file_get_contents($fixture['body']);

        expect($process->getExitCode())->toBe(0)
            ->and($calls)->not->toContain('--paginate')
            ->and($calls)->not->toContain('comments/901')
            ->and($calls)->toContain('repos/acme/widgets/issues/42/comments -X POST')
            ->and($process->getErrorOutput())->toContain('action=created id=960')
            ->and($process->getErrorOutput())->not->toContain('carried:')
            ->and($payload)->toContain('<!-- cr-comment:actor=bot -->')
            ->and($payload)->not->toContain('Rozhodnuto');
    } finally {
        removeGitHubCommentPublisherFixture($fixture);
    }
});

test(
    'GitHub refuses an inline question without its confirmed recipient or approved documentation link',
    function (bool $recipientPresent, bool $linkPresent): void {
        $fixture = createGitHubCommentPublisherFixture();
        $documentation = 'https://docs.example.com/forms';
        $body = ($recipientPresent ? '@author ' : '') . 'Which fixture covers that state?'
            . ($linkPresent ? "\n\n**What the documentation says:** {$documentation}" : '');

        try {
            $result = runGitHubCommentPublisher($fixture, [
                'FAKE_GH_RESPONSE' => '{"id":960,"html_url":"https://github.com/acme/widgets/pull/42#issuecomment-960"}',
            ], $body, options: ['--create', '--question-recipient', 'author', '--documentation-link', $documentation]);
            $calls = (string) file_get_contents($fixture['calls']);
            $accepted = $recipientPresent && $linkPresent;
            expect($result->getExitCode())->toBe($accepted ? 0 : 3);

            if ($accepted) {
                $payload = json_decode((string) file_get_contents($fixture['body']), associative: true, flags: JSON_THROW_ON_ERROR);
                assert(is_array($payload));
                assert(is_string($payload['body'] ?? null));
                expect($calls)->toContain('repos/acme/widgets/issues/42/comments -X POST')
                    ->and($payload['body'])->toContain($body)
                    ->toContain('<!-- cr-comment:actor=bot -->');
            } else {
                expect($calls)->not->toContain('-X POST');
            }
        } finally {
            removeGitHubCommentPublisherFixture($fixture);
        }
    },
)->with([
    'documentation link is absent' => [true, false],
    'recipient and documentation link are present' => [true, true],
    'recipient is absent' => [false, true],
]);

test('GitHub updates the verified review report when its reviewed revision changes', function (): void {
    $fixture = createGitHubCommentPublisherFixture();
    $oldHead = str_repeat('a', 40);
    $newHead = str_repeat('b', 40);

    try {
        $result = runGitHubCommentPublisher($fixture, [
            'FAKE_GH_MAIN_REPORT' => "Previous report\n\n<!-- cr-report-head:{$oldHead} -->\n<!-- cr-comment:actor=bot -->",
            'FAKE_GH_RESPONSE' => '{"id":959,"html_url":"https://github.com/acme/widgets/pull/42#issuecomment-959"}',
        ], 'Updated review findings.', options: ['--comment-id', '959', '--report-head', $newHead]);
        $calls = (string) file_get_contents($fixture['calls']);

        expect($result->getExitCode())->toBe(0)
            ->and($calls)->toContain('repos/acme/widgets/issues/comments/959 -X PATCH')
            ->and($calls)->not->toContain('issues/42/comments -X POST');

        $payload = json_decode((string) file_get_contents($fixture['body']), associative: true, flags: JSON_THROW_ON_ERROR);
        assert(is_array($payload));
        assert(is_string($payload['body'] ?? null));
        expect($payload['body'])
            ->toContain("<!-- cr-report-head:{$newHead} -->")
            ->and($payload['body'])->not->toContain("<!-- cr-report-head:{$oldHead} -->");
    } finally {
        removeGitHubCommentPublisherFixture($fixture);
    }
});

test(
    'GitHub binds every inline question recipient and documentation citation to its approved argument',
    function (string $body, int $exit): void {
        $fixture = createGitHubCommentPublisherFixture();
        $approved = 'https://docs.example.com/forms';

        try {
            $result = runGitHubCommentPublisher($fixture, [
                'FAKE_GH_RESPONSE' => '{"id":960,"html_url":"https://github.com/acme/widgets/pull/42#issuecomment-960"}',
            ], $body, options: ['--create', '--question-recipient', 'author', '--documentation-link', $approved]);
            $calls = (string) file_get_contents($fixture['calls']);

            expect($result->getExitCode())->toBe($exit);

            if ($exit === 0) {
                expect($calls)->toContain('repos/acme/widgets/issues/42/comments -X POST');
            } else {
                expect($calls)->not->toContain('-X POST');
            }
        } finally {
            removeGitHubCommentPublisherFixture($fixture);
        }
    },
)->with([
    'a missing recipient in a question' => [
        "@author is named elsewhere.\n\nWhich fixture covers that state?\n\n**What the documentation says:** https://docs.example.com/forms",
        3,
    ],
    'an unapproved citation on the question documentation line' => [
        "Reference: https://docs.example.com/forms\n\n@author Which fixture covers that state?\n\n"
            . '**What the documentation says:** https://docs.example.com/other',
        3,
    ],
    'an unapproved recipient in a question' => [
        "@author is named elsewhere.\n\n@other Which fixture covers that state?\n\n**What the documentation says:** https://docs.example.com/forms",
        3,
    ],
    'each inline value is approved' => [
        "@author Which fixture covers that state?\n\n**What the documentation says:** https://docs.example.com/forms",
        0,
    ],
]);

test('GitHub stamps the verified head on a new review-only report', function (): void {
    $fixture = createGitHubCommentPublisherFixture();
    $head = str_repeat('a', 40);

    try {
        $result = runGitHubCommentPublisher($fixture, [
            'FAKE_GH_RESPONSE' => '{"id":960,"html_url":"https://github.com/acme/widgets/pull/42#issuecomment-960"}',
        ], 'I verified the scenario.', options: ['--create', '--report-head', $head]);
        $payload = json_decode((string) file_get_contents($fixture['body']), associative: true, flags: JSON_THROW_ON_ERROR);
        $expected = implode("\n\n", [
            'I verified the scenario.', '<!-- cr-comment:lines=92f42212 -->',
            "<!-- cr-report-head:{$head} -->", '<!-- cr-comment:actor=bot -->',
        ]);
        expect($result->getExitCode())->toBe(0)->and($payload)->toBe(['body' => $expected]);
    } finally {
        removeGitHubCommentPublisherFixture($fixture);
    }
});
