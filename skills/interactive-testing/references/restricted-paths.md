## Account-restricted changes

Before local readiness and before creating a test account, inspect the requested diff for a new condition on account names or IDs: an allow-list, a feature flag for named accounts, or an equivalent named-account guard. Confirm the condition and each account name or ID from the code; never infer the restriction from the assignment text.

When the new behavior is available only to those accounts, apply the restriction to the whole test run. Skip the interactive run before starting the application, signing in, or preparing fixtures. Never create a temporary account with an allow-listed name or ID. Leave every scenario in the report pending with the local-testability result `no, because the change applies only to selected test accounts`. Give the same reason in each test result.

Pass the verified handoff to `pr-summary`: the account names or IDs, that other accounts stay unchanged, why the interactive test did not run, and the local-testability result for each scenario. `pr-summary` renders that handoff.

For an unrestricted scenario, use `yes` when the verified local setup can exercise it. Use `yes, when <condition>` when *Local readiness* or *Missing test data* can prepare that condition locally. Use `no, because <reason>` when a verified prerequisite cannot be provided locally. The marker states feasibility regardless of whether the test ran. Report the execution verdict and its evidence separately.

## A missing UI path is a claim, not a limitation

A sentence such as *the UI has no path or control for X* is an absence claim. Report it only with this evidence:

1. Search the routes and controllers for every action that changes the same state as X, for example the route files and the framework's route list. Record the command and its result.
2. When a route changes that state, find the UI control that calls it and use it: a row action, a detail page, a menu, a bulk action, or a modal. A route without a found control is a lead to search further, never proof of absence.
3. Record every UI place you checked.

When the front end lives outside the repository and the search cannot prove the absence, the absence is not a fact: the scenario stays `Blocked` with the step that settles it. A proven absence that the assignment requires is a finding (`Failed`). Neither is a local limitation (`@rules/code-review/general.md` *What a code review checks, and nothing else*).

**The main action of a browser scenario runs in the UI.** This applies to a scenario or criterion whose channel is the browser; an HTTP scenario of *Backend API changes* and a console-command scenario keep their own channel. When the main action of a browser scenario ran through code, `tinker`, a facade, a console command, or a direct HTTP call, the scenario is not done: its verdict is `Blocked`, never `Partial`, and never `Not verified` with a local limitation. Data prepared before the walkthrough (*Missing test data*) is not the main action.
