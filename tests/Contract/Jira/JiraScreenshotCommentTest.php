<?php

declare(strict_types = 1);

use Symfony\Component\Process\Process;

const JIRA_SUMMARY_ACLI_FIXTURE = <<<'SH'
#!/usr/bin/env bash
set -euo pipefail
printf '%s\n' "$*" >> "$FIXTURE/calls"
case "$1 $2 $3" in
  'jira auth status')
    printf 'Site: example.atlassian.net\nEmail: qa@example.test\n'
    exit ;;
  'jira workitem search')
    if [[ "${NO_ACTOR:-0}" == 1 ]]; then echo '[]'; exit; fi
    echo '{"issues":[{"fields":{"assignee":{"accountId":"qa"}}}]}'
    exit ;;
  'jira workitem view')
    if [[ -f "$FIXTURE/sent" && "${READBACK:-ok}" == ok ]]; then
      jq -n --slurpfile sent "$FIXTURE/sent" '
        {fields:{comment:{startAt:0,total:1,comments:[{id:"17",author:{accountId:"qa"},body:$sent[0]}]}}}'
    else
      cat "$FIXTURE/before"
    fi
    exit ;;
esac
case "$1 $2 $3 $4" in
  'jira workitem comment create') cp "$8" "$FIXTURE/sent"; echo '{"id":"17"}'; exit "${CREATE_RC:-0}" ;;
  'jira workitem comment update') cp "${10}" "$FIXTURE/sent"; exit ;;
  *) exit 90 ;;
esac
SH;

/**
 * @param list<array<string,mixed>> $comments
 * @return array<string,mixed>
 */
function jiraSummaryPage(array $comments, ?int $total = null): array
{
    $page = ['comments' => $comments, 'startAt' => 0, 'total' => $total ?? count($comments)];

    return [
        'fields' => ['comment' => $page],
        'id' => '123',
        'key' => 'TEST-1',
        'self' => 'https://jira-prod-eu-33-as-3.prod.atl-paas.net/rest/api/3/issue/123',
    ];
}

/**
 * @return array<string,mixed>
 */
function jiraLegacyPreviewAdf(string $text, bool $quoted = false, bool $byline = true): array
{
    $marker = ['type' => 'text', 'text' => $text, 'marks' => [['type' => 'em']]];

    if ($quoted) {
        $marker = ['type' => 'text', 'text' => 'See details', 'marks' => [['type' => 'link', 'attrs' => ['href' => $text]]]];
    }

    $paragraph = ['content' => [$marker], 'type' => 'paragraph'];
    $expand = ['attrs' => ['title' => 'Technical marker for AI agents'], 'content' => [$paragraph], 'type' => 'expand'];

    $opening = $byline ? [['content' => [['type' => 'text', 'text' => 'AI Olympus · Model verdict.']], 'type' => 'paragraph']] : [];

    return ['content' => [...$opening, $expand], 'type' => 'doc', 'version' => 1];
}

/**
 * @param array<string,mixed> $page
 * @return array{string, \Symfony\Component\Process\Process, string}
 */
function jiraPreviewCommands(array $page, string $priorIntent): array
{
    $dir = sys_get_temp_dir() . '/jira-summary-' . bin2hex(random_bytes(8));
    mkdir($dir, 0o700);
    $dir = (string) realpath($dir);
    (new Process(['git', 'init', '--quiet', $dir]))->mustRun();
    mkdir($dir . '/.codex/run', 0o700, recursive: true);
    $ledger = $dir . '/.codex/run/preview.audit';
    file_put_contents($ledger, $priorIntent);
    file_put_contents($dir . '/before', json_encode($page, JSON_THROW_ON_ERROR));
    file_put_contents($dir . '/acli', JIRA_SUMMARY_ACLI_FIXTURE);
    file_put_contents($dir . '/jq', <<<'SH'
#!/usr/bin/env bash
for arg in "$@"; do
    if [[ "$arg" == *qa@example.test* ]]; then
        touch "$FIXTURE/leaked"
        exit 97
    fi
done
exec "$REAL_JQ" "$@"
SH);
    chmod($dir . '/jq', 0o700);
    $jq = new Process(['sh', '-c', 'command -v jq']);
    $jq->mustRun();
    chmod($dir . '/acli', 0o700);

    return [$dir, $jq, $ledger];
}

function jiraPreviewBody(bool $withoutMarkerBlock = false): string
{
    return "\nModel verdict.\n{expand:✅ Acceptance criteria}\nAll criteria are met.\n{expand}\n"
        . "{expand:✅ Findings from the code review}\n* Save !example.png|thumbnail!\n{screenshot:f-0123456789abcdef:head}\n{expand}"
        . ($withoutMarkerBlock ? '' : "\n{expand:Technical marker for AI agents}\n{agent-marker}\n{expand}");
}

/**
 * @param array<string,mixed> $page
 * @param array<string,mixed>|null $prior
 * @param array<string,string> $environment
 * @return array{int|null,string,string,string}
 */
