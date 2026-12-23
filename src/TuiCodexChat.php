<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

use stdClass;

final class TuiCodexChat extends TuiProviderChat
{

    private int $requestId = 0;

    /**
     * @param non-empty-list<string> $command
     */
    public function run(array $command): int
    {
        if (!$this->open([$command[0], 'app-server', '--listen', 'stdio://'])) {
            return 127;
        }

        $thread = $this->thread();
        $prompt = array_pop($command);

        while ($thread !== null && $this->turn($thread, $prompt)) {
            $prompt = $this->reply();

            if ($prompt === null) {
                break;
            }
        }

        return $this->close();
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

        while ($turn !== null && ($event = $this->receive()) !== null) {
            $params = self::fields($event['params'] ?? null);

            if (($params['threadId'] ?? $thread) !== $thread) {
                continue;
            }

            $method = $event['method'] ?? '';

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
    private function message(mixed $method, array $params): void
    {
        $this->show($method === 'item/agentMessage/delta' ? ($params['delta'] ?? null) : null);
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
