<?php

declare(strict_types=1);

namespace Pekral\AiOlympus\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Scalar\String_;
use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ReflectionProvider;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/** @implements Rule<MethodCall|StaticCall> */
final class PrivateTestAccessRule implements Rule
{
    public function __construct(
        private ChangedLineManifest $manifest,
        private ReflectionProvider $reflectionProvider,
    ) {}

    public function getNodeType(): string
    {
        return Node\Expr::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!$node instanceof MethodCall && !$node instanceof StaticCall) {
            return [];
        }

        if (!$this->isTest($scope->getFile()) || !$this->manifest->intersects($scope->getFile(), $node->getStartLine(), $node->getEndLine())) {
            return [];
        }

        $name = $node->name instanceof Node\Identifier ? strtolower($node->name->toString()) : null;
        if (!$this->isPrivateAccessPrimitive($node, $name, $scope)) {
            return [];
        }

        return [RuleErrorBuilder::message('PHP standard: a test must not reach a private member through reflection or a bound closure. Test public behaviour or extract the responsibility into a class.')
            ->identifier('aiOlympus.privateTestAccess')
            ->line($node->getStartLine())
            ->nonIgnorable()
            ->build()];
    }

    private function isTest(string $file): bool
    {
        $path = str_replace('\\', '/', $file);

        return str_contains($path, '/tests/') || str_ends_with($path, 'Test.php');
    }

    private function isPrivateAccessPrimitive(MethodCall|StaticCall $node, ?string $name, Scope $scope): bool
    {
        if ($name === null) {
            return false;
        }

        if ($node instanceof StaticCall && $node->class instanceof Node\Name && strtolower($node->class->toString()) === 'closure' && $name === 'bind') {
            return true;
        }

        if ($node instanceof MethodCall && $name === 'bindto') {
            return true;
        }

        if (!$node instanceof MethodCall || !in_array($name, ['setaccessible', 'invoke', 'invokeargs', 'getvalue', 'setvalue'], strict: true)) {
            return false;
        }

        return $node->var instanceof New_ && $this->reflectsPrivateMember($node->var, $scope);
    }

    private function reflectsPrivateMember(New_ $reflection, Scope $scope): bool
    {
        if (!$reflection->class instanceof Node\Name || !in_array(strtolower($reflection->class->toString()), ['reflectionmethod', 'reflectionproperty'], strict: true)) {
            return false;
        }

        $target = $reflection->args[0]->value ?? null;
        $member = $reflection->args[1]->value ?? null;
        if (!$member instanceof String_) {
            return false;
        }

        $classes = $target instanceof Node\Expr\ClassConstFetch && $target->class instanceof Node\Name
            ? [$scope->resolveName($target->class)]
            : ($target instanceof Node\Expr ? $scope->getType($target)->getObjectClassNames() : []);

        if (count($classes) !== 1 || !$this->reflectionProvider->hasClass($classes[0])) {
            return false;
        }

        $class = $this->reflectionProvider->getClass($classes[0]);

        return strtolower($reflection->class->toString()) === 'reflectionmethod'
            ? $class->hasNativeMethod($member->value) && $class->getNativeMethod($member->value)->isPrivate()
            : $class->hasNativeProperty($member->value) && $class->getNativeProperty($member->value)->isPrivate();
    }
}
