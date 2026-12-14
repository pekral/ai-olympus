<?php

declare(strict_types = 1);

use Symfony\Component\Process\Process;

test('verify-merge-readiness is one shared workflow for Claude Code and Codex', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $skillPath = $packageDir . '/skills/verify-merge-readiness/SKILL.md';
    $commandPath = $packageDir . '/commands/prepare-issue-for-merge.md';

    expect(is_file($skillPath))->toBeTrue();
    expect(is_file($commandPath))->toBeTrue();

    $skill = (string) file_get_contents($skillPath);
    $command = (string) file_get_contents($commandPath);

    expect($skill)->toContain('name: verify-merge-readiness');
    $protocol = packageSource('commands/_shared/orchestration/verify-merge-readiness.inc');
    expect($protocol)->toContain('Delegate the orchestration to `krang`');
    expect($protocol)->toContain('It never merges the pull request');
    expect($protocol)->toContain('@skills/pr-summary/SKILL.md');
    expect($protocol)->toContain('templates/pr-summary-github.md');

    expect($command)->toContain('argument-hint: [GitHub issue or pull request URL, JIRA issue key or URL, or Bugsnag reference]');
    expect($command)->toContain('commands/_shared/orchestration/verify-merge-readiness.inc');
    expect($command)->toContain('$ARGUMENTS');

    // Codex carries no user-defined slash command at all — its `SlashCommandItem` has only
    // built-in and service-tier variants — so the command file names the skill mention that is
    // the Codex entry point instead of promising a slash command that harness cannot expose.
    expect($command)->toContain('$verify-merge-readiness');
});

test('verify-merge-readiness skips content-identical review rounds but fails closed on changed content', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $skill = (string) file_get_contents($packageDir . '/commands/_shared/orchestration/verify-merge-readiness.inc');

    expect($skill)->toContain('git diff --binary --full-index --no-color --no-ext-diff --no-renames');
    expect($skill)->toContain('git patch-id --verbatim');
    expect($skill)->toContain('content-identical');
    expect($skill)->toContain('do not dispatch another code-review round');
    expect($skill)->toContain('A missing or different fingerprint requires a fresh review');
    expect($skill)->toContain('New actionable reviewer feedback');
    expect($skill)->toContain('`commands/_shared/orchestration/process-code-review.inc` *Review loop* step 4');
});

test('verify-merge-readiness delivers the task first when the issue carries no pull request', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $skill = (string) file_get_contents($packageDir . '/commands/_shared/orchestration/verify-merge-readiness.inc');
    $krang = krangContractText();
    $command = (string) file_get_contents($packageDir . '/commands/prepare-issue-for-merge.md');

    expect($skill)->toContain('the issue is not implemented yet, so `krang` resolves it first');
    expect($skill)->toContain('Several** — stop. Never guess which pull request the issue means');
    expect($skill)->toContain('A closed source issue is never implemented');
    expect($skill)->toContain('never prepare a pull request the loop did not converge on');
    expect($skill)->toContain('it also authorizes the');
    expect($krang)->toContain('When the source issue resolves to no pull request, deliver it first');
    expect($krang)->toContain('run steps 4 to 6 of *The end-to-end run*');
    expect($command)->toContain('`krang` resolves the task first');
});

test('verify-merge-readiness consolidates only owned comments and preserves merge evidence', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $skill = (string) file_get_contents($packageDir . '/commands/_shared/orchestration/verify-merge-readiness.inc');
    $april = (string) file_get_contents($packageDir . '/agents/april.md');
    $helperPath = $packageDir . '/skills/_shared/delete-owned-github-comment.sh';
    $inventory = (string) file_get_contents($packageDir . '/rules/compound-engineering/orchestration.md');

    expect(is_file($helperPath))->toBeTrue();

    $helper = (string) file_get_contents($helperPath);

    expect($skill)->toContain('Publish and read back the final TL;DR before deleting anything');
    expect($skill)->toContain('Never delete another account\'s comment');
    expect($skill)->toContain('Preserve the newest trusted');
    expect($skill)->toContain('report that `@skills/merge-github-pr/SKILL.md` needs as current');
    expect($skill)->toContain('<skills>/_shared/delete-owned-github-comment.sh');
    expect($skill)->toContain('exactly one current `merge-readiness` comment');

    expect($helper)->toContain('assert-current-repo.sh');
    expect($helper)->toContain('gh api user --jq .login');
    expect($helper)->toContain('--method DELETE');
    expect($helper)->toContain('protected final comment');
    expect($helper)->toContain('HTTP 404');

    expect($april)->toContain('## Merge-preparation consolidation mode');
    expect($april)->toContain('Preparation report done');
    expect($inventory)->toContain('when `/prepare-issue-for-merge` runs | L2 |');
});

