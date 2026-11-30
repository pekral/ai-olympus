<?php

declare(strict_types = 1);

try {
    $record = json_decode((string) stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);

    if (!is_array($record)) {
        exit(3);
    }

    $summary = $record['summary'] ?? null;

    if (!is_string($summary) || trim($summary) === '') {
        exit(3);
    }

    if (!str_contains($summary, 'security: owned by ')) {
        exit(0);
    }

    // A future owner is a delegation too. The delivery counts only for the exact head commit being merged.
    $shas = [];

    foreach (['head_sha', 'delivered_sha'] as $key) {
        $value = $record[$key] ?? null;

        if (!is_string($value) || preg_match('/^[0-9a-f]{40}$/D', $value) !== 1) {
            exit(3);
        }

        $shas[$key] = $value;
    }

    exit($shas['delivered_sha'] === $shas['head_sha'] ? 0 : 3);
} catch (Throwable) {
    exit(3);
}
