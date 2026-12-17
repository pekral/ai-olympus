<?php

declare(strict_types = 1);

use Symfony\Component\Process\Process;

/**
 * @return array{commentsComplete: bool, commentParentsComplete: bool, comments: list<array<string, mixed>>}
 */
function trackerReportTimeline(string $tracker, string $head): array
{
    $actor = 'reviewer';
    $body = $tracker === 'jira'
        ? "Earlier report\ncr-comment:actor=abcdef0123456789 head={$head}"
        : "Earlier report\n<!-- cr-comment:actor={$actor} -->\n<!-- cr-report-head:{$head} -->";

    return [
        'commentParentsComplete' => true,
        'comments' => [
            [
                'author' => $actor,
                'authorAccountId' => $actor,
                'authorAssociation' => 'MEMBER',
                'authorKind' => 'human',
                'body' => $body,
                'createdAt' => '2026-11-26T14:23:00+01:00',
                'id' => '17',
                'parentId' => null,
                'updatedAt' => '2026-12-05T12:00:00Z',
            ],
        ],
        'commentsComplete' => true,
    ];
}

test('review-only publication selects the write from the authenticated report timeline', function (
    string $scenario,
    string $mode,
    string $reason,
    string $tracker = 'jira',
    array $feedbackIds = [],
): void {
    $head = str_repeat('a', 40);
    $source = trackerReportTimeline($tracker, $head);
    $pr = ['headRefOid' => $head, 'commitsComplete' => true,
        'commits' => [['oid' => $head, 'committedDate' => '2026-11-26T12:00:00Z']],
    ];
    $reply = [...$source['comments'][0],
        'author' => 'maintainer',
        'authorAccountId' => 'maintainer',
        'body' => 'I agree.',
        'createdAt' => '2026-11-27T15:06:00+01:00',
        'id' => '18',
        'parentId' => '17',
    ];
    $topLevel = [...$reply, 'id' => '19', 'parentId' => null, 'body' => 'Please check the revised criteria.',
        'createdAt' => '2026-12-03T12:08:00+01:00',
    ];
    $newCommit = ['oid' => str_repeat('b', 40), 'committedDate' => '2026-11-26T12:05:00Z'];
    $options = [];

    switch ($scenario) {
        case 'case-regression':
            $pr['headRefOid'] = $newCommit['oid'];
            $pr['commits'][] = $newCommit;
            $source['comments'][] = $topLevel;

            break;

        case 'top-level':
            $source['comments'][] = $topLevel;

            break;

        case 'reply':
            $source['comments'][] = $reply;

            break;

        case 'reply-and-top-level':
            $source['comments'][] = $topLevel;
            $source['comments'][] = $reply;

            break;

        case 'reply-without-parent':
            unset($reply['parentId']);
            $source['comments'][] = $reply;

            break;

        case 'other-thread':
            $source['comments'][] = [...$reply, 'parentId' => '12'];

            break;

        case 'operator-without-marker':
            $source['comments'][] = [...$topLevel, 'author' => 'reviewer', 'authorAccountId' => 'reviewer'];

            break;

        case 'agent-comment':
            unset($topLevel['authorKind']);
            $source['comments'][] = [...$topLevel, 'body' => "Status\n<!-- review-state:actor=reviewer -->"];

            break;

        case 'bot-comment':
            $source['comments'][] = [...$topLevel, 'authorKind' => 'bot'];

            break;

        case 'unknown-author-kind':
            unset($topLevel['authorKind']);
            $source['comments'][] = $topLevel;

            break;

        case 'earlier-comment':
            $source['comments'][] = [...$topLevel, 'createdAt' => '2026-11-20T10:00:00Z'];

            break;

        case 'commit':
            $pr['commits'][0]['committedDate'] = '2026-11-27T10:00:00Z';

            break;

        case 'new-head':
            $pr['headRefOid'] = $newCommit['oid'];
            $pr['commits'][] = $newCommit;

            break;

        case 'unverified-parents':
            $pr['headRefOid'] = $newCommit['oid'];
            $pr['commits'][] = $newCommit;
            $source['commentParentsComplete'] = false;
            unset($source['comments'][0]['parentId']);

            break;

        case 'incomplete-comments':
            $source['commentsComplete'] = false;

            break;

        case 'incomplete-first-inventory':
            $source['comments'][0]['authorAccountId'] = 'other';
            $source['commentsComplete'] = false;

            break;

        case 'incomplete-commits':
            $pr['commitsComplete'] = false;

            break;

        case 'incomplete-time':
            $source['comments'][] = [...$reply, 'createdAt' => '2026-11-27T15:06:00'];

            break;

        case 'same-time':
            $source['comments'][] = [...$reply, 'createdAt' => $source['comments'][0]['createdAt']];

            break;

        case 'duplicate-id':
            $source['comments'][] = [...$reply, 'id' => '17'];

            break;

        case 'missing-head-marker':
            $source['comments'][0]['body'] = 'Earlier report' . "\ncr-comment:actor=abcdef0123456789";

            break;

        case 'foreign-author':
            $source['comments'][0]['authorAccountId'] = 'other';

            break;

        case 'github-foreign-association':
            $source['comments'][0]['authorAssociation'] = 'NONE';

            break;

        case 'known-questions':
            $source['comments'][] = [...$topLevel, 'author' => 'reviewer', 'authorAccountId' => 'reviewer'];
            $options = ['--questions-id', '19'];

            break;

        case 'header':
            $source['comments'][0]['body'] = "Earlier report\n**Reviewed revision:** {$head}\n<!-- cr-comment:actor=reviewer -->";

            break;
    }

    $sourcePath = tempnam(sys_get_temp_dir(), 'report-source-');
    $prPath = tempnam(sys_get_temp_dir(), 'report-pr-');
    assert($sourcePath !== false && $prPath !== false);

    try {
        file_put_contents($sourcePath, json_encode($source, JSON_THROW_ON_ERROR));
        file_put_contents($prPath, json_encode($pr, JSON_THROW_ON_ERROR));

        $script = dirname(__DIR__, 2) . '/commands/_shared/review-carry-forward.sh';
        $process = new Process(['bash', $script, 'report-mode', '--tracker', $tracker, '--source-json', $sourcePath,
            '--pr-json', $prPath, '--actor', 'reviewer', '--marker-actor', 'abcdef0123456789', ...$options,
        ]);
        $process->mustRun();
        $decision = (array) json_decode($process->getOutput(), associative: true, flags: JSON_THROW_ON_ERROR);
        expect($decision['report'])->toBe($mode)
            ->and($decision['reason'])->toBe($reason)
            ->and($decision['feedbackIds'])->toBe($feedbackIds);

        if ($mode !== 'hold') {
            expect($decision['previousReportId'])->toBe($reason === 'no-trusted-report' ? null : '17');
        }
    } finally {
        unlink($sourcePath);
        unlink($prPath);
    }
})->with([
    'a bot comment is not feedback' => ['bot-comment', 'update', 'no-feedback'],
    'a comment at the report time holds the existing report' => ['same-time', 'hold', 'timeline-unverified'],
    'a comment before the report is not feedback' => ['earlier-comment', 'update', 'no-feedback'],
    'a comment without an account type holds the existing report' => ['unknown-author-kind', 'hold', 'timeline-unverified'],
    'a commit newer than the report updates the same report' => ['commit', 'update', 'newer-commit'],
    'a different head updates the same report' => ['new-head', 'update', 'head-changed'],
    'a flat GitHub comment starts a new report' => ['top-level', 'new', 'feedback-after-report', 'github', ['19']],
    'a GitHub reply starts a new report' => ['reply', 'new', 'feedback-after-report', 'github', ['18']],
    'a GitHub report without feedback remains the update target' => ['no-feedback', 'update', 'no-feedback', 'github'],
    'a human top-level comment starts a new report' => ['top-level', 'new', 'feedback-after-report', 'jira', ['19']],
    'an agent comment is not feedback' => ['agent-comment', 'update', 'no-feedback'],
    'an incomplete first inventory never creates a report' => ['incomplete-first-inventory', 'hold', 'timeline-unverified'],
    'an unmarked comment of the shared account is feedback' => ['operator-without-marker', 'new', 'feedback-after-report', 'jira', ['19']],
    'a reply in the report thread starts a new report' => ['reply', 'new', 'feedback-after-report', 'jira', ['18']],
    'a reply to a different root starts a new report' => ['other-thread', 'new', 'feedback-after-report', 'jira', ['18']],
    'a reply without parent metadata starts a new report' => ['reply-without-parent', 'new', 'feedback-after-report', 'jira', ['18']],
    'a report without feedback remains the update target' => ['no-feedback', 'update', 'no-feedback'],
    'duplicate comment IDs hold the existing report' => ['duplicate-id', 'hold', 'timeline-unverified'],
    'every feedback comment is listed in time order' => ['reply-and-top-level', 'new', 'feedback-after-report', 'jira', ['18', '19']],
    'feedback on a new head starts a new report' => ['case-regression', 'new', 'feedback-after-report', 'jira', ['19']],
    'legacy report without a revision holds the existing report' => ['missing-head-marker', 'hold', 'timeline-unverified'],
    'missing comment pages holds the existing report' => ['incomplete-comments', 'hold', 'timeline-unverified'],
    'missing commits holds the existing report' => ['incomplete-commits', 'hold', 'timeline-unverified'],
    'missing parent metadata without feedback does not hold' => ['unverified-parents', 'update', 'head-changed'],
    'someone else copies the Jira marker' => ['foreign-author', 'new', 'no-trusted-report'],
    'the canonical header can bind the GitHub head' => ['header', 'update', 'no-feedback', 'github'],
    'the recorded standalone machine question is not feedback' => ['known-questions', 'update', 'no-feedback'],
    'timestamp without a timezone holds the existing report' => ['incomplete-time', 'hold', 'timeline-unverified'],
    'untrusted GitHub actor association' => ['github-foreign-association', 'new', 'no-trusted-report', 'github'],
]);
