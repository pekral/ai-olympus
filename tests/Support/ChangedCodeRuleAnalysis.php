<?php

declare(strict_types = 1);

namespace Tests\Support;

use Pekral\AiOlympus\PHPStan\CallableParameterLimitRule;
use Pekral\AiOlympus\PHPStan\ChangedLineManifestRule;
use Pekral\AiOlympus\PHPStan\ForwardingMethodCallbackCollector;
use Pekral\AiOlympus\PHPStan\ForwardingMethodCallCollector;
use Pekral\AiOlympus\PHPStan\ForwardingMethodDeclarationCollector;
use Pekral\AiOlympus\PHPStan\ForwardingMethodRule;
use Pekral\AiOlympus\PHPStan\ForwardingStaticCallbackCollector;
use Pekral\AiOlympus\PHPStan\MethodParameterLimitRule;
use Pekral\AiOlympus\PHPStan\PrivateTestAccessRule;
use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends \PHPStan\Testing\RuleTestCase<\PHPStan\Rules\Rule<*>>
 */
final class ChangedCodeRuleAnalysis extends RuleTestCase
{

    /**
     * @var class-string<\PHPStan\Rules\Rule<*>>
     */
    private string $ruleClass;

    /**
     * @param list<string> $files
     * @return list<array{string,int|null,string|null}>
     */
    public static function diagnostics(array $files): array
    {
        $errors = [];
        $rules = [
            CallableParameterLimitRule::class,
            MethodParameterLimitRule::class,
            PrivateTestAccessRule::class,
            ChangedLineManifestRule::class,
            ForwardingMethodRule::class,
        ];

        foreach ($rules as $rule) {
            $case = new self('analyse');
            $case->ruleClass = $rule;

            foreach ($case->gatherAnalyserErrors($files) as $error) {
                $errors[] = [basename($error->getFile()), $error->getLine(), $error->getIdentifier()];
            }
        }

        sort($errors);

        return $errors;
    }

    /**
     * @return list<array{string,int,string}>
     */
    public static function expected(string $fixture): array
    {
        $expected = [
            ['Éxisting.php', 3, 'aiOlympus.callableParameterLimit'],
            ['Éxisting.php', 8, 'aiOlympus.privateTestAccess'],
            ['Éxisting.php', 14, 'aiOlympus.privateTestAccess'],
            ['Éxisting.php', 16, 'aiOlympus.privateTestAccess'],
            ['Éxisting.php', 18, 'aiOlympus.privateTestAccess'],
            ['Reflection.php', 6, 'aiOlympus.privateTestAccess'],
            ['Reflection.php', 9, 'aiOlympus.privateTestAccess'],
            ['Calculate.php', 4, 'aiOlympus.callableParameterLimit'],
        ];

        foreach (explode("\n", $fixture) as $index => $line) {
            if (str_ends_with($line, '// private')) {
                $expected[] = ['Rules.php', $index + 1, 'aiOlympus.privateTestAccess'];
            } elseif (str_ends_with($line, '// long')) {
                $expected[] = ['Rules.php', $index + 1, 'aiOlympus.callableParameterLimit'];
            }
        }

        sort($expected);

        return $expected;
    }

    public static function getAdditionalConfigFiles(): array
    {
        return [
            ...parent::getAdditionalConfigFiles(),
            getcwd() . '/phpstan.neon',
        ];
    }

    protected function getRule(): Rule
    {
        return self::getContainer()->getByType($this->ruleClass);
    }

    /**
     * @return list<\PHPStan\Collectors\Collector<\PhpParser\Node, mixed>>
     */
    protected function getCollectors(): array
    {
        if ($this->ruleClass !== ForwardingMethodRule::class) {
            return [];
        }

        return [
            self::getContainer()->getByType(ForwardingMethodDeclarationCollector::class),
            self::getContainer()->getByType(ForwardingMethodCallCollector::class),
            self::getContainer()->getByType(ForwardingMethodCallbackCollector::class),
            self::getContainer()->getByType(ForwardingStaticCallbackCollector::class),
        ];
    }

}
