<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

final class TuiModels
{

    /**
     * @return array<string, list<string>>
     */
    public static function discover(TuiProvider $provider, bool $canStart): array
    {
        $claude = $provider === TuiProvider::Claude;
        $models = self::models(self::probe($claude, $canStart), $claude);
        $catalog = [];

        $rows = is_array($models) ? $models : [];

        foreach ($rows as $model) {
            if (!is_array($model)) {
                continue;
            }

            $id = self::identifier($model, $claude);

            if ($id !== null) {
                $catalog[$id] = self::efforts($model, $claude);
            }
        }

        return $catalog;
    }

    private static function models(string $output, bool $claude): mixed
    {
        if (!$claude) {
            return self::field(json_decode($output, associative: true), 'models');
        }

        foreach (explode("\n", $output) as $line) {
            $response = json_decode($line, associative: true);

            if (self::field($response, 'type') === 'control_response') {
                return self::field($response, 'response', 'response', 'models');
            }
        }

        return [];
    }

    /**
     * @param array<mixed> $model
     */
    private static function identifier(array $model, bool $claude): ?string
    {
        if (!$claude && ($model['visibility'] ?? 'list') !== 'list') {
            return null;
        }

        $id = $claude ? ($model['resolvedModel'] ?? $model['value'] ?? null) : ($model['slug'] ?? null);

        if (!is_string($id) || is_numeric($id) || $id === 'default' || preg_match('/^[a-z0-9][a-z0-9._:\/\[\]-]*$/iD', $id) !== 1) {
            return null;
        }

        return $id;
    }

    /**
     * @param array<mixed> $model
     * @return list<string>
     */
    private static function efforts(array $model, bool $claude): array
    {
        $levels = $model[$claude ? 'supportedEffortLevels' : 'supported_reasoning_levels'] ?? [];
        $efforts = [];

        if (($model['supportsEffort'] ?? true) === false) {
            return [];
        }

        $rows = is_array($levels) ? $levels : [];

        foreach ($rows as $level) {
            $effort = self::level($level);

            if (is_string($effort) && preg_match('/^[a-z0-9_-]+$/iD', $effort) === 1) {
                $efforts[] = $effort;
            }
        }

        return $efforts;
    }

    private static function probe(bool $claude, bool $canStart): string
    {
        $command = $claude
            ? [
                'claude', '--print', '--verbose', '--input-format', 'stream-json',
                '--output-format', 'stream-json', '--no-session-persistence', '--safe-mode',
            ]
            : ['codex', 'debug', 'models'];
        $process = false;
        $pipes = [];

        if ($canStart) {
            set_error_handler(static fn (): bool => true);

            try {
                $process = proc_open(
                    $command,
                    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w']],
                    $pipes,
                );
            } finally {
                restore_error_handler();
            }
        }

        if (!is_resource($process)) {
            return '';
        }

        if ($claude) {
            fwrite($pipes[0], '{"type":"control_request","request_id":"catalog","request":{"subtype":"initialize"}}' . PHP_EOL);
        }

        fclose($pipes[0]);
        $output = self::readOutput($pipes[1], $process);
        fclose($pipes[1]);

        if (proc_get_status($process)['running']) {
            proc_terminate($process, 9);
        }

        proc_close($process);

        return $output;
    }

    /**
     * @param resource $stream
     * @param resource $process
     */
    private static function readOutput($stream, $process): string
    {
        stream_set_blocking($stream, enable: false);
        $output = '';
        $deadline = microtime(as_float: true) + 6;

        while (microtime(as_float: true) < $deadline && !feof($stream)) {
            $output .= stream_get_contents($stream);

            if (!proc_get_status($process)['running']) {
                $output .= stream_get_contents($stream);

                break;
            }

            usleep(20_000);
        }

        return $output;
    }

    private static function level(mixed $level): mixed
    {
        return is_array($level) ? ($level['effort'] ?? null) : $level;
    }

    private static function field(mixed $value, string ...$keys): mixed
    {
        foreach ($keys as $key) {
            if (!is_array($value)) {
                return null;
            }

            $value = $value[$key] ?? null;
        }

        return $value;
    }

}
