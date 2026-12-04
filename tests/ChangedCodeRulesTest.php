<?php

declare(strict_types = 1);

use Composer\Autoload\ClassLoader;
use Composer\ClassMapGenerator\ClassMapGenerator;
use Pekral\AiOlympus\PHPStan\ChangedLineManifest;
use Symfony\Component\Process\Process;
use Tests\Support\ChangedCodeRuleAnalysis;

it('enforces registered PHPStan rules on the exact Git change before and after a commit', function (): void {
    $project = installerCreateProjectRoot();

    try {
        $package = dirname(__DIR__);
        copy($package . '/vendor/phpstan/phpstan/phpstan.phar', $project . '/phpstan.phar');
        $autoload = $project . '/autoload.php';
        $source = var_export($package . '/src', return: true);
        installerWriteFile(
            $autoload,
            "<?php \$loader = new Composer\\Autoload\\ClassLoader(); \$loader->addPsr4('Pekral\\AiOlympus\\\\', $source); \$loader->register();",
        );
        $include = $package . '/phpstan/changed-code-rules.neon';
        installerWriteFile($project . '/phpstan.neon', <<<NEON
            includes:
                - $include
            parameters:
                customRulesetUsed: true
                paths: [tests, app]
                scanDirectories: [tests, app]
                scanFiles: [vendor/framework/Contract.php]
                tmpDir: cache
                aiOlympus:
                    frameworkEntryPoints: ['Listener::handle']
            NEON);
        installerWriteFile($project . '/.gitignore', "/cache\n/phpstan.phar\n");
        installerWriteFile($project . '/vendor/framework/Contract.php', <<<'PHP'
            <?php
            interface Contract { public function fixed($a, $b, $c, $d, $e); }
            interface Arrayable { public function toArray(): array; }
            PHP);
        $existing = <<<'PHP'
            <?php
            function historical($a, $b, $c, $d, $e) { return 1; }
            function touched($a, $b, $c, $d, $e) {
                // deleted body line
                return 42;
            }
            function previouslySelected(Subject $subject): void {
                $method = new ReflectionMethod($subject, 'hidden');
                $method->getName();
            }
            function changedSources(Subject $subject): void {
                $method = new ReflectionMethod($subject, 'open'); // switch method
                $method->getDeclaringClass();
                $alias = $method;
                $alias->invoke($subject);
                $reader = fn () => $this->visible; // switch property
                $reader->call($subject);
                $staticReader = fn () => $this->visible; // switch property
                Closure::bind($staticReader, $subject, Subject::class);
                $history = new ReflectionMethod($subject, 'hidden');
                $history->invoke($subject);
                $oldReader = fn () => $this->secret;
                $oldReader->call($subject);
                $metadata = new ReflectionMethod($subject, 'open'); // switch method
                $metadata->getName();
                $discarded = new ReflectionMethod($subject, 'open'); // switch method
                $discarded = new ReflectionMethod($subject, 'open');
                $discarded->invoke($subject);
                (new ReflectionMethod($subject, 'hidden'))->invoke($subject);
                $borrowed = $history;
                unknownConsumer($borrowed);
                $borrowed->invoke($subject);
                $capture = function () use ($history, $subject) { $history->invoke($subject); };
            }
            PHP;
        installerWriteFile($project . '/tests/Éxisting.php', $existing);
        installerWriteFile($project . '/tests/OldName.php', '<?php function historicalRename($a, $b, $c, $d, $e) {}');
        installerWriteFile($project . '/tests/Unchanged.php', <<<'PHP'
            <?php
            function untouchedAccess(Subject $subject): void { (new ReflectionMethod($subject, 'hidden'))->invoke($subject); }
            PHP);
        $reflection = <<<'PHP'
            <?php
            final class PublicFixture { public static function execute(): void {} }
            final class PrivateFixture { private static function execute(): void {} }
            function inspectReflection(): void {
                $class = new ReflectionClass(PublicFixture::class);
                $class->getMethod('execute')->invoke(null);
                $method = $class->getMethod('execute');
                $class = null;
                $method->invoke(null);
                $historical = new ReflectionClass(PrivateFixture::class);
                $historical->getMethod('execute')->invoke(null);
            }
            PHP;
        installerWriteFile($project . '/tests/Reflection.php', $reflection);
        manifestRepositoryGit($project, 'init', '-q');
        manifestRepositoryGit($project, 'add', '.');
        manifestRepositoryGit($project, 'commit', '-qm', 'base');
        $base = manifestRepositoryGit($project, 'rev-parse', 'HEAD');

        manifestRepositoryGit($project, 'mv', 'tests/OldName.php', 'tests/NewName.php');
        $fixture = file_get_contents(__DIR__ . '/Fixtures/changed-code/Rules.php.inc');
        expect($fixture)->toBeString();

        if (!is_string($fixture)) {
            throw new RuntimeException('Cannot load the changed-code fixture.');
        }

        installerWriteFile($project . '/tests/Rules.php', $fixture);
        installerWriteFile($project . '/app/Actions/Calculate.php', <<<'PHP'
            <?php
            class Calculate implements Contract {
                public function __construct($a, $b, $c, $d, $e) {}
                public function __invoke($a, $b, $c, $d, $e) {}
                public function fixed($a, $b, $c, $d, $e) {}
                public function diagnostic(Subject $target) { return new ReflectionMethod($target, 'hidden'); }
            }
            PHP);
        manifestRepositoryGit($project, 'add', 'app');
        installerWriteFile(
            $project . '/tests/Éxisting.php',
            str_replace(
                ["    // deleted body line\n", '$method->getName()', '\'open\'); // switch method', '->visible; // switch property'],
                ['', '$method->invoke($subject)', '\'hidden\'); // switch method', '->secret; // switch property'],
                $existing,
            ),
        );

        installerWriteFile($project . '/tests/Reflection.php', str_replace('PublicFixture::class', 'PrivateFixture::class', $reflection));

        $analyse = static function (string $target) use ($project): array {
            $autoloadArg = '--autoload-file=' . $project . '/autoload.php';
            $process = new Process(
                [PHP_BINARY, $project . '/phpstan.phar', 'analyse', '--no-progress', '--error-format=json', $autoloadArg],
                $project,
                ['AI_OLYMPUS_PHPSTAN_BASE' => $target],
            );
            $process->run();
            $output = $process->getOutput();
            expect($output)->toBeJson($process->getErrorOutput());
            /** @var array{errors: list<string>, files: array<string, array{messages: list<array{line: int, identifier: string}>}>} $result */
            $result = json_decode($output, associative: true, flags: JSON_THROW_ON_ERROR);
            expect($result['errors'])->toBeEmpty();

            $findings = [];

            foreach ($result['files'] as $path => $file) {
                foreach ($file['messages'] as $message) {
                    $findings[] = [basename($path), $message['line'], $message['identifier']];
                }
            }

            sort($findings);

            return [$process->getExitCode(), $findings];
        };
        $expected = ChangedCodeRuleAnalysis::expected($fixture);
        expect($analyse($base))->toBe([1, $expected]);
        $original = getcwd();
        $previousBase = getenv('AI_OLYMPUS_PHPSTAN_BASE');
        $fixtureLoader = new ClassLoader();

        foreach (['tests', 'app', 'vendor/framework'] as $directory) {
            $fixtureLoader->addClassMap(ClassMapGenerator::createMap($project . '/' . $directory));
        }

        $fixtureLoader->register();
        chdir($project);
        putenv('AI_OLYMPUS_PHPSTAN_BASE=' . $base);

        try {
            $files = [
                'tests/Rules.php',
                'tests/Éxisting.php',
                'app/Actions/Calculate.php',
                'tests/NewName.php',
                'tests/Unchanged.php',
                'tests/Reflection.php',
            ];
            $paths = array_map(static fn (string $file): string => getcwd() . '/' . $file, $files);
            expect(ChangedCodeRuleAnalysis::diagnostics($paths))->toBe($expected);

            $comparison = new ChangedLineManifest();
            $cacheKey = $comparison->keyToResultCache('tests/Éxisting.php');
            expect($comparison->keyFromResultCache($cacheKey))->toBe('tests/Éxisting.php');
            putenv('AI_OLYMPUS_PHPSTAN_BASE=' . str_repeat('0', 40));
            expect((new ChangedLineManifest())->error())->toContain('fetch the target commit');
            putenv('AI_OLYMPUS_PHPSTAN_BASE');
            expect((new ChangedLineManifest())->error())->toContain('trusted target branch');
        } finally {
            $fixtureLoader->unregister();
            chdir((string) $original);
            putenv($previousBase === false ? 'AI_OLYMPUS_PHPSTAN_BASE' : 'AI_OLYMPUS_PHPSTAN_BASE=' . $previousBase);
        }

        manifestRepositoryGit($project, 'add', '.');
        manifestRepositoryGit($project, 'commit', '-qm', 'head');
        expect($analyse($base))->toBe([1, $expected]);
        $head = manifestRepositoryGit($project, 'rev-parse', 'HEAD');
        expect($analyse($head))->toBe([0, []]);
        [$exit, $invalid] = $analyse('');
        expect($exit)->toBe(1)->and(array_column($invalid, 2))->toContain('aiOlympus.changedLineManifest');
    } finally {
        installerRemoveDirectory($project);
    }
});
