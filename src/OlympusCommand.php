<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

use Composer\Command\BaseCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;

final class OlympusCommand extends BaseCommand
{

    protected function configure(): void
    {
        $this->setName('olympus')
            ->setDescription('Install AI Olympus or query its graph, memory and statistics')
            ->addArgument('arguments', InputArgument::IS_ARRAY, 'Pass the command and its options after --')
            ->setCode(static function (InputInterface $input): int {
                /** @var list<string> $arguments */
                $arguments = $input->getArgument('arguments');

                // Composer can join the command and its switches before the first installation.
                if (preg_match('/^\s*install(?:\s|--|$)/', $arguments[0] ?? '') === 1) {
                    ComposerPlugin::restoreTeam();
                }

                return Installer::run(['ai-olympus', ...$arguments], ensureTools: true);
            });
    }

}
