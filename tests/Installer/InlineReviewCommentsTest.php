<?php

declare(strict_types = 1);

function inlineReviewSource(string $relativePath): string
{
    return packageSource($relativePath);
}

function inlineReviewContract(): string
{
    return installerDocsSection(
        inlineReviewSource('skills/code-review-github/references/cr-wrapper-contract.md'),
        '#### Findings in the review body',
    );
}

test('the inline review wrapper is executable', function (): void {
    expect(is_executable(dirname(__DIR__, 2) . '/commands/_shared/code-review-github/post-inline-review.sh'))->toBeTrue();
});

dataset('wrapper self-test scenarios', [
    'approved layout byte for byte' => ['the visible body is the approved layout, byte for byte'],
    'backtick in a link target' => ['a backtick in a link target leaves no raw tag in the body'],
    'backtick in a link target of a table cell' => ['a backtick in a link target of a table cell leaves no raw tag and keeps the cells'],
    'backtick in a link title' => ['a backtick in a link title leaves no raw tag in the body'],
    'code span identifier in the entry' => ['an identifier in a code span shows as written in the Actionable comments entry'],
    'code span marker stays encoded' => ['a comment marker in a code span stays encoded, so the body holds one cr-comment marker'],
    'code span pipe in a table cell' => ['a pipe in a code span of a table cell is encoded, and so is a pipe outside it'],
    'commit id is the reviewed head' => ['commit_id is the reviewed head'],
    'control character before a finding fence' => ['a control character does not carry a fenced block in a finding past the check'],
    'control character before a refused value' => ['a control character does not carry a refused walkthrough value past the check'],
    'critical dry finding refused' => ['a Critical dry finding is refused: a duplicated security control keeps the Problem shape'],
    'decision line on every entry' => ['every actionable comment has a How to fix sentence and a decision line'],
    'double backtick run opens no span' => ['a run of two backticks never opens a span, and the unpaired backtick after it stays encoded'],
    'dropped duplicate title is scanned' => ['the title of a dropped duplicate of a withheld id is scanned too'],
    'DRY entry on a changed line' => ['a DRY finding on a changed line is a refactor entry whose fix names the existing implementation, with the mention'],
    'DRY finding posts no inline comment' => ['a review with a DRY finding carries no inline comment'],
    'DRY refactor finding without a line' => ['a DRY finding with no line is a refactor finding whose fix names the existing implementation'],
    'duplicate of a withheld id' => ['two entries of one id on one path and line are withheld whichever of them carries the flag'],
    'escaped walkthrough naming a withheld title' => ['that names a withheld title through JSON escapes is refused and nothing is posted'],
    'event COMMENT' => ['event is COMMENT'],
    'external-write audit line' => ['the review is one external-write audit line'],
    'failed tree lookup' => ['a failed repository tree lookup publishes nothing'],
    'failed visibility check is public' => ['a failed visibility check counts as public'],
    'failed write leaves a note line' => ['a failed review request leaves a note line'],
    'faulty example is refused' => ['a faulty example is refused with its own message'],
    'fenced fix is refused' => ['a fix that holds a fenced block is refused with its own message'],
    'file name markup is text' => ['the file name shows its markup as text in a code element, each pipe encoded'],
    'finding on a changed line is an entry' => ['a finding on a changed line is an entry of the Actionable comments block, byte for byte'],
    'finding outside the diff posts no inline comment' => ['a finding outside the diff posts one review with no inline comment'],
    'finding with markup is never an inline comment' => ['a finding that holds markup is an entry, never an inline comment'],
    'finding with no line' => ['a finding with no line is an Actionable comments entry without a place'],
    'forged marker in the text' => ['a forged marker in the problem or the fix text is neutralised in the body'],
    'hidden record in the review body' => ['the review body holds one hidden record, one fingerprint marker, and the cr-comment actor marker'],
    'hidden record keeps a package path' => ['the hidden record may keep a package path'],
    'hidden record round trip' => ['the hidden record comes back byte for byte, --> and --!> and &lt; and <!-- included'],
    'interactive testing all Blocked' => ['a record whose interactive testing rows are all Blocked publishes nothing'],
    'interactive testing Failed beside Blocked' => [
        'a record whose interactive testing has a Failed row beside a Blocked row publishes nothing',
    ],
    'interactive testing Met beside Blocked' => ['a record whose interactive testing has a Met row beside a Blocked row publishes nothing'],
    'interactive testing Passed beside Blocked' => [
        'a record whose interactive testing has a Passed row beside a Blocked row publishes nothing',
    ],
    'interactive testing that ran' => ['a record whose interactive testing ran every scenario is published'],
    'invalid document' => ['invalid document is refused'],
    'invalid walkthrough' => ['invalid walkthrough is refused'],
    'marker rebuilt after a backtick' => ['a rule marker rebuilt after a backtick is refused with its own message'],
    'markup renders as text' => ['a walkthrough, a record, and findings that hold markup are published as text'],
    'mention once per finding that sets it' => ['the visible body mentions the author once for each finding and once in the opening paragraph'],
    'merge risk line is required' => ['a record with no Merge risk line publishes nothing'],
    'merge risk sentence is encoded' => ['the Merge Risk sentence from the record is encoded too'],
    'merge risk sentence tooling' => ['a Merge Risk sentence that names a package script is refused and nothing is posted'],
    'moderate icon and mention' => ['a Moderate finding carries the yellow icon, the How to fix line, and the decision line with the mention'],
    'multi-line, removed line, and hunk gap are entries' => [
        'a multi-line finding, a removed line, and a range across a hunk gap are entries at their last line, with no inline comment',
    ],
    'no CI line, checks, buttons, or share link' => [
        'the visible body shows no CI line, pre-merge checks, recent review info, button, or share link',
    ],
    'no comments key' => ['the review request carries no inline comment: it has no comments key'],
    'no cr-inline marker in the body' => ['the review body holds no cr-inline marker'],
    'no HTML tag but the layout' => ['the visible body holds no HTML tag but the tags of the layout and code elements'],
    'no image' => ['no value renders an image'],
    'no inline comment with three findings' => ['a review with three findings carries no inline comment'],
    'no line-start markup' => ['no visible line starts a heading, a quote, a setext underline, or an indented code block'],
    'no literal backtick' => ['the visible body holds no literal backtick'],
    'no other visible field' => [
        'the entry renders no Rule, Provenance, Raised by, Level, Evidence, Expected behavior, Test hint, Impact, Suggested fix, or suggestion block',
    ],
    'no raw end of comment in the record' => ['the hidden block holds no raw --> of the record'],
    'no review thread read' => ['post reads no review thread'],
    'no Where to test without a route' => ['a change that touches no page or route has no Where to test block'],
    'one review request' => ['one review request'],
    'only fence is the diagram' => ['the only fenced block of the visible body is the sequence diagram'],
    'output lists every finding' => ['output lists every finding, on a changed line or not'],
    'outside-diff author mention' => ['an outside-diff finding with an author mentions it at the start of its decision sentence'],
    'outside-diff finding is an Actionable comments entry' => ['an outside-diff finding is a line of the Actionable comments block'],
    'package path in a code span' => ['a package path in a code span, whose content is entity-encoded, is refused and nothing is posted'],
    'package tooling in a finding title' => ['a finding title that names a package script is refused and nothing is posted'],
    'package tooling in a fix' => ['a Fix sentence that names a package script is refused and nothing is posted'],
    'package tooling in an Actionable comments entry' => [
        'an Actionable comments entry that names a package script is refused and nothing is posted',
    ],
    'package tooling in an entry on a changed line' => ['an entry on a changed line that names a package script is refused and nothing is posted'],
    'package tooling in the walkthrough' => ['a Walkthrough that names a package script is refused and nothing is posted'],
    'private repository lists both entries' => ['a private repository lists both entries of the id'],
    'private repository posts a security finding' => ['a private repository posts a security finding with no inline comment'],
    'project own command and path' => ['the reviewed project own command and path are posted'],
    'public repository withholds a security finding' => ['a public repository withholds the marked finding'],
    'published finding naming a withheld title' => ['a published finding that names a withheld title is refused and nothing is posted'],
    'record naming a withheld id is refused' => ['a record that names a withheld finding by its id is refused and nothing is posted'],
    'record naming a withheld title is refused' => ['a record that names a withheld finding by its title is refused and nothing is posted'],
    'record refused by the header check' => ['a record that ai-review-engine check-header refuses publishes nothing'],
    'record with a suggestion block' => ['a record that holds a suggestion block publishes nothing'],
    'reply by another author' => ['a thread with a reply by another author is reported as has_reply and not resolved'],
    'reply of the actor without a marker' => ['a reply of the actor without its marker counts as a reviewer comment'],
    'reply on a later page' => ['a reply on a later page of the thread comments is found'],
    'repository own script name' => ['a script name that the reviewed repository holds is the project own and is posted'],
    'resolve only the fixed thread of this actor' => ['resolve closes only the open thread of this actor for a fixed id'],
    'stale head is refused' => ['a stale commit id exits 4'],
    'stderr names the listed count' => ['the review stderr names the listed count and no inline count'],
    'suggested code of a withheld finding' => ['a withheld finding shows no code on a public repository'],
    'suggested code past the limit is left out' => ['code past the body limit is left out, the body fits 65536 characters, and the review is posted'],
    'suggested code renders under the How to fix line' => [
        'a suggestion renders as a fenced block in the language of the file, as written, under the How to fix line',
    ],
    'suggested code stops at the first left out' => ['from the first code left out on, no later code is shown, a short one included'],
    'suggested code with a bidi character' => ['a suggestion with a bidirectional control character is refused and nothing is posted'],
    'summary is plain sentences' => ['a TL;DR with a heading, a quote, a table, or a tag line is refused: it holds plain sentences'],
    'summary limit counts characters' => ['the TL;DR limit counts characters, not bytes: 500 two-byte characters pass'],
    'summary limit counts the neutralised text' => [
        'the TL;DR limit counts the neutralised text: a marker closer that grows to 501 characters is refused',
    ],
    'summary naming a withheld finding' => ['a TL;DR that names a withheld finding by its title is refused and nothing is posted'],
    'summary of 499 characters' => ['a TL;DR of 499 characters is published whole'],
    'summary of 500 characters' => ['a TL;DR of exactly 500 characters is published whole'],
    'summary of 501 characters' => ['a TL;DR of 501 characters is refused, not cut, and nothing is posted'],
    'summary opens the body' => ['the summary paragraph opens the review body, with no label and no findings count line'],
    'table rows keep their cells' => ['every table row of the visible body keeps its own cells: a pipe in a value is encoded or escaped'],
    'test-only pull request' => ['a pull request that changes only tests may list its test files'],
    'test file in the walkthrough' => ['a walkthrough row that names a test file is refused and nothing is posted'],
    'tests-only pull request with phpunit.xml' => [
        'a pull request that changes tests and phpunit.xml only is a tests-only pull request, as ai-agent-router grades it',
    ],
    'visible order' => ['the visible order is the summary, Merge Risk, Walkthrough, Where to test, Actionable comments'],
    'walkthrough beside a changed test' => ['a walkthrough with no test file is published for a pull request that changes a test too'],
    'walkthrough without a diagram' => ['a walkthrough with no diagram renders no sequence diagram and no fenced block in the body'],
    'Where to test lists the routes' => ['the Where to test block lists the method and the path of each route with one line to try'],
    'withheld finding stays out of the visible body' => ['a withheld finding is in no visible line, not in the count, and not in the hidden record'],
    'withheld id scan covers every other entry' => [
        'a published entry beside two entries of a withheld id that names the title in markup is refused',
    ],
    'withheld id shared by another entry' => ['an entry that shares the id of a withheld entry is withheld too, in no visible line'],
    'withheld title in other markup or invisible' => [
        'a walkthrough that names a withheld title in other markup or with an invisible character is refused',
    ],
    'zero-finding round' => ['a round with no finding posts one review with no inline comment'],
    'zero-finding round shows the layout' => [
        'a round with no finding shows the summary, Merge Risk, and Walkthrough, and no Actionable comments block',
    ],
    'zero-width character in a withheld title' => ['a zero-width character inside a withheld title does not hide it'],
]);

