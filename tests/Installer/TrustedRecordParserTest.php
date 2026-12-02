<?php

declare(strict_types = 1);

function trustedRecordParserSource(string $relativePath): string
{
    $path = dirname(__DIR__, 2) . '/' . $relativePath;

    return is_file($path) ? (string) file_get_contents($path) : '';
}

test('the merge gate reads the review record only with the verified default-branch copy of its parser', function (): void {
    $owner = trustedRecordParserSource('skills/merge-github-pr/references/trusted-record-parser.md');

    expect($owner)->toStartWith('# The trusted record parser — the default-branch copy')
        ->and($owner)->toContain('This file is the one owner of the rule.')
        ->and($owner)->toContain('`references/merge-exemptions.md` *The trusted classifier* item 6')
        ->and($owner)->toContain('One clone serves the classifier, the loader, and the parser.')
        ->and($owner)->toContain('`<clone>/skills/code-review-github/scripts/load-issue.sh` and `<clone>/skills/_shared/cr-header.sh`')
        ->and($owner)->toContain('run the copies below `<clone>/.claude/skills/` on Claude Code and below `<clone>/.agents/skills/` on Codex')
        ->and($owner)->toContain('Never run a copy from the main worktree')
        ->and($owner)->toContain(
            'Run the shell call of *The trusted classifier* item 4, with its two `export` lines, its ref check, and its `TIP` check',
        )
        ->and($owner)->toContain(
            '1. The paths the verifier checks are `skills/code-review-github/scripts/load-issue.sh '
            . 'skills/_shared/cr-header.sh skills/_shared/review-trust.jq`.',
        )
        ->and($owner)->toContain(
            'the verdict `installed-copy-verdict=verified` are `"<clone>/skills/code-review-github/scripts/load-issue.sh" "<PR-URL>" > "<loader-file>"'
            . ' && "<clone>/skills/_shared/cr-header.sh" --focused-marker "<loader-file>"'
            . ' && "<clone>/skills/_shared/cr-header.sh" --report "<loader-file>"`',
        )
        ->and($owner)->not->toContain('GIT_CONFIG_COUNT=2')
        ->and($owner)->toContain(
            '`.claude/skills/code-review-github/scripts/load-issue.sh .claude/skills/_shared/cr-header.sh '
            . '.claude/skills/_shared/review-trust.jq .claude/skills/_shared/verify-installed-copy.sh`',
        )
        ->and($owner)->toContain('Keep the output of the parser as text in the context of the run, never in a file.')
        ->and($owner)->toContain('A loader document that another copy of the loader wrote is never parsed and never read for a merge decision.')
        ->and($owner)->toContain('A step after the gate never runs the loader or the parser again.')
        ->and($owner)->toContain('**No verified copy, no document — the merge stops.**')
        ->and($owner)->toContain('The GitHub MCP server never stands in for the trusted copy.')
        ->and($owner)->toContain('do not merge')
        ->and($owner)->not->toContain('<main>')
        ->and(trustedRecordParserSource('skills/merge-github-pr/references/merge-exemptions.md'))
        ->toContain('No command ran in it except the commands of this section and of `references/trusted-record-parser.md`');
});

test('every merge-gate reader of the review record names the trusted copy and its one owner', function (): void {
    $command = '`<skills>/_shared/cr-header.sh --report <loader-file>`';

    foreach ([
        'skills/merge-github-pr/SKILL.md' => 'references/trusted-record-parser.md',
        'skills/merge-github-pr/references/merge-exemptions.md' => 'references/trusted-record-parser.md',
        'skills/merge-github-pr/references/low-risk-path.md' => 'references/trusted-record-parser.md',
        'commands/_shared/orchestration/verify-merge-readiness.inc' => '@skills/merge-github-pr/references/trusted-record-parser.md',
        'rules/git/pull-requests.md' => '@skills/merge-github-pr/references/trusted-record-parser.md',
    ] as $file => $pointer) {
        $content = trustedRecordParserSource($file);

        expect($content)->toContain($pointer)
            ->and(substr_count($content, $command))->toBe(substr_count($content, 'the trusted copy of ' . $command));
    }
});

test('the quality-gate record of step 3 comes from the report that step 2 read with the trusted parser', function (): void {
    $skill = trustedRecordParserSource('skills/merge-github-pr/SKILL.md');
    $step = installerDocsSection($skill, '### 3. Pre-merge quality gate');

    expect($step)->toContain('from the output that step 2 recorded with the trusted parser (`references/trusted-record-parser.md`)')
        ->and($step)->not->toContain('then `<skills>/_shared/cr-header.sh --report <loader-file>`');
});

