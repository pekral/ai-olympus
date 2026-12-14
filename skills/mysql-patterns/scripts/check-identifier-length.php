#!/usr/bin/env php
<?php

declare(strict_types = 1);

const IL_USAGE = <<<'TXT'
Usage: check-identifier-length.php --base <sha> --head <sha>

Checks the index and foreign-key names of the Laravel migrations that change between two commits
against the MySQL identifier limit of 64 characters. A name of exactly 64 characters is valid.

The script lists the changed files itself (git diff --name-only -z --no-renames <base> <head>) and
reads each one as a git blob of <head>, never from the disk. It reads config/database.php and
.env.example the same way, never .env. It never includes, requires, or executes a file of the
project, never connects to a database, and writes nothing. A symbolic link or a submodule entry is
not read and is reported as not checkable.

A changed .php file is a migration when it declares a class that extends a class named *Migration.
The check covers index(), unique(), fullText(), spatialIndex(), foreign(), rawIndex(), renameIndex()
(the new name), the fluent column modifiers ->index(), ->unique(), ->fullText(), ->spatialIndex(),
the *morphs() family, and foreignId(), foreignUuid(), foreignUlid(), and foreignIdFor() with
->constrained() or ->references(). A primary key is skipped: MySQL always names it PRIMARY.
A generated name is lower-cased {prefix}{table}_{columns joined by _}_{type} with "-" and "." changed
to "_". The table prefix counts only when the connection sets prefix_indexes, and never on an
explicit name. A construct whose name the script cannot compute is reported as not checkable.

--base, --head  Full commit SHAs (40 or 64 hexadecimal characters). No other argument is accepted.

stdout: one JSON document with "status" (clean|finding|not-checkable), "limit", "files",
        "checked", "findings" ({file, file_plain, line, identifier, plain, length, kind, type}),
        "not_checkable" ({file, file_plain, line, reason}), and "truncated". Every value read from
        the branch is JSON-escaped; "plain" is true only for an identifier of [A-Za-z0-9_$].
exit:   0 clean, 3 at least one identifier is longer than 64 characters (not-checkable entries are
        listed too), 4 no finding but at least one construct is not checkable, 1 usage error,
        2 a commit or a blob cannot be read. Treat any other status as not verified, never clean.

TXT;

const IL_LIMIT = 64;

const IL_SHA = '/^[0-9a-f]{40}([0-9a-f]{24})?$/';

const IL_MAX_BLOB_BYTES = 1048576;

const IL_MAX_ENTRIES = 200;

const IL_MAX_IDENTIFIER_OUTPUT = 256;

const IL_INDEX_TYPES = ['index' => 'index', 'unique' => 'unique', 'fulltext' => 'fulltext', 'spatialindex' => 'spatialindex', 'foreign' => 'foreign'];

const IL_MORPHS = [
    'morphs', 'nullablemorphs', 'numericmorphs', 'nullablenumericmorphs', 'uuidmorphs', 'nullableuuidmorphs', 'ulidmorphs', 'nullableulidmorphs',
];

const IL_FOREIGN_IDS = ['foreignid' => 0, 'foreignuuid' => 0, 'foreignulid' => 0, 'foreignidfor' => 1];

const IL_COLUMN_DEFAULTS = [
    'id' => 'id', 'softdeletes' => 'deleted_at', 'softdeletestz' => 'deleted_at', 'softdeletesdatetime' => 'deleted_at',
    'remembertoken' => 'remember_token',
];

const IL_COLUMN_METHODS = [
    'char', 'string', 'tinytext', 'text', 'mediumtext', 'longtext', 'integer', 'tinyinteger', 'smallinteger', 'mediuminteger', 'biginteger',
    'unsignedinteger', 'unsignedtinyinteger', 'unsignedsmallinteger', 'unsignedmediuminteger', 'unsignedbiginteger', 'float', 'double',
    'decimal', 'unsignedfloat', 'unsigneddouble', 'unsigneddecimal', 'boolean', 'enum', 'set', 'json', 'jsonb', 'date', 'datetime',
    'datetimetz', 'time', 'timetz', 'timestamp', 'timestamptz', 'year', 'binary', 'uuid', 'ulid', 'ipaddress', 'macaddress', 'geometry',
    'geography', 'point', 'linestring', 'polygon', 'geometrycollection', 'multipoint', 'multilinestring', 'multipolygon', 'multipolygonz',
    'computed', 'vector', 'increments', 'integerincrements', 'tinyincrements', 'smallincrements', 'mediumincrements', 'bigincrements', 'id',
    'softdeletes', 'softdeletestz', 'softdeletesdatetime', 'remembertoken',
];

