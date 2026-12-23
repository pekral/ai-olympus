<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

final readonly class TuiDashboardSection
{

    public function __construct(public int|string $selected, public int $width, public bool $space) {
    }

}
