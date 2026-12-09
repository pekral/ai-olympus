<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus\PHPStan;

use PhpParser\Node\Stmt\ClassMethod;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ExtendedMethodReflection;

final readonly class ExternalMethodContract
{

    /**
     * @param list<string> $frameworkEntryPoints
     */
    public function __construct(private ChangedLineManifest $manifest, private array $frameworkEntryPoints) {}

    public function fixes(ClassMethod $method, ClassReflection $class): bool
    {
        $name = $method->name->name;

        if (in_array($class->getName() . '::' . $name, $this->frameworkEntryPoints, strict: true)) {
            return true;
        }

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

    public function requires(ClassMethod $method, ClassReflection $class): bool
    {
        $name = $method->name->name;

        if (in_array($class->getName() . '::' . $name, $this->frameworkEntryPoints, strict: true)) {
            return true;
        }

        foreach ([...$class->getParents(), ...$class->getInterfaces()] as $parent) {
            if ($parent->hasNativeMethod($name) && $this->hasRequiredArity($parent->getNativeMethod($name), count($method->params))) {
                return true;
            }
        }

        return false;
    }

    private function isExternalMethod(ExtendedMethodReflection $contract, int $arity): bool
    {
        $owner = $contract->getDeclaringClass();
        $vendor = str_starts_with($this->manifest->relativePath($owner->getFileName() ?? ''), 'vendor/');

        return !$contract->isPrivate() && ($owner->isBuiltin() || $vendor) && $this->hasExactArity($contract, $arity);
    }

    private function hasExactArity(ExtendedMethodReflection $contract, int $arity): bool
    {
        foreach ($contract->getVariants() as $variant) {
            if (count($variant->getParameters()) === $arity) {
                return true;
            }
        }

        return false;
    }

    private function hasRequiredArity(ExtendedMethodReflection $contract, int $arity): bool
    {
        foreach ($contract->getVariants() as $variant) {
            if (count($variant->getParameters()) <= $arity) {
                return true;
            }
        }

        return false;
    }

}
