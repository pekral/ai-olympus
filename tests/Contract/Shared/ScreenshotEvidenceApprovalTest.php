<?php

declare(strict_types = 1);

use Symfony\Component\Process\Process;

const SCREENSHOT_APPROVAL_HEAD = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

const SCREENSHOT_APPROVAL_BASE = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

/**
 * @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
function screenshotApprovalCapture(string $finding, string $state, array $overrides = []): array
{
    return array_replace([
        'do_not_file_publicly' => false,
        'file' => '.claude/run/demo.artifacts/' . $finding . '.png',
        'finding_id' => $finding,
        'finding_type' => 'bug',
        'kind' => 'ui',
        'observed' => $state === 'head' ? 'Odeslání selhalo.' : 'Zásilka přešla do stavu Odesláno.',
        'observed_review' => $state === 'head' ? 'The dispatch failed.' : 'The shipment moved to Sent.',
        'own_pixels' => true,
        'regression' => false,
        'revision' => $state === 'head' ? SCREENSHOT_APPROVAL_HEAD : SCREENSHOT_APPROVAL_BASE,
        'secret_free' => true,
        'sha256' => str_repeat('1', 64),
        'state' => $state,
        'step' => 'Save',
        'verdict' => $state === 'head' ? 'failed' : 'passed',
        'viewport' => 'desktop',
        'visually_verified' => true,
    ], $overrides);
}

/**
 * @return list<array<string, mixed>>
 */
function screenshotApprovalPair(string $finding): array
{
    return [
        screenshotApprovalCapture($finding, 'base', ['regression' => true]),
        screenshotApprovalCapture($finding, 'head', ['regression' => true]),
    ];
}

/**
 * @return array{finding_id: string, file: string, line: int, text: string}
 */
function screenshotApprovalFinding(string $finding, int $line, string $text = '(Order export · HEAD) The save fails.'): array
{
    return ['finding_id' => $finding, 'file' => 'orders.php', 'line' => $line, 'text' => $text];
}

/**
 * @param list<array<string, mixed>> $captures
 * @param list<array<string, mixed>>|null $findings
 * @param list<array{step: string, viewport: string}> $failed
 * @return array{
 *     approved: list<array{finding_id: string, state: string, prefix: array{cs: string, en: string}}>,
 *     refused: list<array{finding_id: string, reason: string}>
 * }
 */
function screenshotApprovalResult(array $captures, ?array $findings = null, array $failed = [['step' => 'Save', 'viewport' => 'desktop']]): array
{
    $dir = (string) realpath(sys_get_temp_dir()) . '/screenshot-approval-' . bin2hex(random_bytes(8));
    mkdir($dir . '/.claude/run', 0o700, recursive: true);
    (new Process(['git', 'init', '--quiet', $dir]))->mustRun();
    $document = json_encode([
        'captures' => $captures,
        'reviewed_head' => SCREENSHOT_APPROVAL_HEAD,
        'target' => 'https://github.com/example/project/pull/7',
    ], JSON_THROW_ON_ERROR);
    file_put_contents($dir . '/.claude/run/demo.screenshot-evidence.json', $document);
    $arguments = ['bash', dirname(__DIR__, 3) . '/skills/_shared/screenshot-guard.sh', 'evidence',
        $dir . '/.claude/run/demo.screenshot-evidence.json', 'demo', hash('sha256', $document),
    ];

    if ($findings !== null) {
        file_put_contents($dir . '/review.json', json_encode(['findings' => $findings, 'failed_steps' => $failed], JSON_THROW_ON_ERROR));
        $arguments[] = '--review';
        $arguments[] = $dir . '/review.json';
    }

    try {
        $process = new Process($arguments, $dir);
        $process->mustRun();

        /**
         * @var array{
         *     approved: list<array{finding_id: string, state: string, prefix: array{cs: string, en: string}}>,
         *     refused: list<array{finding_id: string, reason: string}>
         * } $result
         */
        $result = json_decode($process->getOutput(), associative: true, flags: JSON_THROW_ON_ERROR);

        return ['approved' => $result['approved'], 'refused' => $result['refused']];
    } finally {
        (new Process(['rm', '-rf', $dir]))->mustRun();
    }
}

/**
 * @param list<array<string, mixed>> $captures
 * @param list<array<string, mixed>>|null $findings
 * @param list<array{step: string, viewport: string}> $failed
 * @return list<string>
 */