const IL_TABLE_METHODS = [
    'timestamps', 'nullabletimestamps', 'timestampstz', 'nullabletimestampstz', 'datetimes', 'droptimestamps', 'droptimestampstz',
    'dropsoftdeletes', 'dropsoftdeletestz', 'dropremembertoken', 'dropmorphs', 'dropcolumn', 'renamecolumn', 'dropprimary', 'dropunique',
    'dropindex', 'dropfulltext', 'dropspatialindex', 'dropforeign', 'dropconstrainedforeignid', 'dropforeignidfor',
    'dropconstrainedforeignidfor', 'rename', 'drop', 'dropifexists', 'create', 'temporary', 'engine', 'charset', 'collation', 'comment',
    'primary', 'removecolumn',
];

const IL_FLUENT_INDEXES = ['index' => 'index', 'unique' => 'unique', 'fulltext' => 'fulltext', 'spatialindex' => 'spatialindex'];

const IL_NAME_CALLS = [
    'index', 'unique', 'fulltext', 'spatialindex', 'foreign', 'rawindex', 'renameindex', 'constrained', 'references', 'morphs', 'nullablemorphs',
    'numericmorphs', 'nullablenumericmorphs', 'uuidmorphs', 'nullableuuidmorphs', 'ulidmorphs', 'nullableulidmorphs', 'foreignid',
    'foreignuuid', 'foreignulid', 'foreignidfor',
];

const IL_SKIPPED_TOKENS = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG];

enum IlKind
{

    case Text;
    case Absent;
    case Nothing;
    case Flag;
    case Number;
    case Collection;
    case Env;
    case Unknown;

}

final readonly class IlValue
{

    /**
     * @param array<int|string, IlValue> $items
     */
    public function __construct(public IlKind $kind, public string|bool|int|null $value = null, public array $items = [], public ?IlValue $fallback = null)
    {
    }

    public static function unknown(): self
    {
        return new self(IlKind::Unknown);
    }

    public static function absent(): self
    {
        return new self(IlKind::Absent);
    }

    public function item(string $key): self
    {
        return $this->kind === IlKind::Collection ? ($this->items[$key] ?? self::absent()) : self::unknown();
    }

    /**
     * @return list<string>|null
     */
    public function columns(): ?array
    {
        if ($this->kind === IlKind::Text) {
            return [(string) $this->value];
        }

        if ($this->kind !== IlKind::Collection || $this->items === [] || !array_is_list($this->items)) {
            return null;
        }

        $columns = [];

        foreach ($this->items as $item) {
            if ($item->kind !== IlKind::Text) {
                return null;
            }

            $columns[] = (string) $item->value;
        }

        return $columns;
    }

}

final readonly class IlArguments
{

    /**
     * @param list<IlValue> $positional
     * @param array<string, IlValue> $named
     */
    public function __construct(public array $positional, public array $named, public bool $spread, public int $end)
    {
    }

    public function get(int $position, string $name): IlValue
    {
        if ($this->spread) {
            return IlValue::unknown();
        }

        return $this->named[$name] ?? $this->positional[$position] ?? IlValue::absent();
    }

    public function first(): IlValue
    {
        if ($this->spread) {
            return IlValue::unknown();
        }

        return $this->positional[0] ?? (array_values($this->named)[0] ?? IlValue::absent());
    }

}

final readonly class IlCall
{

    public function __construct(public string $name, public int $line, public int $nameIndex, public IlArguments $arguments)
    {
    }

}

final class IlParser
{

    /**
     * @param list<PhpToken> $tokens
     */
    public function __construct(private readonly array $tokens, public int $position = 0)
    {
    }

    /**
     * @return list<PhpToken>
     */
    public static function tokens(string $source): array
    {
        return array_values(array_filter(PhpToken::tokenize($source), static fn (PhpToken $token): bool => !$token->is(IL_SKIPPED_TOKENS)));
    }

