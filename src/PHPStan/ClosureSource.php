<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PHPStan\Analyser\Scope;
use PHPStan\Parser\Parser;

/**
 * Resolve a local closure assignment only when it immediately precedes the binding in the same block.
 */
final readonly class ClosureSource
{

    public function __construct(private Parser $parser) {}

    public function resolve(?Expr $source, Expr\CallLike $call, Scope $scope): ?Expr
    {
        if (!$source instanceof Expr\Variable || !is_string($source->name)) {
            return $source;
        }

        $tree = $this->parser->parseFile($scope->getTraitReflection()?->getFileName() ?? $scope->getFile());
        $containers = (new NodeFinder())->find($tree, static fn (Node $node): bool => $node->getStartFilePos() <= $call->getStartFilePos()
            && $call->getEndFilePos() <= $node->getEndFilePos());

        foreach (array_reverse($containers) as $container) {
            if (property_exists($container, 'stmts') && is_array($container->stmts)) {
                return $this->preceding($container->stmts, $call, $source->name);
            }
        }

        return $this->preceding($tree, $call, $source->name);
    }

    /**
     * @param array<mixed> $statements
     */
    private function preceding(array $statements, Expr\CallLike $call, string $name): ?Expr
    {
        $previous = null;

        foreach ($statements as $statement) {
            $expr = $statement instanceof Stmt\Expression || $statement instanceof Stmt\Return_ ? $statement->expr : null;

            if ($this->isBindingCall($expr, $call)) {
                return $previous;
            }

            $previous = $this->assignedTo($expr, $name);
        }

        return null;
    }

    private function assignedTo(?Expr $expr, string $name): ?Expr
    {
        return $expr instanceof Expr\Assign && $expr->var instanceof Expr\Variable && $expr->var->name === $name ? $expr->expr : null;
    }

    private function isBindingCall(?Expr $expr, Expr\CallLike $call): bool
    {
        $value = $expr instanceof Expr\Assign ? $expr->expr : $expr;

        if ($value instanceof Expr\FuncCall && $value->name instanceof Expr) {
            $value = $value->name;
        }

        return $value instanceof Expr && $value->getStartFilePos() === $call->getStartFilePos() && $value->getEndFilePos() === $call->getEndFilePos();
    }

}
