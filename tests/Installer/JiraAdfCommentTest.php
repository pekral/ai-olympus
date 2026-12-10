<?php

declare(strict_types = 1);

use Symfony\Component\Process\Process;

/**
 * @return array<string, mixed>
 */
function jiraAdfConvert(string $wikiMarkup): array
{
    $packageDir = dirname(__DIR__, 2);
    $process = new Process(
        ['php', $packageDir . '/skills/code-review-jira/scripts/wiki-markup-to-adf.php'],
        $packageDir,
    );
    $process->setInput($wikiMarkup);
    $process->mustRun();

    /** @var array<string, mixed> $document */
    $document = (array) json_decode($process->getOutput(), associative: true, depth: 512, flags: JSON_THROW_ON_ERROR);

    return $document;
}

/**
 * @return array<int, mixed>
 */
function jiraAdfChildren(mixed $node): array
{
    if (!is_array($node)) {
        return [];
    }

    $children = $node['content'] ?? [];

    return is_array($children) ? array_values($children) : [];
}

/**
 * @return array<int, mixed>
 */
function jiraAdfMarks(mixed $node): array
{
    $marks = is_array($node) ? ($node['marks'] ?? null) : null;

    return is_array($marks) ? array_values($marks) : [];
}

/**
 * @return list<string>
 */
function jiraAdfMarkTypes(mixed $node): array
{
    $types = [];

    foreach (jiraAdfMarks($node) as $mark) {
        $type = is_array($mark) ? ($mark['type'] ?? null) : null;

        if (is_string($type)) {
            $types[] = $type;
        }
    }

    return $types;
}

function jiraAdfLinkHref(mixed $node): string
{
    foreach (jiraAdfMarks($node) as $mark) {
        $attrs = is_array($mark) ? ($mark['attrs'] ?? null) : null;
        $href = is_array($attrs) ? ($attrs['href'] ?? null) : null;

        if (is_string($href)) {
            return $href;
        }
    }

    return '';
}

test('the converter turns the report markup into an ADF document rather than literal text', function (): void {
    $document = jiraAdfConvert(
        "h2. Merge report\n\nThe PR is ready at head {{d916d56}}.\n\nh3. How to test\n\n# Sign in.\n\n* Tests: 267\n",
    );
    $encoded = json_encode($document, JSON_THROW_ON_ERROR);

    expect($document['version'])->toBe(1);
    expect($document['type'])->toBe('doc');
    expect(array_column(jiraAdfChildren($document), 'type'))
        ->toBe(['heading', 'paragraph', 'heading', 'orderedList', 'bulletList']);

    // The markup reaches JIRA as structure, never as the literal prefixes a reader would see.
    expect($encoded)->not->toContain('h2.');
    expect($encoded)->not->toContain('{{d916d56}}');
});

test('nested inline markup reaches ADF as its own mark instead of leaking as literal Wiki Markup', function (): void {
    $document = jiraAdfConvert("*Check whether the {{modify}} webhook sends the header.*\n");
    $paragraph = jiraAdfChildren($document);
    $nodes = jiraAdfChildren($paragraph[0] ?? null);

    expect(array_column($nodes, 'text'))->toBe(['Check whether the ', 'modify', ' webhook sends the header.']);
    expect(jiraAdfMarkTypes($nodes[0] ?? null))->toBe(['strong']);
    // ADF allows the code mark beside a link only; JIRA rejects a code + strong span as invalid.
    expect(jiraAdfMarkTypes($nodes[1] ?? null))->toBe(['code']);
    expect(jiraAdfMarkTypes($nodes[2] ?? null))->toBe(['strong']);
});

test('inline code inside emphasis keeps the code mark alone', function (): void {
    $document = jiraAdfConvert("_Metric {{total_user_open}} only._\n");
    $paragraph = jiraAdfChildren($document);
    $nodes = jiraAdfChildren($paragraph[0] ?? null);

    expect(array_column($nodes, 'text'))->toBe(['Metric ', 'total_user_open', ' only.']);
    expect(jiraAdfMarkTypes($nodes[1] ?? null))->toBe(['code']);
});

