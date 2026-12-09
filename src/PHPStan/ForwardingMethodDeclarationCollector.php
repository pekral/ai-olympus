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
        if (!$this->forwardsOneCall($node)) {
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
        $call = $this->call($method);

        return ($call instanceof Expr\MethodCall
            || $call instanceof Expr\NullsafeMethodCall
            || $call instanceof Expr\StaticCall
            || $call instanceof Expr\FuncCall)
            && !$call->isFirstClassCallable()
            && !$this->hasNestedReceiverCall($call)
            && $this->argumentsAreForwarded($call, $method);
    }

    private function hasNestedReceiverCall(Expr\CallLike $call): bool
    {
        if ($call instanceof Expr\MethodCall || $call instanceof Expr\NullsafeMethodCall) {
            return $call->var instanceof Expr\CallLike;
        }

        return $call instanceof Expr\StaticCall && $call->class instanceof Expr\CallLike;
    }

    private function call(ClassMethod $method): ?Expr
    {
        if ($method->isAbstract() || str_starts_with($method->name->toLowerString(), '__')) {
            return null;
        }

        if (count($method->stmts ?? []) !== 1) {
            return null;
        }

        $statement = $method->stmts[0];

        return match (true) {
            $statement instanceof Stmt\Return_ => $statement->expr,
            $statement instanceof Stmt\Expression => $statement->expr,
            default => null,
        };
    }

    private function argumentsAreForwarded(Expr\CallLike $call, ClassMethod $method): bool
    {
        $parameters = $this->parameters($method);

        if ($parameters === null) {
            return false;
        }

        foreach ($call->getArgs() as $argument) {
            if ($argument->unpack || !$this->isForwardedArgument($argument->value, $parameters)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, true>|null
     */
    private function parameters(ClassMethod $method): ?array
    {
        $parameters = [];

        foreach ($method->params as $parameter) {
            if (!$parameter->var instanceof Expr\Variable || !is_string($parameter->var->name)) {
                return null;
            }

            $parameters[$parameter->var->name] = true;
        }

        return $parameters;
    }

    /**
     * @param array<string, true> $parameters
     */
    private function isForwardedArgument(Expr $argument, array $parameters): bool
    {
        if ($argument instanceof Expr\Variable && is_string($argument->name)) {
            return isset($parameters[$argument->name]);
        }

        return $this->isFixedValue($argument);
    }

    private function isFixedArrayItem(Node\ArrayItem $item): bool
    {
        if ($item->key instanceof Expr && !$this->isFixedValue($item->key)) {
            return false;
        }

        return $this->isFixedValue($item->value);
    }

    private function isFixedValue(Expr $value): bool
    {
        if ($value instanceof Node\Scalar\String_
            || $value instanceof Node\Scalar\LNumber
            || $value instanceof Node\Scalar\DNumber
            || $value instanceof Expr\ConstFetch
        ) {
            return true;
        }

        if ($value instanceof Expr\UnaryMinus) {
            return $value->expr instanceof Node\Scalar\LNumber || $value->expr instanceof Node\Scalar\DNumber;
        }

        if ($value instanceof Expr\ClassConstFetch) {
            return $value->class instanceof Node\Name && $value->name instanceof Node\Identifier;
        }

        if (!$value instanceof Expr\Array_) {
            return false;
        }

        return $this->isFixedArray($value);
    }

    private function isFixedArray(Expr\Array_ $value): bool
    {
        foreach ($value->items as $item) {
            if ($item === null || $item->unpack || !$this->isFixedArrayItem($item)) {
                return false;
            }
        }

        return true;
    }

}
