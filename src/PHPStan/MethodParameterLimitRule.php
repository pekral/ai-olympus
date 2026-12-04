<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Stmt\ClassMethod;
use PHPStan\Analyser\Scope;
use PHPStan\Node\InClassNode;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Rules\Rule;

/**
 * @implements \PHPStan\Rules\Rule<\PHPStan\Node\InClassNode>
 */
final readonly class MethodParameterLimitRule implements Rule
{

    public function __construct(
        private ChangedLineManifest $manifest,
        private CallableParameterLimitRule $limit,
        private DataCarrier $carriers,
        private ExternalMethodContract $contracts,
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

        return $this->contracts->fixes($method, $class);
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

}