function jiraPreviewPublish(array $page, ?array $prior = null, array $environment = [], bool $malformed = false, ?string $body = null): array
{
    [$dir, $jq, $ledger] = jiraPreviewCommands($page, $environment['PREVIOUS_UPLOAD'] ?? '');
    $arguments = ['--create'];

    if ($prior !== null) {
        file_put_contents($dir . '/prior', json_encode($prior, JSON_THROW_ON_ERROR));
        $arguments = ['--comment-id', '17', '--previous-adf', $dir . '/prior'];
    }

    $entry = dirname(__DIR__, 3) . '/skills/code-review-jira/scripts/upsert-comment.sh';
    $body ??= jiraPreviewBody($malformed);
    $process = new Process([$entry, '--summary', ...$arguments, 'TEST-1', '-'], $dir, [
        ...$environment,
        'AUDIT_TRAIL_FILE' => $ledger,
        'AUDIT_TRAIL_ROLE' => 'april',
        'FIXTURE' => $dir,
        'PATH' => $dir . PATH_SEPARATOR . (string) getenv('PATH'),
        'REAL_JQ' => trim($jq->getOutput()),
    ], $body);

    try {
        $process->run();
        expect(is_file($dir . '/leaked'))->toBeFalse();

        return [$process->getExitCode(), $process->getErrorOutput(), (string) file_get_contents($dir . '/calls'),
            is_file($dir . '/sent') ? (string) file_get_contents($dir . '/sent') : '',
        ];
    } finally {
        (new Process(['rm', '-rf', $dir]))->mustRun();
    }
}

test('a plain summary omits unused screenshot slots', function (): void {
    [$rc, $error, $calls, $sent] = jiraPreviewPublish(jiraSummaryPage([]));

    expect($rc)->toBe(0, $error)->and($error)->toContain('action=created id=17')
        ->and($calls)->not->toContain('comment update', 'comment delete', 'attachment')
        ->and($sent)->toContain('"expand"');
    expect($sent)->not->toContain('{screenshot:', '{agent-marker}', '"media"');
});

test('a summary gets the marker of the authenticated account in the slot of its last block', function (): void {
    [$rc, $error, , $sent] = jiraPreviewPublish(jiraSummaryPage([]));
    $marker = 'cr-comment:actor=' . substr(hash('sha256', 'qa@example.test'), 0, 16);
    /** @var array{content: list<array{type: string, attrs?: array{title: string}, content: list<array<string, mixed>>}>} $adf */
    $adf = json_decode($sent, associative: true, flags: JSON_THROW_ON_ERROR);
    $last = array_slice($adf['content'], -1)[0];
    $paragraph = ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $marker, 'marks' => [['type' => 'em']]]]];

    expect($rc)->toBe(0, $error)
        ->and($last['type'])->toBe('expand')
        ->and($last['attrs']['title'] ?? '')->toBe('Technical marker for AI agents')
        ->and($last['content'])->toBe([$paragraph])
        ->and(substr_count($sent, ':actor='))->toBe(1);
});

test('a source with the slot outside the last block or a marker already written is refused', function (string $search, string $replacement): void {
    [$rc, $error, $calls] = jiraPreviewPublish(jiraSummaryPage([]), body: str_replace($search, $replacement, jiraPreviewBody()));

    expect($rc)->toBe(1)->and($error)->toContain('technical template content outside its marker slot')
        ->and($calls)->not->toContain('comment create', 'comment update');
})->with([
    'a slot in a section' => ['All criteria are met.', "All criteria are met.\n{agent-marker}"],
    'a written marker in a section' => ['All criteria are met.', "All criteria are met.\n_cr-comment:actor=0123456789abcdef_"],
    'a written marker in the slot' => ["{agent-marker}\n{expand}", "_cr-comment:actor=0123456789abcdef_\n{expand}"],
]);

test('the retired byline never makes a source a summary', function (): void {
    $body = "AI Olympus · Model verdict.\n{expand:✅ Findings from the code review}\n* Save\n{expand}";
    [$rc, , $calls] = jiraPreviewPublish(jiraSummaryPage([]), body: $body);

    expect($rc)->toBe(1)->and($calls)->not->toContain('comment create', 'comment update');
});

test('an incomplete or unknown snapshot and an invalid explicit summary permit no write', function (string $case): void {
    $page = match ($case) {
        'incomplete' => jiraSummaryPage([], 1),
        'unknown' => ['results' => []],
        default => jiraSummaryPage([]),
    };
    [$rc, , $calls] = jiraPreviewPublish($page, malformed: $case === 'no marker block');

    expect($rc)->not->toBe(0)->and($calls)->not->toContain('comment create', 'comment update', 'comment delete');
})->with(['incomplete', 'unknown', 'no marker block']);

test('a refused or uncertain creation never issues a compensating write', function (string $failure): void {
    $environment = $failure === 'refused' ? ['CREATE_RC' => '1'] : ['READBACK' => 'missing'];
    [$rc, $error, $calls] = jiraPreviewPublish(jiraSummaryPage([]), environment: $environment);

    expect($rc)->toBe(3, $error)->and(substr_count($calls, 'comment create'))->toBe(1)
        ->and($calls)->not->toContain('comment delete', 'comment update', 'attachment');
})->with(['refused', 'unknown']);

test('losing the screenshot source after an uncertain upload blocks even a text-only fallback', function (): void {
    $intent = "april|time|note|jira attachment example.atlassian.net/TEST-1/missing.png|upload intent; no automatic retry\n";
    [$rc, $error, $calls] = jiraPreviewPublish(jiraSummaryPage([]), environment: ['PREVIOUS_UPLOAD' => $intent]);

    expect($rc)->toBe(3, $error)->and($calls)->not->toContain('comment create', 'attachment', 'comment update', 'comment delete');
});

