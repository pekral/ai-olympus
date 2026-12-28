# Check changed PHP code with Agentic Vibes

The Olympus profile uses the Rust command `ai-team changed-code` for the
three changed-code rules. It sends a source bundle to `ai-code-graph` and
the resolved declarations and access locations to `ai-quality-gate`.
Project code is parsed as text. No PHP interpreter, autoloader or result
cache is involved.

## Moving a consuming project

1. Install the matching pinned components as described in the
   [installation guide](../docs/installation.md). The command needs
   `ai-team` on PATH and both native tools in
   `~/.local/share/ai-olympus/bin`.
2. Remove the Olympus `phpstan/changed-code-rules.neon` include and its
   `parameters.aiOlympus.frameworkEntryPoints` block from your PHPStan
   configuration when switching. Keep other PHPStan rules in place.
3. Add the separate command below to the project checks. Choose every
   production and test path and pass the previous framework registrations
   with repeated `--entry-point` options. Keep the arguments under trusted
   control. Use the same command before opening a PR and in review.

From the project root, after fetching the target branch and its history,
run the following example for a project with an `app` and a `tests` directory.

```sh
base=$(git rev-parse --verify 'origin/master^{commit}') || exit 1
ai-team changed-code --base "$base" --path app --path tests \
  --entry-point 'App\Listeners\ImportFinished::handle'
```

In CI, pass the verified full target commit from the PR metadata as
`--base`. The old `AI_OLYMPUS_PHPSTAN_BASE` environment variable is no
longer consulted. The gate compares the checkout to the merge base,
including staged, unstaged and untracked non-ignored sources. For a
deletion, the gap must lie inside the surviving declaration.

## Interpreting a report

A zero exit means no diagnostics. Any nonzero exit blocks acceptance.
The JSON report groups messages by repository-relative file and includes
the line, identifier and message. Input and tool failures can instead
produce an error on stderr. Never accept missing output as a clean report.

- `aiOlympus.privateTestAccess` reports a test reaching a known private
  member through reflection or a bound closure. A changed local producer
  can trigger a diagnostic on an unchanged access line.
- `aiOlympus.callableParameterLimit` reports changed callables with more
  than four parameters. It accounts for Action constructors, fixed
  external signatures, data carriers, and registered framework methods.
- `aiOlympus.forwardingMethod` reports a changed method that only
  delegates a call when all its known production callers belong to one
  other class. Include unchanged callers in the input.
- `aiOlympus.changedLineManifest` reports an unavailable comparison.

## Scope and compatibility

The source bundle is limited to 4,096 files and 8 MiB including JSON
encoding. Empty requested paths and symbolic links are rejected. Supply
external signatures explicitly using `--contract vendor/library/Contract.php`
and built-in declarations using `--builtins /absolute/trusted/stubs.php`
outside the checkout. The tool does not discover installed framework or
runtime types automatically. Missing declarations can change findings.

Static resolution covers named classes and interfaces, typed receivers,
literal callbacks, and simple local assignments. Review dynamic names,
aliasing across branches, anonymous classes and trait composition manually.
An unresolved caller can suppress a forwarding suggestion. This command
does not perform general PHP type checking.
