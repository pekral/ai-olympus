<?php

declare(strict_types = 1);

namespace Tests\Support;

final class CursorFilesystemFixture
{

    public static ?self $active = null;

    public readonly string $package;

    public ?string $unreadable = null;

    public ?string $unwritable = null;

    public ?string $undeletable = null;

    public function __construct(public readonly string $root)
    {
        $this->package = $root . '/vendor/pekral/ai-olympus';
    }

}
