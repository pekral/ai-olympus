<?php

declare(strict_types = 1);

use Composer\Console\Application;
use Pekral\AiOlympus\ComposerPlugin;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\Support\StderrCapture;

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

test('Composer keeps the built-in tools available when installing offline', function (): void {
    $root = installerCreateProjectRoot();
    $cwd = (string) getcwd();
    $network = getenv('COMPOSER_DISABLE_NETWORK');
    $command = (new ComposerPlugin())->getCommands()[0];
    $command->setApplication(new Application());
    $tester = new CommandTester($command);
    chdir($root);
    putenv('COMPOSER_DISABLE_NETWORK=1');

    try {
        ob_start();
        [$status, $stderr] = StderrCapture::run(static fn (): int => $tester->execute(['arguments' => ['install --force']]));
        ob_end_clean();

        expect($status)->toBe(0)
            ->and($stderr)->toContain('Project tools unavailable', 'Built-in tools remain available')
            ->and(file_get_contents($root . '/.codex/commands/_shared/orchestration/context-retrieval.inc'))->toContain('ai-team pack-context pack')
            ->and($root . '/.tools')->not->toBeDirectory();
    } finally {
        putenv($network === false ? 'COMPOSER_DISABLE_NETWORK' : 'COMPOSER_DISABLE_NETWORK=' . $network);
        chdir($cwd);
        installerRemoveDirectory($root);
    }
});

test('Composer returns a usage error for queries without a search term', function (string $usage, string ...$arguments): void {
    $root = installerCreateProjectRoot();
    $cwd = (string) getcwd();
    $command = (new ComposerPlugin())->getCommands()[0];
    $command->setApplication(new Application());
    $tester = new CommandTester($command);
    chdir($root);

    try {
        ob_start();
        [$status, $stderr] = StderrCapture::run(static fn (): int => $tester->execute(['arguments' => $arguments]));
        $stdout = ob_get_clean();

        expect($status)->toBe(1)
            ->and($stdout)->toBe('')
            ->and($stderr)->toStartWith('Usage: composer olympus -- ' . $usage)
            ->and($root . '/.claude/run/code-review-memory.sqlite')->not->toBeFile();
    } finally {
        chdir($cwd);
        installerRemoveDirectory($root);
    }
})->with([
    'graph query without an entity' => [
        'graph build [--run-dir <dir>] | composer olympus -- graph query <path|class|symbol> [--limit <n>] [--run-dir <dir>]' . PHP_EOL,
        'graph',
        'query',
    ],
    'memory query without a path or symbol' => ['memory migrate', 'memory', 'query', '--role', 'donatello'],
]);
