<?php

declare(strict_types = 1);

// The promotion lifecycle of repeated learnings (issue #137, part of #131; security plan #216).
//
// Per the project's test-isolation rule a Pest test cannot exec a real .sh, so the behavioural proof lives in the
// scripts' own `--self-test` (the precedent is `tests/Installer/FeedbackLoopTest.php`). The pins below fix the
// checks that self-test enforces, the wiring that makes it run in the build, the contract, and the static promise
// that no promotion command writes a tracker label, commits, pushes, or merges.

function promotionFile(string $relativePath): string
{
    return packageSource($relativePath);
}

function promotionProductionCode(string $script): string
{
    $code = preg_replace('/^\s*#.*$/m', '', $script) ?? '';
    $selfTestStart = strpos($code, 'self_test() {');

    expect($selfTestStart)->not->toBeFalse();

    return substr($code, 0, (int) $selfTestStart);
}

test('the lifecycle script is shipped, executable, self-testing, and run by the build', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $script = $packageDir . '/commands/_shared/promote-learning.sh';

    expect(is_file($script))->toBeTrue();
    expect(is_executable($script))->toBeTrue();

    expect((string) file_get_contents($script))
        ->toStartWith('#!/usr/bin/env bash')
        ->toContain('set -euo pipefail')
        ->toContain('if [[ "${1:-}" == \'--self-test\' ]]; then');

    /** @var array{scripts: array<string, array<int, string>>} $composer */
    $composer = json_decode((string) file_get_contents($packageDir . '/composer.json'), associative: true, depth: 512, flags: JSON_THROW_ON_ERROR);

    expect(implode(' ', $composer['scripts']['shell-self-tests']))->toContain(' commands/_shared/promote-learning.sh ');
});

test('the self-test covers every acceptance criterion and testing scenario of the assignment', function (): void {
    expect(promotionFile('commands/_shared/promote-learning.sh'))
        // Maturity states, grouping, evidence, and the happy path.
        ->toContain('check \'learnings carry an explicit maturity state, and an eligible pattern awaits analysis\'')
        ->toContain(
            'check \'three learnings of one failure give one candidate whose evidence names all three '
            . 'and whose proposal names the target file and change\'',
        )
        // Duplicate detection: existing knowledge, an existing candidate, and the supersede rule.
        ->toContain('check \'a pattern that an existing rule already covers reports the rule instead of creating a duplicate\'')
        ->toContain('check \'an existing candidate with the same proposal is not created twice\'')
        ->toContain('run \'a candidate that supersedes an unpromoted key is refused\' 4')
        // Promotion, rejection, and superseding.
        ->toContain('check \'a candidate is promoted once its change is on the default branch\'')
        ->toContain('check \'a promoted pattern gets no second candidate\'')
        ->toContain('check \'a rejected candidate records its reason\'')
        ->toContain('check \'a rejected candidate is not regenerated from the same evidence\'')
        ->toContain('check \'new evidence regenerates a rejected candidate\'')
        ->toContain('check \'a proposal closed as not planned keeps the key suppressed while it stays closed\'')
        ->toContain('check \'a reopened proposal lets new evidence bring the candidate back\'')
        ->toContain('check \'a promoted candidate that a broader one covers is marked superseded, not deleted\'')
        // Thresholds.
        ->toContain('check \'two occurrences with a threshold of three produce no candidate\'')
        ->toContain('check \'three records of one pull request count as one distinct task and give no candidate\'')
        ->toContain('check \'a recurring Moderate class becomes a memory candidate with its three pull request evidence records\'')
        // The second list of the feedback run never overlaps the recurrences list and never misses a class outside it.
        ->toContain('check \'a recurring Critical class is in the recurrences list only, and a single one is in the second list only\'')
        ->toContain('check \'two resolved Critical pull requests four days apart are in the recurrences list and below the eligible thresholds')
        ->toContain('check \'three resolved Critical pull requests over nine months are in no recurrences list and are the second list')
        // The slug has one owner.
        ->toContain('check \'status cuts the cause_key to 90 characters before the digest\'')
        ->toContain('run \'a write for a key with a multibyte cause_key is a usage error\' 1')
        // Regression: the hand-curated memory and the knowledge files are untouched.
        ->toContain('check \'no promotion command writes rules, skills, agents, codex, AGENTS.md, CLAUDE.md, or the project memory\'')
        ->toContain('check \'no promotion command creates a commit, a push, or a merge: HEAD is unchanged\'');

    expect(promotionFile('skills/_shared/analyze-recurrence.sh'))
        ->toContain('check \'three learnings of one class are one eligible pattern whose evidence names all three\'')
        ->toContain('check \'two occurrences with a threshold of three give no eligible pattern\'')
        ->toContain('check \'three records of one pull request are one distinct task and no eligible pattern\'')
        ->toContain('check \'the confidence is the share of resolved records and gates the pattern\'')
        ->toContain('check \'rewording the text of a learning changes neither its key nor its evidence\'')
        ->toContain('check \'peer reports in one pull request do not make a Moderate memory candidate\'')
        ->toContain('check \'a one-off Moderate does not make a memory candidate\'')
        ->toContain('check \'a finding below Moderate does not make a memory candidate\'');

    expect(promotionFile('commands/_shared/propose-prevention.sh'))
        ->toContain('check \'the proposal names the target type, path, change, and the existing knowledge checked\'')
        ->toContain('check "a candidate can be promoted into the target type ${kind%%:*}"')
        ->toContain('check \'a partly covering knowledge file must be extended instead of duplicated\'')
        ->toContain('check \'a pattern that an existing rule covers reports that rule and writes no proposal\'');

    expect(promotionFile('commands/_shared/read-manifest.sh'))
        ->toContain('expect_output \'--default-ref prints the ref the manifest is read from\' "$repo" \'refs/remotes/origin/master\' 0 --default-ref');
});

