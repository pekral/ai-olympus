<?php

declare(strict_types = 1);

// Issue #379 — `splinter` is a separate, independent, read-only, security-only reviewer that runs in
// every code review round beside `leonardo`. The tests below pin the agent, its independence, the way
// `krang` and `leonardo` wire it into the round and the convergence gate, its consent rows, and the
// reuse of the retired orchestrator name.

test(
    'the Raised by values that keep a finding out of screenshots and deferral are the independent security view and nothing else (issue #712)',
    function (): void {
        $helper = packageSource('commands/_shared/security-view.sh');
    
        $found = preg_match('/^SECURITY_VIEW_RE=\'([^\']+)\'$/m', $helper, $pattern);
        $values = $found === 1 ? $pattern[1] : '';
        $security = '/' . $values . '/';
    
        expect($values)->toBe('splinter|both')
            ->and(preg_match($security, 'splinter'))->toBe(1)
            ->and(preg_match($security, '`both`'))->toBe(1)
            ->and(preg_match($security, 'leonardo'))->toBe(0)
            ->and(packageSource('skills/_shared/extract-findings.sh'))
            ->toContain('"level", "raised by"] | index([$k])')
            ->toContain('security_lens: (($v.fields["raised by"] // "") | ascii_downcase | test($security_view))');
    },
);

test('splinter ships on both platforms as a read-only security reviewer with its own tier (issue #379)', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $claude = (string) file_get_contents($packageDir . '/agents/splinter.md');
    $codex = (string) file_get_contents($packageDir . '/codex/agents/splinter.toml');

    expect($claude)->toMatch('/^name: splinter$/m')
        ->and($claude)->toMatch('/^tools: Read, Glob, Grep, Bash, WebSearch, WebFetch$/m')
        ->and($claude)->toMatch('/^disallowedTools: Write, Edit$/m')
        ->and($claude)->toMatch('/^model: opus$/m')
        ->and($claude)->toMatch('/^effort: high$/m')
        ->and($claude)->toContain('Read-only — never edits, commits, pushes, or merges.')
        ->and($claude)->toContain('## Model tier')
        ->and($codex)->toContain('name = "splinter"')
        ->and($codex)->toContain('model = "gpt-6.1-sol"')
        ->and($codex)->toContain('model_reasoning_effort = "high"')
        ->and($codex)->toContain('First read `.codex/agent-instructions/splinter.md` in full')
        ->and($codex)->toContain('Escalated tier: the strongest model this session can select');
});

test('splinter reviews for security only, runs every security lens, and anchors each finding to a changed line (issue #379)', function (): void {
    $splinter = (string) file_get_contents(dirname(__DIR__, 2) . '/agents/splinter.md');

    foreach ([
        '@skills/security-review/SKILL.md',
        '@skills/security-audit/SKILL.md` in its *Diff mode*',
        '@skills/security-bounty-hunter/SKILL.md',
        '@skills/security-threat-analysis/SKILL.md',
        '@skills/laravel-security/SKILL.md',
        '@skills/laravel-authorization-review/SKILL.md',
        '@skills/git-history-exposure-audit/SKILL.md` in its *Review mode*',
        'Apply every rule under `rules/security/`.',
        '**Security only.** Report no quality, architecture, optimisation, API, or coverage point.',
        '**A finding anchors to a changed line.**',
    ] as $pin) {
        expect($splinter)->toContain($pin);
    }
});

test('splinter never reads the findings of leonardo for the round and never waits for them (issue #379)', function (): void {
    $splinter = (string) file_get_contents(dirname(__DIR__, 2) . '/agents/splinter.md');
    $krang = (string) file_get_contents(dirname(__DIR__, 2) . '/commands/_shared/krang-workflow.inc');

    expect($splinter)->toContain('**Never read the findings of `leonardo` for the round.**')
        ->and($splinter)->toContain('Do not read its `### leonardo — CR round <n>` section of the shared brief')
        ->and($splinter)->toContain('**Never wait for another view.**')
        ->and($splinter)->toContain('A disagreement with `leonardo` is not yours to resolve.')
        ->and($krang)->toContain('Its dispatch prompt never carries a `leonardo` section or finding.');
});

test('splinter publishes nothing and appends only its report to the shared brief (issue #379)', function (): void {
    $splinter = (string) file_get_contents(dirname(__DIR__, 2) . '/agents/splinter.md');

    expect($splinter)->toContain('2. Publish nothing. No comment, no label, no status, and no pull-request update.')
        ->and($splinter)->toContain('Append `### splinter — Security view <head SHA>` to the shared brief under the append lock')
        ->and($splinter)->toContain('You perform no external write: no tracker comment, no label, no status, no push, no PR update.')
        ->and($splinter)->toContain('it is advisory here, not enforced')
        ->and($splinter)->toContain('*Bash capability boundary*')
        ->and($splinter)->toContain('**A security finding is never deferred.**');
});

