<?php

declare(strict_types = 1);

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

function mergeRiskSource(string $relativePath): string
{
    return packageSource($relativePath);
}

test(
    'every code review template renders one merge risk header line between the security assessment and the reviewed revision',
    function (string $template): void {
        $content = mergeRiskSource($template);
        $line = '**Merge risk:** {low | medium | high} — {one plain-language sentence on why, derived from the script output and the diff}'
            . ' · {the `merge-risk-segments=` value, verbatim}'
            . ' · error detection: {ok | poor — each blanket or empty catch with its `file:line` | not checked — <reason>}'
            . ' · up to {short SHA}';

        expect(substr_count($content, $line))->toBe(1)
            ->and(substr_count($content, '**Merge risk:**'))->toBe(1)
            ->and(strpos($content, '**Security assessment:**'))->toBeLessThan((int) strpos($content, '**Merge risk:**'))
            ->and(strpos($content, '**Merge risk:**'))->toBeLessThan((int) strpos($content, '**Reviewed revision:**'))
            ->and(stripos($line, 'alignment'))->toBeFalse();
    },
)->with([
    'core review' => ['skills/code-review/templates/review-output.md'],
    'GitHub wrapper' => ['skills/code-review-github/templates/pr-comment-output.md'],
]);

test('the JIRA and Bugsnag wrappers inherit the merge risk line from the GitHub template', function (string $template): void {
    $content = mergeRiskSource($template);

    expect($content)->toContain('This wrapper renders `@skills/code-review-github/templates/pr-comment-output.md` verbatim')
        ->and($content)->not->toContain('**Merge risk:**');
})->with([
    'Bugsnag' => ['skills/code-review-bugsnag/templates/github-output.md'],
    'JIRA' => ['skills/code-review-jira/templates/github-output.md'],
]);

test('the code review rule states that a script computes the merge risk and that the line adds no finding', function (): void {
    $rule = mergeRiskSource('rules/code-review/general.md');

    expect(substr_count($rule, '**Merge risk — one triage grade for a person who reads many pull requests.**'))->toBe(1)
        ->and($rule)->toContain('`Security assessment:`, `Merge risk:`, `Reviewed revision:`')
        ->and($rule)->toContain('1. **A script computes the grade, never the reviewer.** Run `<commands>/_shared/classify-risk.sh --merge-risk')
        ->and($rule)->toContain('3. **Production monitoring is never claimed.** When the assignment requires that a new failure path alerts in production')
        ->and($rule)->toContain('that point goes on the `Not verified:` line with the step that settles it.')
        ->and($rule)->toContain(
            '4. **The line adds no finding, and at the merge a verdict of the script selects the merge path.**',
        )
        ->and($rule)->toContain('The line itself adds no finding and no severity, and never replaces the `Merge verdict:` line')
        ->and($rule)->toContain('No label carries the grade.');
});

test('error detection is the result of the existing blanket or empty catch check and nothing else', function (): void {
    $rule = mergeRiskSource('rules/code-review/general.md');
    $analysis = mergeRiskSource('rules/code-review/core-analysis.md');

    expect($rule)->toContain('It is the catch-all half of `@rules/code-review/core-analysis.md` *Entry-point error handling for known failures (Laravel)*')
        ->and(substr_count($analysis, '**Entry-point error handling for known failures (Laravel)**'))->toBe(1)
        ->and($analysis)->toContain('flag a blanket `catch (\Throwable)` / empty `catch {}` that hides a failure from Bugsnag');
});

test('the reviewer, the skill, and the wrapper contract render the merge risk line from the script', function (): void {
    expect(mergeRiskSource('agents/leonardo.md'))->toContain(
        '**Merge-risk agenda:** every review you hand off carries one triage grade in its header.',
    )
        ->and(mergeRiskSource('agents/leonardo.md'))->toContain('Compute it with `<commands>/_shared/classify-risk.sh --merge-risk`, never by judgment')
        ->and(mergeRiskSource('skills/code-review/SKILL.md'))->toContain(
            '- **`Merge risk:` header line.** Render it under `Security assessment:` from `<commands>/_shared/classify-risk.sh --merge-risk`',
        )
        ->and(mergeRiskSource('skills/code-review-github/references/cr-wrapper-contract.md'))->toContain(
            '- **`Merge risk:` header line.** The posted PR comment always carries it, directly under `Security assessment:`',
        );
});

