<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus\PHPStan;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\Node\CollectedDataNode;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleError;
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
        assert($scope->getFile() !== '');

        return $node instanceof CollectedDataNode ? $this->errors($node) : [];
    }

    /**
     * @return list<\PHPStan\Rules\RuleError&\PHPStan\Rules\IdentifierRuleError&\PHPStan\Rules\LineRuleError>
     */
    private function errors(CollectedDataNode $node): array
    {
        $calls = $this->calls($node);
        $errors = [];

        foreach ($node->get(ForwardingMethodDeclarationCollector::class) as $methods) {
            foreach ($methods as $method) {
                $error = $this->error($method, $calls);

                if ($error instanceof RuleError) {
                    $errors[] = $error;
                }
            }
        }

        return $errors;
    }

    /**
     * @param array{class: string, method: string, file: string, line: int, end: int, required: bool} $method
     * @param array<string, array<string, string>> $calls
     * @return (\PHPStan\Rules\RuleError&\PHPStan\Rules\IdentifierRuleError&\PHPStan\Rules\LineRuleError)|null
     */
    private function error(array $method, array $calls): ?RuleError
    {
        if ($method['required'] || !$this->manifest->intersects($method['file'], $method['line'], $method['end'])) {
            return null;
        }

        $callers = $calls[$this->key($method['class'], $method['method'])] ?? [];

        if (count($callers) !== 1 || array_key_exists('', $callers) || isset($callers[strtolower($method['class'])])) {
            return null;
        }

        $caller = array_values($callers)[0];

        return RuleErrorBuilder::message(sprintf(
            'PHP standard: %s::%s only forwards one call and removes no repetition because every production caller is in %s. '
            . 'Call the forwarded method directly, or make this a private method of %s when it repeats there.',
            $method['class'],
            $method['method'],
            $caller,
            $caller,
        ))
            ->identifier('aiOlympus.forwardingMethod')->file($method['file'])->line($method['line'])->nonIgnorable()->build();
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function calls(CollectedDataNode $node): array
    {
        $callers = [];

        foreach ($node->get(ForwardingMethodCallCollector::class) as $fileCalls) {
            $callers = array_replace_recursive($callers, $this->callsInFile($fileCalls));
        }

        foreach ($node->get(ForwardingMethodCallbackCollector::class) as $fileCalls) {
            $callers = array_replace_recursive($callers, $this->callsInFile($fileCalls));
        }

        foreach ($node->get(ForwardingStaticCallbackCollector::class) as $fileCalls) {
            $callers = array_replace_recursive($callers, $this->callsInFile($fileCalls));
        }

        return $callers;
    }

    /**
     * @param list<list<array{class: string, method: string, caller: string|null}>> $fileCalls
     * @return array<string, array<string, string>>
     */
    private function callsInFile(array $fileCalls): array
    {
        $callers = [];

        foreach ($fileCalls as $calls) {
            foreach ($calls as $call) {
                $key = $this->key($call['class'], $call['method']);
                $caller = $call['caller'];
                $callers[$key][$caller === null ? '' : strtolower($caller)] = $caller;
            }
        }

        return $callers;
    }

    private function key(string $class, string $method): string
    {
        return strtolower($class) . '::' . strtolower($method);
    }

}
