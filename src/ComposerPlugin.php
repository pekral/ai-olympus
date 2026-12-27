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
        self::ensureContextTools();

        if (!$this->isAutoInstallEnabled()) {
            return;
        }

        Installer::run(['ai-olympus', 'install', '--force']);
    }

    public static function ensureContextTools(?string $projectRoot = null): void
    {
        if (function_exists('proc_open')) {
            $process = proc_open(
                ['bash', __DIR__ . '/../commands/_shared/context-tools.sh', 'ensure'],
                [],
                $pipes,
                $projectRoot,
            );

            if (is_resource($process) && proc_close($process) === 0) {
                return;
            }
        }

        fwrite(
            STDERR,
            'AI Olympus: could not install AI Code Graph and AI Context Packer. Built-in tools remain available. Retry with composer olympus -- install.' . PHP_EOL,
        );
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
