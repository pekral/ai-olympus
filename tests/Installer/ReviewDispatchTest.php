<?php

declare(strict_types = 1);

use Symfony\Component\Process\Process;

function reviewDispatch(?array $paths, bool $interactiveOff = false): array
{
    $arguments = ['bash', dirname(__DIR__, 2) . '/commands/_shared/review-dispatch.sh', '--files', $paths === null ? __FILE__ . '/missing' : '-'];

    if ($interactiveOff) {
        $arguments[] = '--interactive-testing-off';
    }

    $process = new Process($arguments);

    if ($paths !== null) {
        $process->setInput(implode("\n", $paths));
    }

    $process->mustRun();

    return array_reduce(explode("\n", trim($process->getOutput())), static function (array $carry, string $line): array {
        [$key, $value] = explode('=', $line, 2);
        $carry[$key] = $value;

        return $carry;
    }, []);
}

test('review dispatch skips optional views for known non-product paths', function (): void {
    expect(reviewDispatch(['commands/_shared/krang-workflow.inc']))->toMatchArray([
        'casey' => 'skip', 'raphael' => 'skip',
        'round-views' => 'bebop rocksteady baxter splinter',
        'casey-reason' => 'no database path in complete known-non-database file list',
        'raphael-reason' => 'no user-visible path in complete known-non-UI file list',
    ]);
});

test('review dispatch selects database and user-visible paths and fails open', function (): void {
    $mandatory = 'bebop rocksteady baxter splinter';
    expect(reviewDispatch(['database/migrations/2026_01_01_create_items.php']))->toMatchArray(
        ['casey' => 'run', 'raphael' => 'skip', 'round-views' => $mandatory . ' casey'],
    )
        ->and(reviewDispatch(['resources/views/items/index.blade.php']))->toMatchArray(
            ['casey' => 'skip', 'raphael' => 'run', 'round-views' => $mandatory . ' raphael'],
        )
        ->and(reviewDispatch(['src/NewArea.php']))->toMatchArray(['casey' => 'run', 'raphael' => 'run', 'round-views' => $mandatory . ' casey raphael'])
        ->and(reviewDispatch([])['round-views'])->toBe($mandatory . ' casey raphael')
        ->and(reviewDispatch(paths: null)['round-views'])->toBe($mandatory . ' casey raphael')
        ->and(reviewDispatch(['src/NewArea.php'], interactiveOff: true))->toMatchArray([
            'casey' => 'run', 'raphael' => 'skip', 'round-views' => $mandatory . ' casey',
            'raphael-reason' => 'interactive testing switched off for this project',
        ]);
});