function screenshotApproved(array $captures, ?array $findings = null, array $failed = [['step' => 'Save', 'viewport' => 'desktop']]): array
{
    return array_map(
        static fn (array $capture): string => sprintf('%s:%s', $capture['finding_id'], $capture['state']),
        screenshotApprovalResult($captures, $findings, $failed)['approved'],
    );
}

test('an isolated failing capture of a listed finding is approved', function (): void {
    expect(screenshotApproved([screenshotApprovalCapture('f-0000000000000001', 'head')], [screenshotApprovalFinding('f-0000000000000001', 2)]))
        ->toBe(['f-0000000000000001:head']);
});

test('a regression is approved only as a pair whose finding text says regression', function (): void {
    $id = 'f-0000000000000002';
    $text = '(Order export · BASE → HEAD) A regression against the default branch.';

    expect(screenshotApproved(screenshotApprovalPair($id), [screenshotApprovalFinding($id, 2, $text)]))->toBe([$id . ':base', $id . ':head'])
        ->and(screenshotApproved(screenshotApprovalPair($id), [screenshotApprovalFinding($id, 2)]))->toBe([])
        ->and(screenshotApproved([screenshotApprovalCapture($id, 'head')], [screenshotApprovalFinding($id, 2, $text)]))->toBe([]);
});

test('a regression with one capture, or a pair of two different steps, is never approved', function (string $case): void {
    $id = 'f-0000000000000003';
    $captures = match ($case) {
        'head only' => [screenshotApprovalCapture($id, 'head', ['regression' => true])],
        'two steps' => [screenshotApprovalCapture($id, 'base', ['regression' => true, 'step' => 'Open']), screenshotApprovalCapture(
            $id,
            'head',
            ['regression' => true],
        ),
        ],
        'isolated mark' => [screenshotApprovalCapture($id, 'base', ['regression' => true]), screenshotApprovalCapture($id, 'head')],
        default => [screenshotApprovalCapture($id, 'base', ['revision' => SCREENSHOT_APPROVAL_HEAD, 'regression' => true]), screenshotApprovalCapture(
            $id,
            'head',
            ['regression' => true],
        ),
        ],
    };

    expect(screenshotApproved($captures, [screenshotApprovalFinding($id, 2, '(Order export · BASE → HEAD) A regression.')]))->toBe([]);
})->with(['head only', 'two steps', 'isolated mark', 'base on the reviewed head']);

test('one capture that fails a check refuses its whole finding', function (string $field, mixed $value): void {
    $id = 'f-0000000000000004';
    $captures = [
        screenshotApprovalCapture($id, 'base', ['regression' => true]),
        screenshotApprovalCapture($id, 'head', ['regression' => true, $field => $value]),
    ];

    expect(screenshotApproved($captures, [screenshotApprovalFinding($id, 2, '(Order export · BASE → HEAD) A regression.')]))->toBe([]);
})->with([
    'a passed step on the head' => ['verdict', 'passed'],
    'bad digest' => ['sha256', 'abc'],
    'not secret free' => ['secret_free', false],
    'not visually verified' => ['visually_verified', false],
    'unknown type' => ['finding_type', 'security'],
    'unknown viewport' => ['viewport', 'tablet'],
    'withheld' => ['do_not_file_publicly', true],
]);

test('two reviewed findings on one code location approve neither of them, for every publisher', function (): void {
    $captures = [screenshotApprovalCapture('f-0000000000000005', 'head'), screenshotApprovalCapture('f-0000000000000006', 'head')];
    $findings = [screenshotApprovalFinding('f-0000000000000005', 3), screenshotApprovalFinding('f-0000000000000006', 3)];

    expect(screenshotApproved($captures, $findings))->toBe([])
        ->and(screenshotApproved($captures, [screenshotApprovalFinding('f-0000000000000005', 3), screenshotApprovalFinding('f-0000000000000006', 4)]))
        ->toBe(['f-0000000000000005:head', 'f-0000000000000006:head'])
        ->and(screenshotApproved($captures))->toBe(['f-0000000000000005:head', 'f-0000000000000006:head']);
});

