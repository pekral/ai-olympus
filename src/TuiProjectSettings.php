<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

use stdClass;

final class TuiProjectSettings
{

    public static function show(TuiTerminal $terminal): void
    {
        [$width, $height] = $terminal->dimensions();
        $lines = explode("\n", wordwrap(self::content(), max(12, $width - 5), cut_long_words: true));
        $pages = array_chunk($lines, max(1, $height - 6));
        $page = 0;

        do {
            $terminal->clear();
            echo $terminal->accent('  Project settings'), '  ·  ', $page + 1, '/', count($pages), "\n";
            echo "  Local composer.json  /  extra.ai-olympus\n\n  ", implode("\n  ", $pages[$page]), "\n\n";
            echo count($pages) > 1 ? '  n/p Pages' : '', '  Enter / Esc Back > ';
            $key = $terminal->key();
            $page = match ($key) {
                'n', 'down' => min(count($pages) - 1, $page + 1),
                'p', 'up' => max(0, $page - 1),
                default => -1,
            };
        } while ($page >= 0);
    }

    private static function content(): string
    {
        if (!is_file('composer.json') || !is_readable('composer.json')) {
            return 'No readable composer.json in this directory.';
        }

        $project = json_decode((string) file_get_contents('composer.json'));

        if (!$project instanceof stdClass) {
            return 'Cannot read project settings. Check the JSON in composer.json.';
        }

        $extra = $project->extra ?? null;
        $settings = $extra instanceof stdClass ? ($extra->{'ai-olympus'} ?? null) : null;

        if (!$settings instanceof stdClass || (array) $settings === []) {
            return 'No project settings configured.';
        }

        return self::rows((array) $settings);
    }

    /**
     * @param array<mixed> $values
     */
    private static function rows(array $values, string $indent = '', bool $hidden = false): string
    {
        $rows = [];

        foreach ($values as $key => $value) {
            $label = $indent . (is_int($key) ? '–' : (string) json_encode($key, JSON_UNESCAPED_UNICODE));
            $private = $hidden || preg_match('/token|password|secret|credential|api[-_]?key/i', (string) $key) === 1;

            $group = is_array($value) || $value instanceof stdClass;

            if (!$private && $group && (array) $value !== []) {
                $rows[] = $label . "\n" . self::rows((array) $value, $indent . '  ', $key === 'env');

                continue;
            }

            $rows[] = $label . '  ' . self::value($value, $private);
        }

        return TuiTerminal::plain(implode("\n", $rows));
    }

    private static function value(mixed $value, bool $private): string
    {
        return $private ? '[hidden]' : (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

}
