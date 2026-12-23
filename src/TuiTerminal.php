<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

final class TuiTerminal
{

    // pekral.test primary, hsl(24 89% 57%).
    private const PRIMARY = "\e[38;2;243;126;48m";

    private readonly ?string $mode;

    private readonly bool $color;

    private ?string $resume = null;

    private string $pending = '';

    /**
     * @param resource $input
     * @param resource $device
     */
    public function __construct(
        private $input,
        private $device = STDIN,
        public readonly bool $interactive = false,
        private readonly bool $allowProcesses = true,
    )
    {
        $interactive = $this->interactive && getenv('TERM') !== 'dumb';
        $this->color = $interactive && $this->supportsColor();
        $this->mode = $interactive && is_executable('/bin/stty') ? $this->stty('-g') : null;
    }

    public function canStart(): bool
    {
        return $this->allowProcesses && function_exists('proc_open');
    }

    public function avatar(string $agent): string
    {
        return $this->color ? TuiAvatar::render($agent) : '';
    }

    public function accent(string $text): string
    {
        return $this->color ? self::PRIMARY . $text . "\e[0m" : $text;
    }

    public function fullscreen(bool $active): void
    {
        if ($this->mode !== null) {
            echo $active ? "\e[?1049h" : "\e[?1049l";
        }
    }

    public function confirmExit(): bool
    {
        return $this->pick('Exit AI Olympus?', ['No', 'Yes']) === 1;
    }

    /**
     * @param non-empty-list<string> $options
     */
    public function pick(string $title, array $options, int $cursor = 0, bool $first = false): ?int
    {
        while (true) {
            $this->options($title, $options, $cursor, $first);
            $key = $this->key();

            if ($this->stay($first, $key)) {
                continue;
            }

            if (in_array($key, ['esc', 'q', 'b'], strict: true)) {
                return null;
            }

            $choice = $this->selection($key, $cursor, count($options));

            if ($choice !== null) {
                return $choice;
            }

            $delta = match ($key) {
                'up' => -1,
                'down' => 1,
                default => 0,
            };
            $cursor = ($cursor + count($options) + $delta) % count($options);
        }
    }

    public function clear(): void
    {
        echo $this->mode === null ? "\n" : "\e[H\e[2J";
    }

    /**
     * @return array{int, int}
     */
    public function dimensions(): array
    {
        $size = $this->mode === null ? '' : (string) $this->stty('size');

        if (preg_match('/^([1-9][0-9]*) ([1-9][0-9]*)$/', $size, $parts) === 1) {
            return [(int) $parts[2], (int) $parts[1]];
        }

        return [80, 24];
    }

    public function key(): string
    {
        $key = $this->read();

        return match ($key) {
            null, "\x03" => 'q',
            "\e" => 'esc',
            "\e[A" => 'up',
            "\e[B" => 'down',
            "\e[C" => 'right',
            "\e[D" => 'left',
            '' => 'enter',
            default => $key,
        };
    }

    public function remember(TuiProvider $provider, mixed $id): void
    {
        if ($this->resume !== null || !is_string($id) || preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,127}$/D', $id) !== 1) {
            return;
        }

        $this->resume = ($provider === TuiProvider::Claude ? 'claude --resume ' : 'codex resume ') . $id;