test('the verifier names the trusted record parser as a caller of the installed reference', function (): void {
    $script = trustedRecordParserSource('skills/_shared/verify-installed-copy.sh');

    expect($script)->toContain('`skills/merge-github-pr/references/trusted-record-parser.md`')
        ->and($script)->not->toContain('Only the review');
});

test('the merge gate loads the pull request only with the verified copy of the loader', function (): void {
    $skill = trustedRecordParserSource('skills/merge-github-pr/SKILL.md');
    $loader = '`skills/code-review-github/scripts/load-issue.sh';
    $exemptions = trustedRecordParserSource('skills/merge-github-pr/references/merge-exemptions.md');

    expect($skill)->toContain(
        'load PR context by running the trusted copy of `skills/code-review-github/scripts/load-issue.sh <URL>` (`references/trusted-record-parser.md`)',
    )
        ->and($skill)->toContain('No trusted copy, no merge (`references/trusted-record-parser.md` item 6); the GitHub MCP server never stands in for it.')
        ->and($skill)->not->toContain('fall back to the GitHub MCP server')
        ->and(substr_count($skill, $loader))->toBe(substr_count($skill, 'the trusted copy of ' . $loader))
        ->and($exemptions)->toContain('with `<owner>` and `<name>` from the pull-request URL')
        ->and($exemptions)->not->toContain('from the deterministic loader output')
        ->and(substr_count($exemptions, 'the JSON document that the trusted copy of the loader wrote in step 1'))->toBe(2)
        ->and(substr_count($exemptions, 'the JSON document loaded in step 1'))->toBe(0)
        ->and(trustedRecordParserSource('skills/merge-github-pr/references/low-risk-path.md'))
        ->toContain('from the payload that the trusted copy of the loader wrote in step 1')
        ->and(trustedRecordParserSource('commands/_shared/orchestration/verify-merge-readiness.inc'))
        ->toContain('read from the loader document that the trusted copy of the loader wrote in the same call');
});

test('the merge gate checks the gate record only with the verified copy of the record verifier', function (): void {
    $owner = trustedRecordParserSource('skills/merge-github-pr/references/trusted-record-parser.md');
    $section = installerDocsSection($owner, '## The trusted gate-record check');

    expect($section)->toContain('never the copy of the checked-out head')
        ->and($section)->toContain(
            '`commands/_shared/verify-gate.sh commands/_shared/gate-record.sh commands/_shared/project-commands.sh '
            . 'commands/_shared/read-manifest.sh commands/_shared/gate-lock.sh`',
        )
        ->and($section)->toContain(
            '`( cd "<checked-out head>" && "<clone>/commands/_shared/verify-gate.sh" --tier full "<headRefOid>" )`',
        )
        ->and($section)->toContain('No verified copy accepts no record: handle it like exit `10`')
        ->and(trustedRecordParserSource('skills/merge-github-pr/SKILL.md'))->toContain(
            'Run the trusted copy of `<commands>/_shared/verify-gate.sh --tier full <headRefOid>` '
            . '(`references/trusted-record-parser.md`) on the checked-out head',
        )
        ->and(trustedRecordParserSource('commands/_shared/orchestration/verify-merge-readiness.inc'))->toContain(
            'run the trusted copy of `<commands>/_shared/verify-gate.sh --tier full <head SHA>`',
        );
});

test('the ownership check is one git-only comparison that names no clone and no confirming copy', function (): void {
    $owner = trustedRecordParserSource('skills/merge-github-pr/references/trusted-record-parser.md');
    $section = installerDocsSection($owner, '## The trusted ownership check');
    $guard = '`<skills>/_shared/assert-current-repo.sh';

    expect($section)->toContain('creates no clone, no export, and no other copy of any repository')
        ->and($section)->toContain('1. **Compare with the remotes of the checkout.**')
        ->and($section)->toContain('2. **The verdict is final.**')
        ->and($section)->toContain('Exit `4` and exit `5` stop the run, and exit `0` continues it.')
        ->and($section)->toContain('No path confirms or replaces the verdict with a second check.')
        ->and($section)->toContain(
            'no run executes `assert-current-repo.sh` from the checkout, from the branch under review, '
            . 'or from a copy of the default branch as the verdict of this check',
        )
        ->and($section)->not->toContain('<clone>')
        ->and($section)->not->toContain('installed-copy-verdict')
        ->and($section)->not->toContain('verify-installed-copy')
        ->and($section)->not->toContain('Confirm with the verified copy')
        ->and($section)->not->toContain('No verified copy proves no ownership')
        ->and($section)->not->toContain('Create the clone only after');

    foreach ([
        'skills/merge-github-pr/SKILL.md',
        'skills/merge-github-pr-fast/SKILL.md',
        'commands/_shared/orchestration/verify-merge-readiness.inc',
    ] as $file) {
        $content = trustedRecordParserSource($file);

        expect($content)->toContain('*The trusted ownership check*')
            ->and($content)->toContain('`git` only')
            ->and($content)->not->toContain($guard);
    }

    expect(trustedRecordParserSource('skills/merge-github-pr/SKILL.md'))
        ->toContain('Exit code `4` means the PR lives in a different repository')
        ->toContain('Exit code `5` means ownership could not be proven')
        ->and(trustedRecordParserSource('skills/merge-github-pr/references/merge-exemptions.md'))
        ->not->toContain('the ownership check, the loader');
});

