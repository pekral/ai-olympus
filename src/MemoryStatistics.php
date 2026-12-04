<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOException;

final readonly class MemoryStatistics
{

    public function __construct(private PDO $pdo)
    {
    }

    /**
     * @param list<string> $slugs
     * @return list<string>
     */
    public function record(array $slugs, string $date, bool $used): array
    {
        $slugs = array_values(array_unique($slugs));
        sort($slugs);

        if ($slugs === []) {
            return [];
        }

        $parameters = array_combine(
            array_map(static fn (int $index): string => ':slug' . $index, array_keys($slugs)),
            $slugs,
        );
        $placeholders = implode(', ', array_keys($parameters));

        try {
            $this->pdo->exec('BEGIN IMMEDIATE');
            $found = $this->update($parameters, $placeholders, $date, $used);
            $this->pdo->exec('COMMIT');
        } catch (PDOException $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->exec('ROLLBACK');
            }

            throw MemoryUnavailable::operation($exception->getMessage());
        }

        return $found;
    }

    /**
     * @return array{
     *     items: list<array{slug: string, offered: int, used: int, last_offered: string, last_used: string}>,
     *     removal_candidates: list<array{slug: string, not_offered: bool, not_used: bool}>
     * }
     */
    public function statistics(string $today, int $days): array
    {
        $cutoff = (new DateTimeImmutable($today, new DateTimeZone('UTC')))
            ->modify('-' . $days . ' days')
            ->format('Y-m-d');
        $items = [];
        $candidates = [];

        foreach ($this->rows() as $row) {
            [$item, $candidate] = $this->row($row, $cutoff);
            $items[] = $item;

            if ($candidate !== null) {
                $candidates[] = $candidate;
            }
        }

        return ['items' => $items, 'removal_candidates' => $candidates];
    }

    /**
     * @return list<array{slug: string, offers: string, uses: string, last_offered: string, last_used: string, added: string}>
     */
    private function rows(): array
    {
        try {
            /** @var \PDOStatement $statement */
            $statement = $this->pdo->query('SELECT slug, offers, uses, last_offered, last_used, added FROM memory_entries ORDER BY slug');

            /** @var list<array{slug: string, offers: string, uses: string, last_offered: string, last_used: string, added: string}> $rows */
            $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

            return $rows;
        } catch (PDOException $exception) {
            throw MemoryUnavailable::operation($exception->getMessage());
        }
    }

    /**
     * @param array{slug: string, offers: string, uses: string, last_offered: string, last_used: string, added: string} $row
     * @return array{0: array{slug: string, offered: int, used: int, last_offered: string, last_used: string}, 1: array{slug: string, not_offered: bool, not_used: bool}|null}
     */
    private function row(array $row, string $cutoff): array
    {
        $notOffered = $this->olderThan($row['last_offered'] === '' ? $row['added'] : $row['last_offered'], $cutoff);
        $notUsed = $this->olderThan($row['last_used'] === '' ? $row['added'] : $row['last_used'], $cutoff);
        $candidate = !$notOffered && !$notUsed
            ? null
            : [
                'not_offered' => $notOffered,
                'not_used' => $notUsed,
                'slug' => $row['slug'],
            ];

        return [
            [
                'last_offered' => $row['last_offered'],
                'last_used' => $row['last_used'],
                'offered' => (int) $row['offers'],
                'slug' => $row['slug'],
                'used' => (int) $row['uses'],
            ], $candidate,
        ];
    }

    /**
     * @param array<string, string> $parameters
     * @return list<string>
     */
    private function update(array $parameters, string $placeholders, string $date, bool $used): array
    {
        /** @var \PDOStatement $foundStatement */
        $foundStatement = $this->pdo->prepare('SELECT slug FROM memory_entries WHERE slug IN (' . $placeholders . ') ORDER BY slug');
        $foundStatement->execute($parameters);
        /** @var list<array{slug: string}> $rows */
        $rows = $foundStatement->fetchAll(PDO::FETCH_ASSOC);
        $found = array_column($rows, 'slug');

        if ($found === []) {
            return [];
        }

        $count = $used ? 'uses' : 'offers';
        $last = $used ? 'last_used' : 'last_offered';
        /** @var \PDOStatement $update */
        $update = $this->pdo->prepare(
            'UPDATE memory_entries SET ' . $count . ' = ' . $count . ' + 1, '
            . $last . ' = :date WHERE slug IN (' . $placeholders . ')',
        );
        $update->execute([':date' => $date] + $parameters);

        return $found;
    }

    private function olderThan(string $date, string $cutoff): bool
    {
        return $date !== '' && $date <= $cutoff;
    }

}