    public function text(int $offset = 0): string
    {
        return $this->tokens[$this->position + $offset]->text ?? '';
    }

    public function value(): IlValue
    {
        $value = $this->primary();

        if (!in_array($this->text(), [',', ')', ']', ';', '=>', ''], true)) {
            $this->skip();

            return IlValue::unknown();
        }

        return $value;
    }

    public function arguments(): IlArguments
    {
        $this->position++;
        $positional = [];
        $named = [];
        $spread = false;

        while ($this->text() !== ')' && $this->text() !== '') {
            $start = $this->position;

            if ($this->text() === '...') {
                $spread = true;
            }

            if (($this->tokens[$this->position] ?? null)?->id === T_STRING && $this->text(1) === ':') {
                $name = $this->text();
                $this->position += 2;
                $named[$name] = $this->value();
            } else {
                $positional[] = $this->value();
            }

            if ($this->text() === ',') {
                $this->position++;
            }

            if ($this->position === $start) {
                $this->position++;
            }
        }

        $this->position++;

        return new IlArguments($positional, $named, $spread, $this->position);
    }

    public function skip(): void
    {
        $depth = 0;

        while (($token = $this->tokens[$this->position] ?? null) !== null) {
            if (in_array($token->text, ['(', '[', '{'], true) || $token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
            } elseif (in_array($token->text, [')', ']', '}'], true)) {
                if ($depth === 0) {
                    return;
                }

                $depth--;
            } elseif ($depth === 0 && in_array($token->text, [',', ';', '=>'], true)) {
                return;
            }

            $this->position++;
        }
    }

    private function primary(): IlValue
    {
        $token = $this->tokens[$this->position] ?? null;

        if ($token === null) {
            return IlValue::unknown();
        }

        if ($token->text === '[' || ($token->id === T_ARRAY && $this->text(1) === '(')) {
            return $this->collection($token->text === '[' ? ']' : ')');
        }

        if ($token->id === T_STRING && strtolower($token->text) === 'env' && $this->text(1) === '(') {
            return $this->env();
        }

        $value = match (true) {
            $token->id === T_CONSTANT_ENCAPSED_STRING => new IlValue(IlKind::Text, self::unquote($token->text)),
            $token->id === T_LNUMBER => new IlValue(IlKind::Number, (int) $token->text),
            $token->id === T_STRING && in_array(strtolower($token->text), ['true', 'false'], true) => new IlValue(IlKind::Flag, strtolower($token->text) === 'true'),
            $token->id === T_STRING && strtolower($token->text) === 'null' => new IlValue(IlKind::Nothing),
            default => null,
        };

        if ($value === null) {
            $this->skip();

            return IlValue::unknown();
        }

        $this->position++;

        return $value;
    }

    private function collection(string $closing): IlValue
    {
        $this->position += $closing === ']' ? 1 : 2;
        $items = [];

        while ($this->text() !== $closing && $this->text() !== '') {
            $start = $this->position;
            $first = $this->value();

            if ($this->text() === '=>') {
                $this->position++;
                $value = $this->value();

                if ($first->kind === IlKind::Text || $first->kind === IlKind::Number) {
                    $items[(string) $first->value] = $value;
                }
            } else {
                $items[] = $first;
            }

            if ($this->text() === ',') {
                $this->position++;
            }

            if ($this->position === $start) {
                $this->position++;
            }
        }

        $this->position++;

        return new IlValue(IlKind::Collection, null, $items);
    }

    private function env(): IlValue
    {
        $this->position++;
        $arguments = $this->arguments();
        $name = $arguments->get(0, 'key');

        if ($name->kind !== IlKind::Text) {
            return IlValue::unknown();
        }

        return new IlValue(IlKind::Env, $name->value, [], $arguments->positional[1] ?? $arguments->named['default'] ?? null);
    }

    private static function unquote(string $text): string
    {
        $body = substr($text, 1, -1);

        return $text[0] === '\'' ? strtr($body, ['\\\'' => '\'', '\\\\' => '\\']) : stripcslashes($body);
    }

}

final class IlGit
{

