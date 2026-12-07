<?php

declare(strict_types = 1);

function auditTrailSource(string $relativePath): string
{
    return packageSource($relativePath);
}

test('the audit-trail helper is an executable bash script with a --self-test entry point that the build runs once', function (): void {
    $helper = dirname(__DIR__, 2) . '/commands/_shared/audit-trail.sh';

    expect(is_executable($helper))->toBeTrue()
        ->and(auditTrailSource('commands/_shared/audit-trail.sh'))
        ->toStartWith('#!/usr/bin/env bash')
        ->toContain('--self-test) self_test ;;');

    /** @var array{scripts: array<string, array<int, string>>} $composer */
    $composer = json_decode(auditTrailSource('composer.json'), associative: true, depth: 512, flags: JSON_THROW_ON_ERROR);

    expect(substr_count(implode(' ', $composer['scripts']['shell-self-tests']), ' commands/_shared/audit-trail.sh '))->toBe(1);
});

test('the helper writes the line shape of the rule: role first, UTC time, class, target, result', function (): void {
    $source = auditTrailSource('commands/_shared/audit-trail.sh');
    expect($source)
        ->toContain('line="${role}|$(now_utc)|${class}|${target}|${result}"')
        ->toContain('date -u +%Y-%m-%dT%H:%M:%SZ')
        ->toContain('CLASSES=\'memory-read outbound-request external-write note\'');
    expect($source)->toContain('until mkdir "${file}.lock"');
});

test('the helper takes the exit status from the write command itself, never from a pipe stage', function (): void {
    $source = auditTrailSource('commands/_shared/audit-trail.sh');

    expect($source)
        ->toContain('"$@" >"$out" || rc=$?')
        ->toContain('return "$rc"');
    expect($source)->not->toContain('| tail');
    expect($source)
        ->toContain('append_line "$FILE" "$ROLE" note "$target" "write failed (exit $status)')
        ->toContain('the remote state was not verified');
    expect($source)->not->toContain('"no action performed"');
});

test('run accepts exactly the write commands the rule names and refuses every other command', function (): void {
    $source = auditTrailSource('commands/_shared/audit-trail.sh');
    $rule = auditTrailSource('rules/compound-engineering/orchestration.md');
    $section = installerDocsSection($rule, '## Audit trail for memory reads, outbound requests, and external writes');

    foreach ([
        '" create ready edit close merge update-branch reopen "',
        '" create edit close reopen "',
        '" create edit delete "',
        '"git push")',
        '[[ "$sub2" == create ]] || return 1',
    ] as $allowed) {
        expect($source)->toContain($allowed);
    }

    foreach ([
        '`git push`',
        '`gh pr create|ready|edit|close|merge|update-branch|reopen`',
        '`gh issue create|edit|close|reopen`',
        '`gh label create|edit|delete`',
        '`gh release create`',
    ] as $named) {
        expect($section)->toContain($named);
    }

    expect($source)->toContain('return 64');
});

test('the rule makes the package write the line at the moment of the write and names what stays manual', function (): void {
    $rule = auditTrailSource('rules/compound-engineering/orchestration.md');
    $section = installerDocsSection($rule, '## Audit trail for memory reads, outbound requests, and external writes');

    expect($section)->not->toContain('exports both once');
    expect($section)
        ->toContain('Record the line at the moment of the write')
        ->toContain('`AUDIT_TRAIL_FILE`')
        ->toContain('`AUDIT_TRAIL_ROLE`')
        ->toContain('Every Bash call is a new shell')
        ->toContain('`AUDIT_TRAIL_FILE=<absolute path> AUDIT_TRAIL_ROLE=<role> <wrapper or audit-trail.sh run -- command>`')
        ->toContain('`write failed (exit N); the remote state was not verified`')
        ->toContain('`--receive-pack`, `--exec`, `--upload-pack`')
        ->toContain('audit-trail.sh run -- <command>')
        ->toContain('The acting role as the **first** field')
        ->toContain('the **real exit status of the write command**')
        ->toContain('never the status of a `tail` or another pipe stage')
        ->toContain('A failed attempt writes a `note` line')
        ->toContain('A wrapper never changes its interface')
        ->toContain('What stays manual')
        ->toContain('`seed-labels.sh`, the label script of the backlog tier. `assign-priorities.sh` writes its own line')
        ->toContain('audit-trail.sh verify --file <.audit> --branch <branch> --pr <PR>')
        ->toContain('check-handoff.sh --audit-file <.audit>');
});

