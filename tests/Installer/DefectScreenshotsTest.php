<?php

declare(strict_types = 1);

use Symfony\Component\Process\Process;

function defectShotRead(string $relativePath): string
{
    return packageSource($relativePath);
}

test('the reference shows errors only, one screenshot per state, and two for a regression', function (): void {
    $reference = defectShotRead('skills/interactive-testing/references/defect-screenshots.md');

    expect($reference)->toContain('**Errors only.** A scenario that passed gets no screenshot and no line in a comment.')
        ->and($reference)->toContain('A regression has two screenshots of the same step: the default branch (`BASE`) first, then the change (`HEAD`).')
        ->and($reference)->toContain('**An API-only defect gets text only.**')
        ->and($reference)->toContain('A defect has one screenshot, taken on the step that fails, never on a page before or after it.');
});

test('the reference never lets a security or a withheld finding carry a screenshot', function (): void {
    $reference = defectShotRead('skills/interactive-testing/references/defect-screenshots.md');

    expect($reference)->toContain(
        '**A security finding never gets a screenshot.** Neither does a finding marked `do_not_file_publicly`, on GitHub and in JIRA alike.',
    );
});

test('the publication gate is an allow-list with five conditions and a text-only fallback', function (): void {
    $reference = defectShotRead('skills/interactive-testing/references/defect-screenshots.md');

    expect($reference)->toContain('an allow-list, never a deny-list')
        ->and($reference)->toContain('A condition that is unmet or cannot be verified leaves the finding text-only, and the handoff names the condition.')
        ->and($reference)->toContain('**The page shows no other person\'s personal data.**')
        ->and($reference)->toContain(
            'a name, an address, an order number, or any other value of a record this run did not create counts as personal data',
        );
});

test('an error or debug page is never captured, and the detection list is pinned', function (): void {
    $reference = defectShotRead('skills/interactive-testing/references/defect-screenshots.md');

    expect($reference)->toContain(
        'A framework error page (Ignition, Whoops, a Symfony or Django or Rails exception page) and a page with a debug toolbar '
        . '(`phpdebugbar`, `sf-toolbar`, `sf-wdt`, a debug panel) are never captured and never published.',
    )
        ->and($reference)->toContain('`Whoops`, `Ignition`, `Stack trace`, `Request headers`, `Environment`');
});

test('the capture is the whole visible page, marked and never cropped', function (): void {
    $reference = defectShotRead('skills/interactive-testing/references/defect-screenshots.md');

    expect($reference)->toContain('**The capture is the whole visible page.**')
        ->and($reference)->toContain('php <skills>/_shared/mark-defect.php');
});

test('the walkthrough keeps its own test values visible and withholds a crop containing credentials', function (): void {
    $reference = defectShotRead('skills/interactive-testing/references/defect-screenshots.md');

    expect($reference)->toContain('Capture without masks, overlays, or redaction.')
        ->and($reference)->toContain('If any secret is visible or any region cannot be inspected, leave the finding text-only.');
});

test('the baseline of a regression runs before the head migrations or in its own database', function (): void {
    $reference = defectShotRead('skills/interactive-testing/references/defect-screenshots.md');

    expect($reference)->toContain(
        '**Before the migrations of the head.** Take the base screenshot before the pending migrations of the head run against the local database.',
    )
        ->and($reference)->toContain('create a database for the base walk with the project\'s documented setup and drop it when the walk ends')
        ->and($reference)->toContain('A rollback and `migrate:fresh` stay forbidden.')
        ->and($reference)->toContain(
            '`default_branch` of a `base` row takes the name of the resolved default branch, and it matches `^[A-Za-z0-9._/-]{1,100}$`.',
        );
});

test('the upload happens only inside the publishing step', function (): void {
    $reference = defectShotRead('skills/interactive-testing/references/defect-screenshots.md');

    expect($reference)->toContain('**Upload happens only inside the publishing step.**')
        ->and($reference)->toContain('A quiet review round uploads nothing.')
        ->and($reference)->toContain('**A refused write is never a failed review.**');
});

