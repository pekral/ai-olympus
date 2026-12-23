<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

use RuntimeException;

final class TuiDesktop
{

    /**
     * @var resource
     */
    private $process;

    /**
     * @var array<int, resource>
     */
    private array $pipes = [];

    private int $request = 0;

    private string $buffer = '';

    /**
     * @param non-empty-list<string> $command
     */
    public function __construct(private readonly array $command)
    {
    }

    public function open(string $session, string $prompt): void
    {
        $process = is_executable($this->command[0])
            ? proc_open($this->command, [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes)
            : false;

        if (!is_resource($process)) {
            throw new RuntimeException('Cannot start the Cockpit window.');
        }

        $this->process = $process;
        $this->pipes = $pipes;
        $this->buffer = '';
        stream_set_blocking($pipes[1], enable: false);
        $directory = (string) getcwd();
        $this->send('open', ['directory' => $directory, 'project' => basename($directory), 'session' => $session, 'text' => $prompt]);
    }

    public function close(): void
    {
        fclose($this->pipes[0]);
        fclose($this->pipes[1]);
        proc_close($this->process);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function send(string $type, array $data): void
    {
        $line = json_encode(['type' => $type, ...$data], JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        fwrite($this->pipes[0], $line . "\n");
    }

    public function answer(string $question, bool $approval, ?string $resume): string
    {
        $this->request++;
        $this->send('prompt', ['id' => $this->request, 'text' => $question, 'approval' => $approval]);

        do {
            usleep(20_000);
            $answer = $this->receive($resume, $this->request);
        } while ($answer === null);

        return $answer;
    }

    public function receive(?string $resume, int $id = 0): ?string
    {
        $this->buffer .= (string) stream_get_contents($this->pipes[1]);
        $offset = strpos($this->buffer, "\n");

        if ($offset === false) {
            if (feof($this->pipes[1])) {
                throw new TuiInterrupted($resume ?? '');
            }

            return null;
        }

        $message = json_decode(substr($this->buffer, 0, $offset), associative: true);
        $this->buffer = substr($this->buffer, $offset + 1);

        return is_array($message) && ($message['id'] ?? null) === $id && is_string($message['text'] ?? null) ? $message['text'] : null;
    }

}
