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

    $findings = $record['findings'] ?? [];

    if (!is_array($findings) || !array_is_list($findings)) {
        exit(3);
    }

    foreach ($findings as $finding) {
        if (!is_array($finding) || ($finding['schema'] ?? null) !== 2
            || !in_array($finding['severity'] ?? null, ['high', 'medium', 'low'], true)
            || ($finding['security'] ?? null) !== false
            || !is_string($finding['finding_id'] ?? null)
            || preg_match('/^r-[0-9a-f]{16}$/D', $finding['finding_id']) !== 1
            || !is_string($record['head_sha'] ?? null)
            || preg_match('/^[0-9a-f]{40}$/D', $record['head_sha']) !== 1
            || ($finding['revision'] ?? null) !== $record['head_sha']
        ) {
            exit(3);
        }

        $ordinary = ($finding['splinter_provenance'] ?? null) === 'not-splinter';

        if ($ordinary && array_intersect(['security_assessment', 's1', 's2', 's3'], array_keys($finding)) === []) {
            continue;
        }

        if ((!$ordinary && !in_array($finding['splinter_provenance'] ?? null, ['splinter', 'leonardo-security'], true))
            || ($finding['security_assessment'] ?? null) !== 'not-met'
        ) {
            exit(3);
        }

        foreach (['s1', 's2', 's3'] as $condition) {
            $value = $finding[$condition] ?? null;

            if (!is_array($value) || ($value['result'] ?? null) !== 'not-met'
                || !is_string($value['evidence'] ?? null) || trim($value['evidence']) === ''
            ) {
                exit(3);
            }
        }

        if ($ordinary) {
            continue;
        }

        $disposition = $finding['disposition'] ?? null;
        $verified = $record['verified_dispositions'] ?? null;

        if (!is_array($disposition) || count($disposition) !== 5
            || ($disposition['kind'] ?? null) !== 'follow-up'
            || ($disposition['finding_id'] ?? null) !== $finding['finding_id']
            || ($disposition['source_revision'] ?? null) !== $record['head_sha']
            || !is_string($disposition['url'] ?? null) || !str_starts_with($disposition['url'], 'https://')
            || !is_string($disposition['reason'] ?? null) || trim($disposition['reason']) === ''
            || !is_array($verified) || !array_is_list($verified)
        ) {
            exit(3);
        }

        $matches = array_values(array_filter(
            $verified,
            static fn (mixed $entry): bool => is_array($entry) && ($entry['finding_id'] ?? null) === $finding['finding_id'],
        ));

        if (count($matches) !== 1) {
            exit(3);
        }

        ksort($matches[0]);
        ksort($disposition);

        if ($matches[0] !== $disposition) {
            exit(3);
        }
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
