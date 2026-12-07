<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\ClassMethod;
use PHPStan\Analyser\Scope;
use PHPStan\Collectors\Collector;
use PHPStan\Reflection\ClassReflection;

/**
 * @implements \PHPStan\Collectors\Collector<\PhpParser\Node\Stmt\ClassMethod, array{class: string, method: string, file: string, line: int, end: int, required: bool}>
 */
final readonly class ForwardingMethodDeclarationCollector implements Collector
{

    public function __construct(private ExternalMethodContract $contracts) {}

    public function getNodeType(): string
    {
        return ClassMethod::class;
    }

    public function processNode(Node $node, Scope $scope): ?array
    {
        if (!$node instanceof ClassMethod || !$scope->isInClass() || !$this->forwardsOneCall($node)) {
            return null;
        }

        $class = $scope->getClassReflection();

        if (!$class instanceof ClassReflection) {
            return null;
        }

        return [
            'class' => $class->getName(),
            'end' => $node->getEndLine(),
            'file' => $scope->getFile(),
            'line' => $node->getStartLine(),
            'method' => $node->name->toString(),
            'required' => $this->contracts->requires($node, $class),
        ];
    }

    private function forwardsOneCall(ClassMethod $method): bool
    {
        if ($method->isAbstract() || str_starts_with($method->name->toLowerString(), '__') || count($method->stmts ?? []) !== 1) {
            return false;
        }

        $statement = $method->stmts[0];
        $call = $statement instanceof Stmt\Return_ ? $statement->expr : ($statement instanceof Stmt\Expression ? $statement->expr : null);

        if (!$call instanceof Expr\CallLike || $call->isFirstClassCallable()) {
            return false;
        }

        $parameters = [];

        foreach ($method->params as $parameter) {
            if (!$parameter->var instanceof Expr\Variable || !is_string($parameter->var->name)) {
                return false;
            }

            $parameters[$parameter->var->name] = true;
        }

        foreach ($call->getArgs() as $argument) {
            if ($argument->unpack || !$this->isForwardedArgument($argument->value, $parameters)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, true> $parameters
     */
    private function isForwardedArgument(Expr $argument, array $parameters): bool
    {
        if ($argument instanceof Expr\Variable && is_string($argument->name)) {
            return isset($parameters[$argument->name]);
        }

        if ($argument instanceof Node\Scalar || $argument instanceof Expr\ConstFetch || $argument instanceof Expr\ClassConstFetch) {
            return true;
        }

        if (!$argument instanceof Expr\Array_) {
            return false;
        }

        foreach ($argument->items as $item) {
            if ($item === null || $item->unpack || !$this->isFixedArrayItem($item)) {
                return false;
            }
        }

        return true;
    }

    private function isFixedArrayItem(Expr\ArrayItem $item): bool
    {
        return (!$item->key instanceof Expr || $this->isFixedValue($item->key)) && $this->isFixedValue($item->value);
    }

    private function isFixedValue(Expr $value): bool
    {
        if ($value instanceof Node\Scalar || $value instanceof Expr\ConstFetch || $value instanceof Expr\ClassConstFetch) {
            return true;
        }

        if (!$value instanceof Expr\Array_) {
            return false;
        }

        foreach ($value->items as $item) {
            if ($item === null || $item->unpack || !$this->isFixedArrayItem($item)) {
                return false;
            }
        }

        return true;
    }

}
