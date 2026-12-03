<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

/**
 * Shared generated-file behaviour for the Cursor and Antigravity installers.
 */
final readonly class GeneratedFilesSyncOptions
{

    /**
     * @param array<int, string> $ownedDirectories
     */
    public function __construct(public array $ownedDirectories, public bool $force, public bool $prune) {
    }

}
