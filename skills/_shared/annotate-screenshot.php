<?php

declare(strict_types=1);

/** @return array{int, int} */
function annotationPoint(mixed $value, GdImage $image): array
{
    if (!is_array($value) || array_keys($value) !== [0, 1]
        || !is_int($value[0]) || !is_int($value[1]) || $value[0] < 0 || $value[1] < 0
        || $value[0] >= imagesx($image) || $value[1] >= imagesy($image)) {
        throw new RuntimeException('Invalid arrow coordinates.');
    }

    return [$value[0], $value[1]];
}

/** @return list<string> */
function annotationLabel(mixed $value): array
{
    if ($value === '') {
        return [];
    }

    if (!is_string($value) || mb_strlen($value) > 96 || preg_match('/[\p{C}\p{Zl}\p{Zp}]/u', $value) !== 0) {
        throw new RuntimeException('Invalid arrow label.');
    }

    $sentences = preg_split('/(?<=[.!?])\s+/u', trim($value));
    if ($sentences === false || count($sentences) > 2 || max(array_map(mb_strlen(...), $sentences)) > 56) {
        throw new RuntimeException('Use at most two short sentences.');
    }

    return $sentences;
}

/** @param array{int, int} $tail @param array{int, int} $tip */
function annotationArrow(GdImage $image, array $tail, array $tip, int $accent, int $white): void
{
    [$x, $y] = $tip;
    $distance = hypot($x - $tail[0], $y - $tail[1]);
    if ($distance < 20) {
        throw new RuntimeException('Arrow needs separate tail and tip points.');
    }

    $dx = ($x - $tail[0]) / $distance;
    $dy = ($y - $tail[1]) / $distance;
    foreach ([[7, $white], [3, $accent]] as [$width, $color]) {
        imagesetthickness($image, $width);
        imageline($image, $tail[0], $tail[1], $x, $y, $color);
    }

    $headX = $x - 16 * $dx;
    $headY = $y - 16 * $dy;
    $triangle = [$x, $y, (int) round($headX + 7 * $dy), (int) round($headY - 7 * $dx),
        (int) round($headX - 7 * $dy), (int) round($headY + 7 * $dx)];
    imagefilledpolygon($image, $triangle, $accent);
}

/** @param array{int, int} $tail @param list<string> $lines */
function annotationCaption(GdImage $image, array $tail, array $lines, int $white, int $ink): void
{
    if ($lines === []) {
        return;
    }

    $fonts = ['/System/Library/Fonts/Supplemental/Arial.ttf', '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf'];
    $fonts = array_values(array_filter($fonts, is_file(...)));
    $font = $fonts[0] ?? null;
    if ($font === null && preg_match('/[^\x20-\x7e]/', implode('', $lines)) === 1) {
        throw new RuntimeException('A Unicode font is required for this label.');
    }

    $width = 0;
    foreach ($lines as $line) {
        $box = $font === null ? false : imagettfbbox(11, 0, $font, $line);
        $width = max($width, $box === false ? strlen($line) * imagefontwidth(3) : $box[2] - $box[0]);
    }

    $height = count($lines) * 19 + 10;
    if ($width + 12 > imagesx($image) || $height > imagesy($image)) {
        throw new RuntimeException('Arrow label does not fit on this screenshot.');
    }

    $left = min($tail[0], imagesx($image) - $width - 13);
    $top = max(0, $tail[1] - $height);
    imagefilledrectangle($image, $left, $top, $left + $width + 12, $top + $height - 1, $white);
    foreach ($lines as $index => $line) {
        $lineTop = $top + $index * 19;
        if ($font === null) {
            imagestring($image, 3, $left + 6, $lineTop + 4, $line, $ink);
        } else {
            imagettftext($image, 11, 0, $left + 6, $lineTop + 17, $ink, $font, $line);
        }
    }
}

try {
    $png = stream_get_contents(STDIN, 2_097_153);
    $sha = $argv[1] ?? '';
    $spec = json_decode($argv[2] ?? '', true, 8, JSON_THROW_ON_ERROR);
    $previewSha = $argv[3] ?? null;
    if (($argc !== 3 && $argc !== 4) || $png === false || strlen($png) > 2_097_152 || !preg_match('/^[0-9a-f]{64}$/D', $sha)
        || !hash_equals($sha, hash('sha256', $png)) || !is_array($spec) || !array_is_list($spec) || count($spec) < 1 || count($spec) > 6) {
        throw new RuntimeException('Expected an approved PNG and a short list of arrows.');
    }

    $size = getimagesizefromstring($png);
    if ($size === false || $size[2] !== IMAGETYPE_PNG || $size[0] * $size[1] > 4_000_000) {
        throw new RuntimeException('Expected a bounded PNG.');
    }

    $image = imagecreatefromstring($png);
    if ($image === false) {
        throw new RuntimeException('PNG could not be decoded.');
    }

    $accent = (int) imagecolorallocate($image, 185, 26, 43);
    $white = (int) imagecolorallocate($image, 255, 255, 255);
    $ink = (int) imagecolorallocate($image, 41, 46, 51);
    foreach ($spec as $annotation) {
        if (!is_array($annotation) || array_diff(array_keys($annotation), ['tail', 'tip', 'label']) !== []) {
            throw new RuntimeException('Unknown arrow field.');
        }

        $tail = annotationPoint($annotation['tail'] ?? null, $image);
        $tip = annotationPoint($annotation['tip'] ?? null, $image);
        $label = annotationLabel($annotation['label'] ?? '');
        annotationArrow($image, $tail, $tip, $accent, $white);
        annotationCaption($image, $tail, $label, $white, $ink);
    }

    if ($previewSha === null) {
        imagepng($image);
    } else {
        ob_start();
        imagepng($image);
        $preview = (string) ob_get_clean();
        if (strlen($preview) > 2_097_152 || !hash_equals(hash('sha256', $preview), $previewSha)) {
            throw new RuntimeException('The rendered preview differs from the approved copy.');
        }

        fwrite(STDOUT, $preview);
    }
} catch (Throwable) {
    fwrite(STDERR, "screenshot annotation refused\n");
    exit(3);
}