    /**
     * @param list<string> $arguments
     */
    public static function run(array $arguments): ?string
    {
        $process = proc_open(['git', '--literal-pathspecs', ...$arguments], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        $output = is_resource($process) ? (string) stream_get_contents($pipes[1]) : null;

        return is_resource($process) && proc_close($process) === 0 ? $output : null;
    }

    public static function blob(string $head, string $path): string|false|null
    {
        $entry = self::run(['ls-tree', '-z', $head, '--', $path]);

        if ($entry === null) {
            return false;
        }

        if ($entry === '') {
            return null;
        }

        if (preg_match('/^(\d{6}) (\w+) ([0-9a-f]{40}(?:[0-9a-f]{24})?)\t/', $entry, $match) !== 1 || !in_array($match[1], ['100644', '100755'], true)) {
            return 'not-regular';
        }

        $size = self::run(['cat-file', '-s', $match[3]]);

        if ($size === null) {
            return false;
        }

        if ((int) trim($size) > IL_MAX_BLOB_BYTES) {
            return 'too-large';
        }

        return self::run(['cat-file', 'blob', $match[3]]) ?? false;
    }

}

final class IlPrefixes
{

    /**
     * @var array<string, string>|null
     */
    private ?array $environment;

    private readonly IlValue $config;

    private readonly string $configProblem;

    public function __construct(string|false|null $config, string|false|null $example)
    {
        $this->environment = match (true) {
            $example === null => [],
            $example === false, $example === 'not-regular', $example === 'too-large' => null,
            default => self::environment($example),
        };

        if ($config === null) {
            $this->config = IlValue::absent();
            $this->configProblem = '';
        } elseif ($config === false || $config === 'not-regular' || $config === 'too-large') {
            $this->config = IlValue::unknown();
            $this->configProblem = 'config/database.php at head is not a regular file the script can read';
        } else {
            $parser = new IlParser(IlParser::tokens($config));
            $value = IlValue::unknown();

            while ($parser->text() !== '') {
                if ($parser->text() === 'return') {
                    $parser->position++;
                    $value = $parser->value();

                    break;
                }

                $parser->position++;
            }

            $this->config = $value;
            $this->configProblem = $value->kind === IlKind::Collection ? '' : 'config/database.php does not return a literal array';
        }
    }

    /**
     * @return string|array{0: string}
     */
    public function generated(IlValue $connection): string|array
    {
        if ($this->config->kind === IlKind::Absent) {
            return '';
        }

        if ($this->configProblem !== '') {
            return [$this->configProblem];
        }

        $name = $connection;

        if ($connection->kind === IlKind::Absent || $connection->kind === IlKind::Nothing) {
            $name = $this->resolve($this->config->item('default'));
        }

        if ($name->kind !== IlKind::Text) {
            return ['the connection name is not a literal the script can resolve'];
        }

        $settings = $this->config->item('connections')->item((string) $name->value);

        if ($settings->kind !== IlKind::Collection) {
            return ['config/database.php declares no literal connection named in the migration'];
        }

        $prefix = $this->resolve($settings->item('prefix'));

        if ($prefix->kind === IlKind::Absent || $prefix->kind === IlKind::Nothing || ($prefix->kind === IlKind::Text && $prefix->value === '')) {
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

        if ($this->environment === null) {
            return IlValue::unknown();
        }

        if (array_key_exists((string) $value->value, $this->environment)) {
            return self::cast($this->environment[(string) $value->value]);
        }

        return $value->fallback === null ? IlValue::unknown() : $this->resolve($value->fallback);
    }

    private static function cast(string $value): IlValue
    {
        return match (strtolower($value)) {
            'true', '(true)' => new IlValue(IlKind::Flag, true),
            'false', '(false)' => new IlValue(IlKind::Flag, false),
            'null', '(null)' => new IlValue(IlKind::Nothing),
            'empty', '(empty)' => new IlValue(IlKind::Text, ''),
            default => new IlValue(IlKind::Text, $value),
        };
    }

    /**
     * @return array<string, string>
     */
    private static function environment(string $source): array
    {
        $values = [];

        foreach (preg_split('/\r\n|\n|\r/', $source) ?: [] as $line) {
            if (preg_match('/^\s*(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*?)\s*$/', $line, $match) !== 1) {
                continue;
            }

            $value = $match[2];

            if (preg_match('/^"(.*)"$|^\'(.*)\'$/', $value, $quoted) === 1) {
                $value = $quoted[2] ?? $quoted[1];
            } else {
                $value = trim((string) preg_replace('/\s+#.*$/', '', $value));
            }

            $values[$match[1]] = $value;
        }

        return $values;
    }

}

final class IlReport
{

