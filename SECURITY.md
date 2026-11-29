# Security

## Plugin trust model

`pekral/ai-olympus` is a **Composer plugin** (`"type": "composer-plugin"`). Composer requires explicit opt-in before running any plugin — including this one — to guard against supply-chain attacks from unknown packages.

### `allow-plugins` in `composer.json`

When you `composer require pekral/ai-olympus:dev-master --dev`, Composer may ask:

```
Do you trust "pekral/ai-olympus" to execute code and wish to enable it now? (yes/no)
```

If you answer `yes`, Composer writes the following entry to your project's `composer.json`:

```json
{
  "config": {
    "allow-plugins": {
      "pekral/ai-olympus": true
    }
  }
}
```

This is the **standard Composer plugin-trust mechanism** (`allow-plugins`). It is project-scoped, version-controlled alongside your `composer.json`, and must be deliberately set to `true` by you. The package never modifies `allow-plugins` on its own behalf — you remain in full control of which plugins your project trusts.

If you prefer to give a non-interactive answer (e.g. in CI), you can pass the flag explicitly:

```bash
composer require pekral/ai-olympus:dev-master --dev --no-plugins   # skip the plugin during install
composer config allow-plugins.pekral/ai-olympus true     # then grant trust manually
```

### Auto-install hook

Granting `allow-plugins: true` also enables the package's Composer plugin to react to `post-install-cmd` and `post-update-cmd` events. By default the plugin does **nothing** on these events. The auto-install hook is activated only when you add the following opt-in to your project's `composer.json`:

```json
{
  "extra": {
    "ai-olympus": {
      "auto-install": true
    }
  }
}
```

When `auto-install` is `true`, every `composer install` or `composer update` automatically runs `Installer::run(['ai-olympus', 'install', '--force'])` — the same installer that you would call manually, with `--force` and without any opt-in flags (`--allow-bundled-scripts`, `--allow-subagent-writes`, `--deny-network-bash`). **Security implication:** any package that ships a `post-install-cmd` / `post-update-cmd` hook and is trusted via `allow-plugins` can trigger code execution during a routine `composer install`. Review the `extra.ai-olympus` block in your `composer.json` before enabling `auto-install`, and treat it the same way you treat other Composer script hooks.

