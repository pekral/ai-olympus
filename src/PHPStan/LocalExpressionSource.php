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
 * Resolve local assignments inside the access call's own statement block.
 */
final readonly class LocalExpressionSource
{

    public function __construct(private Parser $parser, private ChangedLineManifest $manifest) {}

    public function changedClosure(?Expr $source, Expr\CallLike $call, Scope $scope): ?Expr
    {
        if ($source instanceof Expr\Variable && is_string($source->name)) {
            $source = $this->preceding($this->statements($call, $scope), $call, $source->name);
        }

        return $source instanceof Expr && ($this->changed($call, $scope) || $this->changed($source, $scope)) ? $source : null;
    }

    public function reflectionChanged(Expr\MethodCall $call, Scope $scope): bool
    {
        if ($this->changed($call, $scope)) {
            return true;
        }

        $source = $call->var;
        $classReceiver = false;
        $before = static fn (Stmt $item): bool => $item->getEndFilePos() < $call->getStartFilePos();
        $statements = array_filter($this->statements($call, $scope), $before);

        while ($statements !== [] && $source instanceof Expr) {
            if (!$classReceiver && $source instanceof Expr\MethodCall && ReflectedMemberType::classLookupKind($source) !== null) {
                $source = $source->var;
                $classReceiver = true;
            }

            $source = $this->previousValue(array_pop($statements), $source);

            if ($this->changedProducer($source, $classReceiver, $scope)) {
                return true;
            }
        }

        return false;
    }

    private function changedProducer(?Expr $source, bool $classReceiver, Scope $scope): bool
    {
        return $source instanceof Expr && $this->changed($source, $scope) && (!$classReceiver || ReflectedMemberType::isClassReflection($source, $scope));
    }

    private function previousValue(Stmt $statement, Expr $variable): ?Expr
    {
        if (!$variable instanceof Expr\Variable || !is_string($variable->name)) {
            return null;
        }

        $name = $variable->name;
        $expr = $statement instanceof Stmt\Expression ? $statement->expr : null;
        $assigned = $this->assignedTo($expr, $name);

        if ($assigned instanceof Expr) {
            return $assigned;
        }

        // A method receiver retains its identity. An occurrence in an argument may be passed by reference.
        $finder = new NodeFinder();
        $receivers = [];

        foreach ($finder->findInstanceOf($statement, Expr\MethodCall::class) as $call) {
            $receivers[spl_object_id($call->var)] = true;
        }

        $matches = static fn (Node $item): bool => $item instanceof Expr\Variable && $item->name === $name && !isset($receivers[spl_object_id($item)]);

        return $finder->findFirst($statement, $matches) instanceof Node ? null : $variable;
    }

    private function changed(Expr $source, Scope $scope): bool
    {
        $file = $scope->getTraitReflection()?->getFileName() ?? $scope->getFile();

        return $this->manifest->intersects($file, $source->getStartLine(), $source->getEndLine());
    }

    /**
     * @return array<\PhpParser\Node\Stmt>
     */
    private function statements(Expr\CallLike $call, Scope $scope): array
    {
        $tree = $this->parser->parseFile($scope->getTraitReflection()?->getFileName() ?? $scope->getFile());
        $containers = (new NodeFinder())->find($tree, static fn (Node $node): bool => $node->getStartFilePos() <= $call->getStartFilePos()
            && $call->getEndFilePos() <= $node->getEndFilePos());

        foreach (array_reverse($containers) as $container) {
            if (property_exists($container, 'stmts') && is_array($container->stmts)) {
                return array_filter($container->stmts, static fn (mixed $node): bool => $node instanceof Stmt);
            }
        }

        return $tree;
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