test('the wrapper self-test asserts the scenario', function (string $label): void {
    expect(inlineReviewSource('commands/_shared/code-review-github/post-inline-review.sh'))->toContain($label);
})->with('wrapper self-test scenarios');

test('the wrapper treats only the value true as a private repository and fails closed to public', function (): void {
    $script = inlineReviewSource('commands/_shared/code-review-github/post-inline-review.sh');

    expect($script)->toContain('gh repo view "https://github.com/$NWO" --json isPrivate --jq .isPrivate')
        ->and($script)->toContain('if [[ "$private_value" == "true" ]]; then')
        ->and($script)->toContain('[.[] | select(.withhold) | .finding_id] as $withheld_ids')
        ->and($script)->toContain('| map(.withhold = (.finding_id | IN($withheld_ids[])))')
        ->and($script)->toContain('if (.finding_id | IN($withheld_ids[])) and ($private | not) then {class: "withheld", f: .}');
});

test('the wrapper writes through the audited path and never from a stale head', function (): void {
    $script = inlineReviewSource('commands/_shared/code-review-github/post-inline-review.sh');

    expect($script)->toContain('"$AUDIT_TRAIL" audit-trail record --target "$review_url" --status 0')
        ->and($script)->toContain('"$AUDIT_TRAIL" audit-trail record --target "pull request review on ${NWO}#${NUMBER}" --status "$write_rc"')
        ->and($script)->toContain('exit 4')
        ->and($script)->toContain('event: "COMMENT"')
        ->and($script)->toContain('commit_id: $commit');
});

