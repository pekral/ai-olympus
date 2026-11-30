---
description: Core Laravel architecture and coding conventions
paths:
  - "**/*.php"
---

## Architecture
- Keep business logic out of controllers, middleware, and Blade views.
- **Simple, self-contained domain logic** (predicates on the model's own attributes, computed values derived from already-loaded data, simple state derivations that touch nothing else) **may live as methods on the Eloquent model itself** — see the **Database and Eloquent** section for the boundary. Anything that needs external services, repositories, model managers, or new database queries goes through an Action.
- Use Actions for orchestration-heavy use cases.
- Treat controllers, jobs, events, listeners, and commands as entry points.
- Entry points must stay slim: validate input, delegate work, return a response.

## Layer Responsibilities
- Controllers: accept validated input, authorize access, delegate work.
- Actions: orchestrate use cases and business flows.
- Services: focused stateless domain/application services.
- Repositories: read-only data access.
- ModelManagers: write-only persistence.
- Data Builders: multi-method classes that map, hydrate, or normalize input into DTOs. Not Action pattern — no `__invoke()`. Never query the database.
- Eloquent Models: framework boilerplate (relationships, scopes, casts, accessors) **plus** simple self-contained domain methods on own data — see the **Database and Eloquent** section for the boundary.
- Shared Concerns (`app/Concerns/`): globally shared and reusable logic — typically traits — that is domain-agnostic and consumed across two or more unrelated domains. Never a home for domain-specific code. See the **Shared Concerns** section below.

## Shared Concerns
- `app/Concerns/` is the canonical home for all globally shared and reusable logic in the application — typically traits, but also small reusable helpers and value objects that exist purely to be consumed across unrelated domains.
- Place a trait or helper in `app/Concerns/` only when it is **globally applicable** (consumed across two or more unrelated domains, layers, or entry points), **domain-agnostic** (no knowledge of a concrete model, aggregate, feature flow, or business rule), and **reusable as-is** (consumers use it without further specialization).
- Never put domain-specific logic in `app/Concerns/` — anything tied to a concrete model, feature flow, or business rule must live in the relevant business-logic layer under `app/{Domain}/`.
- Validation rule traits (see the **Validation** section below) are one specific worked example of this rule, not the only allowed category.

## Validation
- **Prefer request-level validation for HTTP input.** Put required fields, types, formats, ranges, and request-specific checks in the endpoint's FormRequest. Laravel must validate them before the controller calls an Action.
- Controllers pass only validated values or a DTO built from them. Do not defer HTTP input validation to an Action or a Data Validator called by it.
- Keep domain invariants that depend on execution-time state in the domain flow. Non-HTTP entry points (jobs, commands, listeners) still validate their own input through Data Validators.
- Store all validation rules as reusable traits in `app/Concerns/` (e.g. `GitHubIssueNumbersValidationRules`, `JiraIssueKeysValidationRules`). Keep this approach consistent across the entire application.
- All non-FormRequest validation logic must be encapsulated in dedicated Data Validator classes (default location `app/DataValidators/{Domain}/`, but follow the project's existing convention). Data Validators must use validation rules from traits in `app/Concerns/` — never define rule arrays inline.
- Use custom Rule classes in `app/Rules/` for complex or reusable validation.
- Before adding validation logic, check `app/Rules/` for an existing custom Rule. If none exists and the logic is non-trivial or reusable, create a new custom Rule class and use it.
- Never inline `Validator::make()`, throw `ValidationException`, or use imperative guard clauses (e.g. `if (!in_array(...)) throw new InvalidArgumentException(...)`) directly in Actions, Services, Facades, controllers, jobs, commands, listeners, or Livewire components — move HTTP input checks into the FormRequest; use a Data Validator for non-HTTP input and domain invariants. Reuse validation traits from `app/Concerns/`.
- When `pekral/arch-app-services` is installed, Data Validators must use the `DataValidator` trait and call `$this->validate()` — see `@rules/laravel/architecture.md` for details.

## DTOs
- Prefer typed DTOs over raw arrays across layer boundaries.
- Use Spatie Laravel Data when the project already uses it.
- Prefer attribute-based mapping over overriding `from()` only for key renaming.
- DTOs should be simple, explicit, and immutable where practical.

## Controllers
- Inject the FormRequest and route-bound models as action parameters; inject services through the constructor (see **Dependency Injection**).
- Never call `validate()` directly in controllers.
- Never execute database queries directly in controllers.
- **Return an explicit HTTP response from every controller action.** Never return a raw `array`, scalar, Eloquent model, DTO, `Collection`, or arbitrary object from a controller. Convert the Action's domain value at the HTTP boundary with the response shape the endpoint needs: `response()->json(...)` for JSON, `response(...)` for a regular response, `redirect()` / `back()` for navigation, `view()` for HTML, or Laravel's stream / download response builders for streamed content. A `Responsable` object is allowed only when it is the endpoint's explicit HTTP response contract. Laravel may normalize several raw values, but relying on that implicit conversion hides the status, headers, and representation the client receives.
- Keep resource controllers CRUD-only:
    - `index`
    - `create`
    - `store`
    - `show`
    - `edit`
    - `update`
    - `destroy`
- For non-CRUD endpoints, prefer single-action invokable controllers.
- Call invokable classes using `$action($payload)`, never `$action->__invoke($payload)`.

## Database and Eloquent
- All database read operations must be encapsulated in Repository classes — never inline Eloquent queries or `DB::` calls for data retrieval in Actions, Services, Facades, controllers, jobs, commands, listeners, or Livewire components. Delegate reads to a Repository.
- All database write operations must be encapsulated in ModelManager classes (when using `pekral/arch-app-services`) — never perform inline persistence in Actions, Services, controllers, jobs, commands, listeners, or Livewire components.
- Prefer Eloquent over Query Builder or raw SQL unless there is a measured reason not to.
- **Simple, self-contained domain logic may live as methods on the model.** Allowed: predicates on the model's own attributes (`$user->isActive()`), computed values from already-loaded data (`$invoice->getFormattedTotal()`), simple state derivations (`$order->canBeCancelled()`), and similar own-data helpers. **Forbidden on models:** anything that needs external services, repositories, model managers, new database queries beyond own loaded attributes, persistence side effects, multi-entity orchestration, or HTTP / queue / event dispatching — that work must move to an Action / Service per `@rules/laravel/architecture.md`. Concrete forbidden examples:
`$user->sendWelcomeEmail()` (queue dispatch is orchestration → Action), `$order->getRecentForCustomer()` (new query is the repository's job → Repository), `$user->updatePassword(...)` (persistence belongs in a ModelManager → ModelManager / Action).
- **Accessors and methods that lazy-load relationships count as new database queries.** A method or accessor that touches `$this->relation->...` when the caller has not eager-loaded the relationship issues a query and breaches the simple-logic boundary above. Either eager-load the relationship at the call site (a Repository method) and let the model method consume already-loaded data, or move the logic out of the model entirely.
- Define relationships, scopes, casts, and accessors in models.
- **A query condition the code applies in two or more places is a local scope on the model, never a private helper method.** A scope is the model's own name for the condition, so every Repository method and every other consumer of the model reads one definition. A private Repository method or a shared closure (`onlyVisible(Builder $builder)`, `->where($this->onlyVisible(...))`) hides the same condition inside one class: the next Repository for that model re-implements it, and the copies drift. Define `scope{Name}()` on the model and call it from the Repository (`->onlyVisible()`). The query still lives in the Repository; only the name of the condition moves to the model.
  - **A scope that combines `orWhere` wraps its conditions in a nested `where(fn ($query) => …)`.** Never rely on the query builder to group a scope's conditions — some builders add them flat to the query, and an ungrouped `OR` then changes the meaning of every other condition.
  - **A test proves that the scope narrows the result**, through a Repository method that uses it, including the `OR` branch.
  - Severity in code review: **Moderate** for a private method or a closure that repeats a query condition a scope should name.
- **Before you add a query scope, prove that no existing scope already expresses the filter.** A scope is the reusable name of a condition, so a second scope for a condition the model already carries splits one filter into two definitions. They drift apart the moment one of them is corrected, and the caller that reads the stale one keeps working while it returns the wrong rows. Search the model, every trait it uses, and its parent classes before you write the scope.
  - **Match on the condition, never on the name.** `scopeActive()` and `scopeNotDeleted()` over the same column are one filter under two names. Read the `where` each existing scope applies.
  - **When an existing scope already expresses the filter, call it.** The new query composes that scope; it never restates the condition.
  - **When an existing scope almost fits, widen that scope.** Give it the parameter the new call site needs, or compose it with one further condition at the call site. A near-copy under a new name is the violation.
  - **A condition no existing scope expresses is a new scope.** Two scopes over the same column stay two scopes when they apply genuinely different conditions — `scopePublished()` on `published_at <= now()` beside `scopeScheduled()` on `published_at > now()`.
- Use eager loading to avoid N+1 queries. Code review detects them with the *N+1 queries* walk in `@rules/code-review/core-analysis.md`.
- Do not query inside loops.
- Use `withCount()` for counts where appropriate.
- Use chunking for large datasets.
- **Walk a table that grows with the data from the last processed record, never by offset.** `chunk()` and `lazy()` ask the database to skip the rows already processed on every batch, so each batch costs more than the one before and the walk slows down the further it goes. `chunkById()` and `lazyById()` continue from the last processed `id`, so every batch costs the same. This holds for a loop that only reads, and for a loop that writes to the table it reads, where offset paging also skips rows (`@rules/sql/optimalize.md` *Bounded reads over unbounded materialisation*).
  - **A table with a hard, small, fixed size keeps `chunk()` or `lazy()`.**
  - **Order by another unique, ordered column.** Pass that column to `chunkById()` or `lazyById()`.
  - **A walk that cannot continue from the last record keeps `chunk()` or `lazy()`.** Its order is not by a unique, ordered value. A comment next to the call says why.
  - `@rules/code-review/general.md` *Bulk Data & Batch Processing (issue #223)* owns the review of this rule.
- Prefer the smallest fitting column types.
- Use snake_case for table and column names.
- When adding or changing Repository queries, verify indexes for every high-cardinality `where`, `join`, `orderBy`, and `groupBy` used by the query.
- For non-trivial, high-traffic, or large-table queries, check `EXPLAIN` before shipping. Avoid full table scans, filesort, and temporary tables unless the dataset is intentionally small.
- For composite indexes, match the query shape and left-most prefix. Put equality filters before range/order columns when that matches the actual query.
- Do not add indexes blindly. Index columns that are actually used by read paths, and account for write overhead.

## Migrations
- Write `up()` methods only if that is the project convention.
- Prefer database-level defaults as the source of truth.
- When adding columns, update `$fillable` only if the project still relies on `$fillable`.
- Never chain multiple migration-generating commands in one shell line because of timestamp collisions.
- Use `Schema::hasForeignKey()` to verify a foreign key exists before creating or dropping it, so migrations stay readable and safe to re-run. Prefer it over manual `information_schema` lookups or wrapping constraint changes in a `try`/`catch`.

## Blade and Views
- Analyze the existing UI before creating or changing views.
- Keep layout, colors, spacing, and typography consistent with the application.
- Blade views are for presentation only.
- Never execute queries in Blade templates.

## Localization and Translatable Strings
- **Every string a user can see must go through Laravel's translation layer** (`__()`, `trans()`, `@lang`, `trans_choice()`), never a hard-coded literal. This covers all three surfaces:
    - **UI** — Blade / Livewire / Filament / Vue / React labels, button text, placeholders, flash and toast messages, validation messages, Notification subject and body, Mailable and Markdown mail views, enum `getLabel()`, and Filament resource / form / table labels.
    - **Console** — human-readable output of Artisan commands: `$this->info()`, `$this->error()`, `$this->warn()`, `$this->line()`, `$this->comment()`, prompts (`ask()`, `confirm()`, `choice()`), and table headers. Purely technical / debug-only commands meant solely for developers or CI may keep literal strings when that is the project convention.
    - **API** — any human-readable text returned to a client: JSON `message` fields, `abort()` / `abort_if()` descriptions, exception messages surfaced to users, and human-readable strings in API Resources. Machine-readable error codes, enum keys, and technical identifiers stay as literals.
- Store keys in `lang/{locale}/*.php` or `lang/{locale}.json`, and add every new key to **all** shipped locales, not only the default one.
- Use translation placeholders (`:name`) instead of string concatenation so word order stays translatable; never build a sentence by concatenating translated fragments.
- Use `trans_choice()` for pluralization instead of manual singular/plural `if` branching.
- Exempt from this rule: internal log messages not shown to end users, developer-only exception messages, technical identifiers / machine codes, and debug output.

## Testing
- Prefer `Http::fake()` over mocking HTTP integrations manually.
- **Never allow real external HTTP calls in tests.** Every test that exercises an outbound HTTP integration must register `Http::fake()` (or an equivalent fake / mock client). A test that can reach a real network endpoint is a defect, even when the endpoint happens to be available.
- **Never let tests run real system processes outside the application.** Tests must not shell out to or spawn real OS processes via `Process::run()` / `Process::start()` (Laravel), `Symfony\Component\Process`, `exec()`, `shell_exec()`, `system()`, `passthru()`, `proc_open()`, or backticks. **Tests must never invoke an external binary or script directly on the system** (`git`, `node`, `npm`, `composer`, `ffmpeg`, `docker`, a `.sh` / `.py` script, or any other host executable) — the process layer must be mocked. Fake them with `Process::fake()` (Laravel 10+) or inject a test double, so the test asserts the intended command without executing it on the host.
The only exception is a process the test itself owns end-to-end (e.g. the project's own Artisan command run through `Artisan::call()`), never an external binary or system command.
- **Never let tests perform a real DNS lookup or open a raw network socket.** Production code calls `dns_get_record()`, `gethostbynamel()`, `fsockopen()`, and similar functions only through an injectable seam class dedicated to that capability — a resolver seam for DNS lookups, a separate connector seam for raw sockets. `tests/TestCase.php` binds a fake of each such seam in `setUp()` with `$this->app->instance(...)`, so no test reaches the real resolver or a real socket. The full contract is `@rules/code-testing/general.md` *External Calls*.
- Use factories for Eloquent persistence in tests.
- Prefer storing real data in the database and using it in tests over mocking ModelManager or Repository classes. Only mock external services that cannot run in test environment.
- Add or update tests for every meaningful behavior change.
- Use `Artisan::call(CommandClass::class)` for console command execution in tests.
- Use `app()->call([$job, 'handle'])` to invoke a job under test. The container resolves the `handle()` dependencies, so the test needs no doubles and runs the same wiring the queue worker runs. See `@rules/code-testing/general.md` *Jobs* for the full contract, including when to swap a container binding instead.

## Agent Tool Output (`laravel/pao`)
Applies only when the project installs `laravel/pao`. The package detects an agent through `CLAUDECODE=1` and replaces the human output of Pest, PHPUnit, Paratest, PHPStan, Rector, and Artisan with compact JSON.
- **Run every such tool whose output you read with `CLAUDECODE=1`.** The manifest `env` provides it when the project sets it there (`@rules/general/general.md` *Project manifest*). Do not add it to a command a human reads.
- **The process exit code is the only green signal.** pao can print `passed` while the process exits non-zero — for example a risky test under `failOnRisky`. Read the exit code, never the summary.
- **Never parse pao's JSON in committed code.** It is an output format, not an API. Severity in code review: **Moderate**.

## Queue and Jobs
- Queue long-running or external-dependent work.
- Jobs should be idempotent.
- Avoid heavy logic in job constructors.
- Define retries, timeout, and backoff explicitly or via config.
- When reviewing jobs, verify whether queue behavior is configured in the job class or centrally in config.
- When using an SQS FIFO queue or an SQS deduplicator package, the job class itself must expose a `deduplicationId(): string` method that returns the deduplication key.
- Do not configure the deduplication key outside the job (in dispatchers, middleware, service providers, or config callbacks) — the job is the source of truth for its own deduplication identity.
- Compose the deduplication key from stable, business-meaningful inputs (e.g. payload identifiers) so retries of the same logical event resolve to the same key.
- Do not dispatch full Eloquent models to queued jobs. Dispatch stable scalar identifiers or small explicit payload DTOs.
- Fetch fresh models inside `handle()` through Repository / ModelManager boundaries as appropriate.
- If dispatch-time state is required, serialize only the explicit fields needed by the job, never the whole model or loaded relationships.
- Queue constructors must only accept lightweight scalar values, DTOs, enums, or value objects. Avoid hydrated models, collections, large arrays, files, and service instances.
- **A queued payload stays readable by both releases of a deploy.** During a deploy the previous release and the new one run side by side, so a job dispatched by one release is handled by the other, in both directions. The queue restores a job without calling its constructor, so a property missing from the payload stays uninitialized: a constructor default such as `= null` does not apply, and reading the property throws `Typed property … must not be accessed before initialization`.
  - **Remove a property in two releases.** The first release stops reading it in `handle()` and keeps it in the constructor. The second release removes it.
  - **Add a property so that a payload without it still runs.** `handle()` reads it with `$this->property ?? <default>`, which never throws on an uninitialized property.
  - **Rename a property** as an addition of the new name and a later removal of the old one.
- **Native PHP enums are allowed in queued-job payloads.** Both pure enums (`UnitEnum`) and backed enums (`BackedEnum`) may be passed directly to the constructor and stored as job properties. PHP supports their native serialization ([PHP manual](https://www.php.net/manual/en/language.enumerations.serialization.php)). Their being objects is not a code-review finding; never require a conversion to `string` / `int` and reconstruction in `handle()` solely to make the payload scalar. A demonstrated incompatibility with the project's serializer or a removed / renamed case still falls under the persisted-data compatibility rule in `@rules/code-review/core-analysis.md`.
- Use `Bus::bulk()` to dispatch many jobs onto the queue in a single call when you do **not** need batch tracking — bulk notifications, imports, email campaigns, and mass background tasks. It enqueues the jobs without the overhead of a tracked batch.
- Reserve `Bus::batch()` for cases that genuinely need progress tracking, completion/failure callbacks, or cancellation. When none of those are required, prefer `Bus::bulk()` as the lighter option, and never loop over `dispatch()` per job when a single bulk call covers the same work.
- **Every queue the code dispatches to has a consumer.** A new queue name — `onQueue()`, a job's `$queue`, a connection's default queue — ships together with its worker entry in the deploy configuration the project already uses: Horizon, supervisor, a Bref / serverless worker, or Vapor. A dispatch target with no consumer enqueues messages nobody processes. This rule never asks a project to adopt a worker technology it does not run; the consumer is added in the one it has. Severity in code review: **Critical**. When the deploy configuration lives outside this repository, record a verification gap instead of a finding.

## Scheduling
- Attach structured metadata to scheduled commands with `withAttributes()` (e.g. a tag or a priority) so monitoring, logging, and alerting can group, filter, and prioritize scheduled runs.
- Keep scheduling metadata declarative at the schedule definition site; do not encode the same tags or priorities ad hoc inside the command's own logic.
- Multi-server scheduled tasks must still guard against duplicate runs — see the `onOneServer()` requirement in the **Stateless Runtime** section.

## Middleware
- Use middleware only for cross-cutting concerns.
- Keep middleware focused on one concern.
- Do not place business logic in middleware.
- Middleware order must be intentional.
- Apply middleware selectively. Health checks, public API endpoints, webhooks, and static-like endpoints must not run session, auth, CSRF, or heavy middleware unless required.
- Put cheap fast-failing middleware before expensive middleware.
- Do not perform database queries, service orchestration, or external API calls in middleware unless the middleware's single cross-cutting concern requires it.

## Dependency Injection
- Always pass service dependencies via constructor, never as method parameters. This applies to Actions, Services, and all other classes.
- Exception: Livewire components do not support constructor injection — use the `boot()` lifecycle hook instead.
- Do not call `app()`, `resolve()`, or `$container->make()` inside loops or hot paths. Resolve dependencies once through constructor injection.
- Bind stateless expensive services as singletons when they are safe to share across requests in the current runtime model.
- Prefer lazy service resolution for optional or rarely used dependencies. Do not eagerly instantiate services that a request may not use.
- Keep service constructors lightweight. Constructors must not run queries, call external APIs, read large files, or perform expensive computation.

## New Feature Implementation
- Before implementing a new feature, check if an existing solution already covers the use case:
  1. Check Spatie packages first (https://github.com/orgs/spatie/repositories)
  2. Search for other well-maintained community packages
  3. Only build a custom solution if no suitable package exists
- When using an existing package, prefer the simplest and most efficient integration

## Image Processing
- Prefer Laravel's native image processing (`Illuminate\Support\Facades\Image`, added in Laravel 13.20 on top of Intervention Image v4) over `intervention/image` used directly, another image package, or raw GD/Imagick calls, whenever it covers the use case — resizing, cropping, format conversion, quality control, and simple effects. This sits ahead of the **New Feature Implementation** package waterfall (Spatie → community package → custom) for images: reach for a package or a raw driver call only when a transformation the `Image` facade does not expose is genuinely required.
- Create the image through the facade or the request helper, not by instantiating an Intervention Image manager directly: `$request->image('avatar')` for an uploaded file, or `Image::fromPath(...)`, `Image::fromStorage(...)`, `Image::fromUrl(...)`, `Image::fromBytes(...)`, `Image::fromBase64(...)` for every other source.
- Pick the resizing method that matches the intent instead of defaulting to `resize()`: `cover($width, $height)` for fixed-size thumbnails/avatars (crops to fill, no distortion), `contain($width, $height, $background)` to fit inside the dimensions with padding, `scale($width, $height)` to shrink proportionally without upscaling, and `crop($width, $height, $x, $y)` for an explicit region. Reserve `resize($width, $height)` for a call site that intentionally accepts distortion.
- Every transformation call returns a **new**, immutable `Image` instance and processes nothing until an output call (`store()`, `toBytes()`, `width()`, …) runs the pipeline. Branch variants (e.g. a thumbnail and a display size) from one base `Image` instance instead of re-reading the source per variant.
- An `Image` instance cannot be serialized and throws `ImageException` when passed into a queued job. Store the processed result first (`store()` / `storeAs()` / `storePublicly()`) and dispatch the resulting path, consistent with the existing **Queue and Jobs** rule against dispatching heavyweight objects to queued jobs.

## General Laravel Practices
- Prefer Laravel conventions and built-in features over new code, in the order *Carbon and Framework Helpers* below owns: an existing project concept, then a framework helper or class, then new code.
- Prefer dependency injection over manual resolution.
- Prefer named routes and `route()` for URL generation.
- Follow the Laravel 11/12 application structure when the project uses it:
    - middleware, exceptions, routes in `bootstrap/app.php`
    - providers in `bootstrap/providers.php`
    - console configuration in `routes/console.php`

## Stateless Runtime
- Production application servers must be disposable. Do not rely on local mutable state that must survive a server restart or scale-out.
- Use shared session and cache stores such as Redis or Memcached for multi-server production environments.
- Store user uploads through Laravel Storage on shared/object storage disks, not hardcoded local paths.
- Use `Storage` and configured disks instead of direct `storage_path()` / `public_path()` file writes for user-facing or cross-server files.
- Scheduled tasks that may run on multiple servers must use `onOneServer()` or another explicit distributed mutex.

## Caching
- Use Redis or another shared cache for sessions, queues, cross-server locks, shared application cache, and data that must be visible across servers.
- Use APCu only for local per-server cache where stale or server-specific values are acceptable.
- Always set explicit TTLs for cached values unless the project has a documented invalidation strategy.
- Cache expensive read models or computed values at Repository / Service boundaries, not inside controllers or Blade views.
- Do not cache user-specific or permission-sensitive data without including the relevant identity and permission scope in the cache key.

## Long-Running Runtime Safety
- Write code that is safe for long-running PHP processes unless the project explicitly forbids Octane/RoadRunner/Swoole.
- Do not store request-specific data in static properties, globals, or long-lived singletons.
- Do not let singleton services accumulate per-request state.
- Prefer request-scoped local variables and explicit DTOs for request data.
- When using Octane, review memory growth, reset mutable services, and configure worker recycling.

## String Emptiness Checks
- In conditions, prefer the Laravel `filled()` / `blank()` helpers over `!== ''` / `=== ''` comparisons. Write `filled($value)` instead of `$value !== ''` and `blank($value)` instead of `$value === ''`.
- **`''` is never the only empty case, and that is why the helper exists.** Wherever the code decides a string is empty, whitespace-only input — `' '`, a tab, a newline, a non-breaking space — must reach the same decision. A comparison against `''` alone lets a single space through as if it were content: it satisfies a *required* guard, passes a uniqueness lookup, and is stored as a value that renders as nothing. `blank()` trims first, so it answers `true` for all of them.
- **`empty()` is not the substitute.** It additionally treats the legitimate string `'0'` as empty, which is a separate defect in the opposite direction. `strlen($value) === 0` has the same whitespace hole as `=== ''`.
- The same applies to the **normalisation** side. When a getter maps *no value* to `null`, it maps `'   '` to `null` too, or the whitespace is what gets persisted.
- Laravel's `required` rule already trims, so `['required', 'string']` needs nothing added. The gap is in `nullable` / `sometimes` combinations and in every hand-written comparison in a FormRequest accessor, a Data Builder, or a DTO — that is where this rule bites.
- Keep the raw `!== ''` / `=== ''` form only when the exact PHP semantics matter (e.g. a `null`, whitespace-only, or empty-collection value must be treated as non-empty), and state why in the PR description.
- Severity in code review: **Moderate** for a `''`-only comparison on a value that reaches the application from outside it. The rule is satisfied only when `' '` demonstrably reaches the same branch as `''`.

## Time
- **When the project manifest sets `timezone`, that zone wins** over `config('app.timezone')` (`@rules/general/general.md` *Project manifest*). Pass it explicitly on every call, exactly as the rest of this section passes the configured zone.
- **Absent the manifest key, the project's configured timezone is the single source, and `config('app.timezone')` is where it lives.** Read it from there — `now(config('app.timezone'))`, `Carbon::parse($value, config('app.timezone'))` — never from a zone literal repeated at each call site, and never by leaving `now()` to apply it silently.
- **The explicit argument changes nothing at runtime and everything for the reader.** `now()` already resolves against `config('app.timezone')`, so this is not a behaviour fix — it is what makes the zone reviewable. A bare call is indistinguishable from one whose author never considered the zone, and a literal `'Europe/Prague'` forks the answer the moment the configuration changes.
- The framework-agnostic half of this rule lives in `@rules/php/core-standards.md` *Time* and applies unchanged: one zone for computing and storing, conversion only at the boundary, no SQL `NOW()`, and a zone on every value that crosses a process boundary.
- **A queued job, a console command, and a scheduled task resolve it the same way.** A worker is a separate process that loads its own configuration; nothing about the dispatcher's ambient zone travels in the payload.
- **A per-account or per-user timezone belongs to the presentation and input layers only.** Render in it, interpret typed input in it, and convert back to the configured zone before storing or comparing. A calculation that carries a user's zone into the middle of it has two sources of truth.

## Carbon and Framework Helpers

A Laravel project already ships a date API and a set of helpers. Hand-written code beside them forks the behaviour the framework tests, and it hides the zone, the locale, and the test clock the framework applies.

- **Date and time work uses Carbon or a Laravel date helper.** Create, parse, format, compare, and shift a date or time with `Carbon` / `CarbonImmutable`, `now()`, `today()`, the `Date` facade, or an Eloquent date cast (`date`, `datetime`, `immutable_datetime`). Parsing, formatting, comparison, and interval arithmetic are `Carbon` methods (`Carbon::parse()`, `format()`, `isoFormat()`, `diffInDays()`, `addDays()`, `isBefore()`).
- **The native functions and classes this replaces:** `date()`, `gmdate()`, `strtotime()`, `mktime()`, `gmmktime()`, `time()`, `strftime()`, `date_create()`, `date_diff()`, `checkdate()`, `new DateTime(...)`, `new DateTimeImmutable(...)`, `DateTime::createFromFormat()`, and `new DateInterval(...)` used for interval arithmetic. `Carbon::setTestNow()` / `travelTo()` freezes a Carbon clock, and a native call ignores it.
- **The *Time* rule applies unchanged to every Carbon call.** The explicit timezone, the single zone, and the ban on SQL `NOW()` are owned by *Time* above. This section never restates them.
- **Reuse a helper the framework already ships.** Before you write a loop, a regular expression, or a string, array, number, or nested-key manipulation, check what `Str` / `Stringable`, `Arr`, `Collection`, `Number`, `data_get()` / `data_set()`, `tap()`, `value()`, and `when()` already do. Write `Str::slug($title)` instead of a hand-written `preg_replace` chain, `data_get($payload, 'user.address.city')` instead of a nest of `isset()` checks, and `Number::currency($amount)` instead of a hand-written `number_format()` wrapper. `filled()` / `blank()` are owned by *String Emptiness Checks* above.
- **Reuse a class or a service the framework already ships.** Before you write a new class, a wrapper, or a hand-written mechanism, check whether Laravel already provides it. Examples:
  - the `Http` client with `retry()` instead of a hand-written cURL call or retry loop;
  - `Cache::remember()` instead of a get-then-put pair;
  - `Cache::lock()` instead of a hand-written mutex;
  - `RateLimiter` instead of a counter in the cache;
  - `Pipeline` instead of a hand-written chain of steps;
  - `Process` instead of `exec()` / `shell_exec()`;
  - a Notification or a Mailable instead of a hand-built message;
  - an Event and a Listener instead of a hand-written list of observers;
  - `cursorPaginate()` instead of a hand-written offset, per `@rules/sql/optimalize.md`; `paginate()` only for a bounded set that needs page numbers;
  - a Policy or a Gate instead of an ad-hoc permission check;
  - a validation rule instead of a hand-written check;
  - `retry()` and `once()` instead of a hand-written loop or a static memo;
  - `Uri` instead of a hand-built URL.
- **Extend the native class instead of writing a parallel one.** Use a macro, a custom cast, a custom rule, or a custom channel.
- **Choose in this order, and stop at the first option that fits.**
  1. The project already implements the behaviour: reuse it. `@rules/code-review/general.md` *Reuse Existing Logic* owns this step.
  2. The framework ships a helper or a class for it: use that helper or class, as the two bullets above state.
  3. Neither exists: write new code in the layer that owns it (`@rules/laravel/architecture.md`).
- **Use only a helper or a class the installed Laravel version ships.** The version in `composer.json` decides (`@rules/general/general.md` *Project Context*).
- **Two owners, no overlap.** This section owns logic the *framework* already provides. `@rules/code-review/general.md` *Reuse Existing Logic* owns logic the *project* already implements, and this section never restates it.

Severity in code review: **Moderate** for a native date function or class from the list above, or a hand-written equivalent of an existing framework helper or framework class, that the diff adds. The scope is the changed lines. Existing native calls elsewhere are not a finding, and this rule is never a licence to open a migration pull request for them.

**Not findings:**
- A vendor or framework contract that requires or returns a native type: a vendor SDK method that takes a `DateTimeImmutable`, a PHP interface signature, or a `DateTimeInterface` type hint, which Carbon satisfies.
- Elapsed-time measurement with `hrtime()` or `microtime(true)`, because it is not date work.
- A date that an Eloquent cast already yields as Carbon.
- Code outside the Laravel application that does not depend on `illuminate/*`, such as a framework-agnostic package in the same repository.
- A hand-written block whose semantics differ from the helper or the class in a way the PR description states, and a helper or a class that the project's Laravel version does not ship.
- A real-clock call in a test file, which belongs to the *Date tests stay correct across a daylight saving transition* walk of `@rules/code-review/core-analysis.md`.

**Gating — one finding per line.** A native date call that carries no timezone is raised once, here: its Carbon replacement is where *Time* applies. A Carbon call with no timezone belongs to *Time*, and this section never raises it. A line that another rule already owns is raised once, by that owner, and this section raises nothing on it:
- a shell call (`exec()`, `shell_exec()`, `Process::run()`): `@rules/security/backend.md`, which also requires the inline reason on a `Process` call;
- an ad-hoc permission check: the authorization security lens (`@skills/laravel-authorization-review/SKILL.md`);
- a hand-written lock or rate-limit counter in the cache: the cache lens, `@skills/redis-patterns/SKILL.md` with `MODE=cr`; when that lens does not run, this section raises the line;
- a hand-written validation check: *Validation* above and `@rules/laravel/architecture.md`;
- a new ad-hoc wrapper class: `@rules/laravel/architecture.md` *Code Review Enforcement*.

## Collections
- **Chain collection operations into one fluent pipeline.** A `Collection` method returns a `Collection`, so a sequence of transformations reads as a single expression that states what the data becomes. Write the pipeline, not a running tally of intermediate variables:
```php
$results = $coupons->chunk(
        config()->integer('coupons.import.chunk_size'),
    )->map(
        fn (Collection $chunk): CouponImportResult => $this->processChunk($chunk, $folderId),
    );
```
- **Reassigning one variable step by step is the shape to replace.** `$x = $c->filter(...); $x = $x->map(...); $x = $x->values();` names the same value three times, and each name says only *step 2 of something* — the reader reconstructs the pipeline the code took apart. Chain the calls instead.
- **Never leave the collection mid-pipeline.** A `->toArray()` (or `->all()`) followed by an array function and a `collect()` back re-materializes the whole set twice to reach a method the collection already has. Stay on the collection until the pipeline's final value is what the caller consumes. Convert once, at the boundary that requires an array.
- **Break a long chain across lines, one operation per line**, as in the example above, so the pipeline reads top to bottom. Length is not what makes a chain unreadable — a step whose closure needs more than one statement is, and that step becomes a named method the chain calls (`->map($this->toImportResult(...))`), which is also where the Action / Data Builder boundary already puts it.
- **Name an intermediate result when it genuinely has more than one consumer.** A collection two later statements both read is a value with a name, not a broken chain, and forcing it back into two pipelines computes it twice. This rule replaces reassignment of a single-use temporary; it never mandates one expression per method.
- **A `foreach` is never a finding, and this section never makes one.** Everything above is authoring guidance for code that is *already* a collection pipeline. Choosing a `foreach` over a `collect()` chain is a style preference between two constructs with identical behaviour, so a review that spends a finding on it spends the reader's attention on nothing — see `@rules/code-review/general.md` *A `foreach` is never a code-review finding*, which owns that boundary. A defect **inside** the loop keeps its own owner: a per-row query is the batching finding, an unbounded materialization is the volume finding, and a `collect()` chain issuing the same per-row query is exactly as wrong.
- **A chain is not permission to load the set.** How much the pipeline holds at once is owned by `@rules/code-review/general.md` *Bulk Data & Batch Processing (issue #223)*, and what the database should have done instead by `@rules/sql/optimalize.md` — a fluent `->get()->filter()` over a whole table is that finding, at that severity, never this one's.
