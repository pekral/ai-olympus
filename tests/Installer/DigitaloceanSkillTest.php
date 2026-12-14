<?php

declare(strict_types = 1);

// Issue #903 — the skill is instructions for an agent that drives the `doctl` CLI, so these tests
// pin the text that carries each safety contract: the development/test gate for every command, the
// proof that never comes from CLI output, the read allowlist, and the deny list of secret printers.

test('digitalocean ships as a skill that uses doctl, with its catalog row and changelog entry (issue #903)', function (): void {
    $skill = packageSource('skills/digitalocean/SKILL.md');

    expect($skill)->toContain("name: digitalocean\n")
        ->and($skill)->toContain("license: MIT\n")
        ->and($skill)->toContain('official `doctl` CLI')
        ->and(packageSource('docs/skills.md'))->toContain('| [`digitalocean`](../skills/digitalocean/) |')
        ->and(packageSource('CHANGELOG.md'))->toContain('`digitalocean` skill');
});

test('every doctl command passes the dev/test gate with an explicit validated context (issue #903)', function (): void {
    $skill = packageSource('skills/digitalocean/SKILL.md');

    expect($skill)->toContain('Every `doctl` command, a read included, passes the development/test gate')
        ->and($skill)->toContain('a read against production is forbidden too')
        ->and($skill)->toContain('Validate it against `^[A-Za-z0-9._-]+$`.')
        ->and($skill)->toContain('Pass `--context <name>` on every command.')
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
        'databases pool list',
        'kubernetes cluster kubeconfig show',
        'kubernetes cluster kubeconfig save',
        'kubernetes cluster kubeconfig exec-credential',
        'registry login',
        'registry docker-config',
        'registry kubernetes-manifest',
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

test('every spelling of default is rejected, because doctl lower-cases the name and reads its token from the environment (issue #903)', function (): void {
    $skill = packageSource('skills/digitalocean/SKILL.md');

    expect($skill)->toContain('Reject every name whose lower-case form is `default` (`default`, `Default`, `DEFAULT`)')
        ->and($skill)->toContain('`doctl` lower-cases the context name and takes the `default` token from the environment')
        ->and($skill)->toContain('Stop `Blocked` when the lower-case form of the name is `default`.')
        ->and($skill)->toContain('Ask the user for a named context that they create with `doctl auth init --context <name>`.')
        ->and($skill)->toContain('Never use the implicit default context or a context whose lower-case name is `default`.');
});

test(
    'every allowlist row pins its command, its columns, and its JSON fields (issue #903)',
    function (string $resource, string $command, string $columns, string $fields): void {
        $skill = packageSource('skills/digitalocean/SKILL.md');
    
        expect($skill)->toContain('| ' . $resource . ' | ' . $command . ': `' . $columns . '` | `' . $fields . '` |');
    },
)->with([
    'app deployments' => ['App Platform', '`apps list-deployments <id>`', 'ID,Phase,Cause,Created,Updated', 'id, phase, cause, created_at, updated_at'],
    'apps get' => [
        'App Platform',
        '`apps get <id>`',
        'ID,Spec.Name,DefaultIngress,Created,Updated',
        'id, spec.name, default_ingress, created_at, updated_at',
    ],
    'apps list' => ['App Platform', '`apps list`', 'ID,Spec.Name,DefaultIngress,Created,Updated', 'id, spec.name, default_ingress, created_at, updated_at'],
    'databases' => [
        'Managed databases',
        '`databases list` and `databases get <id>`',
        'ID,Name,Engine,Version,Region,Status,Size,NumNodes',
        'id, name, engine, version, region, status, size, num_nodes',
    ],
    'dns records' => ['DNS records', '`compute domain records list <domain>`', 'ID,Type,Name,Data,TTL', 'id, type, name, data, ttl'],
    'domains' => ['Domains', '`compute domain list`', 'Domain,TTL', 'name, ttl'],
    'droplets' => [
        'Droplets',
        '`compute droplet list` and `compute droplet get <id>`',
        'ID,Name,Region,Size,Status,Tags',
        'id, name, region.slug, size_slug, status, tags',
    ],
    'kubernetes' => [
        'Kubernetes',
        '`kubernetes cluster list` and `kubernetes cluster get <id>`',
        'ID,Name,Region,Version,Status,NodePools',
        'id, name, region, version, status.state, node_pools',
    ],
    'load balancers' => ['Load balancers', '`compute load-balancer list`', 'ID,Name,Region,Status,Algorithm', 'id, name, region.slug, status, algorithm'],
    'monitoring' => ['Monitoring', '`monitoring alert list`', 'UUID,Type,Description,Enabled', 'uuid, type, description, enabled'],
]);

test('the JSON path keeps only the fields of the row and never projects a secret-bearing field (issue #903)', function (): void {
    $skill = packageSource('skills/digitalocean/SKILL.md');

    expect($skill)->toContain('The projection keeps only the fields in the `JSON fields` cell of the row of the command you run')
        ->and($skill)->toContain('A field that is not in that cell never appears in the projection.')
        ->and($skill)->toContain('`connection`, `private_connection`, `standby_connection`, `users`')
        ->and($skill)->toContain('`spec` and `envs`: project none of them.');
});
