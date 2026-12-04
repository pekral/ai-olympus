# PHPStan changed-code rules

AI Olympus ships two opt-in PHPStan rules:

- tests must not reach private members through reflection or a bound closure;
- callables may take no more than four parameters. Promoted and variadic parameters count. An `app/Actions/**` constructor is exempt; framework or vendor signatures and pure data-carrier constructors, named constructors, and `with*()` methods remain review decisions until the project supplies their contract to PHPStan.

Add the package configuration to the project's PHPStan configuration:

```neon
includes:
    - vendor/pekral/ai-olympus/phpstan/changed-code-rules.neon
```

The rules deliberately report only added or changed lines. Before every PHPStan invocation, create and export a manifest for the exact comparison range:

```sh
php vendor/pekral/ai-olympus/scripts/write-phpstan-changed-lines.php --base origin/main --head HEAD
AI_OLYMPUS_PHPSTAN_CHANGED_LINES=build/phpstan/changed-lines.json vendor/bin/phpstan analyse
```

For an implementer's uncommitted worktree, omit `--head`; the script compares the merge base with the working tree. The manifest records every changed file's hash. PHPStan fails when the manifest is missing, malformed, or stale, rather than treating an unknown range as a clean result. Generate a new manifest after every edit.

In CI and code review, pass the pull request merge base and the checked head. Do not replace this with a whole-file filter: a changed body of an existing callable must still cause its existing overlong signature to report, while an untouched historical signature remains ignored.
