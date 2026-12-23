<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

final readonly class TuiBrowserRow
{

    /**
     * @param array{string, string}|null $item
     */
    public function __construct(public bool $left, public bool $right, public string $group, public ?array $item, public int $index, public int $cursor) {
    }

}