test('a clone or an export is created only after the ownership check matched and only for the matched pair', function (): void {
    $owner = trustedRecordParserSource('skills/merge-github-pr/references/trusted-record-parser.md');
    $procedure = installerDocsSection($owner, '## The procedure');
    $section = installerDocsSection($owner, '## The trusted ownership check');

    expect($procedure)->toContain(
        'Create the clone or the export only after *The trusted ownership check* below matched, '
        . 'and only for the `<owner>/<name>` pair that it matched, never for another pair.',
    )
        ->and(trustedRecordParserSource('skills/merge-github-pr-fast/SKILL.md'))->toContain(
            'Only after a match, create the untouched clone',
        )
        ->and($section)->toContain('`git -C "<checkout>" remote get-url --all "<remote>"`')
        ->and($section)->toContain('`git -C "<checkout>" remote get-url --push --all "<remote>"`')
        ->and($section)->toContain('No URL matches: the pull request belongs to another repository. Stop as exit `4`.')
        ->and($section)->toContain('or a `git` command that failed: the ownership is not resolved. Stop as exit `5`.')
        ->and($section)->toContain('Run no script of the repository, and no code of any other repository, in this item.')
        ->and($section)->toContain('no weaker check takes over when item 1 cannot decide');
});

test('the ownership comparison reads every URL by the rules of the ownership script', function (): void {
    $owner = trustedRecordParserSource('skills/merge-github-pr/references/trusted-record-parser.md');
    $section = installerDocsSection($owner, '## The trusted ownership check');

    expect($section)->toContain('reproduce `github_nwo_from_url` of `<skills>/_shared/assert-current-repo.sh`')
        ->and($section)->toContain('A case that these rules do not state is a refusal.')
        ->and($section)->toContain('Refuse a URL with a line break, a `%`, or a `\`.')
        ->and($section)->toContain('The scheme is the text before the first `://`, in lower case, without a leading `git+`.')
        ->and($section)->toContain('The authority is the text after `://` up to the first `/`, `?`, or `#`.')
        ->and($section)->toContain('is scp-style only when a `:` comes before any `/`')
        ->and($section)->toContain(
            'The host is the authority after its last `@`, cut at its first `:`, so a port never counts, for any scheme. '
            . 'Write it in lower case and drop one leading `www.`.',
        )
        ->and($section)->toContain('Refuse it when any `/`-separated segment is `.` or `..`.')
        ->and($section)->toContain('is neither `.` nor `..`')
        ->and($section)->toContain('Its scheme must be `https` or `http`, and its host must be exactly `github.com`.')
        ->and($section)->toContain('and its scheme is empty, `ssh`, `git`, `https`, or `http`.')
        ->and($section)->toContain('when its scheme is empty or `ssh` and `ssh -G` resolves its host to `github.com`');
});

test('the remote reads run under the trusted git environment and name its owner', function (): void {
    $owner = trustedRecordParserSource('skills/merge-github-pr/references/trusted-record-parser.md');
    $section = installerDocsSection($owner, '## The trusted ownership check');
    $exemptions = trustedRecordParserSource('skills/merge-github-pr/references/merge-exemptions.md');
    $exports = installerDocsSection($exemptions, '## The trusted classifier');

    expect($section)->toContain('**Run every read under the trusted git environment.**')
        ->and($section)->toContain(
            'Start the shell call with the two `export` lines of `references/merge-exemptions.md` '
            . '*The trusted classifier* item 4.',
        )
        ->and($section)->toContain('an inherited `GIT_CONFIG_PARAMETERS`, and replacement objects then rewrite no URL.')
        ->and($section)->not->toContain('GIT_CONFIG_GLOBAL')
        ->and($exports)->toContain('GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1')
        ->and($exports)->toContain('unset GIT_CONFIG_PARAMETERS; export GIT_NO_REPLACE_OBJECTS=1');
});

