<?php

declare(strict_types = 1);

namespace Tests\Support;

final class TuiChatFixture
{

    public static function krang(string $root, string $cli, string $workflow): void
    {
        $base = $root . '/.' . $cli;
        installerWriteFile($base . '/commands/' . $workflow . '.md', 'fixture');
        $support = $cli === 'claude' ? 'command-support' : 'commands';
        installerWriteFile($base . '/' . $support . '/_shared/krang-workflow.inc', 'fixture');

        if ($cli === 'claude') {
            installerWriteFile($base . '/agents/krang.md', 'fixture');
        }
    }

    public static function install(string $root, string $cli): void
    {
        $script = escapeshellarg(__DIR__ . '/../Fixtures/tui/provider.php');
        $binary = $root . '/' . $cli;
        installerWriteFile($binary, "#!/bin/sh\nexec " . escapeshellarg(PHP_BINARY) . ' ' . $script . ' "$@"' . PHP_EOL);
        chmod($binary, 0755);
    }

}
