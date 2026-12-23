<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

final class TuiModels
{

    /**
     * @return array<string, list<string>>
     */
    public static function discover(TuiProvider $provider): array
    {
        $claude = $provider === TuiProvider::Claude;
        $output = self::probe($claude);
        $models = $claude ? [] : (json_decode($output, associative: true)['models'] ?? []);

        if ($claude) {
            foreach (explode("\n", $output) as $line) {
                $response = json_decode($line, associative: true);

                if (($response['type'] ?? '') === 'control_response') {
                    $models = $response['response']['response']['models'] ?? [];

                    break;
                }
            }
        }

        $catalog = [];

        foreach (is_array($models) ? $models : [] as $model) {
            if (!is_array($model) || (!$claude && ($model['visibility'] ?? 'list') !== 'list')) {
                continue;
            }

            $id = $claude ? ($model['resolvedModel'] ?? $model['value'] ?? null) : ($model['slug'] ?? null);

            if (!is_string($id) || is_numeric($id) || $id === 'default' || preg_match('/^[a-z0-9][a-z0-9._:\/\[\]-]*$/iD', $id) !== 1) {
                continue;
            }

            $levels = $model[$claude ? 'supportedEffortLevels' : 'supported_reasoning_levels'] ?? [];
            $catalog[$id] = [];

            if (($model['supportsEffort'] ?? true) === false) {
                continue;
            }

            foreach (is_array($levels) ? $levels : [] as $level) {
                $effort = is_array($level) ? ($level['effort'] ?? null) : $level;

                if (is_string($effort) && preg_match('/^[a-z0-9_-]+$/iD', $effort) === 1) {
                    $catalog[$id][] = $effort;
                }
            }
        }

        return $catalog;
    }

    private static function probe(bool $claude): string
    {
        if (!function_exists('proc_open')) {
            return '';
        }

        $command = $claude
            ? ['claude', '--print', '--verbose', '--input-format', 'stream-json', '--output-format', 'stream-json', '--no-session-persistence', '--safe-mode']
            : ['codex', 'debug', 'models'];
        $process = proc_open(
            $command,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w']],
            $pipes,
        );

        if (!is_resource($process)) {
            return '';
        }

        if ($claude) {
            fwrite($pipes[0], '{"type":"control_request","request_id":"catalog","request":{"subtype":"initialize"}}' . PHP_EOL);
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], enable: false);
        $output = '';
        $deadline = microtime(as_float: true) + 6;

        while (microtime(as_float: true) < $deadline && !feof($pipes[1])) {
            $output .= stream_get_contents($pipes[1]);

            if (!proc_get_status($process)['running']) {
                $output .= stream_get_contents($pipes[1]);

                break;
            }

            usleep(20_000);
        }

        fclose($pipes[1]);

        if (proc_get_status($process)['running']) {
            proc_terminate($process, 9);
        }

        proc_close($process);

        return $output;
    }

}
