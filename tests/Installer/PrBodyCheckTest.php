<?php

declare(strict_types = 1);

// Installed templates and native decisions are exercised in planning.rs.

function prBodyCheckSource(string $relativePath): string
{
    return packageSource($relativePath);
}

test('every step that writes a pull-request body runs the check first', function (): void {
    $rule = prBodyCheckSource('rules/git/pull-requests.md');
    $reference = prBodyCheckSource('skills/resolve-issue/references/pull-request.md');
    $update = prBodyCheckSource('skills/composer-update-pr/SKILL.md');
    $leonardo = prBodyCheckSource('agents/leonardo.md');

    expect(substr_count($rule, '`~/.local/bin/ai-review-engine pr-body <skills> --file <body-file> [--template resolve-issue|composer-update|bug-preparation]`'))->toBe(
        1,
    )
        ->and(str_contains($rule, 'Publish only after exit `0`'))->toBeTrue()
        ->and(substr_count($reference, '~/.local/bin/ai-review-engine pr-body <skills> --file <body-file>'))->toBe(1)
        ->and(substr_count($reference, '~/.local/bin/ai-review-engine pr-body <skills> --file "$file" --template "$template"'))->toBe(1)
        ->and($reference)->toContain('`composer-update` when the head branch of the pull request')
        ->and($reference)->toContain('starts with `chore/composer-update-`')
        ->and(substr_count($update, '~/.local/bin/ai-review-engine pr-body <skills> --file <file> --template composer-update'))->toBe(1)
        ->and(substr_count($leonardo, '~/.local/bin/ai-review-engine pr-body <skills> --file "$file" --template "$template"'))->toBe(1);
});

test('the fold rule has one owner, and every other file points to it and states no copy of the limit', function (): void {
    $rule = prBodyCheckSource('rules/git/pull-requests.md');
    $pointer = '*Fold the long sections, and only those*';

    expect(substr_count($rule, '**Fold the long sections, and only those.**'))->toBe(1)
        ->and($rule)->toContain('**`## Merge risk` is never folded,** whatever its length.')
        ->and($rule)->toContain('**No fixed list of folded sections exists.**')
        ->and($rule)->toContain('**Over 600 characters, the section is a `<details>` block.**')
        ->and($rule)->toContain('**At most 600 characters, the section stays an open `##` section.**')
        ->and($rule)->toContain('The `<details>` opener line above the `<summary>` of a following folded section belongs to that section.')
        ->and($rule)->toContain('a line break between two lines counts as one code point')
        ->and($rule)->toContain('**No text stands between a `</details>` and the next section.**')
        ->and($rule)->toContain('**A folded section is the same section for every reader of the body.**')
        ->and(prBodyCheckSource('skills/resolve-issue/SKILL.md'))->toContain('(folded as `@rules/git/pull-requests.md` *PR Content Requirements* states)')
        ->and(str_contains(prBodyCheckSource('skills/resolve-issue/SKILL.md'), '600 characters'))->toBeFalse();

    // Every other file carries a pointer to the owner and no copy of the limit.
    $pointers = [
        'skills/resolve-issue/templates/pull-request-body.md',
        'skills/composer-update-pr/templates/pull-request-body.md',
        'skills/composer-update-pr/SKILL.md',
        'skills/resolve-issue/references/pull-request.md',
        'commands/_shared/orchestration/safeguard-implementation.inc',
    ];

    foreach ($pointers as $path) {
        $text = prBodyCheckSource($path);

        expect(str_contains($text, 'Fold the long sections, and only those'))->toBeTrue($path)
            ->and(str_contains($text, '600'))->toBeFalse($path);
    }

    foreach (['skills/resolve-issue/templates/pull-request-body.md', 'skills/composer-update-pr/templates/pull-request-body.md'] as $template) {
        $text = prBodyCheckSource($template);

        expect(substr_count($text, '<!-- Folding: '))->toBe(1)
            ->and($text)->not->toContain('<summary>')
            ->and($text)->not->toContain("<details>\n");
    }

    expect(prBodyCheckSource('skills/composer-update-pr/SKILL.md'))->toContain($pointer);
});

test('the merge-risk refresh refolds a body that an earlier template rendered, and leonardo names the step', function (): void {
    $reference = prBodyCheckSource('skills/resolve-issue/references/pull-request.md');
    $leonardo = prBodyCheckSource('agents/leonardo.md');

    expect($reference)->toContain('`~/.local/bin/ai-review-engine pr-body <skills> --refold "$file" --template "$template"')
        ->and($reference)->toContain('every problem it reports starts with `Folding:`')
        ->and($reference)->toContain('Write with the one named `gh pr edit --body-file` exception of that section only after the check exits `0`.')
        ->and($leonardo)->toContain('`~/.local/bin/ai-review-engine pr-body <skills> --refold` repairs as *Refresh after the gate* item 6 states');
});
