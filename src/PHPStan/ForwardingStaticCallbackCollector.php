<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus\PHPStan;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;

/**
 * @implements \PHPStan\Collectors\Collector<\PhpParser\Node\Scalar\String_, list<array{class: string, method: string, caller: string|null}>>
 */
final readonly class ForwardingStaticCallbackCollector implements Collector
{

    public function __construct(private ChangedLineManifest $manifest) {}

    public function getNodeType(): string
    {
        return Node\Scalar\String_::class;
    }

    public function processNode(Node $node, Scope $scope): ?array
    {
        if ($this->manifest->isTestFile($scope->getFile())) {
            return null;
        }

        [$class, $method] = array_pad(explode('::', $node->value, 2), 2, value: null);

        if (!is_string($class) || !is_string($method) || $class === '' || $method === '') {
            return null;
        }

        return ForwardingCall::collect(
            $scope->resolveTypeByName(new Node\Name\FullyQualified($class))->getObjectClassReflections(),
            strtolower($method),
            $scope->isInClass() ? $scope->getClassReflection()->getName() : null,
            $scope,
        );
    }

}
