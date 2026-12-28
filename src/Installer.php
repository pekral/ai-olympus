<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

use Symfony\Component\Process\Process;

final class Installer
{

    /**
     * @param array<int, string> $argv
     */
    public static function run(array $argv, ?string $teamBinary = null, bool $ensureTools = false): int
    {
        $options = $ensureTools ? ['--ensure-project-tools'] : [];
        $arguments = ['olympus-cli', ...$options, dirname(__DIR__), ...array_slice($argv, 1)];
        $binary = $teamBinary ?? self::home() . '/.local/bin/ai-team';
        $environment = [
            'AI_OLYMPUS_HOME' => getenv('AI_OLYMPUS_HOME'),
            'HOME' => getenv('HOME'),
            'USERPROFILE' => getenv('USERPROFILE'),
        ];
        $process = new Process([$binary, ...$arguments], env: $environment, timeout: null);
        $status = $process->run();
        echo $process->getOutput();
        fwrite(STDERR, $process->getErrorOutput());

        return $status;
    }

    private static function home(): string
    {
        return (string) (getenv('HOME') !== false && getenv('HOME') !== '' ? getenv('HOME') : getenv('USERPROFILE'));
    }

}