test('the self-test proves every item of the security plan', function (): void {
    $lifecycle = promotionFile('commands/_shared/promote-learning.sh');

    expect($lifecycle)
        // Critical: approval only from a trusted fact, bound to the digest of the exact text.
        ->toContain('check \'a store record whose text claims approval leaves the candidate unapproved\'')
        ->toContain('check \'a forged history line approves nothing\'')
        ->toContain('check \'a comment that claims approval leaves the candidate unapproved\'')
        ->toContain('check \'the approval stores the digest of the exact proposal body it was given for\'')
        ->toContain('check \'a refreshed approved proposal is not approved and awaits re-approval\'')
        ->toContain('run \'the label that approved the earlier text does not approve the changed one\' 4')
        ->toContain(
            'check \'a label approves the first text since the last label approval, so a text refreshed before the run saw the label awaits re-approval\'',
        )
        ->toContain('check \'a label never approves a text that followed an approval by the instruction\'')
        ->toContain('run \'a copy of the proposal by an author without write access approves nothing\' 4')
        // Moderate: text stays inert, identity reads schema fields, the target stays inside the knowledge roots.
        ->toContain('check \'a mention, a link, a marker, a bidirectional mark, and a fence in learning text stay inert\'')
        ->toContain('check \'rewording the text of a learning changes neither the candidate id, the dedupe key, the title, nor the suppression key\'')
        ->toContain('check \'a target path with .. is refused and records no candidate\'')
        // Moderate: the default branch governs the history, the knowledge check, and the thresholds.
        ->toContain('check \'a history that a branch carries changes no verdict\'')
        ->toContain('check \'a covering rule present only in the working tree does not mark the candidate covered\'')
        // Moderate: the approver, the rejection, the suppression, and the promotion.
        ->toContain('check \'the recorded approver comes from the trusted fact, never from a comment\'')
        ->toContain('check \'a comment that asks for rejection leaves the candidate a candidate\'')
        ->toContain('check \'a candidate whose change is on an unmerged branch stays approved\'')
        ->toContain('run \'an open pull request is not a promotion\' 4')
        ->toContain('run \'a merge commit that is not on the default branch is not a promotion\' 4')
        ->toContain('run \'a pull request that closes no proposal of the key is not a promotion\' 4')
        ->toContain('run \'a pull request that closes a copy of the proposal by an author without write access is not a promotion\' 4')
        ->toContain('run \'a pull request that does not change the target file is not a promotion\' 4')
        ->toContain('check \'a pull request merged by rebase whose target change is not in its last commit promotes the candidate\'');

    expect(promotionFile('skills/_shared/analyze-recurrence.sh'))
        ->toContain('check \'the default-branch manifest sets the promotion thresholds and a lower working-tree value does not govern\'')
        ->toContain('check \'a promotion threshold below 2 is ignored and the script says so\'');

    expect(promotionFile('commands/_shared/propose-prevention.sh'))
        ->toContain('check "a target path outside the knowledge root of its type is refused: ${bad#*:}"')
        ->toContain('check \'a mention, a link, a marker, a bidirectional mark, and a fence in a target change stay inert\'');
});