test('a previously stored summary still blocks retry when the attachment proof becomes unavailable', function (bool $bold): void {
    [$first, , $originalCalls, $sent] = jiraPreviewPublish(jiraSummaryPage([]), environment: ['READBACK' => 'missing']);
    $addMedia = new Process(['jq', '--argjson', 'bold', $bold ? 'true' : 'false', <<<'JQ'
        "This change" as $caption
        | {type:"text", text:$caption} as $text
        | (.content[] | select(.attrs.title == "✅ Findings from the code review") | .content[]
            | select(.type == "bulletList") | .content[0].content) += [
            {type:"paragraph", content:[if $bold then ($text + {marks:[{type:"strong"}]}) else $text end]},
            {type:"mediaSingle", content:[{type:"media", attrs:{alt:$caption, type:"file"}}]}
          ]
        JQ,
    ], input: $sent);
    $addMedia->mustRun();
    $stored = json_decode($addMedia->getOutput(), associative: true, flags: JSON_THROW_ON_ERROR);
    [$retry, , $retryCalls] = jiraPreviewPublish(jiraSummaryPage([['id' => '17', 'author' => ['accountId' => 'qa'], 'body' => $stored]]));

    expect($first)->toBe(3)->and($retry)->toBe(3)
        ->and(substr_count($originalCalls . $retryCalls, 'comment create'))->toBe(1)
        ->and($retryCalls)->not->toContain('comment delete', 'comment update');
})->with([false, true]);

test('the one-time migration requires the retired byline, the original exact marker, account and unchanged body', function (string $case): void {
    $marker = 'cr-comment:actor=' . substr(hash('sha256', 'qa@example.test'), 0, 16) . ' lines=1234abcd';
    $body = jiraLegacyPreviewAdf($marker, $case === 'quoted');
    $prior = $case === 'edited' ? jiraLegacyPreviewAdf($marker . ',cafefeed') : $body;
    $account = match ($case) {
        'another account' => 'stranger',
        'missing account' => '',
        default => 'qa',
    };
    $author = ['accountId' => $account, 'emailAddress' => $case === 'another email' ? 'other@example.test' : 'qa@example.test'];
    [$rc, $error, $calls, $sent] = jiraPreviewPublish(
        jiraSummaryPage([['id' => '17', 'author' => $author, 'body' => $body]]),
        $prior,
        ['NO_ACTOR' => $case === 'missing authenticated account' ? '1' : '0'],
    );

    expect($rc)->toBe($case === 'retired byline' ? 0 : 3, $error)
        ->and(substr_count($calls, 'comment update'))->toBe($case === 'retired byline' ? 1 : 0)
        ->and($calls)->not->toContain('comment create', 'comment delete')
        ->and($sent)->when($case === 'retired byline', static fn ($sent) => $sent->toContain($marker));
})->with(['retired byline', 'another account', 'another email', 'missing account', 'missing authenticated account', 'quoted', 'edited']);

test('a current summary is never replaced through acli, with or without a matching readback', function (): void {
    $marker = 'cr-comment:actor=' . substr(hash('sha256', 'qa@example.test'), 0, 16);
    $current = jiraLegacyPreviewAdf($marker, byline: false);
    [$rc, $error, $calls, $sent] = jiraPreviewPublish(
        jiraSummaryPage([['id' => '17', 'author' => ['accountId' => 'qa', 'emailAddress' => 'qa@example.test'], 'body' => $current]]),
        $current,
    );

    expect($rc)->toBe(1)->and($error)->toContain('changes only through --operator-edit')
        ->and($calls)->not->toContain('comment update', 'comment create', 'comment delete')
        ->and($sent)->toBe('');
});

test('the public Jira publisher requires a bound dispatch and confirms its sole API operation', function (string $scenario): void {
    $fixture = dirname(__DIR__, 2) . '/Fixtures/jira-publication/contract.py';
    $process = new Process(['python3', '-B', $fixture, $scenario]);
    $process->setTimeout(90);
    $process->run();

    expect($process->getErrorOutput())->toBe('')
        ->and($process->getExitCode())->toBe(0);
})->with([
    'edit', 'legacy-byline', 'edit-lost', 'mismatched-readback', 'target', 'actor', 'issue', 'previous', 'foreign-comment', 'visibility',
    'no-context', 'wiki-change', 'manual', 'media', 'legacy-review', 'text', 'partial', 'head-moved', 'review-moved', 'review-before-comment',
    'sync', 'create-lost', 'upload-lost', 'concurrent', 'platform', 'platform-edit', 'jsm-unknown', 'unknown-project', 'sync-edit',
    'qa-flip', 'no-base', 'late-base', 'no-area', 'wrong-area', 'bad-sentence', 'sentence-mismatch',
    'rest-edit', 'rest-edit-stale', 'rest-edit-unchanged', 'rest-edit-with-media', 'rest-edit-with-inline-media', 'edit-answers',
    'rest-edit-add-media', 'rest-edit-protect-media', 'rest-edit-no-capture', 'edit-dropped-question',
    'edit-discussed-question', 'edit-discussed-unlinked', 'edit-discussed-no-evidence',
    'questions-one', 'questions-lost', 'questions-invalid', 'questions-stale', 'report-new', 'report-update', 'report-update-round',
    'report-link-comment', 'report-link-description', 'report-link-other', 'report-link-label', 'report-link-removed',
    'report-link-path', 'report-link-text-path',
]);

