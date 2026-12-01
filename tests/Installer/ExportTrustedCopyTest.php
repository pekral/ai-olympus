<?php

declare(strict_types = 1);

// The trusted export (issue #761). The behavioural proof lives in the self-tests of the shell scripts, because a Pest test
// does not exec a real .sh. These tests pin that the self-tests cover each scenario of the issue, and that the shipped texts
// state the rule the scripts enforce.

function exportTrustedCopySource(string $relativePath): string
{
    return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $relativePath);
}

test('the export script is executable, runs once in the shell self-tests, and reads no file beside itself', function (): void {
    $path = dirname(__DIR__, 2) . '/skills/_shared/export-trusted-copy.sh';
    $script = exportTrustedCopySource('skills/_shared/export-trusted-copy.sh');
    /** @var array{scripts: array<string, array<int, string>>} $composer */
    $composer = json_decode(exportTrustedCopySource('composer.json'), associative: true, flags: JSON_THROW_ON_ERROR);

    expect(is_executable($path))->toBeTrue()
        ->and($script)->toStartWith('#!/usr/bin/env bash')
        ->and($script)->toContain('#   The script reads no file beside itself, so a caller runs it from the blob of the commit:')
        ->and($script)->toContain('export GIT_NO_REPLACE_OBJECTS=1')
        ->and($script)->toContain('GIT_CONFIG_KEY_0=core.hooksPath GIT_CONFIG_VALUE_0=/dev/null')
        ->and($script)->not->toContain('composer install')
        ->and($script)->not->toContain('run-gate.sh')
        ->and(substr_count(implode(' ', $composer['scripts']['shell-self-tests']), ' skills/_shared/export-trusted-copy.sh '))->toBe(1);
});

test('the export self-test pins every refusal of the issue and the tip that moves', function (): void {
    $script = exportTrustedCopySource('skills/_shared/export-trusted-copy.sh');

    foreach ([
        'a changed exported file is refused by verify-only',
        'a changed exported file is never overwritten by a second export',
        'a path with no blob anywhere is refused',
        'one refused path refuses the whole export',
        'a project skill that is a symbolic link is refused',
        'a file below a symbolically linked directory of the commit is refused',
        'a blob that is a symbolic link is refused',
        'a symbolic link in the directory is refused',
        'a symbolically linked directory in the directory is refused',
        'an empty path list is a usage error',
        'a ref name in place of a commit id is a usage error',
        'a short commit id is a usage error',
        'a path with a parent component is a usage error',
        'a package helper with no composer.lock pin is refused',
        'a package pin that is not a full object id is refused',
        'a package pin whose commit cannot be fetched is refused',
        'a helper the project does not track comes from the pinned package commit',
        'a replacement object for the blob does not change the exported content',
        'a tip that moved and changed no helper blob keeps the export and its verdict',
        'a tip that moved and changed a helper blob refuses the export',
        'a directory that holds foreign files is not an export',
        'a directory that others can write is refused',
    ] as $label) {
        expect($script)->toContain($label);
    }
});

test('the verifier reads a tracked copy against its blob and keeps every other refusal', function (): void {
    $script = exportTrustedCopySource('skills/_shared/verify-installed-copy.sh');

    expect($script)->toContain('#   3. For a path below an installed `skills/` or `commands/` directory that the default branch does not track at that')
        ->and($script)->toContain(
            '#      A path that the default branch tracks at the installed path needs no recorded hash: its blob at the commit is the',
        )
        ->and($script)->toContain('"$(git -C "$root" cat-file -t "$commit:$path" </dev/null 2>/dev/null)" != \'blob\' ]]; then');

    foreach ([
        'a copy the default branch tracks needs no recorded hash and no installer',
        'a tracked copy that differs from its blob is refused without a recorded hash',
        'a tracked copy that is a symbolic link is still refused',
        'a tracked copy that is missing is still refused',
        'a copy with no recorded reference is refused',
        'a copy the default branch does not ship or track is refused',
        'a root whose git directory another worktree shares is refused',
    ] as $label) {
        expect($script)->toContain($label);
    }
});

test('the trusted classifier section owns the export, the installs only for an untracked file, and the credential helper', function (): void {
    $section = installerDocsSection(
        exportTrustedCopySource('skills/merge-github-pr/references/merge-exemptions.md'),
        '## The trusted classifier — the default-branch copy',
    );

    expect($section)->toContain('7. **The trusted export — no clone, no install, no gate lock.**')
        ->and($section)->toContain('`<skills>/_shared/export-trusted-copy.sh`, whose header owns the checks')
        ->and($section)->toContain(
            'comes from the package commit that the `pekral/ai-olympus` entry of `composer.lock` at `TIP` pins, fetched by object id',
        )
        ->and($section)->toContain('An empty path list, a `TIP` that is not a full object id, a path with no blob, a blob that is a symbolic link')
        ->and($section)->toContain('A caller lists the exact helper files and every file they source, never a tree')
        ->and($section)->toContain('`git fetch --quiet origin "+refs/heads/<default branch>:refs/remotes/origin/<default branch>"`')
        ->and($section)->toContain('`export=<export> tip=<TIP> package=<commit id or none>` under `## Trusted copy` in the brief')
        ->and($section)->toContain('A second export or clone for the same `TIP` is never built.')
        ->and($section)->toContain('A move that changes no listed blob keeps the export and its verdict. A move that changes one refuses it')
        ->and($section)->toContain('`run-gate.sh` is not involved')
        ->and($section)->toContain('so the clone runs no install for a tracked file')
        ->and($section)->toContain('The installs run only when the list holds a file that the default branch neither ships nor tracks')
        ->and($section)->toContain('--config credential.helper= --config \'credential.helper=!gh auth git-credential\'')
        ->and($section)->toContain('and no export (item 7)')
        ->and($section)->toContain('Item 7 replaces the clone where it applies.');
});

