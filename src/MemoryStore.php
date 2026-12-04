<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

use PDO;
use PDOException;
use PDOStatement;

final readonly class MemoryStore
{

    private const COLUMNS = 'slug, role, category, cause_key, "trigger", lesson, rule, evidence, paths, example, source, added';

    private function __construct(private PDO $pdo)
    {
    }

    public static function open(string $path): self
    {
        return new self(MemorySchema::open($path));
    }

    /**
     * @param list<\Pekral\AiOlympus\MemoryEntry> $entries
     */
    public function insertAll(array $entries): int
    {
        try {
            $this->pdo->exec('BEGIN IMMEDIATE');
            $inserted = $this->insertEntries($entries);
            $this->pdo->exec('COMMIT');
        } catch (PDOException $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->exec('ROLLBACK');
            }

            throw MemoryUnavailable::operation($exception->getMessage());
        }

        return $inserted;
    }

    /**
     * An entry that a later entry supersedes is never returned. The marker counts only as the whole `example`
     * (`supersedes <slug>`) of an entry written after the entry it names, so it cannot hide a slug that does not exist yet.
     *
     * @return list<\Pekral\AiOlympus\MemoryEntry>
     */
    public function search(MemoryQuery $query): array
    {
        $match = $this->match($query);

        try {
            $statement = $this->searchStatement($query, $match);
            $statement->execute($this->searchParameters($query, $match));

            /** @var list<array<string, string>> $rows */
            $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $exception) {
            throw MemoryUnavailable::operation($exception->getMessage());
        }

        return array_map(MemoryEntry::fromRow(...), $rows);
    }

    /**
     * @return list<string>
     */
    public function paths(): array
    {
        try {
            /** @var \PDOStatement $statement */
            $statement = $this->pdo->query('SELECT paths FROM memory_entries');
            /** @var list<array{paths: string}> $rows */
            $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $exception) {
            throw MemoryUnavailable::operation($exception->getMessage());
        }

        $paths = [];

        foreach ($rows as $row) {
            foreach (($row['paths'] === '' ? [] : explode("\n", $row['paths'])) as $path) {
                $paths[$path] = true;
            }
        }

        $paths = array_keys($paths);
        sort($paths);

        return $paths;
    }

    /**
     * @param array<string, string> $renames
     * @return array<string, string>
     */
    public function replacePaths(array $renames): array
    {
        if ($renames === []) {
            return [];
        }

        try {
            $this->pdo->exec('BEGIN IMMEDIATE');
            /** @var \PDOStatement $statement */
            $statement = $this->pdo->query('SELECT id, paths FROM memory_entries');
            /** @var list<array{id: int, paths: string}> $rows */
            $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
            [$updates, $applied] = $this->updatedPaths($rows, $renames);

            if ($updates !== []) {
                $this->applyPathUpdates($updates);
            }

            $this->pdo->exec('COMMIT');
        } catch (PDOException $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->exec('ROLLBACK');
            }

            throw MemoryUnavailable::operation($exception->getMessage());
        }

        return $applied;
    }

    /**
     * @param list<string> $slugs
     * @return list<string>
     */
    public function record(array $slugs, string $date, bool $used): array
    {
        return (new MemoryStatistics($this->pdo))->record($slugs, $date, $used);
    }

    /**
     * @return array{
     *     items: list<array{slug: string, offered: int, used: int, last_offered: string, last_used: string}>,
     *     removal_candidates: list<array{slug: string, not_offered: bool, not_used: bool}>
     * }
     */
    public function statistics(string $today, int $days): array
    {
        return (new MemoryStatistics($this->pdo))->statistics($today, $days);
    }

    public static function assertDriver(string $driver): void
    {
        if (!in_array($driver, PDO::getAvailableDrivers(), strict: true)) {
            throw MemoryUnavailable::driverMissing($driver);
        }
    }

    /**
     * @param list<\Pekral\AiOlympus\MemoryEntry> $entries
     */
    private function insertEntries(array $entries): int
    {
        $insert = $this->pdo->prepare(
            'INSERT INTO memory_entries (' . self::COLUMNS . ')'
            . ' VALUES (:slug, :role, :category, :cause_key, :trigger, :lesson, :rule, :evidence, '
            . ':paths, :example, :source, :added) ON CONFLICT(slug) DO NOTHING',
        );
        $index = $this->pdo->prepare(
            'INSERT INTO memory_fts (rowid, "trigger", lesson, rule, evidence, paths, example)'
            . ' VALUES (:id, :trigger, :lesson, :rule, :evidence, :paths, :example)',
        );
        $inserted = 0;

        foreach ($entries as $entry) {
            $inserted += $this->insertEntry($entry, $insert, $index);
        }

        return $inserted;
    }

    /**
     * @param list<array{id: int, paths: string}> $rows
     * @param array<string, string> $renames
     * @return array{0: array<int, string>, 1: array<string, string>}
     */
    private function updatedPaths(array $rows, array $renames): array
    {
        [$updates, $applied] = [[], []];

        foreach ($rows as $row) {
            $paths = $row['paths'] === '' ? [] : explode("\n", $row['paths']);
            $applied += array_intersect_key($renames, array_flip($paths));
            $paths = array_map(static fn (string $path): string => $renames[$path] ?? $path, $paths);

            if (implode("\n", $paths) !== $row['paths']) {
                $updates[$row['id']] = implode("\n", $paths);
            }
        }

        return [$updates, array_intersect_key($renames, $applied)];
    }

    /**
     * @param array<int, string> $updates
     */
    private function applyPathUpdates(array $updates): void
    {
        $cases = [];
        $parameters = [];

        foreach ($updates as $id => $paths) {
            $cases[] = 'WHEN :id' . $id . ' THEN :paths' . $id;
            $parameters[':id' . $id] = $id;
            $parameters[':paths' . $id] = $paths;
        }

        $ids = array_map(static fn (int $id): string => ':id' . $id, array_keys($updates));
        /** @var \PDOStatement $statement */
        $statement = $this->pdo->prepare(
            'UPDATE memory_entries SET paths = CASE id ' . implode(' ', $cases) . ' END WHERE id IN (' . implode(', ', $ids) . ')',
        );
        $statement->execute($parameters);
        $this->pdo->exec('DELETE FROM memory_fts');
        $this->pdo->exec(
            'INSERT INTO memory_fts (rowid, "trigger", lesson, rule, evidence, paths, example) '
            . 'SELECT id, "trigger", lesson, rule, evidence, paths, example FROM memory_entries',
        );
    }

    private function columns(string $prefix): string
    {
        return $prefix . str_replace(', ', ', ' . $prefix, self::COLUMNS);
    }

    /**
     * @return list<string>
     */
    private function match(MemoryQuery $query): array
    {
        return array_map(
            static fn (string $term): string => '"' . str_replace('"', '""', $term) . '"',
            [...$query->paths, ...$query->symbols],
        );
    }

    /**
     * @param array<string> $match
     */
    private function searchStatement(MemoryQuery $query, array $match): PDOStatement
    {
        $ranked = $match === []
            ? 'SELECT NULL AS id, NULL AS score WHERE 0'
            : 'SELECT rowid AS id, bm25(memory_fts) AS score FROM memory_fts WHERE memory_fts MATCH :match';
        $kindHit = $query->category === '' ? '0' : 'e.category = :category AND e.cause_key = :cause_key';
        $hits = ['0'];

        foreach (array_keys($query->paths) as $index) {
            $hits[] = 'instr(char(10) || e.paths || char(10), char(10) || :p' . $index . ' || char(10)) > 0';
        }

        /** @var \PDOStatement $statement */
        $statement = $this->pdo->prepare(
            'WITH ranked AS (' . $ranked . ') '
            . 'SELECT ' . $this->columns('e.') . ', (' . implode(' OR ', $hits) . ') AS path_hit, '
            . '(' . $kindHit . ') AS kind_hit '
            . 'FROM memory_entries e LEFT JOIN ranked r ON r.id = e.id '
            . 'WHERE (e.role = :role OR e.role = \'shared\') '
            . 'AND (path_hit = 1 OR kind_hit = 1 OR r.id IS NOT NULL) '
            . 'AND NOT EXISTS (SELECT 1 FROM memory_entries s '
            . 'WHERE s.example = \'supersedes \' || e.slug AND s.id > e.id) '
            . 'ORDER BY path_hit DESC, kind_hit DESC, r.score ASC, e.slug ASC LIMIT ' . $query->limit,
        );

        return $statement;
    }

    /**
     * @return array<string, string>
     * @param array<string> $match
     */
    private function searchParameters(MemoryQuery $query, array $match): array
    {
        $params = [':role' => $query->role];

        foreach ($query->paths as $index => $path) {
            $params[':p' . $index] = $path;
        }

        if ($query->category !== '') {
            $params[':category'] = $query->category;
            $params[':cause_key'] = $query->causeKey;
        }

        if ($match !== []) {
            $params[':match'] = implode(' OR ', $match);
        }

        return $params;
    }

    private function insertEntry(MemoryEntry $entry, PDOStatement $insert, PDOStatement $index): int
    {
        $values = [
            ':evidence' => $entry->evidence,
            ':example' => $entry->example,
            ':lesson' => $entry->lesson,
            ':paths' => implode("\n", $entry->paths),
            ':rule' => $entry->rule,
            ':trigger' => $entry->trigger,
        ];
        $insert->execute($values + [
            ':added' => $entry->added,
            ':category' => $entry->category,
            ':cause_key' => $entry->causeKey,
            ':role' => $entry->role,
            ':slug' => $entry->slug,
            ':source' => $entry->source,
        ]);

        if ($insert->rowCount() !== 1) {
            return 0;
        }

        $index->execute($values + [':id' => $this->pdo->lastInsertId()]);

        return 1;
    }

}
