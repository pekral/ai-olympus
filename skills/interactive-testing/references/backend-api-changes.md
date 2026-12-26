## Backend API changes

This section owns how a testing agent exercises a backend API change. Other skills and agents reference it and do not restate it.

The diff changes a backend API when it adds, changes, or removes an HTTP route, a controller action, request validation, a response shape, or a status code. Exercise each changed endpoint through a real HTTP client against the running instance, with the cases and the request and response record that `the command workflow` step 4 *API surface → a real HTTP client against the running instance* defines. That bullet owns the method; this section adds when it applies and the limits that keep it safe.

- **The browser check stays when a page is reached.** When the API change also reaches a page, the browser walkthrough of *Execution* still runs. When no page calls the endpoint, the HTTP requests are the whole walkthrough, as `the command workflow` step 4 *Skip the browser only when the change has no path to any page* states.

A request is safe only inside these limits:

- **Local or test target only.** Send requests only to a target shown to be a local development or test instance, as `@rules/security/general.md` *Production is never touched* requires and *Sign-in and test accounts* below defines. Never send a request to a production, shared remote, or third-party host. A target that cannot be shown to be local or test is `Blocked`.
- **No environment values.** Never read a `.env*` file or an environment value to build a request, and never print one, as `@rules/security/general.md` *Environment values are never read* requires.
- **Test credentials only.** Take an account, a password, or a token only from the project's seed or example configuration (`.env.example`, a seeder, a test-account helper), or create it as *Sign-in and test accounts* below states. Never use a real user's credentials.
- **Test data only.** A state-changing request (`POST`, `PUT`, `PATCH`, `DELETE`) acts only on test data that *Missing test data* below allows, and its effects are cleaned up through *Scripted cleanup*. The side-effect limits of *Constraints* apply to it.
- **TLS verification stays on.** Never pass `-k` or `--insecure` by default. When a request fails on the certificate of the local instance, trust the local development CA with `--cacert` first. Bypass verification only for a loopback or `*.test` target that still fails, and report the bypass and the reason.

**Redact the record.** Replace every credential and secret in the request and the response with `<redacted>`: the `Authorization` header, `Cookie` and `Set-Cookie`, an API-key or token header, and a password (a generated test password included), token, key, or signature in a body or a query string. Also redact every personal-data value of a record this run did not create. Never record a debug or error page body verbatim: record the status code and the exception class only. A response that shows an environment or configuration value is recorded as `<redacted>` and never quoted. Shorten a long body to the part that decides the verdict, and say that it was shortened.