test('a finding that is unlisted, has no line, or whose step did not fail gets no screenshot', function (string $case): void {
    $id = 'f-0000000000000007';
    $finding = $case === 'no line'
        ? [['finding_id' => $id, 'file' => 'orders.php', 'line' => null, 'text' => '(Order export · HEAD) Fails.']]
        : [screenshotApprovalFinding(
            $id,
            2,
        ),
        ];
    $findings = $case === 'unlisted' ? [] : $finding;
    $failed = $case === 'step passed' ? [['step' => 'Save', 'viewport' => 'mobile']] : [['step' => 'Save', 'viewport' => 'desktop']];

    $result = screenshotApprovalResult([screenshotApprovalCapture($id, 'head')], $findings, $failed);
    $reason = match ($case) {
        'unlisted' => 'the finding_id is not in the published review record; a capture carries the r- id that the record gives its finding'
            . '; an f- id is made up by the tester and never matches the record',
        'no line' => 'the published finding has no reviewed code line',
        default => 'the capture step "Save" (desktop) is not a Failed or Not met row of ## Interactive testing',
    };

    expect($result['approved'])->toBe([])
        ->and($result['refused'])->toHaveCount(1)
        ->and($result['refused'][0]['finding_id'])->toBe($id)
        ->and($result['refused'][0]['reason'])->toContain($reason);
})->with(['unlisted', 'no line', 'step passed']);

test('an unlisted finding id that is not an f- id carries no made-up clause', function (): void {
    $id = 'r-0000000000000007';

    $result = screenshotApprovalResult([screenshotApprovalCapture($id, 'head')], [], [['step' => 'Save', 'viewport' => 'desktop']]);

    expect($result['refused'][0]['reason'])->toBe(
        'the finding_id is not in the published review record; a capture carries the r- id that the record gives its finding',
    );
});

test('a refused capture names the rule it failed instead of staying silent', function (string $case, string $reason): void {
    $id = 'f-0000000000000011';
    $text = '(Order export · BASE → HEAD) A regression.';
    $result = match ($case) {
        'bare file' => screenshotApprovalResult(
            [screenshotApprovalCapture($id, 'head', ['file' => 'save-head.png'])],
            [screenshotApprovalFinding($id, 2)],
        ),
        'passed head' => screenshotApprovalResult([screenshotApprovalCapture($id, 'head', ['verdict' => 'passed'])], [screenshotApprovalFinding($id, 2)]),
        'head only regression' => screenshotApprovalResult(
            [screenshotApprovalCapture($id, 'head', ['regression' => true])],
            [screenshotApprovalFinding($id, 2, $text)],
        ),
        default => screenshotApprovalResult([screenshotApprovalCapture($id, 'head')], [screenshotApprovalFinding($id, 2, $text)]),
    };

    expect($result['approved'])->toBe([])
        ->and($result['refused'])->toHaveCount(1)
        ->and($result['refused'][0]['reason'])->toContain($reason);
})->with([
    'bare file' => ['bare file', 'the file is not the repo-root-relative path .claude/run/demo.artifacts/<name>.png'],
    'head only regression' => ['head only regression', 'a regression needs exactly one base and one head capture'],
    'passed head' => ['passed head', 'a head capture is not a failed step'],
    'regression text on an isolated capture' => ['regression text', 'a regression needs exactly one base and one head capture'],
]);

test('every approved capture carries the version prefix of its caption in both languages', function (): void {
    $pair = screenshotApprovalResult(
        screenshotApprovalPair('f-0000000000000008'),
        [screenshotApprovalFinding('f-0000000000000008', 2, '(Order export · BASE → HEAD) A regression.')],
    )['approved'];
    $single = screenshotApprovalResult([screenshotApprovalCapture('f-0000000000000009', 'head')])['approved'];
    $prefixes = array_column($pair, 'prefix', 'state');

    expect($prefixes['base'])->toBe(['cs' => 'Před změnou (BASE)', 'en' => 'Before the change (BASE)'])
        ->and($prefixes['head'])->toBe(['cs' => 'Po změně (HEAD)', 'en' => 'After the change (HEAD)'])
        ->and($single[0]['prefix'])->toBe(['cs' => 'HEAD', 'en' => 'HEAD']);
});

