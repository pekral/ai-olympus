<?php

declare(strict_types = 1);

use Composer\Autoload\ClassLoader;
use Composer\ClassMapGenerator\ClassMapGenerator;
use Pekral\AiOlympus\PHPStan\ChangedLineManifest;
use Pekral\AiOlympus\PHPStan\ExternalMethodContract;
use Pekral\AiOlympus\PHPStan\ForwardingMethodDeclarationCollector;
use PhpParser\Node\Expr;
use PhpParser\Node\Param;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Return_;
use PHPStan\Analyser\CollectedDataEmitter;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\ChangedCodeRuleAnalysis;

final class ForwardingMethodCollectorScopeStub extends TestCase
{

    public function make(): Scope&CollectedDataEmitter&DependencyTracker
    {
        $scope = self::createStubForIntersectionOfInterfaces([Scope::class, CollectedDataEmitter::class, DependencyTracker::class]);

        if (!$scope instanceof Scope || !$scope instanceof CollectedDataEmitter || !$scope instanceof DependencyTracker) {
            throw new LogicException('The collector scope stub must implement the PHPStan analysis interfaces.');
        }

        return $scope;
    }

}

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
                public function load(int $group, array $keys, array $columns): array {
                    return [$group, $keys, $columns];
                }

                public function unchanged(int $group): array {
                    return $this->load($group, [], []);
                }
            }
            PHP);
        manifestRepositoryGit($project, 'init', '-q');
        manifestRepositoryGit($project, 'add', '.');
        manifestRepositoryGit($project, 'commit', '-qm', 'base');
        $base = manifestRepositoryGit($project, 'rev-parse', 'HEAD');

        installerWriteFile($project . '/app/Records.php', <<<'PHP'
            <?php
            class Records {
                public function load(int $group, array $keys, array $columns): array {
                    return [$group, $keys, $columns];
                }

                public function byGroup(int $group, array $keys): array {
                    return $this->load($group, $keys, ['id', 'key', 'title']);
                }

                public function shared(int $group): array { return $this->load($group, [], []); }
                public function transformed(int $group): array { return array_values($this->load($group, [], [])); }
                public function selfCalled(): array { return $this->load(1, [], []); }
                public function usesSelf(): array { return $this->selfCalled(); }
                public function globalOnly(): array { return $this->load(1, [], []); }
                public function negative(int $group): array { return $this->load($group, [], [-1]); }
                public function interpolated(int $group): array { return $this->load($group, [], ["id:$group"]); }
                public function dynamicConstant(int $group, string $class): array { return $this->load($group, [], [$class::VALUE]); }
                public function dynamicKey(int $group, string $key): array { return $this->load($group, [$key => 1], []); }
                public function constructed(int $group): Value { return new Value($group); }
                public function repository(): self { return $this; }
                public function nested(int $group): array { return $this->repository()->load($group, [], []); }
                public function constructedReceiver(int $group): array { return (new Factory())->load($group, [], []); }

                public function unchanged(int $group): array {
                    return $this->load($group, [], []);
                }
            }
            interface RequiredMethod { public function required(int $group): array; }
            class ContractRecords extends Records implements RequiredMethod {
                public function required(int $group): array { return $this->load($group, [], []); }
            }
            class ParentRecords extends Records { public function inherited(int $group): array { return $this->load($group, [], []); } }
            class ChildRecords extends ParentRecords { public function inherited(int $group): array { return $this->load($group, [], []); } }
            class Listener extends Records { public function handle(int $group): array { return $this->load($group, [], []); } }
            class Action extends Records { public function __invoke(int $group): array { return $this->load($group, [], []); } }
            class DynamicRecords { public function __call(string $name, array $arguments): array { return []; } }
            class Value { public function __construct(public int $group) {} }
            class Factory { public function load(int $group, array $keys, array $columns): array { return [$group, $keys, $columns]; } }
            class StaticRecords {
                public static function load(int $group): array { return [$group]; }
                public static function byGroup(int $group): array { return self::load($group); }
            }
            class DynamicStaticRecords {
                public static function load(int $group): array { return [$group]; }
                public static function byGroup(int $group): array { return self::load($group); }
            }
            class TypedStaticRecords {
                public static function load(int $group): array { return [$group]; }
                public static function byGroup(int $group): array { return self::load($group); }
            }
            interface OptionalRequiredMethod { public function requiredWithOptional(int $group): array; }
            class OptionalContractRecords extends Records implements OptionalRequiredMethod {
                public function requiredWithOptional(int $group, bool $extra = false): array { return $this->load($group, [], []); }
            }
            class LongArrayObject extends ArrayObject {
                public function offsetGet(mixed $key, mixed $first = null, mixed $second = null, mixed $third = null, mixed $fourth = null): mixed {
                    return parent::offsetGet($key);
                }
            }
            class BuiltinLongMethod extends SplFileObject {
                public function fputcsv(array $fields, string $separator = ',', string $enclosure = '"', string $escape = '\\', string $eol = "\n") {}
            }
            class ParentWithPrivateRequirement extends Records {
                private function privateRequirement(int $first, int $second): array { return $this->load($first, [$second], []); }
            }
            class ChildWithPrivateRequirement extends ParentWithPrivateRequirement {
                public function privateRequirement(): array { return $this->load(1, [], []); }
            }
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
                public function usesDynamicStatic(): array { $class = StaticRecords::class; return $class::byGroup(9); }
                public function usesDynamicStaticRecords(): array { return DynamicStaticRecords::byGroup(10); }
                public function usesTypedStaticRecords(): array { return TypedStaticRecords::byGroup(11); }
                public function usesOptionalContract(OptionalContractRecords $records): array { return $records->requiredWithOptional(11); }
                public function usesNamespacedStatic(): array { return \Domain\StaticRecords::byGroup(12); }
                public function usesDynamicMethod(DynamicRecords $records): array { return $records->missing(); }
                public function usesUnchanged(Records $records): array { return $records->unchanged(13); }
                public function usesGlobalOnly(Records $records): array { return $records->globalOnly(); }
                public function usesNullsafe(?Records $records): ?array { return $records?->byGroup(14, []); }
                public function usesNegative(Records $records): array { return $records->negative(15); }
                public function usesInterpolated(Records $records): array { return $records->interpolated(16); }
                public function usesDynamicConstant(Records $records, string $class): array { return $records->dynamicConstant(17, $class); }
                public function usesDynamicKey(Records $records, string $key): array { return $records->dynamicKey(18, $key); }
                public function usesConstructed(Records $records): Value { return $records->constructed(18); }
                public function usesNested(Records $records): array { return $records->nested(19); }
                public function usesConstructedReceiver(Records $records): array { return $records->constructedReceiver(20); }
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
                public function staticCallback(): array { return [StaticRecords::class, 'load']; }
                public function literalCallback(): string { return 'StaticRecords::byGroup'; }
                public function invalidLiteralCallback(): string { return 'not a callback'; }
                public function usesDynamicStaticRecords(): array { $class = DynamicStaticRecords::class; return $class::byGroup(19); }
                /** @param class-string<TypedStaticRecords> $class */
                public function usesTypedStatic(string $class): array { return $class::byGroup(20); }
                public function incompleteCallback(): array { return [null, 'missing']; }
                public function invalidCallback(Records $records): array { return [$records, 1]; }
            }
            PHP);
        installerWriteFile($project . '/app/NamespacedReport.php', <<<'PHP'
            <?php
            namespace Domain;
            class StaticRecords {
                public static function load(int $group): array { return [$group]; }
                public static function byGroup(int $group): array { return self::load($group); }
            }
            class Report {
                public function callback(): array { return ['Domain\\StaticRecords', 'byGroup']; }
                public function literalCallback(): string { return 'Domain\\StaticRecords::byGroup'; }
            }
            PHP);
        installerWriteFile($project . '/tests/GroupReportTest.php', <<<'PHP'
            <?php
            class GroupReportTest {
                public function check(Records $records): array { return $records->byGroup(1, []); }
            }
            PHP);

        $original = getcwd();
        $previousBase = getenv('AI_OLYMPUS_PHPSTAN_BASE');
        $fixtureLoader = new ClassLoader();

        foreach (['app', 'tests'] as $directory) {
            $fixtureLoader->addClassMap(ClassMapGenerator::createMap($project . '/' . $directory));
        }

        $fixtureLoader->register();
        chdir($project);
        putenv('AI_OLYMPUS_PHPSTAN_BASE=' . $base);

        try {
            $malformedMethod = new ClassMethod('malformed', [
                'params' => [new Param(new Expr\Error())],
                'stmts' => [new Return_(new Expr\MethodCall(new Expr\Variable('records'), 'load'))],
            ]);
            $collector = new ForwardingMethodDeclarationCollector(new ExternalMethodContract(new ChangedLineManifest(), []));

            $scope = (new ForwardingMethodCollectorScopeStub('make'))->make();

            expect($collector->processNode($malformedMethod, $scope))->toBeNull();

            $unscopedMethod = new ClassMethod('unscoped', [
                'stmts' => [new Return_(new Expr\MethodCall(new Expr\Variable('records'), 'load'))],
            ]);
            $expressionMethod = new ClassMethod('expression', [
                'stmts' => [new Expression(new Expr\MethodCall(new Expr\Variable('records'), 'load'))],
            ]);

            expect($collector->processNode($unscopedMethod, $scope))->toBeNull()
                ->and($collector->processNode($expressionMethod, $scope))->toBeNull();

            $paths = array_map(
                static fn (string $file): string => getcwd() . '/' . $file,
                [
                    'app/Records.php', 'app/GroupReport.php', 'app/OtherReport.php', 'app/global.php', 'app/NamespacedReport.php',
                    'tests/GroupReportTest.php',
                ],
            );
            $identifiers = array_map(
                static function (array $diagnostic): string {
                    $identifier = $diagnostic[2] ?? null;

                    if (!is_string($identifier)) {
                        throw new UnexpectedValueException('Changed-code diagnostics have an invalid identifier.');
                    }

                    return $identifier;
                },
                ChangedCodeRuleAnalysis::diagnostics($paths),
            );

            expect($identifiers)->toContain('aiOlympus.forwardingMethod')
                ->and(array_count_values($identifiers)['aiOlympus.forwardingMethod'])->toBe(2)
                ->and($identifiers)->toContain('aiOlympus.callableParameterLimit');
        } finally {
            $fixtureLoader->unregister();
            chdir((string) $original);
            putenv($previousBase === false ? 'AI_OLYMPUS_PHPSTAN_BASE' : 'AI_OLYMPUS_PHPSTAN_BASE=' . $previousBase);
        }

        $process = new Process(
            [PHP_BINARY, $project . '/phpstan.phar', 'analyse', '--no-progress', '--error-format=json', '--autoload-file=' . $project . '/autoload.php'],
            $project,
            ['AI_OLYMPUS_PHPSTAN_BASE' => $base],
        );
        $process->run();
        expect($process->getOutput())->toBeJson($process->getErrorOutput());
        /** @var array{files: array<string, array{messages: list<array{message: string, identifier: string, ignorable: bool}>}>} $result */
        $result = json_decode($process->getOutput(), associative: true, flags: JSON_THROW_ON_ERROR);
        $files = $result['files'];
        $file = array_key_first($files);
        $messages = $file === null ? [] : $files[$file]['messages'];

        $diagnostics = array_column($messages, 'message');
        $recordsMessage = 'PHP standard: Records::byGroup only forwards one call and removes no repetition '
            . 'because every production caller is in GroupReport. '
            . 'Call the forwarded method directly, or make this a private method of GroupReport when it repeats there.';
        $negativeMessage = 'PHP standard: Records::negative only forwards one call and removes no repetition '
            . 'because every production caller is in GroupReport. '
            . 'Call the forwarded method directly, or make this a private method of GroupReport when it repeats there.';
        $parameterLimitMessage = 'PHP standard: a callable takes at most four parameters. Replace the long parameter list with a dedicated typed object.';
        expect($process->getExitCode())->toBe(1)
            ->and($file)->toEndWith('/app/Records.php')
            ->and($messages)->toHaveCount(3)
            ->and($diagnostics)->toContain($recordsMessage)
            ->and($diagnostics)->toContain($negativeMessage)
            ->and($diagnostics)->toContain($parameterLimitMessage)
            ->and($messages[0]['identifier'])->toBe('aiOlympus.forwardingMethod')
            ->and($messages[0]['ignorable'])->toBeFalse();
    } finally {
        installerRemoveDirectory($project);
    }
});