test('krang dispatches splinter in every parallel CR round and converges only when both views are clean (issue #379)', function (): void {
    $krang = krangContractText();

    expect($krang)->toContain('## Parallel CR round — the views together, then `leonardo`')
        ->and($krang)->toContain('1. **Write the context pack, then dispatch the views at once.**')
        ->and($krang)->toContain('`agents/splinter.md` *Parallel CR round*')
        ->and($krang)->toContain('A `splinter` that is `Blocked`, unregistered, or without `Clean` leaves the round not converged')
        ->and($krang)->toContain('the views and `leonardo` (when it runs a lens itself) review in isolated read-only git worktrees');

    expect((string) file_get_contents(dirname(__DIR__, 2) . '/commands/_shared/krang-workflow.inc'))
        ->toContain('it holds only when the handoffs of `leonardo`, `splinter`, `bebop`, `rocksteady`, and `baxter` are all clean')
        ->toContain('   - **Convergence gate:**');

    expect((string) file_get_contents(dirname(__DIR__, 2) . '/commands/_shared/krang-workflow.inc'))->toContain(
        'When the `splinter` handoff is `Blocked`, `splinter` is unregistered, or its report has no `Clean` field, '
        . '**load `commands/_shared/orchestration/splinter-not-run.inc`**.',
    );
    expect((string) file_get_contents(dirname(__DIR__, 2) . '/rules/code-review/review-process.md'))
        ->toContain('`commands/_shared/orchestration/splinter-not-run.inc`, and both finding templates point here')
        ->toContain('its handoff is `Blocked`, or the report has no `Clean` field, the independent view did not run.');
});

test('leonardo merges the splinter view under one owner rule and the security agenda names the new owner (issue #379)', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $leonardo = packageSource('agents/leonardo.md');
    $reviewProcess = (string) file_get_contents($packageDir . '/rules/code-review/review-process.md');
    $owner = '`@rules/code-review/review-process.md` *Merging the `splinter` view into the one CR comment*';

    expect($leonardo)->not->toContain('there is no separate security agent')
        ->and($leonardo)->not->toContain('Single-reviewer dispatch model')
        ->and($leonardo)->toContain('security is owned by `splinter` in a *Parallel CR round* (issue #763)')
        ->and($leonardo)->toContain(
            '3. **Merge the views into your review body.** Apply `@rules/code-review/review-process.md` *Merging the round views into the one CR comment*',
        )
        ->and($leonardo)->toContain('*Merging the `splinter` view into the one CR comment* for `splinter`')
        ->and($leonardo)->not->toContain('is a view that ran')
        ->and($leonardo)->not->toContain('as open only when its cited')
        ->and($leonardo)->toContain('Record the `splinter` findings of the previous round under ' . $owner)
        ->and($reviewProcess)->toContain('## Merging the `splinter` view into the one CR comment (issue #379)')
        ->and($reviewProcess)->toContain('- **A finding that one view raises stays.**')
        ->and($reviewProcess)->toContain('- **A duplicate becomes one finding.**')
        ->and($reviewProcess)->toContain('Its values are `splinter` (only the `splinter` view raised it), `leonardo`')
        ->and($reviewProcess)->toContain('`Independent security view not run — dispatch splinter`')
        ->and($reviewProcess)->toContain(
            '- **`Clean: no` is a view that ran.** Merge its findings by the rules above. '
            . 'On a full run they leave the round not converged: return `not converged` and publish nothing '
            . '(`commands/_shared/krang-workflow.inc` step 6 *Convergence gate*). It never renders the not-run header line.',
        )
        ->and($reviewProcess)->toContain(
            'Record a `splinter` finding of an earlier round'
            . ' as open only when its cited `file:line` still shows the defect on the current head',
        )
        ->and(krangContractText())->toContain($owner);

    $binding = packageSource('commands/_shared/security-delivery.inc');
    expect($binding)->toContain('- **Raised by:** `splinter` | `leonardo` | `both`')
        ->toContain('Independent security view not run — dispatch splinter')
        ->toContain($owner);
    expect(packageSource('commands/_shared/krang-workflow.inc'))->toContain('`commands/_shared/security-delivery.inc`');

    foreach (['skills/code-review/templates/review-output.md', 'skills/code-review-github/templates/pr-comment-output.md'] as $template) {
        expect((string) file_get_contents($packageDir . '/' . $template))
            ->toContain('- **Raised by:** {verified finding source from the bound review fields}')
            ->toContain('{required independent security warning from the bound review fields}')
            ->toContain('render the complete supplied warning verbatim. A missing binding blocks publication.')
            ->toContain('Omit the warning for `Clean: no` and every other run.');
    }
});