        if ($this->mode !== null) {
            $this->stty('-icanon', '-echo', '-isig', 'min', '1', 'time', '0');
        }
    }

    public function endChat(): void
    {
        if ($this->resume !== null && $this->mode !== null) {
            $this->stty($this->mode);
        }

        $this->resume = null;
    }

    public function question(): ?string
    {
        if (!str_starts_with($this->pending, '?')) {
            return null;
        }

        $this->pending = substr($this->pending, 1);
        echo "\n  Ask during this turn   ·   Esc Cancel\n  > ";
        $question = $this->read(text: true);

        return in_array($question, ['', "\e"], strict: true) ? null : $question;
    }

    public function pollInput(): void
    {
        if ($this->mode === null || $this->resume === null) {
            return;
        }

        $read = [$this->input];
        $write = $except = null;

        if (stream_select($read, $write, $except, 0, 0) !== 1) {
            return;
        }

        $this->pending .= (string) fread($this->input, 4096);

        if (str_contains($this->pending, "\x03")) {
            throw new TuiInterrupted($this->resume);
        }
    }

    public function read(bool $text = false): ?string
    {
        if ($this->mode === null || $this->stty('-icanon', '-echo', '-isig', 'min', '1', 'time', '0') === null) {
            $line = fgets($this->input);

            return $line === false ? null : trim($line);
        }

        try {
            return $this->readKeys($text);
        } finally {
            if ($this->resume === null) {
                $this->stty($this->mode);
            }

            echo "\n";
        }
    }

    public static function plain(string $text): string
    {
        return (string) preg_replace('/[\x00-\x08\x0b-\x1f\x7f]|\xc2[\x80-\x9f]/', '', $text);
    }

    private function selection(string $key, int $cursor, int $count): ?int
    {
        if ($key === 'enter') {
            return $cursor;
        }

        return preg_match('/^[1-9][0-9]*$/D', $key) === 1 && (int) $key <= $count ? (int) $key - 1 : null;
    }

    private function stty(string ...$arguments): ?string
    {
        $descriptors = [1 => ['pipe', 'w']];

        if ($this->device !== STDIN) {
            $descriptors[0] = $this->device;
        }

        $process = $this->canStart()
            ? proc_open(['/bin/stty', ...array_values($arguments)], $descriptors, $pipes)
            : false;

        if (!is_resource($process)) {
            return null;
        }

        $result = trim((string) stream_get_contents($pipes[1]));
        fclose($pipes[1]);

        return proc_close($process) === 0 ? $result : null;
    }

    private function readKeys(bool $text): ?string
    {
        $buffer = '';

        while (($key = $this->nextKey()) !== false) {
            $result = $this->control($key, $text, $buffer);

            if ($result !== null) {
                return $result;
            }

            $buffer = $this->append($key, $buffer);
        }

        return null;
    }

    private function nextKey(): string|false
    {
        if ($this->pending === '') {
            return fgetc($this->input);
        }

        $key = $this->pending[0];
        $this->pending = substr($this->pending, 1);

        return $key;
    }

    private function control(string $key, bool $text, string $buffer): ?string
    {
        if ($key === "\n" || $key === "\r") {
            return trim($buffer);
        }

        if ($key === "\x03" && $this->resume !== null) {
            throw new TuiInterrupted($this->resume);
        }

        if ($key === "\x03") {
            return $key;
        }

        if ($key === "\e") {
            return $this->escape($text);
        }

        if (!$text && $buffer === '' && str_contains('qbnp', $key)) {
            return $key;
        }

        return null;
    }

    private function escape(bool $text): ?string
    {
        $sequence = '';

        for ($i = 0; $i < 2; $i++) {
            if ($this->pending !== '') {
                $sequence .= $this->nextKey();

                continue;
            }

            $ready = [$this->input];
            $write = $except = null;

            if (stream_select($ready, $write, $except, 0, 60_000) !== 1) {
                return "\e";
            }

            $sequence .= fgetc($this->input);
        }

        if (!$text && preg_match('/^[O\[][ABCD]$/', $sequence) === 1) {
            return "\e[" . $sequence[1];
        }

        return null;
    }

    private function append(string $key, string $buffer): string
    {
        if ($key === "\x7f" || $key === "\x08") {
            if ($buffer !== '') {
                $buffer = (string) preg_replace('/.$/us', '', $buffer);
                echo "\x08 \x08";
            }

            return $buffer;
        }

        if ($key < ' ') {
            return $buffer;
        }

        echo $key;

        return $buffer . $key;
    }

    /**
     * @param non-empty-list<string> $options
     */
    private function options(string $title, array $options, int $cursor, bool $first): void
    {
        [$width, $height] = $this->dimensions();
        $size = max(1, $height - 7);
        $offset = intdiv($cursor, $size) * $size;
        $this->clear();
        echo $this->accent('  ▲  AI OLYMPUS'), strlen($title) + 24 > $width ? "\n  " : '   /   ', $title, "\n\n";

        foreach (array_slice($options, $offset, $size, preserve_keys: true) as $index => $option) {
            $active = $index === $cursor;
            $label = sprintf(' %s %2d   %s', $active ? '›' : ' ', $index + 1, $option);
            echo $active ? $this->accent($label) : $label, "\n";
        }

        echo "\n  ↑↓ Move   Enter Select   Esc ", $first ? 'Quit' : 'Back', "\n  > ";
    }

    private function stay(bool $first, string $key): bool
    {
        return $first && $key === 'esc' && !$this->confirmExit();
    }

    private function supportsColor(): bool
    {
        return !(bool) getenv('NO_COLOR') && (PHP_OS_FAMILY !== 'Windows' || sapi_windows_vt100_support(STDOUT, enable: true));
    }

}
