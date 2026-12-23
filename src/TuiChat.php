<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

final readonly class TuiChat
{

    public function __construct(private TuiSession $session, private TuiTerminal $terminal, private ?string $agent = null)
    {
    }

    /**
     * @param non-empty-list<string> $command
     */
    public function run(array $command): int
    {
        $output = new TuiTranscript($this->agent ?? $this->session->provider->label(), $this->terminal);
        $chat = $this->session->provider === TuiProvider::Claude
            ? new TuiClaudeChat($this->session, $this->terminal, $output)
            : new TuiCodexChat($this->session, $this->terminal, $output);

        try {
            return $chat->run($command);
        } catch (TuiInterrupted $interrupt) {
            $chat->stop();

            throw $interrupt;
        } finally {
            $this->terminal->endChat();
        }
    }

}
