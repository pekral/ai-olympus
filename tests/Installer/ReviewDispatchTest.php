<?php

declare(strict_types = 1);

test('the review workflow loads the packaged optional-view selector and passes its round views to the barrier', function (): void {
    $project = dirname(__DIR__, 2);
    $workflow = (string) file_get_contents($project . '/commands/_shared/krang-workflow.inc');
    expect(is_file($project . '/commands/_shared/review-dispatch.sh'))->toBeTrue()
        ->and($workflow)->toContain('<commands>/_shared/review-dispatch.sh --files -')
        ->and($workflow)->toContain('round-views')
        ->and($workflow)->toContain('reviewer dispatch:');
});
