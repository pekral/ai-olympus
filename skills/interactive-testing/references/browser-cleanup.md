## Browser tabs

This section owns which browser tabs a testing agent opens and closes. Other skills and agents reference it and do not restate it.

- **Open a tab of your own.** Open a new tab for the run through the browser tool (`tabs_create_mcp` in Claude in Chrome) and record its identifier. Never navigate, reload, or reuse a tab this run did not open.
- **Close every tab you opened when testing ends.** Close the tab after the last screenshot, console read, and UI read-back, and before the report is written. This applies on every terminating path: `Passed`, `Failed`, `Partial`, `Blocked`, and an aborted run. A failure or a blocked sign-in never keeps the tab open. The report carries the evidence and the URL instead.
- **Close tabs through the browser tool only.** In Claude Code, use `tabs_close_mcp` of Claude in Chrome, or the tab-close tool of the desktop app's built-in browser. In Codex, use the documented tab-close API of the `cua_repl` browser tools. Never close the window, never end the browser process, and never use a shell command for this.
- **Never close a tab you did not open.** Tabs that were open before the run, including the tab of the user, stay open. Before you close a tab, list the open tabs (`tabs_context_mcp`) and close only an identifier in your record. A tab you cannot identify as yours stays open.
- **A tab that will not close is reported.** List it under **Cleanup** with the reason. Do not retry through another mechanism.

## Scripted cleanup

This section owns how a testing agent removes the test data of a run. Other skills and agents reference it and do not restate it. Cleanup runs through a script wherever a script can do it, so it is as fast as possible. Every limit of *Sign-in and test accounts* and *Missing test data* applies to a script as it applies to a manual step.

**Keep a record as you work.** For each test account or record this run creates, write down its type, its identifier, and the mechanism. For each record this run changes, write down the attribute names and the original value of each attribute. Cleanup acts on this record only. A record or an attribute that is not in it is never touched.

Try these mechanisms in order. Stop at the first one that works:

1. **The project's own cleanup mechanism.** Use a seeder, a console command, or a factory teardown that the project documents for test data. Use it only when it removes or restores no more than the record lists. A mechanism that wipes, resets, or truncates the database is never used.
2. **One scratch script.** Generate one script and one JSON file from the record. The script deletes every record the run created and restores every attribute the run changed, in one pass through the application console or through parameterized SQL on the same verified local database. Use the application mechanism if cleanup depends on callbacks or other side effects.
3. **The browser.** Delete and restore through the application's UI. Use this when no script path exists or when the script failed, for example when the console is unavailable. Reconfirm the same local test target before writing through the UI. The report states that the browser fallback ran and why.

A scratch script stays inside these limits:

- **Same limits as the data change.** The script obeys these limits of *Missing test data*: *Local target only*, *The database is shown to be a development or test database*, *Database writes are scoped to test fixtures*, *Access stays untouched*, *Restore every change*, and *No unauthorized side effects*.
- **Values are data, never code.** The script reads the record from the JSON file with `json_decode(file_get_contents(...), true)`. It never writes a value from the record into its own source. Create both files owner-only (for example under `umask 077`) and delete both afterwards, also when the script failed.
- **The record decides the scope.** The script acts on the identifiers in the record and nothing else. Never widen the script after it is generated. A script that fails leaves the rest to the browser fallback.
- **Outside tracked files.** Write the script and the JSON file as new files with unique names in the session's scratch directory or the operating system's temporary directory, never over an existing file and never inside the repository. Run the script once.
- **Read back.** Read the result of the run. Then read the deleted records back through the application's code, and in the UI where they are visible.
- **Traceable.** Report each deleted record and each restored attribute under **Cleanup**, with the mechanism that ran (project mechanism, scratch script, or browser) and the read-back result.