test('the Jira media probe binds the public attachment bytes and accepts only the exact media redirect', function (): void {
    $dir = dirname(__DIR__, 3) . '/skills/code-review-jira/scripts';
    $fixture = <<<'PY'
import hashlib
import struct
import zlib
from unittest.mock import patch
import jira_attachment_media as probe

def chunk(kind, data):
    return struct.pack('>I', len(data)) + kind + data + struct.pack('>I', zlib.crc32(kind + data))

image = (b'\x89PNG\r\n\x1a\n' + chunk(b'IHDR', struct.pack('>IIBBBBB', 32, 16, 8, 2, 0, 0, 0))
         + chunk(b'IDAT', zlib.compress(bytes((1 + 32 * 3) * 16))) + chunk(b'IEND', b''))
digest = hashlib.sha256(image).hexdigest()
item = {'id': '24', 'size': len(image)}
identity = 'da9acf8d-e3cf-468f-9910-0da5385562ed'
location = 'https://api.media.atlassian.com/file/' + identity + '/binary?token=private'
cases = [
    (image, 303, [location], True),
    (image[:-1], 303, [location], False),
    (image, 200, [location], False),
    (image, 303, [location, location], False),
    (image, 303, [location.replace('api.media.atlassian.com', 'outside.example')], False),
    (image, 303, [location.replace(identity, '24')], False),
]
for content, code, targets, accepted in cases:
    with patch.object(probe, 'public_get', side_effect=[(200, [], content), (code, targets, b'')]) as get:
        try:
            proof = probe.attachment_identity('example.atlassian.net', 'fake', item, digest)
            assert accepted and proof == {'id': identity, 'width': 32, 'height': 16}
        except probe.Unconfirmed:
            assert not accepted
        assert all(call.args[0] == 'example.atlassian.net' and call.args[1].startswith('/rest/api/3/attachment/content/24?') for call in get.call_args_list)

auth = 'Site: example.atlassian.net\nEmail: qa@example.test\n'
with patch.object(probe, 'run_cli', side_effect=[auth, '']), patch.object(probe, 'authorization_for') as credentials:
    try:
        probe.authenticated_identity()
        raise AssertionError('missing acli identity was accepted')
    except probe.Unconfirmed:
        credentials.assert_not_called()

view = {'key': 'TEST-1', 'id': '7', 'self': 'https://example.atlassian.net/rest/api/3/issue/7', 'fields': {'attachment': [
    {'id': '24', 'content': 'https://other-example.atlassian.net/rest/api/3/attachment/content/24'}
]}}
with patch.object(probe, 'run_cli', return_value=probe.json.dumps(view)):
    try:
        probe.attachment_inventory('TEST-1', 'example.atlassian.net')
        raise AssertionError('foreign attachment inventory was accepted')
    except probe.Unconfirmed:
        pass

backend = 'jira-prod-eu-33-as-3.prod.atl-paas.net'
view['self'] = f'https://{backend}/rest/api/3/issue/7'
view['fields']['attachment'][0]['content'] = f'https://{backend}/rest/api/3/attachment/content/24'
with patch.object(probe, 'run_cli', return_value=probe.json.dumps(view)):
    assert probe.attachment_inventory('TEST-1', 'example.atlassian.net', '7') == view['fields']['attachment']
    for wrong_number in (None, '8'):
        try:
            probe.attachment_inventory('TEST-1', 'example.atlassian.net', wrong_number)
            raise AssertionError('a shared service origin was used as tenant or issue authority')
        except probe.DestinationChanged:
            pass

PY;
    $process = new Process(['python3', '-B', '-c', $fixture], $dir);
    $process->run();

    expect($process->getErrorOutput())->toBe('')
        ->and($process->getExitCode())->toBe(0);
});

test('the one bounded file reader takes the mode bits it refuses from its caller', function (): void {
    $dir = dirname(__DIR__, 3) . '/skills/code-review-jira/scripts';
    $fixture = <<<'PY'
import os
import tempfile
from pathlib import Path
from jira_comment_api import private_bytes

root = Path(tempfile.mkdtemp()).resolve()
os.chmod(root, 0o700)
try:
    for mode, policy, accepted in ((0o600, "private", True), (0o644, "private", False), (0o644, "wiki", True), (0o664, "wiki", False)):
        target = root / 'file'
        target.write_bytes(b'value')
        os.chmod(target, mode)
        try:
            assert private_bytes(target, 16, policy) == b'value' and accepted
        except ValueError:
            assert not accepted
        target.unlink()
    (root / 'real').write_bytes(b'value')
    os.chmod(root / 'real', 0o600)
    (root / 'link').symlink_to(root / 'real')
    try:
        private_bytes(root / 'link', 16)
        raise AssertionError('a symbolic link was followed')
    except ValueError:
        pass
finally:
    for entry in root.iterdir():
        entry.unlink()
    root.rmdir()
PY;
    $process = new Process(['python3', '-B', '-c', $fixture], $dir);
    $process->run();

    expect($process->getErrorOutput())->toBe('')
        ->and($process->getExitCode())->toBe(0);
});

