<?php

declare(strict_types = 1);

// Older default-branch manifests still call this path during the migration.
$command = [getenv('HOME') . '/.local/bin/ai-test-checks', 'composer', ...array_slice($argv ?? [], 1)];
$process = proc_open($command, [], $pipes, dirname(__DIR__));
exit(is_resource($process) ? proc_close($process) : 1);
