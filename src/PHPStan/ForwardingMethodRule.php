<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus\PHPStan;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\CollectedDataNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * @implements \PHPStan\Rules\Rule<\PHPStan\Node\CollectedDataNode>
 */
final readonly class ForwardingMethodRule implements Rule
{

    public function __construct(private ChangedLineManifest $manifest) {}

    public function getNodeType(): string
    {
        return CollectedDataNode::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!$node instanceof CollectedDataNode) {
            return [];
        }

        $calls = $this->calls($node);
        $errors = [];

        foreach ($node->get(ForwardingMethodDeclarationCollector::class) as $methods) {
            foreach ($methods as $method) {
                if ($method['required'] || !$this->manifest->intersects($method['file'], $method['line'], $method['end'])) {
                    continue;
                }

                $callers = $calls[$this->key($method['class'], $method['method'])] ?? [];

                if (count($callers) !== 1 || array_key_exists('', $callers) || isset($callers[strtolower($method['class'])])) {
                    continue;
                }

                $caller = reset($callers);

                if (!is_string($caller)) {
                    continue;
                }

                $errors[] = RuleErrorBuilder::message(sprintf(
                    'PHP standard: %s::%s only forwards one call and removes no repetition because every production caller is in %s. Call the forwarded method directly, or make this a private method of %s when it repeats there.',
                    $method['class'],
                    $method['method'],
                    $caller,
                    $caller,
                ))
                    ->identifier('aiOlympus.forwardingMethod')->file($method['file'])->line($method['line'])->nonIgnorable()->build();
            }
        }

        return $errors;
    }

    /**
     * @return array<string, array<string, string|null>>
     */
    private function calls(CollectedDataNode $node): array
    {
        $callers = [];

        foreach ($node->get(ForwardingMethodCallCollector::class) as $fileCalls) {
            foreach ($fileCalls as $calls) {
                $this->collectCallers($callers, $calls);
            }
        }

        foreach ($node->get(ForwardingMethodCallbackCollector::class) as $fileCalls) {
            foreach ($fileCalls as $calls) {
                $this->collectCallers($callers, $calls);
            }
        }

        return $callers;
    }

    /**
     * @param array<string, array<string, string|null>> $callers
     * @param list<array{class: string, method: string, caller: string|null}> $calls
     */
    private function collectCallers(array &$callers, array $calls): void
    {
        foreach ($calls as $call) {
            $callers[$this->key($call['class'], $call['method'])][$call['caller'] === null ? '' : strtolower($call['caller'])] = $call['caller'];
        }
    }

    private function key(string $class, string $method): string
    {
        return strtolower($class) . '::' . strtolower($method);
    }

}
