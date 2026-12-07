# Register the changed-code rules in PHPStan

Install AI Olympus and PHPStan 2.3 in the consuming project. Include the following file in the project's `phpstan.neon` and include the production and test directories in its analysis paths.

```neon
includes:
    - vendor/pekral/ai-olympus/phpstan/changed-code-rules.neon
```

Set `AI_OLYMPUS_PHPSTAN_BASE` to the full commit ID of the intended target branch. In CI, take it from the pull request's base metadata, fetch its history, and check out the pull request's head. For example, when the target is `origin/master`, use the following command after fetching that branch.

```sh
AI_OLYMPUS_PHPSTAN_BASE="$(git rev-parse --verify 'origin/master^{commit}')" vendor/bin/phpstan analyse
```

Run the same command before opening the pull request and in review. PHPStan compares the checkout with the merge base, including staged, unstaged and untracked PHP files. Its result cache tracks changed ranges per file. An unavailable comparison or a finding gives a nonzero exit.

- `aiOlympus.privateTestAccess` reports a test invoking, reading, writing or making a private member accessible through Reflection, or a bound closure reaching a known private member. The diagnostic asks the caller to test public behaviour. Dynamic names or targets that PHPStan cannot resolve still need review.
- `aiOlympus.callableParameterLimit` reports a changed callable with five or more parameters. A change to its body counts. Each promoted or variadic parameter counts once. The diagnostic suggests a dedicated typed object. The rule recognises Action constructors under `app/Actions/`, fixed external method signatures, and promoted data-carrier constructors and factories or copy methods that take the carrier's fields.
- `aiOlympus.forwardingMethod` reports a changed non-magic method that only returns or executes one call with unchanged parameters and fixed values when every production caller is in one other class. Calls in tests do not count; calls through an array callback do. A changed method with callers in multiple classes, a transformed result, an own-class caller, or a method required by a parent, interface, or registered framework entry point is not reported. The diagnostic names the method and caller class, and suggests calling the forwarded method directly or moving repeated code to a private method of that caller.

PHPStan can read a vendor parent or interface from its analysis scope. For signatures imposed by framework wiring outside inheritance, register the individual class and method, including the namespace. Use this for routed controller actions, framework-bound magic methods, and event handlers whose dispatcher fixes the argument list. Keep the entries alongside the framework registration they document.

```neon
parameters:
    aiOlympus:
        frameworkEntryPoints:
            - 'App\Http\Controllers\ReportController::show'
            - 'App\Listeners\ImportFinished::handle'
```
