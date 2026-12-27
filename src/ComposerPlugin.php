<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

use Composer\Composer;
use Composer\EventDispatcher\EventSubscriberInterface;
use Composer\IO\IOInterface;
use Composer\Plugin\Capability\CommandProvider;
use Composer\Plugin\Capable;
use Composer\Plugin\PluginInterface;
use Composer\Script\ScriptEvents;
use RuntimeException;

/**
 * @codeCoverageIgnore
 */
final class ComposerPlugin implements Capable, CommandProvider, EventSubscriberInterface, PluginInterface
{

    private ?Composer $composer = null;

    /**
     * @return array<class-string, class-string>
     */
    public function getCapabilities(): array
    {
        return [CommandProvider::class => self::class];
    }

    /**
     * @return list<\Pekral\AiOlympus\OlympusCommand>
     */
    public function getCommands(): array
    {
        return [new OlympusCommand()];
    }

    public function activate(Composer $composer, IOInterface $io): void
    {
        $this->composer = $composer;
    }

    public function deactivate(Composer $composer, IOInterface $io): void
    {
        // Required by PluginInterface
    }

    public function uninstall(Composer $composer, IOInterface $io): void
    {
        // Required by PluginInterface
    }

    public function runInstaller(): void
    {
        self::ensureTools();

        if (!$this->isAutoInstallEnabled()) {
            return;
        }

        self::restoreTeam();

        if (Installer::run(['ai-olympus', 'install', '--force']) !== 0) {
            throw new RuntimeException('AI Team could not install the Olympus profile.');
        }
    }

    public static function restoreTeam(): void
    {
        $command = ['cargo', 'run', '--quiet', '--locked', '--manifest-path', __DIR__ . '/../scripts/components/Cargo.toml'];
        $process = proc_open($command, [], $pipes, __DIR__ . '/..');

        if (!is_resource($process) || proc_close($process) !== 0) {
            throw new RuntimeException('Cannot restore the pinned Agentic Vibes profile. Check Cargo and the installation log.');
        }
    }

    public static function ensureTools(?string $projectRoot = null): void
    {
        $installers = [
            'AI Instruction Checker unavailable.' => ['sh', __DIR__ . '/../install-instruction-checker.sh', '--ensure'],
            'Native context tools unavailable. Built-in tools remain available.' => ['bash', __DIR__ . '/../commands/_shared/context-tools.sh', 'ensure'],
            'Skill Checker unavailable.' => ['sh', __DIR__ . '/../install-skill-checker.sh', '--ensure'],
        ];

        foreach ($installers as $warning => $command) {
            if (function_exists('proc_open')) {
                $process = proc_open($command, [], $pipes, $projectRoot);

                if (is_resource($process) && proc_close($process) === 0) {
                    continue;
                }
            }

            fwrite(STDERR, 'AI Olympus: ' . $warning . ' Retry with composer olympus -- install.' . PHP_EOL);
        }
    }

    /**
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            ScriptEvents::POST_INSTALL_CMD => 'runInstaller',
            ScriptEvents::POST_UPDATE_CMD => 'runInstaller',
        ];
    }

    private function isAutoInstallEnabled(): bool
    {
        $config = $this->getAiOlympusConfig();

        return ($config['auto-install'] ?? false) === true;
    }

    /**
     * @return array<mixed>
     */
    private function getAiOlympusConfig(): array
    {
        if ($this->composer === null) {
            return [];
        }

        $extra = $this->composer->getPackage()->getExtra();
        $config = $extra['ai-olympus'] ?? [];

        return is_array($config) ? array_change_key_case($config, CASE_LOWER) : [];
    }

}
