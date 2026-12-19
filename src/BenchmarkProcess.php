<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

final class BenchmarkProcess
{

    private const ASSERTION_FAILURE_EXIT_CODE = 1;

    /**
     * @param list<string> $command
     */
    public static function run(array $command, string $directory, int $timeoutSeconds): ?int
    {
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $directory, [
            'GIT_CONFIG_GLOBAL' => '/dev/null',
            'GIT_CONFIG_NOSYSTEM' => '1',
            'GIT_TERMINAL_PROMPT' => '0',
            'HOME' => sys_get_temp_dir(),
            'PATH' => '/usr/bin:/bin',
        ]);

        return is_resource($process) ? self::finish($process, $pipes, $timeoutSeconds) : null;
    }

    public static function testResult(?int $exitCode): ?bool
    {
        return match ($exitCode) {
            0 => true,
            self::ASSERTION_FAILURE_EXIT_CODE => false,
            default => null,
        };
    }

    /**
     * @param resource $process
     * @param array<int, resource> $pipes
     */
    private static function finish($process, array $pipes, int $timeoutSeconds): ?int
    {
        $exitCode = self::wait($process, $pipes, $timeoutSeconds);
        self::close($pipes);
        proc_close($process);

        return $exitCode;
    }

    /**
     * @param resource $process
     * @param array<int, resource> $pipes
     */
    private static function wait($process, array $pipes, int $timeoutSeconds): ?int
    {
        self::nonBlocking($pipes);
        $startedAt = microtime(as_float: true);

        do {
            foreach ($pipes as $pipe) {
                stream_get_contents($pipe);
            }

            $status = proc_get_status($process);
            $running = $status['running'] === true;
            $timedOut = self::terminateTimedOut($process, $running, $startedAt, $timeoutSeconds);
            $exitCode = $status['exitcode'];

            if ($running && !$timedOut) {
                usleep(10_000);
            }
        } while ($running && !$timedOut);

        return $timedOut ? null : $exitCode;
    }

    /**
     * @param array<int, resource> $pipes
     */
    private static function nonBlocking(array $pipes): void
    {
        foreach ($pipes as $pipe) {
            stream_set_blocking($pipe, enable: false);
        }
    }

    /**
     * @param resource $process
     */
    private static function terminateTimedOut($process, bool $running, float $startedAt, int $timeoutSeconds): bool
    {
        return $running && microtime(as_float: true) - $startedAt > $timeoutSeconds && proc_terminate($process);
    }

    /**
     * @param array<int, resource> $pipes
     */
    private static function close(array $pipes): void
    {
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }
    }

}
