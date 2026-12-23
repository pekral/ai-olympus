<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

use GdImage;

final class TuiAvatar
{

    public static function render(string $agent): string
    {
        $name = strtolower(basename($agent));
        $path = __DIR__ . "/../assets/agents/thumbnails/$name.png";

        if (preg_match('/^[a-z]+$/D', $name) !== 1 || !is_file($path) || !function_exists('imagecreatefrompng')) {
            return '';
        }

        $image = imagecreatefrompng($path);
        $icon = $image === false ? false : imagescale($image, 12, 12, IMG_BICUBIC);

        return $icon === false ? '' : self::rows($icon);
    }

    private static function rows(GdImage $icon): string
    {
        $avatar = '';

        for ($y = 0; $y < 12; $y += 2) {
            $avatar .= '  ';

            for ($x = 0; $x < 12; $x++) {
                $top = self::rgb((int) imagecolorat($icon, $x, $y));
                $bottom = self::rgb((int) imagecolorat($icon, $x, $y + 1));
                $avatar .= "\e[38;2;$top;48;2;{$bottom}m▀";
            }

            $avatar .= "\e[0m\n";
        }

        return $avatar;
    }

    private static function rgb(int $pixel): string
    {
        return sprintf('%d;%d;%d', ($pixel >> 16) & 255, ($pixel >> 8) & 255, $pixel & 255);
    }

}