test('the evidence does not expose any component of a private step URL', function (): void {
    $reference = defectShotRead('skills/interactive-testing/references/defect-screenshots.md');
    $raphael = defectShotRead('agents/raphael.md');

    expect($reference)->toContain('Do not include the source URL, its host, path, query or fragment.')
        ->and($raphael)->toContain('Name the step without copying its URL.');
});

test('raphael, april, and the interactive-testing skill point to the reference and stop saying GitHub has no image path', function (): void {
    $raphael = defectShotRead('agents/raphael.md');
    $april = defectShotRead('agents/april.md');
    $skill = defectShotRead('skills/interactive-testing/SKILL.md');

    expect($raphael)->toContain('@skills/interactive-testing/references/defect-screenshots.md')
        ->and($april)->toContain('@skills/interactive-testing/references/defect-screenshots.md')
        ->and($skill)->toContain('@skills/interactive-testing/references/defect-screenshots.md')
        ->and($raphael)->not->toContain('GitHub has no supported API for attaching an image')
        ->and($april)->not->toContain('GitHub has no supported API for attaching an image');
});

test(
    'the Bash boundaries of the publishing agents name the upload scripts as narrow exceptions, on both platforms',
    function (string $agent, array $scripts): void {
        $definition = defectShotRead('agents/' . $agent . '.md');
        $codex = defectShotRead('codex/agents/' . $agent . '.toml');
        $boundary = substr($definition, (int) strpos($definition, 'Bash is granted for one purpose'));

        foreach ($scripts as $script) {
            expect($boundary)->toContain($script)
                ->and($codex)->toContain($script);
        }
    },
)->with([
    'april' => ['april', ['upload-review-asset.sh']],
    'raphael' => ['raphael', ['ai-agent-policy local-step', 'screenshot-guard.sh']],
]);

test('the boundaries never let an agent run an upload script directly or for a security finding', function (): void {
    $april = defectShotRead('agents/april.md');
    $raphael = defectShotRead('agents/raphael.md');

    expect($april)->toContain('you never run it directly')
        ->and($april)->toContain('it never runs for a security finding, a finding marked `do_not_file_publicly`, or a quiet review round')
        ->and($raphael)->toContain('You never run an upload script: the publisher does.');
});

test('the JIRA publisher can attach a verified review screenshot without deletion', function (): void {
    $rule = defectShotRead('rules/compound-engineering/orchestration.md');
    expect($rule)->toContain('GitHub Contents API only: no `git push`, no hook, no force');
    expect($rule)->not->toContain('Attach the masked screenshot of a reproduced defect to the JIRA work item');
    expect(defectShotRead('rules/jira/general.md'))->toContain(
        'can upload the verified marked page as a work-item attachment. It never deletes attachments.',
    );
});

test('the GitHub review template and the wrapper contract describe the one allowed image', function (): void {
    expect(defectShotRead('skills/code-review-github/templates/review-body.md'))->toContain(
        'The one image is the screenshot that the wrapper writes itself',
    )
        ->and(defectShotRead('skills/code-review-github/references/cr-wrapper-contract.md'))->toContain(
            'A quiet round and a round that does not publish pass no `--screenshots`.',
        );
});

test('local step labels omit all private URL components and reject invalid input', function (): void {
    $label = new Process([getenv('HOME') . '/.local/bin/ai-agent-policy', 'local-step']);
    $label->setInput("https://user:pw@private.example/secret?%74oken=value#private\n");
    $label->mustRun();
    expect($label->getOutput())->toBe("Local UI step\n")
        ->and($label->getErrorOutput())->toBe('');

    $label->setInput("file:///private/example\n");
    $label->run();
    expect($label->getExitCode())->toBe(1)
        ->and($label->getOutput())->toBe('');
});

test('the self-tests of the new scripts run in the shell self-test command', function (): void {
    /** @var array{scripts: array{'shell-self-tests': list<string>}} $package */
    $package = json_decode(defectShotRead('composer.json'), associative: true, flags: JSON_THROW_ON_ERROR);
    $composer = implode("\n", $package['scripts']['shell-self-tests']);

    expect($composer)->toContain('skills/_shared/screenshot-guard.sh')
        ->and($composer)->toContain('skills/code-review-github/scripts/upload-review-asset.sh')
        ->and($composer)->not->toContain('skills/code-review-jira/scripts/upload-attachment.sh');
});