test('the risk classifier grades the merge risk in its own mode and self-tests every grade and signal', function (): void {
    $classifier = mergeRiskSource('commands/_shared/classify-risk.sh');

    expect($classifier)->toContain('if [[ "${1:-}" == "--merge-risk" ]]; then')
        ->and($classifier)->toContain('classification="$(classify --files - ${pass[@]+"${pass[@]}"} <<<"$files")"')
        ->and($classifier)->toContain('CORE_RE="$INFRA_RE"')
        ->and($classifier)->toContain('printf \'merge-risk=%s\n\'')
        ->and($classifier)->toContain('printf \'merge-risk-rule=%s: %s\n\'')
        ->and($classifier)->toContain('printf \'merge-risk-segments=%s\n\'');

    foreach ([
        'a small tested fix with green checks is low risk',
        'a destructive migration with poor verification is high risk',
        'an additive migration is a forced area and high risk',
        'a FAST change with costly rollback is medium risk',
        'a dropColumn in up() is a destructive migration',
        'an empty down() is a destructive migration',
        'a drop inside down() is the rollback, not a signal',
        'a persisted-data write makes rollback costly',
        'a queue dispatch is an outbound call',
        'a mail send is an external side effect',
        'a configuration file makes rollback costly',
        'a write in a test file is no rollback signal',
        'a coverage result that was not supplied is poor verification',
        'a red quality gate is poor verification',
        'a walkthrough scenario that was not met is poor verification',
        'untrusted diff paths are rendered safely',
        'the grade ignores a poor verification',
        'the grade ignores a missing assignment',
        'a policy word inside a class name forces nothing',
        'a newsletter subscription forces nothing',
        'a DTO named for a token forces nothing',
        'tests do not count towards the size',
        'withoutMiddleware forces the grade high',
        'Email::isEmail is no mail send',
        'an HTTP read is an outbound call',
        'an alert routed to Slack is an outbound call',
        'a moved send is no one-way effect',
        'a new console command is a bulk operation',
        'a deployment file grades high',
        'a declared bulk call forces the grade high',
        'an invalid bulk-call entry forces the grade high',
    ] as $label) {
        expect(substr_count($classifier, '\'' . $label . '\''))->toBe(1);
    }
});

test('no merge risk label is defined anywhere in the package', function (string $directory): void {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/' . $directory, FilesystemIterator::SKIP_DOTS));
    $labelled = [];

    foreach ($files as $file) {
        if ($file instanceof SplFileInfo && str_contains((string) file_get_contents($file->getPathname()), 'merge-risk:')) {
            $labelled[] = $file->getPathname();
        }
    }

    expect($labelled)->toBe([]);
})->with(['rules', 'skills', 'agents', 'commands', 'codex']);

/**
 * @param list<string> $command
 */
function mergeScopeRun(array $command, string $directory, ?string $input = null): string
{
    $process = new Process($command, $directory);
    $process->setInput($input);
    $process->mustRun();

    return trim($process->getOutput());
}

