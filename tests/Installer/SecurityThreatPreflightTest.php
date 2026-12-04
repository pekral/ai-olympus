<?php

declare(strict_types = 1);

test('a pinned threat preflight precedes the normal security checks in the same review', function (): void {
    $workflow = krangContractText();

    expect($workflow)->toContain('Security-control threat preflight', 'exact base SHA, head SHA and diff fingerprint')
        ->and($workflow)->toContain(
            'Leonardo maps the changed control',
            'An incomplete map blocks the review',
            'Complete the normal security checks afterward',
        );
});
