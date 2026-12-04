<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

use JsonSerializable;

final readonly class MemoryStatisticsReport implements JsonSerializable
{

    /**
     * @param list<array{slug: string, offered: int, used: int, last_offered: string, last_used: string}> $items
     * @param list<array{slug: string, not_offered: bool, not_used: bool}> $removalCandidates
     */
    public function __construct(public array $items, public array $removalCandidates)
    {
    }

    /**
     * @return array{
     *     items: list<array{slug: string, offered: int, used: int, last_offered: string, last_used: string}>,
     *     removal_candidates: list<array{slug: string, not_offered: bool, not_used: bool}>
     * }
     */
    public function jsonSerialize(): array
    {
        return ['items' => $this->items, 'removal_candidates' => $this->removalCandidates];
    }

}
