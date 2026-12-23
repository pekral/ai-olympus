<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

final class TuiTimeline
{

    private const ROLES = [
        'april' => 'Publishing',
        'baxter' => 'Test review',
        'casey' => 'Database',
        'donatello' => 'Implementation',
        'krang' => 'Coordination',
        'leonardo' => 'Review',
        'michelangelo' => 'Design',
        'raphael' => 'Testing',
        'splinter' => 'Security',
    ];

    private readonly int $width;

    private readonly int $bottom;

    private readonly string $indent;

    private int $remaining = 0;

    private int $column = 0;

    public function __construct(private readonly TuiTerminal $terminal)
    {
        [$width, $height] = $terminal->dimensions();
        $this->width = max(20, $width - 2);
        $this->bottom = max(4, $height - 3);
        $this->indent = $width >= 64 && $height >= 18 ? str_repeat(' ', 16) : '    ';
    }

    public function open(string $session, string $prompt): void
    {
        $this->terminal->clear();
        $project = TuiTerminal::plain(basename((string) getcwd()));
        $title = $this->clip(TuiTerminal::plain("  $project  /  $session"), max(5, $this->width - 31));
        echo $this->terminal->accent('  ▲ AI OLYMPUS'), $title;
        echo "\n  ", str_repeat('─', $this->width - 2);
        $this->footer();
        echo "\e[3;{$this->bottom}r\e[3;1H";
        echo $this->terminal->accent('  You'), '  ', TuiTerminal::plain($prompt);
    }

    public function close(): void
    {
        $this->pad();
        $row = $this->bottom + 1;
        echo "\e[r\e[{$row};1H\e[J";
    }

    public function activity(int $count): void
    {
        $column = $this->width - 13;
        echo "\e7\e[1;{$column}H\e[K", $this->terminal->accent("● $count running"), "\e8";
    }

    public function heading(string $name, string $portrait, bool $lead): void
    {
        $this->pad();
        echo "\n\n";

        if ($portrait !== '' && strlen($this->indent) === 16) {
            echo $portrait, "\e[6A";
            $this->remaining = 5;
        }

        $room = max(5, $this->width - strlen($this->indent) - 8);
        $role = self::ROLES[basename(strtolower($name))] ?? ($lead ? 'Lead' : 'Agent');
        $label = $this->clip("$name  ·  $role", $room);
        $space = str_repeat(' ', max(1, $room - $this->cells($label) + 3));
        echo $this->indent, $this->terminal->speaker($label, $lead), $space, date('H:i');
        $this->newline();
    }

    public function text(string $text): void
    {
        preg_match_all('/./us', $text, $matches);

        foreach ($matches[0] as $char) {
            $width = $char === "\t" ? 4 : $this->cells($char);

            if ($char === "\n" || $this->column + $width > $this->width) {
                $this->newline();
            }

            if ($char === "\n") {
                continue;
            }

            echo $char === "\t" ? '    ' : $char;
            $this->column += $width;
        }
    }

    public function pad(): void
    {
        echo str_repeat("\n", max(0, $this->remaining));
        $this->remaining = 0;
    }

    public function question(): ?string
    {
        $row = $this->bottom + 1;
        echo "\e7\e[{$row};1H\e[J", $this->terminal->accent('  Ask during this turn'), "   ·   Esc Cancel\n  > ";
        $question = $this->terminal->read(text: true);
        $this->footer();
        echo "\e8";

        return $question;
    }

    private function clip(string $text, int $width): string
    {
        if ($this->cells($text) <= $width) {
            return $text;
        }

        preg_match_all('/./us', $text, $characters);
        $label = '';

        foreach ($characters[0] as $char) {
            $width -= $this->cells($char);

            if ($width < 1) {
                break;
            }

            $label .= $char;
        }

        return $label . '…';
    }

    private function cells(string $text): int
    {
        return function_exists('mb_strwidth') ? mb_strwidth($text) : (int) preg_match_all('/./us', $text);
    }

    private function footer(): void
    {
        $row = $this->bottom + 1;
        echo "\e[{$row};1H\e[J  ", str_repeat('─', $this->width - 2);
        $exit = $this->width >= 40 ? '  Ctrl+C  Exit and show resume command' : '  Ctrl+C  Exit';
        echo "\n", $this->terminal->accent('  ?  Ask while working'), "\n", $exit;
    }

    private function newline(): void
    {
        echo "\n", $this->indent;
        $this->column = strlen($this->indent);
        $this->remaining--;
    }

}
