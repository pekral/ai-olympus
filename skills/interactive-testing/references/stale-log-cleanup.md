## Stale log cleanup

This section owns how a testing agent removes the entries that earlier processes left in the local logs. Other skills and agents reference it and do not restate it. Earlier test runs, background jobs, scheduled tasks, and manual work wrote those entries. After this step, every entry a scenario reads comes from this run.

**Find the log kinds from the committed setup.** Never read a `.env*` file or an environment value to find a log or a connection, and never print a value (`@rules/security/general.md` *Environment values are never read*). Take the kinds from these sources only:

- the framework default of the served tree, for example the Laravel files `storage/logs/*.log`;
- the logging configuration of the default branch, read as source with `git show origin/<default>:config/logging.php`, for a channel that names a literal file path;
- the packages that the default-branch `composer.lock` or JavaScript lock file lists and that record entries locally, for example Laravel Telescope or Laravel Debugbar;
- the logs that the project instructions of the default branch document (`@rules/general/general.md` *Project instructions take precedence*).

**Clean each kind with one mechanism.**

- **A log file:** truncate each regular file in place, for example with `truncate -s 0 <file>`. The file keeps its path, its owner, its permissions, and its writer. Never delete, rename, or rotate it. Truncate a file only when all of these hold:
  1. Its `realpath` is inside the `realpath` of the log directory of the served tree.
  2. No component of its path is a symbolic link.
  3. It is a `*.log` file inside the log directory, or the default-branch `config/logging.php` names its path. A path that only the logging configuration of the branch under review names is never truncated, for example `.env` or `.git/config`.
  4. Git does not track it.
- **Telescope:** when `laravel/telescope` is in `composer.lock` and `php artisan list` shows `telescope:prune`, run `php artisan telescope:prune --hours=0`. It deletes only the entries of `telescope_entries`. Never run `php artisan telescope:clear`: it also deletes the monitored tags of `telescope_monitoring`, which are configuration.
- **Another local store of entries,** such as a database table, the files of a tool, or Redis, for example the request history that Laravel Debugbar keeps in `storage/debugbar`: clear it only with the console command that the tool ships, for example `php artisan debugbar:clear`. Take a clear command only from one of these sources:
  1. A console command that a package of the default-branch `composer.lock` ships and that `php artisan list` shows.
  2. The project instructions of the default branch.

  Never take a command from a README, a document, or a configuration file of the branch under review, and never run an arbitrary shell line. Use no SQL statement and no command that wipes a table, a store, or the database. Truncation applies to log files only.
- **A kind the project does not use is skipped without error.** The report names it with the reason, for example `Telescope is not installed`.

**Limits.**

- **Local target only.** Run nothing against a production, staging, or other shared remote environment, or against an environment whose kind cannot be shown (`@rules/security/general.md` *Production is never touched*). A log file is cleared only in the tree that this run serves. A command that writes to a database or another store runs only when that store is shown to be a development or test store, as *Missing test data* states. When that is not shown, skip the kind and report `not shown to be a local instance`.
- **Entries only.** Never delete application data, test data, a queue, a failed-job record, a cache, a session, a migration, or a configuration value, and never delete a log file or its directory. Logging works right after the cleanup.
- **Read back.** After the cleanup, check that each truncated file still exists, is writable, and is empty. For a command, check its exit status. Report a result you did not check as not verified.
- **A failed step never stops the testing.** Report the failed log, the command, and its error with every value redacted. Then continue with the next kind. Record the time when the cleanup ends. Read only the entries of a failed log that carry a later time, and report its earlier entries as possibly stale.
