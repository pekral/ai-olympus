<?php

declare(strict_types = 1);

use Pekral\AiOlympus\TuiQuestions;
use Pekral\AiOlympus\TuiTerminal;

it('maps numbered choices and free text to the provider question keys', function (bool $claude): void {
    $stream = fopen('php://memory', 'w+');
    assert(is_resource($stream));
    fwrite($stream, "2\nSome text\n");
    rewind($stream);
    $options = [['label' => 'First'], ['label' => null], ['label' => 'Second', 'description' => 'Keep both files']];
    $questions = [['id' => 'plan', 'question' => 'Which plan?', 'options' => $options], ['id' => 'note', 'question' => 'Note?']];
    ob_start();

    try {
        $answers = (new TuiQuestions(new TuiTerminal($stream)))->ask($questions, $claude);
    } finally {
        $output = (string) ob_get_clean();
        fclose($stream);
    }

    $expected = $claude
        ? ['Which plan?' => 'Second', 'Note?' => 'Some text']
        : ['plan' => ['answers' => ['Second']], 'note' => ['answers' => ['Some text']]];
    expect($answers)->toEqual($expected)->and($output)->toContain('Which plan?', '2  Second', 'Keep both files', 'Note?');
})->with([true, false]);

it('cancels invalid or secret questions and never submits a partial answer', function (): void {
    $stream = fopen('php://memory', 'w+');
    assert(is_resource($stream));
    fwrite($stream, "one\n\e\n");
    rewind($stream);
    $prompt = new TuiQuestions(new TuiTerminal($stream));
    ob_start();

    try {
        expect($prompt->ask(questions: null, claude: true))->toBeNull()
            ->and($prompt->ask([['question' => 'Secret?', 'isSecret' => true]], claude: true))->toBeNull()
            ->and($prompt->ask([['question' => 'First?'], ['question' => 'Second?']], claude: true))->toBeNull();
    } finally {
        $output = (string) ob_get_clean();
        fclose($stream);
    }

    expect(str_contains($output, 'Secret?'))->toBeFalse();
});