test('only independently verified captures at unambiguous accepted finding locations survive selection', function (): void {
    $dir = dirname(__DIR__, 3) . '/skills/code-review-jira/scripts';
    $fixture = <<<'PY'
import importlib.util
import io
import json
import tempfile
from contextlib import ExitStack, redirect_stderr
from pathlib import Path
from unittest.mock import patch

spec = importlib.util.spec_from_file_location('prepare', 'jira_review_selection.py')
prepare = importlib.util.module_from_spec(spec)
spec.loader.exec_module(prepare)
pr, head = 'https://github.com/example/project/pull/7', 'a' * 40
binding = {'site': 'example.atlassian.net', 'key': 'TEST-1', 'account': 'qa'}
sentences = {'observed': 'Uložení selhalo.', 'observed_review': 'The save failed.'}
entries = [dict(sentences, finding_id=fid, finding_type='bug', state='head', file=fid + '.png') for fid in ('unique', 'ambiguous', 'unverified')]
captures = [dict(entry, do_not_file_publicly=False, step='Save', viewport='desktop', verdict='failed', kind='ui',
                 own_pixels=True, secret_free=True, regression=False,
                 visually_verified=entry['finding_id'] != 'unverified', revision=head, sha256='1' * 64, prefix={'cs': 'HEAD', 'en': 'HEAD'})
            for entry in entries]
records = [dict(finding_id=fid, revision=head, status='new', security=False, file='orders.php', line=line)
           for fid, line in [('unique', 2), ('ambiguous', 3), ('other', 3), ('unverified', 4)]]
refusal = 'the finding text does not name its area and versions once in a parenthesis such as (Order export · HEAD)'
qa = dict(jira_source='https://example.atlassian.net/browse/TEST-1', target=pr, reviewed_head=head, captures=captures, approved=captures[:1],
          refused=[dict(finding_id='ambiguous', reason=refusal)])
report = '## Interactive testing\n| Save | desktop | Failed | error |\n'
def read(*args):
    if args[:2] == ('git', 'rev-parse'): return '/repo'
    if args[0] == 'bash' and 'evidence' in args: return json.dumps(qa)
    if args[0] == 'bash' and 'manifest' in args: return json.dumps({'accepted': entries})
    if args[:2] == ('gh', 'api'): return 'release'
    return ''

with tempfile.TemporaryDirectory() as work, ExitStack() as patching:
    def mock(name, **options):
        return patching.enter_context(patch.object(prepare, name, **options))
    mock('run_cli', side_effect=read)
    mock('current_head')
    mock('current_review', return_value={'body': ''})
    mock('accepted_records', return_value=(records, report))
    mock('finding_item', return_value={'content': [{'content': [{'text': 'Save fails'}]}]})
    mock('canonical_png', return_value=b'marked page')
    asset = mock('reviewed_asset')
    *_, default, pairs = prepare.selection(binding, 'run', 'run.screenshots.json', {'content': []}, Path(work), approval='2' * 64)
    assert default == 'release' and [p[0] for p in pairs] == ['unique'] and asset.call_count == 1
    assert pairs[0][8] == 'HEAD – Uložení selhalo.'
    assert pairs[0][4:6] == (b'marked page', '1' * 64)
    assert asset.call_args.args[-1] == b'marked page'
    qa['captures'][0]['observed'] = 'Jiná věta.'
    qa['approved'] = captures[:1]
    try:
        prepare.selection(binding, 'run', 'run.screenshots.json', {'content': []}, Path(work), approval='2' * 64)
        raise AssertionError('a manifest sentence that differs from the independent capture was accepted')
    except prepare.Unconfirmed:
        pass
    qa['captures'][0]['observed'] = sentences['observed']
    entries.extend(dict(sentences, finding_id=fid, finding_type='bug', state='head', file=fid + '.png')
                   for fid in ('f-0123456789abcdef', 'r-0123456789abcdef'))
    stderr = io.StringIO()
    with redirect_stderr(stderr):
        prepare.selection(binding, 'run', 'run.screenshots.json', {'content': []}, Path(work), approval='2' * 64)
    refusals = {line.split(' ')[2]: line for line in stderr.getvalue().splitlines() if line.startswith('Jira media: ') and ' (head): ' in line}
    assert 'an f- id is made up by the tester and never matches the record' in refusals['f-0123456789abcdef']
    assert 'is not a new, non-security finding of the reviewed head in the published review record' in refusals['r-0123456789abcdef']
    assert 'made up by the tester' not in refusals['r-0123456789abcdef']
    del entries[-2:]
    cs = prepare.selection(binding, 'run', 'run.screenshots.json', {'content': [{'type': 'expand', 'attrs': {'title': '⚠️ Nálezy z kontroly kódu'}}]},
                           Path(work), approval='2' * 64)[-1]
    assert cs[0][8] == 'HEAD – Uložení selhalo.'
# A later trusted comment can supersede an otherwise valid, current native review.
from subprocess import check_output
native = dict(id=7,body='<!-- cr-comment:actor=qa -->',state='APPROVED',commit_id=head,
              submitted_at='2026-11-20T10:00:00Z',user={'login':'qa'},author_association='MEMBER')
newer = dict(id=8,body='<!-- cr-comment:actor=qa -->',created_at='2026-11-21T10:00:00Z',user={'login':'qa'},author_association='MEMBER')
def reports(*args):
    if args[0] == 'jq': return check_output(args).decode()
    return json.dumps([[native] if '/reviews?' in args[-1] else [newer]])
with tempfile.TemporaryDirectory() as work, patch.object(prepare, 'run_cli', side_effect=reports):
    try:
        prepare.current_review('example/project','7',head,Path(work))
        raise AssertionError('superseded review accepted')
    except prepare.StaleReview:
        pass
with patch.object(prepare, 'current_head', return_value=None), patch.object(prepare, 'current_review', return_value=newer):
    try:
        prepare.revalidate(pr,'TEST-1',head,'example/project','7',native,Path('.'))
        raise AssertionError('summary from a superseded review was accepted')
    except prepare.StaleReview:
        pass

PY;
    $process = new Process(['python3', '-B', '-c', $fixture], $dir);
    $process->run();

    $reason = 'the finding text does not name its area and versions once in a parenthesis such as (Order export · HEAD)';

    expect($process->getErrorOutput())->toContain(
        'Jira media: unverified (head): the independent evidence approves 0 captures of the head state of unverified',
    )
        ->and($process->getErrorOutput())->toContain('Jira media: ambiguous: ' . $reason . '; the finding stays text only')
        ->and($process->getExitCode())->toBe(0);
});

