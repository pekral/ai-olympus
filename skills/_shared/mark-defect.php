<?php

declare(strict_types=1);

/**
 * Usage: php mark-defect.php <capture.png|jpg> <out.png> <x,y,width,height> <label>
 */

const MAX_PIXELS = 4_194_304;
const MAX_SIDE = 4_096;
const MAX_BYTES = 2_097_152;
const FONTS = ['/System/Library/Fonts/Supplemental/Arial Bold.ttf', '/System/Library/Fonts/Supplemental/Arial.ttf',
    '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf', '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf'];

function fail(string $reason): never
{
    fwrite(STDERR, "mark-defect: $reason\n");
    exit(1);
}

/**
 * @return list<string>
 */
function wrapLabel(string $font, int $size, string $text, int $maxWidth): array
{
    $lines = [];
    $current = '';
    foreach (preg_split('/\s+/u', trim($text)) ?: [] as $word) {
        $candidate = trim($current . ' ' . $word);
        $box = imagettfbbox($size, 0, $font, $candidate);
        if ($box !== false && $box[2] - $box[0] > $maxWidth && $current !== '') {
            $lines[] = $current;
            $current = $word;
        } else {
            $current = $candidate;
        }
    }
    $lines[] = $current;

    return $lines;
}

function mark(string $input, string $output, string $boxSpec, string $label): void
{
    if (!extension_loaded('gd')) {
        fail('PHP GD is required');
    }
    if (preg_match('/^(\d+),(\d+),(\d+),(\d+)$/', $boxSpec, $match) !== 1) {
        fail('the box must be x,y,width,height in image pixels');
    }
    [$x, $y, $w, $h] = array_map(intval(...), array_slice($match, 1));
    $label = trim($label);
    if ($label === '' || mb_strlen($label) > 200) {
        fail('the label must hold 1 to 200 characters');
    }
    $font = array_values(array_filter(FONTS, is_file(...)))[0] ?? fail('no Unicode TrueType font found');
    $bytes = @file_get_contents($input);
    $source = is_string($bytes) ? @imagecreatefromstring($bytes) : false;
    if ($source === false) {
        fail('the capture is not a readable PNG or JPEG');
    }
    $width = imagesx($source);
    $height = imagesy($source);
    if ($w < 1 || $h < 1 || $x + $w > $width || $y + $h > $height) {
        fail("the box lies outside the {$width}x{$height} capture");
    }
    $scale = min(1.0, sqrt(MAX_PIXELS / ($width * $height)), MAX_SIDE / max($width, $height));
    $width = (int) floor($width * $scale);
    $height = (int) floor($height * $scale);
    [$x, $y, $w, $h] = array_map(static fn (int $v): int => (int) round($v * $scale), [$x, $y, $w, $h]);
    $image = imagecreatetruecolor($width, $height);
    imagecopyresampled($image, $source, 0, 0, 0, 0, $width, $height, imagesx($source), imagesy($source));

    $red = imagecolorallocate($image, 220, 20, 20);
    $white = imagecolorallocate($image, 255, 255, 255);
    imagesetthickness($image, 4);
    imagerectangle($image, max(0, $x - 4), max(0, $y - 4), min($width - 1, $x + $w + 4), min($height - 1, $y + $h + 4), $red);

    $size = 15;
    $pad = 12;
    $lineHeight = 24;
    $textWidth = min(330, $width - 2 * $pad - 8);
    $lines = wrapLabel($font, $size, $label, $textWidth);
    $labelWidth = $textWidth + 2 * $pad;
    $labelHeight = count($lines) * $lineHeight + 2 * $pad - 4;
    $left = $x - 80 - $labelWidth >= 0 ? $x - 80 - $labelWidth : min($width - $labelWidth - 1, $x + $w + 80);
    $left = max(0, $left);
    $top = min(max(0, $y + $h + 40), $height - $labelHeight - 1);
    if ($left < $x + $w + 8 && $left + $labelWidth > $x - 8 && $top < $y + $h + 8 && $top + $labelHeight > $y - 8) {
        $top = $y - 40 - $labelHeight >= 0 ? $y - 40 - $labelHeight : $top;
    }
    imagefilledrectangle($image, $left, $top, $left + $labelWidth, $top + $labelHeight, $red);
    foreach ($lines as $index => $line) {
        imagettftext($image, $size, 0, $left + $pad, $top + $pad + 16 + $index * $lineHeight, $white, $font, $line);
    }

    $startX = $left + $labelWidth < $x ? $left + $labelWidth : $left;
    $startY = $top + 10;
    $endX = $startX <= $x ? $x - 8 : $x + $w + 8;
    $endY = $y + intdiv($h, 2);
    imageline($image, $startX, $startY, $endX, $endY, $red);
    $angle = atan2($endY - $startY, $endX - $startX);
    imagefilledpolygon($image, [$endX, $endY,
        (int) round($endX - 18 * cos($angle - 0.45)), (int) round($endY - 18 * sin($angle - 0.45)),
        (int) round($endX - 18 * cos($angle + 0.45)), (int) round($endY - 18 * sin($angle + 0.45))], $red);

    ob_start();
    imagepng($image, null, 9);
    $png = (string) ob_get_clean();
    if (strlen($png) > MAX_BYTES) {
        fail('the marked PNG is larger than 2 MiB');
    }
    if (file_put_contents($output, $png) !== strlen($png)) {
        fail('the marked PNG could not be written');
    }
    fwrite(STDOUT, "marked {$width}x{$height} box {$x},{$y},{$w},{$h}\n");
}

if (count($argv) !== 5) {
    fail('usage: mark-defect.php <capture.png|jpg> <out.png> <x,y,width,height> <label>');
}
mark($argv[1], $argv[2], $argv[3], $argv[4]);
