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
        ->and($script)->toContain('#   The script reads no file beside itself, so a caller runs it from the blob of the commit in the store:')
        ->and($script)->toContain('git fsck --full --strict --no-dangling')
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
        'a path with no entry anywhere is refused',
        'a directory is no file',
        'a submodule entry is not a regular file',
        'an exported path that is a directory is not a regular file',
        'a forged tree in the checkout store never reaches the export: it is refused, or it holds the genuine blob',
        'the forged content is never written into the directory',
        'a directory outside the run directory is refused',
        'a directory that is not a trusted-export work directory is refused',
        'a store that borrows the objects of another repository is refused',
        'a store that is not the one of the work directory is refused',
        'a tip that was never fetched into the store is refused',
        'a loose tree rewritten after the build is refused by verify-only',
        'a loose tree rewritten after the build is refused by a second export',
        'the plain read of the rewritten store does not notice, so the check is what refuses',
        'a packed object rewritten after the build is refused',
        'the export points origin/HEAD of the store at the default branch it was given',
        'the export points the default branch ref of the store at the validated commit',
        'a missing default branch name is a usage error',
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
        'a work directory that others can write is refused',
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
        ->and($section)->toContain(
            'The run executes its blob of `TIP` from the store of step 3 and never a file of a worktree, and its header owns the checks.',
        )
        ->and($section)->toContain('**The object store is the export\'s own, never the checkout\'s.**')
        ->and($section)->toContain('A tree planted in that store under the id of the real tree would make the export print `verified` for foreign code.')
        ->and($section)->toContain('It writes no object and no ref into the checkout, and it reads no file of the checkout.')
        ->and($section)->toContain(
            'comes from the package commit that the `pekral/ai-olympus` entry of `composer.lock` at `TIP` pins. '
            . 'The script fetches that commit into the same store',
        )
        ->and($section)->toContain(
            'An empty path list, a `TIP` that is not a full object id, a `TIP` that the store lacks, a path with no entry, a tree, a submodule',
        )
        ->and($section)->toContain(
            '`mktemp -d` created directly below the run directory (`.claude/run/` or `.codex/run/`) with no group or other permission',
        )
        ->and($section)->toContain('A caller lists the exact helper files and every file they source, never a tree')
        ->and($section)->toContain('git init --quiet --bare --template= "<work>/store.git"')
        ->and($section)->toContain('fetch --quiet --depth=1 --no-tags --no-write-fetch-head "https://github.com/<owner>/<name>.git" "${TIP:?}"')
        ->and($section)->toContain(
            '| bash -s -- --store "<work>/store.git" --commit "${TIP:?}" --default-branch "<default branch>" --dest "<work>/tree" <paths>)',
        )
        ->and($section)->toContain('git -C "<work>/store.git" fsck --full --strict --no-dangling')
        ->and($section)->toContain('**The store is checked before every read.**')
        ->and($section)->toContain('Every call of the script runs `git fsck --full --strict --no-dangling` on the store first and refuses on any error.')
        ->and($section)->toContain('The script also sets the two refs of the default branch from the validated `TIP` on every call')
        ->and($section)->toContain('`read-manifest.sh` reads `<ref>:composer.json`, which works in a bare repository.')
        ->and($section)->toContain('A `git merge-base` of the base and the head fails in the depth-1 store when the base is older than `TIP`')
        ->and($section)->toContain('The scans read the history range of the pull request, which the depth-1 store lacks, so they keep the clone of item 6')
        ->and($section)->toContain('The root session also builds the one clone per `TIP` that the scans need, as item 6 directs')
        ->and($section)->toContain('A scan proves its script copies against the recorded clone with the verifier of item 4 and reads the clone read-only.')
        ->and($section)->not->toContain('git fetch --quiet origin')
        ->and($section)->not->toContain('--repo "<checkout>"')
        ->and($section)->toContain('**The root session builds it once, before the first review round.**')
        ->and($section)->toContain('`export=<work> tip=<TIP> package=<commit id or none>` under `## Trusted copy` in the header of the brief itself')
        ->and($section)->toContain(
            'The reviewers and every later agent of the run only read that line and prove their own paths again, '
            . 'after `git fsck` passed on the store, with `--verify-only`',
        )
        ->and($section)->toContain('and none is built a second time for the same `TIP`.')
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
        ->and($parser)->toContain('The export builds its own bare store below the run directory and reads nothing from the checkout.')
        ->and($parser)->toContain(
            'the verifier compares each copy that the default branch tracks at its installed path with that blob and needs no install',
        )
        ->and($delivery)->toContain(
            'The trusted export of `@skills/merge-github-pr/references/merge-exemptions.md` *The trusted classifier* item 7 '
            . 'replaces the clone and the verifier call',
        )
        ->and($delivery)->toContain('as `<work>/tree/<adapter path>` when the trusted export serves the run')
        ->and($krang)->toContain('## Trusted copy       <the one trusted export (`export=<dir> tip=<TIP> package=<commit id or none>`)')
        ->and($krang)->toContain('written by the root session, which builds the export before the first review round and records it itself')
        ->and($krang)->toContain('**The merge-preparation draft joins the first round.**')
        ->and($leonardo)->toContain(
            'read the one the root session recorded under the brief\'s `## Trusted copy`, prove your own paths again with `--verify-only`, and build none',
        );
});

