<?php

declare(strict_types = 1);

namespace Tests\Support;

final class CursorFilesystemFixture
{

    private ?string $undeletable = null;

    private static ?self $active = null;

    private function __construct(public readonly string $root)
    {
    }

    public static function active(): ?self
    {
        return self::$active;
    }

    public function package(): string
    {
        return $this->root . '/vendor/pekral/ai-olympus';
    }

    public function preventRemoval(string $path): void
    {
        $this->undeletable = $path;
    }

    public function allowsRemoval(string $path): bool
    {
        return $this->undeletable !== $path;
    }

    /**
     * @param callable(self): void $scenario
     */
    public static function run(callable $scenario): void
    {
        $fixture = new self(installerCreateProjectRoot());

        try {
            installerWriteFile($fixture->package() . '/rules/api/general.md', "---\ndescription: Fixture rule\n---\n\nRule body");
            self::$active = $fixture;
            $scenario($fixture);
        } finally {
            self::$active = null;
            installerRemoveDirectory($fixture->root);
        }
    }

}