test('the Codex orchestrator lists every specialist of the roster by name (issue #379)', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $krang = (string) file_get_contents($packageDir . '/codex/agents/krang.toml');
    $specialists = array_map(
        static fn (string|false $file): string => basename((string) $file, '.md'),
        (array) glob($packageDir . '/agents/*.md'),
    );

    foreach (array_diff($specialists, ['krang']) as $specialist) {
        expect($krang)->toContain('`' . $specialist . '`');
    }
});

test('splinter limits its Bash boundary to its own worktree and an independent audit base run (issue #379)', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $splinter = (string) file_get_contents($packageDir . '/agents/splinter.md');

    expect($splinter)->toContain('`range` and `text` modes only')
        ->and($splinter)->toContain(
            'create, use, and remove the untouched clone of `skills/merge-github-pr/references/merge-exemptions.md` '
            . '*The trusted classifier* item 6 for the history scan',
        )
        ->and(packageSource('agents/leonardo.md'))->toContain(
            'create, use, and remove the untouched clone of `skills/merge-github-pr/references/merge-exemptions.md` '
            . '*The trusted classifier* item 6 for the history scan',
        )
        ->and($splinter)->toContain('never its `full` mode')
        ->and($splinter)->toContain('<skills>/_shared/branch-worktree.sh open')
        ->and($splinter)->toContain('only under `.claude/run/security-audit/<run-id>/` inside your own review worktree')
        ->and($splinter)->toContain('never a base run of `leonardo` or of any other agent')
        ->and((string) file_get_contents($packageDir . '/rules/compound-engineering/concurrency.md'))
        ->toContain('The read-only security reviewer `splinter` holds the same grant for its own review worktree.');
});

test('the convergence gate counts the splinter findings and never defers a security finding (issue #379)', function (): void {
    $packageDir = dirname(__DIR__, 2);

    expect((string) file_get_contents($packageDir . '/commands/_shared/orchestration/process-code-review.inc'))
        ->toContain('the Critical and Moderate findings of the independent `splinter` security view count in `criticalCount` and `moderateCount`')
        ->and((string) file_get_contents($packageDir . '/rules/code-review/general.md'))
        ->toContain('**A second, independent view runs in every round.**')
        ->toContain('a security finding of either view is never deferred');
});

test('splinter has consent and Bash boundary rows that allow no publish (issue #379)', function (): void {
    $rule = (string) file_get_contents(dirname(__DIR__, 2) . '/rules/compound-engineering/orchestration.md');

    expect($rule)->toContain('| `splinter` | Publish any comment, label, status, or pull-request update | forbidden — no level |')
        ->and($rule)->toContain('| `splinter` | Read the pull-request head, its diff, and its tracker payload for the independent security view')
        ->and($rule)->toContain(
            '| `splinter` | Outbound `WebFetch` / `WebSearch` to public vendor documentation and advisories for the security lenses | L1 |',
        )
        ->and($rule)->toContain('`.claude/worktrees/agent-cr-*-splinter`');
});

test('the name splinter is reused with its history documented and a portrait, a prompt, and a manifest entry (issue #379)', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $docs = (string) file_get_contents($packageDir . '/docs/agents.md');
    /** @var array{agents: list<array{id: string, portrait: string, thumbnail: string}>, } $manifest */
    $manifest = json_decode((string) file_get_contents($packageDir . '/assets/agents/manifest.json'), associative: true, flags: JSON_THROW_ON_ERROR);
    /** @var array{prompts: array<string, string>} $prompts */
    $prompts = json_decode((string) file_get_contents($packageDir . '/assets/agents/prompts.json'), associative: true, flags: JSON_THROW_ON_ERROR);

    expect($docs)->toContain('**The identifier `splinter` is reused.**')
        ->and($docs)->toContain('From this release `splinter` is the independent security agent')
        ->and($docs)->toContain('dated before 2026-11-09 in a pull request, brief, or memory entry still means `krang`')
        ->and($docs)->toContain('The installer never removes the new `splinter` definition')
        ->and($docs)->toContain('### <a href="../assets/agents/splinter.png">')
        ->and(array_column($manifest['agents'], 'id'))->toContain('splinter')
        ->and($prompts['prompts'])->toHaveKey('splinter')
        ->and(is_file($packageDir . '/assets/agents/splinter.png'))->toBeTrue()
        ->and(is_file($packageDir . '/assets/agents/thumbnails/splinter.png'))->toBeTrue();
});
