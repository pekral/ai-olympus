<?php

declare(strict_types = 1);

// The shell self-test exercises the CLI with a fake GitHub API and refuses any git/ssh invocation.

test('repository verification covers write access, refusal, API failure, and malformed input without a checkout', function (): void {
    $script = packageSource('skills/_shared/assert-current-repo.sh');

    expect(is_executable(dirname(__DIR__, 2) . '/skills/_shared/assert-current-repo.sh'))->toBeTrue();

    foreach ([
        'write access is verified without a checkout or git command',
        'an issue URL uses the repository API',
        'a pull request URL uses the repository API',
        'read-only access is refused',
        'missing permissions are refused',
        'a failed API call never verifies access',
        'a malformed API result never verifies access',
        'invalid input reached the API',
    ] as $scenario) {
        expect($script)->toContain($scenario);
    }
});

test('composer check actually runs the shared shell self-tests', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $composer = (string) file_get_contents($packageDir . '/composer.json');

    // Without this wiring the self-tests are dead weight. Both of them passed
    // for an entire review round while the guard accepted foreign repositories,
    // because nothing ever executed them: a mutation flipping `exit 4` to
    // `exit 0` left `composer build` green.
    expect($composer)->toContain('"shell-self-tests"');
    expect($composer)->toContain('"@shell-self-tests"');
    /** @var array{scripts: array<string, array<int, string>>} $manifest */
    $manifest = json_decode($composer, associative: true, depth: 512, flags: JSON_THROW_ON_ERROR);
    $selfTests = implode(' ', $manifest['scripts']['shell-self-tests']);
    expect($selfTests)->toContain('bash scripts/run-shell-self-tests.sh ');
    expect($selfTests)->toContain(' skills/_shared/assert-current-repo.sh');
    expect($selfTests)->toContain(' skills/_shared/scan-attachments.sh');
    expect((string) file_get_contents($packageDir . '/scripts/run-shell-self-tests.sh'))->toContain('bash "$script" --self-test');
});

test('CR wrappers keep the opt-in inline-security-pass skip, which no shipped agent sets', function (): void {
    foreach (['specialized-reviews', 'tracker-review-lenses'] as $protocol) {
        $content = packageSource('commands/_shared/orchestration/' . $protocol . '.inc');
        expect($content)->toContain('SECURITY_OWNER=leonardo');
        expect($content)->toContain('Absence of the flag means it runs');
        expect($content)->toContain('security: owned by leonardo');
    }

    // No shipped agent sets it any more: leonardo is the single reviewer, so the wrapper's inline
    // security pass IS her security pass and suppressing it would skip the review with nothing
    // behind it. The flag stays in the wrappers for an external caller that genuinely runs a
    // second, concurrent security pass (issue #179).
    $leonardo = packageSource('agents/leonardo.md');
    expect($leonardo)->toContain('Never set `SECURITY_OWNER=leonardo`');
    expect($leonardo)->toContain('setting it here would skip the pass with nothing behind it');
});

test('a skipped security pass has somewhere to be declared on the summary line', function (): void {
    $packageDir = dirname(__DIR__, 2);

    // Pinning the SKILL.md instruction alone proved insufficient: the wrappers
    // told the agent to declare `security: owned by leonardo`, but no template
    // carried the slot, so the declaration depended on the agent inventing it.
    // A skipped pass that is not declared is indistinguishable from one that
    // ran — which would make the whole opt-in contract unsafe on the way out.
    $templates = [
        'code-review-github/templates/pr-comment-output.md',
        'code-review-bugsnag/templates/github-output.md',
        'code-review-jira/templates/github-output.md',
        'code-review/templates/review-output.md',
    ];

    foreach ($templates as $template) {
        $content = crContractText($packageDir . '/skills/' . $template);
        expect($content)->toContain('delegated security summary suffix, supplied verbatim with the verified URL of the delivered security comment.');
        expect($content)->toContain('Omit when security ran inline. Missing delivery blocks publication as covered.');
    }

    $adapter = packageSource('commands/_shared/security-delivery.inc');
    expect($adapter)->toContain('SECURITY_OWNER=leonardo')->toContain('security: owned by leonardo');
    expect(packageSource('commands/_shared/krang-workflow.inc'))->toContain('`commands/_shared/security-delivery.inc`');
});

test('the merge gate verifies a delegated security review actually arrived', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $merge = (string) file_get_contents($packageDir . '/skills/merge-github-pr/SKILL.md');

    // `security: owned by leonardo` records a delegation, not a delivery. A
    // security pass that dies mid-run (API error, session limit, cancelled
    // agent) leaves the PR positively marked as covered with zero coverage —
    // strictly worse than an obviously missing review.
    expect($merge)->toContain('Delegated security coverage is verified before merge.');
    expect(packageSource('commands/_shared/orchestration/merge-request.inc'))->toContain('`commands/_shared/security-delivery.inc`');
    expect(packageSource('commands/_shared/security-delivery.inc'))->toContain('security: owned by leonardo (<url of leonardo\'s security comment>)');

    // The token must carry a link, so a missing delivery is visible in the
    // comment itself rather than only in the merge gate.
    foreach ([
        'code-review-github/templates/pr-comment-output.md',
        'code-review-bugsnag/templates/github-output.md',
        'code-review-jira/templates/github-output.md',
        'code-review/templates/review-output.md',
    ] as $template) {
        $content = crContractText($packageDir . '/skills/' . $template);
        expect($content)->toContain('supplied verbatim with the verified URL of the delivered security comment.');
        expect($content)->toContain('Missing delivery blocks publication as covered.');
    }
});

test('the billing exception substitutes local evidence instead of waiving it', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $merge = (string) file_get_contents($packageDir . '/skills/merge-github-pr/SKILL.md');

    // A billing failure means the jobs never ran, so it says nothing about the
    // code — but "we could not measure" must not become "it is fine". The
    // local build replaces the missing signal at equal strictness.
    expect($merge)->toContain('Substitute evidence is mandatory');
    // The substitute is now the mandatory pre-merge gate itself, not a second build run here.
    expect($merge)->toContain('*Pre-merge quality gate* runs the project\'s full local gate on the exact head commit being merged on **every** merge');
    expect($merge)->toContain('do not run a second build here');
    expect($merge)->toContain('Verify the jobs truly did not start');
    expect($merge)->toContain('check-runs/<id>/annotations');
    expect($merge)->not->toContain('billing exception (explicit merge only)');
});
