<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

abstract class TuiProviderChat
{

    /**
     * @var resource
     */
    private $process;

    /**
     * @var array<int, resource>
     */
    private array $pipes = [];

    private string $buffer = '';

    /**
     * @param non-empty-list<string> $command
     */
    abstract public function run(array $command): int;

    abstract protected function followUp(string $question): bool;

    public function __construct(protected readonly TuiSession $session, protected readonly TuiTerminal $terminal, protected readonly TuiTranscript $output)
    {
    }

    public function stop(): void
    {
        proc_terminate($this->process);
        $this->close();
    }

    /**
     * @param non-empty-list<string> $command
     */
    protected function open(array $command): bool
    {
        set_error_handler(static fn (): bool => true);

        try {
            $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
        } finally {
            restore_error_handler();
        }

        if (!is_resource($process)) {
            return false;
        }

        $this->process = $process;
        $this->pipes = $pipes;
        stream_set_blocking($pipes[1], enable: false);
        stream_set_blocking($pipes[2], enable: false);

        return true;
    }

    /**
     * @param array<string, mixed> $message
     */
    protected function send(array $message): bool
    {
        $line = json_encode($message, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . PHP_EOL;
        set_error_handler(static fn (): bool => true);

        try {
            return fwrite($this->pipes[0], $line) === strlen($line);
        } finally {
            restore_error_handler();
        }
    }

    protected function error(mixed $error): void
    {
        $message = is_array($error) ? ($error['message'] ?? null) : $error;

        if (is_string($message)) {
            $this->terminal->desktop()?->send('note', ['text' => $message]);
        }

        $this->show($message);
    }

    /**
     * @return array<mixed>|null
     */
    protected function receive(?float $deadline = null): ?array
    {
        while (($line = $this->line($deadline)) !== null) {
            $event = json_decode($line, associative: true);

            if (is_array($event)) {
                return $event;
            }

            $this->show($line . PHP_EOL);
        }

        return null;
    }

    protected function close(): int
    {
        fclose($this->pipes[0]);
        $deadline = microtime(as_float: true) + 2;

        do {
            usleep(20_000);
            $this->show((string) stream_get_contents($this->pipes[2]));
            $status = proc_get_status($this->process);
        } while ($status['running'] && microtime(as_float: true) < $deadline);

        if ($status['running']) {
            proc_terminate($this->process, 9);
        }

        proc_close($this->process);

        return $status['exitcode'];
    }

    protected function approved(string $question): bool
    {
        $this->show("\n  $question [y/N]\n  > ");

        return $this->terminal->chatReply($question, approval: true) === 'y';
    }

    protected function reply(): ?string
    {
        $this->output->pause();
        echo "\n  Message (/exit returns to Cockpit)\n  > ";
        $reply = $this->terminal->chatReply('');

        if (is_string($reply) && $reply !== '/exit') {
            $this->terminal->desktop()?->send('user', ['text' => $reply]);
        }

        return in_array($reply, [null, '', "\e", "\x03", '/exit'], strict: true) ? null : $reply;
    }

    protected function show(mixed $message): void
    {
        if (is_string($message) && $message !== '') {
            $this->output->pause();
            echo TuiTerminal::plain($message);
        }
    }

    /**
     * @return array<mixed>
     */
    protected static function fields(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    private function ask(): void
    {
        $question = $this->terminal->question();

        if ($question === null) {
            return;
        }

        $this->terminal->desktop()?->send('user', ['text' => $question]);
        $this->show("\n  You  $question\n");
        $this->show($this->followUp($question) ? "  Sent to provider.\n" : "  Could not send the question.\n");
    }

    private function line(?float $deadline): ?string
    {
        while ($deadline === null || microtime(as_float: true) < $deadline) {
            $this->terminal->pollInput();

            if ($deadline === null) {
                $this->ask();
            }

            $this->buffer .= (string) stream_get_contents($this->pipes[1]);
            $this->show((string) stream_get_contents($this->pipes[2]));
            $offset = strpos($this->buffer, "\n");

            if ($offset !== false) {
                $line = substr($this->buffer, 0, $offset);
                $this->buffer = substr($this->buffer, $offset + 1);

                return $line;
            }

            if (feof($this->pipes[1])) {
                break;
            }

            usleep(20_000);
        }

        return null;
    }

}
