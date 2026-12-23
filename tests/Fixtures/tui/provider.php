<?php

declare(strict_types = 1);

// This CLI double waits for each reply before it emits the next part of the conversation.
function tuiReceive(): string
{
    $line = fgets(STDIN);

    if ($line === false) {
        exit(0);
    }

    file_put_contents('received', str_replace('\\/', '/', $line), FILE_APPEND);

    return $line;
}

/**
 * @param array<string, mixed> $event
 */
function tuiEmit(array $event): void
{
    echo json_encode($event, JSON_THROW_ON_ERROR), PHP_EOL;
    flush();
}

function tuiDelta(bool $claude, string $text): void
{
    if ($claude) {
        $delta = ['type' => 'text_delta', 'text' => $text];
        tuiEmit(['type' => 'stream_event', 'session_id' => 'fixture', 'event' => ['type' => 'content_block_delta', 'delta' => $delta]]);
    } else {
        tuiEmit(['method' => 'item/agentMessage/delta', 'params' => ['threadId' => 'fixture', 'turnId' => 't1', 'delta' => $text]]);
    }
}

function tuiRequest(bool $claude): void
{
    if ($claude) {
        $request = ['subtype' => 'can_use_tool', 'tool_name' => 'Bash', 'input' => ['command' => 'echo check'], 'tool_use_id' => 'tool-1'];
        tuiEmit(['type' => 'control_request', 'request_id' => 'approve-1', 'request' => $request]);
    } else {
        $params = ['threadId' => 'fixture', 'turnId' => 't1', 'itemId' => 'item-1', 'command' => 'echo check', 'cwd' => '/tmp'];
        tuiEmit(['id' => 77, 'method' => 'item/commandExecution/requestApproval', 'params' => $params]);
    }

    $answer = tuiReceive();
    $denied = str_contains($answer, $claude ? 'approve-1' : '77') && str_contains($answer, $claude ? 'deny' : 'decline');
    tuiDelta($claude, $denied ? 'decision: no' : 'unexpected decision');
}

function tuiQuestion(bool $claude): void
{
    $questions = [['id' => 'plan', 'question' => 'Which plan?', 'options' => [['label' => 'First'], ['label' => 'Second']]]];

    if ($claude) {
        $request = ['subtype' => 'can_use_tool', 'tool_name' => 'AskUserQuestion', 'input' => ['questions' => $questions]];
        tuiEmit(['type' => 'control_request', 'request_id' => 'plan-1', 'request' => $request]);
    } else {
        tuiEmit(['id' => 78, 'method' => 'item/tool/requestUserInput', 'params' => ['threadId' => 'fixture', 'questions' => $questions]]);
    }

    /**
     * @var array{
     *     response?: array{response: array{updatedInput: array{answers: array<string, string>}}},
     *     result?: array{answers: array{plan: array{answers: list<string>}}}
     * } $reply
     */
    $reply = json_decode(tuiReceive(), associative: true, flags: JSON_THROW_ON_ERROR);
    $answer = $claude
        ? $reply['response']['response']['updatedInput']['answers']['Which plan?'] ?? null
        : $reply['result']['answers']['plan']['answers'][0] ?? null;
    tuiDelta($claude, $answer === 'Second' ? 'selected Second' : 'missing answer');
}

function tuiComplete(bool $claude): void
{
    if ($claude) {
        tuiEmit(['type' => 'result', 'subtype' => 'success', 'session_id' => 'fixture', 'result' => 'done']);
    } else {
        tuiEmit(['method' => 'turn/completed', 'params' => ['threadId' => 'fixture', 'turn' => ['id' => 't1', 'status' => 'completed']]]);
    }
}

function tuiCodexTurn(): string
{
    while (true) {
        $line = tuiReceive();
        /** @var array{method: string, id?: string|int} $request */
        $request = json_decode($line, associative: true, flags: JSON_THROW_ON_ERROR);

        if (!isset($request['id'])) {
            continue;
        }

        $result = match ($request['method']) {
            'initialize' => ['userAgent' => 'fixture'],
            'thread/start' => ['thread' => ['id' => 'fixture']],
            'turn/start' => ['turn' => ['id' => 't1', 'status' => 'inProgress']],
            default => throw new RuntimeException('Unexpected method'),
        };
        tuiEmit(['id' => $request['id'], 'result' => $result]);

        if ($request['method'] === 'turn/start') {
            return $line;
        }
    }
}

$arguments = $argv ?? [];

if (in_array('--print', $arguments, strict: true) || in_array('debug', $arguments, strict: true)) {
    if (in_array('--print', $arguments, strict: true)) {
        fgets(STDIN);
        $models = [['value' => 'demo', 'supportedEffortLevels' => ['high']]];
        tuiEmit(['type' => 'control_response', 'response' => ['response' => ['models' => $models]]]);
    }

    exit(0);
}

file_put_contents('received', implode(' ', $arguments) . PHP_EOL);
$claude = in_array('-p', $arguments, strict: true);
$prompt = $claude ? tuiReceive() : tuiCodexTurn();
tuiDelta($claude, 'working');

if (str_contains($prompt, 'ask.test')) {
    $question = str_replace('\/', '/', tuiReceive());
    $method = $claude ? '"type":"user"' : '"method":"turn/steer"';
    $valid = str_contains($question, $method) && str_contains($question, 'Status?');
    $target = $claude || (str_contains($question, '"threadId":"fixture"') && str_contains($question, '"expectedTurnId":"t1"'));
    tuiDelta($claude, $valid && $target ? 'Still working' : 'Missing question');
}

if (str_contains($prompt, 'questions.test')) {
    tuiQuestion($claude);
}

if (str_contains($prompt, 'github.com')) {
    tuiRequest($claude);
    tuiComplete($claude);
    $reply = $claude ? tuiReceive() : tuiCodexTurn();
    $same = $claude || str_contains($reply, 'fixture');
    tuiDelta($claude, $same && str_contains($reply, 'continue') ? 'same session' : 'wrong session');
}

tuiComplete($claude);
tuiReceive();
