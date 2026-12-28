<?php

declare(strict_types = 1);

test('Jira requires Wiki conversion for deferred descriptions', function (): void {
    $rule = packageSource('rules/jira/general.md');

    expect($rule)->toContain('## Issue Description Format');
    expect($rule)->toContain('Never pass the Wiki Markup source to `--description`, `--description-file`, or the JIRA MCP server.');
});
