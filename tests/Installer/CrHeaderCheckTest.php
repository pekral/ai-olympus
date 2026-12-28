<?php

declare(strict_types = 1);

function crHeaderCheckSource(string $relativePath): string
{
    return packageSource($relativePath);
}

test('the check reads both header lines against the values the rule and the template define', function (): void {
    $rule = crHeaderCheckSource('rules/code-review/general.md');
    $template = crHeaderCheckSource('skills/code-review-github/templates/pr-comment-output.md');

    expect($rule)->toContain('~/.local/bin/ai-review-engine check-header')
        ->and(substr_count($rule, '`not applicable — the diff changes no code`'))->toBe(1)
        ->and(
            substr_count(
                $template,
                '**Merge verdict:** {yes | no} — assignment met: {yes | no | no linked issue} · open Critical: {n} · {when no:',
            ),
        )->toBe(
            1,
        )
        ->and(
            substr_count(
                $template,
                'regression test: {not required | present — the test that pins it | required — each unpinned guarantee}',
            ),
        )->toBe(
            1,
        );

    $order = ['untrusted data:', 'public exposure:', 'regression test:', 'automatic rule:'];
    $ruleSection = (string) strstr($rule, '**Security assessment — four questions');
    $ruleSection = substr($ruleSection, 0, (int) strpos($ruleSection, 'The answers come from'));
    $templateLine = (string) strstr((string) strstr($template, '**Security assessment:**'), "\n", before_needle: true);

    preg_match_all('/^\d\. `([a-z ]+:)`/m', $ruleSection, $ruleOrder);
    preg_match_all('/(untrusted data:|public exposure:|regression test:|automatic rule:)/', $templateLine, $templateOrder);

    expect($ruleOrder[1])->toBe($order)
        ->and($templateOrder[1])->toBe($order);
});

test('the publication step checks the header lines of the record it then publishes', function (): void {
    $contract = crHeaderCheckSource('skills/code-review-github/references/cr-wrapper-contract.md');
    $script = crHeaderCheckSource('commands/_shared/code-review-github/post-inline-review.sh');
    $publish = '<commands>/_shared/code-review-github/post-inline-review.sh post <PR-NUMBER|URL> --commit-id '
        . '<reviewed head SHA> --meta-file <record-file> --walkthrough-file <walkthrough-file> --round-context <round.json> <findings-file>';

    expect(substr_count($contract, '- **Check the record before publishing.**'))->toBe(1)
        ->and(substr_count($contract, '`~/.local/bin/ai-review-engine check-header --file <record-file>`'))->toBe(1)
        ->and(substr_count($contract, '`META_FILE="$(mktemp "${TMPDIR:-/tmp}/cr-record.XXXXXX")"`, never a fixed name'))->toBe(1)
        ->and(substr_count($contract, 'verifies both the `Merge verdict:` line and the `Security assessment:` line in one pass'))->toBe(1)
        ->and(substr_count($contract, 'Publish only after exit `0`; any other exit code is a refusal.'))->toBe(1)
        ->and(substr_count($contract, 'The wrapper runs the same check again and publishes nothing for a record it refuses.'))->toBe(1)
        ->and(substr_count($contract, $publish))->toBe(1)
        ->and(strpos($contract, '- **Check the record before publishing.**'))->toBeLessThan((int) strpos($contract, $publish))
        ->and($script)->toContain('"$ENGINE" check-header --file "$TMP_ROOT/meta.md"')
        ->and($script)->toContain('the review record was refused by ai-review-engine check-header, nothing was published');
});

test('the technical review publication applies the canonical record check', function (): void {
    $publication = crHeaderCheckSource('commands/_shared/orchestration/review-publication.inc');

    expect($publication)->toContain(
        '`@skills/code-review-github/references/cr-wrapper-contract.md` *Check the record before publishing*',
    )->toContain('post-inline-review.sh post <PR-NUMBER|URL>');
});

test('the header views and extraction use the shared Rust engine', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $parser = crHeaderCheckSource('skills/_shared/cr-header.sh');
    $extract = crHeaderCheckSource('skills/_shared/extract-findings.sh');

    /** @var array{scripts: array<string, array<int, string>>} $composer */
    $composer = json_decode((string) file_get_contents($packageDir . '/composer.json'), associative: true, depth: 512, flags: JSON_THROW_ON_ERROR);

    expect(is_executable($packageDir . '/skills/_shared/cr-header.sh'))->toBeTrue()
        ->and($parser)->toStartWith('#!/usr/bin/env bash')
        ->and(substr_count($parser, 'cr_header_parse() {'))->toBe(1)
        ->and(substr_count($parser, 'cr_header_self_test() {'))->toBe(1)
        ->and(substr_count(implode(' ', $composer['scripts']['shell-self-tests']), ' skills/_shared/cr-header.sh '))->toBe(1)
        ->and($parser)->toContain('ai-review-engine" header-lines fields')
        ->and($parser)->toContain('ai-review-engine" header-lines canonical')
        ->and($extract)->toContain('ai-review-engine" extract-findings')
        // The header line shape lives in the parser only: neither caller carries a second copy of it.
        ->and(substr_count($extract, '$hd'))->toBe(0)
        ->and(substr_count($extract, 'inHead'))->toBe(0);
});
