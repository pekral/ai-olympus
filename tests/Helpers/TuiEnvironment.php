<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

use function function_exists as nativeFunctionExists;
use function stream_isatty as nativeIsatty;

/**
 * @param resource $stream
 */
function stream_isatty($stream): bool
{
    return getenv('OLYMPUS_TEST_TTY') === '1' || nativeIsatty($stream);
}

function function_exists(string $function): bool
{
    return ($function !== 'proc_open' || getenv('OLYMPUS_TEST_DISABLE_PROCESS') !== '1') && nativeFunctionExists($function);
}
