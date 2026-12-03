<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

final readonly class MemoryQuery
{

    /**
     * @param list<string> $paths
     * @param list<string> $symbols
     */
    public function __construct(
        public string $role,
        public array $paths,
        public array $symbols,
        public string $category,
        public string $causeKey,
        public int $limit,
    ) {
    }

}
