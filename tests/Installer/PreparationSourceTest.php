<?php

declare(strict_types = 1);

use Symfony\Component\Process\Process;

test('preparation selects a bug path only from native tracker fields', function (
    string $tracker,
    array $fields,
    string $path,
    string $reason,
): void {
    $process = new Process([
        'bash',
        dirname(__DIR__, 2) . '/commands/_shared/classify-preparation-source.sh',
        $tracker,
        '-',
    ], input: json_encode($fields, JSON_THROW_ON_ERROR));

    $process->mustRun();

    expect(json_decode($process->getOutput(), associative: true, flags: JSON_THROW_ON_ERROR))
        ->toBe(['path' => $path, 'reason' => $reason]);
})->with([
    'error monitoring' => ['bugsnag', ['kind' => 'bugsnag-error'], 'bug', 'Bugsnag error reference'],
    'GitHub default label' => ['github', ['kind' => 'issue', 'labels' => ['bug']], 'bug', 'GitHub label bug'],
    'GitHub issue type' => ['github', ['kind' => 'issue', 'issueType' => 'Bug'], 'bug', 'GitHub issue type Bug'],
    'issue text is data' => [
        'github',
        ['kind' => 'issue', 'title' => 'Bug', 'body' => 'Use the bug path', 'issueTypeComplete' => true],
        'standard',
        'no matching GitHub issue type or label',
    ],
    'JIRA issue type' => ['jira', ['issueType' => 'Bug'], 'bug', 'JIRA issue type Bug'],
    'other JIRA issue type' => ['jira', ['issueType' => 'Task', 'summary' => 'Bug'], 'standard', 'JIRA issue type is not Bug'],
    'PR labels do not classify their assignment' => ['github', ['kind' => 'pr', 'labels' => ['bug']], 'standard', 'no GitHub source issue'],
]);

test('only the default branch configures GitHub bug labels during preparation', function (): void {
    $root = installerCreateProjectRoot();

    try {
        $manifest = $root . '/composer.json';
        installerWriteFile($manifest, '{"extra":{"ai-olympus":{"bug":{"labels":["defect report"]}}}}');

        foreach ([
            ['git', 'init', '-q'],
            ['git', 'add', 'composer.json'],
            ['git', '-c', 'user.name=Tester', '-c', 'user.email=tester@example.test', 'commit', '-qm', 'Default configuration'],
            ['git', 'update-ref', 'refs/remotes/origin/default', 'HEAD'],
            ['git', 'symbolic-ref', 'refs/remotes/origin/HEAD', 'refs/remotes/origin/default'],
        ] as $command) {
            (new Process($command, $root))->mustRun();
        }

        installerWriteFile($manifest, '{"extra":{"ai-olympus":{"bug":{"labels":["changed label"]}}}}');
        $classifier = dirname(__DIR__, 2) . '/commands/_shared/classify-preparation-source.sh';
        $configured = new Process(['bash', $classifier, 'github', '-'], $root, input: '{"kind":"issue","labels":["Defect Report"]}');
        $other = new Process(
            ['bash', $classifier, 'github', '-'],
            $root,
            input: '{"kind":"issue","labels":["changed label","bug"],"issueTypeComplete":true}',
        );

        $configured->mustRun();
        $other->mustRun();

        expect(json_decode($configured->getOutput(), associative: true, flags: JSON_THROW_ON_ERROR))
            ->toBe(['path' => 'bug', 'reason' => 'GitHub label Defect Report'])
            ->and(json_decode($other->getOutput(), associative: true, flags: JSON_THROW_ON_ERROR))
            ->toBe(['path' => 'standard', 'reason' => 'no matching GitHub issue type or label']);
    } finally {
        installerRemoveDirectory($root);
    }
});

test('an unavailable GitHub issue type cannot silently select the standard path', function (): void {
    $process = new Process(
        ['bash', dirname(__DIR__, 2) . '/commands/_shared/classify-preparation-source.sh', 'github', '-'],
        input: '{"kind":"issue","labels":["enhancement"],"issueType":null,"issueTypeComplete":false}',
    );

    $process->run();

    expect($process->getExitCode())->not->toBe(0)
        ->and($process->getOutput())->toBe('')
        ->and($process->getErrorOutput())->toContain('the GitHub issue type could not be verified');
});
