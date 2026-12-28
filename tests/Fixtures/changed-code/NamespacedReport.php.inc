<?php
namespace Domain;
class StaticRecords {
    public static function load(int $group): array { return [$group]; }
    public static function byGroup(int $group): array { return self::load($group); }
}
class Report {
    public function callback(): array { return ['Domain\\StaticRecords', 'byGroup']; }
    public function literalCallback(): string { return 'Domain\\StaticRecords::byGroup'; }
}
