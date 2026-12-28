<?php
class GroupReport {
    public function first(Records $records): array { return $records->byGroup(1, ['a']); }
    public function second(Records $records): array { return $records->byGroup(2, ['b']); }
    public function usesShared(Records $records): array { return $records->shared(3); }
    public function usesSelf(Records $records): array { return $records->selfCalled(); }
    public function usesTransformed(Records $records): array { return $records->transformed(4); }
    public function usesContract(ContractRecords $records): array { return $records->required(5); }
    public function usesInheritance(ChildRecords $records): array { return $records->inherited(6); }
    public function usesEntryPoint(Listener $listener): array { return $listener->handle(7); }
    public function usesAction(Action $action): array { return $action(8); }
    public function usesStatic(): array { return StaticRecords::byGroup(9); }
    public function usesDynamicStatic(): array { $class = StaticRecords::class; return $class::byGroup(9); }
    public function usesDynamicStaticRecords(): array { return DynamicStaticRecords::byGroup(10); }
    public function usesTypedStaticRecords(): array { return TypedStaticRecords::byGroup(11); }
    public function usesOptionalContract(OptionalContractRecords $records): array { return $records->requiredWithOptional(11); }
    public function usesNamespacedStatic(): array { return \Domain\StaticRecords::byGroup(12); }
    public function usesDynamicMethod(DynamicRecords $records): array { return $records->missing(); }
    public function usesUnchanged(Records $records): array { return $records->unchanged(13); }
    public function usesGlobalOnly(Records $records): array { return $records->globalOnly(); }
    public function usesNullsafe(?Records $records): ?array { return $records?->byGroup(14, []); }
    public function usesNegative(Records $records): array { return $records->negative(15); }
    public function usesInterpolated(Records $records): array { return $records->interpolated(16); }
    public function usesDynamicConstant(Records $records, string $class): array { return $records->dynamicConstant(17, $class); }
    public function usesDynamicKey(Records $records, string $key): array { return $records->dynamicKey(18, $key); }
    public function usesConstructed(Records $records): Value { return $records->constructed(18); }
    public function usesNested(Records $records): array { return $records->nested(19); }
    public function usesConstructedReceiver(Records $records): array { return $records->constructedReceiver(20); }
}
