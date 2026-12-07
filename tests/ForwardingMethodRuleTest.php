<?php

declare(strict_types = 1);

use Symfony\Component\Process\Process;

it('reports a changed forwarding method with callers in one production class', function (): void {
    $project = installerCreateProjectRoot();

    try {
        $package = dirname(__DIR__);
        copy($package . '/vendor/phpstan/phpstan/phpstan.phar', $project . '/phpstan.phar');
        $source = var_export($package . '/src', return: true);
        installerWriteFile(
            $project . '/autoload.php',
            "<?php \$loader = new Composer\\Autoload\\ClassLoader(); \$loader->addPsr4('Pekral\\AiOlympus\\\\', $source); \$loader->register();",
        );
        installerWriteFile($project . '/phpstan.neon', <<<NEON
            includes:
                - $package/phpstan/changed-code-rules.neon
            parameters:
                customRulesetUsed: true
                paths: [app, tests]
                scanDirectories: [app, tests]
                tmpDir: cache
                aiOlympus:
                    frameworkEntryPoints: ['Listener::handle']
            NEON);
        installerWriteFile($project . '/.gitignore', "/cache\n/phpstan.phar\n");
        installerWriteFile($project . '/app/Records.php', <<<'PHP'
            <?php
            class Records {
                public function load(int $group, array $keys, array $columns): array { return [$group, $keys, $columns]; }
                public function unchanged(int $group): array { return $this->load($group, [], []); }
            }
            PHP);
        manifestRepositoryGit($project, 'init', '-q');
        manifestRepositoryGit($project, 'add', '.');
        manifestRepositoryGit($project, 'commit', '-qm', 'base');
        $base = manifestRepositoryGit($project, 'rev-parse', 'HEAD');

        installerWriteFile($project . '/app/Records.php', <<<'PHP'
            <?php
            class Records {
                public function load(int $group, array $keys, array $columns): array { return [$group, $keys, $columns]; }
                public function byGroup(int $group, array $keys): array { return $this->load($group, $keys, ['id', 'key', 'title']); }
                public function shared(int $group): array { return $this->load($group, [], []); }
                public function transformed(int $group): array { return array_values($this->load($group, [], [])); }
                public function selfCalled(): array { return $this->load(1, [], []); }
                public function usesSelf(): array { return $this->selfCalled(); }
                public function globalOnly(): array { return $this->load(1, [], []); }
                public function unchanged(int $group): array { return $this->load($group, [], []); }
            }
            interface RequiredMethod { public function required(int $group): array; }
            class ContractRecords extends Records implements RequiredMethod { public function required(int $group): array { return $this->load($group, [], []); } }
            class ParentRecords extends Records { public function inherited(int $group): array { return $this->load($group, [], []); } }
            class ChildRecords extends ParentRecords { public function inherited(int $group): array { return $this->load($group, [], []); } }
            class Listener extends Records { public function handle(int $group): array { return $this->load($group, [], []); } }
            class Action extends Records { public function __invoke(int $group): array { return $this->load($group, [], []); } }
            class StaticRecords { public static function load(int $group): array { return [$group]; } public static function byGroup(int $group): array { return self::load($group); } }
            PHP);
        installerWriteFile($project . '/app/GroupReport.php', <<<'PHP'
            <?php
            class GroupReport {
                public function first(Records $records): array { return $records->byGroup(1, ['a']); }
                public function second(Records $records): array { return $records->byGroup(2, ['b']); }
                public function usesShared(Records $records): array { return $records->shared(3); }
                public function usesSelf(Records $records): array { return $records->selfCalled(); }
                public function usesTransformed(Records $records): array { return $records->transformed(4); }
                public function usesContract(ContractRecords $records): array { return $records->required(5); }
                public function usesInheritance(ChildRecords $records): array { return $records->inherited(6); }
                public function usesEntryPoint(Listener $listener): array { return $listener->handle(7); }
                public function usesAction(Action $action): array { return $action(8); }
                public function usesStatic(): array { return StaticRecords::byGroup(9); }
                public function usesUnchanged(Records $records): array { return $records->unchanged(10); }
                public function usesGlobalOnly(Records $records): array { return $records->globalOnly(); }
            }
            PHP);
        installerWriteFile($project . '/app/global.php', <<<'PHP'
            <?php
            function usesGlobal(Records $records): array { return $records->globalOnly(); }
            PHP);
        installerWriteFile($project . '/app/OtherReport.php', <<<'PHP'
            <?php
            class OtherReport {
                public function callback(Records $records): array { return [$records, 'shared']; }
            }
            PHP);
        installerWriteFile($project . '/tests/GroupReportTest.php', <<<'PHP'
            <?php
            class GroupReportTest {
                public function check(Records $records): array { return $records->byGroup(1, []); }
            }
            PHP);

        $process = new Process(
            [PHP_BINARY, $project . '/phpstan.phar', 'analyse', '--no-progress', '--error-format=json', '--autoload-file=' . $project . '/autoload.php'],
            $project,
            ['AI_OLYMPUS_PHPSTAN_BASE' => $base],
        );
        $process->run();
        expect($process->getOutput())->toBeJson($process->getErrorOutput());
        $result = json_decode($process->getOutput(), associative: true, flags: JSON_THROW_ON_ERROR);
        $files = $result['files'];
        $file = array_key_first($files);
        $messages = $file === null ? [] : $files[$file]['messages'];

        $diagnostics = array_column($messages, 'message');

        expect($process->getExitCode())->toBe(1)
            ->and($file)->toEndWith('/app/Records.php')
            ->and($messages)->toHaveCount(2)
            ->and($diagnostics)->toContain(
                'PHP standard: Records::byGroup only forwards one call and removes no repetition because every production caller is in GroupReport. Call the forwarded method directly, or make this a private method of GroupReport when it repeats there.',
            )
            ->and($diagnostics)->toContain(
                'PHP standard: StaticRecords::byGroup only forwards one call and removes no repetition because every production caller is in GroupReport. Call the forwarded method directly, or make this a private method of GroupReport when it repeats there.',
            )
            ->and($messages[0]['identifier'])->toBe('aiOlympus.forwardingMethod')
            ->and($messages[0]['ignorable'])->toBeFalse();
    } finally {
        installerRemoveDirectory($project);
    }
});
