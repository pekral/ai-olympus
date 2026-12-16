<?php

declare(strict_types = 1);

use Symfony\Component\Process\Process;

/**
 * @return array<int, string|\Symfony\Component\Process\Process>
 */
function markDefect(string $capture, string $box, string $label): array
{
    $output = sys_get_temp_dir() . '/mark-defect-' . bin2hex(random_bytes(6)) . '.png';
    $process = new Process([PHP_BINARY, dirname(__DIR__, 2) . '/skills/_shared/mark-defect.php', $capture, $output, $box, $label]);
    $process->run();

    return [$process, $output];
}

test('a whole-page JPEG capture becomes a marked PNG with a frame, an arrow and a Czech label', function (): void {
    $capture = sys_get_temp_dir() . '/mark-defect-source.jpg';
    $image = imagecreatetruecolor(900, 600);
    imagefill($image, 0, 0, 0xffffff);
    imagejpeg($image, $capture, 90);

    [$process, $output] = markDefect($capture, '600,60,200,50', 'Chyba: upozornění je prázdné, vidět je jen ikona a datum.');

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($process->getOutput())->toContain('marked 900x600 box 600,60,200,50');
    $marked = imagecreatefrompng($output);
    expect($marked)->not->toBeFalse()
        ->and(imagesx($marked))->toBe(900)
        ->and(imagesy($marked))->toBe(600)
        ->and(imagecolorat($marked, 598, 85) >> 16 & 0xff)->toBeGreaterThan(200)
        ->and(imagecolorat($marked, 700, 85))->toBeGreaterThan(0xf0f0f0)
        ->and(imagecolorat($marked, 50, 300))->toBeGreaterThan(0xf0f0f0);
    unlink($capture);
    unlink($output);
});

test('a box outside the capture is refused with its reason', function (): void {
    $capture = sys_get_temp_dir() . '/mark-defect-small.png';
    $image = imagecreatetruecolor(200, 100);
    imagepng($image, $capture);

    [$process, $output] = markDefect($capture, '150,50,100,40', 'Chyba.');

    expect($process->getExitCode())->toBe(1)
        ->and($process->getErrorOutput())->toContain('the box lies outside the 200x100 capture')
        ->and(is_file($output))->toBeFalse();
    unlink($capture);
});

test('a capture above the publication limit is scaled down with its box', function (): void {
    $capture = sys_get_temp_dir() . '/mark-defect-large.png';
    $image = imagecreatetruecolor(2880, 1800);
    imagefill($image, 0, 0, 0xffffff);
    imagepng($image, $capture);

    [$process, $output] = markDefect($capture, '2000,100,400,100', 'Chyba: prázdný řádek.');

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput());
    [$width, $height] = getimagesize($output);
    expect($width * $height)->toBeLessThanOrEqual(4_194_304);
    unlink($capture);
    unlink($output);
});
