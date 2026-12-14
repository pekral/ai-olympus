<?php

declare(strict_types = 1);

const IL_LIMIT = 64;

const IL_MAX_BLOB_BYTES = 1_048_576;

const IL_MAX_ENTRIES = 200;

const IL_MAX_IDENTIFIER_OUTPUT = 256;

enum IlBlobState
{

    case Missing;
    case Text;
    case NotRegular;
    case TooLarge;
    case Unreadable;

}

final readonly class IlBlob
{

    public function __construct(public IlBlobState $state, public string $text = '')
    {
    }

}

final class IlGit
{

    /**
     * @param list<string> $arguments
     */
    public static function run(array $arguments): ?string
    {
        $process = proc_open(
            ['git', '--literal-pathspecs', ...$arguments],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        $output = is_resource($process) ? (string) stream_get_contents($pipes[1]) : null;

        return is_resource($process) && proc_close($process) === 0 ? $output : null;
    }

    public static function blob(string $head, string $path): IlBlob
    {
        $entry = self::run(['ls-tree', '-z', $head, '--', $path]);

        if ($entry === null || $entry === '') {
            return new IlBlob($entry === null ? IlBlobState::Unreadable : IlBlobState::Missing);
        }

        if (preg_match('/^100(?:644|755) blob ([0-9a-f]{40}(?:[0-9a-f]{24})?)\t/', $entry, $match) !== 1) {
            return new IlBlob(IlBlobState::NotRegular);
        }

        $size = self::run(['cat-file', '-s', $match[1]]);
        $text = $size === null || (int) trim($size) > IL_MAX_BLOB_BYTES ? null : self::run(['cat-file', 'blob', $match[1]]);

        return match (true) {
            $text !== null => new IlBlob(IlBlobState::Text, $text),
            $size !== null && (int) trim($size) > IL_MAX_BLOB_BYTES => new IlBlob(IlBlobState::TooLarge),
            default => new IlBlob(IlBlobState::Unreadable),
        };
    }

}

final class IlPrefixes
{

    /**
     * @var array<string, string>|null
     */
    private readonly ?array $environment;

    private readonly IlValue $config;

    private readonly string $problem;

    public function __construct(IlBlob $config, IlBlob $example)
    {
        $this->environment = match ($example->state) {
            IlBlobState::Missing => [],
            IlBlobState::Text => self::environment($example->text),
            default => null,
        };
        $this->config = match ($config->state) {
            IlBlobState::Missing => IlValue::absent(),
            IlBlobState::Text => self::returned($config->text),
            default => IlValue::unknown(),
        };
        $this->problem = match (true) {
            $config->state === IlBlobState::Missing => '',
            $config->state !== IlBlobState::Text => 'config/database.php at head is not a regular file the script can read',
            $this->config->kind !== IlKind::Collection => 'config/database.php does not return a literal array',
            default => '',
        };
    }

    /**
     * @return string|array{0: string}
     */
    public function generated(IlValue $connection): string|array
    {
        if ($this->config->kind === IlKind::Absent) {
            return '';
        }

        if ($this->problem !== '') {
            return [$this->problem];
        }

        $settings = $this->settings($connection);

        return is_array($settings) ? $settings : $this->prefixOf($settings);
    }

    /**
     * @return \IlValue|array{0: string}
     */
    private function settings(IlValue $connection): IlValue|array
    {
        $name = $connection->isUnset() ? $this->resolve($this->config->item('default')) : $connection;

        if ($name->kind !== IlKind::Text) {
            return ['the connection name is not a literal the script can resolve'];
        }

        $settings = $this->config->item('connections')->item((string) $name->value);

        return $settings->kind === IlKind::Collection ? $settings : ['config/database.php declares no literal connection named in the migration'];
    }

    /**
     * @return string|array{0: string}
     */
    private function prefixOf(IlValue $settings): string|array
    {
        $prefix = $this->resolve($settings->item('prefix'));

        if ($prefix->isUnset() || $prefix->value === '') {
            return '';
        }

        if ($prefix->kind !== IlKind::Text) {
            return ['the connection prefix is not a literal the script can resolve'];
        }

        $indexes = $this->resolve($settings->item('prefix_indexes'));

        return match ($indexes->kind) {
            IlKind::Absent, IlKind::Nothing => '',
            IlKind::Flag, IlKind::Text, IlKind::Number => (bool) $indexes->value ? (string) $prefix->value : '',
            default => ['prefix_indexes of the connection is not a literal the script can resolve'],
        };
    }