    public int $checked = 0;

    public bool $truncated = false;

    /**
     * @var list<string>
     */
    public array $files = [];

    /**
     * @var list<array<string, string|int|bool>>
     */
    public array $findings = [];

    /**
     * @var array<string, array<string, string|int|bool>>
     */
    public array $notCheckable = [];

    public function identifier(string $file, int $line, string $identifier, string $kind, string $type): void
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
            'line' => $line,
            'identifier' => mb_substr($identifier, 0, IL_MAX_IDENTIFIER_OUTPUT, 'UTF-8'),
            'plain' => preg_match('/^[A-Za-z0-9_$]+$/', $identifier) === 1,
            'length' => $length,
            'kind' => $kind,
            'type' => $type,
        ];
    }

    public function notCheckable(string $file, int $line, string $reason): void
    {
        $key = $file . "\0" . $line . "\0" . $reason;

        if (isset($this->notCheckable[$key])) {
            return;
        }

        if (count($this->notCheckable) >= IL_MAX_ENTRIES) {
            $this->truncated = true;

            return;
        }

        $this->notCheckable[$key] = ['file' => $file, 'file_plain' => self::plainPath($file), 'line' => $line, 'reason' => $reason];
    }

    public function status(): string
    {
        return match (true) {
            $this->findings !== [] => 'finding',
            $this->notCheckable !== [] => 'not-checkable',
            default => 'clean',
        };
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
            'status' => $this->status(),
            'limit' => IL_LIMIT,
            'files' => $this->files,
            'checked' => $this->checked,
            'findings' => $this->findings,
            'not_checkable' => array_values($this->notCheckable),
            'truncated' => $this->truncated,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private static function plainPath(string $path): bool
    {
        return preg_match('#^[A-Za-z0-9_./-]+$#', $path) === 1;
    }

}

final class IlMigration
{

    /**
     * @var list<PhpToken>
     */
    private readonly array $tokens;

    /**
     * @var array<int, true>
     */
    private array $consumed = [];

    /**
     * @var array<int, true>
     */
    private array $closures = [];

    public function __construct(string $source, private readonly string $file, private readonly IlPrefixes $prefixes, private readonly IlReport $report)
    {
        $this->tokens = IlParser::tokens($source);
    }

    public function isMigration(): bool
    {
        foreach ($this->tokens as $index => $token) {
            $parent = $this->tokens[$index + 1] ?? null;

            if ($token->id === T_EXTENDS && $parent !== null && preg_match('/(^|\\\\)\w*Migration$/', $parent->text) === 1) {
                return true;
            }
        }

        return false;
    }

    public function check(): void
    {
        foreach ($this->tokens as $index => $token) {
            if ($this->isSchema($token) && ($this->tokens[$index + 1]->text ?? '') === '::') {
                $this->schemaCall($index + 2);
            }
        }

        foreach ($this->tokens as $index => $token) {
            if ($token->is([T_FUNCTION, T_FN]) && !isset($this->closures[$index]) && $this->hasBlueprintParameter($index)) {
                $this->report->notCheckable($this->file, $token->line, 'a Blueprint is used outside a Schema::create() or Schema::table() closure');
            }

            $name = strtolower($this->tokens[$index + 1]->text ?? '');
            $isCall = $token->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR]) && ($this->tokens[$index + 2]->text ?? '') === '(';

