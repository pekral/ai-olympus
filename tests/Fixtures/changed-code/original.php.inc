<?php
class Records {
    public function load(int $group, array $keys, array $columns): array {
        return [$group, $keys, $columns];
    }

    public function unchanged(int $group): array {
        return $this->load($group, [], []);
    }
}
