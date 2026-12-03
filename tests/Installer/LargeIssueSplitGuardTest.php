<?php

declare(strict_types = 1);

test('large effort work requires an approved concrete split before issue creation', function (): void {
    $backlog = (string) file_get_contents(dirname(__DIR__, 2) . '/rules/compound-engineering/backlog.md');
    $workflow = (string) file_get_contents(dirname(__DIR__, 2) . '/commands/_shared/krang-workflow.inc');
    $resolver = (string) file_get_contents(dirname(__DIR__, 2) . '/skills/resolve-issue/SKILL.md');

    expect($backlog)->toContain('`effort: large`')
        ->and($backlog)->toContain('explicit approval before creating any issue')
        ->and($backlog)->toContain('Do not split `medium` work')
        ->and($workflow)->toContain('`@rules/compound-engineering/backlog.md` *Large-label delivery guard*')
        ->and($backlog)->toContain('trusted owner may explicitly override the split and retain one piece')
        ->and($resolver)->toContain('Await explicit owner approval before creating a split issue');
});