See also: [Installation — Automatic Installation via Composer Plugin](docs/installation.md#automatic-installation-via-composer-plugin).

## Installer security flags

All installer flags that grant a permission are **opt-in by design** — the package grants no additional permissions by default. The one restriction the installer writes by default is the runtime agent guard (see *Runtime agent guard* below), and `--no-agent-guard` removes it.

### `--allow-bundled-scripts`

**What it does.** Alongside this flag, the installer idempotently appends a narrow allow-list for this package's bundled scripts to `~/.claude/settings.json` (`permissions.allow`):

```
Bash(*skills/code-review-github/scripts/load-issue.sh *)
Bash(*skills/code-review-jira/scripts/load-issue.sh *)
```

These two patterns pre-approve the GitHub and JIRA `load-issue.sh` scripts that the `code-review-github` and `code-review-jira` skills invoke, so Claude Code stops prompting for confirmation on every run.

**What it does not do.** It grants access only to the two specific, version-controlled scripts shipped in this package. All other entries in `~/.claude/settings.json` are preserved untouched. The flag has no effect when neither `HOME` nor `USERPROFILE` is available.

**Implementation reference.** `src/InstallerClaudeSettings.php` — `applyIfRequested()` → `ensureBundledScriptPermissions()`.

See also: [Installation — CLI Switches](docs/installation.md#cli-switches).

### `--allow-subagent-writes`

**What it does.** Alongside this flag, the installer prepends two scoped permission entries to `permissions.allow` in the project's `.claude/settings.local.json`:

```
Edit(//<absolute-project-path>/**)
Write(//<absolute-project-path>/**)
```

These entries pre-allow dispatched subagents (e.g. `donatello`) to write files inside the project tree without requiring an interactive approval on each operation. A dispatched subagent runs non-interactively, so a write is denied at runtime unless the path is already in `permissions.allow`.

**Why `settings.local.json` and not `settings.json`.** The entries carry a machine-absolute path — they are personal and not portable. `settings.local.json` is git-ignored by Claude Code by default, so the absolute path never leaks into version control.

**Safety guarantees.** The flag is idempotent: it only adds missing entries and never removes or modifies existing ones. After writing, the installer reads the file back and validates that every required entry is present (`InstallerProjectSettings::validateSubagentWritePermissions()`), so a malformed file can never be produced. The package grants nothing by default — this flag is the explicit, human-owned opt-in.

**Implementation reference.** `src/InstallerProjectSettings.php` — `applySubagentWritesIfRequested()` → `ensureSubagentWritesEnabled()`.

See also: [docs/agents.md — Troubleshooting (subagent file writes blocked)](docs/agents.md#troubleshooting--subagent-file-writes-blocked).

### `--deny-network-bash`

**What it does.** Alongside this flag, the installer idempotently appends ten patterns to `permissions.deny` in the project's `.claude/settings.local.json`:

```
Bash(curl:*)        Bash(wget:*)     Bash(nc:*)      Bash(ncat:*)   Bash(netcat:*)
Bash(telnet:*)      Bash(ssh:*)      Bash(scp:*)     Bash(sftp:*)   Bash(openssl s_client:*)
```

Claude Code then **refuses** those commands before they run. This is the vendor's own recommended shape for the problem (deny the Bash network tools, keep `WebFetch(domain:…)` for the fetches you actually want), and its value is precise: permission rules are enforced by Claude Code, not by the model, so a prompt injection telling an agent to `curl attacker.example` is stopped by the harness rather than by the agent's good behaviour. `ncat` / `netcat` / `telnet` / `sftp` are listed separately because the `:*` suffix enforces a word boundary — `Bash(nc:*)` does not match `ncat`. `openssl` is denied only through its network subcommand, because a deny rule cannot carry allow-list exceptions and a bare `Bash(openssl:*)` would also block `openssl dgst`, the checksum verification this repository's own rules require.

**Scope — session-wide, project-scoped, never per agent.** A `permissions.deny` rule applies to the whole Claude Code session: inside this project it restricts **every agent and your own interactive Bash use identically**. That is the trade-off the flag exists to let you accept deliberately; it is why the flag is off by default and why it writes the project-local file rather than `~/.claude/settings.json` — permission rules merge across scopes and are evaluated deny → ask → allow with specificity ignored, so a deny in the user-level file would apply to every project on the machine and could not be relaxed by a project that genuinely needs `curl`. Your ordinary terminal outside Claude Code is unaffected. To make the policy team-wide, copy the same `permissions.deny` block into the committed `.claude/settings.json` yourself — the installer deliberately never writes a tracked file.

**What it does not do — this is not an egress control.** A permission rule matches the **command string Claude Code is asked to run**, never the process tree that command spawns. Concretely, the following all remain open:

1. **Child processes of any allowed command** — `gh`, `git clone` / `push` / `fetch`, `composer`, `npm`, `php -r`, `node -e`, `python3 -c "import socket"`. This package's own scripts are in that category by design and keep working with every pattern in place (`skills/code-review-bugsnag/scripts/_lib.sh`, `load-issue.sh`, `upsert-comment.sh`, `skills/_shared/attachments.sh`, `skills/_shared/assert-current-repo.sh` call `curl` / `ssh` directly).
2. **Wrappers that are not stripped** — `bash -c 'curl …'`, `sh -c`, `env curl`, `npx`, `docker exec`, `devbox run`, `mise exec`, `direnv exec`, `xargs -n1 curl` (only a bare `xargs` is stripped; for a confined role the hook matches a rule that the words `xargs` reads from its input would complete). The same family stays open at parity with the harness: a program name that `xargs` reads from standard input (`echo curl | xargs`), `find -exec curl …`, an alias or a hashed name (`alias c=curl` with `shopt -s expand_aliases`, `hash -p /usr/bin/curl c`), a command piped into `sh` or an interpreter that reads it from standard input, and an option before a subcommand (`git -C . push`, `gh pr -R o/r merge`).
3. **Absolute and relative paths** — `Bash(curl:*)` matches the string `curl …`, not `/usr/bin/curl …` or `./curl`. For the confined roles of the runtime agent guard the hook also matches a deny rule against the last path component of the command name (see *Runtime agent guard*), so the hook denies `/usr/bin/curl …` there, in any case of letters. Every other command keeps this gap.
4. **Shell built-in networking** — `exec 3<>/dev/tcp/host/80` runs no binary, so there is nothing to match.
5. **Tools not on the list** — `socat`, `aria2c`, `httpie`, `rsync`, `ftp`, `openssl s_server` / `s_time`.
6. **`--dangerously-skip-permissions` / `bypassPermissions`**, which skip rule evaluation entirely.
7. **`WebFetch` / `WebSearch`** stay available wherever they are granted — deliberately, per the guidance above.

The tier that would actually close 1–4 is Claude Code **sandboxing**, an OS-level restriction on the Bash tool's filesystem and network access that also covers child processes. **This package does not configure sandboxing**, and this flag only approximates it for literal, first-order network commands. Treat the gain as *advisory instruction → harness-enforced refusal for the listed command strings*, not as containment against a determined agent.

**Safety guarantees.** The flag is idempotent and additive: it only appends missing patterns, and existing `permissions.allow` entries and unrelated keys are preserved untouched, as is every string entry already in `permissions.deny` (nothing is reordered). One precise exception, stated rather than glossed over: a **non-string** item inside `permissions.deny` — a number, `null`, an object — is dropped when that list is rewritten, because the installer sanitises the list to strings and such an item is not a rule Claude Code could enforce in the first place. After writing, the installer reads the file back and validates that every pattern is present (`InstallerProjectSettings::validateNetworkBashDenyPermissions()`) — so the installer never reports the restriction as applied when it was not actually written. Unlike `--allow-bundled-scripts`, it has no `HOME` precondition that could turn it into a silent no-op.

**How to undo it.** There is no inverse flag. Open `.claude/settings.local.json` in the project, delete the ten `Bash(...)` strings above from the `permissions.deny` array (leaving any entry you added yourself), and save. Removing the whole `deny` key is also safe if it holds nothing else.

**Implementation reference.** `src/InstallerProjectSettings.php` — `applyNetworkBashDenyIfRequested()` → `ensureNetworkBashDenyPermissions()`, patterns in `getNetworkBashDenyPermissions()`.

## Runtime agent guard

A read-only agent role carries `Bash`, and Bash can write any file. The runtime agent guard filters known Claude Code tool calls and isolates Bash and its descendants on supported hosts. Whole-role protection requires verified coverage of every available tool. The shipped Claude Code and Codex adapters currently report `inactive` for the whole role. Strict mode is optional and off by default. A policy the guard cannot read blocks no read-only role.

### Claude Code — what is enforced

- **The hook.** `install` runs `.claude/command-support/_shared/agent-guard.sh --self-test` and, when it passes, writes a `PreToolUse` handler for all tools and a `SessionEnd` cleanup handler (both with matcher `*`, `timeout: 10`, and `onFailure: "block"`) into `hooks` of `.claude/settings.local.json`. Every other key and handler of the file is kept, a second `install` changes nothing, and a failed self-test writes nothing and says so in the install summary.
- **The decision is made by role, never by the text of the command.** For `agent_type` `leonardo`, `splinter`, `april`, `casey`, `shredder`, or `krang` (also as `<plugin>:<role>`), the hook rewrites the command into `/bin/bash '<abs>/agent-guard.sh' exec <role> --project '<project>' -- '<the original command>'` and keeps every other field of the tool input. Known read tools keep their native permission checks. The hook denies other tools and permits `krang` to delegate under its existing role contract. It checks the requested role before a native `Agent` or `Task` dispatch. Other work by `donatello`, `michelangelo`, `raphael`, and the main session without `--agent` keeps its normal handling.
- **The guard trusts no tool on the inherited PATH.** It runs unconfined, so it sets `PATH` to `/usr/bin:/bin:/usr/sbin:/sbin` before its first lookup and runs git with `core.fsmonitor` and `core.hooksPath` switched off. Only the confined command gets the inherited `PATH` back.
- **The confinement is the operating system's, and it refuses writes by default.** `exec` runs the command under `sandbox-exec` on macOS and `bwrap` on Linux / WSL2 (with its own PID namespace and its own `/proc`). Every write outside the paths below is refused for the command and for every process it starts: the project given with `--project`, the git toplevel and common directory of the command, the home directory with its shell startup files and `~/.gitconfig`, `~/.claude`, `~/.codex`, and every directory on PATH. That covers a redirect, `tee`, `sh -c`, an interpreter, `git commit` or `git config`, a process left in the background, a hard link to a project file, and a nested sandbox with a looser profile. On macOS a confined command creates no symbolic link anywhere, so a directory it moves into `.claude/run/` carries none either. A clone of a repository that tracks a symbolic link still exits `0` inside the confinement on macOS: git sets `core.symlinks=false` there and checks the link out as a regular file, so the clone holds no symbolic link.
- **What stays writable.** `.claude/run/**` and `.codex/run/**` of the project, a private temporary directory that `exec` creates for the one command, points `TMPDIR` at, and removes when the command ends, the machine lock directory of `commands/_shared/gate-record.sh`, and the terminal and null devices. `/tmp`, the `TMPDIR` of the session, and the session scratchpad in it are not writable. A review in a worktree keeps its security-audit run directory under `.claude/run/security-audit/<slug>-<role>/` of the project, outside the worktree. `casey` also writes `storage/logs/**`. Before mounting a writable directory, the guard checks its physical location against the registered worktrees and Git metadata. It refuses symlink aliases, tracked files under the named project scratch paths in the index or at the tip of any ref, compared without case and compared through the filesystem (a gitlink there would turn a repository a role builds in `.claude/run` or `.codex/run` into one that an unconfined git reads), and existing hard links. The filesystem comparison asks whether a tracked name is the same directory as the scratch path, so a name that HFS+ maps onto it with an ignorable code point such as U+200C is refused, and the same name on APFS or on a case-sensitive filesystem, where it is another directory, is not. The check runs at the start of each `exec` and catches an entry that a ref or the index tracks at that moment. A head that no ref and no index names at the start of the last `exec` of a role is not caught, however it reached the object store (*What stays outside the guard*, item 12). The profiles are fixed in the script.
- **The git object store is not writable.** A confined role fetches a commit that is not in the store into a scratch object directory below `.claude/run/` (`GIT_OBJECT_DIRECTORY` with the project store as `GIT_ALTERNATE_OBJECT_DIRECTORIES`), the way `commands/_shared/review-carry-forward.sh decide` does. A review worktree needs its head commit in the store, so the session the guard does not confine fetches that commit.
- **Every worktree is read-only.** A confined role writes nothing below `.claude/worktrees/` or the git `worktrees/` directory: no worktree, no file in one, no index, no metadata, and no symbolic link. The session that dispatches `leonardo` and `splinter` without `--agent` creates, moves, and removes their review worktrees (`agents/leonardo.md` *Review worktree*). It prepares no worktree for a head whose tree carries a symbolic link or a gitlink at or below `.claude` or `.codex` (`agent-guard.sh review-head`), and its clean check before a removal runs `git status --porcelain --ignore-submodules=all`, which runs no program of a nested repository. So no unconfined git reads worktree metadata, an index, or a configuration that a confined role wrote, and `exec` and `verify` repair nothing after a command.
- **The hook never allows a command only because no deny rule matched it.** The harness checks permission rules against the rewritten command, so the hook checks the original command against the Bash `deny`, `ask`, and `allow` rules of these settings files: `.claude/settings.json` and `.claude/settings.local.json` of the project, the user `settings.json` in `$CLAUDE_CONFIG_DIR` when the variable is set and in `~/.claude` otherwise, and `managed-settings.json` in `/Library/Application Support/ClaudeCode/` and `/etc/claude-code/`. A deny match is denied. A settings file the hook cannot read, and a user file it cannot locate, make it ask. So do a rule shape the hook does not support and an ask match. **The hook returns `allow` in `bypassPermissions` for an inert command line, and in every other mode only for a read-only line.** In `default`, `acceptEdits`, `dontAsk`, and `plan` the hook returns `deny`, `ask`, `allow` for a read-only line (below), or no decision. A no-decision output carries the rewritten command and no `permissionDecision`, and the harness applies its own permission rules and asks. The wrapped command is not a command an allow rule of the session can match, so without the read-only `allow` a confined role would be asked for every command and refused in `dontAsk`. **A read-only line** is an inert line (below) in which the program of every segment is on the closed, read-only list of the script, by its bare name, after only the wrappers the harness strips for a prefix rule (`timeout`, `time`, `nice`, `nohup`, `stdbuf`), and a settings `allow` rule matches every segment as the harness would (`Bash`, `Bash(x)` as the whole segment, `Bash(x:*)` and `Bash(x *)` as its prefix, in the case as written). The list is `git status`, `git log`, `git diff`, `git show`, `git rev-parse`, `git ls-files`, `git ls-tree`, `git cat-file`, `git merge-base`, `git branch --list`, `git remote -v`; `gh pr view`, `gh pr list`, `gh pr checks`, `gh pr diff`, `gh issue view`, `gh issue list`, `gh repo view`; `gh api` only with an explicit GET and none of `-f`, `-F`, `--field`, `--raw-field`, `--input`; `find` without an action option (`-exec`, `-execdir`, `-ok`, `-okdir`, `-delete`, `-fprint`, `-fprint0`, `-fprintf`, `-fls`); and `ls`, `cat`, `head`, `tail`, `wc`, `grep`, `jq`, `diff`, `stat`, `cut`, `tr`, `echo`, `printf`, `pwd`, `true`, `false`, `test`, `type`. No option stands before a `git` or `gh` subcommand, and after it only operands, clusters of short options, and the long options the list names are accepted (`git diff --output=x` and `gh pr view --web` are not). `cd`, an assignment, `env`, `xargs`, `exec`, `watch`, `setsid`, `ionice`, `flock`, a path to a program, an interpreter, and every program the list does not name never get `allow` outside `bypassPermissions`, whatever an allow rule says: the harness decides there. The list is closed, and no project rule extends it. The whole line is one positive character class (`A-Z a-z 0-9 _ . / : @ % + , = -`) and single spaces, with no leading or trailing space, no tab, and no newline. The separators `|`, `||`, `&&`, and `;` stand only as standalone tokens, and the redirections stand only as the standalone tokens `2>&1`, `>/dev/null`, `2>/dev/null`, and `&>/dev/null`. Every other character or form makes the line not inert: a quote, a backslash, `$`, a backtick, `~`, `!`, `^`, a glob or brace character, a parenthesis, `#`, `<`, any other `>` or `&` form, and a here-document. A line that is not inert never gets `allow`: the hook does not model the shell grammar to allow a command, so a shape of that grammar cannot widen the decision. An inert line also gets `allow` only when it runs no construct the hook cannot split (a shell keyword such as `if` or `for`, a leading `!`, and every bash builtin except the inert set `cd`, `pwd`, `echo`, `printf`, `true`, `false`, `:`, `test`, `[`, and `type`, each inert only by its bare name (a builtin named by a path, such as `/usr/bin/jobs` or `./jobs`, or in another case, is a builtin construct, because the system ships scripts that call `builtin <name> "$@"`), because a builtin can run or define a command from text the hook does not read; the builtins are the union of `compgen -b` in bash 3.2 to 5.2, and `eval`, `trap`, `alias`, `shopt`, `hash`, `source`, and `.` are among them) and holds no opaque segment. In `bypassPermissions` such an inert line gets `allow`; while no deny and no ask rule exists nothing needs protecting, so every command gets `allow` then. **The cost:** in `bypassPermissions` with a deny or ask rule, a confined role asks for every command that holds a quote, a variable, a glob, a tilde, or another redirection (`git commit -m "$MSG"`, `gh pr view *.md`, `git status >"/dev/null"`). A confined role is a read-only reviewer or orchestrator, so ask is the safe direction. **Deny and ask matching** stays a best effort over the text the hook can read, and a deny match wins over everything. The hook splits a command into segments at `&&`, `||`, `;`, `|`, `|&`, `&`, a newline, a parenthesis, a brace, and a backtick. It first rewrites every redirection operator to its plain form, before it splits, so the `&` of `&>`, `&>>`, `>&`, and `<&` is never a separator and `<<-` is one operator. It then removes every redirection from the words of a segment, as the shell does, wherever it stands (`>/dev/null`, `2>&1`, `</dev/null`, `<<<x`, and a redirection attached to a word, such as `curl>/dev/null`). An operand that can span whitespace (`>"a b"`, `>a\ b`) leaves a marker, and a segment that holds it is opaque. One closed grammar then walks the words that remain. It accepts, before the command name, a leading assignment `NAME=value`, `NAME+=value`, `NAME[index]=value`, or `NAME[index]+=value` whose value holds no quote, backslash, `$`, backtick, `<`, or `>`; a bare `--`; a shell keyword; and one of the wrappers `timeout`, `time`, `nice`, `nohup`, `stdbuf`, `xargs`, `env`, `exec`, `command`, `builtin`, and `noglob` followed only by the options of its own closed list. The lists are: `nohup`, `time` (`-p`), `command` (`-p`), `builtin`, and `noglob` take no option beyond `--`; `nice` takes `-n <integer>`, `-n<integer>`, and `--adjustment=<integer>`; `stdbuf` takes `-i`, `-o`, and `-e` with a mode (`L`, or a size such as `0` or `64K`), attached or separate, and the `--input=`, `--output=`, and `--error=` forms; `timeout` takes `--preserve-status`, `--foreground`, `-v`, `--verbose`, `-k <duration>`, and `-s <signal>`, and then requires its duration; `xargs` takes `-0`, `-r`, `-t`, `-x`, `-o`, `--null`, `--no-run-if-empty`, `--verbose`, `-n`, `-L`, `-P`, and `-s` with an integer, and `-I` with a plain replacement word; `env` takes `-i`, `--ignore-environment`, `-u <name>`, and `-C <directory>`; `exec` takes `-c`, `-l`, and `-a <name>`. The command name must not start with `-` and must hold no quote, backslash, `$`, glob character, backtick, `<`, `>`, or `=`. Any other word before the command name (an option outside the list of its wrapper, such as `env -P`, `env -S`, `xargs -J`, `nice --adjustment 5`, `stdbuf --output L`, or `exec -la`, or a name with `=` such as `env foo.bar=1 curl`) is opaque. So is an `xargs` with no command word, because the tool then reads the program from its input, and an `xargs -I <word>` whose command name is, or contains, `<word>`. An opaque segment never gets `allow`. The hook matches a deny or ask rule against every view of a segment: the words as written, and the words that remain after each step of the grammar, so a rule that names a wrapper (`env`, `xargs`, `exec`), an assignment, or the program matches its own step. It matches each view also with its first word reduced to its last path component (`/usr/bin/curl x` is `curl x`), and a wrapper is recognised by that component too, and also with the quotes and backslashes of the command removed. It compares the views, the wrapper names, the path components, and the rules with the case of ASCII letters folded on both sides, because the default macOS filesystem resolves a program name in any case. For a segment that runs through `xargs` it also matches a rule whose first words are the words it identified, because the tool appends words from its input, and a word that is, or contains, the `-I` replacement string stands for any one word of the rule. The hook cannot tell which backslash-newline the shell joins as a line continuation, because an escaped backslash and a comment do not continue a line, so it matches a deny or ask rule against the command as written and with every backslash-newline removed. The check for an opaque segment and a construct runs while a deny or an ask rule exists. `--deny-network-bash` therefore keeps its effect for a confined role. **The cost:** outside `bypassPermissions` the hook approves only a read-only line of the closed list that an allow rule covers. Every other command that no deny or ask rule matches gets no decision from the hook, and the harness asks for it with its own permission rules, because the hook adds none. The installer writes no allow rule.
- **Verification and denial.** `agent-guard.sh verify` checks both installed file hashes and the exact hook matchers, commands, timeout and failure mode. The check verifies installation. An explicit denial is recorded under Git metadata when the harness supplies a session and agent identity. The hook refuses later tools of that invocation until `SessionEnd` removes its marker. The parent reports `Blocked` and stops that action without handing it to another role or tool. An ordinary nonzero Bash exit does not establish that a write was denied.

### Codex — a mixed session

A Codex custom agent inherits its session's sandbox, approval policy, and connected tools. The package does not configure or attest to a separate Codex session. The native `--sandbox read-only` option governs shell execution. The package requires evidence for native tools and connected services too before it can report `active`. A mixed Codex dispatch reports `inactive` with the reason `codex-session-isolation-unverified`.

### Strict mode

The dispatching session runs the installed `agent-guard.sh preflight <claude|codex> <role>` from the trusted project before starting a read-only role. The guard reads `extra.ai-olympus.security.strict-agent-guard` through `commands/_shared/read-manifest.sh` from a pinned commit of the configured default branch. The pull-request worktree contributes no policy. A missing key or `false` in that verified commit permits the dispatch and reports `inactive` before the action. If the guard cannot resolve or decode the policy (a missing `origin/HEAD`, a missing reader or `jq`, installed copies the guard cannot verify such as a `--symlink` install, a malformed value), the policy is unknown. An unknown policy blocks no tool and no dispatch: the preflight prints `protection=inactive reason=trusted-policy-unavailable strict=unknown blocked=false` and exits `0` (also in a project that removed the hook with `--no-agent-guard`), the hook filters tools and wraps Bash as it does for `false`, and `exec` runs the command in the confinement. Strict and unknown policy decide only an unconfined run: `exec` refuses to run a command without the confinement and exits `5` with `Blocked: trusted-policy-unavailable`. `true` requires complete isolation and returns `Blocked` on both shipped mixed-session adapters. The Claude hook also enforces this refusal before native subagent dispatch and at tool entry for a known read-only role.

`agent-guard.sh probe` reports the verdict without attempting to write into repository files or Git metadata. Denials in scratch fixtures, Unix modes and a successfully confined shell do not prove the state of the rest of the session. A fully supported `active` adapter would need a trusted session check for every available file tool, shell and descendant, and connector. The fixture suite exercises the Bash firewall and local hook decisions. No all-tool host integration is verified by those fixtures.

### What stays outside the guard

1. **Codex**, per agent, as stated above.
2. **The main session without `--agent`**, a top-level session in the `krang` role included: it reports no `agent_type`.
3. **A hook that does not run:** a workspace whose trust was not accepted in an interactive session, `--bare`, `disableAllHooks`, `allowManagedHooksOnly`, and an install as a Claude Code plugin (the package ships no `hooks/hooks.json`). Before Claude Code v2.1.295, which added `onFailure: "block"`, a timeout or a crash of the hook lets the call through too. The package reports these cases without claiming that the hooks ran.
4. **A host without Bash confinement:** native Windows, or Linux without usable `bwrap` and user namespaces. A policy verified as off allows the original command only if the fallback is chosen before it starts, and the guard prints the reason on stderr. An unknown policy refuses it (exit `5`).
5. **A nested sandbox:** macOS refuses `sandbox-exec` inside another sandbox, so inside the Claude Code sandbox the guard reports `inactive`.
6. **The network.** A confined role can still reach the network (`gh` needs it). Only `--deny-network-bash` and the deny-rule check above restrict it. The hook reads no permission rule given on the command line (`--settings`, `--allowedTools`, `--disallowedTools`) and no managed setting outside the two `managed-settings.json` files above; with `bypassPermissions`, where the hook returns `allow`, a deny rule from such a source therefore does not reach a confined command.
7. **Inter-process channels to unconfined processes:** the docker daemon, a tmux or screen server, `open` / `osascript` / launchd on macOS, a local application with a writing endpoint, and an MCP server.
8. **Linux only:** `bwrap` binds by directory, never by name. It cannot refuse a symbolic link inside `.claude/run/`.
11. **macOS only: the here-document file of the system bash.** `/bin/bash` 3.2 ignores `TMPDIR` for a here-document, so a confined command can create, write, and remove a file of that kind directly in `/tmp`. Every other path in `/tmp` and in the `TMPDIR` of the session stays read-only.
12. **`.claude/run/**` stays writable** for every confined role, as the role definitions require. The guard does not protect what other steps later read from it. A role can build a repository below a run directory. The check of `exec` catches an entry that a ref or the index tracks at the start of each `exec`. It does not catch a head that no ref and no index names at the start of the last `exec` of the role, whether it reached the object store through a ref created later, a fetch by object id, or `FETCH_HEAD` alone, which names no ref: if an unconfined git step checks that head out before the next `exec`, that git can read the repository the role built, and the next `exec` refuses to start only after that step.
13. **A confined `krang` does not finish the local steps after a merge.** Started as `claude --agent krang` or as a subagent, it cannot switch, create, or delete a local branch, pull, fetch, or create a worktree, a review worktree included; it returns the nested hand-over before the first review round. The top-level session without `--agent`, which the guard does not confine, runs those steps and the branch cleanup; a confined `krang` hands them over in its report.
9. **A writing role or the main session can change the guard.** They may edit `.claude/settings*.json` and the installed script; Claude Code asks before such a write unless the session runs with `bypassPermissions`. `agent-guard.sh verify` detects the change; it does not prevent it.
10. **A changed `composer.lock`** on a branch with `auto-install` installs another version of the script: a deliberate change of configuration, which this protection does not cover.

**How to undo it.** Run `vendor/bin/ai-olympus install --no-agent-guard`. It removes the package handlers from `.claude/settings.local.json` and keeps your settings and handlers.

**Implementation reference.** `commands/_shared/agent-guard.sh` (`hook`, `exec`, `preflight`, `probe`, `verify`, `--self-test`) and `src/InstallerAgentGuard.php`.

## Agent capability model & residual risk

The five shipped subagents (`agents/*.md`) each declare a `tools:` allow-list and, since issue #163, a `disallowedTools:` entry — the two layers the Claude Code harness actually enforces. Both are pinned by `tests/Installer/AgentsTest.php` so an agent cannot silently gain a tool it should not have. Full detail (per-agent Bash purpose lists, the harness research behind the numbers below) lives in `docs/agents.md` *Capability model* and `@rules/compound-engineering/orchestration.md` *Bash capability boundary*; this section states only the facts a security reviewer of this package needs without opening either.

- **Enforced today:** the `tools:` allow-list itself, the `disallowedTools:` entry every agent now carries (read-only agents lose `Write, Edit`; agents with no documentation-fetch need lose `WebSearch, WebFetch`), and on Claude Code the runtime agent guard, which confines the Bash commands of the read-only roles (see *Runtime agent guard* above).
- **Not enforced, advisory only:** every agent also carries `Bash`, which subsumes both write access and outbound network access regardless of what `tools:` / `disallowedTools:` say. There is no per-agent Bash command allow-list this package ships or can ship: the agent frontmatter `tools:` field has no syntax for a scoped command pattern (`Bash(gh:*)` is not expressible), and `permissions.allow` / `permissions.deny` patterns apply session-wide, never per agent. The one per-agent mechanism is a `PreToolUse` hook. An earlier one parsed the text of each command behind an opt-in `--enforce-agent-bash-boundary` flag and was removed again (issue #265), because it failed open in eleven separate cases and asked the user to confirm ordinary commands it could not read. The runtime agent guard does not read the command: it decides by role and lets the operating system refuse the write. Everything it does not cover, listed under *What stays outside the guard*, stays advisory.
- **What the installer writes by default:** without an opt-in flag, the installer writes one Bash restriction, the runtime agent guard hook, and no `permissions.allow` / `permissions.deny` entry. `--allow-bundled-scripts` and `--allow-subagent-writes` do not restrict Bash either; they only pre-approve two specific scripts and pre-allow `Write`/`Edit` for a dispatched subagent, respectively.
- **One partial mechanism now exists, opt-in:** `--deny-network-bash` (see *Installer security flags* above) writes `permissions.deny` entries for ten literal outbound-network commands, moving exactly those command strings from advisory instruction to harness-enforced refusal. It narrows the gap; it does not close it. The restriction is **session-wide, not per agent** (it restricts the human's own interactive Bash in this project identically), and it matches command strings rather than process trees — child processes of allowed commands, unstripped wrappers, absolute paths, `/dev/tcp`, and unlisted tools all remain open, as enumerated under `--deny-network-bash`. Everything not on that list stays exactly as advisory as before.
- **The runtime agent guard is the per-agent mechanism, on Claude Code only.** It covers child processes because the operating system confines them. The Claude Code sandbox, which confines a whole session, is not configured by this package; on Codex a session-wide `--sandbox read-only` is the only tier that would cover child processes of a confined role.
- **If you ever installed the removed hook, `install` now removes its entry for you.** The flag never had an inverse, so a project that opted in still carries the handler in `.claude/settings.local.json`. It points at a subcommand the binary no longer has: `ai-olympus bash-guard` falls through to the installer, prints `Unknown command: bash-guard`, and exits `1`. Claude Code treats a non-zero exit other than `2` as a non-blocking hook error, so the Bash call still runs — but the error is printed on **every** Bash call until the entry is gone. Every `install` run now deletes it (issue #6): each hook handler whose `command` ends in one of this package's own binaries followed by the `bash-guard` subcommand, and only those. Both binary names count, and the closing quote the writer put around a path holding a space is tolerated — the flag itself wrote `agent-skills bash-guard` (or `…/agent-skills' bash-guard`), because `bash-guard` was deleted five days before the rebrand renamed the binary to `ai-olympus`, and a hand-edited file may carry either name. A handler you added yourself is left in place, and a matcher group, a hook event, and the `hooks` key are pruned only once that deletion empties them. `install` reads `.claude/settings.local.json` on every run to make this check, whether or not the file holds such a handler — so a file that is not valid JSON now ends the install with `Cannot parse Claude settings file <path>: Syntax error.` and exit `1`, where the same install used to read that file only behind `--allow-subagent-writes` / `--deny-network-bash` and succeeded without it. Nothing is written unless a handler was actually removed. The removal is reported in the install summary, which also tells you to restart the session — hooks are read once, at session start, so the error keeps printing in the session that was already running. To remove it by hand instead, delete the same handler from the `Bash` group under `hooks.PreToolUse`.

## Files this package writes

Default installation does not read or write global `~/.claude/settings.json`. The `--disable-co-author-attribution` flag opts into setting `includeCoAuthoredBy: false` when absent; it preserves an existing value, including `true`, and all unrelated settings. The preference applies across Claude Code projects. To undo an earlier installation's preference, remove the key manually; upgrades do not infer whether an existing value was chosen by the user. Composer auto-install does not enable this flag.

| Path | Created by | Condition |
|------|-----------|-----------|
| `~/.claude/settings.json` — sets `includeCoAuthoredBy: false` | `--disable-co-author-attribution` (opt-in) | `HOME`/`USERPROFILE` set; key absent — never overwrites an existing value |
| `~/.claude/settings.json` — adds `permissions.allow` bundled-script entries | `--allow-bundled-scripts` | `HOME`/`USERPROFILE` set |
| `.claude/settings.local.json` — prepends `permissions.allow` scoped `Edit`/`Write` entries | `--allow-subagent-writes` | always |
| `.claude/settings.local.json` — appends `permissions.deny` network-command entries | `--deny-network-bash` | always |
| `.claude/settings.local.json` — adds one `PreToolUse` handler for `agent-guard.sh hook` | `install` (default; `--no-agent-guard` removes only that handler) | only after the self-test of the installed script passed; rewritten only when the handler is missing or outdated |
| `.claude/settings.local.json` — deletes hook handlers pointing at the removed `bash-guard` | `install` (unconditional) | read on every run (invalid JSON fails the install); rewritten only when a matching handler is present |
| `.claude/rules/` | `install` | always |
| `.claude/skills/` (and `~/.claude/skills/` with `--global`) | `install` | always |
| `.claude/agents/` | `install` | always |
| `.codex/rules/`, `.codex/agent-instructions/`, `.codex/agents/` | `install` | always |
| `.agents/skills/` (and `~/.agents/skills/` with `--global`) | `install` | always |
| `AGENTS.md` | `install` | only when the project has none; never overwritten |
| `.claude/run/code-review-memory.sqlite` (`.codex/run/` under Codex) | `ai-olympus memory migrate` and `memory add`, never `install` | git ignores the path and does not track it; otherwise the command exits `2` and writes nothing. `install --prune` never deletes it. |

The installer never writes outside the project directory and the user's home directory, and it never modifies `composer.json` or any project source file.

## Skills are dependencies

A skill is executable instruction: an agent follows its `SKILL.md` and runs its scripts with the permissions of your session, including `Bash`. Treat skills the way you treat Composer packages.

- **Install them only from this package** — `composer require pekral/ai-olympus` from Packagist, or `/plugin marketplace add pekral/ai-olympus` in Claude Code. A `SKILL.md` copied from anywhere else is untrusted code, even when it looks identical to one shipped here.
- **Pin the version and commit `composer.lock`**, so every machine installs the same release you reviewed (the [Installation](README.md#installation) command pins a release).
- **Read the changes before you upgrade.** `install --force` replaces the installed rules, skills, and agents; check [`CHANGELOG.md`](CHANGELOG.md) for the release, and when your project commits `.claude/` and `.agents/`, review their diff before committing it.
- **Report a modified copy** that claims to come from this package through the private process below.

## Reporting a vulnerability

If you discover a security issue in this package, please report it privately so it can be addressed before public disclosure.

**Contact:** open a [GitHub Security Advisory](https://github.com/pekral/ai-olympus/security/advisories/new) (preferred) or email `kral.petr.88@gmail.com`.

Please include a description of the issue, reproduction steps, and the potential impact. You will receive a response within a reasonable time. Public disclosure is coordinated after a fix is available.
