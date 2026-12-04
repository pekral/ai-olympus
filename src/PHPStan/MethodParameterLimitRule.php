<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Stmt\ClassMethod;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassNode;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ExtendedMethodReflection;
use PHPStan\Rules\Rule;

/**
 * @implements \PHPStan\Rules\Rule<\PHPStan\Node\InClassNode>
 */
final readonly class MethodParameterLimitRule implements Rule
{

    /**
     * @param list<string> $frameworkEntryPoints
     */
    public function __construct(
        private ChangedLineManifest $manifest,
        private CallableParameterLimitRule $limit,
        private DataCarrier $carriers,
        private array $frameworkEntryPoints,
    ) {}

    public function getNodeType(): string
    {
        return InClassNode::class;
    }

    /**
     * @param \PHPStan\Analyser\Scope&\PHPStan\Analyser\DependencyTracker $scope
     */
    public function processNode(Node $node, Scope $scope): array
    {
        $class = $node->getClassReflection();
        $file = $class->getFileName() ?? $scope->getFile();
        $carrier = null;
        $errors = [];

        foreach ($node->getOriginalNode()->getMethods() as $method) {
            if (!$this->limit->applies($method, $file)) {
                continue;
            }

            if ($this->frameworkFixesSignature($method, $class, $file)) {
                continue;
            }

            $carrier ??= $this->carriers->fields($node->getOriginalNode(), $class, $scope);

            if ($carrier !== null && $this->isCarrierSignature($method, $class, $carrier)) {
                continue;
            }

            $errors[] = CallableParameterLimitRule::diagnostic($method);
        }

        return $errors;
    }

    private function frameworkFixesSignature(ClassMethod $method, ClassReflection $class, string $file): bool
    {
        if ($method->name->toLowerString() === '__construct' && str_starts_with($this->manifest->relativePath($file), 'app/Actions/')) {
            return true;
        }

        return in_array($class->getName() . '::' . $method->name->name, $this->frameworkEntryPoints, strict: true) || $this->overridesExternalContract(
            $method,
            $class,
        );
    }

    /**
     * @param list<string> $fields
     */
    private function isCarrierSignature(ClassMethod $method, ClassReflection $class, array $fields): bool
    {
        return $method->name->toLowerString() === '__construct'
            || ($this->carriers->isCopyOrFactory($method, $class) && $this->parametersAreFields($method, $fields));
    }

    /**
     * @param list<string> $fields
     */
    private function parametersAreFields(ClassMethod $method, array $fields): bool
    {
        foreach ($method->params as $parameter) {
            if (!$parameter->var instanceof Node\Expr\Variable || !in_array($parameter->var->name, $fields, strict: true)) {
                return false;
            }
        }

        return true;
    }

    private function overridesExternalContract(ClassMethod $method, ClassReflection $class): bool
    {
        $name = $method->name->name;

        foreach ([...$class->getParents(), ...$class->getInterfaces()] as $parent) {
            if (!$parent->hasNativeMethod($name)) {
                continue;
            }

            $contract = $parent->getNativeMethod($name);

            if ($this->isExternalMethod($contract, count($method->params))) {
                return true;
            }
        }

        return false;
    }

    private function isExternalMethod(ExtendedMethodReflection $contract, int $arity): bool
    {
        $owner = $contract->getDeclaringClass();
        $vendor = str_starts_with($this->manifest->relativePath($owner->getFileName() ?? ''), 'vendor/');

        if ($contract->isPrivate() || (!$owner->isBuiltin() && !$vendor)) {
            return false;
        }

        foreach ($contract->getVariants() as $variant) {
            if (count($variant->getParameters()) === $arity) {
                return true;
            }
        }

        return false;
    }

}