test('an underscore or asterisk inside a word stays literal text', function (): void {
    $document = jiraAdfConvert("Rozhodnutí: campaign_report_stats and 2*3*4 stay.\n");
    $paragraph = jiraAdfChildren($document);
    $nodes = jiraAdfChildren($paragraph[0] ?? null);

    expect($nodes)->toBe([['type' => 'text', 'text' => 'Rozhodnutí: campaign_report_stats and 2*3*4 stay.']]);
});

test('emphasis and strong delimited by punctuation still convert', function (): void {
    $document = jiraAdfConvert("(_kurzíva_), *Stav:* hotovo.\n");
    $paragraph = jiraAdfChildren($document);
    $nodes = jiraAdfChildren($paragraph[0] ?? null);

    expect(array_column($nodes, 'text'))->toBe(['(', 'kurzíva', '), ', 'Stav:', ' hotovo.']);
    expect(jiraAdfMarkTypes($nodes[1] ?? null))->toBe(['em']);
    expect(jiraAdfMarkTypes($nodes[3] ?? null))->toBe(['strong']);
});

test('a dash list becomes an ADF bullet list like an asterisk list', function (): void {
    $document = jiraAdfConvert("- A — přiložit vzorek\n- B — follow-up\n----\n");
    $children = jiraAdfChildren($document);

    expect(array_column($children, 'type'))->toBe(['bulletList', 'rule']);
    expect(jiraAdfChildren($children[0] ?? null))->toHaveCount(2);
});

test('a link label carrying inline code keeps both marks on the nested span', function (): void {
    $document = jiraAdfConvert("Viz [odkaz s {{kódem}}|https://example.test/x].\n");
    $paragraph = jiraAdfChildren($document);
    $nodes = jiraAdfChildren($paragraph[0] ?? null);

    expect(jiraAdfMarkTypes($nodes[2] ?? null))->toBe(['code', 'link']);
    expect(jiraAdfLinkHref($nodes[2] ?? null))->toBe('https://example.test/x');
});

test('the JIRA publish helper never leaves an unformatted comment behind and forbids improvising', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $helper = (string) file_get_contents($packageDir . '/skills/code-review-jira/scripts/upsert-comment.sh');

    // A failed ADF update used to leave the created comment in place and exit 3, which is what
    // tempts a caller to improvise a raw plain-text `acli` write.
    expect($helper)->toContain('acli jira workitem comment delete --key "$KEY" --id "$TARGET_ID"');
    expect($helper)->toContain('do not fall back to a raw acli write — use the JIRA MCP server with an ADF payload');
    // A renamed envelope key in the create response must not abort the publish.
    expect($helper)->toContain('[.. | objects | .id? | select(type == "string" or type == "number")] | first');
    expect($helper)->toContain('if [[ ! "$TARGET_ID" =~ ^[0-9]+$ ]]; then');
});