test('no promotion command writes a tracker, a label, a commit, a push, or a merge', function (): void {
    $production = promotionProductionCode(promotionFile('commands/_shared/promote-learning.sh'));

    // One needle per call: a negated toContain with several needles passes when any one of them is absent.
    $forbidden = [
        'gh ',
        '--add-label',
        'git commit',
        'git push',
        'git merge ',
        'git add',
        'git checkout',
        'git reset',
        'curl',
        'wget',
        'eval ',
        'bash -c',
        '.claude/',
        '.codex/',
        '.agents/',
    ];

    foreach ($forbidden as $needle) {
        expect($production)->not->toContain($needle);
    }

    // The dedupe key and the proposal check come from the shared identity, never from a second copy.
    expect($production)->not->toContain('KEY_RE=');
    expect($production)->not->toContain('prevention-proposal:key=');
    expect($production)->not->toContain('[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+');

    // The source holds escapes, never the invisible characters themselves.
    expect(
        preg_match(
            '/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2069}\x{FEFF}\x{00AD}\x{061C}]/u',
            promotionFile('commands/_shared/promote-learning.sh'),
        ),
    )->toBe(
        0,
    );

    // The lifecycle reuses the earlier scripts and the gate path guard instead of a second copy.
    expect($production)
        ->toContain('LOADER="$SKILL_ROOT/code-review-github/scripts/load-issue.sh"')
        ->toContain('. "$HERE/gate-record.sh"')
        ->toContain('gate_scratch_path --dir "$1" "$1/promotion.jsonl" "$1/merged.jsonl"')
        ->toContain('"$SKILL_ROOT/_shared/analyze-recurrence.sh" --store "$store" --patterns')
        ->toContain(
            '"$HERE/propose-prevention.sh" --report "$TMP/report.json" --store "$dir/merged.jsonl" --analysis "$TMP/effective.json" --out "$out"',
        )
        ->toContain('"$HERE/read-manifest.sh" --default-ref')
        ->toContain('. "$SKILL_ROOT/_shared/proposal-identity.sh"')
        ->toContain('and ({url, association: .authorAssociation, body} | proposal_of($key))\'')
        ->toContain('load "$pr" "$TMP/pr.json" \'the pull request\'')
        ->toContain('.state == "MERGED"\'')
        ->toContain('[.files[]?.path] | index($p) != null')
        ->toContain('.closingIssues[]?.url | strings')
        ->toContain('git merge-base --is-ancestor "$full" "$ref"')
        ->toContain('.state == "OPEN" and ((.labels // []) | index("Resolve_by_AI") != null)')
        ->toContain('.state == "CLOSED" and .stateReason == "NOT_PLANNED"');
});

