<?php

declare(strict_types = 1);

use Symfony\Component\Process\Process;

test('a display copy adds an arrow while the approved screenshot stays unchanged', function (): void {
    $script = dirname(__DIR__, 2) . '/skills/_shared/annotate-screenshot.php';
    $image = imagecreatetruecolor(320, 180);
    imagefill($image, 0, 0, 0xffffff);
    ob_start();
    imagepng($image);
    $original = (string) ob_get_clean();
    $annotations = json_encode([
        ['tail' => [80, 40], 'tip' => [220, 110], 'label' => 'The banner is still visible.'],
    ], JSON_THROW_ON_ERROR);
    $process = new Process([PHP_BINARY, $script, hash('sha256', $original), $annotations]);
    $process->setInput($original)->run();

    expect($process->getExitCode())->toBe(0);
    $annotated = imagecreatefromstring($process->getOutput());

    if ($annotated === false) {
        throw new RuntimeException('The renderer did not return a readable PNG.');
    }

    expect(imagecolorat($image, 220, 110))->toBe(0xffffff)
        ->and(imagecolorat($annotated, 220, 110))->not->toBe(0xffffff)
        ->and($process->getOutput())->not->toBe($original);

    $preview = $process->getOutput();
    $bound = new Process([PHP_BINARY, $script, hash('sha256', $original), $annotations, hash('sha256', $preview)]);
    $bound->setInput($original)->mustRun();

    $changed = new Process([PHP_BINARY, $script, hash('sha256', $original), $annotations, hash('sha256', $original)]);
    $changed->setInput($original)->run();

    expect($bound->getOutput())->toBe($preview)
        ->and($changed->getExitCode())->toBe(3)
        ->and($changed->getOutput())->toBe('');
});

test('the annotation renderer rejects an unverified screenshot and more than two caption sentences', function (): void {
    $script = dirname(__DIR__, 2) . '/skills/_shared/annotate-screenshot.php';
    $image = imagecreatetruecolor(320, 180);
    ob_start();
    imagepng($image);
    $original = (string) ob_get_clean();
    $annotations = json_encode([
        ['tail' => [80, 40], 'tip' => [220, 110], 'label' => 'First. Second. Third.'],
    ], JSON_THROW_ON_ERROR);
    $process = new Process([PHP_BINARY, $script, hash('sha256', $original), $annotations]);
    $process->setInput($original)->run();

    expect($process->getExitCode())->toBe(3)->and($process->getOutput())->toBe('');

    $process = new Process([PHP_BINARY, $script, str_repeat('a', 64), '[]']);
    $process->setInput($original)->run();
    expect($process->getExitCode())->toBe(3)->and($process->getOutput())->toBe('');
});
