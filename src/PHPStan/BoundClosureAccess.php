<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitorAbstract;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Type\ObjectType;
use ReflectionClassConstant;
use ReflectionMethod;
use ReflectionProperty;

final class BoundClosureAccess extends NodeVisitorAbstract
{

    /**
     * @var array<string,bool>
     */
    private array $captures = [];

    private bool $found = false;

    private function __construct(
        private readonly Expr\Closure|Expr\ArrowFunction $closure,
        private readonly ClassReflection $class,
        private readonly Scope $scope,
        private readonly bool $thisIsBound,
    ) {
        foreach ($closure->getParams() as $parameter) {
            if ($parameter->var instanceof Expr\Variable && is_string($parameter->var->name)) {
                $this->captures[$parameter->var->name] = false;
            }
        }

        foreach ($closure instanceof Expr\Closure ? $closure->uses : [] as $use) {
            if (is_string($use->var->name)) {
                $this->captures[$use->var->name] = !$use->byRef;
            }
        }
    }

    public function enterNode(Node $node): ?int
    {
        if ($node instanceof Node\Stmt\ClassLike || $node instanceof Node\FunctionLike) {
            return NodeVisitor::DONT_TRAVERSE_CHILDREN;
        }

        if ($this->accessesMember($node)) {
            $this->found = true;

            return NodeVisitor::STOP_TRAVERSAL;
        }

        return null;
    }

    public static function reachesPrivate(?Expr $closure, ?Expr $object, ?Expr $binding, Scope $scope): bool
    {
        if ((!$closure instanceof Expr\Closure && !$closure instanceof Expr\ArrowFunction) || !$binding instanceof Expr) {
            return false;
        }

        $classes = $scope->getType($binding)->getObjectTypeOrClassStringObjectType()->getObjectClassReflections();

        if (count($classes) !== 1) {
            return false;
        }

        $matches = $object instanceof Expr && (new ObjectType($classes[0]->getName()))->isSuperTypeOf($scope->getType($object))->yes();
        $visitor = new self($closure, $classes[0], $scope, $matches);
        (new NodeTraverser($visitor))->traverse($closure->getStmts());

        return $visitor->found;
    }

    private function accessesMember(Node $access): bool
    {
        if ($access instanceof Expr\MethodCall || $access instanceof Expr\PropertyFetch) {
            $kind = $access instanceof Expr\MethodCall ? ReflectionMethod::class : ReflectionProperty::class;
            $bound = $this->receiverIsBound($access->var);
        } elseif ($access instanceof Expr\StaticCall || $access instanceof Expr\StaticPropertyFetch || $access instanceof Expr\ClassConstFetch) {
            $kind = match (true) {
                $access instanceof Expr\StaticCall => ReflectionMethod::class,
                $access instanceof Expr\StaticPropertyFetch => ReflectionProperty::class,
                default => ReflectionClassConstant::class,
            };
            $bound = $this->isBoundClass($access->class);
        } else {
            return false;
        }

        return $bound && $access->name instanceof Node\Identifier && ReflectedMemberType::isPrivate($this->class, $access->name->name, $kind);
    }

    private function isBoundClass(Node $class): bool
    {
        return $class instanceof Node\Name && in_array(
            strtolower($class->toString()),
            ['static', 'self', strtolower($this->class->getName())],
            strict: true,
        );
    }

    private function receiverIsBound(Expr $receiver): bool
    {
        if (!$receiver instanceof Expr\Variable || !is_string($receiver->name)) {
            return false;
        }

        if ($receiver->name === 'this') {
            return $this->thisIsBound;
        }

        $captured = $this->captures[$receiver->name] ?? $this->closure instanceof Expr\ArrowFunction;

        return $captured && (new ObjectType($this->class->getName()))->isSuperTypeOf($this->scope->getType($receiver))->yes();
    }

}