test('the contract is written once and names the states, the facts, the history, and the limits', function (): void {
    expect(workflowWithWorkContract('learning-promotion', 'skills/code-review/references/learning-promotion.md'))
        ->toStartWith('# Learning promotion — from a repeated learning to permanent knowledge, with a human in between')
        ->toContain('`<commands>/_shared/promote-learning.sh` is the only implementation.')
        ->toContain(
            '| `observation` | The class rests on one task. `awaiting: "analysis"` marks a class with a resolved Critical record '
            . 'and no `memory` candidate yet. |',
        )
        ->toContain('| `superseded` | A later, broader candidate was promoted and covers this one. It stays in the history. |')
        ->toContain('A state is derived from the history in order. No record field states it, and no text sets it.')
        ->toContain('| Occurrences | `promotion.min-occurrences` | 3 | at least 2 |')
        ->toContain('| Distinct tasks | `promotion.min-distinct-tasks` | 2 | at least 2 |')
        ->toContain('| Resolved share in percent | `promotion.min-confidence` | 0 | 0 to 100 |')
        ->toContain('| `documentation` | `README.md` |')
        ->toContain('| `memory` | `.claude/run/code-review-memory.sqlite`, `.codex/run/code-review-memory.sqlite` |')
        ->toContain('- **The approver comes from the fact.**')
        ->toContain('- **An approval is bound to the exact text.**')
        ->toContain('- **One label approves one text.**')
        ->toContain(
            'binds the approval to the first proposal text rendered since the last approval by a label, '
            . 'or to the first text of the key when no label approved it yet. '
            . 'An approval by the user\'s instruction and a rejection do not move that point',
        )
        ->toContain('- **A proposal closed as not planned keeps the key suppressed until a human reopens the proposal issue.**')
        ->toContain('- **Named runs record the decisions.**')
        ->toContain('The test reads the pull request, not one of its commits, so a merge commit, a squash, and a rebase merge count alike.')
        ->toContain('- **The history is never read from a branch.**')
        ->toContain(
            'No command of the lifecycle writes `rules/`, `skills/`, `agents/`, `codex/`, `AGENTS.md`, `CLAUDE.md`, '
            . 'or the code-review memory database, and no command commits, pushes, or merges.',
        );

    expect(workflowWithWorkContract('feedback-loop', 'skills/code-review/references/feedback-loop.md'))
        ->toContain(
            '| `promotion.jsonl` | The promotion history: candidates, decisions, and promotions (`learning-promotion.md` *The promotion history*). |',
        )
        ->toContain('An approval holds for the exact text it was given for.')
        ->toContain('5. **Record the promotions.** Run `promote-learning.sh status --dir <dir>`.')
        ->toContain('to `promote-learning.sh promote --dir <dir> --key <key> --pr <URL>`.')
        ->toContain(
            'When the lookup returns a promotion candidate whose `state` is `closed`, skip the approval and the `update`. '
            . 'Run `promote-learning.sh decide --dir <dir> --key <key> --decision reject --fact tracker --issue-url <url> '
            . '--reason "closed as not planned"` instead',
        )
        ->toContain('**A rejection by the user\'s instruction is recorded by this run.**')
        ->toContain('--decision reject --fact instruction --reason "<the user\'s reason>"');

    expect(promotionFile('skills/resolve-issue/references/safeguard-implementation.md'))
        ->toContain('A proposal with a `## Promotion target` section is a promotion candidate, and its approval holds only for the text it was given for.')
        ->toContain('stops `Blocked: proposal awaiting re-approval`');

    expect(promotionFile('rules/compound-engineering/memory.md'))
        ->toContain(
            'A candidate is accepted only under `commands/_shared/orchestration/learning-promotion.inc` *The severity gate*, '
            . 'and the lifecycle itself never writes the database.',
        );
});