test('the remote comparison strips the userinfo inside the authority only and never quotes a raw URL', function (): void {
    $owner = trustedRecordParserSource('skills/merge-github-pr/references/trusted-record-parser.md');
    $section = installerDocsSection($owner, '## The trusted ownership check');
    $read = strpos($section, '3. List the remotes of `<checkout>`');
    $compare = strpos($section, '4. Count a URL of item 1.3');

    expect($read)->toBeInt()
        ->and($compare)->toBeInt()
        ->and($section)->toContain('so no raw URL reaches the context of the run')
        ->and($section)->toContain('set -o pipefail; <the git command> 2>/dev/null | sed -E')
        ->and($section)->toContain(
            '-e \'s|.*[%\\\\].*|%|\' -e \'s|^([^/]*://)[^/?#]*@|\\1|\' -e \'\\#://#!s|^[^:/]*@||\'',
        )
        ->and($section)->toContain('replaces a line with a `%` or a `\` by `%`, which item 1.1 refuses')
        ->and($section)->toContain('strips the userinfo only inside the authority of a URL with `://`')
        ->and($section)->toContain('The third runs only on a line without `://`')
        ->and($section)->toContain('so `<host>:<token>@github.com:<owner>/<name>` stays unchanged and its host stays `<host>`')
        ->and($section)->toContain('The output keeps the scheme')
        ->and($section)->not->toContain('[^/]*@#')
        ->and($section)->toContain('its path is a `/` followed by the text after that `:`')
        ->and($section)->toContain('has an empty owner and is refused')
        ->and($section)->toContain(
            'A raw remote URL is never quoted in a report, a note, or a handoff, in the report of an exit `4` or `5` stop included.',
        )
        ->and($read < $compare)->toBeTrue();
});

test('the remote comparison counts an ssh host alias that resolves to github.com, as the ownership script does', function (): void {
    $owner = trustedRecordParserSource('skills/merge-github-pr/references/trusted-record-parser.md');
    $section = installerDocsSection($owner, '## The trusted ownership check');
    $script = trustedRecordParserSource('skills/_shared/assert-current-repo.sh');

    expect($section)->toContain('Use `git` only, and the one `ssh -G` of item 1.4.')
        ->and($section)->toContain('`ssh -G -- "<host>" 2>/dev/null | awk \'$1 == "hostname" { print tolower($2); exit }\'`')
        ->and($section)->toContain('`^[A-Za-z0-9][A-Za-z0-9._-]*$`, so it never starts with a dash')
        ->and($section)->toContain('The host is counted only when the output is exactly `github.com`.')
        ->and($section)->toContain('opens no connection. A refused or failed `ssh -G`')
        ->and($section)->toContain('No remote, no counted URL, or a `git` command that failed: the ownership is not resolved.')
        ->and($script)->toContain('ssh -G -- "$host"');
});

test('the fast merge loads the pull request and checks the gate record only with the verified copies', function (): void {
    $owner = trustedRecordParserSource('skills/merge-github-pr/references/trusted-record-parser.md');
    $section = installerDocsSection($owner, '## The fast merge');
    $skill = trustedRecordParserSource('skills/merge-github-pr-fast/SKILL.md');
    $steps = installerDocsSection($skill, '### 1. Resolve the pull request')
        . installerDocsSection($skill, '### 2. Security check — one pass, inline')
        . installerDocsSection($skill, '### 3. The gate');
    $loader = '`skills/code-review-github/scripts/load-issue.sh';
    $verifier = '`<commands>/_shared/verify-gate.sh';

    expect($section)->toContain('the path the verifier checks is `skills/code-review-github/scripts/load-issue.sh`')
        ->and($section)->toContain(
            '`"<clone>/skills/code-review-github/scripts/load-issue.sh" "<PR-URL>" > "<loader-file>"`',
        )
        ->and($section)->toContain('No verified copy, no document: the run stops and merges nothing.')
        ->and($owner)->toContain('the *Fallback gate* of `@skills/merge-github-pr-fast/SKILL.md` run it the same way')
        ->and($steps)->toContain('(`@skills/merge-github-pr/references/trusted-record-parser.md` *The fast merge*)')
        ->and($steps)->toContain(
            '(`@skills/merge-github-pr/references/trusted-record-parser.md` *The trusted gate-record check*)',
        )
        ->and($steps)->toContain('BASE_REF="$(jq -r \'.baseRefName\' "<loader-file>")"')
        ->and($steps)->not->toContain('skills/code-review-github/scripts/load-issue.sh <URL> | jq')
        ->and(substr_count($steps, $loader))->toBe(substr_count($steps, 'the trusted copy of ' . $loader))
        ->and(substr_count($steps, $verifier))->toBe(substr_count($steps, 'the trusted copy of ' . $verifier))
        ->and($steps)->toContain(
            'Compare the URL with the remotes of the checkout using `git` only: no clone exists yet, '
            . 'and none is created for this check.',
        )
        ->and($steps)->toContain(
            'Only after a match, create the untouched clone of `@skills/merge-github-pr/references/merge-exemptions.md` '
            . '*The trusted classifier* item 6.',
        )
        ->and(installerDocsSection($skill, '### 6. Merge'))
        ->toContain(
            'After the fallback gate no copy runs again: read `gh pr view <URL> --json state,mergeCommit` instead.',
        );
});

