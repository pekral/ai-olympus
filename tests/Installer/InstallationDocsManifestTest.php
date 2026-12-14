<?php

declare(strict_types = 1);

function installationDocsFile(string $relative): string
{
    return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $relative);
}

/**
 * @return list<string>
 */
function installationDocsManifestKeys(string $markdown, string $heading): array
{
    $section = explode("\n## ", explode($heading . "\n", $markdown, 2)[1] ?? '', 2)[0];

    preg_match_all('~^\| `([^`]+)` \|~m', $section, $keys);

    $keys = array_values(array_unique($keys[1]));
    sort($keys);

    return $keys;
}

test('the project manifest table of the installation guide lists every key of the rules table', function (): void {
    $docsKeys = array_values(array_diff(
        installationDocsManifestKeys(installationDocsFile('docs/installation.md'), '## Project manifest'),
        ['coverage.ci-check'],
    ));
    $ruleKeys = installationDocsManifestKeys(installationDocsFile('rules/general/general.md'), '## Project manifest');

    expect($ruleKeys)->not->toBe([])
        ->and($docsKeys)->toBe($ruleKeys);
});

test('the README points at the project manifest and the CLI switches of the installation guide', function (): void {
    $installation = installationDocsFile('docs/installation.md');

    expect(installationDocsFile('README.md'))->toContain('(docs/installation.md#project-manifest)')
        ->toContain('(docs/installation.md#cli-switches)')
        ->and($installation)->toContain("\n## Project manifest\n")
        ->toContain("\n## CLI Switches\n");
});