test('manual audit entries use the structured helper, never a raw audit redirection', function (): void {
    $rule = auditTrailSource('rules/compound-engineering/orchestration.md');
    $section = installerDocsSection($rule, '## Audit trail for memory reads, outbound requests, and external writes');

    expect($section)
        ->toContain('audit-trail.sh append --class <class> --target <text> --result <text>')
        ->toContain('raw redirection to an `.audit` file is unsupported');
    expect($section)->not->toContain('or with the `cat >>`');
});

dataset('audit wrappers', [
    'bugsnag comment publisher' => ['upsert-comment.sh', 'skills/code-review-bugsnag/scripts/upsert-comment.sh'],
    'deferred moderate filing' => ['file-deferred-moderate.sh', 'skills/process-code-review/scripts/file-deferred-moderate.sh'],
    'github comment delete' => ['delete-owned-github-comment.sh', 'skills/_shared/delete-owned-github-comment.sh'],
    'github comment publisher' => ['upsert-comment.sh', 'skills/code-review-github/scripts/upsert-comment.sh'],
    'jira assign to the pull-request author' => ['assign-to-pr-author.sh', 'skills/code-review-jira/scripts/assign-to-pr-author.sh'],
    'jira code-review transition' => ['transition-to-code-review.sh', 'skills/code-review-jira/scripts/transition-to-code-review.sh'],
    'jira comment delete' => ['delete-owned-comment.sh', 'skills/code-review-jira/scripts/delete-owned-comment.sh'],
    'jira comment publisher' => ['upsert-comment.sh', 'skills/code-review-jira/scripts/upsert-comment.sh'],
    'jira in-progress transition' => ['transition-to-in-progress.sh', 'skills/code-review-jira/scripts/transition-to-in-progress.sh'],
    'jira ready-to-deploy transition' => ['transition-to-ready-to-deploy.sh', 'skills/code-review-jira/scripts/transition-to-ready-to-deploy.sh'],
    'person match record and forget' => ['person-match.sh', 'skills/code-review-jira/scripts/person-match.sh'],
]);

test('the rule names each wrapper and the wrapper calls the helper at its write', function (string $name, string $path): void {
    $rule = auditTrailSource('rules/compound-engineering/orchestration.md');
    $section = installerDocsSection($rule, '## Audit trail for memory reads, outbound requests, and external writes');
    $source = auditTrailSource($path);

    expect($section)->toContain('`' . $name . '`')
        ->and($source)->toContain('audit-trail.sh')
        ->and($source)->toContain(' record ')
        ->and($source)->toContain('--status');
})->with('audit wrappers');

test('a wrapper never lets a missing ledger block or change the write', function (string $name, string $path): void {
    expect($name)->toEndWith('.sh');

    preg_match_all('/(?:audit-trail\.sh"|"\$AUDIT_TRAIL") record[^\n]*/', auditTrailSource($path), $calls);

    expect($calls[0])->not->toBe([])
        ->and(array_filter($calls[0], static fn (string $call): bool => !str_ends_with($call, '|| true')))->toBe([]);
})->with('audit wrappers');

