<?php

declare(strict_types = 1);

final readonly class JiraSummaryMentionPlacement
{

    /**
     * @param list<string> $lines
     * @param list<string> $fixes
     * @param list<string> $priorQuestions
     * @param list<string> $questions
     * @param list<string> $openingRecipients
     * @param list<string> $recipients
     */
    public function __construct(
        public array $lines,
        public array $fixes,
        public array $priorQuestions,
        public array $questions,
        public array $openingRecipients,
        public array $recipients,
        public bool $reviewOnly,
        public string $author,
    ) {}

}
