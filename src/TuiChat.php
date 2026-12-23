<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

final readonly class TuiChat
{

    public function __construct(private TuiSession $session, private TuiTerminal $terminal)
    {
    }

    /**
     * @param non-empty-list<string> $command
     */
    public function run(array $command): int
    {
        $chat = $this->session->provider === TuiProvider::Claude
            ? new TuiClaudeChat($this->session, $this->terminal)
            : new TuiCodexChat($this->session, $this->terminal);

        return $chat->run($command);
    }

}