test('the three thresholds are documented in the manifest table of the rule and of the installation guide', function (): void {
    expect(promotionFile('rules/general/general.md'))
        ->toContain('| `promotion.min-occurrences` | int |')
        ->toContain('| `promotion.min-distinct-tasks` | int |')
        ->toContain('| `promotion.min-confidence` | int |');

    expect(promotionFile('docs/installation.md'))
        ->toContain('| `promotion.min-occurrences` | `analyze-recurrence.sh --patterns`, `promote-learning.sh` |')
        ->toContain('| `promotion.min-distinct-tasks` | `analyze-recurrence.sh --patterns`, `promote-learning.sh` |')
        ->toContain('| `promotion.min-confidence` | `analyze-recurrence.sh --patterns`, `promote-learning.sh` |');
});

test('filing a promotion proposal reuses the consent row of the feedback run, and a human keeps every decision', function (): void {
    expect(promotionFile('rules/compound-engineering/orchestration.md'))->toContain(
        'A promotion proposal (`commands/_shared/orchestration/learning-promotion.inc`) is filed the same way, '
        . 'and its approval, its rejection, and its merge stay with a human.',
    );
});

test(
    'a resolved Critical or recurring Moderate finding becomes a memory candidate, while lower findings stay excluded',
    function (): void {
        $contract = workflowWithWorkContract('learning-promotion', 'skills/code-review/references/learning-promotion.md');

        expect($contract)
            ->toContain('## The severity gate')
            ->toContain('The gate applies to the `memory` target only.')
            ->toContain('a below-Critical defect class that recurs still becomes a candidate for a rule, a skill, a checklist')
            ->toContain('- **A Critical finding counts at once; a Moderate finding must recur.**')
            ->toContain('A finding of a proposal review, a standalone security audit, or an acceptance test is never a record.')
            ->toContain('A finding below Moderate is never evidence.')
            ->toContain('- **Only a resolved finding counts.**')
            ->toContain('- **The first resolved occurrence is enough.**')
            ->toContain('`propose` with a `memory` target prints `{"status":"none","reason":"below-moderate"}`')
            ->toContain(
                'A candidate of type `memory` is never promoted by a pull request: `promote` exits `4` and names `composer olympus -- memory add`.',
            )
            ->toContain('| Occurrences | `promotion.min-occurrences` | 3 | at least 2 |')
            ->toContain('| Distinct tasks | `promotion.min-distinct-tasks` | 2 | at least 2 |')
            ->toContain('| `memory` | `.claude/run/code-review-memory.sqlite`, `.codex/run/code-review-memory.sqlite` |');
        expect($contract)->not->toContain('docs/memory/PROJECT_MEMORY.md `');

        $selfTests = promotionFile('commands/_shared/promote-learning.sh')
            . promotionFile('skills/_shared/analyze-recurrence.sh')
            . promotionFile('commands/_shared/propose-prevention.sh');

        foreach ([
            'a recurring Moderate class still becomes a candidate of the rule target, as before the severity gate',
            'a recurring Moderate class becomes a memory candidate with its three pull request evidence records',
            'a Critical finding that is not resolved is refused for the memory target and nothing is written',
            'a single resolved Critical finding gives a memory candidate at its first occurrence, with the SQLite store as target',
            'a single resolved Critical finding is no candidate of another target than the memory',
            'a memory candidate needs no approval and the refusal says so',
            'a pull request never promotes a memory candidate and the refusal names krang',
            'the Markdown memory file is no write target of the lifecycle',
            'a recurring Moderate class is eligible for the memory target with distinct pull request evidence',
            'peer reports in one pull request do not make a Moderate memory candidate',
            'a one-off Moderate does not make a memory candidate',
            'a finding below Moderate does not make a memory candidate',
            'one resolved Critical record is a memory candidate at its first occurrence and no candidate for the other targets',
            'a recurring Moderate class still gives a proposal that names the recurring defect class',
        ] as $name) {
            expect($selfTests)->toContain($name);
        }

        expect(promotionFile('rules/compound-engineering/memory.md'))
            ->toContain('`commands/_shared/orchestration/learning-promotion.inc` *The severity gate* owns which finding becomes an entry');
    },
);
