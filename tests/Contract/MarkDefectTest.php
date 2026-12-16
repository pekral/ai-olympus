<?php

declare(strict_types = 1);

use Symfony\Component\Process\Process;

function markDefectRun(string $capture, string $output, string $box, string $label): Process
{
    $process = new Process([PHP_BINARY, dirname(__DIR__, 2) . '/skills/_shared/mark-defect.php', $capture, $output, $box, $label]);
    $process->run();

    return $process;
}

function markDefectPath(string $name): string
{
    return sys_get_temp_dir() . '/mark-defect-' . bin2hex(random_bytes(6)) . '-' . $name;
}

test('a whole-page JPEG capture becomes a marked PNG with a frame, an arrow and a Czech label', function (): void {
    $capture = markDefectPath('source.jpg');
    $output = markDefectPath('marked.png');
    $image = imagecreatetruecolor(900, 600);
    imagefill($image, 0, 0, 0xffffff);
    imagejpeg($image, $capture, 90);

    $process = markDefectRun($capture, $output, '600,60,200,50', 'Chyba: upozornění je prázdné, vidět je jen ikona a datum.');

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and($process->getOutput())->toContain('marked 900x600 box 600,60,200,50');
    $marked = imagecreatefrompng($output);

    if ($marked === false) {
        throw new RuntimeException('The marked file is not a readable PNG.');
    }

    expect(imagesx($marked))->toBe(900)
        ->and(imagesy($marked))->toBe(600)
        ->and(imagecolorat($marked, 598, 85) >> 16 & 0xff)->toBeGreaterThan(200)
        ->and(imagecolorat($marked, 700, 85))->toBeGreaterThan(0xf0f0f0)
        ->and(imagecolorat($marked, 50, 300))->toBeGreaterThan(0xf0f0f0);
    unlink($capture);
    unlink($output);
});

test('a box outside the capture is refused with its reason', function (): void {
    $capture = markDefectPath('small.png');
    $output = markDefectPath('refused.png');
    imagepng(imagecreatetruecolor(200, 100), $capture);

    $process = markDefectRun($capture, $output, '150,50,100,40', 'Chyba.');

    expect($process->getExitCode())->toBe(1)
        ->and($process->getErrorOutput())->toContain('the box lies outside the 200x100 capture')
        ->and(is_file($output))->toBeFalse();
    unlink($capture);
});

test('a capture above the publication limit is scaled down with its box', function (): void {
    $capture = markDefectPath('large.png');
    $output = markDefectPath('scaled.png');
    $image = imagecreatetruecolor(2_880, 1_800);
    imagefill($image, 0, 0, 0xffffff);
    imagepng($image, $capture);

    $process = markDefectRun($capture, $output, '2000,100,400,100', 'Chyba: prázdný řádek.');
    $marked = imagecreatefrompng($output);

    if ($marked === false) {
        throw new RuntimeException('The scaled file is not a readable PNG.');
    }

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput())
        ->and(imagesx($marked) * imagesy($marked))->toBeLessThanOrEqual(4_194_304);
    unlink($capture);
    unlink($output);
});
