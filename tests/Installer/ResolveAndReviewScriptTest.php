<?php

declare(strict_types = 1);

use Symfony\Component\Process\Process;

function resolutionPlan(string ...$arguments): Process
{
    // An empty search path makes calls to external tracker clients fail.
    $process = new Process([getenv('HOME') . '/.local/bin/ai-team', 'resolve-and-review', ...$arguments], env: ['PATH' => '']);
    $process->run();

    return $process;
}

test(
    'the installed pipeline prints the ordered skills without executing a tracker client',
    function (string $input, string $tracker, string $review): void {
        $plan = resolutionPlan($input);
        expect($plan->getExitCode())->toBe(0);
        expect($plan->getOutput())->toContain('Tracker    : ' . $tracker, '1. /resolve-issue ' . $input, '2. /code-review-' . $review)
            ->toContain('3. /process-code-review <PR>', 'merge step skipped');
        expect($plan->getOutput())->not->toContain('4. /merge-github-pr');
        $merge = resolutionPlan('--merge', $input);
        expect($merge->getExitCode())->toBe(0);
        expect($merge->getOutput())->toMatch('#1\. /resolve-issue[\s\S]*2\. /code-review-[\s\S]*3\. /process-code-review[\s\S]*4\. /merge-github-pr#');
    },
)->with([
    ['https://github.com/acme/a/issues/1', 'github', 'github <PR>'],
    ['#123', 'github', 'github <PR>'],
    ['ABC-42', 'jira', 'jira ABC-42'],
    ['https://example.atlassian.net/browse/A-1', 'jira', 'jira https://example.atlassian.net/browse/A-1'],
    ['https://app.bugsnag.com/example', 'bugsnag', 'bugsnag https://app.bugsnag.com/example'],
    ['fix an upload', 'text', 'github <PR>'],
]);

test('the pipeline rejects invalid invocations without printing a plan', function (): void {
    foreach ([[], ['--merge'], ['--unknown'], ['first', 'second']] as $arguments) {
        $result = resolutionPlan(...$arguments);
        expect($result->getExitCode())->toBe(1);
        expect($result->getOutput())->toBe('');
    }
});