test('the merge-readiness TL;DR is published through the helper that matches the source tracker', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $april = (string) file_get_contents($packageDir . '/agents/april.md');
    $skill = (string) file_get_contents($packageDir . '/commands/_shared/orchestration/verify-merge-readiness.inc');
    $rule = (string) file_get_contents($packageDir . '/rules/jira/general.md');

    foreach ([$april, $skill] as $document) {
        expect($document)->toContain(
            'skills/code-review-jira/scripts/upsert-comment.sh --create --merge-readiness <check arguments> -- <KEY|URL> - merge-readiness',
        );
        expect($document)->not->toContain('skills/code-review-jira/scripts/upsert-comment.sh <KEY|URL> -');
        expect($document)->toContain('pr-summary-jira.md');
        expect($document)->toContain('The only sanctioned');
    }

    // A JIRA source cleans its superseded duplicates through the JIRA helper, never a raw acli delete.
    foreach ([$april, $skill] as $document) {
        expect($document)->toContain(
            'skills/code-review-jira/scripts/delete-owned-comment.sh --merge-readiness <KEY|URL> <COMMENT_ID> <FINAL_TLDR_ID> <CURRENT_CR_ID>',
        );
        expect($document)->toContain('`acli jira workitem comment delete`');
        // The JIRA final check accepts every marked comment the manifest kept on purpose, so a
        // resolve-issue report, a tester report, or a link-back never turns the cleanup into Blocked.
        expect($document)->toContain('every manifested ID is gone, both protected IDs remain, and every other remaining marker-carrying comment');
        expect($document)->toContain('marker-carrying comment by the actor is one the manifest kept on purpose');
        expect($document)->toContain('(a code-review report, a `resolve-issue` or `tester-cookbook` report, a pull-request link-back,');
        expect($document)->toContain('a pull-request link-back, or an ambiguous comment).');
        expect($document)->toContain('A comment the manifest kept never makes the cleanup `Blocked`.');
        expect($document)->not->toContain('every remaining marker-carrying comment by the actor is a protected ID or');
    }

    expect($rule)->toContain('**Delete a comment only through `skills/code-review-jira/scripts/delete-owned-comment.sh`.**');
    expect($rule)->toContain('never from the `acli jira workitem comment list` body alone');

    expect($rule)->toContain('A helper that fails is never a licence to improvise.');
    expect($rule)->toContain('A GitHub-shaped instruction on a JIRA source is re-routed, never followed literally.');
});

test('april runs three publication checks before a JIRA comment counts as published (issue #118)', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $april = (string) file_get_contents($packageDir . '/agents/april.md');

    expect($april)->toContain('**On a JIRA target, three publication checks are yours and nobody else\'s.**');

    // 1. The banned-list walk, and the one thing it must not do instead of removing a hit.
    expect($april)->toContain('**Walk the body against the banned list before the write, and remove what you find.**');
    expect($april)->toContain('**Remove each hit — never annotate it**');
    expect($april)->toContain(
        'shorten the wording of `What changed and what it affects` first, never an `Acceptance criteria` or a `Review findings` bullet',
    );

    // 2. ADF publication.
    expect($april)->toContain('**Publish as ADF.**');
    expect($april)->toContain('skills/code-review-jira/scripts/upsert-comment.sh --summary --create');

    // 3. The structural read-back, and the verdict a flat body produces.
    expect($april)->toContain('**Read the comment back and confirm its structure, not only that it exists.**');
    expect($april)->toContain(
        'five `expand` nodes (criteria, findings, test scenarios, what changed, and the technical marker block that holds the marker)'
        . ' with status icons in the first three titles',
    );
    expect($april)->toContain('**A single `paragraph` of flat text means the conversion failed**');
    expect($april)->toContain('**publication failure, not a cosmetic one**');

    // The read the check needs is granted in april's own Bash boundary, and it stays a read.
    $boundary = installerDocsSection($april, '## Bash boundary');
    expect($boundary)->toContain('acli jira workitem view <KEY> --fields comment --json');
    expect($boundary)->toContain('never an `acli` write');
});

test('the reporting headline opens the Problem field on GitHub and Bugsnag and never reaches JIRA (issue #118)', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $april = (string) file_get_contents($packageDir . '/agents/april.md');
    $krang = krangContractText();

    expect($april)->not->toContain('the same position on every target, because every target renders the same structure');
    expect($april)->not->toContain('the **status sentence above `h2. Acceptance criteria`** — so the headline goes there');
    expect($april)->toContain('On **JIRA** the comment opens with the deploy verdict in one paragraph, with no byline');
    expect($krang)->not->toContain('the opening sentence of the `Problem` field is');
    expect($krang)->toContain('on JIRA it follows the four sections including the status-labelled test scenarios');
});

