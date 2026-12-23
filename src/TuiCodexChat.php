<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

use stdClass;

final class TuiCodexChat extends TuiProviderChat
{

    private int $requestId = 0;

    private string $threadId = '';

    private mixed $turnId = null;

    /**
     * @param non-empty-list<string> $command
     */
    public function run(array $command): int
    {
        if (!$this->open([$command[0], 'app-server', ...$this->terminal->browserOptions(TuiProvider::Codex), '--listen', 'stdio://'])) {
            return 127;
        }

        $thread = $this->thread();
        $this->terminal->remember(TuiProvider::Codex, $thread);
        $prompt = array_pop($command);

        while ($thread !== null && $this->turn($thread, $prompt)) {
            $prompt = $this->reply();

            if ($prompt === null) {
                break;
            }
        }

        return $this->close();
    }

    protected function followUp(string $question): bool
    {
        $this->requestId++;

        return is_string($this->turnId) && $this->send([
            'id' => $this->requestId,
            'method' => 'turn/steer',
            'params' => [
                'expectedTurnId' => $this->turnId,
                'input' => [['type' => 'text', 'text' => $question]],
                'threadId' => $this->threadId,
            ],
        ]);
    }

    private function thread(): ?string
    {
        $client = ['name' => 'ai-olympus-tui', 'version' => '1.0'];

        if ($this->request('initialize', ['clientInfo' => $client]) === null) {
            return null;
        }

        $this->send(['method' => 'initialized', 'params' => new stdClass()]);
        $result = $this->request('thread/start', ['cwd' => getcwd(), 'model' => $this->session->model]);
        $thread = $result['thread'] ?? null;

        return is_array($thread) && is_string($thread['id'] ?? null) ? $thread['id'] : null;
    }

    private function turn(string $thread, string $prompt): bool
    {
        $turn = $this->request('turn/start', [
            'effort' => $this->session->effort,
            'input' => [['type' => 'text', 'text' => $prompt]],
            'threadId' => $thread,
        ]);

        $this->threadId = $thread;
        $this->turnId = self::fields($turn['turn'] ?? null)['id'] ?? null;

        while ($turn !== null && ($event = $this->receive()) !== null) {
            $this->error($event['error'] ?? null);
            $params = self::fields($event['params'] ?? null);

            $method = $event['method'] ?? '';

            if ($this->childEvent($thread, $method, $params)) {
                continue;
            }

            if ($method === 'turn/completed') {
                $completed = self::fields($params['turn'] ?? null);
                $this->error($completed['error'] ?? null);

                return true;
            }

            $this->message($method, $params);
            $this->answer($event, $params);
        }

        return false;
    }

    /**
     * @param array<mixed> $params
     */
    private function childEvent(string $thread, mixed $method, array $params): bool
    {
        $source = $params['threadId'] ?? $thread;

        if ($method === 'thread/started') {
            $child = self::fields($params['thread'] ?? null);

            if (($child['parentThreadId'] ?? null) === $thread && is_string($child['id'] ?? null)) {
                $this->output->start($child['id'], $child['agentRole'] ?? $child['agentNickname'] ?? null);
            }
        }

        if ($source === $thread) {
            return false;
        }

        if (is_string($source) && $this->output->active($source)) {
            $this->message($method, $params, $source);
        }

        return true;
    }

    /**
     * @param array<mixed> $params
     */
    private function message(mixed $method, array $params, string $source = ''): void
    {
        if ($method === 'item/agentMessage/delta') {
            $this->output->write($params['delta'] ?? null, $source);
        }

        if ($method === 'turn/completed') {
            $turn = self::fields($params['turn'] ?? null);
            $this->output->finish($source, failed: ($turn['status'] ?? null) !== 'completed');
        }

        if ($method !== 'item/completed') {
            return;
        }

        $item = self::fields($params['item'] ?? null);
        $type = $item['type'] ?? null;

        if ($type === 'agentMessage') {
            $this->output->pause();
        }

        if ($type === 'subAgentActivity' && is_string($item['agentThreadId'] ?? null)) {
            $this->activity($item['agentThreadId'], $item['kind'] ?? null, $item['agentPath'] ?? null);
        }

        if ($type !== 'collabAgentToolCall') {
            return;
        }

        foreach (self::fields($item['agentsStates'] ?? null) as $id => $state) {
            $this->activity((string) $id, self::fields($state)['status'] ?? null, name: null);
        }
    }

    private function activity(string $id, mixed $status, mixed $name): void
    {
        if (in_array($status, ['started', 'pendingInit', 'running'], strict: true)) {
            $this->output->start($id, $name);
        }

        if (in_array($status, ['completed', 'interrupted', 'errored', 'shutdown', 'notFound'], strict: true)) {
            $this->output->finish($id, failed: $status !== 'completed');
        }
    }

    /**
     * @param array<string, mixed> $params
     * @return array<mixed>|null
     */
    private function request(string $method, array $params): ?array
    {
        $this->requestId++;
        $id = $this->requestId;
        $params = array_filter($params, static fn (mixed $value): bool => $value !== null);
        $sent = $this->send(['id' => $id, 'method' => $method, 'params' => $params]);
        $deadline = microtime(as_float: true) + 30;

        while ($sent && ($event = $this->receive($deadline)) !== null) {
            if (($event['id'] ?? null) === $id && !isset($event['method'])) {
                $this->error($event['error'] ?? null);

                return is_array($event['result'] ?? null) ? $event['result'] : null;
            }

            $this->answer($event, self::fields($event['params'] ?? null));
        }

        return null;
    }

    /**
     * @param array<mixed> $event
     * @param array<mixed> $params
     */
    private function answer(array $event, array $params): void
    {
        if (!isset($event['id'], $event['method'])) {
            return;
        }

        $this->output->pause();
        $method = $event['method'];
        $id = $event['id'];

        if ($method === 'item/tool/requestUserInput') {
            $answers = (new TuiQuestions($this->terminal))->ask($params['questions'] ?? null, claude: false);
            $this->send(['id' => $id, 'result' => ['answers' => (object) $answers]]);

            return;
        }

        if (in_array($method, ['item/commandExecution/requestApproval', 'item/fileChange/requestApproval'], strict: true)) {
            $details = json_encode($params, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $allow = $this->approved("Codex requests $method: $details. Approve request?");
            $this->send(['id' => $id, 'result' => ['decision' => $allow ? 'accept' : 'decline']]);

            return;
        }

        $this->send(['id' => $id, 'error' => ['code' => -32_601, 'message' => 'Unsupported interactive request.']]);
    }

}
