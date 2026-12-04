<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus\PHPStan;

use DateTimeInterface;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Parser\Parser;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ReflectionProvider;
use Throwable;

/**
 * Recognises field declarations and pure methods from source without executing project code.
 */
final readonly class DataCarrier
{

    public function __construct(private ReflectionProvider $reflection, private Parser $parser, private ExternalMethodContract $contracts) {}

    /**
     * @param array<string, true> $visiting
     * @return list<string>|null
     */
    public function fields(Stmt\ClassLike $node, ClassReflection $class, DependencyTracker $dependencies, array $visiting = []): ?array
    {
        $visiting[$class->getName()] = true;
        $methods = $this->methods($node, $class, $dependencies);
        $constructor = $methods['__construct'] ?? null;

        if ($methods === null || !$constructor instanceof ClassMethod) {
            return null;
        }

        foreach ($methods as $method) {
            if (!$this->isDataMethod($method, $class)) {
                return null;
            }
        }

        return $this->promotedFields($constructor, $dependencies, $visiting);
    }

    public function isCopyOrFactory(Stmt\ClassMethod $method, ClassReflection $class): bool
    {
        if (!$method->isStatic() && !str_starts_with($method->name->toLowerString(), 'with')) {
            return false;
        }

        if ($method->returnType instanceof Node\Name && $this->isOwnClass($method->returnType, $class)) {
            $creation = fn (Node $item): bool => $this->buildsOwnValue($item, $class);

            return (new NodeFinder())->findFirst($method->stmts ?? [], $creation) instanceof Node;
        }

        $returns = (new NodeFinder())->findInstanceOf($method->stmts ?? [], Stmt\Return_::class);

        foreach ($returns as $return) {
            if (!$return->expr instanceof Expr\New_ || !$return->expr->class instanceof Node\Name || !$this->isOwnClass($return->expr->class, $class)) {
                return false;
            }
        }

        return $returns !== [];
    }

    /**
     * @return array<string,\PhpParser\Node\Stmt\ClassMethod>|null
     */
    private function methods(Stmt\ClassLike $node, ClassReflection $class, DependencyTracker $dependencies): ?array
    {
        $methods = [];

        foreach ($node->getMethods() as $method) {
            $methods[$method->name->toLowerString()] = $method;
        }

        $sources = $class->getTraits();
        $parent = $class->getParentClass();

        if ($parent instanceof ClassReflection) {
            $sources[] = $parent;
        }

        foreach ($sources as $source) {
            $declaration = $this->declaration($source, $dependencies);
            $inherited = !$declaration instanceof ClassLike ? null : $this->methods($declaration, $source, $dependencies);

            if ($inherited === null) {
                return null;
            }

            $methods += $inherited;
        }

        return $methods;
    }

    /**
     * @param array<string,true> $visiting
     * @return list<string>|null
     */
    private function promotedFields(Stmt\ClassMethod $constructor, DependencyTracker $dependencies, array $visiting): ?array
    {
        $fields = [];

        foreach ($constructor->params as $param) {
            if (!$param->isPromoted() || !$param->var instanceof Expr\Variable || !is_string($param->var->name)
                || !$this->isDataType($param->type, $dependencies, $visiting)
            ) {
                return null;
            }

            $fields[] = $param->var->name;
        }

        return $fields;
    }

    private function isDataMethod(Stmt\ClassMethod $method, ClassReflection $class): bool
    {
        if ($method->isPublic() && $method->name->toLowerString() !== '__construct'
            && !$this->isCopyOrFactory($method, $class) && !$this->isGetter($method)
            && (!in_array($method->name->toLowerString(), ['jsonserialize', 'toarray'], strict: true) || !$this->contracts->fixes($method, $class))
        ) {
            return false;
        }

        $copy = $this->localCopy($method);
        $effect = fn (Node $item): bool => $this->hasEffect($item, $class, $copy);

        return !(new NodeFinder())->findFirst($method->stmts ?? [], $effect) instanceof Node;
    }

    private function isGetter(Stmt\ClassMethod $method): bool
    {
        if ($method->isStatic() || ($method->params !== [] && !in_array($method->name->toLowerString(), ['equals', 'format'], strict: true))) {
            return false;
        }

        $returns = (new NodeFinder())->findInstanceOf($method->stmts ?? [], Stmt\Return_::class);
        $ownMember = $this->readsOwnMember(...);

        foreach ($returns as $return) {
            if ($return->expr !== null && (new NodeFinder())->findFirst($return->expr, $ownMember) instanceof Node) {
                return true;
            }
        }

        return false;
    }

    private function readsOwnMember(Node $child): bool
    {
        return ($child instanceof Expr\PropertyFetch || $child instanceof Expr\MethodCall)
            && $child->var instanceof Expr\Variable && $child->var->name === 'this';
    }

    /**
     * @param array<string, true> $visiting
     */
    private function isDataType(?Node $type, DependencyTracker $dependencies, array $visiting): bool
    {
        if ($type instanceof Node\NullableType) {
            return $this->isDataType($type->type, $dependencies, $visiting);
        }

        if ($type instanceof Node\UnionType || $type instanceof Node\IntersectionType) {
            return $this->allDataTypes($type->types, $dependencies, $visiting);
        }

        if ($type instanceof Node\Identifier) {
            return in_array(strtolower($type->toString()), ['int', 'float', 'string', 'bool', 'array', 'null', 'true', 'false'], strict: true);
        }

        return $type instanceof Node\Name && $this->isDataClass($type, $dependencies, $visiting);
    }

    /**
     * @param array<\PhpParser\Node> $types
     * @param array<string,true> $visiting
     */
    private function allDataTypes(array $types, DependencyTracker $dependencies, array $visiting): bool
    {
        foreach ($types as $member) {
            if (!$this->isDataType($member, $dependencies, $visiting)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string,true> $visiting
     */
    private function isDataClass(Node\Name $type, DependencyTracker $dependencies, array $visiting): bool
    {
        if (isset($visiting[$type->toString()]) || in_array(strtolower($type->toString()), ['self', 'static'], strict: true)) {
            return true;
        }

        if (!$this->reflection->hasClass($type->toString())) {
            return false;
        }

        $class = $this->reflection->getClass($type->toString());

        if ($class->isEnum() || $class->is(DateTimeInterface::class)) {
            return true;
        }

        $declaration = $this->declaration($class, $dependencies);

        return $declaration instanceof Stmt\Class_ && $this->fields($declaration, $class, $dependencies, $visiting) !== null;
    }

    private function declaration(ClassReflection $class, DependencyTracker $dependencies): ?Stmt\ClassLike
    {
        $file = $class->getFileName();

        if ($class->isBuiltin() || $file === null) {
            return null;
        }

        $dependencies->trackFileDependency($file);
        $declaration = (new NodeFinder())->findFirst(
            $this->parser->parseFile($file),
            static fn (Node $child): bool => $child instanceof Stmt\ClassLike && $child->namespacedName?->toString() === $class->getName(),
        );

        return $declaration instanceof Stmt\ClassLike ? $declaration : null;
    }

    private function buildsOwnValue(Node $item, ClassReflection $class): bool
    {
        if ($item instanceof Expr\Clone_) {
            return $item->expr instanceof Expr\Variable && $item->expr->name === 'this';
        }

        if ($item instanceof Expr\MethodCall) {
            return $item->var instanceof Expr\Variable && $item->var->name === 'this' && $item->name instanceof Node\Identifier
                && str_starts_with($item->name->toLowerString(), 'with');
        }

        return ($item instanceof Expr\New_ || $item instanceof Expr\StaticCall)
            && $item->class instanceof Node\Name && $this->isOwnClass($item->class, $class);
    }

    private function isOwnClass(Node\Name $name, ClassReflection $class): bool
    {
        return in_array(strtolower($name->toString()), ['static', 'self', strtolower($class->getName())], strict: true);
    }

    private function localCopy(Stmt\ClassMethod $method): ?string
    {
        $first = $method->stmts[0] ?? null;

        if (!str_starts_with($method->name->toLowerString(), 'with') || !$first instanceof Stmt\Expression
            || !$first->expr instanceof Expr\Assign || !$first->expr->expr instanceof Expr\Clone_
            || !$first->expr->expr->expr instanceof Expr\Variable || $first->expr->expr->expr->name !== 'this'
            || !$first->expr->var instanceof Expr\Variable || !is_string($first->expr->var->name)
        ) {
            return null;
        }

        $copy = $first->expr->var->name;
        $reassigned = (new NodeFinder())->findFirst(
            array_slice($method->stmts ?? [], 1),
            static fn (Node $item): bool => ($item instanceof Expr\Assign || $item instanceof Expr\AssignRef)
                && $item->var instanceof Expr\Variable && $item->var->name === $copy,
        );

        return !$reassigned instanceof Node ? $copy : null;
    }

    private function hasEffect(Node $item, ClassReflection $class, ?string $copy): bool
    {
        if ($item instanceof Expr\FuncCall) {
            return !$item->name instanceof Node\Name || !$this->reflection->hasFunction($item->name, namespaceAnswerer: null)
                || !$this->reflection->getFunction($item->name, namespaceAnswerer: null)->hasSideEffects()->no();
        }

        if ($item instanceof Expr\New_) {
            return !$this->isValueConstruction($item, $class);
        }

        if ($item instanceof Expr\StaticCall || $item instanceof Expr\MethodCall) {
            return !$this->isPureMethodCall($item, $class);
        }

        if ($item instanceof Expr\Assign
            || $item instanceof Expr\AssignOp
            || $item instanceof Expr\PostInc
            || $item instanceof Expr\PreInc
            || $item instanceof Expr\PostDec
            || $item instanceof Expr\PreDec
        ) {
            return !$this->isLocalWrite($item->var, $class, $copy);
        }

        return in_array($item::class, [
            Stmt\Echo_::class, Stmt\Global_::class, Stmt\Static_::class, Stmt\Unset_::class,
            Expr\AssignRef::class, Expr\Print_::class, Expr\Include_::class, Expr\Eval_::class,
            Expr\Exit_::class, Expr\ShellExec::class, Expr\Yield_::class, Expr\YieldFrom::class, Expr\NullsafeMethodCall::class,
        ], strict: true);
    }

    private function isValueConstruction(Expr\New_ $item, ClassReflection $class): bool
    {
        return $item->class instanceof Node\Name && ($this->isOwnClass($item->class, $class)
            || ($this->reflection->hasClass($item->class->toString()) && $this->reflection->getClass($item->class->toString())->is(Throwable::class)));
    }

    private function isPureMethodCall(Expr\MethodCall|Expr\StaticCall $item, ClassReflection $class): bool
    {
        if (!$item->name instanceof Node\Identifier) {
            return false;
        }

        $own = $item instanceof Expr\StaticCall
            ? $item->class instanceof Node\Name && $this->isOwnClass($item->class, $class)
            : $item->var instanceof Expr\Variable && $item->var->name === 'this';

        if ($own) {
            return $class->hasNativeMethod($item->name->name);
        }

        return $item instanceof Expr\MethodCall && $item->var instanceof Expr\PropertyFetch
            && $this->pureFieldMethod($item->var, $item->name->name, $class);
    }

    private function pureFieldMethod(Expr\PropertyFetch $field, string $method, ClassReflection $class): bool
    {
        if (!$field->var instanceof Expr\Variable || $field->var->name !== 'this' || !$field->name instanceof Node\Identifier
            || !$class->hasNativeProperty($field->name->name)
        ) {
            return false;
        }

        $types = $class->getNativeProperty($field->name->name)->getReadableType()->getObjectClassReflections();

        return count($types) === 1 && $types[0]->hasNativeMethod($method) && $types[0]->getNativeMethod($method)->hasSideEffects()->no();
    }

    private function isLocalWrite(Expr $target, ClassReflection $class, ?string $copy): bool
    {
        return $target instanceof Expr\Variable || ($copy !== null && $target instanceof Expr\PropertyFetch
            && $target->var instanceof Expr\Variable && $target->var->name === $copy
            && $target->name instanceof Node\Identifier && $class->hasNativeProperty($target->name->name));
    }

}