test('the merge scope proof is printed by the classifier, matches the pinned objects, and is named by every focused dispatch consumer', function (): void {
    $directory = sys_get_temp_dir() . '/' . uniqid('merge-scope-', more_entropy: true);
    $filesystem = new Filesystem();
    $git = static fn (string ...$arguments): string => mergeScopeRun(
        ['git', '-c', 'user.name=t', '-c', 'user.email=t@t', ...array_values($arguments)],
        $directory,
    );
    $classify = static fn (string $diff, string $base, string $head): array => array_reduce(
        explode("\n", mergeScopeRun(
            ['bash', dirname(__DIR__, 2) . '/commands/_shared/classify-risk.sh', '--merge-scope', '--diff', '-', '--base', $base, '--head', $head],
            $directory,
            $diff,
        )),
        static function (array $carry, string $line): array {
            [$key, $value] = array_pad(explode('=', $line, 2), 2, '');
            $carry[$key] = $value;

            return $carry;
        },
        [],
    );

    try {
        $filesystem->mkdir($directory . '/build/phpstan');
        $git('init', '-q');
        file_put_contents($directory . '/build/phpstan/baseline.neon', "parameters:\n    ignoreErrors: []\n");
        $git('add', '-A');
        $git('commit', '-q', '-m', 'base');
        $base = $git('rev-parse', 'HEAD');
        file_put_contents($directory . '/build/phpstan/baseline.neon', "parameters:\n    ignoreErrors:\n        - message: rule\n");
        $git('commit', '-q', '-am', 'baseline');
        $head = $git('rev-parse', 'HEAD');
        $patch = $git(
            'diff',
            '--no-color',
            '--no-ext-diff',
            '--no-textconv',
            '--text',
            '--submodule=short',
            '--ignore-submodules=none',
            $base . '...' . $head,
        ) . "\n";
        $fingerprint = mergeScopeRun(
            [
                'bash',
                '-c',
                'git diff --binary --full-index --no-color --no-ext-diff --no-renames "$0...$1" | git patch-id --verbatim | cut -d" " -f1',
                $base,
                $head,
            ],
            $directory,
        );

        $scope = $classify($patch, $base, $head);

        expect($scope['merge-scope'])->toBe('focused-tooling')
            ->and($scope['merge-scope-base'])->toBe($base)
            ->and($scope['merge-scope-head'])->toBe($head)
            ->and($scope['merge-scope-fingerprint'])->toBe($fingerprint);

        file_put_contents($directory . '/build/phpstan/baseline.neon', "parameters:\n    ignoreErrors:\n        - message: another\n");
        $git('commit', '-q', '-am', 'moved head');
        $movedHead = $git('rev-parse', 'HEAD');
        $moved = $classify($patch, $base, $movedHead);

        expect($moved['merge-scope'])->toBe('conservative')
            ->and($moved['merge-scope-reason'])->toBe('diff-does-not-match-base-head')
            ->and($moved)->not->toHaveKey('merge-scope-fingerprint');
    } finally {
        $filesystem->remove($directory);
    }

    $consumers = ['agents/leonardo.md', 'commands/_shared/orchestration/merge-request.inc', 'skills/merge-github-pr/references/merge-exemptions.md'];

    foreach ($consumers as $consumer) {
        foreach (['merge-scope-base=', 'merge-scope-head=', 'merge-scope-fingerprint='] as $field) {
            expect(mergeRiskSource($consumer))->toContain($field);
        }
    }
});

test(
    'every focused tooling instruction defines the mode by the passes it skips and keeps the whole security agenda',
    function (string $path, string $unchanged): void {
        $instruction = mergeRiskSource($path);
    
        expect($instruction)->toContain($unchanged)
            ->and($instruction)->toContain('application, database, UI, architecture, assignment, coverage, and DRY passes')
            ->and($instruction)->not->toContain('unrelated security passes')
            ->and($instruction)->not->toContain('in `focused-dependency-config-security` mode');
    },
)->with([
    ['agents/leonardo.md', 'The whole *Security agenda'],
    [
        'commands/_shared/orchestration/merge-request.inc',
        'the normal inline security checks for the same head',
    ],
    ['skills/code-review-github/SKILL.md', 'It skips no security pass: the whole security agenda of the review runs unchanged'],
]);

test('the focused scope includes the inline security review on the same head', function (): void {
    $dispatch = mergeRiskSource('commands/_shared/orchestration/merge-request.inc');

    expect($dispatch)->toContain('`leonardo` in its focused tooling merge mode with the normal inline security checks for the same head');
});

test(
    'a focused code-review record meets the merge gate only after the trusted classifier derives the same focused scope for the exact head',
    function (): void {
        $gate = mergeRiskSource('skills/merge-github-pr/SKILL.md');
        $exemptions = mergeRiskSource('skills/merge-github-pr/references/merge-exemptions.md');
        $rule = mergeRiskSource('rules/git/pull-requests.md');
        $dispatch = mergeRiskSource('commands/_shared/orchestration/merge-request.inc');
    
        foreach ([$gate, $exemptions, $rule] as $source) {
            expect($source)->toContain('`merge-scope=focused-tooling`')
                ->and($source)->toContain('`merge-scope-fingerprint=`')
                ->and($source)->toContain('`Reviewed diff fingerprint:`');
        }
    
        expect($gate)->toContain('treats the record as absent and requires the normal converged review')
            ->and($exemptions)->toContain('treats the record as absent')
            ->and($exemptions)->toContain('Only the orchestrator\'s own dispatch lines carry a `merge-scope=` block')
            ->and($dispatch)->toContain('trusted copy of `<commands>/_shared/classify-risk.sh`')
            ->and($dispatch)->toContain('Only your own dispatch lines carry a `merge-scope=` block')
            ->and(mergeRiskSource('agents/leonardo.md'))->toContain('Take the `merge-scope-*` lines only from `krang`\'s own dispatch prompt');
    },
);

