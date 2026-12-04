<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus\PHPStan;

use Closure;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use ReflectionClassConstant;
use ReflectionMethod;
use ReflectionProperty;

/**
 * @implements \PHPStan\Rules\Rule<\PhpParser\Node\Expr>
 */
final readonly class PrivateTestAccessRule implements Rule
{

    private const REFLECTION_ACCESS = [
        'setaccessible', 'invoke', 'invokeargs', 'getclosure', 'getvalue', 'setvalue',
        'getrawvalue', 'setrawvalue', 'setrawvaluewithoutlazyinitialization',
    ];

    public function __construct(private ChangedLineManifest $manifest, private ReflectionProvider $reflection, private LocalExpressionSource $sources) {}

    public function getNodeType(): string
    {
        return Expr::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        $file = $scope->getTraitReflection()?->getFileName() ?? $scope->getFile();

        if (!$this->manifest->isTestFile($file)) {
            return [];
        }

        if (!$this->manifest->intersects($file, 1, PHP_INT_MAX)) {
            return [];
        }

        if (!$node instanceof Expr\CallLike || $node->isFirstClassCallable() || !$this->accessesPrivateMember($node, $scope)) {
            return [];
        }

        return [RuleErrorBuilder::message('PHP standard: test private members through public behaviour. Remove the reflection access or bound closure.')
            ->identifier('aiOlympus.privateTestAccess')->nonIgnorable()->build(),
        ];
    }

    private function accessesPrivateMember(Expr\CallLike $node, Scope $scope): bool
    {
        if ((!$node instanceof Expr\MethodCall && !$node instanceof Expr\StaticCall) || !$node->name instanceof Node\Identifier) {
            return false;
        }

        $method = $node->name->toLowerString();

        if ($node instanceof Expr\MethodCall && in_array($method, self::REFLECTION_ACCESS, strict: true)) {
            return $this->accessesReflectedMember($node, $scope, $method) && $this->sources->reflectionChanged($node, $scope);
        }

        return $node instanceof Expr\StaticCall ? $this->staticBinding($node, $method, $scope) : $this->instanceBinding($node, $method, $scope);
    }

    private function staticBinding(Expr\StaticCall $node, string $method, Scope $scope): bool
    {
        if ($method !== 'bind'
            || !$node->class instanceof Node\Name
            || $scope->resolveTypeByName($node->class)->getClassReflection()?->getName() !== Closure::class
        ) {
            return false;
        }

        $closure = $this->sources->changedClosure(ReflectedMemberType::argument($node, 0, 'closure'), $node, $scope);

        return BoundClosureAccess::reachesPrivate(
            $closure,
            ReflectedMemberType::argument($node, 1, 'newThis'),
            ReflectedMemberType::argument($node, 2, 'newScope'),
            $scope,
        );
    }

    private function instanceBinding(Expr\MethodCall $node, string $method, Scope $scope): bool
    {
        if (!in_array($method, ['bindto', 'call'], strict: true)) {
            return false;
        }

        $object = ReflectedMemberType::argument($node, 0, 'newThis');
        $binding = $method === 'call' ? $object : ReflectedMemberType::argument($node, 1, 'newScope');

        $closure = $this->sources->changedClosure($node->var, $node, $scope);

        return BoundClosureAccess::reachesPrivate($closure, $object, $binding, $scope);
    }

    private function accessesReflectedMember(Expr\MethodCall $node, Scope $scope, string $method): bool
    {
        $receiver = $scope->getType($node->var);
        $kinds = $receiver->getObjectClassNames();

        if (count($kinds) !== 1
            || !in_array($kinds[0], [ReflectionMethod::class, ReflectionProperty::class, ReflectionClassConstant::class], strict: true)
        ) {
            return false;
        }

        $access = ReflectedMemberType::argument($node, 0, 'accessible');

        if ($method === 'setaccessible' && (!$access instanceof Expr || !$scope->getType($access)->isTrue()->yes())) {
            return false;
        }

        $classes = $scope->getType(new Expr\PropertyFetch($node->var, 'class'))->getConstantStrings();
        $names = $scope->getType(new Expr\PropertyFetch($node->var, 'name'))->getConstantStrings();

        return count($classes) === 1 && count($names) === 1 && $this->reflection->hasClass($classes[0]->getValue())
            && ReflectedMemberType::isPrivate($this->reflection->getClass($classes[0]->getValue()), $names[0]->getValue(), $kinds[0]);
    }

}
