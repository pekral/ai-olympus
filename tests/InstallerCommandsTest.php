<?php

declare(strict_types = 1);

use Pekral\AiOlympus\InstallerCommands;

test('a package without a commands source installs no command payloads', function (): void {
    expect(InstallerCommands::payloads('/project', source: null, global: true))->toBe([]);
});
