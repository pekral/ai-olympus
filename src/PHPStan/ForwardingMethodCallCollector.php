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
        if ((!$node instanceof Expr\MethodCall && !$node instanceof Expr\StaticCall)
            || !$node->name instanceof Node\Identifier || $this->manifest->isTestFile($scope->getFile())
        ) {
            return null;
        }

        $classes = $node instanceof Expr\MethodCall
            ? $scope->getType($node->var)->getObjectClassReflections()
            : ($node->class instanceof Node\Name ? $scope->resolveTypeByName($node->class)->getObjectClassReflections() : []);
        $caller = $scope->isInClass() ? $scope->getClassReflection()?->getName() : null;
        $calls = [];

        foreach ($classes as $class) {
            $call = ForwardingCall::from($class, $node->name->toLowerString(), $caller, $scope);

            if ($call !== null) {
                $calls[] = $call;
            }
        }

        return $calls === [] ? null : $calls;
    }

}