test('a finding the review marks as a security finding never gets a screenshot, even with an approved capture', function (): void {
    $dir = dirname(__DIR__, 3) . '/skills/code-review-jira/scripts';
    $fixture = <<<'PY'
import importlib.util
import json
import tempfile
from contextlib import ExitStack
from pathlib import Path
from unittest.mock import patch

spec = importlib.util.spec_from_file_location('prepare', 'jira_review_selection.py')
prepare = importlib.util.module_from_spec(spec)
spec.loader.exec_module(prepare)
pr, head = 'https://github.com/example/project/pull/7', 'a' * 40
binding = {'site': 'example.atlassian.net', 'key': 'TEST-1', 'account': 'qa'}
entry = dict(finding_id='token', finding_type='bug', state='head', file='token.png', observed='Uložení selhalo.', observed_review='The save failed.')
capture = dict(entry, do_not_file_publicly=False, step='Save', viewport='desktop', verdict='failed', kind='ui', own_pixels=True, secret_free=True,
               regression=False, visually_verified=True, revision=head, sha256='1' * 64, prefix={'cs': 'HEAD', 'en': 'HEAD'})
records = [dict(finding_id='token', revision=head, status='new', security=True, file='orders.php', line=2)]
qa = dict(jira_source='https://example.atlassian.net/browse/TEST-1', target=pr, reviewed_head=head, captures=[capture], approved=[capture], refused=[])
report = '## Interactive testing\n| Save | desktop | Failed | error |\n'
def read(*args):
    if args[0] == 'bash' and 'evidence' in args: return json.dumps(qa)
    if args[0] == 'bash' and 'manifest' in args: return json.dumps({'accepted': [entry]})
    if args[:2] == ('gh', 'api'): return 'release'
    return ''

with tempfile.TemporaryDirectory() as work, ExitStack() as patching:
    def mock(name, **options):
        return patching.enter_context(patch.object(prepare, name, **options))
    mock('run_cli', side_effect=read)
    mock('accepted_records', return_value=(records, report))
    item = mock('finding_item', return_value={'content': [{'content': [{'text': 'Token is logged'}]}]})
    mock('canonical_png', return_value=b'marked page')
    asset = mock('reviewed_asset')
    try:
        prepare.selection(binding, 'run', 'run.screenshots.json', {'content': []}, Path(work), approval='2' * 64,
                          source=(pr, head, 'example/project', '7', {'body': ''}))
        raise AssertionError('a screenshot was selected for a security finding')
    except prepare.Unconfirmed as reason:
        assert 'no matching verified capture' in str(reason)
    assert item.call_count == 0 and asset.call_count == 0

    records[0]['security'] = False
    pairs = prepare.selection(binding, 'run', 'run.screenshots.json', {'content': []}, Path(work), approval='2' * 64,
                              source=(pr, head, 'example/project', '7', {'body': ''}))[-1]
    assert [p[0] for p in pairs] == ['token'] and asset.call_count == 1
PY;
    $process = new Process(['python3', '-B', '-c', $fixture], $dir);
    $process->run();

    expect($process->getErrorOutput())->toContain('Jira media: token (head): finding_id token is not a new, non-security finding of the reviewed head')
        ->and($process->getExitCode())->toBe(0);
});