test('each wrapper captures the status of the write before it writes the audit line', function (): void {
    expect(auditTrailSource('skills/code-review-github/scripts/upsert-comment.sh'))
        ->toContain('--input -)" || WRITE_RC=$?')
        ->toContain('record --target "$NEW_URL" --status 0');
    expect(auditTrailSource('skills/code-review-jira/scripts/transition-to-in-progress.sh'))
        ->toContain('|| TRANSITION_RC=$?')
        ->toContain('|| assign_rc=$?');
    expect(auditTrailSource('skills/code-review-bugsnag/scripts/upsert-comment.sh'))->toContain('exit "$POST_RC"');
    expect(auditTrailSource('skills/_shared/delete-owned-github-comment.sh'))->toContain('[[ "$DELETE_RC" -eq 0 ]] || exit "$DELETE_RC"');
});

test('check-handoff checks the ledger through the helper before the code review sees it', function (): void {
    $source = auditTrailSource('commands/_shared/check-handoff.sh');

    expect($source)
        ->toContain('--audit-file)')
        ->toContain('--audit-branch)')
        ->toContain('--audit-pr)')
        ->toContain('audit-trail.sh" "${audit_args[@]}"')
        ->toContain('\'problem: \'*) problems+=("audit trail: ${audit_line#problem: }")')
        ->toContain('a malformed audit trail line is a handoff problem')
        ->toContain('\'not verified: \'*) problems+=("audit trail not verified: ${audit_line#not verified: }")')
        ->toContain('0 | 3) ;;');
});

test('donatello and krang name the helper in their Bash boundary and run the check before the hand-off', function (): void {
    $donatello = auditTrailSource('agents/donatello.md');
    $krang = auditTrailSource('commands/_shared/krang-workflow.inc');

    expect($donatello)
        ->toContain('`<commands>/_shared/audit-trail.sh run -- <write command>`')
        ->toContain('Before the hand-off run `<commands>/_shared/audit-trail.sh verify --file')
        ->toContain('*Record the line at the moment of the write*')
        ->toContain('`AUDIT_TRAIL_FILE=<absolute path of the .audit file> AUDIT_TRAIL_ROLE=donatello`');
    expect($donatello)->not->toContain('exported: it appends');

    expect($krang)
        ->toContain('`<commands>/_shared/audit-trail.sh run -- <write command>`')
        ->toContain('`AUDIT_TRAIL_FILE=<abs .audit path> AUDIT_TRAIL_ROLE=krang`')
        ->toContain('run `<commands>/_shared/audit-trail.sh` (`run` only for the `gh` writes above');
});

test('the changelog records the audit line written at the moment of the write', function (): void {
    $changelog = auditTrailSource('CHANGELOG.md');
    $entry = substr($changelog, (int) strpos($changelog, '(#376)'));
    $entry = substr($entry, 0, (int) strpos($entry, "\n", 1));

    expect($changelog)->toContain('(#376)')
        ->and($entry)->toContain('audit-trail.sh');
});

test('leonardo runs gh pr ready and the label writes through the helper and appends no hand-written line for them', function (): void {
    $leonardo = auditTrailSource('agents/leonardo.md');
    $skill = auditTrailSource('commands/_shared/orchestration/process-code-review.inc');
    $signal = auditTrailSource('commands/_shared/orchestration/review-ready-to-merge-signal.inc');
    $step = substr($leonardo, (int) strpos($leonardo, '12. **Append your own audit-trail lines.**'));
    $step = substr($step, 0, (int) strpos($step, "\n", 1));

    expect($leonardo)
        ->toContain('`AUDIT_TRAIL_FILE=<abs .audit path> AUDIT_TRAIL_ROLE=leonardo <commands>/_shared/audit-trail.sh run -- gh pr ready <PR>`')
        ->toContain('each only as `<commands>/_shared/audit-trail.sh run -- <command>`');
    expect($step)
        ->toContain('Each external write leaves exactly one line, written at the moment of the write by the package and never by hand')
        ->toContain('Run `audit-trail.sh append` for the reads no wrapper covers');
    expect($step)->not->toContain('append one line per action you actually performed');
    expect($skill)->toContain(
        '`AUDIT_TRAIL_FILE=<abs .audit path> AUDIT_TRAIL_ROLE=leonardo <commands>/_shared/audit-trail.sh run -- gh pr ready <PR-NUMBER|URL>`',
    );
    expect($signal)->toContain('`AUDIT_TRAIL_FILE=<abs .audit path> AUDIT_TRAIL_ROLE=leonardo <commands>/_shared/audit-trail.sh run -- <command>`');
});

