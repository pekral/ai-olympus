<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

final class TuiClaudeChat extends TuiProviderChat
{

    /**
     * @param non-empty-list<string> $command
     */
    public function run(array $command): int
    {
        $prompt = array_pop($command);
        $options = array_filter($command, static fn (string $argument): bool => $argument !== '--');
        $arguments = [
            ...$options, '-p', '--verbose', '--input-format', 'stream-json', '--output-format', 'stream-json',
            '--include-partial-messages', '--permission-prompt-tool', 'stdio',
        ];

        if (!$this->open($arguments)) {
            return 127;
        }

        do {
            $sent = $this->send(['type' => 'user', 'message' => ['role' => 'user', 'content' => $prompt]]);
            $prompt = $sent && $this->stream() ? $this->reply() : null;
        } while ($prompt !== null);

        return $this->close();
    }

    private function stream(): bool
    {
        $streamed = false;

        while (($event = $this->receive()) !== null) {
            $type = $event['type'] ?? null;
            $this->error($event['error'] ?? null);

            if ($type === 'result') {
                $this->result($event, $streamed);

                return true;
            }

            if ($type === 'control_request') {
                $this->answer($event);
            }

            $payload = self::fields($event['event'] ?? null);
            $delta = self::fields($payload['delta'] ?? null);
            $text = $delta['text'] ?? null;
            $this->show($text);
            $streamed = $streamed || is_string($text);
        }

        return false;
    }

    /**
     * @param array<mixed> $event
     */
    private function result(array $event, bool $streamed): void
    {
        $this->show(!$streamed || ($event['is_error'] ?? false) === true ? ($event['result'] ?? null) : null);
    }

    /**
     * @param array<mixed> $event
     */
    private function answer(array $event): void
    {
        $request = self::fields($event['request'] ?? null);
        $input = self::fields($request['input'] ?? null);
        $tool = $request['tool_name'] ?? null;
        $allow = false;

        if (($request['subtype'] ?? null) === 'can_use_tool' && is_string($tool)) {
            if ($tool === 'AskUserQuestion') {
                $answers = (new TuiQuestions($this->terminal))->ask($input['questions'] ?? null, claude: true);
                $allow = $answers !== null;
                $input['answers'] = $answers;
            } else {
                $details = json_encode($input, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                $allow = $this->approved("Claude requests $tool: $details. Approve request?");
            }
        }

        $response = $allow ? ['behavior' => 'allow', 'updatedInput' => (object) $input] : ['behavior' => 'deny', 'message' => 'Denied by user.'];
        $this->send([
            'response' => ['subtype' => 'success', 'request_id' => $event['request_id'] ?? '', 'response' => $response],
            'type' => 'control_response',
        ]);
    }

}
