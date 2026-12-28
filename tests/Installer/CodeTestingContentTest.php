<?php

declare(strict_types = 1);

test('no test in this suite asserts a literal against itself', function (): void {
    $violations = [];

    foreach (codeTestingSuiteFiles() as $path => $source) {
        // A constant on the left of an equality/truthiness matcher can never fail,
        // whatever the production code does.
        preg_match_all(
            '/expect\(\s*(?:true|false|null|-?\d+(?:\.\d+)?|\'[^\']*\'|"[^"]*")\s*\)\s*->\s*(?:not->)?(?:toBe|toEqual|toBeTrue|toBeFalse|toBeNull)\b/',
            $source,
            $matches,
        );

        foreach ($matches[0] as $match) {
            $violations[] = $path . ': ' . $match;
        }
    }

    expect($violations)->toBe([]);
});

test('every test in this suite carries at least one assertion', function (): void {
    $violations = [];

    foreach (codeTestingSuiteFiles() as $path => $source) {
        foreach (codeTestingTestBlocks($source) as $name => $body) {
            if (str_contains($body, 'expect(') || str_contains($body, 'assert(')) {
                continue;
            }

            $violations[] = $path . ': ' . $name;
        }
    }

    expect($violations)->toBe([]);
});