test('the Jira media selection downloads the binary asset with the plain raw type and names a link line that differs from the record', function (): void {
    $dir = dirname(__DIR__, 3) . '/skills/code-review-jira/scripts';
    $fixture = <<<'PY'
import importlib.util
from pathlib import Path
from unittest.mock import patch

spec = importlib.util.spec_from_file_location('prepare', 'jira_review_selection.py')
prepare = importlib.util.module_from_spec(spec)
spec.loader.exec_module(prepare)
pr, head, data = 'https://github.com/example/project/pull/7', 'a' * 40, b'crop'

# The binary body of the reviewed asset is fetched with the plain raw media type.
capture = dict(prefix={'cs': 'HEAD', 'en': 'HEAD'}, observed_review='The save failed.')
entry = dict(finding_id='r-0123456789abcdef', state='head')
url = 'https://github.com/example/project/blob/' + 'b' * 40 + '/pr-7/' + head[:12] + '-r-0123456789abcdef-head.png?raw=true'
body = '**HEAD – The save failed.**\n![HEAD – The save failed.](' + url + ')'
calls = []
def cli(*args):
    calls.append(args)
    return str(len(data)) if args[:2] == ('gh', 'api') else ''
def raw(*args, **options):
    calls.append(args)
    return data
with patch.object(prepare, 'run_cli', side_effect=cli), patch.object(prepare, 'run_bytes', side_effect=raw):
    prepare.reviewed_asset(body, pr, 'example/project', '7', head, entry, capture, data)
download = [call for call in calls if call[-2:-1] == ('-H',)]
assert len(download) == 1 and download[0][-1] == 'Accept: application/vnd.github.raw', download

# A summary item that links another line than the record names both lines.
link = 'https://github.com/example/project/pull/7/files#diff-aaR'
def paragraph(line):
    return {'type': 'paragraph', 'content': [{'type': 'text', 'text': '🔴 '}, {'type': 'text', 'text': '(bug): Saving fails. '},
                                             {'type': 'text', 'text': 'orders.php:' + str(line),
                                              'marks': [{'type': 'link', 'attrs': {'href': link + str(line)}}]}]}
def summary(line):
    return {'content': [{'type': 'expand', 'attrs': {'title': '⚠️ Findings from the code review'},
                         'content': [{'type': 'bulletList', 'content': [{'type': 'listItem', 'content': [paragraph(line)]}]}]}]}
record = dict(file='orders.php', line=384)
with patch.object(prepare, 'run_cli', side_effect=lambda *args: link + '384\n'):
    assert prepare.finding_item(summary(384), pr, head, record, 'bug')['content'][0] == paragraph(384)
    try:
        prepare.finding_item(summary(387), pr, head, record, 'bug')
        raise AssertionError('a summary item that links another line was accepted')
    except prepare.Unconfirmed as reason:
        assert 'the finding link line does not match the record line' in str(reason), str(reason)
        assert 'orders.php:384' in str(reason) and link + '387' in str(reason), str(reason)
PY;
    $process = new Process(['python3', '-B', '-c', $fixture], $dir);
    $process->run();

    expect($process->getErrorOutput())->toBe('')
        ->and($process->getExitCode())->toBe(0);
});

test('attachment credential files reject exposed permissions and symbolic links before reading', function (): void {
    $dir = dirname(__DIR__, 3) . '/skills/code-review-jira/scripts';
    $fixture = <<<'PY'
import os
import subprocess
import sys
import tempfile
from pathlib import Path

with tempfile.TemporaryDirectory() as temp:
    base = Path(temp).resolve()
    private = base / 'profile'
    private.mkdir(mode=0o700)
    token = private / 'credential'
    token.write_bytes(b'mock-token\n')
    token.chmod(0o600)
    link = base / 'link'
    link.symlink_to(token)
    linked_dir = base / 'linked-dir'
    linked_dir.symlink_to(private, target_is_directory=True)
    for path, mode, allowed in [(token, 0o600, True), (token, 0o640, False), (link, 0o600, False), (linked_dir / token.name, 0o600, False)]:
        token.chmod(mode)
        command = [str(Path.home() / '.local/bin/ai-agent-policy'), 'tracker-input', 'attachment-credential', '8192', str(path)]
        result = subprocess.run(command, capture_output=True)
        assert (result.returncode == 0) == allowed and result.stdout == (b'mock-token' if allowed else b'')
        assert b'mock-token' not in result.stderr
PY;
    $process = new Process(['python3', '-B', '-c', $fixture], $dir);
    $process->run();

    expect($process->getErrorOutput())->toBe('')
        ->and($process->getExitCode())->toBe(0);
});