            if ($isCall && !isset($this->consumed[$index + 1]) && in_array($name, IL_NAME_CALLS, true)) {
                $this->report->notCheckable($this->file, $token->line, 'an index or foreign-key call outside a recognised Blueprint chain');
            }
        }
    }

    private function isSchema(PhpToken $token): bool
    {
        return ($token->id === T_STRING && $token->text === 'Schema')
            || ($token->is([T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED]) && str_ends_with($token->text, '\\Schema'));
    }

    private function schemaCall(int $index): void
    {
        $parser = new IlParser($this->tokens, $index);
        $method = strtolower($parser->text());
        $connection = IlValue::absent();

        if ($method === 'connection' && $parser->text(1) === '(') {
            $parser->position++;
            $connection = $parser->arguments()->get(0, 'name');

            if ($parser->text() !== '->') {
                return;
            }

            $method = strtolower($parser->text(1));
            $parser->position++;
        }

        if (!in_array($method, ['create', 'table'], true) || $parser->text(1) !== '(') {
            return;
        }

        $line = $this->tokens[$parser->position]->line;
        $parser->position += 2;
        $table = $parser->value();

        if ($parser->text() === ',') {
            $parser->position++;
        }

        if ($parser->text() === 'static') {
            $parser->position++;
        }

        if (!(($this->tokens[$parser->position] ?? null)?->is([T_FUNCTION, T_FN]) ?? false)) {
            $this->report->notCheckable($this->file, $line, 'the Schema callback is not a closure literal');

            return;
        }

        $this->closures[$parser->position] = true;
        $this->closure($parser, $table->kind === IlKind::Text ? (string) $table->value : null, $this->prefixes->generated($connection));
    }

    private function hasBlueprintParameter(int $index): bool
    {
        $parser = new IlParser($this->tokens, $index + 1);

        if ($parser->text() === '&') {
            $parser->position++;
        }

        if (($this->tokens[$parser->position] ?? null)?->id === T_STRING && $parser->text(1) === '(') {
            $parser->position++;
        }

        if ($parser->text() !== '(') {
            return false;
        }

        $end = $this->matching($parser->position);

        for ($position = $parser->position; $position < $end; $position++) {
            if (preg_match('/(^|\\\\)Blueprint$/', $this->tokens[$position]->text) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param string|array{0: string} $prefix
     */
    private function closure(IlParser $parser, ?string $table, string|array $prefix): void
    {
        $parser->position++;
        $open = $parser->position;
        $close = $this->matching($open);
        $variable = null;

        for ($position = $open; $position < $close; $position++) {
            if ($this->tokens[$position]->id === T_VARIABLE) {
                $variable = $this->tokens[$position]->text;

                break;
            }
        }

        $position = $close + 1;

        while (($this->tokens[$position] ?? null) !== null && !in_array($this->tokens[$position]->text, ['{', '=>'], true)) {
            $position++;
        }

        if ($variable === null) {
            return;
        }

        $end = ($this->tokens[$position]->text ?? '') === '{' ? $this->matching($position) : $this->arrowEnd($position + 1);

        for ($current = $position + 1; $current < $end; $current++) {
            if ($this->tokens[$current]->id === T_VARIABLE && $this->tokens[$current]->text === $variable) {
                $current = $this->blueprintUse($current, $table, $prefix) - 1;
            }
        }
    }

    /**
     * @param string|array{0: string} $prefix
     */
    private function blueprintUse(int $index, ?string $table, string|array $prefix): int
    {
        $line = $this->tokens[$index]->line;

        if (!(($this->tokens[$index + 1] ?? null)?->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR]) ?? false)) {
            $this->report->notCheckable($this->file, $line, 'the Blueprint variable is passed on or reassigned');

            return $index + 1;
        }

        $name = $this->tokens[$index + 2] ?? null;

        if ($name === null || $name->id !== T_STRING) {
            $this->report->notCheckable($this->file, $line, 'a dynamic method call on the Blueprint');

            return $index + 2;
        }

        if (($this->tokens[$index + 3]->text ?? '') !== '(') {
            return $index + 3;
        }

        $parser = new IlParser($this->tokens, $index + 3);
        $call = new IlCall(strtolower($name->text), $name->line, $index + 2, $parser->arguments());
        $chain = [];

        while ($parser->text() === '->' || $parser->text() === '?->') {
            $link = $this->tokens[$parser->position + 1] ?? null;

            if ($link === null || $link->id !== T_STRING || $parser->text(2) !== '(') {
                $this->report->notCheckable($this->file, $line, 'a dynamic or non-call link in a Blueprint chain');

                break;
            }

            $parser->position += 2;
            $chain[] = new IlCall(strtolower($link->text), $link->line, $parser->position - 1, $parser->arguments());
        }

        foreach ([$call, ...$chain] as $consumed) {
            $this->consumed[$consumed->nameIndex] = true;
        }

        (new IlCallCheck($this->file, $table, $prefix, $this->report))->check($call, $chain);

        return $parser->position;
    }

    private function matching(int $open): int
    {
        $depth = 0;

        for ($position = $open; isset($this->tokens[$position]); $position++) {
            $text = $this->tokens[$position]->text;

            if (in_array($text, ['(', '[', '{'], true) || $this->tokens[$position]->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
                $depth++;
            } elseif (in_array($text, [')', ']', '}'], true) && --$depth === 0) {
                return $position;
            }
        }

        return $position;
    }

    private function arrowEnd(int $start): int
    {
        $parser = new IlParser($this->tokens, $start);
        $parser->skip();

        return $parser->position;
    }

}

