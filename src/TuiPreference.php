<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

final readonly class TuiPreference
{

    public function __construct(public TuiProvider $provider, public ?string $model, public ?string $effort, public bool $complete) {
    }

}
