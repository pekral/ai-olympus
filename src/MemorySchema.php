<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

use PDO;
use PDOException;

final class MemorySchema
{

    private const SCHEMA = <<<'SQL'
        CREATE TABLE IF NOT EXISTS memory_entries (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            slug TEXT NOT NULL UNIQUE, role TEXT NOT NULL, category TEXT NOT NULL DEFAULT '',
            cause_key TEXT NOT NULL DEFAULT '', "trigger" TEXT NOT NULL, lesson TEXT NOT NULL,
            rule TEXT NOT NULL, evidence TEXT NOT NULL, paths TEXT NOT NULL, example TEXT NOT NULL,
            source TEXT NOT NULL, added TEXT NOT NULL, offers INTEGER NOT NULL DEFAULT 0,
            uses INTEGER NOT NULL DEFAULT 0, last_offered TEXT NOT NULL DEFAULT '',
            last_used TEXT NOT NULL DEFAULT ''
        );
        CREATE VIRTUAL TABLE IF NOT EXISTS memory_fts USING fts5("trigger", lesson, rule, evidence, paths, example, tokenize = 'porter unicode61');
        SQL;

    public static function open(string $path): PDO
    {
        MemoryStore::assertDriver('sqlite');

        try {
            $pdo = new PDO('sqlite:' . $path, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]);
            $pdo->exec(self::SCHEMA);
            self::upgrade($pdo);
        } catch (PDOException $exception) {
            throw MemoryUnavailable::database($exception->getMessage());
        }

        return $pdo;
    }

    private static function upgrade(PDO $pdo): void
    {
        $names = self::columnNames($pdo);
        $columns = [
            'category' => 'ALTER TABLE memory_entries ADD COLUMN category TEXT NOT NULL DEFAULT \'\'',
            'cause_key' => 'ALTER TABLE memory_entries ADD COLUMN cause_key TEXT NOT NULL DEFAULT \'\'',
            'last_offered' => 'ALTER TABLE memory_entries ADD COLUMN last_offered TEXT NOT NULL DEFAULT \'\'',
            'last_used' => 'ALTER TABLE memory_entries ADD COLUMN last_used TEXT NOT NULL DEFAULT \'\'',
            'offers' => 'ALTER TABLE memory_entries ADD COLUMN offers INTEGER NOT NULL DEFAULT 0',
            'uses' => 'ALTER TABLE memory_entries ADD COLUMN uses INTEGER NOT NULL DEFAULT 0',
        ];

        if (array_diff(array_keys($columns), $names) === []) {
            return;
        }

        $pdo->exec('BEGIN IMMEDIATE');

        try {
            $names = self::columnNames($pdo);

            foreach ($columns as $name => $statement) {
                if (!in_array($name, $names, strict: true)) {
                    $pdo->exec($statement);
                }
            }

            $pdo->exec('COMMIT');
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->exec('ROLLBACK');
            }

            throw $exception;
        }
    }

    /**
     * @return list<string>
     */
    private static function columnNames(PDO $pdo): array
    {
        /** @var \PDOStatement $statement */
        $statement = $pdo->query('PRAGMA table_info(memory_entries)');
        /** @var list<array{name: string}> $columns */
        $columns = $statement->fetchAll(PDO::FETCH_ASSOC);

        return array_column($columns, 'name');
    }

}
