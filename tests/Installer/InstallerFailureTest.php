<?php

declare(strict_types = 1);

use Pekral\AiOlympus\InstallerFailure;

test('InstallerFailure directoryCreationFailed creates exception with correct message', function (): void {
    $exception = InstallerFailure::directoryCreationFailed('/some/directory');

    expect($exception->getMessage())->toBe('Cannot create directory: /some/directory');
});
