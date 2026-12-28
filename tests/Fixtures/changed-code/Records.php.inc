<?php
class Records {
    public function load(int $group, array $keys, array $columns): array {
        return [$group, $keys, $columns];
    }

    public function byGroup(int $group, array $keys): array {
        return $this->load($group, $keys, ['id', 'key', 'title']);
    }

    public function shared(int $group): array { return $this->load($group, [], []); }
    public function transformed(int $group): array { return array_values($this->load($group, [], [])); }
    public function selfCalled(): array { return $this->load(1, [], []); }
    public function usesSelf(): array { return $this->selfCalled(); }
    public function globalOnly(): array { return $this->load(1, [], []); }
    public function negative(int $group): array { return $this->load($group, [], [-1]); }
    public function interpolated(int $group): array { return $this->load($group, [], ["id:$group"]); }
    public function dynamicConstant(int $group, string $class): array { return $this->load($group, [], [$class::VALUE]); }
    public function dynamicKey(int $group, string $key): array { return $this->load($group, [$key => 1], []); }
    public function constructed(int $group): Value { return new Value($group); }
    public function repository(): self { return $this; }
    public function nested(int $group): array { return $this->repository()->load($group, [], []); }
    public function constructedReceiver(int $group): array { return (new Factory())->load($group, [], []); }

    public function unchanged(int $group): array {
        return $this->load($group, [], []);
    }
}
interface RequiredMethod { public function required(int $group): array; }
class ContractRecords extends Records implements RequiredMethod {
    public function required(int $group): array { return $this->load($group, [], []); }
}
class ParentRecords extends Records { public function inherited(int $group): array { return $this->load($group, [], []); } }
class ChildRecords extends ParentRecords { public function inherited(int $group): array { return $this->load($group, [], []); } }
class Listener extends Records { public function handle(int $group): array { return $this->load($group, [], []); } }
class Action extends Records { public function __invoke(int $group): array { return $this->load($group, [], []); } }
class DynamicRecords { public function __call(string $name, array $arguments): array { return []; } }
class Value { public function __construct(public int $group) {} }
class Factory { public function load(int $group, array $keys, array $columns): array { return [$group, $keys, $columns]; } }
class StaticRecords {
    public static function load(int $group): array { return [$group]; }
    public static function byGroup(int $group): array { return self::load($group); }
}
class DynamicStaticRecords {
    public static function load(int $group): array { return [$group]; }
    public static function byGroup(int $group): array { return self::load($group); }
}
class TypedStaticRecords {
    public static function load(int $group): array { return [$group]; }
    public static function byGroup(int $group): array { return self::load($group); }
}
interface OptionalRequiredMethod { public function requiredWithOptional(int $group): array; }
class OptionalContractRecords extends Records implements OptionalRequiredMethod {
    public function requiredWithOptional(int $group, bool $extra = false): array { return $this->load($group, [], []); }
}
class LongArrayObject extends ArrayObject {
    public function offsetGet(mixed $key, mixed $first = null, mixed $second = null, mixed $third = null, mixed $fourth = null): mixed {
        return parent::offsetGet($key);
    }
}
class BuiltinLongMethod extends SplFileObject {
    public function fputcsv(array $fields, string $separator = ',', string $enclosure = '"', string $escape = '\\', string $eol = "\n") {}
}
class ParentWithPrivateRequirement extends Records {
    private function privateRequirement(int $first, int $second): array { return $this->load($first, [$second], []); }
}
class ChildWithPrivateRequirement extends ParentWithPrivateRequirement {
    public function privateRequirement(): array { return $this->load(1, [], []); }
}
