<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

final class TuiConsoleTools
{

    public static function show(TuiTerminal $terminal): void
    {
        $terminal->clear();
        echo $terminal->accent('  Console tools'), "\n\n";
        $tools = [
            'acli (Jira)' => [['acli', 'jira', 'auth', 'status'], ['acli', 'jira', 'project', 'list', '--limit', '1', '--json']],
            'gh (GitHub)' => [['gh', 'auth', 'status', '--active', '--no-refresh'], ['gh', 'api', 'user', '--silent']],
        ];

        foreach ($tools as $label => [$auth, $api]) {
            echo "  $label   ";

            if (!$terminal->canStart() || !self::check([$auth[0], '--version'])) {
                echo "unavailable\n";

                continue;
            }

            echo 'installed', "\n    Auth: ", self::check($auth) ? 'OK' : 'failed';
            echo '    API: ', self::check($api) ? 'connected' : 'failed', "\n\n";
        }

        echo "\n  Enter / Esc Back > ";
        $terminal->key();
    }

    /**
     * @param non-empty-list<string> $command
     */
    private static function check(array $command): bool
    {
        set_error_handler(static fn (): bool => true);

        try {
            $process = proc_open($command, [['null'], ['null'], ['null']], $pipes);
        } finally {
            restore_error_handler();
        }

        if (!is_resource($process)) {
            return false;
        }

        $deadline = microtime(as_float: true) + 5;

        do {
            usleep(20_000);
            $status = proc_get_status($process);

            if (!$status['running']) {
                proc_close($process);

                return $status['exitcode'] === 0;
            }
        } while (microtime(as_float: true) < $deadline);

        proc_terminate($process, 9);
        proc_close($process);

        return false;
    }

}
