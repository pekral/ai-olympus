<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

final class TuiKeyboard
{

    private string $pending = '';

    /**
     * @param resource $input
     */
    public function __construct(private $input)
    {
    }

    public function questionRequested(): bool
    {
        if (!str_starts_with($this->pending, '?')) {
            return false;
        }

        $this->pending = substr($this->pending, 1);

        return true;
    }

    public function poll(string $resume): void
    {
        $read = [$this->input];
        $write = $except = null;

        if (stream_select($read, $write, $except, 0, 0) !== 1) {
            return;
        }

        $this->pending .= (string) fread($this->input, 4_096);

        if (str_contains($this->pending, "\x03")) {
            throw new TuiInterrupted($resume);
        }
    }

    public function readKeys(bool $text, ?string $resume): ?string
    {
        $buffer = '';

        while (($key = $this->nextKey()) !== false) {
            if ($key === "\x03" && $resume !== null) {
                throw new TuiInterrupted($resume);
            }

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

}