test('the network exception and the consent table name the two fetches of the export', function (): void {
    $rule = exportTrustedCopySource('rules/compound-engineering/orchestration.md');

    expect($rule)->toContain(
        'The same readers may take the trusted export of `skills/merge-github-pr/references/merge-exemptions.md` '
            . '*The trusted classifier* item 7 instead of the clone. The export creates a new bare repository below the run directory',
    )
        ->and($rule)->toContain(
            'from `https://github.com/pekral/ai-olympus.git`.',
        )
        ->and($rule)->toContain(
            '`git fsck` checks the store before every read. The export writes no object and no ref into the checkout and reads nothing from it',
        )
        ->and($rule)->toContain(
            'for the merge scope the pull-request head and base history from the same URL',
        )
        ->and($rule)->toContain(
            '| Build (the root session) or re-prove (`leonardo`, `splinter`) the trusted export of `skills/merge-github-pr/references/merge-exemptions.md`',
        )
        ->and($rule)->toContain('Nothing is written into the checkout; the root session removes it at the end')
        ->and($rule)->toContain(
            'like the clone above, with no install and no gate lock; one `outbound-request` audit line per fetch; nothing is published |',
        )
        ->and($rule)->toContain('**The `april` draft of merge preparation is one more exception, and it adds no fan-out of its own.**');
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

test('the merge-preparation draft is one more blocking dispatch of the first review round and the decisions wait for the barrier', function (): void {
    $readiness = exportTrustedCopySource('commands/_shared/orchestration/verify-merge-readiness.inc');
    $april = exportTrustedCopySource('agents/april.md');
    $preparation = exportTrustedCopySource('commands/_shared/orchestration/merge-preparation.inc');

    expect($readiness)->toContain('**Prepare the draft while the review round runs.**')
        ->and($readiness)->toContain(
            'dispatch `april` in *Merge-preparation draft mode* as one more blocking `Task` '
            . 'in the first message that dispatches the review round, on every path',
        )
        ->and($readiness)->not->toContain('skip the draft and run the dispatch below unchanged')
        ->and($readiness)->toContain('The draft publishes nothing and deletes nothing.')
        ->and($readiness)->toContain('It renders no `Decisions before merge`, because the round can open or settle a decision.')
        ->and($readiness)->toContain(
            'It renders `Decisions before merge` again from the brief\'s `## Open decisions` and `## Decided before merge`, and it fills the verdict',
        )
        ->and($readiness)->toContain('A head that moved after the draft was prepared discards the draft')
        ->and($readiness)->toContain('Before the first review round, the root session builds the trusted export')
        ->and($preparation)->toContain('`Task` in the first message of the review round, on every path')
        ->and($april)->toContain('## Merge-preparation draft mode')
        ->and($april)->toContain('as one more blocking `Task` in the first message of the review round')
        ->and($april)->toContain('Render no `Decisions before merge`: the round can change the decisions.')
        ->and($april)->toContain('renders `Decisions before merge` again from the brief after the barrier');
});

test('the manifest reader works in a bare repository and the classifier is pinned there', function (): void {
    $reader = exportTrustedCopySource('commands/_shared/read-manifest.sh');
    $classifier = exportTrustedCopySource('commands/_shared/classify-risk.sh');

    expect($reader)->toContain('git ls-tree "$ref" -- composer.json')
        ->and($reader)->toContain('git show "$ref:$(git rev-parse --show-prefix 2>/dev/null)composer.json"')
        ->and($reader)->not->toContain('"$ref:./composer.json"')
        ->and($reader)->toContain('a bare repository reads the manifest of the default branch')
        ->and($reader)->toContain('a bare repository prints the default-branch ref')
        ->and($classifier)->toContain('a project critical path is CRITICAL in a bare repository too')
        ->and($classifier)->toContain('a bare repository names the project force');
});

test('the scans reuse the one clone that the root session recorded', function (): void {
    $history = exportTrustedCopySource('skills/git-history-exposure-audit/SKILL.md');
    $integrity = exportTrustedCopySource('skills/test-audit/references/test-integrity.md');
    $public = exportTrustedCopySource('skills/laravel-public-files-audit/SKILL.md');

    expect($history)->toContain('the one clone per `TIP` that the root session built and recorded under `## Trusted copy` (item 7 there)')
        ->and($history)->not->toContain('which the review creates itself before its first scan command')
        ->and($integrity)->toContain('the one that the root session built for this `TIP` and recorded under `## Trusted copy`')
        ->and($public)->toContain('The review uses the clone that the root session recorded under `## Trusted copy`, and builds none.');
});
