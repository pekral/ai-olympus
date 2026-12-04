<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus\PHPStan;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleError;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * @implements \PHPStan\Rules\Rule<\PhpParser\Node\FunctionLike>
 */
final readonly class CallableParameterLimitRule implements Rule
{

    public function __construct(private ChangedLineManifest $manifest) {}

    public function getNodeType(): string
    {
        return Node\FunctionLike::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if ($node instanceof Node\Stmt\ClassMethod) {
            // The class-level rule checks methods with their class contracts.
            return [];
        }

        $file = $scope->getTraitReflection()?->getFileName() ?? $scope->getFile();

        return $this->applies($node, $file) ? [self::diagnostic($node)] : [];
    }

    public function applies(Node\FunctionLike $node, string $file): bool
    {
        return count($node->getParams()) > 4 && $this->manifest->intersects($file, $node->getStartLine(), $node->getEndLine());
    }

    /**
     * @return \PHPStan\Rules\RuleError&\PHPStan\Rules\IdentifierRuleError&\PHPStan\Rules\LineRuleError
     */
    public static function diagnostic(Node\FunctionLike $node): RuleError
    {
        return RuleErrorBuilder::message(
            'PHP standard: a callable takes at most four parameters. Replace the long parameter list with a dedicated typed object.',
        )
            ->identifier('aiOlympus.callableParameterLimit')->line($node->getStartLine())->nonIgnorable()->build();
    }

}