    private function resolve(IlValue $value): IlValue
    {
        if ($value->kind !== IlKind::Env) {
            return $value;
        }

        $key = (string) $value->value;

        return match (true) {
            $this->environment === null => IlValue::unknown(),
            array_key_exists($key, $this->environment) => self::cast($this->environment[$key]),
            $value->fallback === null => IlValue::unknown(),
            default => $this->resolve($value->fallback),
        };
    }

    private static function returned(string $source): IlValue
    {
        $parser = new IlParser(IlParser::tokens($source));

        while ($parser->text() !== '' && $parser->text() !== 'return') {
            $parser->position++;
        }

        $parser->position++;

        return $parser->value();
    }

    private static function cast(string $value): IlValue
    {
        return match (strtolower($value)) {
            'true', '(true)' => new IlValue(IlKind::Flag, true),
            'false', '(false)' => new IlValue(IlKind::Flag, false),
            'null', '(null)' => new IlValue(IlKind::Nothing),
            'empty', '(empty)' => IlValue::text(''),
            default => IlValue::text($value),
        };
    }

    /**
     * @return array<string, string>
     */
    private static function environment(string $source): array
    {
        $values = [];

        $lines = preg_split('/\r\n|\n|\r/', $source);

        foreach (is_array($lines) ? $lines : [] as $line) {
            if (preg_match('/^\s*(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*?)\s*$/', $line, $match) === 1) {
                $values[$match[1]] = self::unquote($match[2]);
            }
        }

        return $values;
    }

    private static function unquote(string $value): string
    {
        return preg_match('/^"(.*)"$|^\'(.*)\'$/', $value, $quoted) === 1
            ? $quoted[2] ?? $quoted[1]
            : trim((string) preg_replace('/\s+#.*$/', '', $value));
    }

}

final class IlReport
{

    private int $checked = 0;

    private bool $truncated = false;

    /**
     * @var list<string>
     */
    private array $files = [];

    /**
     * @var list<array<string, string|int|bool>>
     */
    private array $findings = [];

    /**
     * @var array<string, array<string, string|int|bool>>
     */
    private array $notCheckable = [];

    public function file(string $path): void
    {
        $this->files[] = $path;
    }

    public function identifier(string $file, int $line, string $identifier, string $kind): void
    {
        $this->checked++;
        $length = mb_strlen($identifier, 'UTF-8');

        if ($length <= IL_LIMIT) {
            return;
        }

        if (count($this->findings) >= IL_MAX_ENTRIES) {
            $this->truncated = true;

            return;
        }

        $this->findings[] = [
            'file' => $file,
            'file_plain' => self::plainPath($file),
            'identifier' => mb_substr($identifier, 0, IL_MAX_IDENTIFIER_OUTPUT, 'UTF-8'),
            'kind' => $kind,
            'length' => $length,
            'line' => $line,
            'plain' => preg_match('/^[A-Za-z0-9_$]+$/', $identifier) === 1,
        ];
    }

    public function notCheckable(string $file, int $line, string $reason, ?string $method = null): void
    {
        $key = $file . "\0" . $line . "\0" . $reason . "\0" . ($method ?? '');

        if (isset($this->notCheckable[$key])) {
            return;
        }

        if (count($this->notCheckable) >= IL_MAX_ENTRIES) {
            $this->truncated = true;

            return;
        }

        $entry = ['file' => $file, 'file_plain' => self::plainPath($file), 'line' => $line, 'reason' => $reason];

        if ($method !== null) {
            $entry['method'] = mb_substr($method, 0, IL_MAX_IDENTIFIER_OUTPUT, 'UTF-8');
            $entry['method_plain'] = preg_match('/^[A-Za-z0-9_]+$/', $method) === 1;
        }

        $this->notCheckable[$key] = $entry;
    }

    public function exitCode(): int
    {
        return match ($this->status()) {
            'finding' => 3,
            'not-checkable' => 4,
            default => 0,
        };
    }

    public function json(): string
    {
        return json_encode([
            'checked' => $this->checked,
            'files' => $this->files,
            'findings' => $this->findings,
            'limit' => IL_LIMIT,
            'not_checkable' => array_values($this->notCheckable),
            'status' => $this->status(),
            'truncated' => $this->truncated,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function status(): string
    {
        return match (true) {
            $this->findings !== [] => 'finding',
            $this->notCheckable !== [] => 'not-checkable',
            default => 'clean',
        };
    }

    private static function plainPath(string $path): bool
    {
        return preg_match('#^[A-Za-z0-9_./-]+$#', $path) === 1;
    }

}