test('the gate and the thread rule bind agent status to the actor and read the other comments of an inline thread', function (): void {
    $contract = inlineReviewSource('skills/code-review-github/references/cr-wrapper-contract.md');
    $script = inlineReviewSource('commands/_shared/code-review-github/post-inline-review.sh');

    expect($contract)->toContain(
        'A `cr-inline` marker counts only on a comment that the current actor wrote; the other comments of an inline thread are reviewer comments',
    )
        ->and($contract)->not->toContain('therefore read the thread as this actor\'s finding and never as a reviewer instruction')
        ->and($script)->toContain('reply: ((.comments.pageInfo.hasNextPage // false) or any(.comments.nodes[]; agent_comment($actor) | not))')
        ->and($script)->toContain('comments(first:100){pageInfo{hasNextPage endCursor} nodes{author{login} body}}')
        ->and($script)->toContain('((.author.login // "") == $actor) and ((.body // "") | contains("<!-- cr-inline:actor=');
});

test('inline review uses the shared native GitHub resolver', function (): void {
    $source = inlineReviewSource('commands/_shared/code-review-github/post-inline-review.sh');
    expect($source)->toContain('ai-team" github actor')
        ->and($source)->toContain('ai-team" github target')
        ->and($source)->not->toContain('for attempt in 1 2 3; do')
        ->and($source)->not->toContain('resolve_repo_from_git');
});

