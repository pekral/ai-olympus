<?php

declare(strict_types = 1);

/**
 * @return list<string>
 */
function undeclaredRunGateLines(string $path, string $content): array
{
    $undeclared = [];

    foreach (explode("\n", $content) as $number => $line) {
        if (str_contains($line, 'run-gate.sh --exclusive') && !str_contains($line, '--resource')) {
            $undeclared[] = $path . ':' . ($number + 1);
        }
    }

    return $undeclared;
}

test('every shipped text that runs a command through run-gate.sh --exclusive declares the resource it uses', function (): void {
    $notRunThroughTheWrapper = [
        'CHANGELOG.md',
        'commands/_shared/discover-fixers.sh',
        'commands/_shared/run-gate.sh',
        'skills/resolve-issue/references/bug-diagnosis.md',
    ];
    $texts = array_filter(
        packageTextFiles(),
        static fn (string $path): bool => !str_starts_with($path, 'tests/') && !in_array($path, $notRunThroughTheWrapper, strict: true),
        ARRAY_FILTER_USE_KEY,
    );
    $undeclared = [];

    foreach ($texts as $path => $content) {
        $undeclared = [...$undeclared, ...undeclaredRunGateLines($path, $content)];
    }

    expect($undeclared)->toBe([]);
});

test('the flows the issue names declare checkout for an install, test-services for a test run, and cpu for static analysis', function (): void {
    expect(packageSource('skills/merge-github-pr/references/merge-exemptions.md'))
        ->toContain(
            '`<clone>/.claude/command-support/_shared/run-gate.sh --exclusive --command "composer install --no-interaction --no-scripts --no-plugins"` '
            . '(`<clone>/.codex/commands/_shared/run-gate.sh` on Codex) with `--resource checkout`',
        );
    expect(packageSource('rules/code-review/review-process.md'))
        ->toContain('through `<commands>/_shared/run-gate.sh --exclusive --command "<command>"` with `--resource test-services`');
    expect(packageSource('rules/php/core-standards.md'))
        ->toContain('goes through `<commands>/_shared/run-gate.sh --exclusive --command "<command>"` with `--resource test-services`');
    expect(packageSource('skills/security-bounty-hunter/SKILL.md'))
        ->toContain('--command "vendor/bin/phpstan analyse --no-progress" --resource cpu');
    expect(packageSource('agents/raphael.md'))
        ->toContain('`<commands>/_shared/run-gate.sh --exclusive --command "composer install"` with `--resource checkout`');
    expect(packageSource('skills/resolve-issue/references/pre-pr-self-check.md'))
        ->toContain('with `--resource test-services` for the tests and `--resource cpu` for the static analysis');
    expect(packageSource('commands/_shared/krang-workflow.inc'))
        ->toContain('with `--resource checkout` for an install and `--resource test-services` for a test suite');
});
