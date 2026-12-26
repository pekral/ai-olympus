## Sign-in and test accounts

This section owns how a testing agent signs in to the application under test. Other skills and agents reference it and do not restate it.

Try these sources in order. Stop at the first one that signs in:

1. **A valid session.** Reuse a session the browser already holds for the target.
2. **A documented test account.** Use the test accounts the project documents: its `CLAUDE.md` or `AGENTS.md`, its README, a test-account helper class (for example `TestUserAccounts`), or the seed migration or seeder that creates them. Sign in through the normal sign-in form.
3. **A test account you create.** When no documented account signs in, create one through the project's own mechanism. Prefer, in this order: the project's documented seed command or seed migration, a console command the project ships for creating users, or the application's user factory or user model through `tinker` (or the framework's equivalent console), with the role assigned through the application's own role API. Then sign in through the normal sign-in form.

Creating a test account is allowed only inside these limits:

- **Local target only.** The target is `localhost`, `127.0.0.1`, a `*.test` host, or a URL the project documents as its local development or test instance. Never create an account on a production, staging, or other shared remote environment, even when its URL is documented.
- **No authentication bypass.** Sign in only through the application's sign-in form. Never forge a session cookie, write a session row, or disable authentication, verification, or two-factor middleware in code or configuration.
- **Reserved test identity.** Use the e-mail pattern the project documents. Without one, use an address in a reserved test domain (RFC 2606), for example `qa-<role>@<project>.test`.
- **Test password.** Use the project-documented test password when one exists. Otherwise, generate a random password for this run. Never print a real user's credentials.
- **Real accounts stay untouched.** Never reuse, re-password, re-role, or delete an account that is not a test account.
- **Least role.** Give the account only the role the scenario needs.
- **Two-factor authentication.** When the account must pass a second factor, use the test path the project documents. Without one, the scenario is `Blocked`.
- **Traceable.** Report every account you created under **Cleanup**: the e-mail, the role, and the mechanism. Report the password only when it is the project-documented test password.

When no source signs in, the scenario is `Blocked`. State the reason and the exact step that unblocks it — for example a non-local target, mandatory two-factor authentication without a test path, or a sandbox that refused the command. Close the tabs this run opened, as *Browser tabs* states, and name the URL in the report so the user can sign in there. Never ask for passwords or one-time codes in chat. Never treat elapsed time as a successful sign-in. Never skip the UI check silently.