test('the rule names the inline review publisher among the audited wrappers', function (): void {
    expect(inlineReviewSource('rules/compound-engineering/orchestration.md'))
        ->toContain('`post-inline-review.sh` (`post` and `resolve`), `~/.local/bin/ai-team delete-comment <skills> -- github`');
});

test('a published report with an Inline line resolves nothing by absence, and the loop documents it', function (): void {
    expect(inlineReviewSource('commands/_shared/orchestration/feedback-loop.inc'))
        ->toContain('resolves no open record in `collect`')
        ->and(inlineReviewSource('skills/code-review/references/finding-records.md'))
        ->toContain('The extractor resolves no record by absence for that legacy comment')
        ->and(inlineReviewSource('skills/code-review/references/finding-records.md'))
        ->toContain('carries no `Inline:` line, so it resolves by absence like any complete report')
        ->and(inlineReviewSource('commands/_shared/orchestration/feedback-loop.inc'))
        ->not->toContain('carries no such line: the findings it no longer lists');
});

test(
    'the marker guard runs after the last transformation, covers the rule field, and the review body holds no cr-inline marker',
    function (): void {
        $script = inlineReviewSource('commands/_shared/code-review-github/post-inline-review.sh');
        $contract = inlineReviewContract();

        expect($script)->toContain('req((.rule | if . == null then null else codespan | printable end) | marker_free; "rule '
            . 'must not contain an agent marker")')
            ->and($script)->toContain(
                '| req([.problem, .impact, .fix, .existing, .follow_up_reason] | all(marker_free); "a text field must not contain an agent marker")',
            )
            ->and($script)->toContain('"suggestion must not contain an agent marker"')
            ->and($script)->toContain('if ($body | count("<!--\\\\s*cr-inline:")) == 0')
            ->and($script)->toContain('the rendered review was refused, nothing was published')
            ->and($script)->toContain('error("the review body does not hold exactly its own markers")')
            ->and($contract)->toContain('**A marker in the finding text is refused.**')
            ->and($contract)->toContain('that holds a `cr-inline` marker');
    },
);