test('only the matching actionable finding receives verified media and an uncertain upload is never repeated', function (): void {
    $dir = dirname(__DIR__, 3) . '/skills/code-review-jira/scripts';
    $fixture = <<<'PY'
import hashlib
import os
import tempfile
from pathlib import Path
from unittest.mock import patch
import jira_review_media as media
from jira_attachment_media import Unconfirmed

def item(name):
    return {'type': 'listItem', 'content': [{'type': 'paragraph', 'content': [{'type': 'text', 'text': name}]}]}

bug, security = item('(bug): Save'), item('(security): Save')
doc = {'content': [{'type': 'expand', 'attrs': {'title': '⚠️ Findings from the code review'},
                    'content': [{'type': 'bulletList', 'content': [security, bug]}]}]}
matched = media.find_item(doc, lambda p: p['content'][0]['text'].endswith('Save'))
assert matched is bug
verified = {'id': 'da9acf8d-e3cf-468f-9910-0da5385562ed', 'attachment_id': '17', 'width': 120, 'height': 80}
caption = 'Po změně (HEAD) – Odeslání selhalo.'
media.attach_media(matched, verified, caption)
assert len(security['content']) == 1
assert matched['content'][1]['content'] == [{'type': 'text', 'text': caption, 'marks': [{'type': 'strong'}]}]
assert matched['content'][2]['content'][0]['attrs']['id'] == verified['id']
assert matched['content'][2]['content'][0]['attrs']['alt'] == caption
assert 'attachment_id' not in matched['content'][2]['content'][0]['attrs']

# The finding of the tuned shape: the severity icon, the coloured type, and the paragraphs How to fix and the decision.
def label(text):
    return {'type': 'paragraph', 'content': [{'type': 'text', 'text': text, 'marks': [{'type': 'strong'}]}, {'type': 'text', 'text': ' x'}]}

tuned = {'type': 'listItem', 'content': [
    {'type': 'paragraph', 'content': [{'type': 'text', 'text': '🔴 '},
                                      {'type': 'text', 'text': '(bug):',
                                       'marks': [{'type': 'strong'}, {'type': 'textColor', 'attrs': {'color': '#ae2e24'}}]},
                                      {'type': 'text', 'text': ' Send'}]},
    label('Jak opravit:'), label('Opravit v tomhle ticketu:')]}
doc['content'][0]['content'][0]['content'].append(tuned)
assert media.find_item(doc, lambda p: p['content'][-1]['text'].endswith('Send')) is tuned
media.attach_media(tuned, verified, 'Před změnou (BASE) – A.')
media.attach_media(tuned, verified, 'Po změně (HEAD) – B.')
assert [n['content'][0]['text'] for n in tuned['content'] if n['type'] == 'paragraph'] == [
    '🔴 ', 'Před změnou (BASE) – A.', 'Po změně (HEAD) – B.', 'Jak opravit:', 'Opravit v tomhle ticketu:']
assert [n['type'] for n in tuned['content']][1:5] == ['paragraph', 'mediaSingle', 'paragraph', 'mediaSingle']

import jira_review_selection as selection
capture = {'prefix': {'cs': 'Před změnou (BASE)', 'en': 'Before the change (BASE)'},
           'observed': 'Zásilka přešla do stavu Odesláno.', 'observed_review': 'The delivery moved to Sent.'}
assert selection.caption(capture, 'observed', 'cs') == 'Před změnou (BASE) – Zásilka přešla do stavu Odesláno.'
assert selection.caption(capture, 'observed_review', 'en') == 'Before the change (BASE) – The delivery moved to Sent.'
assert media.review_language({'content': [{'type': 'expand', 'attrs': {'title': '⚠️ Nálezy z kontroly kódu'}}]}) == 'cs'
assert media.review_language({'content': [{'type': 'expand', 'attrs': {'title': '✅ Findings from the code review'}}]}) == 'en'
assert media.review_language({'content': [{'type': 'paragraph'}]}) == 'en'

commit, url_data = 'c' * 40, b'canonical-crop'
entry = {'finding_id': 'f-0123456789abcdef', 'state': 'base'}
asset = 'https://github.com/o/r/blob/' + commit + '/pr-7/' + 'a' * 12 + '-f-0123456789abcdef-base.png?raw=true'
def shown(text, bold=True, alt=None):
    return ('**' + text + '**\n' if bold else '') + '![' + (alt or text) + '](' + asset + ')'
def check_asset(body):
    with patch.object(selection, 'run_cli', side_effect=['', str(len(url_data))]), patch.object(selection, 'run_bytes', return_value=url_data):
        selection.reviewed_asset(body, 'https://github.com/o/r/pull/7', 'o/r', '7', 'a' * 40, entry, capture, url_data)
for text in ('Před změnou (BASE) – The delivery moved to Sent.', 'Before the change (BASE) – The delivery moved to Sent.'):
    check_asset(shown(text))
sent = 'Before the change (BASE) – The delivery moved to Sent.'
for broken in (shown(sent, bold=False), shown(sent, alt='Default branch (master)'), shown('Default branch (master)'),
               shown(sent) + '\n\n' + shown(sent)):
    try:
        check_asset(broken)
        raise AssertionError('a review image without its exact bold caption was accepted')
    except Unconfirmed:
        pass

with tempfile.TemporaryDirectory() as temp:
    root = Path(temp).resolve()
    run = root / '.codex/run'
    run.mkdir(parents=True)
    ledger = run / 'example.audit'
    ledger.touch(mode=0o600)
    data = b'canonical-crop'
    digest = hashlib.sha256(data).hexdigest()
    def audit(file, target, code, detail):
        with file.open('a') as out:
            out.write(f'april|time|note|{target}|write failed (exit {code}); {detail}; the remote state was not verified\n')
    with patch.dict(os.environ, {'AUDIT_TRAIL_FILE': str(ledger)}), patch.object(media, 'run_cli', return_value=str(root)), \
         patch.object(media, 'authenticated_identity', return_value=('example.atlassian.net', 'qa', 'fixture')), \
         patch.object(media, 'attachment_inventory', return_value=[]), patch.object(media, 'audit_record', side_effect=audit), \
         patch.object(media, 'check_api_actor'), patch.object(media, 'upload', side_effect=TimeoutError) as upload:
        missing = {'id':'17','size':len(data),'filename':'approved.png','mimeType':'image/png','author':{'accountId':'foreign'}}
        for inventory in ([], [], OSError(), [missing]):
            with patch.object(media, 'attachment_inventory', side_effect=[inventory]):
                try:
                    media.confirmed_file('TEST-1', 'example', 'approved.png', data, digest, ('example.atlassian.net', 'qa'), '123')
                    raise AssertionError('unconfirmed upload succeeded')
                except media.UncertainWrite:
                    pass
        upload.assert_called_once_with('example.atlassian.net', '123', 'fixture', 'approved.png', data)

with patch.object(media.http.client, 'HTTPSConnection') as connection:
    for invalid in ('TEST-1', '', '0', None):
        try:
            media.upload('example.atlassian.net', invalid, 'fixture', 'approved.png', b'crop')
            raise AssertionError('invalid issue ID reached the transport')
        except Unconfirmed:
            pass
    connection.assert_not_called()
    connection.return_value.request.side_effect = TimeoutError
    try:
        media.upload('example.atlassian.net', '123', 'fixture', 'approved.png', b'crop')
    except TimeoutError:
        pass
    assert connection.return_value.request.call_args.args == ('POST', '/rest/api/3/issue/123/attachments')
PY;
    $process = new Process(['python3', '-B', '-c', $fixture], $dir);
    $process->run();

    expect($process->getErrorOutput())->toBe('')
        ->and($process->getExitCode())->toBe(0);
});