test('krang.md stays under the size limit with the per-call ledger form', function (): void {
    expect(strlen(auditTrailSource('commands/_shared/krang-workflow.inc')))->toBeLessThanOrEqual(135_000);
});

test('run refuses a comment path and verify reads only the comments that carry an agent marker', function (): void {
    $source = auditTrailSource('commands/_shared/audit-trail.sh');
    $rule = auditTrailSource('rules/compound-engineering/orchestration.md');
    $section = installerDocsSection($rule, '## Audit trail for memory reads, outbound requests, and external writes');

    expect($source)->not->toContain('reopen comment review');
    expect($source)->not->toContain('close reopen comment');
    expect($source)
        ->toContain('test("<!-- [a-z][a-z0-9-]*:actor=")')
        ->toContain('label_recorded "$sign" "$name" "$item_number" "$item_repo" || note_names "label $name"')
        ->toContain('note_names "comment $id"');
    expect($section)
        ->toContain('`run` refuses `gh pr comment`, `gh pr review`, and `gh issue comment` with exit 64')
        ->toContain('only a comment that carries an agent marker')
        ->toContain('A label event carries no marker: an unrecorded one is `not verified:`')
        ->toContain('An agent **never appends an `external-write` line for a write it did not perform**')
        ->toContain('a `note` line whose target is exactly `comment <id>` or `label <name>`');
});

test('donatello never forges an external-write line and publishes a comment only through upsert-comment.sh', function (): void {
    $donatello = auditTrailSource('agents/donatello.md');

    expect($donatello)->not->toContain('append the line for each `problem:` it reports');
    expect($donatello)
        ->toContain('Never append an `external-write` line for a write you did not perform.')
        ->toContain('a `note` line whose target is `comment <id>` or `label <name>`')
        ->toContain('A comment goes only through `upsert-comment.sh`, never `gh pr comment`, `gh pr review`, or `gh issue comment`');
});

test('no agent or skill appends by hand a line the package already writes', function (): void {
    $krang = krangContractText();
    $april = auditTrailSource('agents/april.md');
    $proposal = auditTrailSource('commands/_shared/orchestration/proposal-review.inc');
    $leonardo = auditTrailSource('agents/leonardo.md');
    $leonardoStep4 = substr($leonardo, (int) strpos($leonardo, '4. **Publish the plan artifact as a GitHub issue**'));
    $leonardoStep4 = substr($leonardoStep4, 0, (int) strpos($leonardoStep4, "\n", 1));
    $leonardoStep12 = substr($leonardo, (int) strpos($leonardo, '12. **Append your own audit-trail lines.**'));
    $leonardoStep12 = substr($leonardoStep12, 0, (int) strpos($leonardoStep12, "\n", 1));

    expect($krang)->not->toContain('each write of *Closing a `FAST` run* step 3');
    expect($krang)
        ->toContain('never a write `run` already records, so each write has one line')
        ->toContain('Run both commands through `<commands>/_shared/audit-trail.sh run --`, which records their lines.');
    expect($proposal)->not->toContain('`external-write` line of the comment, when one was published');
    expect($proposal)->toContain('Append no line for the comment: `upsert-comment.sh` writes its');
    expect($april)->not->toContain('and an authorized publish or deletion. You never run');
    expect($april)->toContain('writes its own `external-write` line, so you append none for it');
    expect($leonardoStep4)
        ->toContain('`<commands>/_shared/audit-trail.sh run -- gh issue create`')
        ->toContain('`run` appends the `external-write` line of this issue itself');
    expect($leonardoStep12)->not->toContain('(or, in analysis mode, the plan-artifact issue from step 4)');
    expect($leonardoStep12)->toContain('In analysis mode, `run -- gh issue create` appends the line for the plan-artifact issue from step 4.');
});

