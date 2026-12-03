# Opt-in scheduling

A recurring documentation audit is host configuration, not repository automation. Do not create a scheduler entry, account automation, CI workflow, secret, or provider call while configuring this skill; the operator explicitly opts in on the machine that owns the credentials and checkout.

Use the host scheduler already available to that machine — for example cron, launchd, or Windows Task Scheduler — to start the existing top-level workflow once a week. The command invokes the Krang route in standalone mode; it does not call a provider from CI and it does not merge:

```text
claude -p "Run documentation-sync in MODE=standalone for this checkout; use the Krang route, leave a clean audit without a PR, and open only a Draft docs-only PR after the guard allows it."
```

```text
codex exec --ephemeral "Run documentation-sync in MODE=standalone for this checkout; use the Krang route, leave a clean audit without a PR, and open only a Draft docs-only PR after the guard allows it."
```

The operator supplies frequency, checkout lifetime, credentials, and host permissions. Weekly is the default recommendation, not an installed timer.
