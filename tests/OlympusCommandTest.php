<?php

declare(strict_types = 1);

use Composer\Console\Application;
use Pekral\AiOlympus\ComposerPlugin;
use Symfony\Component\Console\Tester\CommandTester;

test('Composer exposes the installer without publishing executables', function (): void {
    $package = json_decode((string) file_get_contents(__DIR__ . '/../composer.json'), associative: true, flags: JSON_THROW_ON_ERROR);
    $plugin = new ComposerPlugin();
    $command = $plugin->getCommands()[0];
    $command->setApplication(new Application());

    expect($package)->not->toHaveKey('bin')
        ->and($command->getName())->toBe('olympus');

    ob_start();
    $status = (new CommandTester($command))->execute(['arguments' => ['help']]);
    $help = ob_get_clean();

    expect($status)->toBe(0)
        ->and($help)->toContain('composer olympus -- install');
});
