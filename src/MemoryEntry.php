<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

final readonly class MemoryEntry
{

    private const PATH_PATTERN = '/^(?=.*[A-Za-z0-9])[\w.\/\\\\:@$-]{1,200}$/';

    private const EXAMPLE_PATTERN = '/^([A-Za-z0-9_.\/-]{1,100}:[1-9]\d{0,5}|supersedes [a-z0-9][a-z0-9-]{0,99})?$/';

    private const MAX_PATHS = 10;

    private const LINE_LIMITS = ['trigger' => 80, 'lesson' => 100, 'rule' => 160, 'evidence' => 120, 'example' => 120];

    /**
     * @param list<string> $paths
     */
    public function __construct(
        public string $slug,
        public string $role,
        public string $trigger,
        public string $lesson,
        public string $rule,
        public string $evidence,
        public array $paths,
        public string $example,
        public string $source,
        public string $added,
        public string $category = '',
        public string $causeKey = '',
    ) {
    }

    /**
     * The one validating constructor of an entry. `memory add` and `memory migrate` both build entries here.
     * The legacy Markdown format has no evidence field and often no source or date, so `$legacy` makes those three optional.
     *
     * @param array<mixed> $data
     */
    public static function fromArray(array $data, bool $legacy = false): self
    {
        [$category, $causeKey] = self::defectKind($data);
        $entry = new self(
            self::text($data, 'slug'),
            self::text($data, 'role'),
            self::text($data, 'trigger'),
            self::text($data, 'lesson'),
            self::text($data, 'rule'),
            self::text($data, 'evidence', required: !$legacy),
            self::paths($data['paths'] ?? []),
            self::text($data, 'example', required: false),
            self::text($data, 'source', required: !$legacy),
            self::text($data, 'added', required: !$legacy),
            $category,
            $causeKey,
        );

        self::assertFormat($entry);

        if (!$legacy) {
            self::assertTldr($entry);
        }

        return $entry;
    }

    /**
     * @param array<string, string> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            $row['slug'],
            $row['role'],
            $row['trigger'],
            $row['lesson'],
            $row['rule'],
            $row['evidence'],
            $row['paths'] === '' ? [] : explode("\n", $row['paths']),
            $row['example'],
            $row['source'],
            $row['added'],
            $row['category'] ?? '',
            $row['cause_key'] ?? '',
        );
    }

    public static function isPath(string $value): bool
    {
        return preg_match(self::PATH_PATTERN, $value) === 1;
    }

    public static function isRole(string $value): bool
    {
        return preg_match('/^[a-z][a-z-]{0,31}$/', $value) === 1;
    }

    public static function isSlug(string $value): bool
    {
        return preg_match('/^[a-z0-9][a-z0-9-]{0,99}$/', $value) === 1;
    }

    public static function isCategory(string $value): bool
    {
        return preg_match('/^[a-z0-9_.\/-]+$/', $value) === 1;
    }

    public static function isCauseKey(string $value): bool
    {
        return preg_match('/^[a-z0-9-]+$/', $value) === 1;
    }

    /**
     * @param array<mixed> $data
     * @return array{0: string, 1: string}
     */
    private static function defectKind(array $data): array
    {
        $category = self::text($data, 'category', required: false);
        $causeKey = self::text($data, 'cause_key', required: false);

        if (($category === '') !== ($causeKey === '')) {
            throw InstallerFailure::memoryEntryInvalid('"category" and "cause_key" must be given together');
        }

        if (($category !== '' && !self::isCategory($category)) || ($causeKey !== '' && !self::isCauseKey($causeKey))) {
            throw InstallerFailure::memoryEntryInvalid('"category" or "cause_key" has the wrong format');
        }

        return [$category, $causeKey];
    }

    private static function assertFormat(self $entry): void
    {
        if (!self::isSlug($entry->slug)) {
            throw InstallerFailure::memoryEntryInvalid('"slug" has the wrong format');
        }

        if (preg_match('/^(\d{4}-\d{2}-\d{2})?$/', $entry->added) !== 1) {
            throw InstallerFailure::memoryEntryInvalid('"added" has the wrong format');
        }

        if (!self::isRole($entry->role)) {
            throw InstallerFailure::memoryEntryInvalid('"role" has the wrong format');
        }
    }

    private static function assertTldr(self $entry): void
    {
        foreach (self::LINE_LIMITS as $field => $limit) {
            if (preg_match('/\A[^\r\n\x{2028}\x{2029}]{0,' . $limit . '}\z/u', $entry->{$field}) !== 1) {
                throw InstallerFailure::memoryEntryInvalid(sprintf('"%s" must be one line of at most %d characters', $field, $limit));
            }
        }

        if (preg_match(self::EXAMPLE_PATTERN, $entry->example) !== 1) {
            throw InstallerFailure::memoryEntryInvalid('"example" must be a file:line pointer or exactly "supersedes <slug>"');
        }

        if (count($entry->paths) > self::MAX_PATHS) {
            throw InstallerFailure::memoryEntryInvalid(sprintf('"paths" must list at most %d file paths', self::MAX_PATHS));
        }
    }

    /**
     * @return list<string>
     */
    private static function paths(mixed $value): array
    {
        $paths = [];

        foreach (is_array($value) ? $value : [null] as $path) {
            if (!is_string($path) || !self::isPath($path)) {
                throw InstallerFailure::memoryEntryInvalid('"paths" must be a list of file paths');
            }

            $paths[] = $path;
        }

        return array_values(array_unique($paths));
    }

    /**
     * @param array<mixed> $data
     */
    private static function text(array $data, string $field, bool $required = true): string
    {
        $value = $data[$field] ?? '';

        if (!is_string($value) || ($required && trim($value) === '')) {
            throw InstallerFailure::memoryEntryInvalid(sprintf('"%s" must be a non-empty string', $field));
        }

        if (preg_match('//u', $value) !== 1) {
            throw InstallerFailure::memoryEntryInvalid(sprintf('"%s" must be valid UTF-8', $field));
        }

        return trim($value);
    }

}
