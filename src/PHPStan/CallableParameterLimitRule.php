<?php

declare(strict_types=1);

namespace Pekral\AiOlympus\PHPStan;

use PhpParser\Node;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Function_;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/** @implements Rule<Function_|ClassMethod|Closure|ArrowFunction> */
final class CallableParameterLimitRule implements Rule
{
    public function __construct(private ChangedLineManifest $manifest) {}

    public function getNodeType(): string
    {
        return Node\FunctionLike::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!$node instanceof Function_ && !$node instanceof ClassMethod && !$node instanceof Closure && !$node instanceof ArrowFunction) {
            return [];
        }

        if (count($node->getParams()) <= 4 || !$this->manifest->intersects($scope->getFile(), $node->getStartLine(), $node->getEndLine())) {
            return [];
        }

        if ($node instanceof ClassMethod && $this->isExemptConstructor($node, $scope)) {
            return [];
        }

        if ($node instanceof ClassMethod && $this->isExternalSignature($node, $scope)) {
            return [];
        }

        return [RuleErrorBuilder::message('PHP standard: a callable takes at most four parameters. Replace the long parameter list with a dedicated typed object.')
            ->identifier('aiOlympus.callableParameterLimit')
            ->line($node->getStartLine())
            ->nonIgnorable()
            ->build()];
    }

    private function isExemptConstructor(ClassMethod $node, Scope $scope): bool
    {
        if (strtolower($node->name->toString()) !== '__construct') {
            return false;
        }

        return str_contains(str_replace('\\', '/', $scope->getFile()), '/app/Actions/');
    }

    private function isExternalSignature(ClassMethod $node, Scope $scope): bool
    {
        if (!$scope->isInClass()) {
            return false;
        }

        $class = $scope->getClassReflection();
        $contracts = array_values($class->getInterfaces());
        $parent = $class->getParentClass();
        if ($parent !== null) {
            $contracts[] = $parent;
        }

        foreach ($contracts as $contract) {
            $file = $contract->getFileName();
            if ($file === null || !str_contains(str_replace('\\', '/', $file), '/vendor/') || !$contract->hasNativeMethod($node->name->toString())) {
                continue;
            }

            return true;
        }

        return false;
    }
}
