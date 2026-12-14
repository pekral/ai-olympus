<?php

declare(strict_types = 1);

const IL_INDEX_TYPES = ['foreign' => 'foreign', 'fulltext' => 'fulltext', 'index' => 'index', 'spatialindex' => 'spatialindex', 'unique' => 'unique'];

const IL_EXPLICIT_NAMES = ['rawindex' => 'name', 'renameindex' => 'to'];

const IL_MORPHS = [
    'morphs', 'nullablemorphs', 'numericmorphs', 'nullablenumericmorphs', 'uuidmorphs', 'nullableuuidmorphs', 'ulidmorphs', 'nullableulidmorphs',
];

const IL_FOREIGN_IDS = ['foreignid' => 0, 'foreignidfor' => 1, 'foreignulid' => 0, 'foreignuuid' => 0];

const IL_COLUMN_DEFAULTS = [
    'id' => 'id',
    'remembertoken' => 'remember_token',
    'softdeletes' => 'deleted_at',
    'softdeletesdatetime' => 'deleted_at',
    'softdeletestz' => 'deleted_at',
];

const IL_COLUMN_METHODS = [
    'addcolumn', 'char', 'string', 'tinytext', 'text', 'mediumtext', 'longtext', 'integer', 'tinyinteger', 'smallinteger', 'mediuminteger',
    'biginteger', 'unsignedinteger', 'unsignedtinyinteger', 'unsignedsmallinteger', 'unsignedmediuminteger', 'unsignedbiginteger', 'float',
    'double', 'decimal', 'unsignedfloat', 'unsigneddouble', 'unsigneddecimal', 'boolean', 'enum', 'set', 'json', 'jsonb', 'date', 'datetime',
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

const IL_FLUENT_ORDER = ['primary', 'unique', 'index', 'fulltext', 'spatialindex'];

const IL_UNNAMED_NAMES = ['', '0'];

final readonly class IlCallCheck
{

    public function __construct(private IlTable $table, private IlReport $report)
    {
    }

    /**
     * @param list<\IlCall> $chain
     */
    public function check(IlCall $call, array $chain): void
    {
        $name = $call->name;

        if (isset(IL_INDEX_TYPES[$name])) {
            $this->index($call->line, IL_INDEX_TYPES[$name], $call->arguments->get(0, 'columns'), $call->arguments->get(1, 'name'));
        } elseif (isset(IL_EXPLICIT_NAMES[$name])) {
            $this->explicitOnly($call);
        } elseif (in_array($name, IL_MORPHS, true)) {
            $this->morphs($call);
        } elseif (isset(IL_FOREIGN_IDS[$name])) {
            $this->foreignId($call, $chain);
        } elseif (in_array($name, IL_COLUMN_METHODS, true)) {
            $this->column($call, $chain);
        } elseif (!in_array($name, IL_TABLE_METHODS, true)) {
            $this->report->notCheckable(
                $this->table->file,
                $call->line,
                'the script cannot check a method call (a macro, an extension, or a nested column group)',
                $name,
            );
        }
    }

    private function index(int $line, string $type, IlValue $columns, IlValue $name): void
    {
        $list = $columns->columns();

        if (!self::unnamed($name)) {
            $this->explicit($line, $name);
        } elseif ($list === null) {
            $this->report->notCheckable($this->table->file, $line, 'the index columns are not literals');
        } else {
            $this->generated($line, $list, $type);
        }
    }

    private function explicit(int $line, IlValue $name): void
    {
        if ($name->kind === IlKind::Text && !self::unnamed($name)) {
            $this->report->identifier($this->table->file, $line, (string) $name->value, 'explicit');

            return;
        }

        $this->report->notCheckable($this->table->file, $line, 'the index name is not a literal');
    }

    private function explicitOnly(IlCall $call): void
    {
        $this->explicit($call->line, $call->arguments->get(1, IL_EXPLICIT_NAMES[$call->name]));
    }

    private function morphs(IlCall $call): void
    {
        $base = $call->arguments->get(0, 'name');
        $columns = $base->kind === IlKind::Text
            ? new IlValue(IlKind::Collection, null, [IlValue::text($base->value . '_type'), IlValue::text($base->value . '_id')])
            : IlValue::unknown();

        $this->index($call->line, 'index', $columns, $call->arguments->get(1, 'indexName'));
    }

    /**
     * @param list<\IlCall> $chain
     */
    private function foreignId(IlCall $call, array $chain): void
    {
        $column = $call->arguments->get(IL_FOREIGN_IDS[$call->name], 'column');
        $columnName = $column->kind === IlKind::Text ? (string) $column->value : null;
        $fluent = [];

        foreach ($chain as $link) {
            if ($link->name === 'constrained' || $link->name === 'references') {
                $this->constraint($link, $columnName);

                break;
            }

            $fluent[] = $link;
        }

        $this->fluent($columnName, $fluent);
    }

    private function constraint(IlCall $link, ?string $column): void
    {
        $name = $link->arguments->get($link->name === 'constrained' ? 2 : 1, 'indexName');

        $this->index($link->line, 'foreign', $column === null ? IlValue::unknown() : IlValue::text($column), $name);
    }

    /**
     * @param list<\IlCall> $chain
     */
    private function column(IlCall $call, array $chain): void
    {
        $column = $call->name === 'addcolumn' ? $call->arguments->get(1, 'name') : $call->arguments->get(0, 'column');
        $columnName = match ($column->kind) {
            IlKind::Text => (string) $column->value,
            IlKind::Absent => IL_COLUMN_DEFAULTS[$call->name] ?? null,
            default => null,
        };

        $this->fluent($columnName, $chain);
    }

    /**
     * @param list<\IlCall> $chain
     */
    private function fluent(?string $column, array $chain): void
    {
        $link = self::firstFluentLink($chain);

        if ($link === null || $link->name === 'primary') {
            return;
        }

        $this->index($link->line, $link->name, $column === null ? IlValue::unknown() : IlValue::text($column), self::fluentName($link));
    }

    /**
     * @param list<string> $columns
     */
    private function generated(int $line, array $columns, string $type): void
    {
        $table = $this->table->name;
        $prefix = $this->table->prefix;
        $reason = match (true) {
            $table === null => 'the table name is not a literal, so the generated name is unknown',
            is_array($prefix) => $prefix[0],
            $prefix !== '' && str_contains($table, '.') => 'a schema-qualified table with an index prefix depends on the Laravel version',
            default => '',
        };

        if ($reason !== '' || $table === null || is_array($prefix)) {
            $this->report->notCheckable($this->table->file, $line, $reason);

            return;
        }

        $name = strtolower($prefix . $table . '_' . implode('_', $columns) . '_' . $type);
        $this->report->identifier($this->table->file, $line, str_replace(['-', '.'], '_', $name), 'generated');
    }

    private static function unnamed(IlValue $name): bool
    {
        return $name->isUnset() || ($name->kind === IlKind::Text && in_array($name->value, IL_UNNAMED_NAMES, true));
    }

    /**
     * @param list<\IlCall> $chain
     */
    private static function firstFluentLink(array $chain): ?IlCall
    {
        $links = self::fluentLinks($chain);

        foreach (IL_FLUENT_ORDER as $attribute) {
            if (isset($links[$attribute])) {
                return $links[$attribute];
            }
        }

        return null;
    }

    private static function fluentName(IlCall $link): IlValue
    {
        $value = $link->arguments->first();

        return $value->kind === IlKind::Flag && $value->value === true ? IlValue::absent() : $value;
    }

    /**
     * @param list<\IlCall> $chain
     * @return array<string, \IlCall>
     */
    private static function fluentLinks(array $chain): array
    {
        $links = [];

        foreach ($chain as $link) {
            if (!in_array($link->name, IL_FLUENT_ORDER, true)) {
                continue;
            }

            $links[$link->name] = $link;

            if ($link->arguments->first()->kind === IlKind::Nothing) {
                unset($links[$link->name]);
            }
        }

        return $links;
    }

}
