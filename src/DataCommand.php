<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

final class DataCommand
{

    /**
     * @param array<int, string> $argv
     */
    public static function run(string $command, array $argv): ?int
    {
        return match ($command) {
            'stats' => MetricsCommand::run($argv),
            'graph' => GraphCommand::run($argv),
            'memory' => MemoryCommand::run($argv),
            'bench' => BenchmarkCommand::run($argv),
            default => null,
        };
    }

}
