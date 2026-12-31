<?php

declare(strict_types = 1);

test('the marker family is defined once by its own shape, with the namespaces package helpers actually write (issue #156)', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $codeReview = (string) file_get_contents($packageDir . '/rules/code-review/general.md');

    expect($codeReview)->toContain('**An agent marker is any `<namespace>:actor=` marker a package helper writes into a comment body.**')
        ->and($codeReview)->toContain(
            'The namespaces today are exactly `cr-comment` (the code-review report: the hidden record of a GitHub pull-request review, '
            . 'a legacy comment, and the tracker comments), `merge-readiness` '
            . '(the merge-readiness TL;DR `skills/verify-merge-readiness/SKILL.md` and `agents/april.md` publish), '
            . '`test-report` (the pull-request test report `skills/test-assignment/SKILL.md` and `agents/april.md` publish), '
            . '`support-analysis` (the support-issue analysis `skills/analyze-support-issue/SKILL.md` publishes on a JIRA issue), '
            . '`mysql-report` (the advisory database report `agents/casey.md` publishes on a pull request; '
            . 'never a code-review comment; the namespace keeps its name), '
            . '`prevention-proposal` (the refresh of a prevention proposal, '
            . "`skills/code-review/references/prevention-proposal.md`),\n"
            . '`analysis-plan` (the plan artifact `skills/analyze-problem/SKILL.md` publishes on a GitHub issue), '
            . '`cr-inline` (the inline review comments that an earlier release of '
            . '`<commands>/_shared/code-review-github/post-inline-review.sh` posted on the changed lines of a pull request), '
            . '`proposal-review` (the Critical findings of the proposal review, `commands/_shared/orchestration/proposal-review.inc` step 6), '
            . '`pr-body-overflow` (the durable copy of the verbatim pull-request body content, '
            . '`rules/git/pull-requests.md` *PR Content Requirements*; one comment per pull request, updated in place), '
            . '`agent-note` (a separate, create-only agent comment the upsert helper never looks up or updates), '
            . 'and `operator-decision` (a JIRA assignment decision relayed on the operator\'s explicit request).',
        )
        ->and($codeReview)->toContain('A new namespace joins this list in the same change that first writes it')
        ->and($codeReview)->toContain(
            'Read every `<namespace>:actor=` marker in the helper\'s shape as agent output, whatever the namespace',
        )
        ->and((string) file_get_contents($packageDir . '/skills/analyze-support-issue/SKILL.md'))
        ->toContain('`skills/code-review-jira/scripts/upsert-comment.sh <KEY> <source-file> support-analysis`');
});

/**
 * Every publisher call with `<URL|KEY> - <namespace>` found in a `skills/` or `agents/`
 * Markdown file or a `commands/` protocol (`.md` or `.inc`), keyed by the namespace and holding the paths that call it. A default-namespace
 * call (no trailing token after the dash) never matches, by construction of the pattern below.
 *
 * @return array<string, list<string>>
 */
function upsertCommentNamespacesInDocs(): array
{
    $found = [];

    foreach (packageTextFiles() as $path => $content) {
        $isScopedMarkdown = preg_match('#^(?:(?:skills|agents)/.*\.md|commands/.*\.(?:md|inc))$#', $path) === 1;
        $matchCount = preg_match_all('/(?:upsert-comment\.sh|ai-team github-comment <skills>)\s+\S+\s+-\s+([a-z][a-z0-9-]*)/', $content, $matches);

        if (!$isScopedMarkdown || $matchCount === false || $matchCount === 0) {
            continue;
        }

        foreach ($matches[1] as $namespace) {
            $found[$namespace][] = $path;
        }
    }

    return $found;
}

test('every marker namespace passed to a comment publisher in skills/ or agents/ is in the family Authorship trust defines (issue #156)', function (): void {
    $allowedNamespaces = ['cr-comment', 'merge-readiness', 'test-report', 'mysql-report', 'agent-note'];
    $foundNamespaces = upsertCommentNamespacesInDocs();

    // A regex that silently stopped matching would make every assertion below vacuously true, so
    // the extraction itself is proven to still find the one namespace the package already ships
    // beyond the default: merge-readiness (commands/_shared/orchestration/verify-merge-readiness.inc, agents/april.md),
    // each naming it twice — the GitHub issue TL;DR and the pull-request decisions of a JIRA source.
    expect($foundNamespaces)->toHaveKey('merge-readiness');
    expect($foundNamespaces['merge-readiness'])->toHaveCount(4);

    foreach (array_keys($foundNamespaces) as $namespace) {
        expect($allowedNamespaces)->toContain($namespace);
    }
});
