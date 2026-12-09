<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;

/**
 * @implements \PHPStan\Collectors\Collector<\PhpParser\Node\Expr\CallLike, list<array{class: string, method: string, caller: string|null}>>
 */
final readonly class ForwardingMethodCallCollector implements Collector
{

    public function __construct(private ChangedLineManifest $manifest) {}

    public function getNodeType(): string
    {
        return Expr\CallLike::class;
    }

    public function processNode(Node $node, Scope $scope): ?array
    {
        if ($this->manifest->isTestFile($scope->getFile())) {
            return null;
        }

        $method = $this->method($node);

        if ($method === null
            || (!$node instanceof Expr\MethodCall && !$node instanceof Expr\NullsafeMethodCall && !$node instanceof Expr\StaticCall)
        ) {
            return null;
        }

        return ForwardingCall::collect(
            $this->classes($node, $scope),
            $method,
            $scope->isInClass() ? $scope->getClassReflection()->getName() : null,
            $scope,
        );
    }

    private function method(Node $node): ?string
    {
        if ((!$node instanceof Expr\MethodCall
            && !$node instanceof Expr\NullsafeMethodCall
            && !$node instanceof Expr\StaticCall)
            || !$node->name instanceof Node\Identifier
        ) {
            return null;
        }

        return $node->name->toLowerString();
    }

    /**
     * @return list<\PHPStan\Reflection\ClassReflection>
     */
    private function classes(Expr\MethodCall|Expr\NullsafeMethodCall|Expr\StaticCall $node, Scope $scope): array
    {
        if ($node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall) {
            return $scope->getType($node->var)->getObjectClassReflections();
        }

        if ($node->class instanceof Node\Name) {
            return $scope->resolveTypeByName($node->class)->getObjectClassReflections();
        }

        $type = $scope->getType($node->class);
        $classes = [
            ...$type->getObjectClassReflections(),
            ...$type->getClassStringObjectType()->getObjectClassReflections(),
        ];

        foreach ($type->getConstantStrings() as $class) {
            $classes = [...$classes, ...$scope->resolveTypeByName(new Node\Name\FullyQualified($class->getValue()))->getObjectClassReflections()];
        }

        return $classes;
    }

}
