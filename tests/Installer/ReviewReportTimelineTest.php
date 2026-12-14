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
    $item = [
        'author' => $actor,
        'authorAccountId' => $actor,
        'authorAssociation' => 'MEMBER',
        'authorKind' => 'human',
        'body' => $body,
        'createdAt' => '2026-11-26T14:23:00+01:00',
        'id' => '17',
        'parentId' => null,
        'updatedAt' => '2026-12-05T12:00:00Z',
    ];

    return [
        'commentParentsComplete' => true,
        'comments' => [$item, [...$item,
            'body' => 'I agree.',
            'createdAt' => '2026-11-27T15:06:00+01:00',
            'id' => '18',
            'parentId' => '17',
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
    array $replyIds = ['18'],
): void {
    $head = str_repeat('a', 40);
    $source = trackerReportTimeline($tracker, $head);
    $pr = ['headRefOid' => $head, 'commitsComplete' => true,
        'commits' => [['oid' => $head, 'committedDate' => '2026-11-26T12:00:00Z']],
    ];
    $extra = [...$source['comments'][1], 'id' => '19', 'parentId' => null, 'body' => 'Please check the revised criteria.',
        'createdAt' => '2026-12-03T12:08:00+01:00',
    ];
    $options = [];
    $threadPages = null;

    switch ($scenario) {
        case 'case-regression':
            $pr['headRefOid'] = str_repeat('b', 40);
            $pr['commits'][] = ['oid' => $pr['headRefOid'], 'committedDate' => '2026-12-04T10:00:00Z'];
            $source['comments'][] = $extra;

            break;

        case 'top-level':
            $source['comments'][] = $extra;

            break;

        case 'unknown-author-kind':
            unset($extra['authorKind']);
            $source['comments'][] = $extra;

            break;

        case 'commit':
            $pr['commits'][0]['committedDate'] = '2026-11-27T10:00:00Z';

            break;

        case 'new-head':
            $pr['headRefOid'] = str_repeat('b', 40);
            $pr['commits'][] = ['oid' => $pr['headRefOid'], 'committedDate' => '2026-11-26T12:05:00Z'];

            break;

        case 'missing-parent':
            unset($source['comments'][1]['parentId']);

            break;

        case 'unverified-parents':
            $source['commentParentsComplete'] = false;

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

        case 'other-thread':
            $source['comments'][1]['parentId'] = '12';

            break;

        case 'no-replies':
            array_pop($source['comments']);

            break;

        case 'incomplete-time':
            $source['comments'][1]['createdAt'] = '2026-11-27T15:06:00';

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
            $source['comments'][] = $extra;
            $options = ['--questions-id', '19'];

            break;

        case 'connector':
        case 'partial-connector':
            $source['commentParentsComplete'] = false;
            $source['comments'][1]['parentId'] = null;
            $threadPages = [
                ['data' => ['startAt' => 0, 'isLast' => false, 'total' => 2, 'comments' => [['id' => '17']]]],
                ['data' => ['startAt' => 1, 'isLast' => true, 'total' => 2, 'comments' => [['id' => '18', 'parentId' => 17]]]],
            ];

            if ($scenario === 'partial-connector') {
                array_pop($threadPages);
            }

            break;

        case 'header':
            $source['comments'][0]['body'] = "Earlier report\n**Reviewed revision:** {$head}\n<!-- cr-comment:actor=reviewer -->";

            break;
    }

    $sourcePath = tempnam(sys_get_temp_dir(), 'report-source-');
    $prPath = tempnam(sys_get_temp_dir(), 'report-pr-');
    $threadsPath = tempnam(sys_get_temp_dir(), 'report-thread-');
    assert($sourcePath !== false && $prPath !== false && $threadsPath !== false);

    try {
        file_put_contents($sourcePath, json_encode($source, JSON_THROW_ON_ERROR));
        file_put_contents($prPath, json_encode($pr, JSON_THROW_ON_ERROR));

        if ($threadPages !== null) {
            file_put_contents($threadsPath, json_encode($threadPages, JSON_THROW_ON_ERROR));
            $options = ['--jira-thread-json', $threadsPath];
        }

        $script = dirname(__DIR__, 2) . '/commands/_shared/review-carry-forward.sh';
        $process = new Process(['bash', $script, 'report-mode', '--tracker', $tracker, '--source-json', $sourcePath,
            '--pr-json', $prPath, '--actor', 'reviewer', '--marker-actor', 'abcdef0123456789', ...$options,
        ]);
        $process->mustRun();
        $decision = (array) json_decode($process->getOutput(), associative: true, flags: JSON_THROW_ON_ERROR);
        expect($decision['report'])->toBe($mode)
            ->and($decision['reason'])->toBe($reason)
            ->and($decision['replyIds'])->toBe($mode === 'update' ? $replyIds : []);
    } finally {
        unlink($sourcePath);
        unlink($prPath);
        unlink($threadsPath);
    }
})->with([
    'a commit newer than the report updates the same report' => ['commit', 'update', 'newer-commit', 'jira', []],
    'a different head updates the same report' => ['new-head', 'update', 'head-changed', 'jira', []],
    'a flat GitHub comment updates the existing report' => ['top-level', 'update', 'new-top-level-comment', 'github', []],
    'a human top-level comment updates the existing report' => ['top-level', 'update', 'new-top-level-comment', 'jira', []],
    'a known report without replies remains the update target' => ['no-replies', 'update', 'no-thread-replies', 'jira', []],
    'an incomplete first inventory never creates a report' => ['incomplete-first-inventory', 'hold', 'timeline-unverified'],
    'a top-level comment without an account type holds the existing report' => ['unknown-author-kind', 'hold', 'timeline-unverified', 'jira', []],
    'complete Jira connector pages recover native thread topology' => ['connector', 'update', 'only-report-thread-replies'],
    'legacy report without a revision holds the existing report' => ['missing-head-marker', 'hold', 'timeline-unverified'],
    'missing comment pages holds the existing report' => ['incomplete-comments', 'hold', 'timeline-unverified'],
    'missing commits holds the existing report' => ['incomplete-commits', 'hold', 'timeline-unverified'],
    'missing parent metadata on a comment holds the existing report' => ['missing-parent', 'hold', 'timeline-unverified'],
    'partial connector pages holds the existing report' => ['partial-connector', 'hold', 'timeline-unverified'],
    'reply to a different root updates the existing report' => ['other-thread', 'update', 'activity-outside-report-thread', 'jira', []],
    'same Jira head and only replies with the exact parent' => ['only-replies', 'update', 'only-report-thread-replies'],
    'someone else copies the Jira marker' => ['foreign-author', 'new', 'no-trusted-report'],
    'the canonical header can bind the GitHub head' => ['header', 'update', 'only-report-thread-replies', 'github'],
    'the GitHub tracker uses the same decision' => ['only-replies', 'update', 'only-report-thread-replies', 'github'],
    'the loader cannot prove parent metadata holds the existing report' => ['unverified-parents', 'hold', 'timeline-unverified'],
    'the recorded standalone machine question does not break the thread' => ['known-questions', 'update', 'only-report-thread-replies'],
    'the regression timeline updates its existing report' => ['case-regression', 'update', 'head-changed', 'jira', []],
    'timestamp without a timezone holds the existing report' => ['incomplete-time', 'hold', 'timeline-unverified'],
    'untrusted GitHub actor association' => ['github-foreign-association', 'new', 'no-trusted-report', 'github'],
]);
