<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;

/**
 * @implements \PHPStan\Collectors\Collector<\PhpParser\Node\Expr\Array_, list<array{class: string, method: string, caller: string|null}>>
 */
final readonly class ForwardingMethodCallbackCollector implements Collector
{

    public function __construct(private ChangedLineManifest $manifest) {}

    public function getNodeType(): string
    {
        return Expr\Array_::class;
    }

    public function processNode(Node $node, Scope $scope): ?array
    {
        if (!$node instanceof Expr\Array_ || $this->manifest->isTestFile($scope->getFile()) || count($node->items) !== 2) {
            return null;
        }

        [$receiver, $method] = $node->items;

        if ($receiver === null || $method === null || !$method->value instanceof Node\Scalar\String_) {
            return null;
        }

        $caller = $scope->isInClass() ? $scope->getClassReflection()?->getName() : null;
        $calls = [];

        foreach ($this->classes($receiver->value, $scope) as $class) {
            $call = ForwardingCall::from($class, strtolower($method->value->value), $caller, $scope);

            if ($call !== null) {
                $calls[] = $call;
            }
        }

        return $calls === [] ? null : $calls;
    }

    /**
     * @return list<\PHPStan\Reflection\ClassReflection>
     */
    private function classes(Expr $receiver, Scope $scope): array
    {
        if ($receiver instanceof Expr\ClassConstFetch && $receiver->class instanceof Node\Name && strtolower($receiver->name->toString()) === 'class') {
            return $scope->resolveTypeByName($receiver->class)->getObjectClassReflections();
        }

        return $scope->getType($receiver)->getObjectClassReflections();
    }

}
