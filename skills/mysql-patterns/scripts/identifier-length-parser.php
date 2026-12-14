<?php

declare(strict_types = 1);

const IL_SKIPPED_TOKENS = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG];

const IL_TERMINATORS = [',', ')', ']', ';', '=>', ''];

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
     * @param array<int|string, \IlValue> $items
     */
    public function __construct(public IlKind $kind, public null|string|bool|int $value = null, public array $items = [], public ?self $fallback = null)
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

    public static function text(string $value): self
    {
        return new self(IlKind::Text, $value);
    }

    public function item(string $key): self
    {
        return $this->kind === IlKind::Collection ? ($this->items[$key] ?? self::absent()) : self::unknown();
    }

    public function isUnset(): bool
    {
        return $this->kind === IlKind::Absent || $this->kind === IlKind::Nothing;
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

        $columns = array_map(static fn (self $item): ?string => $item->kind === IlKind::Text ? (string) $item->value : null, $this->items);

        return in_array(null, $columns, true) ? null : array_values(array_filter($columns, is_string(...)));
    }

}

final readonly class IlArguments
{

    /**
     * @param list<\IlValue> $positional
     * @param array<string, \IlValue> $named
     */
    public function __construct(private array $positional, private array $named, private bool $spread)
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
     * @param list<\PhpToken> $tokens
     */
    public function __construct(private readonly array $tokens, public int $position = 0)
    {
    }

    public function text(int $offset = 0): string
    {
        return $this->tokens[$this->position + $offset]->text ?? '';
    }

    public function value(): IlValue
    {
        $value = $this->primary();

        if (!in_array($this->text(), IL_TERMINATORS, true)) {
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

        while ($this->inside(')')) {
            $start = $this->position;
            $spread = $spread || $this->text() === '...';
            $name = $this->argumentName();

            if ($name === null) {
                $positional[] = $this->value();
            } else {
                $named[$name] = $this->value();
            }

            $this->advancePast($start);
        }

        $this->position++;

        return new IlArguments($positional, $named, $spread);
    }

    public function skip(): void
    {
        $depth = 0;

        while (($token = $this->tokens[$this->position] ?? null) !== null) {
            $change = self::depthChange($token);

            if ($depth === 0 && ($change < 0 || in_array($token->text, [',', ';', '=>'], true))) {
                return;
            }

            $depth += $change;
            $this->position++;
        }
    }

    /**
     * @return list<\PhpToken>
     */
    public static function tokens(string $source): array
    {
        return array_values(array_filter(PhpToken::tokenize($source), static fn (PhpToken $token): bool => !$token->is(IL_SKIPPED_TOKENS)));
    }

    public static function depthChange(PhpToken $token): int
    {
        return match (true) {
            in_array($token->text, ['(', '[', '{'], true) || $token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES]) => 1,
            in_array($token->text, [')', ']', '}'], true) => -1,
            default => 0,
        };
    }

    private function inside(string $closing): bool
    {
        return $this->text() !== $closing && $this->text() !== '';
    }

    private function argumentName(): ?string
    {
        if (($this->tokens[$this->position] ?? null)?->id !== T_STRING || $this->text(1) !== ':') {
            return null;
        }

        $name = $this->text();
        $this->position += 2;

        return $name;
    }

    private function advancePast(int $start): void
    {
        if ($this->text() === ',') {
            $this->position++;
        }

        if ($this->position === $start) {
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

        return $this->isEnvCall($token) ? $this->env() : $this->scalar($token);
    }

    private function isEnvCall(PhpToken $token): bool
    {
        return $token->id === T_STRING && strtolower($token->text) === 'env' && $this->text(1) === '(';
    }

    private function scalar(PhpToken $token): IlValue
    {
        $value = self::literal($token);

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

        while ($this->inside($closing)) {
            $start = $this->position;
            $first = $this->value();

            if ($this->text() === '=>') {
                $items = $this->keyed($items, $first);
            } else {
                $items[] = $first;
            }

            $this->advancePast($start);
        }

        $this->position++;

        return new IlValue(IlKind::Collection, null, $items);
    }

    /**
     * @param array<int|string, \IlValue> $items
     * @return array<int|string, \IlValue>
     */
    private function keyed(array $items, IlValue $key): array
    {
        $this->position++;
        $value = $this->value();

        if ($key->kind === IlKind::Text || $key->kind === IlKind::Number) {
            $items[(string) $key->value] = $value;
        }

        return $items;
    }

    private function env(): IlValue
    {
        $this->position++;
        $arguments = $this->arguments();
        $name = $arguments->get(0, 'key');

        if ($name->kind !== IlKind::Text) {
            return IlValue::unknown();
        }

        $fallback = $arguments->get(1, 'default');

        return new IlValue(IlKind::Env, $name->value, [], $fallback->kind === IlKind::Absent ? null : $fallback);
    }

    private static function literal(PhpToken $token): ?IlValue
    {
        $word = strtolower($token->text);

        return match (true) {
            $token->id === T_CONSTANT_ENCAPSED_STRING => IlValue::text(self::unquote($token->text)),
            $token->id === T_LNUMBER => new IlValue(IlKind::Number, (int) $token->text),
            $token->id === T_STRING && in_array($word, ['true', 'false'], true) => new IlValue(IlKind::Flag, $word === 'true'),
            $token->id === T_STRING && $word === 'null' => new IlValue(IlKind::Nothing),
            default => null,
        };
    }

    private static function unquote(string $text): string
    {
        $body = substr($text, 1, -1);

        return $text[0] === '\'' ? strtr($body, ['\\\'' => '\'', '\\\\' => '\\']) : stripcslashes($body);
    }

}
