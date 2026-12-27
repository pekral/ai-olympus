<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

use Composer\Command\BaseCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class OlympusCommand extends BaseCommand
{

    protected function configure(): void
    {
        $this->setName('olympus')
            ->setDescription('Install AI Olympus or query its graph, memory and statistics')
            ->addArgument('arguments', InputArgument::IS_ARRAY, 'Pass the command and its options after --');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        /** @var list<string> $arguments */
        $arguments = $input->getArgument('arguments');

        return Installer::run(['ai-olympus', ...$arguments]);
    }

}