test('no agent or skill hand-appends the external-write line of a write a wrapper or run already records', function (): void {
    $casey = auditTrailSource('agents/casey.md');
    $caseyStep5 = substr($casey, (int) strpos($casey, '5. **Publish the report.**'));
    $caseyStep5 = substr($caseyStep5, 0, (int) strpos($caseyStep5, "\n", 1));
    $caseyBoundary = substr($casey, (int) strpos($casey, 'Bash is granted to load the context'));
    $caseyBoundary = substr($caseyBoundary, 0, (int) strpos($caseyBoundary, "\n", 1));

    expect($caseyStep5)->toContain(
        'Put `AUDIT_TRAIL_FILE=<absolute path of .claude/run/<source-slug>.audit> AUDIT_TRAIL_ROLE=casey` in front of that call',
    );
    expect($caseyBoundary)->toContain(
        '`AUDIT_TRAIL_FILE=<absolute path of .claude/run/<source-slug>.audit> AUDIT_TRAIL_ROLE=casey '
            . '<commands>/_shared/audit-trail.sh append --class <class> --target <text> --result <text>` '
            . 'for your own memory-read and outbound-request lines',
    );
    expect($caseyBoundary)->toContain(
        '`upsert-comment.sh` writes the `external-write` line of the published `mysql-report` comment; append none for it',
    );
    expect($caseyBoundary)->not->toContain('memory-read, outbound-request, and external-write lines');
    expect($caseyBoundary)->not->toContain('is one external-write line');

    $april = auditTrailSource('agents/april.md');
    $aprilBoundary = substr($april, (int) strpos($april, 'Bash is granted for one purpose: loading the source read-only'));
    $aprilBoundary = substr($aprilBoundary, 0, (int) strpos($aprilBoundary, "\n", 1));

    expect($aprilBoundary)->toContain(
        '`AUDIT_TRAIL_FILE=<absolute path of the .audit file> AUDIT_TRAIL_ROLE=april '
            . '<commands>/_shared/audit-trail.sh append --class <class> --target <text> --result <text>` '
            . 'for your own memory-read, outbound-request, and note lines',
    );
    expect($aprilBoundary)->toContain('`AUDIT_TRAIL_FILE=<absolute path of the .audit file> AUDIT_TRAIL_ROLE=april`');
    expect($aprilBoundary)->not->toContain('external-write, deletion, and note lines');

    $raphael = auditTrailSource('agents/raphael.md');

    expect($raphael)->toContain(
        '`AUDIT_TRAIL_FILE=<absolute path of the .audit file> AUDIT_TRAIL_ROLE=raphael '
            . '<commands>/_shared/audit-trail.sh append --class <class> --target <text> --result <text>` '
            . 'for your own memory-read and outbound-request lines',
    );
    expect($raphael)->not->toContain('memory-read, outbound-request and external-write lines');

    $followUp = auditTrailSource('skills/merge-github-pr/references/interactive-testing-follow-up.md');

    expect($followUp)->toContain(
        '`<commands>/_shared/audit-trail.sh run --`, which appends the `external-write` line of the issue itself; append none by hand',
    );
    expect($followUp)->not->toContain('and record an `external-write` line in the run\'s audit ledger');
});

test('the consent inventory carries one L2 row for publishing a GitHub release through the audit wrapper', function (): void {
    $rule = auditTrailSource('rules/compound-engineering/orchestration.md');
    $inventory = installerDocsSection($rule, '## Externally-visible actions & consent levels');

    expect($inventory)->toContain(
        '| top-level session | Publish a GitHub release (`gh release create`) | L2 | only on the operator\'s explicit request in this run, '
        . 'only through `<commands>/_shared/audit-trail.sh run --`, which records the line; every other `gh release` write stays refused |',
    );
});
