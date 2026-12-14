<?php

declare(strict_types = 1);

const IL_NAME_CALLS = [
    'index', 'unique', 'fulltext', 'spatialindex', 'foreign', 'rawindex', 'renameindex', 'constrained', 'references', 'morphs', 'nullablemorphs',
    'numericmorphs', 'nullablenumericmorphs', 'uuidmorphs', 'nullableuuidmorphs', 'ulidmorphs', 'nullableulidmorphs', 'foreignid',
    'foreignuuid', 'foreignulid', 'foreignidfor',
];

final readonly class IlTable
{

    /**
     * @param string|array{0: string} $prefix
     */
    public function __construct(public string $file, public ?string $name, public string|array $prefix)
    {
    }

}

final class IlMigration
{

    /**
     * @var list<\PhpToken>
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
            if ($token->id === T_EXTENDS && preg_match('/(^|\\\\)\w*Migration$/', $this->tokens[$index + 1]->text ?? '') === 1) {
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

        foreach (array_keys($this->tokens) as $index) {
            $this->checkLeftover($index);
        }
    }

    private function checkLeftover(int $index): void
    {
        $token = $this->tokens[$index];

        if ($token->is([T_FUNCTION, T_FN]) && !isset($this->closures[$index]) && $this->hasBlueprintParameter($index)) {
            $this->report->notCheckable($this->file, $token->line, 'a Blueprint is used outside a Schema::create() or Schema::table() closure');
        }

        $isCall = $token->is([T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR]) && ($this->tokens[$index + 2]->text ?? '') === '(';
        $name = strtolower($this->tokens[$index + 1]->text ?? '');

        if ($isCall && !isset($this->consumed[$index + 1]) && in_array($name, IL_NAME_CALLS, true)) {
            $this->report->notCheckable($this->file, $token->line, 'an index or foreign-key call outside a recognised Blueprint chain');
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
        $connection = $this->connection($parser);

        if ($connection === null || !in_array(strtolower($parser->text()), ['create', 'table'], true) || $parser->text(1) !== '(') {
            return;
        }

        $line = $this->tokens[$parser->position]->line;
        $parser->position += 2;
        $table = $parser->value();

        foreach ([',', 'static'] as $skipped) {
            $parser->position += $parser->text() === $skipped ? 1 : 0;
        }

        if (!(($this->tokens[$parser->position] ?? null)?->is([T_FUNCTION, T_FN]) ?? false)) {
            $this->report->notCheckable($this->file, $line, 'the Schema callback is not a closure literal');

            return;
        }

        $this->closures[$parser->position] = true;
        $tableName = $table->kind === IlKind::Text ? (string) $table->value : null;
        $this->closure($parser->position + 1, new IlTable($this->file, $tableName, $this->prefixes->generated($connection)));
    }

    private function connection(IlParser $parser): ?IlValue
    {
        if (strtolower($parser->text()) !== 'connection' || $parser->text(1) !== '(') {
            return IlValue::absent();
        }

        $parser->position++;
        $connection = $parser->arguments()->get(0, 'name');

        if ($parser->text() !== '->') {
            return null;
        }

        $parser->position++;

        return $connection;
    }

    private function hasBlueprintParameter(int $index): bool
    {
        $position = $index + 1 + (($this->tokens[$index + 1]->text ?? '') === '&' ? 1 : 0);

        if (($this->tokens[$position] ?? null)?->id === T_STRING && ($this->tokens[$position + 1]->text ?? '') === '(') {
            $position++;
        }

        if (($this->tokens[$position]->text ?? '') !== '(') {
            return false;
        }

        $parameters = array_slice($this->tokens, $position, $this->matching($position) - $position);

        return array_filter($parameters, static fn (PhpToken $token): bool => preg_match('/(^|\\\\)Blueprint$/', $token->text) === 1) !== [];
    }

    private function closure(int $open, IlTable $table): void
    {
        $close = $this->matching($open);
        $variable = $this->firstVariable($open, $close);
        $body = $close + 1;

        while (isset($this->tokens[$body]) && !in_array($this->tokens[$body]->text, ['{', '=>'], true)) {
            $body++;
        }

        if ($variable === null) {
            return;
        }

        $end = ($this->tokens[$body]->text ?? '') === '{' ? $this->matching($body) : $this->arrowEnd($body + 1);

        for ($current = $body + 1; $current < $end; $current++) {
            if ($this->tokens[$current]->id === T_VARIABLE && $this->tokens[$current]->text === $variable) {
                $current = $this->blueprintUse($current, $table) - 1;
            }
        }
    }

    private function firstVariable(int $open, int $close): ?string
    {
        foreach (array_slice($this->tokens, $open, $close - $open) as $token) {
            if ($token->id === T_VARIABLE) {
                return $token->text;
            }
        }

        return null;
    }

    private function blueprintUse(int $index, IlTable $table): int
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
        $chain = $this->chain($parser, $line);

        foreach ([$call, ...$chain] as $consumed) {
            $this->consumed[$consumed->nameIndex] = true;
        }

        (new IlCallCheck($table, $this->report))->check($call, $chain);

        return $parser->position;
    }

    /**
     * @return list<\IlCall>
     */
    private function chain(IlParser $parser, int $line): array
    {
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

        return $chain;
    }

    private function matching(int $open): int
    {
        $depth = 0;
        $position = $open;

        while (isset($this->tokens[$position])) {
            $depth += IlParser::depthChange($this->tokens[$position]);

            if ($depth === 0) {
                return $position;
            }

            $position++;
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
