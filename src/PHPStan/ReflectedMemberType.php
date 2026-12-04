<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PHPStan\Analyser\DependencyTracker;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ClassMemberReflection;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\MethodReflection;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\ExpressionTypeResolverExtension;
use PHPStan\Type\ObjectShapeType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use ReflectionClass;
use ReflectionClassConstant;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Keep the reflection object's public class and name through local assignments.
 */
final readonly class ReflectedMemberType implements ExpressionTypeResolverExtension
{

    public function __construct(private ReflectionProvider $reflection, private ChangedLineManifest $manifest) {}

    /**
     * @param \PHPStan\Analyser\Scope&\PHPStan\Analyser\DependencyTracker $scope
     */
    public function getType(Expr $expr, Scope $scope): ?Type
    {
        if (!$expr instanceof Expr\CallLike
            || $expr->isFirstClassCallable()
            || !$this->manifest->isTestFile($scope->getTraitReflection()?->getFileName() ?? $scope->getFile())
        ) {
            return null;
        }

        if ($expr instanceof Expr\New_ && $expr->class instanceof Node\Name) {
            $kind = $scope->resolveTypeByName($expr->class)->getClassReflection()?->getName();

            return $this->fromConstructor($expr, $scope, $kind);
        }

        if ($expr instanceof Expr\StaticCall) {
            return $this->fromStaticCall($expr, $scope);
        }

        return $expr instanceof Expr\MethodCall ? $this->fromClassReflection($expr, $scope) : null;
    }

    public static function classLookupKind(Expr\MethodCall $expr): ?string
    {
        return match ($expr->name instanceof Node\Identifier ? $expr->name->toLowerString() : null) {
            'getmethod' => ReflectionMethod::class,
            'getproperty' => ReflectionProperty::class,
            'getreflectionconstant' => ReflectionClassConstant::class,
            default => null,
        };
    }

    public static function isClassReflection(Expr $source, Scope $scope): bool
    {
        return (new ObjectType(ReflectionClass::class))->isSuperTypeOf($scope->getType($source))->yes();
    }

    public static function isPrivate(ClassReflection $class, string $name, string $kind): bool
    {
        $member = self::declaration($class, $name, $kind);

        return $member instanceof ClassMemberReflection && $member->isPrivate() && $member->getDeclaringClass()->getName() === $class->getName();
    }

    public static function argument(Expr\CallLike $call, int $position, string ...$names): ?Expr
    {
        foreach ($call->getArgs() as $index => $argument) {
            if (!$argument->unpack && ($argument->name === null ? $index === $position : in_array($argument->name->name, $names, strict: true))) {
                return $argument->value;
            }
        }

        return null;
    }

    /**
     * @param \PHPStan\Analyser\Scope&\PHPStan\Analyser\DependencyTracker $scope
     */
    private function fromStaticCall(Expr\StaticCall $expr, Scope $scope): ?Type
    {
        if (!$expr->class instanceof Node\Name || !$expr->name instanceof Node\Identifier
            || $expr->name->toLowerString() !== 'createfrommethodname' || $scope->resolveName($expr->class) !== ReflectionMethod::class
        ) {
            return null;
        }

        $target = self::argument($expr, 0, 'method');

        return $target instanceof Expr ? $this->methodString($target, $scope) : null;
    }

    /**
     * @param \PHPStan\Analyser\Scope&\PHPStan\Analyser\DependencyTracker $scope
     */
    private function fromConstructor(Expr\New_ $expr, Scope $scope, ?string $kind): ?Type
    {
        if (!in_array($kind, [ReflectionMethod::class, ReflectionProperty::class, ReflectionClassConstant::class], strict: true)) {
            return null;
        }

        $target = self::argument($expr, 0, 'objectOrMethod', 'class', 'objectOrClass');
        $member = self::argument($expr, 1, 'method', 'property', 'constant');

        if ($kind === ReflectionMethod::class && $target instanceof Expr && !$member instanceof Expr) {
            return $this->methodString($target, $scope);
        }

        $type = $target instanceof Expr ? $scope->getType($target)->getObjectTypeOrClassStringObjectType() : null;

        return $this->named($kind, $type, $member, $scope);
    }

    /**
     * @param \PHPStan\Analyser\Scope&\PHPStan\Analyser\DependencyTracker $scope
     */
    private function fromClassReflection(Expr\MethodCall $expr, Scope $scope): ?Type
    {
        $kind = self::classLookupKind($expr);

        if ($kind === null || !self::isClassReflection($expr->var, $scope)) {
            return null;
        }

        $type = $scope->getType($expr->var)->getTemplateType(ReflectionClass::class, 'T');

        return $this->named($kind, $type, self::argument($expr, 0, 'name'), $scope);
    }

    /**
     * @param \PHPStan\Analyser\Scope&\PHPStan\Analyser\DependencyTracker $scope
     */
    private function named(string $kind, ?Type $type, ?Expr $member, Scope $scope): ?Type
    {
        $classes = $type?->getObjectClassNames() ?? [];
        $names = !$member instanceof Expr ? [] : $scope->getType($member)->getConstantStrings();

        return count($classes) === 1 && count($names) === 1 ? $this->object($kind, $classes[0], $names[0]->getValue(), $scope) : null;
    }

    /**
     * @param \PHPStan\Analyser\Scope&\PHPStan\Analyser\DependencyTracker $scope
     */
    private function methodString(Expr $expr, Scope $scope): ?Type
    {
        $names = $scope->getType($expr)->getConstantStrings();
        $parts = count($names) === 1 ? explode('::', $names[0]->getValue(), 2) : [];

        return count($parts) === 2 ? $this->object(ReflectionMethod::class, $parts[0], $parts[1], $scope) : null;
    }

    private function object(string $kind, string $class, string $member, DependencyTracker $dependencies): ?Type
    {
        $dependencies->trackClassDependency($class);

        if (!$this->reflection->hasClass($class)) {
            return null;
        }

        $target = $this->reflection->getClass($class);
        $declaration = self::declaration($target, $member, $kind);

        if (!$declaration instanceof ClassMemberReflection
            || ($kind !== ReflectionMethod::class
            && $declaration->isPrivate()
            && $declaration->getDeclaringClass()->getName() !== $class)
        ) {
            return null;
        }

        return TypeCombinator::intersect(new ObjectType($kind), new ObjectShapeType([
            'class' => new ConstantStringType($declaration->getDeclaringClass()->getName(), isClassString: true),
            'name' => new ConstantStringType($declaration instanceof MethodReflection ? $declaration->getName() : $member),
        ], []));
    }

    private static function declaration(ClassReflection $target, string $member, string $kind): ?ClassMemberReflection
    {
        return match ($kind) {
            ReflectionMethod::class => $target->hasNativeMethod($member) ? $target->getNativeMethod($member) : null,
            ReflectionClassConstant::class => $target->hasConstant($member) ? $target->getConstant($member) : null,
            default => $target->hasNativeProperty($member) ? $target->getNativeProperty($member) : null,
        };
    }

}