test('every reader of a trusted copy takes the export through the one owner and the brief records it once', function (): void {
    $parser = exportTrustedCopySource('skills/merge-github-pr/references/trusted-record-parser.md');
    $delivery = exportTrustedCopySource('commands/_shared/security-delivery.inc');
    $krang = exportTrustedCopySource('commands/_shared/krang-workflow.inc');
    $leonardo = exportTrustedCopySource('agents/leonardo.md');

    expect($parser)->toContain('**The export replaces the clone.** Wherever this file names `<clone>` for a trusted copy, it reads the trusted export')
        ->and($parser)->toContain('The export needs no clone, no install, and no gate lock, and one export serves every agent of the run.')
        ->and($parser)->toContain(
            'the verifier compares each copy that the default branch tracks at its installed path with that blob and needs no install',
        )
        ->and($delivery)->toContain(
            'The trusted export of `@skills/merge-github-pr/references/merge-exemptions.md` *The trusted classifier* item 7 '
            . 'replaces the clone and the verifier call',
        )
        ->and($delivery)->toContain('as `<export>/<adapter path>` when the trusted export serves the run')
        ->and($krang)->toContain('## Trusted copy       <the one trusted export (`export=<dir> tip=<TIP> package=<commit id or none>`)')
        ->and($krang)->toContain('every later agent of the run reads it and proves the copy again, and builds none for the same `TIP`')
        ->and($leonardo)->toContain(
            'reuse the one the brief\'s `## Trusted copy` records after your own verifier call, and build none for the same `TIP`',
        );
});

test('the network exception and the consent table name the two fetches of the export', function (): void {
    $rule = exportTrustedCopySource('rules/compound-engineering/orchestration.md');

    expect($rule)->toContain(
        'The same readers may take the trusted export of `skills/merge-github-pr/references/merge-exemptions.md` '
            . '*The trusted classifier* item 7 instead of the clone',
    )
        ->and($rule)->toContain('from `https://github.com/pekral/ai-olympus.git`. It runs no install and takes no gate lock')
        ->and($rule)->toContain(
            '| Build or re-prove the trusted export of `skills/merge-github-pr/references/merge-exemptions.md` *The trusted classifier* item 7',
        )
        ->and($rule)->toContain('with no install and no gate lock; one `outbound-request` audit line per fetch; nothing is published |');
});

test('the history-exposure line never stands in the header block of the GitHub record', function (): void {
    $template = exportTrustedCopySource('skills/code-review-github/templates/pr-comment-output.md');
    $tldrStart = (int) strpos($template, "\n## TL;DR\n");
    $tldr = substr($template, $tldrStart, (int) strpos($template, "\n## Technical Review\n") - $tldrStart);
    $functionalStart = (int) strpos($template, "\n## Functional Review\n");
    $functional = substr($template, $functionalStart, 1_500);
    $publisher = exportTrustedCopySource('commands/_shared/code-review-github/post-inline-review.sh');
    $contract = exportTrustedCopySource('skills/code-review-github/references/cr-wrapper-contract.md');
    $cr = exportTrustedCopySource('skills/_shared/cr-header.sh');

    expect($tldr)->not->toContain('History exposure:')
        ->and($functional)->toContain(
            'History exposure: not run — the repository is private.  *(render this one body line when the reviewed repository is private, '
            . 'as the first line under this `## Functional Review` heading, never in the header block above and never under `## TL;DR`',
        )
        ->and($publisher)->toContain('if cr_header_focused_marker <"$TMP_ROOT/meta.md" && [[ "$CR_FOCUSED_CANONICAL" -ne 1 ]]; then')
        ->and($publisher)->toContain('a full-review record with the history-exposure line in the header block publishes nothing')
        ->and($publisher)->toContain('a full-review record with the history-exposure line in the body publishes')
        ->and($publisher)->toContain('the canonical focused-scope record of a focused tooling merge run publishes')
        ->and($publisher)->toContain('a focused-scope line with another value publishes nothing')
        ->and($contract)->toContain('- **A full-review record never reads as focused.**')
        ->and($cr)->toContain('focused marker: a full review with the history-exposure line under Functional Review reads as not focused')
        ->and($cr)->toContain('focused marker: the history-exposure line in the header block reads as focused');
});

test('the merge-preparation draft runs beside the review round and only the verdict fields wait for the barrier', function (): void {
    $readiness = exportTrustedCopySource('commands/_shared/orchestration/verify-merge-readiness.inc');
    $april = exportTrustedCopySource('agents/april.md');

    expect($readiness)->toContain('**Prepare the draft while the review round runs.**')
        ->and($readiness)->toContain(
            'In a run that starts its dispatches in the background (the operator batch of `commands/_shared/orchestration/batch-preparation.inc`)',
        )
        ->and($readiness)->toContain('In a run that dispatches one agent at a time, skip the draft and run the dispatch below unchanged.')
        ->and($readiness)->toContain('The draft publishes nothing and deletes nothing.')
        ->and($readiness)->toContain(
            'It fills only the verdict, the head SHA, the effective diff fingerprint, the gate result, and the acceptance-compliance block',
        )
        ->and($readiness)->toContain('A head that moved after the draft was prepared discards the draft')
        ->and($april)->toContain('## Merge-preparation draft mode')
        ->and($april)->toContain('It publishes nothing and deletes nothing.')
        ->and($april)->toContain('it discards the draft when the head moved');
});
