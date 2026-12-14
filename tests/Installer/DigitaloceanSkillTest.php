<?php

declare(strict_types = 1);

// Issue #903 — the skill is instructions for an agent that drives the `doctl` CLI, so these tests
// pin the text that carries each safety contract: the development/test gate for every command, the
// proof that never comes from CLI output, the read allowlist, and the deny list of secret printers.

test('digitalocean ships as a skill that uses doctl, with its catalog row and the counted totals (issue #903)', function (): void {
    $skill = packageSource('skills/digitalocean/SKILL.md');
    $catalog = packageSource('docs/skills.md');
    $infrastructure = packageSection($catalog, "\n## Infrastructure & performance\n", "\n## Refactoring & code quality\n");
    $skillCount = iterator_count(new GlobIterator(dirname(__DIR__, 2) . '/skills/*/SKILL.md'));

    expect($skill)->toContain("name: digitalocean\n")
        ->and($skill)->toContain("license: MIT\n")
        ->and($skill)->toContain('official `doctl` CLI')
        ->and($catalog)->toContain('| [`digitalocean`](../skills/digitalocean/) |')
        ->and($catalog)->toContain('| [Infrastructure & performance](#infrastructure--performance) | '
            . preg_match_all('/^\| \[`/m', $infrastructure) . ' |')
        ->and($catalog)->toContain('All ' . $skillCount . ' skills this package ships')
        ->and(packageSource('README.md'))->toContain($skillCount . ' reusable skills')
        ->and(packageSource('CHANGELOG.md'))->toContain('`digitalocean` skill');
});

test('every doctl command passes the dev/test gate with an explicit validated context (issue #903)', function (): void {
    $skill = packageSource('skills/digitalocean/SKILL.md');

    expect($skill)->toContain('Every `doctl` command, a read included, passes the development/test gate')
        ->and($skill)->toContain('a read against production is forbidden too')
        ->and($skill)->toContain('Validate it against `^[A-Za-z0-9._-]+$`.')
        ->and($skill)->toContain('Pass `--context <name>` on every command. Never use the implicit default context.')
        ->and($skill)->toContain('Stop `Blocked` and name what is missing')
        ->and($skill)->toContain('custom token with read scope');
});

test('the dev/test proof never comes from CLI output (issue #903)', function (): void {
    $skill = packageSource('skills/digitalocean/SKILL.md');

    expect($skill)->toContain('Proof that a context or resource is dev/test never comes from CLI output.')
        ->and($skill)->toContain('A mismatch with the stated environment is `Blocked`. A match proves nothing.');
});

test('the skill runs a doctl preflight and reads only through the allowlist (issue #903)', function (): void {
    $skill = packageSource('skills/digitalocean/SKILL.md');

    expect($skill)->toContain('Run `command -v doctl`.')
        ->and($skill)->toContain('doctl --context <name> account get --format Status --no-header')
        ->and($skill)->toContain('The skill reads. It changes nothing unless *Changing a resource* below allows it.')
        ->and($skill)->toContain('A command outside the table does not run.')
        ->and($skill)->toContain('`ID,Name,Engine,Version,Region,Status,Size,NumNodes`')
        ->and($skill)->toContain('never retry without `--format`')
        ->and($skill)->toContain('pipe it to `jq` in the same command with a projection of named fields')
        ->and($skill)->toContain('Redact tokens, passwords, connection strings, and e-mail addresses');
});

test('the deny list names every command that prints a secret or an environment value (issue #903)', function (): void {
    $skill = packageSource('skills/digitalocean/SKILL.md');

    foreach ([
        'databases connection',
        'databases user list',
        'databases user get',
        'databases pool get',
        'kubernetes cluster kubeconfig show',
        'kubernetes cluster kubeconfig save',
        'kubernetes cluster kubeconfig exec-credential',
        'registry login',
        'registry docker-config',
        'apps spec get',
        'every `auth` command',
    ] as $denied) {
        expect($skill)->toContain($denied);
    }
});

test('a change needs the explicit request of the user, a proven dev/test resource, and no force (issue #903)', function (): void {
    $skill = packageSource('skills/digitalocean/SKILL.md');

    expect($skill)->toContain('The user asks for that one action in the chat.')
        ->and($skill)->toContain('The resource passed the gate in step 1 through a trusted source.')
        ->and($skill)->toContain('runs once, and never runs with `--force` or in a loop')
        ->and($skill)->toContain('`@rules/security/general.md` *Production is never touched*')
        ->and($skill)->toContain('`@rules/security/general.md` *Environment values are never read*')
        ->and($skill)->toContain('Never read the `doctl` config file or the value of `DIGITALOCEAN_ACCESS_TOKEN`.');
});