test('the reference pins the caption of a screenshot, its languages, and the BASE-first order', function (): void {
    $reference = defectShotRead('skills/interactive-testing/references/defect-screenshots.md');

    expect($reference)->toContain('Every screenshot has a bold caption directly above the image. The same text is the alternative text of the image.')
        ->and($reference)->toContain(
            '| The default branch of a regression (first) | `Před změnou (BASE) – <state>.` | `Before the change (BASE) – <state>.` |',
        )
        ->and($reference)->toContain('| The change of a regression (second) | `Po změně (HEAD) – <state>.` | `After the change (HEAD) – <state>.` |')
        ->and($reference)->toContain('| A defect of the change alone | `HEAD – <state>.` | `HEAD – <state>.` |')
        ->and($reference)->toContain('The BASE image always comes first.')
        ->and($reference)->toContain('`observed` is in the language of the tracker comment')
        ->and($reference)->toContain('`observed_review` is in the language of the GitHub review.');
});

test('the reference pins the area and versions parenthesis and its text-only fallback', function (): void {
    $reference = defectShotRead('skills/interactive-testing/references/defect-screenshots.md');

    expect($reference)->toContain('`(Odeslání zásilky · BASE → HEAD)` for a regression and `(Dodací list · HEAD)` for a defect of the change alone')
        ->and($reference)->toContain('It has 1 to 60 characters, no `·`, no `(` and no `)`')
        ->and($reference)->toContain('**A missing or mismatched parenthesis leaves the finding text-only.**');
});

test('the agents, the JIRA shape, the template, and the wrapper contract carry the caption and the parenthesis rules', function (): void {
    $shape = defectShotRead('skills/pr-summary/references/jira-shape.md');
    $template = defectShotRead('skills/pr-summary/templates/pr-summary-jira.md');
    $contract = defectShotRead('skills/code-review-github/references/cr-wrapper-contract.md');

    expect($shape)->toContain(
        '`*(bug):* (Odeslání zásilky · BASE → HEAD) …` for a regression, `*(bug):* (Dodací list · HEAD) …` for a defect of the change alone',
    )
        ->and($shape)->toContain('Every image has a bold caption directly above it, equal to its alternative text')
        ->and($shape)->not->toContain('bold captions for the actual default branch and this change')
        ->and($template)->toContain('`*(bug):* (Dodací list · HEAD) …`')
        ->and($contract)->toContain('Add `--language cs` when the review is Czech')
        ->and($contract)->toContain('`(<area> · HEAD)` or `(<area> · BASE → HEAD)`')
        ->and(defectShotRead('agents/raphael.md'))->toContain('the two state sentences `observed` and `observed_review`')
        ->and(defectShotRead('agents/april.md'))->toContain('`(<area> · HEAD)` or `(<area> · BASE → HEAD)`')
        ->and(defectShotRead('agents/leonardo.md'))->toContain(
            '`(<area> · HEAD)` for a defect of the change alone and `(<area> · BASE → HEAD)` for a regression',
        );
});

test('no publisher or instruction keeps the retired screenshot labels', function (string $path): void {
    $content = defectShotRead($path);

    expect($content)->not->toContain('Default branch (master)')
        ->and($content)->not->toContain('"This change"')
        ->and($content)->not->toContain('`This change`')
        ->and($content)->not->toContain('Výchozí větev')
        ->and($content)->not->toContain('Tato změna');
})->with([
    'skills/_shared/screenshot-guard.sh',
    'commands/_shared/code-review-github/post-inline-review.sh',
    'skills/code-review-jira/scripts/jira_comment_api.py',
    'skills/code-review-jira/scripts/jira_review_selection.py',
    'skills/interactive-testing/references/defect-screenshots.md',
    'skills/pr-summary/references/jira-shape.md',
]);
