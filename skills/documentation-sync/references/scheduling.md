# Opt-in scheduling

A recurring documentation audit is host configuration, not repository automation. Do not create a scheduler entry, account automation, CI workflow, secret, or provider call while configuring this skill; the operator explicitly opts in on the machine that owns the credentials and checkout.

Use the host scheduler already available to that machine, such as cron, launchd, or Windows Task Scheduler. Have it start the existing top-level workflow once a week in standalone mode.

```text
claude -p "Use the top-level workflow to run documentation-sync in MODE=standalone for this checkout. Finish a clean audit without a PR. Open a Draft docs-only PR only after the guard permits it."
```

```text
codex exec --ephemeral "Use the top-level workflow to run documentation-sync in MODE=standalone for this checkout. Finish a clean audit without a PR. Open a Draft docs-only PR only after the guard permits it."
```

The operator supplies frequency, checkout lifetime, credentials, and host permissions. Weekly is the default recommendation, not an installed timer.