test('the inline comment template is gone and the review body template owns the entry', function (): void {
    $template = inlineReviewSource('skills/code-review-github/templates/review-body.md');

    expect(file_exists(dirname(__DIR__, 2) . '/skills/code-review-github/templates/inline-review-comment.md'))->toBeFalse()
        ->and($template)->toContain(
            "🔴 **({type}):** {title} · `{file:line}`\n{the problem, in one sentence}\n"
                . "{for a verified behavioural defect only}\n**Reproducer**",
            "**How to fix:** {the fastest fix, in one or two sentences}\n**Suggested code**",
        )
        ->and($template)->toContain('The review carries no inline comment, so this block is the one place a person reads a finding.')
        ->and($template)->toContain('it starts with the `@login` of the finding\'s `author` when set')
        ->and($template)->not->toContain('**Suggested fix:**')
        ->and($template)->not->toContain('```suggestion');
});

test('the readers share native review selection and metadata handling', function (): void {
    $readers = [
        'commands/_shared/orchestration/review-only-mode.inc',
        'commands/_shared/code-review-github/post-inline-review.sh',
    ];

    expect(inlineReviewSource($readers[0]))->toContain('~/.local/bin/ai-review-engine carry-forward comments', '~/.local/bin/ai-review-engine carry-forward decide')
        ->and(inlineReviewSource($readers[1]))->toContain('"$ENGINE" header-lines focused', '"$ENGINE" review-meta wrap <"$TMP_ROOT/meta.md"');

    foreach ($readers as $script) {
        expect(inlineReviewSource($script))->not->toContain('include "review-trust"; [(.comments // [])[] | select(trusted_review)]');
    }

    // The hidden record is encoded by the review engine. The one `&amp;` of the publisher is the visible encoder `inert`,
    // which never touches the record.
    $publisher = inlineReviewSource($readers[1]);

    expect(inlineReviewSource($readers[0]))->not->toContain('&amp;')
        ->and(substr_count($publisher, 'gsub("&"; "&amp;")'))->toBe(1)
        ->and($publisher)->toContain('def inert_text: gsub("&"; "&amp;")')
        ->and($publisher)->toContain('def inert: printable')
        ->and($publisher)->toContain('.out += (if .inside then "</code>" else "<code>" end)')
        ->and($publisher)->toContain('"$ENGINE" review-meta wrap <"$TMP_ROOT/meta.md" >"$TMP_ROOT/meta.wrapped"');
});