final readonly class IlCallCheck
{

    /**
     * @param string|array{0: string} $prefix
     */
    public function __construct(private string $file, private ?string $table, private string|array $prefix, private IlReport $report)
    {
    }

    /**
     * @param list<IlCall> $chain
     */
    public function check(IlCall $call, array $chain): void
    {
        $name = $call->name;
        $arguments = $call->arguments;

        if (isset(IL_INDEX_TYPES[$name])) {
            $this->index($call->line, IL_INDEX_TYPES[$name], $arguments->get(0, 'columns'), $arguments->get(1, 'name'));
        } elseif ($name === 'rawindex' || $name === 'renameindex') {
            $this->explicitOnly($call->line, $name === 'rawindex' ? 'index' : 'rename', $arguments->get(1, $name === 'rawindex' ? 'name' : 'to'));
        } elseif (in_array($name, IL_MORPHS, true)) {
            $this->morphs($call);
        } elseif (isset(IL_FOREIGN_IDS[$name])) {
            $column = $arguments->get(IL_FOREIGN_IDS[$name], 'column');
            $this->foreignId($call->line, $column->kind === IlKind::Text ? (string) $column->value : null, $chain);
        } elseif (in_array($name, IL_COLUMN_METHODS, true) || $name === 'addcolumn') {
            $column = $name === 'addcolumn' ? $arguments->get(1, 'name') : $arguments->get(0, 'column');
            $columnName = match ($column->kind) {
                IlKind::Text => (string) $column->value,
                IlKind::Absent => IL_COLUMN_DEFAULTS[$name] ?? null,
                default => null,
            };
            $this->fluent($columnName, $chain);
        } elseif (!in_array($name, IL_TABLE_METHODS, true)) {
            $this->report->notCheckable($this->file, $call->line, 'the script cannot check the method ' . $name . '() (a macro, an extension, or a nested column group)');
        }
    }

    private function index(int $line, string $type, IlValue $columns, IlValue $name): void
    {
        if ($name->kind === IlKind::Text) {
            $this->report->identifier($this->file, $line, (string) $name->value, 'explicit', $type);

            return;
        }

        if ($name->kind !== IlKind::Absent && $name->kind !== IlKind::Nothing) {
            $this->report->notCheckable($this->file, $line, 'the index name is not a literal');

            return;
        }

        $list = $columns->columns();

        if ($list === null) {
            $this->report->notCheckable($this->file, $line, 'the index columns are not literals');

            return;
        }

        $this->generated($line, $list, $type);
    }

    private function explicitOnly(int $line, string $type, IlValue $name): void
    {
        if ($name->kind === IlKind::Text) {
            $this->report->identifier($this->file, $line, (string) $name->value, 'explicit', $type);

            return;
        }

        $this->report->notCheckable($this->file, $line, 'the index name is not a literal');
    }

    private function morphs(IlCall $call): void
    {
        $base = $call->arguments->get(0, 'name');
        $columns = $base->kind === IlKind::Text
            ? new IlValue(IlKind::Collection, null, [new IlValue(IlKind::Text, $base->value . '_type'), new IlValue(IlKind::Text, $base->value . '_id')])
            : IlValue::unknown();

        $this->index($call->line, 'index', $columns, $call->arguments->get(1, 'indexName'));
    }

    /**
     * @param list<IlCall> $chain
     */
    private function foreignId(int $line, ?string $column, array $chain): void
    {
        $fluent = [];

        foreach ($chain as $link) {
            if ($link->name === 'constrained' || $link->name === 'references') {
                $name = $link->arguments->get($link->name === 'constrained' ? 2 : 1, 'indexName');
                $columns = $column === null ? IlValue::unknown() : new IlValue(IlKind::Text, $column);
                $this->index($link->line, 'foreign', $columns, $name);

                break;
            }

            $fluent[] = $link;
        }

        if ($column === null && $fluent !== [] && $fluent === $chain) {
            $this->report->notCheckable($this->file, $line, 'the foreign-key column is not a literal');
        }

        $this->fluent($column, $fluent);
    }

    /**
     * @param list<IlCall> $chain
     */
    private function fluent(?string $column, array $chain): void
    {
        foreach ($chain as $link) {
            if (!isset(IL_FLUENT_INDEXES[$link->name])) {
                continue;
            }

            $value = $link->arguments->first();

            if ($value->kind === IlKind::Flag && $value->value === true) {
                $value = IlValue::absent();
            }

            $columns = $column === null ? IlValue::unknown() : new IlValue(IlKind::Text, $column);
            $this->index($link->line, IL_FLUENT_INDEXES[$link->name], $columns, $value);
        }
    }

    /**
     * @param list<string> $columns
     */
    private function generated(int $line, array $columns, string $type): void
    {
        if ($this->table === null) {
            $this->report->notCheckable($this->file, $line, 'the table name is not a literal, so the generated name is unknown');

            return;
        }

        if (is_array($this->prefix)) {
            $this->report->notCheckable($this->file, $line, $this->prefix[0]);

            return;
        }

        if ($this->prefix !== '' && str_contains($this->table, '.')) {
            $this->report->notCheckable($this->file, $line, 'a schema-qualified table with an index prefix depends on the Laravel version');

            return;
        }

        $name = str_replace(['-', '.'], '_', strtolower($this->prefix . $this->table . '_' . implode('_', $columns) . '_' . $type));
        $this->report->identifier($this->file, $line, $name, 'generated', $type);
    }

}