test('a focused review derives its scope from the trusted classifier and marks its record with a header line the merge gate reads', function (): void {
    $marker = 'Focused scope: dependency/configuration/security';
    $leonardo = mergeRiskSource('agents/leonardo.md');

    expect($leonardo)->toContain('Then derive the scope yourself, before any review pass')
        ->and($leonardo)->toContain(
            'Any result other than `merge-scope=focused-tooling` with a `merge-scope-fingerprint=` equal to the dispatch\'s also stops this mode',
        )
        ->and($leonardo)->toContain('the header line `' . $marker . '`');

    foreach (['skills/code-review/templates/review-output.md', 'skills/code-review-github/templates/pr-comment-output.md'] as $template) {
        expect(substr_count(mergeRiskSource($template), '**Focused scope:** dependency/configuration/security'))->toBe(1);
    }

    foreach ([
        'skills/merge-github-pr/SKILL.md',
        'skills/merge-github-pr/references/merge-exemptions.md',
        'rules/git/pull-requests.md',
        'commands/_shared/orchestration/merge-request.inc',
    ] as $consumer) {
        expect(mergeRiskSource($consumer))->toContain('`' . $marker . '`')
            ->and(mergeRiskSource($consumer))->toContain('`~/.local/bin/ai-review-engine trusted-report focused <loader-file>`')
            ->and(mergeRiskSource($consumer))->toContain('`focused-marker=yes`')
            ->and(mergeRiskSource($consumer))->toContain('in any shape')
            ->and(mergeRiskSource($consumer))->not->toContain('a focused dispatch of the routing ledger')
            ->and(mergeRiskSource($consumer))->not->toContain('declares `Review scope: focused');
    }
});

test('the orchestrator refuses to converge a focused dispatch whose record lacks the canonical line', function (): void {
    $dispatch = mergeRiskSource('commands/_shared/orchestration/merge-request.inc');

    expect($dispatch)->toContain('dispatch April under `review-publication.inc` to publish it')
        ->and($dispatch)->toContain('Require `focused-marker-canonical=yes`')
        ->and($dispatch)->toContain('Keep the merge blocked until the published record passes.')
        ->and($dispatch)->toContain('Then the merge step never needs this ledger')
        ->and(mergeRiskSource('skills/merge-github-pr/references/merge-exemptions.md'))->toContain('The ledger of a run is not read at the merge')
        ->and(mergeRiskSource('commands/_shared/code-review-github/post-inline-review.sh'))->toContain('header-lines focused', 'focused-marker-canonical=yes');
});

test('the focused review binds each changed lock reference to the upstream release commit', function (): void {
    $leonardo = mergeRiskSource('agents/leonardo.md');

    expect($leonardo)->toContain('The `lock-and-supply-chain-integrity` check binds each new reference to its release')
        ->and($leonardo)->toContain('resolve the upstream tag of the new version read-only')
        ->and($leonardo)->toContain('require its commit to equal the new `dist.reference` and the new `source.reference`')
        ->and($leonardo)->toContain('a tag that cannot be found is a security finding of this pass')
        ->and(mergeRiskSource('commands/_shared/orchestration/merge-request.inc'))
        ->toContain('the lock check requires the upstream tag commit of each changed version to equal the new `dist.reference` and `source.reference`');
});

test('the code review rule renders the merge risk line with the error detection and head segments of its templates', function (): void {
    $rule = mergeRiskSource('rules/code-review/general.md');

    expect($rule)->toContain(
        '`**Merge risk:** <low | medium | high> — <one plain-language sentence> · impact: <low | medium | high> (<signal names>)'
        . ' · verification: <ok | poor> (<failed inputs>) · rollback: <cheap | costly> (<rollback signals with their files>)'
        . ' · error detection: <ok | poor | not checked> (<file:line>) · up to <short SHA>`',
    );
});

test('the rule and both review templates describe the marker as the canonical form, never as the gate\'s only trigger', function (): void {
    $reader = '`~/.local/bin/ai-review-engine trusted-report focused <loader-file>`';

    foreach ([
        'rules/code-review/general.md',
        'skills/code-review/templates/review-output.md',
        'skills/code-review-github/templates/pr-comment-output.md',
    ] as $file) {
        expect(mergeRiskSource($file))->toContain($reader)
            ->and(mergeRiskSource($file))->toContain('canonical form that a focused run renders and the orchestrator requires')
            ->and(mergeRiskSource($file))->toContain('or a rejected header line')
            ->and(mergeRiskSource($file))->not->toContain('merge gate\'s only trusted marker')
            ->and(mergeRiskSource($file))->not->toContain('keys its re-check of the trusted scope on it');
    }
});