test('the HOTFIX coverage exception reads the fresh verdict that the trusted check took before the gate', function (): void {
    $owner = trustedRecordParserSource('skills/merge-github-pr/references/trusted-record-parser.md');
    $section = installerDocsSection($owner, '## The trusted gate-record check');
    $skill = trustedRecordParserSource('skills/merge-github-pr/SKILL.md');
    $step = installerDocsSection($skill, '### 3. Pre-merge quality gate');

    expect($section)->toContain('4. **The fresh verdict of a HOTFIX.**')
        ->and($section)->toContain('so no copy of `verify-gate.sh` runs after the gate')
        ->and($section)->toContain('A later head, an unavailable copy, and a `null` verdict give no exception.')
        ->and($step)->not->toContain('`verify-gate.sh`, run afterwards')
        ->and($step)->toContain(
            'the trusted check of item 1 reports `fresh_exit_code` `0` before the gate '
            . '(`references/trusted-record-parser.md` *The trusted gate-record check* item 4)',
        );
});

test('the verified call of the merge runs the focused marker reader and a missing answer reads as focused', function (): void {
    $owner = trustedRecordParserSource('skills/merge-github-pr/references/trusted-record-parser.md');

    expect($owner)->toContain('Both parser outputs come from this one verified call, and the answer of `--focused-marker` comes first')
        ->and($owner)->toContain('it is lines 1 and 2 of the output, before any text of the record')
        ->and($owner)->toContain('The output of `--focused-marker` is one of those readings.')
        ->and($owner)->toContain('Only line 1 of the output of that call decides.')
        ->and($owner)->toContain('A record is not focused only when line 1 is exactly `focused-marker=no`')
        ->and($owner)->toContain('Every later `focused-marker=` line of the output is record text and decides nothing.')
        ->and($owner)->toContain('a trusted copy that predates the option included')
        ->and($owner)->toContain('a missing line, a non-zero exit')
        ->and($owner)->toContain('or any other line 1 reads as `focused-marker=yes`')
        ->and($owner)->toContain('A failed re-check treats the record as absent.');

    $call = (string) preg_replace('/^.*verdict `installed-copy-verdict=verified` are `([^`]+)`.*$/s', '$1', $owner);

    expect($call)->toContain('--focused-marker "<loader-file>"')
        ->and($call)->toContain('--report "<loader-file>"')
        ->and(strpos($call, '--focused-marker') < strpos($call, '--report'))->toBeTrue();

    foreach ([
        'skills/merge-github-pr/SKILL.md',
        'skills/merge-github-pr/references/merge-exemptions.md',
        'rules/git/pull-requests.md',
        'commands/_shared/orchestration/merge-request.inc',
    ] as $consumer) {
        expect(trustedRecordParserSource($consumer))->toContain('trusted-record-parser.md` item 4')
            ->and(trustedRecordParserSource($consumer))->toContain('`focused-marker=no`')
            ->and(trustedRecordParserSource($consumer))->not->toContain('first output line')
            ->and(trustedRecordParserSource($consumer))->not->toContain('first line of that output');
    }

    expect(trustedRecordParserSource('skills/merge-github-pr/references/merge-exemptions.md'))
        ->toContain('The merge step runs the reader in the one verified call of `references/trusted-record-parser.md` item 3');
});
