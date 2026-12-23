<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

final class TuiTranscript
{

    /**
     * @var array<string, string>
     */
    private array $agents = [];

    /**
     * @var array<string, true>
     */
    private array $shown = [];

    private ?string $speaker = null;

    public function __construct(private readonly string $lead, private readonly TuiTerminal $terminal)
    {
    }

    public function active(string $id): bool
    {
        return isset($this->agents[$id]);
    }

    public function start(string $id, mixed $name): void
    {
        $label = is_string($name) ? trim(str_replace(["\n", "\t"], ' ', TuiTerminal::plain($name))) : '';
        $label = $label === '' ? 'Agent' : $label;

        if ($this->active($id) && ($label === 'Agent' || !str_starts_with($this->agents[$id], 'Agent'))) {
            return;
        }

        $unique = $label;

        for ($number = 2; in_array($unique, $this->agents, strict: true); $number++) {
            $unique = "$label #$number";
        }

        $this->agents[$id] = $unique;
        $this->pause();
        $this->activity();
        echo "\n  Running · ", implode(' + ', $this->agents);
    }

    public function finish(string $id, bool $failed): void
    {
        if ($this->active($id)) {
            $this->pause();
            echo "\n  ", $this->agents[$id], $failed ? ' · failed' : ' · finished';
            unset($this->agents[$id]);
            $this->activity();
        }
    }

    public function pause(): void
    {
        $this->terminal->timeline()?->pad();
        $this->speaker = null;
    }

    public function write(mixed $text, string $id = ''): void
    {
        if (!is_string($text) || $text === '') {
            return;
        }

        if ($id !== '' && !$this->active($id)) {
            $this->start($id, name: null);
        }

        $timeline = $this->terminal->timeline();

        if ($this->speaker !== $id) {
            $name = TuiTerminal::plain($this->agents[$id] ?? $this->lead);
            $this->heading($name, $id === '');
            $this->speaker = $id;
        }

        $plain = TuiTerminal::plain($text);
        $this->terminal->desktop()?->send('text', ['text' => $plain]);

        if ($timeline instanceof TuiTimeline) {
            $timeline->text($plain);

            return;
        }

        echo str_replace("\n", "\n    ", $plain);
    }

    private function activity(): void
    {
        $this->terminal->timeline()?->activity(count($this->agents));
        $this->terminal->desktop()?->send('agents', ['names' => array_values($this->agents)]);
    }

    private function heading(string $name, bool $lead): void
    {
        $timeline = $this->terminal->timeline();
        $this->terminal->desktop()?->send('speaker', ['name' => $name, 'lead' => $lead]);
        $avatar = $this->avatar($name);

        if ($timeline instanceof TuiTimeline) {
            $timeline->heading($name, $avatar, $lead);

            return;
        }

        echo "\n\n", $avatar, '  ', $this->terminal->accent($name), "\n    ";
    }

    private function avatar(string $name): string
    {
        if (isset($this->shown[$name])) {
            return '';
        }

        $this->shown[$name] = true;

        return $this->terminal->avatar($name);
    }

}
