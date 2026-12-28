<?php
class OtherReport {
    public function callback(Records $records): array { return [$records, 'shared']; }
    public function staticCallback(): array { return [StaticRecords::class, 'load']; }
    public function literalCallback(): string { return 'StaticRecords::byGroup'; }
    public function invalidLiteralCallback(): string { return 'not a callback'; }
    public function usesDynamicStaticRecords(): array { $class = DynamicStaticRecords::class; return $class::byGroup(19); }
    /** @param class-string<TypedStaticRecords> $class */
    public function usesTypedStatic(string $class): array { return $class::byGroup(20); }
    public function incompleteCallback(): array { return [null, 'missing']; }
    public function invalidCallback(Records $records): array { return [$records, 1]; }
}
