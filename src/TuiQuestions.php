<?php

declare(strict_types = 1);

namespace Pekral\AiOlympus;

final readonly class TuiQuestions
{

    public function __construct(private TuiTerminal $terminal)
    {
    }

    /**
     * @return array<int|string, string|array{answers: list<string>}>|null
     */
    public function ask(mixed $questions, bool $claude): ?array
    {
        if (!is_array($questions) || $questions === []) {
            return null;
        }

        $answers = [];

        foreach ($questions as $question) {
            $answer = $this->answer($question, $claude);

            if ($answer === null) {
                return null;
            }

            [$key, $value] = $answer;
            $answers[$key] = $claude ? $value : ['answers' => [$value]];
        }

        return $answers;
    }

    /**
     * @return array{string, string}|null
     */
    private function answer(mixed $question, bool $claude): ?array
    {
        $question = is_array($question) ? $question : [];
        $text = $question['question'] ?? null;
        $key = $claude ? $text : ($question['id'] ?? null);

        if (!is_string($text) || !is_string($key) || ($question['isSecret'] ?? false) !== false) {
            return null;
        }

        echo "\n  ", $this->clean($text), "\n";
        $labels = $this->options($question['options'] ?? []);
        echo '  Answer   ·   Esc Cancel > ';
        $choices = [];

        foreach ($labels as $number => $label) {
            $choices[] = "$number  $label";
        }

        $reply = $this->terminal->chatReply(implode("\n", [$text, ...$choices]));

        if (in_array($reply, [null, '', "\e", "\x03", '/exit'], strict: true)) {
            return null;
        }

        return [$key, $labels[$reply] ?? $reply];
    }

    /**
     * @return array<int, string>
     */
    private function options(mixed $options): array
    {
        $labels = [];

        foreach (is_array($options) ? $options : [] as $option) {
            $option = is_array($option) ? $option : [];
            $label = $option['label'] ?? null;

            if (!is_string($label)) {
                continue;
            }

            $number = count($labels) + 1;
            $labels[$number] = $label;
            $description = $option['description'] ?? '';
            echo "    $number  ", $this->clean($label), '  ', is_string($description) ? $this->clean($description) : '', "\n";
        }

        return $labels;
    }

    private function clean(string $value): string
    {
        return (string) preg_replace('/[[:cntrl:]]/', ' ', $value);
    }

}
