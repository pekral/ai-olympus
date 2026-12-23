<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

final class TuiClaudeChat extends TuiProviderChat
{

    /**
     * @var array<string, bool>
     */
    private array $background = [];

    /**
     * @param non-empty-list<string> $command
     */
    public function run(array $command): int
    {
        $prompt = array_pop($command);
        $options = array_filter($command, static fn (string $argument): bool => $argument !== '--');
        $arguments = [
            ...$options,
            ...$this->terminal->browserOptions(TuiProvider::Claude),
            '-p', '--verbose', '--input-format', 'stream-json', '--output-format', 'stream-json',
            '--include-partial-messages', '--permission-prompt-tool', 'stdio',
        ];

        if (!$this->open($arguments)) {
            return 127;
        }

        do {
            $sent = $this->followUp($prompt);
            $prompt = $sent && $this->stream() ? $this->reply() : null;
        } while ($prompt !== null);

        return $this->close();
    }

    protected function followUp(string $question): bool
    {
        return $this->send(['type' => 'user', 'message' => ['role' => 'user', 'content' => $question]]);
    }

    private function stream(): bool
    {
        $streamed = false;

        while (($event = $this->receive()) !== null) {
            $this->terminal->remember(TuiProvider::Claude, isset($event['parent_tool_use_id']) ? null : ($event['session_id'] ?? null));
            $type = $event['type'] ?? null;
            $this->error($event['error'] ?? null);

            if ($type === 'result') {
                $this->result($event, $streamed);

                return true;
            }

            if ($type === 'control_request') {
                $this->answer($event);
            }

            $this->activity($event);
            $streamed = $this->message($event) || $streamed;
        }

        return false;
    }

    /**
     * @param array<mixed> $event
     */
    private function message(array $event): bool
    {
        $payload = self::fields($event['event'] ?? null);
        $delta = self::fields($payload['delta'] ?? null);
        $text = $delta['text'] ?? null;
        $parent = $event['parent_tool_use_id'] ?? '';
        $id = is_string($parent) ? $parent : '';

        if (($payload['type'] ?? null) === 'content_block_stop') {
            $this->output->pause();
        }

        $this->output->write($text, $id);

        return $id === '' && is_string($text) && $text !== '';
    }

    /**
     * @param array<mixed> $event
     */
    private function activity(array $event): void
    {
        $id = $event['tool_use_id'] ?? null;

        if (($event['subtype'] ?? null) === 'task_started'
            && is_string($id)
            && ($event['is_backgrounded'] ?? false) === true
            && $this->output->active($id)
        ) {
            $this->background[$id] = true;
        }

        if (($event['subtype'] ?? null) === 'task_notification' && is_string($id)) {
            $this->output->finish($id, failed: ($event['status'] ?? null) !== 'completed');
            unset($this->background[$id]);
        }

        $message = self::fields($event['message'] ?? null);

        foreach (self::fields($message['content'] ?? null) as $block) {
            $this->tool(self::fields($block));
        }
    }

    /**
     * @param array<mixed> $block
     */
    private function tool(array $block): void
    {
        $input = self::fields($block['input'] ?? null);

        if (in_array($block['name'] ?? null, ['Task', 'Agent'], strict: true) && is_string($block['id'] ?? null)) {
            $this->background[$block['id']] = ($input['run_in_background'] ?? false) === true;
            $this->output->start($block['id'], $input['subagent_type'] ?? $input['name'] ?? null);
        }

        if (($block['type'] ?? null) !== 'tool_result' || !is_string($block['tool_use_id'] ?? null)) {
            return;
        }

        $id = $block['tool_use_id'];
        $failed = ($block['is_error'] ?? false) === true;

        $background = $this->background[$id] ?? false;

        if (!$failed && $background) {
            return;
        }

        $this->output->finish($id, $failed);
        unset($this->background[$id]);
    }

    /**
     * @param array<mixed> $event
     */
    private function result(array $event, bool $streamed): void
    {
        $this->output->write(!$streamed || ($event['is_error'] ?? false) === true ? ($event['result'] ?? null) : null);
    }

    /**
     * @param array<mixed> $event
     */
    private function answer(array $event): void
    {
        $this->output->pause();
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
