<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus\PHPStan;

use PHPStan\Analyser\Scope;
use PHPStan\Reflection\ClassReflection;

final class ForwardingCall
{

    /**
     * @param list<\PHPStan\Reflection\ClassReflection> $classes
     * @return list<array{class: string, method: string, caller: string|null}>|null
     */
    public static function collect(array $classes, string $method, ?string $caller, Scope $scope): ?array
    {
        $calls = [];

        foreach ($classes as $class) {
            $call = self::from($class, $method, $caller, $scope);

            if ($call !== null) {
                $calls[] = $call;
            }
        }

        return $calls === [] ? null : $calls;
    }

    /**
     * @return array{class: string, method: string, caller: string|null}|null
     */
    public static function from(ClassReflection $class, string $method, ?string $caller, Scope $scope): ?array
    {
        if (!$class->hasMethod($method)) {
            return null;
        }

        return [
            'caller' => $caller,
            'class' => $class->getMethod($method, $scope)->getDeclaringClass()->getName(),
            'method' => $method,
        ];
    }

}
