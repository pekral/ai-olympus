<?php

declare(strict_types = 1);

function inlineReviewSource(string $relativePath): string
{
    return packageSource($relativePath);
}

dataset('wrapper self-test scenarios', [
    'code span marker stays encoded' => ['a comment marker in a code span stays encoded, so the body holds one cr-comment marker'],
    'hidden record keeps a package path' => ['the hidden record may keep a package path'],
    'hidden record round trip' => ['the hidden record comes back byte for byte, --> and --!> and &lt; and <!-- included'],
    'merge risk line is required' => ['a record with no Merge risk line publishes nothing'],
    'merge risk sentence is encoded' => ['the Merge Risk sentence from the record is encoded too'],
    'merge risk sentence tooling' => ['a Merge Risk sentence that names a package script is refused and nothing is posted'],
    'multi-line, removed line, and hunk gap are entries' => [
        'a multi-line finding, a removed line, and a range across a hunk gap are entries at their last line, with no inline comment',
    ],
    'no raw end of comment in the record' => ['the hidden block holds no raw --> of the record'],
    'reply by another author' => ['a thread with a reply by another author is reported as has_reply and not resolved'],
    'reply of the actor without a marker' => ['a reply of the actor without its marker counts as a reviewer comment'],
    'reply on a later page' => ['a reply on a later page of the thread comments is found'],
    'resolve only the fixed thread of this actor' => ['resolve closes only the open thread of this actor for a fixed id'],
    'test-only pull request' => ['a pull request that changes only tests may list its test files'],
    'test file in the walkthrough' => ['a walkthrough row that names a test file is refused and nothing is posted'],
    'tests-only pull request with phpunit.xml' => [
        'a pull request that changes tests and phpunit.xml only is a tests-only pull request, as ai-agent-router grades it',
    ],
]);

test('the wrapper self-test asserts the scenario', function (string $label): void {
    expect(inlineReviewSource('commands/_shared/code-review-github/post-inline-review.sh'))->toContain($label);
})->with('wrapper self-test scenarios');