/**
 * @param list<string> $arguments
 * @return array{base: string, head: string}|null
 */
function ilArguments(array $arguments): ?array
{
    if (count($arguments) !== 4) {
        return null;
    }

    $values = [];

    for ($index = 0; $index < 4; $index += 2) {
        $flag = $arguments[$index];

        if (!in_array($flag, ['--base', '--head'], true) || isset($values[$flag]) || preg_match(IL_SHA, $arguments[$index + 1]) !== 1) {
            return null;
        }

        $values[$flag] = $arguments[$index + 1];
    }

    return isset($values['--base'], $values['--head']) ? ['base' => $values['--base'], 'head' => $values['--head']] : null;
}

function ilFail(int $code, string $message): int
{
    fwrite(STDERR, 'check-identifier-length.php: ' . $message . "\n");

    return $code;
}

$arguments = array_slice($argv, 1);

if ($arguments === ['--help']) {
    echo IL_USAGE;

    exit(0);
}

$commits = ilArguments($arguments);

if ($commits === null) {
    fwrite(STDERR, IL_USAGE);

    exit(1);
}

foreach ($commits as $commit) {
    if (IlGit::run(['rev-parse', '--verify', '--quiet', $commit . '^{commit}']) === null) {
        exit(ilFail(2, 'a commit does not resolve: ' . $commit));
    }
}

$changed = IlGit::run(['diff', '--name-only', '-z', '--no-renames', '--no-ext-diff', $commits['base'], $commits['head']]);

if ($changed === null) {
    exit(ilFail(2, 'git diff failed'));
}

$configBlob = IlGit::blob($commits['head'], 'config/database.php');
$exampleBlob = IlGit::blob($commits['head'], '.env.example');
$prefixes = new IlPrefixes($configBlob, $exampleBlob);
$report = new IlReport();

foreach (array_filter(explode("\0", $changed), static fn (string $path): bool => str_ends_with(strtolower($path), '.php')) as $path) {
    $source = IlGit::blob($commits['head'], $path);

    if ($source === false) {
        exit(ilFail(2, 'a changed file cannot be read at head'));
    }

    if ($source === null) {
        continue;
    }

    if ($source === 'not-regular' || $source === 'too-large') {
        $report->notCheckable($path, 0, $source === 'not-regular' ? 'a symbolic link or a submodule is not read' : 'the file is larger than 1 MiB');

        continue;
    }

    $migration = new IlMigration($source, $path, $prefixes, $report);

    if (!$migration->isMigration()) {
        continue;
    }

    $report->files[] = $path;
    $migration->check();
}

echo $report->json(), "\n";

exit($report->exitCode());