test('the GitHub comment delete helper protects retained ids before contacting GitHub', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $helper = $packageDir . '/skills/_shared/delete-owned-github-comment.sh';
    $process = new Process([
        $helper,
        'https://github.com/pekral/ai-olympus/issues/84',
        '123',
        '123',
        '998',
    ], $packageDir);

    $process->run();

    expect($process->getExitCode())->toBe(4);
    expect($process->getErrorOutput())->toContain('protected final comment');
});

test('the GitHub comment delete helper validates protection, rejects foreign comments, and verifies deletion', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $helper = $packageDir . '/skills/_shared/delete-owned-github-comment.sh';
    $fixtureRoot = installerCreateProjectRoot();
    $fakeBin = $fixtureRoot . '/bin';
    $state = $fixtureRoot . '/deleted';
    $path = getenv('PATH');
    $systemPath = is_string($path) ? $path : '';

    installerWriteFile($fakeBin . '/gh', <<<'BASH'
#!/usr/bin/env bash
set -euo pipefail

if [[ $# -eq 6 && "$1" == api && "$2" == --hostname && "$3" == github.com &&
      "$4" == repos/pekral/ai-olympus && "$5" == --jq &&
      "$6" == 'if .permissions.push == true then .full_name else empty end' ]]; then
  printf '%s\n' '{"full_name":"pekral/ai-olympus","permissions":{"push":true}}' | jq -r "$6"
  exit 0
fi

if [[ "$1" == "api" && "$2" == "user" ]]; then
  printf '%s\n' 'pekral'
  exit 0
fi

if [[ "$1" == "api" && "$2" == "--method" && "$3" == "DELETE" ]]; then
  : > "$FAKE_GH_STATE"
  exit 0
fi

if [[ "$1" == "api" && "$2" == "--include" ]]; then
  printf '%s\n' 'HTTP/2.0 404 Not Found' >&2
  exit 1
fi

if [[ "$1" == "api" && "$2" == repos/*/issues/comments/123 ]]; then
  printf '%s%s\n' \
    '{"user":{"login":"'"${FAKE_COMMENT_ACTOR:-pekral}"'"},"issue_url":"' \
    'https://api.github.com/repos/pekral/ai-olympus/issues/84","body":"stale"}'
  exit 0
fi

if [[ "$1" == "api" && "$2" == repos/*/issues/comments/997 ]]; then
  printf '%s%s\n' \
    '{"user":{"login":"pekral"},"issue_url":"' \
    'https://api.github.com/repos/pekral/ai-olympus/issues/84","body":"<!-- merge-readiness:actor=pekral -->"}'
  exit 0
fi

if [[ "$1" == "api" && "$2" == repos/*/issues/comments/996 ]]; then
  printf '%s\n' '{"user":{"login":"pekral"},"issue_url":"https://api.github.com/repos/pekral/ai-olympus/issues/84","body":"not merge evidence"}'
  exit 0
fi

if [[ "$1" == "api" && "$2" == repos/*/issues/comments/998 ]]; then
  printf '%s%s\n' \
    '{"user":{"login":"pekral"},"issue_url":"' \
    'https://api.github.com/repos/pekral/ai-olympus/issues/85","body":"<!-- cr-comment:actor=pekral -->"}'
  exit 0
fi

if [[ "$1" == "api" && "$2" == repos/*/issues/comments/994 ]]; then
  printf '%s%s\n' \
    '{"user":{"login":"pekral"},"issue_url":"' \
    'https://api.github.com/repos/pekral/ai-olympus/issues/84","body":"<!-- agent-note:actor=pekral -->\n## Pull-request body overflow\n\nAudit lines"}'
  exit 0
fi

if [[ "$1" == "api" && "$2" == repos/*/issues/comments/993 ]]; then
  printf '%s%s' \
    '{"user":{"login":"pekral"},"issue_url":"' \
    'https://api.github.com/repos/pekral/ai-olympus/issues/84","body":"<!-- agent-note:actor=pekral -->\n## Pull-request body overflow\n\n'
  head -c 135168 /dev/zero | tr '\0' 'a'
  printf '%s\n' '"}'
  exit 0
fi

if [[ "$1" == "api" && "$2" == repos/*/issues/comments/995 ]]; then
  printf '%s%s\n' \
    '{"user":{"login":"pekral"},"issue_url":"' \
    'https://api.github.com/repos/pekral/other-repo/issues/85","body":"<!-- cr-comment:actor=pekral -->"}'
  exit 0
fi

exit 90
BASH);
    chmod($fakeBin . '/gh', 0755);

    try {
        $baseEnvironment = [
            'FAKE_GH_STATE' => $state,
            'PATH' => $fakeBin . PATH_SEPARATOR . $systemPath,
        ];

        $unprotected = new Process([
            $helper,
            'https://github.com/pekral/ai-olympus/issues/84',
            '123',
            '996',
            '998',
        ], $packageDir, $baseEnvironment);
        $unprotected->run();

        expect($unprotected->getExitCode())->toBe(4);
        expect($unprotected->getErrorOutput())->toContain('does not carry the required merge-readiness marker');
        expect(is_file($state))->toBeFalse();

        $foreign = new Process([
            $helper,
            'https://github.com/pekral/ai-olympus/issues/84',
            '123',
            '997',
            '998',
        ], $packageDir, $baseEnvironment + ['FAKE_COMMENT_ACTOR' => 'someone-else']);
        $foreign->run();

        expect($foreign->getExitCode())->toBe(4);
        expect($foreign->getErrorOutput())->toContain('not owned by the authenticated actor');
        expect(is_file($state))->toBeFalse();

        $otherRepository = new Process([
            $helper,
            'https://github.com/pekral/ai-olympus/issues/84',
            '123',
            '997',
            '995',
        ], $packageDir, $baseEnvironment);
        $otherRepository->run();

        expect($otherRepository->getExitCode())->toBe(4);
        expect($otherRepository->getErrorOutput())->toContain('protected comment 995 belongs to a different repository');
        expect(is_file($state))->toBeFalse();

        $overflow = new Process([
            $helper,
            'https://github.com/pekral/ai-olympus/issues/84',
            '994',
            '997',
            '998',
        ], $packageDir, $baseEnvironment);
        $overflow->run();

        expect($overflow->getExitCode())->toBe(4);
        expect($overflow->getErrorOutput())->toContain('refusing to delete a pull-request body overflow comment');
        expect(is_file($state))->toBeFalse();

        $largeOverflow = new Process([
            $helper,
            'https://github.com/pekral/ai-olympus/issues/84',
            '993',
            '997',
            '998',
        ], $packageDir, $baseEnvironment);
        $largeOverflow->run();

        expect($largeOverflow->getExitCode())->toBe(4);
        expect($largeOverflow->getErrorOutput())->toContain('refusing to delete a pull-request body overflow comment');
        expect(is_file($state))->toBeFalse();

        $owned = new Process([
            $helper,
            'https://github.com/pekral/ai-olympus/issues/84',
            '123',
            '997',
            '998',
        ], $packageDir, $baseEnvironment + ['FAKE_COMMENT_ACTOR' => 'pekral']);
        $owned->run();

        expect($owned->getExitCode())->toBe(0);
        expect($owned->getOutput())->toContain('deleted id=123');
        expect(is_file($state))->toBeTrue();
    } finally {
        installerRemoveDirectory($fixtureRoot);
    }
});

test('verify-merge-readiness reads a JIRA issue as the source and resolves its pull request', function (): void {
    // A JIRA link used to stop the run before delegation, because the input contract named GitHub
    // URLs only, while the publication and cleanup steps already handled a JIRA ticket.
    $packageDir = dirname(__DIR__, 2);
    $skill = (string) file_get_contents($packageDir . '/commands/_shared/orchestration/verify-merge-readiness.inc');

    expect($skill)->toContain('a JIRA issue key (`PROJ-123`) or a JIRA URL that names one issue key');
    expect($skill)->toContain('`skills/code-review-jira/scripts/gather-issue-context.sh <KEY|URL>`');
    expect($skill)->toContain('candidate pull requests from `pullRequests[]`');
    expect($skill)->toContain('Keep only open pull requests of the current repository');
    expect($skill)->toContain('On a JIRA source, run it on the resolved pull-request');

    foreach (['gather-issue-context.sh', 'load-issue.sh'] as $script) {
        expect(is_file($packageDir . '/skills/code-review-jira/scripts/' . $script))->toBeTrue();
    }
});

test('verify-merge-readiness changes only the assignment and leaves every other point to a human decision at the merge', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $skill = (string) file_get_contents($packageDir . '/commands/_shared/orchestration/verify-merge-readiness.inc');
    $april = (string) file_get_contents($packageDir . '/agents/april.md');
    $preparation = (string) file_get_contents($packageDir . '/commands/_shared/orchestration/merge-preparation.inc');
    $merge = (string) file_get_contents($packageDir . '/skills/merge-github-pr/SKILL.md');
    $tracker = (string) file_get_contents($packageDir . '/rules/compound-engineering/tracker.md');

    expect($skill)->toContain('## Scope — the assignment only');
    expect($skill)->toContain('## Decisions before merge');
    expect($skill)->toContain('Never omit the section, because the merge gate reads it');
    expect($preparation)->toContain('`@skills/verify-merge-readiness/SKILL.md` *Scope — the assignment only*');
    expect($april)->toContain('render the `Decisions before merge` section');
    expect($merge)->toContain('#### Open merge decisions (hard gate, no exemption)');
    expect($merge)->toContain('Read `references/open-merge-decisions.md` and apply it before every merge.');
    expect((string) file_get_contents($packageDir . '/skills/merge-github-pr/references/open-merge-decisions.md'))
        ->toContain('Never take the recommendation, or silence, as an answer');
    expect($tracker)->toContain('a merge-preparation run reports instead of dropping');
});

test('a merge decision already answered in the assignment or a trusted comment is never asked again', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $skill = packageSource('skills/verify-merge-readiness/SKILL.md');
    $april = (string) file_get_contents($packageDir . '/agents/april.md');
    $testAssignment = (string) file_get_contents($packageDir . '/skills/test-assignment/SKILL.md');

    expect($skill)->toContain('### Look for the answer before you ask');
    expect($skill)->toContain('A question whose
answer is already written down is never asked again.');
    expect($skill)->toContain('An agent\'s comment, the
  recommendation of an earlier `merge-readiness` comment, and silence never count.');
    expect($skill)->toContain('decide nothing. The
  point stays an open decision');
    expect(packageSource('commands/_shared/orchestration/verify-merge-readiness.inc'))->toContain('### Already decided');
    expect($april)->toContain('the `### Already decided` lines from the brief\'s `## Decided before merge`');
    expect((string) file_get_contents($packageDir . '/skills/merge-github-pr/references/open-merge-decisions.md'))
        ->toContain('A citation that fails the check is an unanswered question.');
    expect($testAssignment)->toContain('*Look for the answer before you ask*');
});

test('bug preparation proves the regression and runs the local replay before shared review', function (): void {
    $workflow = normalizedPackageSource('commands/_shared/orchestration/verify-merge-readiness.inc');
    $testView = normalizedPackageSource('commands/_shared/orchestration/review-lenses-tests.inc');

    expect($workflow)->toMatch(
        '/Select the path before branching on PR count.*Load tracker evidence.*Find the root cause.*Build the fixture.*'
            . 'Prove red, then fix.*Interactive replay before review.*Establish the exact-head candidate/s',
    )
        ->and($workflow)->toContain('after binding the head and before selecting or dispatching reviewers')
        ->and($testView)->toContain('A missing or ineffective reproducing test is a **Critical** finding')
        ->and($workflow)->toContain('A required replay that is blocked or lacks verified cleanup blocks preparation.');
});

test('the bug pull request body check requires the four collapsed blocks in order', function (): void {
    $template = packageSource('skills/verify-merge-readiness/templates/bug-pull-request-body.md');
    $body = preg_replace('/\{[^}]+\}/', 'We checked the reported behavior.', $template) ?? '';
    $checker = dirname(__DIR__, 2) . '/skills/_shared/check-pr-body.sh';
    $valid = new Process([$checker, '--file', '-', '--template', 'bug-preparation'], input: $body);
    $invalid = new Process([$checker, '--file', '-', '--template', 'bug-preparation'], input: str_replace('<dd>', '', $body));

    $valid->run();
    $invalid->run();

    expect($valid->getExitCode())->toBe(0)
        ->and($invalid->getExitCode())->toBe(3)
        ->and($invalid->getOutput())->toContain('must use the bug template details markup');
});

test('merge preparation publishes its tracker result through the final report code review entry', function (): void {
    $preparation = normalizedPackageSource('commands/_shared/orchestration/verify-merge-readiness.inc');
    $reviewOnly = normalizedPackageSource('commands/_shared/orchestration/review-only-mode.inc');
    $entry = packageSource('commands/report-code-review.md');

    expect($preparation)->toContain('On every exit, after recording readiness or the blocker, run `/report-code-review`')
        ->and($preparation)->toContain('Defer tracker summaries, proposal comments and comment-based link-backs during earlier steps.')
        ->and($entry)->toContain('`commands/_shared/orchestration/review-only-mode.inc` *Preparation completion*')
        ->and($reviewOnly)->toContain('Reuse the verified prepared review for this report.')
        ->and($reviewOnly)->toContain('keep the merge-readiness decision record where the merge gate reads it.');
});

test('a joint review and preparation request publishes one source tracker comment in the review format', function (): void {
    $report = normalizedPackageSource('commands/report-code-review.md');
    $prepare = normalizedPackageSource('commands/prepare-issue-for-merge.md');
    $workflow = normalizedPackageSource('commands/_shared/orchestration/verify-merge-readiness.inc');
    $reviewOnly = normalizedPackageSource('commands/_shared/orchestration/review-only-mode.inc');
    $summary = normalizedPackageSource('skills/pr-summary/SKILL.md');
    $publisher = normalizedPackageSource('agents/april.md');

    expect($report)->toContain('use *Combined review and preparation* before starting standalone review')
        ->and($prepare)->toContain('*Combined review and preparation*')
        ->and($workflow)->toContain('Run preparation once for that source and PR, regardless of command order.')
        ->and($workflow)->toContain('A direct PR URL and an explicit tracker reference match when the tracker resolves uniquely to that PR.')
        ->and($workflow)->toContain('Put the readiness verdict and all questions publishable on the source tracker inside that comment.')
        ->and($workflow)->toContain('A preparation request on its own keeps `What changed` and `How to test`')
        ->and($workflow)->toContain('pass `--merge-decision-count <count>` to the `merge-readiness` publisher')
        ->and($workflow)->toContain('`--merge-decision-language cs` for the published report language')
        ->and($publisher)->toContain('pass `--merge-decision-count <count>` from step 4 to the GitHub helper before the target URL')
        ->and($publisher)->toContain('--merge-decision-count <count> --merge-decision-language cs <ISSUE_URL> - merge-readiness')
        ->and($reviewOnly)->toContain('Do not publish standalone questions or a separate readiness summary.')
        ->and($summary)->toContain('The combined preparation report uses the review format and includes its questions in the same comment.')
        ->and($reviewOnly)->toContain('Apply the standalone mode above only to direct review requests.');
});

test('explicit single and batch merges activate before ready-event CI qualification', function (): void {
    $single = normalizedPackageSource('commands/_shared/orchestration/verify-merge-readiness.inc');
    $batch = normalizedPackageSource('commands/_shared/orchestration/batch-preparation.inc');

    expect($single)->toContain('**Explicit `--merge` candidate.**')
        ->and($single)->toContain('Do not require CI, a full gate, or a CI-dependent FAST/dependency exemption here')
        ->and($single)->toContain('CI: expected after explicit merge activation')
        ->and($batch)->toContain('Do not run the full gate or require CI before Draft activation.')
        ->and($batch)->toContain('with the unit worktree as the checked-out head of its step 4');
});

test('activation-dependent Actions defer finalization and the implementation handoff without claiming readiness', function (): void {
    $gates = packageSource('skills/resolve-issue/references/quality-gates.md');
    $finalization = packageSource('commands/_shared/orchestration/process-code-review.inc');
    $readiness = packageSource('skills/verify-merge-readiness/SKILL.md');
    $readinessFlow = packageSource('commands/_shared/orchestration/verify-merge-readiness.inc');
    $delivery = packageSource('skills/resolve-issue/SKILL.md');
    $merge = packageSource('skills/merge-github-pr/SKILL.md');

    $candidate = 'Record `CI: expected after explicit merge activation`, retain the independent review evidence, '
        . 'and hand that candidate to normal independent review and scoped validation.';

    expect($gates)->toContain('The only exception is an exact Draft candidate')
        ->and($gates)->toContain($candidate)
        ->and($gates)->toContain('Do not call it ready, run a full local gate, or infer absent CI')
        ->and($gates)->toContain(
            'Only after convergence does the explicit merge skill activate the unchanged binding and then wait and qualify its actual checks.',
        )
        ->and(strpos($gates, $candidate))->toBeLessThan((int) strpos($gates, 'Only after convergence does the explicit merge skill activate'))
        ->and($finalization)->toContain('**Activation-dependent CI candidate.**')
        ->and($finalization)->toContain('Do not run the fast checks or full quality gate, write a `ready to merge` label, or report readiness')
        ->and($readinessFlow)->toContain('The current effective diff has a trusted converged review, reused only when content-identical.')
        ->and($readinessFlow)->toContain(
            'CI-dependent qualification and the quality gate remain deferred until an explicit default-branch merge activates the unchanged candidate.',
        )
        ->and($readiness)->toContain(
            'CI-dependent qualification and the quality gate remain deferred until an explicit default-branch merge activates the unchanged candidate.',
        )
        ->and($delivery)->toContain(
            'records its independent convergence evidence without activation. Only an explicit default-branch merge activates the unchanged candidate',
        )
        ->and($merge)->toContain('This is the only normal-path Draft activation.');
});