test('an expand block becomes a collapsed ADF expand node that keeps its content', function (): void {
    $document = jiraAdfConvert("Verdict.\n\n{expand:Findings from the code review}\nIntro line.\n\n* One finding.\n{expand}\n");
    $children = jiraAdfChildren($document);
    $expand = $children[1] ?? null;

    expect(array_column($children, 'type'))->toBe(['paragraph', 'expand'])
        ->and(is_array($expand) ? $expand['attrs'] : null)->toBe(['title' => 'Findings from the code review'])
        ->and(array_column(jiraAdfChildren($expand), 'type'))->toBe(['paragraph', 'bulletList'])
        ->and(json_encode($document, JSON_THROW_ON_ERROR))->not->toContain('{expand');
});

test(
    'an expand block never nests, never stays empty, and stays text without its closing line',
    function (string $source, array $types, string $text): void {
        $document = jiraAdfConvert($source);
    
        expect(array_column(jiraAdfChildren($document), 'type'))->toBe($types)
            ->and(json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))->toContain($text);
    },
)->with([
    'an empty block' => ["{expand:Empty}\n{expand}\n", ['expand'], '{"type":"paragraph"}'],
    'an inner opening line' => ["{expand:Outer}\n{expand:Inner}\n{expand}\n", ['expand'], '{expand:Inner}'],
    'no closing line' => ["{expand:Open}\ntext\n", ['paragraph', 'paragraph'], '{expand:Open}'],
]);

test('a JIRA account mention becomes an ADF mention node', function (): void {
    $document = jiraAdfConvert('Please confirm, [~accountid:5b10ac8d82e05b22cc7d4ef5].');
    $paragraph = jiraAdfChildren($document)[0] ?? null;
    $mention = jiraAdfChildren($paragraph)[1] ?? null;

    expect($mention)->toBe(['type' => 'mention', 'attrs' => ['id' => '5b10ac8d82e05b22cc7d4ef5']]);
});

test('the merge-preparation consolidation opens a JIRA comment with the deploy verdict paragraph', function (): void {
    $april = normalizedPackageSource('agents/april.md');
    $skill = normalizedPackageSource('commands/_shared/orchestration/verify-merge-readiness.inc');

    expect($april)->toContain('On a GitHub issue its first sentence is a TL;DR with the verified merge-readiness verdict.')
        ->and($april)->toContain(
            'On a JIRA ticket the comment opens with the deploy verdict paragraph, which names the exact blocker if present, '
                . 'states what was done, and confirms that nothing is merged or deployed.',
        )
        ->and($april)->not->toContain('Its first sentence is a TL;DR with the verified merge-readiness verdict.')
        ->and($skill)->toContain('the exact blocker in the deploy verdict');
});

test('the JIRA MCP fallback reads the stored comment back for the agent marker (#709)', function (): void {
    $rule = normalizedPackageSource('rules/jira/general.md');
    $summary = normalizedPackageSource('skills/pr-summary/SKILL.md');

    expect($rule)->toContain(
        'After the MCP write, read the comment back and require that marker line in its stored body, as the helper does after its own write.',
    )
        ->and($rule)->toContain('stop as blocked, name its ID, and leave its removal to a human')
        ->and($summary)->toContain('An ordinary summary uses acli.')
        ->and($summary)->toContain('use the bound public-API session of `skills/code-review-jira/scripts/jira_comment_api.py`.');
});

test('the deploy verdict never says that nothing is merged or deployed (issue #712)', function (): void {
    $packageDir = dirname(__DIR__, 2);
    $shape = (string) file_get_contents($packageDir . '/skills/pr-summary/references/jira-shape.md');
    $template = (string) file_get_contents($packageDir . '/skills/pr-summary/templates/pr-summary-jira.md');

    expect($shape)->toContain('It states these things, in this order:')
        ->and($shape)->toContain(
            'The initial report omits merge and deployment state. A bound repeated review follows the verified-state exception in the template.',
        )
        ->and($shape)->not->toContain('That nothing is merged or deployed.')
        ->and($shape)->not->toContain('Nothing is merged or deployed."')
        ->and($template)->toContain('For an initial review, omit the merge and deployment state.]')
        ->and($template)->toContain('when that state is verified.')
        ->and($template)->not->toContain('State whether the change has been merged or deployed.');
});