test(
    'a capture whose state sentence is not one plain line is refused with its reason, for either language',
    function (string $field, string $sentence): void {
        $id = 'f-000000000000000a';
        $result = screenshotApprovalResult([screenshotApprovalCapture($id, 'head', [$field => $sentence])], [screenshotApprovalFinding($id, 2)]);
    
        expect($result['approved'])->toBe([])
            ->and($result['refused'])->toHaveCount(1)
            ->and($result['refused'][0]['finding_id'])->toBe($id)
            ->and($result['refused'][0]['reason'])->toContain('state sentence');
    },
)->with([
    'a dash that splits the caption' => ['observed', 'Odeslání – selhalo.'],
    'bare host' => ['observed_review', 'See jira.example.test.'],
    'e-mail' => ['observed', 'Write to qa@example.test.'],
    'empty' => ['observed', ''],
    'link' => ['observed_review', 'See [the page](x).'],
    'long digit run' => ['observed_review', 'Order 1234567 failed.'],
    'markup' => ['observed_review', 'The **dispatch** failed.'],
    'missing full stop' => ['observed', 'Odeslání selhalo'],
    'too long' => ['observed_review', str_repeat('A', 160) . '.'],
    'two lines' => ['observed', "Odeslání selhalo.\nZnovu."],
    'url' => ['observed_review', 'See https://jira.example.test/a.'],
]);

test('a capture without a state sentence in both languages is never approved', function (): void {
    $capture = screenshotApprovalCapture('f-000000000000000b', 'head');
    unset($capture['observed_review']);

    expect(screenshotApprovalResult([$capture], [screenshotApprovalFinding('f-000000000000000b', 2)])['approved'])->toBe([]);
});

test('a sentence of exactly 160 characters is approved', function (): void {
    $id = 'f-000000000000000c';
    $sentence = str_repeat('A', 159) . '.';

    expect(
        screenshotApproved(
            [screenshotApprovalCapture($id, 'head', ['observed' => $sentence, 'observed_review' => $sentence])],
            [screenshotApprovalFinding($id, 2)],
        ),
    )
        ->toBe([$id . ':head']);
});

test(
    'the finding text must name its area and its versions in one parenthesis that matches the captures',
    function (string $text, bool $regression, bool $approved, string $reason): void {
        $id = 'f-000000000000000d';
        $captures = $regression ? screenshotApprovalPair($id) : [screenshotApprovalCapture($id, 'head')];
        $result = screenshotApprovalResult($captures, [screenshotApprovalFinding($id, 2, $text)]);
    
        expect($result['approved'] !== [])->toBe($approved)
            ->and($result['refused'] === [] ? '' : $result['refused'][0]['reason'])->toContain($reason);
    },
)->with([
    'a closing bracket in the area' => ['(Order) export · HEAD) The save fails.', false, false, 'does not name its area and versions'],
    'a defect of the change alone' => ['(Delivery note · HEAD) The save fails.', false, true, ''],
    'a dot in the area' => ['(Order · export · HEAD) The save fails.', false, false, 'does not name its area and versions'],
    'an area of one character' => ['(A · HEAD) The save fails.', false, true, ''],
    'an area over 60 characters' => ['(' . str_repeat('a', 61) . ' · HEAD) The save fails.', false, false, 'does not name its area and versions'],
    'an empty area' => ['( · HEAD) The save fails.', false, false, 'does not name its area and versions'],
    'another version word' => ['(Dispatch · BASE) The save fails.', false, false, 'does not name its area and versions'],
    'a regression' => ['(Dispatch · BASE → HEAD) The save fails.', true, true, ''],
    'HEAD only on a regression' => ['(Dispatch · HEAD) A regression.', true, false, 'do not match the captures'],
    'no parenthesis' => ['The save fails.', false, false, 'does not name its area and versions'],
    'no parenthesis on a regression' => ['A regression against the default branch.', true, false, 'does not name its area and versions'],
    'the area of 60 characters' => ['(' . str_repeat('a', 60) . ' · HEAD) The save fails.', false, true, ''],
    'two parentheses' => ['(Dispatch · HEAD) (Order · HEAD) The save fails.', false, false, 'does not name its area and versions'],
]);

test('after a change type the parenthesis follows it at once', function (string $text, bool $approved): void {
    $id = 'f-000000000000000e';
    $result = screenshotApprovalResult([screenshotApprovalCapture($id, 'head')], [screenshotApprovalFinding($id, 2, $text)]);

    expect($result['approved'] !== [])->toBe($approved)
        ->and($approved ? $result['refused'] : array_column($result['refused'], 'reason'))
        ->when(!$approved, static fn ($value) => $value->toContain('the parenthesis of the finding text does not follow its change type'));
})->with([
    'after other words' => ['(bug): The save fails. (Delivery note · HEAD)', false],
    'after the author mention' => ['(refactor):  (Delivery note · HEAD) The save fails.', true],
    'at once' => ['(bug): (Delivery note · HEAD) The save fails.', true],
]);
