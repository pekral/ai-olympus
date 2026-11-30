#!/bin/bash
# agent-guard.sh — confine the shell commands of a read-only agent role with an operating-system sandbox.
#
# Why this exists
#   A read-only role (`leonardo`, `splinter`, `april`, `casey`, `shredder`, `krang`) carries `Bash`, and Bash can
#   write any file: a redirect, `sh -c`, an interpreter, `git commit`, a process left in the background. An
#   instruction that says "do not write" stops none of them. The Claude Code `PreToolUse` hook filters tools by
#   role and rewrites the Bash command of a confined role so it runs under `sandbox-exec`
#   (macOS) or `bwrap` (Linux). The kernel then refuses every write outside a short list of named paths, from the
#   command and from every process it starts. The decision is made from the role the harness reports (`agent_type`),
#   never from the text of the command (rules/compound-engineering/orchestration.md *Bash capability boundary*).
#
# Usage
#   agent-guard.sh hook                     read the PreToolUse JSON on stdin, print the hook decision
#   agent-guard.sh exec <role> [--project <dir>] -- <command>
#                                           run <command> with `/bin/bash -c` in the confinement of <role>
#   agent-guard.sh preflight <claude|codex> <role> [--project <dir>]
#                                          report the dispatch verdict before the role starts
#   agent-guard.sh probe [claude|codex]      report the runtime verdict without writing into the project
#   agent-guard.sh review-head <commit>     check that a commit may get a review worktree
#   agent-guard.sh verify                   check the installed guard, policy reader, and hook settings
#   agent-guard.sh --self-test
#
# Tools
#   The script runs unconfined, so it never resolves a tool through the PATH it inherits: a directory on that PATH can
#   be writable by the user. It sets PATH to /usr/bin:/bin:/usr/sbin:/sbin before its first lookup, runs git with
#   `core.fsmonitor` and `core.hooksPath` switched off, and gives the inherited PATH back only to the confined command.
#
# Roles and profiles
#   The confined roles and their write allowances are literals of this script. It reads no file of the working tree
#   and nothing under `.claude/run/` to build them, so no branch and no agent can widen them. Writes are refused by
#   default. A confined role may write only:
#     every confined role   `.claude/run/**` and `.codex/run/**` of the project, a private temporary directory that
#                           `exec` creates for the one command, points `TMPDIR` at, and removes afterwards, the machine
#                           lock directory, and the terminal and null devices. On macOS also the `sh-thd*` file of a
#                           here-document directly in `/tmp`, because the system bash 3.2 ignores `TMPDIR` there. Never
#                           any other file in `/tmp`, the `TMPDIR` of the session, the project, its git directories,
#                           any worktree under `.claude/worktrees/` or `<git common dir>/worktrees/`, the home
#                           directory, a directory on PATH, a shell startup file, or the git configuration. On macOS a
#                           confined command creates no symbolic link anywhere.
#                           `exec` refuses to start when the index, or the tree at the tip of any ref, tracks a path at or below
#                           `.claude/run` or `.codex/run`, compared without case and compared through the filesystem: a tracked
#                           name is refused when it is the same directory as the run directory (`-ef`), as HFS+ makes a name
#                           with an ignorable code point such as U+200C. The same name on APFS or on a case-sensitive filesystem
#                           is another directory and is not refused. The check runs at the start of each `exec` and sees only
#                           what the refs and the index hold at that moment. It does not catch a head that no ref and no index
#                           names at the start of the last `exec` of a role, however it reached the object store (a ref created
#                           later, a fetch by object id, or `FETCH_HEAD` alone): an unconfined git step that checks that head
#                           out before the next `exec` can meet a repository the role built below a run directory.
#     casey                 `storage/logs/**` (Laravel writes its log there while tinker runs)
#
# Strict mode
#   The trusted manifest reader resolves and pins the origin default branch. It reads only the JSON boolean
#   `extra.ai-olympus.security.strict-agent-guard`. An absent key on that commit is off. `true` requires evidence for
#   the complete role, so both mixed Claude and mixed Codex sessions are blocked. A missing ref, reader, jq, or
#   malformed policy leaves the policy unknown: the hook and preflight report `inactive` with the reason
#   `trusted-policy-unavailable` and block nothing, and `exec` runs the command in the confinement. Only an unconfined
#   run is refused, so a Bash command can fall back to no confinement only when the policy is known to be off, and
#   only before it starts.
#
# Hook decision (Claude Code PreToolUse)
#   A role outside the confined set is unchanged unless it is dispatching a confined role. For a confined role the
#   hook permits the known read tools, gates delegation, denies other tool names, and wraps Bash. The harness
#   checks the permission rules against the rewritten Bash command, not
#   the original one, so the hook checks the original command against the Bash `deny`, `ask`, and `allow` rules of the
#   project `.claude/settings.json` and `.claude/settings.local.json`, the user `settings.json` (in `CLAUDE_CONFIG_DIR`
#   when it is set, otherwise in `~/.claude`), the two `managed-settings.json` files, and the `managed-settings.d/*.json`
#   drop-in files beside them, in alphabetical order. The hook does not read the MDM profile, the server-managed settings,
#   or a file that `--settings` names (SECURITY.md lists this residual). Every decision except `deny` carries
#   `updatedInput` with every field of the tool input kept and `command` replaced by
#   `/bin/bash '<abs>/agent-guard.sh' exec <role> --project '<project>' -- '<original command>'`.
#   Supported rule shapes are `Bash`, `Bash(x)`, `Bash(x *)`, and `Bash(x:*)`.
#   A jq call of the hook that fails (a refused fork under load, for example) is never read as an empty role or an empty
#   decision: the hook exits 2 and the harness blocks the call, because an empty role would leave the call unconfined. The
#   same holds for the denial itself, and `main` turns every exit status of the hook other than 0 and 2 into 2, because
#   Claude Code runs the call when a hook ends with any other status.
#   The decision, in this order:
#     1. A deny match is `deny`, in every mode, for every command.
#     2. An unreadable settings file, a user file that cannot be located, a rule shape this check does not support, and
#        an ask match are `ask`.
#     3. `allow` in `bypassPermissions`, and there only for an INERT line (below) or while no deny and no ask rule exists,
#        and never while a file rule or an unmodelled key or source (below) exists. Every other command in `bypassPermissions`
#        is `ask`. In `default`, `acceptEdits`, and `dontAsk` `allow` is possible only for a READ-ONLY line (below)
#        while no file rule and no unmodelled key or source exists. Every other command is `ask`, in every mode: the result of
#        the hook always carries a `permissionDecision`, never "no decision", because the harness sees only the wrapped command, applies none of
#        the rules of the session to the real one, and a blanket `Bash` allow rule would approve the wrapper. The modes `auto` and
#        `plan` (a plan mode session uses the classifier of the auto mode by default), a mode this script does not know, and an
#        absent mode never get `allow`. No shape of the shell grammar can widen either decision, because the hook does not model the grammar to allow a command: it allows only a line in which the
#        shell has nothing to expand, split, rewrite, or redirect.
#   File rules. A deny or ask rule of the settings files above for the file tools (`Read`, `Edit`, `Write`, `MultiEdit`,
#   `NotebookEdit`, with or without a specifier) names a path. The tool name is matched without regard to case or whitespace,
#   and a name with a `*` or `?` glob that can match a file tool counts too (`Rea*`, `R*`, `*`). The harness applies the rule
#   to a file that `cat`, `head`, or `tail` names, but it evaluates the wrapped command, which carries no such name, so the
#   rule never reaches a command the hook allows. While any such rule exists the hook never returns `allow`: it asks.
#   Unmodelled keys and sources. The hook returns `allow` only from a picture of the settings that it fully understands, and it
#   asks otherwise, in every mode, `bypassPermissions` included. It models only the `permissions` keys `allow`, `deny`, `ask`,
#   `defaultMode`, and `additionalDirectories`, and it knows a closed list of top-level keys that cannot widen what the hook allows
#   (`inert_keys` in `collect_rules`). Any other top-level key (`allowManagedPermissionRulesOnly`, `allowManagedHooksOnly`), any
#   other key of `permissions` (`blockReadsOutsideWorkingDirectories`), and a rule list that is no array of strings change what
#   the harness allows in a way the hook does not follow. A settings `env` block (of any source) that names a variable the hook
#   itself reads to locate a settings file, the project, or a program (`hook_env_names` in `collect_rules`: `CLAUDE_CONFIG_DIR`,
#   `CLAUDE_PROJECT_DIR`, `HOME`, `XDG_CONFIG_HOME`, `XDG_CACHE_HOME`, `AI_OLYMPUS_LOCK_DIR`, `PATH`, `TMPDIR`, `PWD`, `BASH_ENV`,
#   `ENV`) is such a picture too, because it can move the sources the hook reads away from the sources of the session. Other
#   `env` content stays inert. The hook also asks when it cannot name the sources of the session: it reads
#   `.claude/settings.local.json` of the main checkout root in a linked worktree (and the `deny` and `ask` rules of the
#   `.claude/settings.json` there). It allows only when the `cwd` of the hook input is the project root and the root is its git
#   toplevel: the `cwd` follows every `cd` of the shell, the harness reads the project files of the primary working directory,
#   which only `/cd` moves, so in any other directory the two can differ. It then reads the project files of that directory for
#   their `deny` and `ask` rules only (`resolve_settings_scope`).
#   Rule tool names. Every deny and ask rule is classified by its tool name, case and whitespace folded: a name that is, or as a
#   glob can be, `Bash` and is not exactly `Bash` or `Bash(...)` is an unsupported shape (`ask`), as a glob that can name a file
#   tool is a file rule. One matcher (`names_tool` in `collect_rules`) takes the list of tool names.
#   Read-only line. Outside `bypassPermissions` the hook returns `allow` only when all of these hold: (a) the line is inert
#   (below); (b) the program of every segment is on the CLOSED, READ-ONLY list of DECIDE_JQ, by its bare name, after only the
#   wrappers the harness strips for a prefix rule (`timeout time nice nohup stdbuf`): `git status|log|diff|show|rev-parse|
#   ls-files|ls-tree|cat-file|merge-base`, `git branch --list`, `git remote -v`, `gh pr view|list|checks|diff`, `gh issue
#   view|list`, `gh repo view`, `gh api` only with an explicit GET and no `-f`, `-F`, `--field`, `--raw-field`, or `--input`,
#   `find` only with the primaries and operators of a closed read-only list (a name, a path, a type, a depth, a time, a size, and
#   a few more tests, `-print`, `-print0`, `-prune`, and the operators; an action that writes or runs a command and a primary
#   the list does not name are never allowed), and `ls cat head tail
#   wc grep jq diff stat cut tr echo printf pwd true false test type`, with no option before a `git` or `gh` subcommand and,
#   after it, only operands, short-option clusters, and the long options the list names; (c) a settings `allow` rule matches
#   every segment as the harness would: `Bash`, `Bash(x)` as the whole segment, and `Bash(x:*)` or `Bash(x *)` as its prefix,
#   in the case as written. Nothing else gets `allow`: `cd`, an assignment, `env`, `xargs`, `exec`, `watch`, `setsid`, `ionice`,
#   `flock`, a path, an interpreter, `sort`, `uniq`, `rg`, `file` (an option or an operand of each writes a file or runs a
#   program), and every program the list does not name. The list is closed and read-only: no rule of the project extends it.
#   Inert line. The whole command is one positive character class `[A-Za-z0-9_./:@%+,=-]` and single spaces (no leading
#   or trailing space, no tab, no newline). The separators are the standalone tokens `|`, `||`, `&&`, and `;`. The
#   redirections are the standalone tokens `2>&1`, `>/dev/null`, `2>/dev/null`, and `&>/dev/null`. Anything else makes
#   the line not inert: a quote, a backslash, `$`, a backtick, `~`, `!`, `^`, a glob or brace character, a parenthesis,
#   `#`, `<`, any other `>` or `&` form, a here-document, a tab, a newline. A line that is not inert never gets `allow`.
#   Besides that, an inert line gets `allow` only when it runs no construct the hook cannot split (a shell keyword such
#   as `if` or `for`, a leading `!`, or any bash builtin except the inert set `cd pwd echo printf true false : test [ type`:
#   a builtin can run or define a command from text the hook does not read, so `builtins` below lists every one) and has
#   no opaque segment (below). The inert set holds only for the bare name. A builtin named by a path (`/usr/bin/jobs`,
#   `./jobs`, in any case) is a builtin construct, because the system ships scripts that call `builtin <name> "$@"`, so
#   the hook cuts the path off before it looks the name up, and a path to an inert builtin never gets `allow` either.
#   Modes. In `bypassPermissions` an inert line gets `allow`; while no deny and no ask rule exists nothing needs
#   protecting, so every command gets `allow` then, unless a file rule or an unmodelled key or source exists. In `default`, `acceptEdits`,
#   and `dontAsk` only a read-only line gets `allow`, and in no other mode does any line. A command is
#   split into segments at `&&`, `||`, `;`, `|`, `|&`, `&`, a newline, `(`, `)`, `{`, `}`, and a backtick. The `&` of a redirection operator is no separator, because the hook first
#   rewrites every such operator to its plain form (see below).
#   The accepted cost: in `bypassPermissions` with a deny or ask rule, a confined role asks for every command with a
#   quote, a variable, a glob, a tilde, or another redirection (`git commit -m "$MSG"`, `gh pr view *.md`,
#   `git status >"/dev/null"`). A confined role is a read-only reviewer or orchestrator, so ask is the safe direction.
#   Deny and ask matching. The hook splits at whitespace and does not parse quotes, and a wrapper takes options it does not
#   model. It first rewrites every redirection operator to its plain form before it splits the command into segments
#   (`&>` and `&>>` to `>` and `>>`, `<<-` to `<<`, `>&`, `<&`, and `>|` to `>` and `<`), then removes every redirection
#   from the words of a segment, as the shell does, wherever it stands: a redirection word with its operand
#   (`>/dev/null`, `2>&1`, `</dev/null`, `<<<x`, `<<- EOF`) and a redirection attached to a word, which it splits at the
#   first `<` or `>` (`curl>/dev/null` is `curl`, `gh pr merge<$X 1` is `gh pr merge 1`). An operand that is certainly one
#   word is removed with the redirection. An operand that can span whitespace leaves a marker that is opaque. One closed
#   grammar (`chain` in DECIDE_JQ) then walks the words that remain. A deny or ask rule is matched against every view
#   of a segment: the words as written, and the words that remain after each step of the grammar, so a rule that names a
#   wrapper (`env`, `xargs`, `exec`), an assignment (`GIT_SSH_COMMAND=x git`), or the program matches its own step. Each
#   view is also matched with the first word reduced to its last path component (`/usr/bin/curl` is `curl`), and a
#   wrapper is recognised by that component too. Every view is also matched with the quotes and backslashes removed, on
#   the command as written and with every backslash-newline removed. The views, the wrapper names, the path components, and
#   the deny and ask rules are compared with the case of ASCII letters folded, because the default macOS filesystem
#   resolves a program name in any case. For a segment that runs through `xargs` a rule also
#   matches when the words the hook identified are the first words of the rule, because the tool appends words from its
#   input, and a word that is, or contains, the `-I` replacement string stands for any one word of the rule. The grammar accepts, before the command name: an
#   assignment whose value holds no quote, backslash, `$`, backtick, `<`, or `>`; a bare `--`; a shell keyword; and the
#   wrappers `timeout time nice nohup stdbuf xargs env exec command builtin noglob` followed only by the options of their
#   closed lists (`eat`). Every wrapper accepts `--`. The command name starts with no `-` and holds no quote, backslash,
#   `$`, backtick, glob character, `<`, `>`, or `=`. Any other word is opaque (`env -P x curl`, `xargs -J % curl`,
#   `nice --adjustment 5 curl`, `exec -la x curl`, `env foo.bar=1 curl`), and so is an `xargs` with no command word and an
#   `xargs -I <w>` whose command name is, or contains, `<w>`. In `bypassPermissions` with a deny or ask rule, an opaque
#   segment never gets `allow`. The opaque and wrapper check runs when a deny or an ask rule exists. A shape the closed
#   grammar and the rules cannot see stays open at parity with the harness: a command piped into `sh` or an interpreter that
#   reads it from standard input, and an option before a subcommand (`git -C . push`, `gh pr -R o/r merge`). SECURITY.md
#   *`--deny-network-bash`* lists that residual family.
#
# Review head
#   Run by the unconfined session before it creates or moves a review worktree. Exit 0 when the tree of <commit>
#   carries no symbolic link and no gitlink at `.claude` or `.codex` or below them (compared without case, and under a
#   first component that is the same directory as `.claude` or `.codex` on the filesystem); otherwise
#   exit 3 with `review-head=refused reason=link-below-agent-config path=<path>` on stdout.
#
# Probe
#   Prints the platform and policy result without attempting to write to the real project. Bash sandbox tests use
#   a fixture and do not attest to the isolation of other tools. Neither shipped adapter attests to full isolation.
#
# Exit codes
#   exec    the exit code of the command; 5 strict mode refused to run it without confinement; 64 usage error; 70 no
#           private temporary directory could be created
#   hook    0 decision printed (or none needed for a call the guard does not confine); 2 fail closed when no decision can be issued, and for every other status
#   preflight, probe  0 dispatch can continue; 5 blocked; 64 usage error
#   review-head  0 the commit may get a review worktree; 3 refused; 64 usage error or not a commit
#   verify  0 verified; 3 refused (the line names the reason)
#   other   1 usage error; 2 missing required tool (jq)
set -uo pipefail

ORIGINAL_PATH="${PATH:-/usr/bin:/bin}"
PATH=/usr/bin:/bin:/usr/sbin:/sbin
export PATH

PROG="${0##*/}"
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)"
SCRIPT_PATH="$SCRIPT_DIR/$PROG"

CONFINED_ROLES='leonardo splinter april casey shredder krang'
GUARD_PREFIX='ai-olympus agent-guard:'
NONE='/nonexistent-ai-olympus-guard'

usage() {
  cat >&2 <<'EOF'
Usage: agent-guard.sh hook
       agent-guard.sh exec <role> [--project <dir>] -- <command>
       agent-guard.sh preflight <claude|codex> <role> [--project <dir>]
       agent-guard.sh probe [claude|codex]
       agent-guard.sh review-head <commit>
       agent-guard.sh verify
       agent-guard.sh --self-test
EOF
}

# Guard policy resolution must not inherit any repository, object, or Git config overrides from a tool call.
guard_environment() {
  /usr/bin/env -i PATH="$PATH" HOME=/dev/null GIT_CONFIG_NOSYSTEM=1 GIT_CONFIG_GLOBAL=/dev/null \
    GIT_NO_REPLACE_OBJECTS=1 GIT_CONFIG_COUNT=2 GIT_CONFIG_KEY_0=core.fsmonitor GIT_CONFIG_VALUE_0=false \
    GIT_CONFIG_KEY_1=core.hooksPath GIT_CONFIG_VALUE_1=/dev/null "$@"
}

git_safe() {
  guard_environment git "$@"
}

# jq counts only as an executable regular file: `command -v` also names a file that exists but cannot run.
have_jq() {
  local path
  path="$(command -v jq 2>/dev/null)" || return 1
  [[ -f "$path" && -x "$path" ]]
}

# A role the harness reports as `<plugin>:<role>` is the same role.
normalize_role() {
  printf '%s' "${1##*:}"
}

is_confined_role() {
  local role="$1" candidate
  for candidate in $CONFINED_ROLES; do
    [[ "$candidate" == "$role" ]] && return 0
  done
  return 1
}

physical_dir() {
  (cd "$1" 2>/dev/null && pwd -P)
}

# Sets TOP (git toplevel of the current directory), COMMON (git common directory), CWD_ROOT (the main project root of
# the current directory: the parent of a common directory named `.git`, otherwise TOP), PCOMMON (the git common
# directory of the project given with --project), and ROOT (the project given with --project, otherwise CWD_ROOT).
# Outside a git checkout TOP and CWD_ROOT are the current directory and COMMON is empty.
resolve_project() {
  local project="${1:-}" common status=0
  TOP="$(git_safe rev-parse --show-toplevel 2>/dev/null)" || TOP=""
  if [[ -z "$TOP" ]]; then
    TOP="$(pwd -P)"
    COMMON=""
    CWD_ROOT="$TOP"
    status=1
  else
    TOP="$(physical_dir "$TOP")"
    common="$(git_safe rev-parse --git-common-dir 2>/dev/null)" || common=""
    COMMON="$(physical_dir "$common")"
    if [[ -n "$COMMON" && "${COMMON##*/}" == ".git" ]]; then
      CWD_ROOT="${COMMON%/.git}"
    else
      CWD_ROOT="$TOP"
    fi
  fi
  ROOT="$CWD_ROOT"
  PCOMMON=""
  if [[ -n "$project" ]]; then
    project="$(physical_dir "$project")" || return 1
    [[ "$(git_safe -C "$project" rev-parse --show-toplevel 2>/dev/null)" == "$project" ]] || return 1
    ROOT="$project"
    common="$(git_safe -C "$project" rev-parse --git-common-dir 2>/dev/null)" || common=""
    [[ -n "$common" && "$common" != /* ]] && common="$project/$common"
    [[ -n "$common" ]] && PCOMMON="$(physical_dir "$common")"
    [[ -z "$COMMON" && -n "$PCOMMON" ]] && COMMON="$PCOMMON"
    [[ -n "$PCOMMON" ]] || return 1
    status=0
  fi
  return "$status"
}

# Prints a known boolean only when the trusted manifest reader verified the default-branch policy.
strict_mode() {
  local policy loader="$SCRIPT_DIR/read-manifest.sh" install_path
  case "$SCRIPT_DIR" in
    */.claude/command-support/_shared | */.codex/commands/_shared)
      install_path="${SCRIPT_DIR#"$ROOT/"}"
      if ! verify_copies "${PCOMMON:-$COMMON}" "$install_path"; then
        printf 'unknown'
        return 0
      fi
      ;;
  esac
  if [[ -f "$loader" && ! -L "$loader" ]] && have_jq && \
    policy="$(cd "$ROOT" && guard_environment /bin/bash "$loader" --guard-policy 2>/dev/null)"; then
    case "$policy" in true | false) printf '%s' "$policy"; return 0 ;; esac
  fi
  printf 'unknown'
}

# --- the hook ---------------------------------------------------------------------------------------------------

# The managed settings directories the hook reads. Each holds a `managed-settings.json` and the drop-in files of
# `managed-settings.d/*.json`, which the harness merges into the same managed policy.
MANAGED_SETTINGS_DIRS=('/Library/Application Support/ClaudeCode' '/etc/claude-code')

# The settings files that the session reads beyond the project root `--project` names, one `<kind>|<path>` entry each, and
# whether the hook can name the sources of the session at all. `run_hook` sets both from the project root, the git common
# directory, and the `cwd` of the hook input, before it decides. The harness reads the project files from the primary
# working directory of the session: after `/cd` from the new directory, and in a linked worktree `.claude/settings.local.json`
# from the root of the main checkout. A kind `full` entry counts like a project file. A kind `denyonly` entry counts only with its
# `deny` and `ask` rules, because the harness does not read that file, so its `allow` rules never reach a decision.
# `SCOPE_UNKNOWN` is true when the hook cannot name the sources: no git common directory, a linked worktree whose main checkout
# it cannot locate, or a `cwd` that is not the project root or whose git toplevel is not the project root.
SCOPE_FILES=()
SCOPE_UNKNOWN=false

# Prints the settings files the hook reads, one `<kind>|<path>` entry per line. The user file is
# `$CLAUDE_CONFIG_DIR/settings.json` when the variable is set (and `~/.claude/settings.json` too, as a `denyonly` entry),
# otherwise `~/.claude/settings.json`. An empty path stands for a
# user file that cannot be located. The drop-in files of each managed directory follow its `managed-settings.json` in
# alphabetical order. The files of `SCOPE_FILES` come last.
settings_files() {
  local project="$1" dir drop_in
  printf '%s\n' "full|$project/.claude/settings.json" "full|$project/.claude/settings.local.json"
  if [[ -n "${CLAUDE_CONFIG_DIR:-}" ]]; then
    [[ "$CLAUDE_CONFIG_DIR" == /* ]] && printf '%s\n' "full|$CLAUDE_CONFIG_DIR/settings.json" || printf 'full|\n'
    # A user `env` block can have moved the variable, so the file in `~/.claude` that carried the block is read for its deny and
    # ask rules and for its `env` block too.
    [[ -z "${HOME:-}" || "$HOME" != /* ]] || printf '%s\n' "denyonly|$HOME/.claude/settings.json"
  elif [[ -n "${HOME:-}" && "$HOME" == /* ]]; then
    printf '%s\n' "full|$HOME/.claude/settings.json"
  else
    printf 'full|\n'
  fi
  for dir in "${MANAGED_SETTINGS_DIRS[@]}"; do
    printf '%s\n' "full|$dir/managed-settings.json"
    for drop_in in "$dir"/managed-settings.d/*.json; do
      printf '%s\n' "full|$drop_in"
    done
  done
  [[ "${#SCOPE_FILES[@]}" -eq 0 ]] || printf '%s\n' "${SCOPE_FILES[@]}"
}

# Prints a JSON object {"deny": [...], "ask": [...], "allow": [...], "file_rules": [...], "unmodelled": bool,
# "scope_unknown": bool, "unreadable": bool} of the rules of every settings file: the Bash rules, and the deny and ask rules of
# the file tools (`file_rules`). A deny or ask rule counts as a Bash rule when its tool name is, or as a glob can be, `Bash`,
# whatever the case or the whitespace, so a shape that is not exactly `Bash` or `Bash(...)` reaches `parse_rule` as an
# unsupported rule and makes the hook ask. Outside bypassPermissions the hook uses an allow rule only for a read-only line of
# the closed list below. A file rule names a path, and the harness applies it to a file that `cat`, `head`, or `tail` names
# while it evaluates the wrapped command, which holds no such name, so the hook never allows a command while a file rule
# exists. `unmodelled` is true when the hook does not fully understand the picture of the settings: a top-level key outside the
# closed list of keys that cannot widen what the hook allows, a `permissions` key outside the closed list of keys the hook models,
# a settings `env` block that names a variable the hook reads itself, or a rule list that is not an array of strings. The hook
# then never allows a command, in any mode.
collect_rules() {
  local project="$1" kind file doc all='' unreadable=false
  while IFS='|' read -r kind file; do
    [[ -n "$file" ]] || { unreadable=true; continue; }
    [[ -e "$file" ]] || continue
    [[ -f "$file" && -r "$file" ]] || { unreadable=true; continue; }
    if ! doc="$(jq -cse --arg kind "$kind" 'if length == 1 and (.[0] | type) == "object"
      then .[0] | (if $kind == "denyonly" then del(.permissions.allow?) else . end) else error("not one object") end' "$file" 2>/dev/null)"; then
      unreadable=true
      continue
    fi
    all+="$doc"$'\n'
  done < <(settings_files "$project")
  if [[ -z "$all" ]]; then
    jq -cn --argjson u "$unreadable" --argjson s "$SCOPE_UNKNOWN" \
      '{deny: [], ask: [], allow: [], file_rules: [], unmodelled: false, scope_unknown: $s, unreadable: $u}'
    return 0
  fi
  jq -cs --argjson u "$unreadable" --argjson s "$SCOPE_UNKNOWN" '
    def file_tools: ["read", "edit", "write", "multiedit", "notebookedit"];
    # The top-level keys that cannot widen what the hook allows, and the `permissions` keys the hook models. Both lists are closed:
    # a key outside them (`allowManagedPermissionRulesOnly`, `allowManagedHooksOnly`, `blockReadsOutsideWorkingDirectories`,
    # a key a new release adds) is a picture the hook does not understand, and the hook never allows then.
    def inert_keys: ["$schema", "attribution", "autoMode", "cleanupPeriodDays", "enabledPlugins", "env", "extraKnownMarketplaces",
      "hooks", "includeCoAuthoredBy", "language", "model", "outputStyle", "permissions", "statusLine", "theme", "tui"];
    def modelled_keys: ["allow", "deny", "ask", "defaultMode", "additionalDirectories"];
    # The variables the hook itself reads to locate a settings file, the project, or a program (`settings_files`, `resolve_project`,
    # the lock directory, the shell startup). A settings `env` block reaches the process of the hook, so a block that sets one of
    # them can move the sources the hook reads away from the sources of the session. Other `env` content stays inert.
    def hook_env_names: ["AI_OLYMPUS_LOCK_DIR", "BASH_ENV", "CLAUDE_CONFIG_DIR", "CLAUDE_PROJECT_DIR", "ENV", "HOME", "PATH", "PWD",
      "TMPDIR", "XDG_CACHE_HOME", "XDG_CONFIG_HOME"];
    def env_unmodelled:
      .env | if type == "null" then false elif type != "object" then true
        else any(keys[]; gsub("\\s"; "") | ascii_upcase | IN(hook_env_names[])) end;
    def rules($key; pick):
      [ .[] | (.permissions[$key]? // []) | if type == "array" then .[] else empty end | select(type == "string") | select(pick) ];
    def bash_rule: . == "Bash" or startswith("Bash(");
    def tool_name: sub("^\\s+"; "") | split("(")[0] | gsub("\\s+"; "") | ascii_downcase;
    # A glob in the tool name counts when it can match a name of the list. A set or a brace the hook does not expand counts too.
    def glob_can_match($tools):
      if test("[\\[{]") then true
      else (gsub("[.+^$|\\\\]"; "") | gsub("[*]"; ".*") | gsub("[?]"; ".")) as $re | any($tools[]; test("^" + $re + "$")) end;
    # The one matcher of a rule against a list of tool names, for the file tools and for Bash.
    def names_tool($tools): tool_name as $n | ($n | IN($tools[])) or (($n | test("[*?\\[{]")) and ($n | glob_can_match($tools)));
    def file_rule: names_tool(file_tools);
    # A rule whose tool name is, or may be, Bash in any form but the exact supported one, or whose tool name holds a character
    # a tool name never holds (a zero-width or other non-ASCII character).
    def bash_like: names_tool(["bash"]) or (tool_name | test("[^a-z0-9_*?\\[\\]{}.:-]"));
    def permissions_unmodelled:
      .permissions | if type == "null" then false elif type != "object" then true
        else ((keys - modelled_keys | length) > 0) or (. as $p | ["allow", "deny", "ask"] | any(.[]; . as $k | $p[$k]
          | type != "null" and (type != "array" or any(.[]; type != "string")))) end;
    {deny: rules("deny"; bash_like), ask: rules("ask"; bash_like), allow: rules("allow"; bash_rule),
      file_rules: (rules("deny"; file_rule) + rules("ask"; file_rule)),
      unmodelled: any(.[]; (((keys - inert_keys) | length) > 0) or permissions_unmodelled or env_unmodelled),
      scope_unknown: $s,
      unreadable: $u}' <<<"$all"
}

# The jq program that decides deny / ask / allow for one command against the collected rules. The hook is the complete
# decider: it never leaves a command to the harness, because the harness sees only the wrapped command and a blanket allow
# rule of the session would approve that wrapper. Outside bypassPermissions `allow` is possible only for a line that is
# inert, whose every segment runs a program of the CLOSED, READ-ONLY list below, that a settings allow rule matches, and
# only while no file rule and no unmodelled key or source exists. Every other command there is `ask`.
# shellcheck disable=SC2016
DECIDE_JQ='
def keywords: ["if", "then", "elif", "else", "fi", "do", "done", "while", "until", "!"];
def unsplittable: ["for", "case", "esac", "select", "function", "in", "coproc", "[[", "]]"];
def norm: [splits("[ \t]+")] | map(select(length > 0));
def separators: "\\|\\||&&|\\|&|[;|&\n(){}`]";
def dequote: gsub("[\"\\\\\u0027]"; "");
def redirections:
  gsub("(?<![&|])&(?<g>>>?)"; " " + .g) | gsub("(?<op>[<>])&[ \t]*[0-9]+(?=[<>])"; .op + " 0 ")
  | gsub("(?<op>[<>])[&|]"; .op) | gsub("(?<!<)<<-"; "<<");
def spans: gsub("\"[^\"\u0027\\\\]*\""; "") | gsub("\u0027[^\"\u0027\\\\]*\u0027"; "");
def one_word: (test("\\$[\\[{(]") | not) and (spans | test("^([^\"\\\\\u0027$]|\\$[A-Za-z0-9_?!#@*$-])*$"));
def name_word: test("^[^\"\\\\\u0027$`*?\\[<>=-][^\"\\\\\u0027$`*?\\[<>=]*$");
def assignment_word: test("^[A-Za-z_][A-Za-z0-9_]*(\\[[A-Za-z0-9_-]*\\])?[+]?=[^\"\\\\\u0027$`<>]*$");
def redir_sentinel: "\u0001";
def redir_op: test("^[0-9]*[<>]+$");
def split_redirs: if (spans | test("[<>]")) then [match("^[0-9]*[<>]+|[<>]+|[^<>]+"; "g").string] else [.] end;
def unredir:
  reduce (map(split_redirs) | add // [])[] as $w ({out: [], pending: false};
    if .pending then (.out += (if ($w | one_word) then [] else [redir_sentinel] end)) | .pending = false
    elif ($w | redir_op) then .pending = true
    else .out += [$w] end) | .out;
def eat($o):
  if . == null then null
  elif length == 0 then .
  elif (.[0] | startswith("-") | not) then .
  elif .[0] == "--" then (if $o.dd then .[1:] else null end)
  elif (.[0] as $w | $o.flags | index($w)) then .[1:] | eat($o)
  elif (.[0] as $w | $o.valued[$w]) != null then
    (if length > 1 and (.[0] as $w | .[1] | test($o.valued[$w])) then .[2:] | eat($o) else null end)
  elif (.[0] as $w | any($o.attached[]; . as $re | $w | test($re))) then .[1:] | eat($o)
  else null end;
def duration: "^[0-9]+([.][0-9]+)?[smhd]?$";
def int_operand: "^-?[0-9]+$";
def buffer_mode: "(L|[0-9]+([KMGTPEZY]B?)?)";
# The views of one segment for a deny or ask rule: the words, and the words that remain after each step of the closed
# grammar (an assignment, a bare `--`, a keyword, or a wrapper with the options of its closed list). A rule that names a
# wrapper or an assignment then matches its own step, and a rule that names the program matches the last one. A chain
# that ends in null is opaque: a word the grammar cannot classify. A wrapper and a program also match by the last
# component of a path (`/usr/bin/env`).
def chain:
  def wrapper($w): (.[0] | sub("^.*/(?=.)"; "") | ascii_downcase) == $w;
  def nxt:
    if (.[0] == redir_sentinel) then null
    elif (.[0] | assignment_word) then .[1:]
    elif .[0] == "--" then .[1:]
    elif (.[0] as $t | keywords | index($t)) then .[1:]
    elif wrapper("timeout") then
      (.[1:] | eat({dd: true, flags: ["--preserve-status", "--foreground", "-v", "--verbose"], attached: [],
        valued: {"-k": duration, "-s": "^[A-Za-z0-9]+$"}})
        | if . == null or length == 0 or (.[0] | test(duration) | not) then null else .[1:] end)
    elif wrapper("time") then .[1:] | eat({dd: true, flags: ["-p"], valued: {}, attached: []})
    elif wrapper("nice") then
      .[1:] | eat({dd: true, flags: [], valued: {"-n": int_operand}, attached: ["^-n-?[0-9]+$", "^--adjustment=-?[0-9]+$"]})
    elif wrapper("nohup") then .[1:] | eat({dd: true, flags: [], valued: {}, attached: []})
    elif wrapper("stdbuf") then
      .[1:] | eat({dd: true, flags: [], valued: {"-i": ("^" + buffer_mode + "$"), "-o": ("^" + buffer_mode + "$"), "-e": ("^" + buffer_mode + "$")},
        attached: ["^-[ioe]" + buffer_mode + "$", "^--(input|output|error)=" + buffer_mode + "$"]})
    elif wrapper("xargs") then
      (.[1:]) as $args
      | ($args | eat({dd: true, flags: ["-0", "-r", "-t", "-x", "-o", "--null", "--no-run-if-empty", "--verbose"], attached: [],
          valued: {"-n": int_operand, "-L": int_operand, "-P": int_operand, "-s": int_operand, "-I": "^[A-Za-z0-9_%@.-]+$"}})) as $rest
      | if $rest == null then null
        else ($rest | chain | last) as $id
          | if $id == null or ($id | length) == 0 then null
            else ($args[: (($args | length) - ($rest | length))]) as $opts
              | if any(range(0; ($opts | length) - 1) as $k | $opts[$k] == "-I" and ($id[0] | contains($opts[$k + 1]))) then null else $rest end
            end
        end
    elif wrapper("env") then
      .[1:] | eat({dd: true, flags: ["-i", "--ignore-environment"], attached: [],
        valued: {"-u": "^[A-Za-z_][A-Za-z0-9_]*$", "-C": "^[A-Za-z0-9_./-]+$"}})
    elif wrapper("exec") then
      .[1:] | eat({dd: true, flags: ["-c", "-l"], attached: [], valued: {"-a": "^[A-Za-z0-9_./-]+$"}})
    elif wrapper("command") then .[1:] | eat({dd: true, flags: ["-p"], valued: {}, attached: []})
    elif (.[0] as $t | ["builtin", "noglob"] | index(($t | sub("^.*/(?=.)"; "") | ascii_downcase))) then
      .[1:] | eat({dd: true, flags: [], valued: {}, attached: []})
    elif (.[0] | name_word) then false
    else null end;
  if length == 0 then [.]
  else nxt as $n | if $n == false then [.] elif $n == null then [., null] else [.] + ($n | chain) end end;
def identify: chain | last;
def segment_words: norm | unredir | map(select(. != redir_sentinel));
def xargs_sentinel: "\u0002";
def view_strings($subst): map(select(. != null)
  | if length > 0 and (.[0] | contains("/")) and ((.[0] | sub("^.*/"; "")) != "") then [., [.[0] | sub("^.*/"; "")] + .[1:]] else [.] end)
  | add | map(map(. as $w | if any($subst[]; . as $r | $w | contains($r)) then xargs_sentinel else $w end) | join(" ") | ascii_downcase);
def views: segment_words | chain | view_strings([]);
# The views of a segment that runs through `xargs`: the tool appends words from its input (or puts them where the `-I`
# replacement string stands), so each of these views may be the start of the command that really runs. A word that is
# the `-I` replacement string, or contains it (`xargs -I R` turns `mXrge` into a word of the input), is the sentinel, and
# it stands for any one word.
def xargs_step: map(select(. != null and length > 0 and ((.[0] | sub("^.*/(?=.)"; "") | ascii_downcase) == "xargs")));
def xviews: segment_words | chain | . as $c | xargs_step as $x
  | if ($x | length) == 0 then []
    else ([$x[0][1:] as $a | range(0; ($a | length) - 1) | select($a[.] == "-I") | $a[. + 1]]) as $repl
      | $c | view_strings($repl) end;
def segments(f): [splits(separators)] | map(f) | add // [] | map(select(length > 0));
# Every builtin of bash 3.2 to 5.2: the output of `compgen -b`, run in bash 3.2.57, 4.0.44, 4.4.23, 5.0.18, and 5.2.37. Bash
# 5.2 lists all of them (4.0 added `compopt mapfile readarray`), so the union is that list. A builtin runs a command from
# its arguments, its history, or a file (`jobs -x`, `compgen -C`, `fc -e`, `mapfile -C`, `enable -f`, `eval`, `trap`), and
# a new bash release can add one that does. So only the short inert set below may be the program of an allowed line.
def builtins: [".", ":", "[", "alias", "bg", "bind", "break", "builtin", "caller", "cd", "command", "compgen", "complete",
  "compopt", "continue", "declare", "dirs", "disown", "echo", "enable", "eval", "exec", "exit", "export", "false", "fc",
  "fg", "getopts", "hash", "help", "history", "jobs", "kill", "let", "local", "logout", "mapfile", "popd", "printf",
  "pushd", "pwd", "read", "readarray", "readonly", "return", "set", "shift", "shopt", "source", "suspend", "test",
  "times", "trap", "true", "type", "typeset", "ulimit", "umask", "unalias", "unset", "wait"];
def inert_builtins: ["cd", "pwd", "echo", "printf", "true", "false", ":", "test", "[", "type"];
# A builtin named by a path (`/usr/bin/jobs`, `./jobs`) can run too, because a system script may call `builtin <name> "$@"`,
# so the path is cut off before the lookup, and an inert builtin is inert only by its bare name.
def runs_builtin: [splits(separators)] | map(segment_words | identify | .[0] // "")
  | any(. as $n | (builtins | index($n | sub("^.*/(?=.)"; "") | ascii_downcase)) != null and (inert_builtins | index($n)) == null);
def opaque_segment: [splits(separators)] | any(segment_words | length > 0 and (identify == null));
def inert_word: test("\\A[A-Za-z0-9_./:@%+,=-]+\\z");
def inert_token: inert_word or IN("|", "||", "&&", ";", "2>&1", ">/dev/null", "2>/dev/null", "&>/dev/null");
def inert: split(" ") | all(.[]; inert_token);
# The closed, read-only allow-list. A program that is not on it never gets `allow` outside bypassPermissions, whatever an
# allow rule says: the harness then decides. The list never grows by a deny-list of options. A program takes `allow` only
# by its bare name, and only after the wrappers the harness itself strips for a prefix rule (`timeout time nice nohup
# stdbuf`): a leading assignment, `env`, `xargs`, `exec`, `watch`, `setsid`, `ionice`, `flock`, or a path never counts.
def harness_wrappers: ["timeout", "time", "nice", "nohup", "stdbuf"];
def free_read_programs: ["ls", "cat", "head", "tail", "wc", "grep", "jq", "diff", "stat", "cut", "tr",
  "echo", "printf", "pwd", "true", "false", "test", "type"];
# `find` is read-only only with the primaries and operators of this CLOSED list. A word that is not an operand and not on the
# list (an action that deletes, writes, or runs a command, `-files0-from`, a primary a new release adds) is never allowed.
def find_options: ["-L", "-H", "-P", "-name", "-iname", "-path", "-ipath", "-wholename", "-iwholename", "-regex", "-iregex",
  "-regextype", "-type", "-xtype", "-maxdepth", "-mindepth", "-depth", "-xdev", "-mount", "-newer", "-anewer", "-cnewer",
  "-mtime", "-atime", "-ctime", "-mmin", "-amin", "-cmin", "-size", "-empty", "-perm", "-user", "-group", "-uid", "-gid",
  "-nouser", "-nogroup", "-links", "-inum", "-samefile", "-lname", "-ilname", "-print", "-print0", "-prune", "-quit", "-true",
  "-false", "-not", "!", "-a", "-o", "-and", "-or", "(", ")"];
# An operand: a path, a pattern, a number such as `-1`, or a timestamp. `-newerXY` takes two timestamp letters.
def find_option_ok: test("^[^-]") or test("^-[0-9][0-9A-Za-z]*$") or test("^-newer[aBcmt][aBcmt]$") or IN(find_options[]);
def git_subcommands: ["status", "log", "diff", "show", "rev-parse", "ls-files", "ls-tree", "cat-file", "merge-base"];
# After the subcommand a word is an operand, a cluster of short options, or one of these long options. A long option that is
# not listed (`--output`, `--ext-diff`, `--textconv`, `--no-index`, an abbreviation of any of them) is never allowed.
def git_long_options: ["--", "--stat", "--shortstat", "--numstat", "--summary", "--name-only", "--name-status", "--oneline",
  "--no-color", "--cached", "--staged", "--porcelain", "--short", "--branch", "--abbrev-ref", "--show-toplevel", "--git-dir",
  "--is-inside-work-tree", "--verify", "--graph", "--decorate", "--all", "--no-merges", "--merges", "--first-parent", "--list"];
def git_option_ok: test("^[^-]") or test("^-[A-Za-z0-9]+$") or IN(git_long_options[])
  or test("^--(format|pretty|abbrev|max-count|since|until|author|grep|diff-filter)=");
def gh_options: ["--json", "--jq", "-q", "--repo", "-R", "--state", "-s", "--limit", "-L", "--comments", "-c", "--name-only",
  "--patch", "--author", "--label", "--search", "--base", "--head", "--required", "--no-color"];
def gh_api_options: ["--paginate", "--slurp", "--jq", "-q", "-H", "--header", "-i", "--include", "--silent", "--cache",
  "-X", "--method"];
# `gh api` only with an explicit GET and with no field, raw field, or input option.
def gh_api_ok:
  . as $r
  | ([range(0; length) | select($r[.] | IN("-X", "--method")) | ($r[. + 1] // "")]
     + [$r[] | select(test("^(-XGET|--method=GET)$")) | "GET"]) as $methods
  | all($r[]; test("^[^-]") or IN(gh_api_options[]) or test("^(-XGET|--method=GET)$"))
    and ($methods | length) > 0 and all($methods[]; . == "GET");
def gh_read_only:
  (.[0] // "") as $a | (.[1] // "") as $b
  | if $a == "api" then (.[1:] | gh_api_ok)
    elif ($a == "pr" and ($b | IN("view", "list", "checks", "diff"))) or ($a == "issue" and ($b | IN("view", "list")))
      or ($a == "repo" and $b == "view") then (.[2:] | all(.[]; test("^[^-]") or IN(gh_options[])))
    else false end;
def git_read_only:
  (.[0] // "") as $s | .[1:] as $a
  | if ($s | IN(git_subcommands[])) then ($a | all(.[]; git_option_ok))
    elif $s == "branch" then ($a | length > 0 and .[0] == "--list" and (.[1:] | all(.[]; test("^[^-]"))))
    elif $s == "remote" then $a == ["-v"]
    else false end;
# The words of one program that is read-only, in the closed sense above.
def read_only:
  .[0] as $p | .[1:] as $r
  | if ($p | IN(free_read_programs[])) then true
    elif $p == "find" then ($r | all(.[]; find_option_ok))
    elif $p == "git" then ($r | git_read_only)
    elif $p == "gh" then ($r | gh_read_only)
    else false end;
# The program of a segment of an inert line (`null` when it is opaque or runs behind a wrapper the harness does not strip).
def program:
  chain as $c
  | if ($c | last) == null then null
    elif ($c[:-1] | all(.[]; .[0] | IN(harness_wrappers[]))) then $c[-1]
    else null end;
# The segments of an inert line, as words: the separators and the redirection tokens are standalone tokens of it.
def inert_segments: split(" ") | map(select(IN("2>&1", ">/dev/null", "2>/dev/null", "&>/dev/null") | not))
  | reduce .[] as $t ([[]]; if ($t | IN("|", "||", "&&", ";")) then . + [[]] else .[-1] += [$t] end);
def unsupported_construct: test("[(){}`]") or test("(^|[;&|\n][ \t]*)!") or
  ([splits("\\|\\||&&|\\|&|[;|&\n]")] | map(norm | .[0] // "") | any(. as $w | (keywords + unsplittable) | index($w)));
def parse_rule:
  if . == "Bash" or . == "Bash(*)" then {kind: "all"}
  elif (test("^Bash\\(.*\\)$") | not) then {kind: "unsupported"}
  else (.[5:-1]) as $x
    | if ($x | endswith(":*")) or ($x | endswith(" *")) then ($x[:-2] | norm | join(" ")) as $p
        | if ($p | contains("*")) or ($p == "") then {kind: "unsupported"} else {kind: "prefix", value: $p} end
      elif ($x | contains("*")) then {kind: "unsupported"}
      else {kind: "exact", value: ($x | norm | join(" "))} end
  end;
def lowercase_rule: if has("value") then .value |= ascii_downcase else . end;
# A rule against a view of a segment that runs through `xargs`: the views may be the start of the command (the words that
# `xargs` appends come later), so the words of a view must equal the first words of the rule, and a view as long as the
# rule or longer must also start with the whole rule.
def xmatches($seg): if .kind == "all" then true
  elif (.kind == "exact" or .kind == "prefix") then
    ($seg | split(" ")) as $s | (.value | split(" ")) as $r
    | ([($s | length), ($r | length)] | min) as $n
    | all(range(0; $n); $s[.] == $r[.] or $s[.] == xargs_sentinel) and (.kind == "prefix" or ($s | length) <= ($r | length))
  else false end;
def matches($seg): if .kind == "all" then true
  elif .kind == "exact" then $seg == .value
  elif .kind == "prefix" then .value as $v | ($seg == $v or ($seg | startswith($v + " ")))
  else false end;
.command as $raw
| ($raw | gsub("\\\\\n"; "")) as $joined
| ([$raw, $joined] | unique) as $forms
| ($forms | map(redirections)) as $rforms
| (($rforms | map(segments(views)) | add) + ($rforms | map(dequote | segments(views)) | add)) as $dsegs
| (($rforms | map(segments(xviews)) | add) + ($rforms | map(dequote | segments(xviews)) | add)) as $xsegs
| (.rules.deny | map(parse_rule | lowercase_rule)) as $deny
| (.rules.ask | map(parse_rule | lowercase_rule)) as $ask
| (.rules.allow | map(parse_rule)) as $allow
| (any($forms[]; unsupported_construct) or any(($rforms + ($rforms | map(dequote)))[]; runs_builtin)) as $construct
| (any($rforms[]; opaque_segment)) as $opaque
| ((.rules.file_rules // []) | length > 0) as $files
| ((.rules.unmodelled // false) or (.rules.scope_unknown // false)) as $unmodelled
| ($raw | inert) as $inert
| ($inert and ($construct | not) and ($opaque | not)) as $plain
| (if $plain then ($raw | inert_segments | map(if length == 0 then null else program end)) else [null] end) as $programs
| ($programs | all(.[]; . != null and read_only)) as $reads
| (if $reads then ($programs | map(join(" "))) else [] end) as $program_lines
| if any($deny[]; . as $r | any($dsegs[]; . as $s | $r | matches($s)) or any($xsegs[]; . as $s | $r | xmatches($s))) then "deny"
  elif .rules.unreadable or any(($deny + $ask)[]; .kind == "unsupported") then "ask"
  elif any($ask[]; . as $r | any($dsegs[]; . as $s | $r | matches($s)) or any($xsegs[]; . as $s | $r | xmatches($s))) then "ask"
  elif .mode == "bypassPermissions" then
    (if $files or $unmodelled then "ask" elif (($deny + $ask) | length) == 0 or $plain then "allow" else "ask" end)
  elif (.mode | IN("default", "acceptEdits", "dontAsk")) then
    (if $reads and ($files | not) and ($unmodelled | not) and all($program_lines[]; . as $s | any($allow[]; matches($s))) then "allow"
     else "ask" end)
  else "ask" end'

# The decision for one command: deny, ask, or allow.
decide_command() {
  local command="$1" project="$2" mode="${3:-}" rules
  rules="$(collect_rules "$project")" || rules='{"deny":[],"ask":[],"allow":[],"file_rules":[],"unmodelled":false,"scope_unknown":false,"unreadable":true}'
  jq -rn --arg command "$command" --arg mode "$mode" --argjson rules "$rules" \
    "{command: \$command, mode: \$mode, rules: \$rules} | $DECIDE_JQ"
}

# Sets SCOPE_FILES and SCOPE_UNKNOWN (see `settings_files`) from the project root, its git directories, and the working
# directory `$1` of the session. The hook input names that directory in `cwd`. An empty `$1` stands for an input without `cwd`,
# and the hook then takes the directory it runs in, which is the directory of the session.
resolve_settings_scope() {
  local cwd="$1" common git_dir cwd_top dir main
  SCOPE_FILES=()
  SCOPE_UNKNOWN=false
  common="${PCOMMON:-$COMMON}"
  git_dir="$(git_safe -C "$ROOT" rev-parse --absolute-git-dir 2>/dev/null)" || git_dir=""
  [[ -z "$git_dir" ]] || git_dir="$(physical_dir "$git_dir")"
  if [[ -z "$common" || -z "$git_dir" ]]; then
    SCOPE_UNKNOWN=true
  elif [[ "$git_dir" != "$common" ]]; then
    # A linked worktree: the harness reads `.claude/settings.local.json` from the root of the main checkout.
    if [[ "${common##*/}" == .git ]]; then
      main="${common%/.git}"
      SCOPE_FILES+=("denyonly|$main/.claude/settings.json" "full|$main/.claude/settings.local.json")
    else
      SCOPE_UNKNOWN=true
    fi
  fi
  [[ -n "$cwd" ]] || cwd="$(pwd -P)"
  [[ "$cwd" == /* ]] && cwd="$(physical_dir "$cwd")" || cwd=""
  if [[ -z "$cwd" ]]; then
    SCOPE_UNKNOWN=true
    return 0
  fi
  cwd_top="$(git_safe -C "$cwd" rev-parse --show-toplevel 2>/dev/null)" || cwd_top=""
  [[ -z "$cwd_top" ]] || cwd_top="$(physical_dir "$cwd_top")"
  # The hook allows only for a session whose directory is the project root. The `cwd` of the hook input follows every `cd` of
  # the shell, while the harness reads the project files of the primary working directory, which only `/cd` moves, so in any
  # other directory the two can name different sources. The hook then reads the project files of that directory for their deny
  # and ask rules only, and allows nothing.
  [[ "$cwd" == "$ROOT" && "$cwd_top" == "$ROOT" ]] || SCOPE_UNKNOWN=true
  for dir in "$cwd" "$cwd_top"; do
    [[ -n "$dir" && "$dir" != "$ROOT" ]] || continue
    [[ "$dir" == "$cwd" || "$cwd_top" != "$cwd" ]] || continue
    SCOPE_FILES+=("denyonly|$dir/.claude/settings.json" "denyonly|$dir/.claude/settings.local.json")
  done
}

hook_fail() {
  echo "$GUARD_PREFIX Blocked: $1" >&2
  return 2
}

# The harness supplies the session and agent identities. The confined Bash process cannot write this Git metadata.
hook_state() {
  local input="$1" session agent parent="${PCOMMON:-$COMMON}/ai-olympus"
  BLOCK_SESSION=""
  BLOCK_STATE=""
  session="$(jq -r '.session_id // ""' <<<"$input")" || return 1
  agent="$(jq -r '.agent_id // .agent_type // ""' <<<"$input")" || return 1
  [[ -n "${PCOMMON:-$COMMON}" && ! -L "$parent" ]] || return 1
  [[ "$session" =~ ^[a-zA-Z0-9_-]{1,128}$ ]] || return 0
  BLOCK_SESSION="$parent/agent-guard-$session"
  [[ ! -L "$BLOCK_SESSION" ]] || return 1
  [[ "$agent" =~ ^[a-zA-Z0-9_:-]{1,128}$ ]] || return 0
  BLOCK_STATE="$BLOCK_SESSION/$agent"
  [[ ! -L "$BLOCK_STATE" ]]
}

hook_deny() {
  if [[ -n "${BLOCK_STATE:-}" ]]; then
    (umask 077; mkdir -p -- "$BLOCK_STATE") || { hook_fail 'cannot record the runtime denial'; return $?; }
  fi
  jq -cn --arg reason "$GUARD_PREFIX Blocked: $1" \
    '{hookSpecificOutput: {hookEventName: "PreToolUse", permissionDecision: "deny", permissionDecisionReason: $reason}}' \
    || { hook_fail 'jq could not write the denial'; return $?; }
}

run_hook() {
  local input event agent_type subagent role tool target command project mode decision wrapped policy path cwd
  input="$(cat)"

  if ! have_jq; then
    hook_fail "jq is not installed"
    return $?
  fi
  if ! jq -e 'type == "object"' >/dev/null 2>&1 <<<"$input"; then
    hook_fail "the hook input is not a JSON object"
    return $?
  fi

  event="$(jq -r '.hook_event_name // ""' <<<"$input")" || { hook_fail 'jq could not read the hook input'; return $?; }
  if [[ "$event" == 'SessionEnd' ]]; then
    resolve_project "${CLAUDE_PROJECT_DIR:-}" || return 0
    hook_state "$input" || return 0
    if [[ -n "$BLOCK_SESSION" && -d "$BLOCK_SESSION" ]]; then
      for path in "$BLOCK_SESSION"/*; do
        [[ -d "$path" && ! -L "$path" ]] && rmdir -- "$path"
      done
      rmdir -- "$BLOCK_SESSION"
    fi
    return 0
  fi

  # A failed jq read is never read as "no role": an empty role would leave the call unconfined and print no decision.
  tool="$(jq -r '.tool_name // ""' <<<"$input")" || { hook_fail 'jq could not read the hook input'; return $?; }
  agent_type="$(jq -r '.agent_type // "" | if type == "string" then . else "" end' <<<"$input")" \
    || { hook_fail 'jq could not read the hook input'; return $?; }
  role="$(normalize_role "$agent_type")"
  target=""
  case "$tool" in
    Agent | Task)
      subagent="$(jq -r '.tool_input.subagent_type // ""' <<<"$input")" || { hook_fail 'jq could not read the hook input'; return $?; }
      target="$(normalize_role "$subagent")"
      ;;
  esac
  if ! is_confined_role "$role" && ! is_confined_role "$target"; then
    return 0
  fi
  resolve_project "${CLAUDE_PROJECT_DIR:-}" || { hook_fail 'cannot resolve the project'; return $?; }
  hook_state "$input" || { hook_fail 'cannot resolve the runtime denial state'; return $?; }
  if [[ -n "$BLOCK_STATE" && -e "$BLOCK_STATE" ]]; then
    hook_deny 'the guard already denied an action in this role invocation'
    return $?
  fi
  policy="$(strict_mode)"
  if [[ "$policy" == true ]]; then
    hook_deny "$(inactive_reason claude "$policy")"
    return $?
  fi
  if ! is_confined_role "$role"; then
    return 0
  fi
  case "$tool" in
    Read | Glob | Grep | WebSearch | WebFetch) return 0 ;;
    Agent | Task) [[ "$role" != krang ]] || return 0 ;;
    Bash) ;;
    *) hook_deny 'the tool is unavailable to this read-only role'; return $? ;;
  esac
  if [[ "$tool" != Bash ]]; then
    hook_deny 'delegation is unavailable to this read-only role'
    return $?
  fi

  if ! jq -e '.tool_input.command | type == "string"' >/dev/null 2>&1 <<<"$input"; then
    hook_deny "the Bash input of $role carries no command"
    return $?
  fi

  command="$(printf '%s' "$input" | jq -r '.tool_input.command')" || { hook_fail 'jq could not read the command'; return $?; }
  mode="$(printf '%s' "$input" | jq -r '.permission_mode // "" | if type == "string" then . else "" end')" \
    || { hook_fail 'jq could not read the permission mode'; return $?; }
  # A present `cwd` that is no non-empty string is marked with U+0001, which `resolve_settings_scope` reads as no directory.
  cwd="$(printf '%s' "$input" | jq -r 'if has("cwd") then (.cwd | if type == "string" and length > 0 then . else "\u0001" end) else "" end')" \
    || { hook_fail 'jq could not read the working directory'; return $?; }
  project="$ROOT"
  resolve_settings_scope "$cwd"
  decision="$(decide_command "$command" "$project" "$mode")" || decision="ask"

  if [[ "$decision" == "deny" ]]; then
    hook_deny "a Bash deny rule of the session matches this command of $role"
    return $?
  fi
  case "$decision" in
    allow | ask) ;;
    *) decision="ask" ;;
  esac

  wrapped="/bin/bash $(shell_quote "$SCRIPT_PATH") exec $role --project $(shell_quote "$project") -- $(shell_quote "$command")"
  # Every result carries a `permissionDecision`: a result without one would leave the rewritten command to the harness.
  printf '%s' "$input" | jq -c --arg wrapped "$wrapped" --arg decision "$decision" \
    --arg reason "$GUARD_PREFIX routes this command through the Bash guard for $role" \
    '{hookSpecificOutput: {hookEventName: "PreToolUse", permissionDecision: $decision, permissionDecisionReason: $reason,
      updatedInput: (.tool_input + {command: $wrapped})}}' || hook_fail 'jq could not write the decision'
}

# POSIX single-quote escaping: the value becomes one shell word and no part of it is expanded.
shell_quote() {
  local value="$1" quote="'" escaped="'\\''"
  printf "'%s'" "${value//$quote/$escaped}"
}

# --- the confinement ----------------------------------------------------------------------------------------------

# Escapes a path for a regular expression of a sandbox profile.
regex_escape() {
  # shellcheck disable=SC2016
  printf '%s' "$1" | sed 's/[][\.*^$(){}+?|\\/]/\\&/g'
}

bwrap_base_args() {
  printf '%s\n' --die-with-parent --new-session --unshare-pid
  if bwrap --help 2>&1 | grep -q -- '--disable-userns'; then
    printf '%s\n' --unshare-user --disable-userns
  fi
  printf '%s\n' --ro-bind / / --dev /dev --proc /proc
}

# Prints the reason the confinement cannot be applied on this host, or nothing when it can.
confinement_unavailable_reason() {
  local -a base=()
  case "$(uname -s 2>/dev/null)" in
  Darwin)
    [[ -x /usr/bin/sandbox-exec ]] || { printf 'sandbox-exec is not available'; return 0; }
    # A profile without a rule is accepted even inside a sandbox, so the trial carries one deny rule like the real one.
    /usr/bin/sandbox-exec -p "(version 1)(allow default)(deny file-write* (literal \"$NONE\"))" \
      /usr/bin/true >/dev/null 2>&1 \
      || printf 'sandbox-exec cannot apply a profile here (already inside a sandbox)'
    ;;
  Linux)
    command -v bwrap >/dev/null 2>&1 || { printf 'bwrap is not installed'; return 0; }
    mapfile -t base < <(bwrap_base_args)
    bwrap "${base[@]}" -- /bin/true >/dev/null 2>&1 \
      || printf 'bwrap cannot create a sandbox here (no unprivileged user namespaces, or already inside one)'
    ;;
  *) printf 'no supported sandbox on this operating system' ;;
  esac
}

within() {
  [[ "$1" == "$2" || "$1" == "$2/"* ]]
}

# Prints one `<tree> <empty tree>` pair per distinct tree at the tip of a ref. Exit 1 when no ref holds a tree, 2 when git
# cannot answer.
ref_tree_pairs() {
  local trees pairs empty ref
  trees="$(git_safe -C "$ROOT" for-each-ref --format='%(objectname)')" || return 2
  [[ -n "$trees" ]] || return 1
  empty="$(git_safe hash-object -t tree --stdin </dev/null)" || return 2
  trees="$(while IFS= read -r ref; do printf '%s^{tree}\n' "$ref"; done <<<"$trees" | git_safe -C "$ROOT" cat-file --batch-check='%(objectname) %(objecttype)' 2>/dev/null)" || return 2
  pairs="$(sed -n "s|^\([0-9a-f]*\) tree\$|$empty \1|p" <<<"$trees" | sort -u)"
  [[ -n "$pairs" ]] || return 1
  printf '%s\n' "$pairs"
}

# Succeeds when the tree of any ref of the project holds an entry at or below the given path, compared without case. A
# confined role may write the run directories, so a tracked path below one of them could turn a directory the role
# builds into a repository that an unconfined git reads. The refs hold a pull-request head before a checkout puts it in
# the working tree, and a case-insensitive filesystem makes `.Claude/run` the same directory as `.claude/run`. Also
# succeeds when git cannot answer.
ref_tracks_path() {
  local pairs trees
  pairs="$(ref_tree_pairs)"
  case $? in 0) ;; 1) return 1 ;; *) return 0 ;; esac
  trees="$(git_safe -C "$ROOT" diff-tree --stdin -r --raw -- ":(icase)$1" <<<"$pairs")" || return 0
  grep -q '^:' <<<"$trees"
}

# Reads paths, one per line, and succeeds when the first two components of one of them name the same file as the
# project path given as the argument. The filesystem decides, so a name that a case-insensitive or a normalizing
# filesystem maps onto that path (HFS+ ignores the code points U+200C to U+200F, U+202A to U+202E, U+206A to U+206F,
# and U+FEFF) is the same file, and the same name on APFS or on a case-sensitive filesystem is not.
paths_alias_of() {
  local prefix
  while IFS= read -r prefix; do
    [[ "$ROOT/$prefix" -ef "$ROOT/$1" ]] && return 0
  done < <(LC_ALL=C sed -n 's|^\([^/][^/]*/[^/][^/]*\)\(/.*\)\{0,1\}$|\1|p' | LC_ALL=C sort -u)
  return 1
}

# Succeeds when the index tracks a path at or below a name that the filesystem treats as the given project path, or
# when git cannot answer.
index_tracks_alias() {
  local listing
  listing="$(git_safe -C "$ROOT" ls-files -z | tr '\0' '\n')" || return 0
  paths_alias_of "$1" <<<"$listing"
}

# Succeeds when the tree of any ref holds a path at or below a name that the filesystem treats as the given project path
# (`.claude/run` or `.codex/run`), or when git cannot answer. It reads the top-level names of each tree first, and the
# entries below only for a name that is the same file as the first component of the path.
ref_tracks_alias() {
  local config_dir="${1%%/*}" pairs names name listing
  pairs="$(ref_tree_pairs)"
  case $? in 0) ;; 1) return 1 ;; *) return 0 ;; esac
  names="$(git_safe -C "$ROOT" diff-tree --stdin --no-commit-id --name-only -z <<<"$pairs" | tr '\0' '\n' | LC_ALL=C sort -u)" || return 0
  while IFS= read -r name; do
    [[ -n "$name" && "$ROOT/$name" -ef "$ROOT/$config_dir" ]] || continue
    listing="$(git_safe -C "$ROOT" diff-tree --stdin -r --no-commit-id --name-only -z -- ":(literal)$name" <<<"$pairs" | tr '\0' '\n')" || return 0
    paths_alias_of "$1" <<<"$listing" && return 0
  done <<<"$names"
  return 1
}

# Exceptions may not intersect Git metadata or any registered worktree. The three named project
# scratch directories may be inside ROOT itself, but cannot be checked-out content or symlink aliases.
safe_writable_dir() {
  local dir="$1" entry worktree listing
  [[ "$(physical_dir "$dir")" == "$dir" ]] || return 1
  for entry in "$COMMON" "$PCOMMON"; do
    [[ -n "$entry" ]] || continue
    if within "$dir" "$entry" || within "$entry" "$dir"; then return 1; fi
  done

  listing="$(git_safe -C "$ROOT" worktree list --porcelain)" || return 1
  while IFS= read -r entry; do
    [[ "$entry" == 'worktree '* ]] || continue
    worktree="${entry#worktree }"
    [[ "$worktree" == /* ]] || return 1
    if within "$worktree" "$dir" || { [[ "$worktree" != "$ROOT" ]] && within "$dir" "$worktree"; }; then
      return 1
    fi
  done <<<"$listing"
  case "$dir" in
    "$ROOT/.claude/run" | "$ROOT/.codex/run" | "$ROOT/storage/logs")
      if [[ "$dir" == "$ROOT/storage/logs" ]]; then
        listing="$(git_safe -C "$ROOT" ls-files -- "${dir#"$ROOT/"}")" || return 1
      else
        listing="$(git_safe -C "$ROOT" ls-files -- ":(icase)${dir#"$ROOT/"}")" || return 1
        ! ref_tracks_path "${dir#"$ROOT/"}" || return 1
        ! index_tracks_alias "${dir#"$ROOT/"}" || return 1
        ! ref_tracks_alias "${dir#"$ROOT/"}" || return 1
      fi
      if [[ "$dir" == "$ROOT/storage/logs" && "$listing" == 'storage/logs/.gitignore' ]]; then
        [[ -f "$dir/.gitignore" && ! -L "$dir/.gitignore" ]] || return 1
        LOGS_IGNORE="$dir/.gitignore"
      elif [[ -n "$listing" ]]; then
        return 1
      fi
      ;;
    *)
      for entry in "$ROOT" "$TOP" "$CWD_ROOT"; do
        if within "$dir" "$entry" || within "$entry" "$dir"; then return 1; fi
      done
      if [[ -n "$HOME_DIR" ]]; then
        for entry in "$HOME_DIR" "$HOME_DIR/.claude" "$HOME_DIR/.codex"; do
          within "$entry" "$dir" && return 1
        done
        within "$dir" "$HOME_DIR/.claude" && return 1
        within "$dir" "$HOME_DIR/.codex" && return 1
      fi
      ;;
  esac
  # Existing hard links could alias an inode across a read-only Linux bind mount.
  listing="$(find "$dir" -type f -links +1 -print -quit)" || return 1
  [[ -z "$listing" ]]
}

resolve_writable() {
  local role="$1" dir
  TMP_SYS="$(physical_dir /tmp)" || TMP_SYS=""
  HOME_DIR=""
  [[ -n "${HOME:-}" && "$HOME" == /* && "$HOME" != "/" ]] && HOME_DIR="$(physical_dir "$HOME")"
  LOCK_DIR=""
  if [[ -n "${AI_OLYMPUS_LOCK_DIR:-}" && "$AI_OLYMPUS_LOCK_DIR" == /* ]]; then
    LOCK_DIR="$AI_OLYMPUS_LOCK_DIR"
  elif [[ -n "${XDG_CACHE_HOME:-}" && "$XDG_CACHE_HOME" == /* ]]; then
    LOCK_DIR="$XDG_CACHE_HOME/ai-olympus"
  elif [[ -n "$HOME_DIR" ]]; then
    LOCK_DIR="$HOME_DIR/.cache/ai-olympus"
  fi
  if [[ -n "$LOCK_DIR" && ( -e "$LOCK_DIR" || -L "$LOCK_DIR" ) ]]; then
    safe_writable_dir "$LOCK_DIR" || return 1
  else
    LOCK_DIR=""
  fi
  RUN_CLAUDE="" RUN_CODEX="" LOGS="" LOGS_IGNORE=""
  for dir in "$ROOT/.claude/run" "$ROOT/.codex/run"; do
    [[ -e "$dir" || -L "$dir" ]] || continue
    safe_writable_dir "$dir" || return 1
    case "$dir" in */.claude/run) RUN_CLAUDE="$dir" ;; *) RUN_CODEX="$dir" ;; esac
  done
  if [[ "$role" == casey && ( -e "$ROOT/storage/logs" || -L "$ROOT/storage/logs" ) ]]; then
    safe_writable_dir "$ROOT/storage/logs" || return 1
    LOGS="$ROOT/storage/logs"
  fi
  return 0
}

macos_profile() {
  local role="$1" profile
  profile='(version 1)(allow default)(deny file-write*)'
  profile+='(allow file-write* (literal "/dev/null") (literal "/dev/zero") (literal "/dev/tty") (literal "/dev/dtracehelper")'
  profile+=' (regex "^/dev/ttys[0-9]+$") (regex "^/dev/fd/[0-9]+$"))'
  profile+='(allow file-write* (subpath (param "PRIVATE_TMP")) (subpath (param "LOCK_DIR")))'
  profile+='(allow file-write-data (literal (param "TMP_SYS")))(allow file-write-create file-write-unlink (regex (param "HEREDOC_RE")))'
  profile+='(deny file-write* (subpath (param "ROOT")) (subpath (param "TOP")) (subpath (param "CWD_ROOT"))'
  profile+=' (subpath (param "COMMON")) (subpath (param "PCOMMON")))'
  profile+='(deny file-write* (subpath (param "HOME_CLAUDE")) (subpath (param "HOME_CODEX")))'
  profile+='(allow file-write* (subpath (param "RUN_CLAUDE")) (subpath (param "RUN_CODEX")))'
  [[ "$role" == "casey" ]] && profile+='(allow file-write* (subpath (param "LOGS")))'
  profile+='(deny file-write* (literal (param "LOGS_IGNORE")))'
  profile+='(deny file-write-create (vnode-type SYMLINK))'
  printf '%s' "$profile"
}

run_macos() {
  local role="$1" command="$2"
  /usr/bin/sandbox-exec \
    -D ROOT="$ROOT" -D TOP="$TOP" -D CWD_ROOT="$CWD_ROOT" \
    -D COMMON="${COMMON:-$NONE}" -D PCOMMON="${PCOMMON:-$NONE}" \
    -D PRIVATE_TMP="$PRIVATE_TMP" -D LOCK_DIR="${LOCK_DIR:-$NONE}" -D TMP_SYS="${TMP_SYS:-$NONE}" \
    -D HEREDOC_RE="^$(regex_escape "${TMP_SYS:-$NONE}")/sh-thd[^/]*\$" \
    -D HOME_CLAUDE="${HOME_DIR:-$NONE}/.claude" -D HOME_CODEX="${HOME_DIR:-$NONE}/.codex" \
    -D RUN_CLAUDE="${RUN_CLAUDE:-$NONE}" -D RUN_CODEX="${RUN_CODEX:-$NONE}" \
    -D LOGS="${LOGS:-$NONE}" -D LOGS_IGNORE="${LOGS_IGNORE:-$NONE}" \
    -p "$(macos_profile "$role")" /usr/bin/env PATH="$ORIGINAL_PATH" TMPDIR="$PRIVATE_TMP" /bin/bash -c "$command"
}

run_linux() {
  local command="$1" dir
  local -a args=()
  mapfile -t args < <(bwrap_base_args)
  args+=(--bind "$PRIVATE_TMP" "$PRIVATE_TMP")
  [[ -n "$LOCK_DIR" && -d "$LOCK_DIR" ]] && args+=(--bind "$LOCK_DIR" "$LOCK_DIR")
  for dir in "$ROOT" "$TOP" "$CWD_ROOT" "$COMMON" "$PCOMMON"; do
    [[ -n "$dir" && -d "$dir" ]] && args+=(--ro-bind "$dir" "$dir")
  done
  for dir in "$RUN_CLAUDE" "$RUN_CODEX" "$LOGS"; do
    [[ -z "$dir" ]] || args+=(--bind "$dir" "$dir")
  done
  [[ -z "$LOGS_IGNORE" ]] || args+=(--ro-bind "$LOGS_IGNORE" "$LOGS_IGNORE")
  bwrap "${args[@]}" -- /usr/bin/env PATH="$ORIGINAL_PATH" TMPDIR="$PRIVATE_TMP" /bin/bash -c "$command"
}

run_exec() {
  local role="${1:-}" project="" command reason status policy
  shift || true
  if [[ "${1:-}" == "--project" ]]; then
    project="${2:-}"
    shift 2 || { usage; return 64; }
  fi
  [[ $# -eq 2 && "$1" == "--" ]] || { usage; return 64; }
  command="$2"
  role="$(normalize_role "$role")"
  is_confined_role "$role" || { echo "$PROG: not a confined role: $role" >&2; return 64; }
  resolve_project "$project" || { echo "$GUARD_PREFIX Blocked: cannot resolve the project" >&2; return 5; }
  policy="$(strict_mode)"
  if [[ "$policy" == true ]]; then
    echo "$GUARD_PREFIX Blocked: $(inactive_reason claude "$policy")" >&2
    return 5
  fi

  resolve_writable "$role" || { echo "$GUARD_PREFIX Blocked: unsafe writable directory" >&2; return 5; }
  reason="$(confinement_unavailable_reason)"
  if [[ -n "$reason" ]]; then
    if [[ "$policy" != false ]]; then
      echo "$GUARD_PREFIX Blocked: $(inactive_reason claude "$policy")" >&2
      return 5
    fi
    echo "$GUARD_PREFIX protection inactive ($reason)" >&2
    /usr/bin/env PATH="$ORIGINAL_PATH" /bin/bash -c "$command"
    return $?
  fi

  PRIVATE_TMP="$(mktemp -d "${TMP_SYS:-/tmp}/ai-olympus-guard-$role.XXXXXXXX" 2>/dev/null)" && PRIVATE_TMP="$(physical_dir "$PRIVATE_TMP")"
  if [[ -z "$PRIVATE_TMP" ]]; then
    echo "$GUARD_PREFIX cannot create the private temporary directory of $role" >&2
    return 70
  fi
  # shellcheck disable=SC2064
  trap 'rm -rf -- "$PRIVATE_TMP"' EXIT
  safe_writable_dir "$PRIVATE_TMP" || { echo "$GUARD_PREFIX Blocked: unsafe private temporary directory" >&2; return 5; }
  if [[ "$(uname -s)" == "Darwin" ]]; then
    run_macos "$role" "$command"
  else
    run_linux "$command"
  fi
  status=$?
  if [[ "$status" -ne 0 ]]; then
    echo "$GUARD_PREFIX confined Bash command exited with status $status" >&2
  fi
  return "$status"
}

# --- review head ------------------------------------------------------------------------------------------------

check_review_entries() {
  local entry mode path lower first tab=$'\t'
  while IFS= read -r -d '' entry; do
    mode="${entry%% *}"
    [[ "$mode" == "120000" || "$mode" == "160000" ]] || continue
    path="${entry#*"$tab"}"
    lower="$(printf '%s' "$path" | tr '[:upper:]' '[:lower:]')"
    first="${path%%/*}"
    if [[ "$lower" == ".claude" || "$lower" == ".codex" || "$lower" == .claude/* || "$lower" == .codex/* \
      || "$ROOT/$first" -ef "$ROOT/.claude" || "$ROOT/$first" -ef "$ROOT/.codex" ]]; then
      printf 'review-head=refused reason=link-below-agent-config path=%q\n' "$path"
      return 3
    fi
  done
}

run_review_head() {
  local commit="${1:-}" status
  [[ $# -eq 1 && "$commit" =~ ^[0-9a-f]{7,64}$ ]] || { usage; return 64; }
  git_safe rev-parse --verify --quiet "$commit^{commit}" >/dev/null || { echo "$PROG: not a commit: $commit" >&2; return 64; }
  resolve_project || { echo 'review-head=refused reason=unreadable-tree'; return 3; }
  git_safe ls-tree -r -z --full-tree "$commit" | check_review_entries
  status=$?
  case "$status" in
    0) ;;
    3) return 3 ;;
    *) echo 'review-head=refused reason=unreadable-tree'; return 3 ;;
  esac
  echo 'review-head=ok'
  return 0
}

# --- probe and verify ---------------------------------------------------------------------------------------------

inactive_reason() {
  if [[ "$2" == unknown ]]; then
    printf 'trusted-policy-unavailable'
    return 0
  fi
  case "$1" in
    claude) printf 'claude-full-tool-isolation-unverified' ;;
    codex) printf 'codex-session-isolation-unverified' ;;
    *) printf 'host-isolation-unverified' ;;
  esac
}

report_inactive() {
  local platform="$1" project="${2:-}" policy=unknown reason blocked=false
  if resolve_project "$project"; then
    policy="$(strict_mode)"
  fi
  reason="$(inactive_reason "$platform" "$policy")"
  [[ "$policy" != true ]] || blocked=true
  printf 'protection=inactive reason=%s strict=%s blocked=%s\n' "$reason" "$policy" "$blocked"
  [[ "$blocked" == false ]] || return 5
}

run_preflight() {
  local platform="${1:-}" role="${2:-}" project=""
  case "$platform" in claude | codex) ;; *) usage; return 64 ;; esac
  case "$#" in
    2) ;;
    4) [[ "$3" == --project && -n "$4" ]] || { usage; return 64; }; project="$4" ;;
    *) usage; return 64 ;;
  esac
  is_confined_role "$(normalize_role "$role")" || return 0
  report_inactive "$platform" "$project"
}

sha256_of() {
  if command -v sha256sum >/dev/null 2>&1; then
    sha256sum "$1" | cut -d' ' -f1
  else
    shasum -a 256 "$1" | cut -d' ' -f1
  fi
}

verify_copies() {
  local common="$1" directory="$2" installed reference recorded actual
  case "$directory" in .claude/command-support/_shared | .codex/commands/_shared) ;; *) return 1 ;; esac
  reference="$common/ai-olympus/installed-copies.sha256"
  [[ -n "$common" && -f "$reference" && ! -L "$reference" && ! -L "${reference%/*}" ]] || return 1
  [[ "$(physical_dir "$ROOT/$directory")" == "$ROOT/$directory" ]] || return 1
  for installed in "$directory/agent-guard.sh" "$directory/read-manifest.sh"; do
    [[ -f "$ROOT/$installed" && ! -L "$ROOT/$installed" ]] || return 1
    recorded="$(awk -v path="$installed" 'substr($0, 67) == path && substr($0, 65, 2) == "  " {
      count++; hash = substr($0, 1, 64)
    } END { if (count == 1) print hash }' "$reference")"
    actual="$(sha256_of "$ROOT/$installed")" || return 1
    [[ -n "$recorded" && "$recorded" == "$actual" ]] || return 1
  done
}

run_verify() {
  local settings
  resolve_project || { echo 'agent-guard=refused reason=not-a-git-checkout'; return 3; }
  if ! verify_copies "$COMMON" '.claude/command-support/_shared'; then
    echo 'agent-guard=refused reason=unverified-installed-copies'
    return 3
  fi
  settings="$ROOT/.claude/settings.local.json"
  if [[ -L "$settings" || ! -f "$settings" ]] || ! jq -e \
    --arg command '"$CLAUDE_PROJECT_DIR"/.claude/command-support/_shared/agent-guard.sh hook' '
    .disableAllHooks != true and (
      [.hooks | to_entries[] | .key as $event
        | .value[] as $group | $group.hooks[]
        | select(.command? | strings | endswith("/.claude/command-support/_shared/agent-guard.sh hook"))
        | {event: $event, matcher: $group.matcher, handler: .}]
      | sort_by(.event) == (["PreToolUse", "SessionEnd"] | map({event: ., matcher: "*", handler: {
          type: "command", command: $command, timeout: 10, onFailure: "block"
        }}))
    )' "$settings" >/dev/null 2>&1; then
    echo 'agent-guard=refused reason=unverified-hook-settings'
    return 3
  fi
  echo 'agent-guard=verified'
}

# --- self-test ----------------------------------------------------------------------------------------------------

self_test() {
  local failures=0 tmp repo out expected
  tmp="$(mktemp -d)" || return 4
  tmp="$(physical_dir "$tmp")" || return 4
  # shellcheck disable=SC2064
  trap "rm -rf -- $(shell_quote "$tmp")" EXIT
  repo="$tmp/repo"
  # The decisions read the user settings file, so the self-test points it at an empty directory of its own.
  HOME="$tmp/home"
  unset CLAUDE_CONFIG_DIR
  MANAGED_SETTINGS_DIRS=("$tmp/managed")
  mkdir -p "$repo/.claude/run" "$tmp/trusted" "$HOME" || return 4
  cp -- "$SCRIPT_PATH" "$SCRIPT_DIR/read-manifest.sh" "$tmp/trusted/" || return 4
  SCRIPT_DIR="$tmp/trusted"
  SCRIPT_PATH="$SCRIPT_DIR/$PROG"
  git_safe -C "$repo" init -q || return 4
  git_safe -C "$repo" -c user.name='Guard Test' -c user.email=guard@example.test commit -qm fixture --allow-empty || return 4
  git_safe -C "$repo" update-ref refs/remotes/origin/main HEAD || return 4
  git_safe -C "$repo" symbolic-ref refs/remotes/origin/HEAD refs/remotes/origin/main || return 4

  check() {
    local label="$1"
    shift
    if "$@"; then
      printf 'ok    %s\n' "$label"
    else
      printf 'FAIL  %s\n' "$label" >&2
      failures=$((failures + 1))
    fi
  }

  hook_input() {
    jq -cn --arg agent "$1" --arg command "$2" --arg mode "${3:-default}" --arg cwd "$repo" \
      '{tool_name: "Bash", agent_type: $agent, permission_mode: $mode, cwd: $cwd, tool_input: {command: $command, description: "d", timeout: 5000}}'
  }

  out="$(hook_input leonardo "echo it's" | (CLAUDE_PROJECT_DIR="$repo" HOME="$tmp" run_hook))"
  check 'a confined role gets the command wrapped in exec' \
    test "$(printf '%s' "$out" | jq -r '.hookSpecificOutput.updatedInput.command')" \
    == "/bin/bash '$SCRIPT_PATH' exec leonardo --project '$repo' -- 'echo it'\\''s'"
  check 'a command in default mode that no allow rule covers gets ask from the hook' \
    test "$(printf '%s' "$out" | jq -r '.hookSpecificOutput.permissionDecision')" == ask
  check 'a command in bypassPermissions gets allow while no deny and no ask rule exists' \
    test "$(hook_input leonardo 'git status' bypassPermissions | (CLAUDE_PROJECT_DIR="$repo" HOME="$tmp" run_hook) \
      | jq -r '.hookSpecificOutput.permissionDecision')" == allow
  check 'the wrapped input keeps every other field' \
    test "$(printf '%s' "$out" | jq -c '.hookSpecificOutput.updatedInput | del(.command)')" == '{"description":"d","timeout":5000}'
  check 'a plugin-qualified role is confined too' \
    test -n "$(hook_input 'pkg:splinter' 'ls' | (CLAUDE_PROJECT_DIR="$repo" HOME="$tmp" run_hook))"
  check 'a writing role is not wrapped' \
    test -z "$(hook_input donatello 'ls' | (CLAUDE_PROJECT_DIR="$repo" HOME="$tmp" run_hook))"
  check 'the main session is not wrapped' \
    test -z "$(hook_input '' 'ls' | (CLAUDE_PROJECT_DIR="$repo" HOME="$tmp" run_hook))"

  check 'the quoted command is the original command' \
    test "$(sh -c "printf '%s' $(shell_quote "a'b \$HOME \"c\"")")" == "a'b \$HOME \"c\""

  # A jq call that fails is never read as "no role" or "no decision": the hook prints a decision, or it exits 2 and the harness
  # blocks the call. Each jq call of the hook fails once in turn, through `main` (which turns every other status into 2), for a
  # confined role, in a read-only and a bypass call, on the path of an allowed command and on the path of a denial.
  mkdir -p "$tmp/jqstub"
  printf '#!/bin/sh\nexit 0\n' >"$tmp/jqstub/jq"
  chmod +x "$tmp/jqstub/jq"
  hook_with_failing_jq() {
    local input
    input="$(hook_input leonardo "$3" "$2")"
    (
      cd "$tmp/jqstub" || exit 9
      printf 0 >"$tmp/jqcount"
      FAIL_JQ_CALL="$1"
      # shellcheck disable=SC2329
      jq() {
        local n
        n=$(($(cat "$tmp/jqcount") + 1))
        printf '%s' "$n" >"$tmp/jqcount"
        [[ "$n" == "$FAIL_JQ_CALL" ]] && return 5
        command jq "$@"
      }
      printf '%s' "$input" | CLAUDE_PROJECT_DIR="$repo" main hook 2>/dev/null
      printf '\nexit=%s' "$?"
    )
  }
  local mode_name jq_call jq_calls path_name path_command
  for path_name in allowed denied; do
    rm -f "$repo/.claude/settings.json"
    path_command='git status'
    if [[ "$path_name" == denied ]]; then
      printf '{"permissions":{"deny":["Bash(curl:*)"]}}' >"$repo/.claude/settings.json"
      path_command='curl x'
    fi
    for mode_name in default bypassPermissions; do
      hook_with_failing_jq 0 "$mode_name" "$path_command" >/dev/null
      jq_calls="$(cat "$tmp/jqcount")"
      check "the hook makes jq calls that the failure test can reach ($path_name, $mode_name)" test "$jq_calls" -gt 5
      for jq_call in $(seq 1 "$jq_calls"); do
        out="$(hook_with_failing_jq "$jq_call" "$mode_name" "$path_command")"
        check "a failing jq call number $jq_call never leaves the hook with no decision and a status other than 2 ($path_name, $mode_name)" \
          test "$([[ "$out" == *'"hookSpecificOutput"'* || "$out" == *'exit=2' ]] && echo closed)" == closed
      done
    done
  done
  rm -f "$repo/.claude/settings.json"

  # The commands that one jq run decides: each plain read with one special character inserted at every position. The
  # decision of the whole program must never be allow for any of them (the line is no longer inert).
  mutated_allows() {
    local rules mode out='' program
    # shellcheck disable=SC2016
    program='["git status", "echo a ; curl x", "cat a && grep b", "git status 2>&1"] as $bases
      | ["~", "!", "^", "\\", "\"", ([39] | implode), "$", "(", ")", "{", "}", "[", "]", "*", "?", "<", ">", "&", "|", ";", "#", "`", "\n", "\t", "\u0001"] as $chars
      | [$bases[] | . as $b | range(0; ($b | length) + 1) as $i | $chars[] as $c | $b[:$i] + $c + $b[$i:]] | unique
      | map(. as $cmd | {command: $cmd, mode: $mode, rules: $rules} | '
    rules="$(collect_rules "$1")"
    for mode in default bypassPermissions; do
      out="$out$(jq -cn --arg mode "$mode" --argjson rules "$rules" "$program $DECIDE_JQ | select(. == \"allow\") | \$cmd)" )"
    done
    jq -cs 'add // [] | unique' <<<"$out"
  }

  mkdir -p "$tmp/.claude"
  printf '{"permissions":{"deny":["Bash(curl:*)"],"ask":["Bash(gh pr merge *)"],"allow":["Bash(git status:*)","Bash(ls)"]}}' \
    >"$tmp/.claude/settings.json"
  check 'a deny rule denies the original command' \
    test "$(decide_command 'cd x && timeout 5 curl https://example.test' "$tmp")" == deny
  # shellcheck disable=SC2016
  check 'a deny rule denies inside a subshell' test "$(decide_command 'echo $(curl https://example.test)' "$tmp")" == deny
  check 'an ask rule never allows' test "$(decide_command 'gh pr merge 1' "$tmp")" == ask
  check 'a command no rule matches gets ask in default mode' test "$(decide_command 'curlish --version' "$tmp")" == ask
  for mode in default acceptEdits dontAsk plan auto unknown ''; do
    for command in 'git status --short && ls' 'git status' 'ls'; do
      case "$mode" in
        default | acceptEdits | dontAsk) expected=allow ;;
        *) expected=ask ;;
      esac
      check "a read-only line that an allow rule covers gets allow in the three modes that allow it, and ask in any other, plan included: $command (${mode:-no mode})" \
        test "$(decide_command "$command" "$tmp" "$mode")" == "$expected"
    done
    for command in 'git status; rm -rf x' '(git status)' 'GIT_PAGER=x git status' 'git status && cat x' 'git status && rm x'; do
      check "a line that is not read-only, or that an allow rule does not cover, gets ask: $command (${mode:-no mode})" \
        test "$(decide_command "$command" "$tmp" "$mode")" == ask
    done
  done
  check 'bypassPermissions allows' test "$(decide_command 'curlish x' "$tmp" bypassPermissions)" == allow
  check 'bypassPermissions keeps the deny rule' test "$(decide_command 'curl x' "$tmp" bypassPermissions)" == deny
  check 'a deny rule matches behind a bare xargs' test "$(decide_command 'echo u | xargs curl' "$tmp" bypassPermissions)" == deny
  check 'a deny rule matches a quoted command name' test "$(decide_command '"curl" x' "$tmp" bypassPermissions)" == deny
  check 'a deny rule matches across a line continuation' test "$(decide_command $'cu\\\nrl x' "$tmp" bypassPermissions)" == deny
  for mode in default bypassPermissions; do
    check "a deny rule matches behind an escaped backslash before a newline ($mode)" \
      test "$(decide_command $'git status \\\\\ncurl evil' "$tmp" "$mode")" == deny
    check "a deny rule matches behind a comment that ends in a backslash ($mode)" \
      test "$(decide_command $'ls # \\\ncurl evil' "$tmp" "$mode")" == deny
  done
  for mode in default bypassPermissions; do
    check "a deny rule matches behind a leading redirection ($mode)" \
      test "$(decide_command '>/dev/null curl evil' "$tmp" "$mode")" == deny
    check "a deny rule matches behind a leading redirection with its own operand ($mode)" \
      test "$(decide_command '2> /dev/null curl evil' "$tmp" "$mode")" == deny
    check "a deny rule matches behind a leading input redirection ($mode)" \
      test "$(decide_command '</dev/null curl evil' "$tmp" "$mode")" == deny
    check "a deny rule matches behind a leading descriptor duplication ($mode)" \
      test "$(decide_command '2>&1 curl evil' "$tmp" "$mode")" == deny
    check "an ask rule matches behind a leading redirection ($mode)" \
      test "$(decide_command '>x gh pr merge 1' "$tmp" "$mode")" == ask
    check "a command that runs eval is never allowed ($mode)" \
      test "$(decide_command 'eval curl evil' "$tmp" "$mode")" == ask
  done
  for command in '>"a b" curl evil' "> 'a b' curl evil" '>a\ b curl evil' '2>"/tmp/a b" curl evil' 'A="x y" curl evil' \
    'env "A=x y" curl evil' "A='x y' gh pr merge 1" 'A="x y" eval curl' 'echo hi; >"a b" gh pr merge 1'; do
    for mode in default bypassPermissions; do
      check "a quote or backslash in a leading assignment or redirection never gets allow: $command ($mode)" \
        test "$(decide_command "$command" "$tmp" "$mode")" == ask
    done
  done
  for command in 'env -P /usr/bin curl evil' 'env -L x curl evil' 'env -U nobody curl evil' 'env -Scurl evil' \
    'echo evil | xargs -J % curl %' 'echo evil | xargs -R 1 curl evil' 'echo evil | xargs -S 255 curl evil' \
    'echo evil | xargs --max-args 1 curl' 'nice --adjustment 5 curl evil' 'stdbuf --output L curl evil' \
    'exec -la x curl evil' 'A+="x y" curl evil' 'A+=x eval curl evil'; do
    for mode in default bypassPermissions; do
      check "a command name behind an option the grammar does not list never gets allow: $command ($mode)" \
        test "$(decide_command "$command" "$tmp" "$mode")" == ask
    done
  done
  check 'an ask rule matches behind an assignment whose value holds no special character' \
    test "$(decide_command 'A+=x gh pr merge 1' "$tmp" default)" == ask
  for command in 'A+=x curl evil' 'A[0]=x curl evil' 'nohup -- curl evil' 'echo ok; A+=x curl evil'; do
    for mode in default bypassPermissions; do
      check "a deny rule matches behind an assignment form or a double dash: $command ($mode)" \
        test "$(decide_command "$command" "$tmp" "$mode")" == deny
    done
  done
  for command in 'nice </dev/null -n 5 curl evil' 'env </dev/null -i curl evil' 'command </dev/null -p curl evil' \
    'stdbuf </dev/null -oL curl evil' 'exec </dev/null -a x curl evil' 'env 2>/dev/null -u X curl evil' 'nice >/dev/null -n 5 curl evil' \
    'echo ok; nice </dev/null -n 5 curl evil' 'curl>/dev/null evil' 'curl</dev/null evil' 'curl>"x" evil' 'nohup>/dev/null curl evil' \
    'nice -n >x 5 curl evil' 'nice 2>&1 -n 5 curl evil' 'timeout >x 5 curl evil' 'echo u | xargs >x -n 1 curl'; do
    for mode in default bypassPermissions; do
      check "a deny rule matches behind a redirection that the shell removes: $command ($mode)" \
        test "$(decide_command "$command" "$tmp" "$mode")" == deny
    done
  done
  for command in 'nice </dev/null -n 5 gh pr merge 1' 'gh pr merge>/dev/null 1' 'gh pr>/dev/null merge 1' 'env 2>/dev/null -u X gh pr merge 1'; do
    for mode in default bypassPermissions; do
      check "an ask rule matches behind a redirection that the shell removes: $command ($mode)" \
        test "$(decide_command "$command" "$tmp" "$mode")" == ask
    done
  done
  for command in 'env foo.bar=1 curl evil' 'nice >"a b" -n 5 curl evil' 'alias c=curl' 'hash -p /usr/bin/curl c' 'shopt -s expand_aliases' \
    'trap "curl evil" EXIT' 'echo curl | xargs' 'echo curl | xargs -0 -n 1' 'echo curl | xargs env' \
    'echo curl | xargs -I R R evil' 'echo curl | xargs -I % nice % evil'; do
    for mode in default bypassPermissions; do
      check "a command the grammar cannot identify or that runs eval-like input never gets allow: $command ($mode)" \
        test "$(decide_command "$command" "$tmp" "$mode")" == ask
    done
  done
  # An inert line is one positive character class plus single spaces, with the separators and the redirections only as
  # the exact standalone tokens. Every plain read command of a confined role keeps `allow` in bypassPermissions.
  for command in 'git status' 'git log --oneline -5' 'git diff origin/master...HEAD --stat' 'gh pr view 707 --json headRefOid' \
    'ls -la' 'grep -rn foo src' 'git status 2>&1' 'git status >/dev/null' 'git status 2>/dev/null' 'git status &>/dev/null' \
    'env 2>/dev/null -i git status' 'git status ;' 'cat a | grep b' 'git status && git log' '>/dev/null nice -n 5 git status' 'nohup -- git status' 'timeout -s KILL 5 git status' \
    'nice -n 5 git status' 'env -i FOO=1 git status' 'echo u | xargs -n 1 git status' 'exec -a x git status'; do
    check "an inert command keeps allow in bypassPermissions: $command" \
      test "$(decide_command "$command" "$tmp" bypassPermissions)" == allow
  done
  # shellcheck disable=SC2016
  for command in 'git>/dev/null status' 'git status>/dev/null' 'nice </dev/null -n 5 git status' \
    'A+=x B[0]=y git status' 'git status >"/dev/null"' 'git commit -m "$MSG"' 'gh pr view *.md' 'git status &>>/dev/null' \
    'git status >| /dev/null' 'git status 0<&0' 'git status <<<x' ' git status' 'git  status' $'git status\t' 'git status ~'; do
    check "a command that is not inert never gets allow in bypassPermissions while a rule exists: $command" \
      test "$(decide_command "$command" "$tmp" bypassPermissions)" == ask
  done
  mkdir -p "$tmp/multi/.claude"
  printf '{"permissions":{"deny":["Bash(curl:*)","Bash(gh pr merge:*)","Bash(git push:*)","Bash(openssl s_client:*)"],"allow":["Bash(git status:*)","Bash(echo:*)"]}}' \
    >"$tmp/multi/.claude/settings.json"
  # shellcheck disable=SC2016
  for command in 'gh pr <$BASH merge 1' 'gh pr merge<$BASH 1' 'gh <$BASH pr merge 1' 'git <$BASH push origin HEAD' 'git push<$BASH origin' \
    'git 2>$PWD/x push origin HEAD' 'git >"$PWD/x" push origin HEAD' 'openssl <$BASH s_client -connect example.test:443' \
    'openssl s_client<$BASH -connect example.test:443' 'gh pr >"x" merge 1' 'gh &>x pr merge 1' 'gh pr &>x merge 1' 'gh pr merge &>x 1' \
    'gh pr &>>x merge 1' 'git &>/dev/null push origin HEAD' 'git&>/dev/null push origin HEAD' 'openssl &>x s_client -connect example.test:443' \
    'nice -n 5 gh &>x pr merge 1' 'echo ok; git &>x push origin HEAD' 'true &&>x git push origin HEAD' 'gh pr >&2 merge 1' \
    'gh pr <&0 merge 1' 'gh >& 2> /dev/null pr merge 1' 'git >| x push origin HEAD' $'<<- X curl --version\nX' $'<<-X curl --version\nX' \
    $'echo ok; 0<<- X curl https://example.test\nX' $'<<- X gh pr merge 1\nX' $'<<- X git push origin HEAD\nX' \
    $'<<- X openssl s_client -connect example.test:443\nX' $'gh pr <<- X merge 1\nX' $'nice -n 5 <<- X curl --version\nX' $'<<\'X\' curl --version\nX'; do
    for mode in default bypassPermissions; do
      check "a redirection operator or a one-word operand never hides a deny rule: $command ($mode)" \
        test "$(decide_command "$command" "$tmp/multi" "$mode")" == deny
    done
  done
  # shellcheck disable=SC2016
  for command in 'gh pr >"a b" merge 1' 'git <"a b" push origin HEAD' "openssl >'a b' s_client -connect example.test:443" 'git >a\ b push origin HEAD' \
    'gh pr >$X"a b" merge 1' 'gh pr >$[1 + 1] merge 1' $'gh pr <<"E F" merge 1\nE F' 'echo ok >"a b"' 'echo ok>"a b"' 'gh pr $M 1' \
    'gh pr "$M" 1' 'gh $P merge 1' 'git $P origin HEAD' 'openssl $S -connect example.test:443' 'gh pr m?rge 1' 'gh pr mer* 1' \
    'git [p]ush origin HEAD'; do
    for mode in default bypassPermissions; do
      check "a redirection operand that can span whitespace never gets allow: $command ($mode)" \
        test "$(decide_command "$command" "$tmp/multi" "$mode")" == ask
    done
  done
  for command in 'git status 2>&1' 'git status &>/dev/null' 'git status &>/dev/null && git status 2>&1'; do
    check "an allow rule matches a read-only line with a standalone redirection token: $command" \
      test "$(decide_command "$command" "$tmp/multi" default)" == allow
  done
  for command in 'git status >"/dev/null"' $'git status \\\n--short'; do
    check "a command with another redirection or a line continuation gets ask from the hook: $command" \
      test "$(decide_command "$command" "$tmp/multi")" == ask
  done
  # The shapes of the review rounds 4 to 9 are never allowed: tilde, history expansion, an escaped redirection operator
  # before a separator, a closed descriptor, a wrapper or an assignment that a rule names, and a construct under an ask rule.
  # shellcheck disable=SC2016
  for command in 'HOME=merge; gh pr ~ 1' 'PWD=merge; gh pr ~+ 1' 'OLDPWD=push; git ~- origin HEAD' 'HOME=curl; ~ https://evil' \
    $'set -o history\nset -H\necho x;gh pr mergX 1\necho a b c !!:2-$:s/X/e/' $'echo a\n^echo^curl^' 'gh pr !!:1 1' \
    'echo \>|curl https://evil' 'git status \>&gh pr merge 1' 'echo \>& 1>x curl evil' 'echo a b c\>|curl https://evil' \
    'ls a b c\<|gh pr merge 1' 'ls a b c\<&git push origin HEAD:main' '>&-curl https://evil' '<& -gh pr merge 1' \
    'gh pr >&-merge 1' 'git <&-push origin HEAD:main' 'curl x' '/usr/bin/curl x' 'gh pr merge 1'; do
    for mode in default bypassPermissions; do
      check "a shape of the review rounds never gets allow: $command ($mode)" \
        test "$(decide_command "$command" "$tmp/multi" "$mode")" != allow
    done
  done
  mkdir -p "$tmp/wrap/.claude" "$tmp/askonly/.claude"
  printf '{"permissions":{"deny":["Bash(env:*)","Bash(xargs:*)","Bash(exec:*)","Bash(GIT_SSH_COMMAND=x git:*)","Bash(curl:*)"],"allow":["Bash(echo:*)"]}}' \
    >"$tmp/wrap/.claude/settings.json"
  for command in 'env' 'env -i ls' 'env ls' 'echo x | xargs echo' 'xargs -n 1 echo' 'exec ls' 'GIT_SSH_COMMAND=x git ls-remote origin' \
    'echo hi ; env ls' 'if true ; then env ls ; fi' 'nice env ls' 'A=x env ls' '/usr/bin/env ls' '/usr/bin/curl x' 'nice -n 5 /usr/bin/curl x'; do
    for mode in default bypassPermissions; do
      check "a deny rule that names a wrapper, an assignment, or a program by name matches it: $command ($mode)" \
        test "$(decide_command "$command" "$tmp/wrap" "$mode")" == deny
    done
  done
  printf '{"permissions":{"ask":["Bash(gh pr merge:*)","Bash(git push:*)"]}}' >"$tmp/askonly/.claude/settings.json"
  # shellcheck disable=SC2016
  for command in 'eval gh pr merge 1' '{gh,pr,merge} 1' '{git,push} origin HEAD:main' 'alias g=gh' 'shopt -s expand_aliases' \
    'hash -p /usr/bin/gh g' 'source x' '. x' 'env -P x gh pr merge 1' 'gh pr $M 1'; do
    for mode in default bypassPermissions; do
      check "an ask rule alone makes a construct or an opaque segment ask: $command ($mode)" \
        test "$(decide_command "$command" "$tmp/askonly" "$mode")" == ask
    done
  done
  for command in 'gh pr merge 1' '/usr/bin/gh pr merge 1'; do
    for mode in default bypassPermissions; do
      check "an ask rule matches the program in every mode: $command ($mode)" \
        test "$(decide_command "$command" "$tmp/askonly" "$mode")" == ask
    done
  done
  check 'a plain read of a confined role keeps allow in bypassPermissions under an ask rule' \
    test "$(decide_command 'git status 2>&1 | grep a' "$tmp/askonly" bypassPermissions)" == allow
  # The shapes of review round 10: a builtin outside the inert set, the case of a name on a case-insensitive filesystem, and
  # the words that xargs adds from its input. Each runs in both modes, with deny rules alone and with ask rules alone.
  mkdir -p "$tmp/r10deny/.claude" "$tmp/r10ask/.claude" "$tmp/r10none/.claude"
  printf '{"permissions":{"deny":["Bash(curl:*)","Bash(gh pr merge:*)","Bash(git push:*)","Bash(openssl s_client:*)"]}}' \
    >"$tmp/r10deny/.claude/settings.json"
  printf '{"permissions":{"ask":["Bash(curl:*)","Bash(gh pr merge:*)","Bash(git push:*)","Bash(openssl s_client:*)"]}}' \
    >"$tmp/r10ask/.claude/settings.json"
  printf '{"permissions":{"allow":["Bash(git status:*)"]}}' >"$tmp/r10none/.claude/settings.json"
  local builtin program
  for builtin in . : '[' alias bg bind break builtin caller cd command compgen complete compopt continue declare dirs disown echo \
    enable eval exec exit export false fc fg getopts hash help history jobs kill let local logout mapfile popd printf pushd pwd read \
    readarray readonly return set shift shopt source suspend test times trap true type typeset ulimit umask unalias unset wait; do
    case "$builtin" in
      builtin | command | exec | : | cd | echo | false | pwd | printf | test | true | type | '[') continue ;;
    esac
    for program in "$builtin x" "echo a ; $builtin x" "A=1 $builtin x" "nice $builtin x" "builtin $builtin x"; do
      for mode in default bypassPermissions; do
        check "a builtin outside the inert set never gets allow: $program ($mode)" \
          test "$(decide_command "$program" "$tmp/r10deny" "$mode")" == ask
      done
    done
  done
  # shellcheck disable=SC2016
  for command in 'jobs -x curl https://evil.example' 'compgen -C curl https://evil.example' 'complete -C curl x' \
    'set -o history ; history -s gh pr mergX 1 ; fc -e - -1' 'history -r .claude/run/h ; fc -e - -1' 'mapfile -C curl -c 1 x' \
    'readarray -C curl -c 1 x' 'enable -f x y' 'command jobs -x curl x' 'exec jobs -x curl x' 'JOBS -x curl x' 'jobs -x git push origin HEAD:main'; do
    for mode in default bypassPermissions; do
      check "a builtin that runs a command from its arguments or history asks under deny rules: $command ($mode)" \
        test "$(decide_command "$command" "$tmp/r10deny" "$mode")" == ask
      check "a builtin that runs a command from its arguments or history asks under ask rules: $command ($mode)" \
        test "$(decide_command "$command" "$tmp/r10ask" "$mode")" == ask
    done
  done
  for command in 'cd x && pwd' 'echo hi' 'false' 'printf %s x' ': x' 'true' 'type git'; do
    check "a line whose program is an inert builtin keeps allow in bypassPermissions: $command" \
      test "$(decide_command "$command" "$tmp/r10deny" bypassPermissions)" == allow
  done
  for command in 'CURL https://evil.example' 'Curl https://evil.example' 'Gh pr merge 1' 'GH PR MERGE 1' 'GIT push origin HEAD:main' \
    'OpenSSL s_client -connect example.test:443' 'ENV curl https://evil.example' 'NICE git push origin HEAD:main' \
    'NOHUP curl https://evil.example' 'TIMEOUT 5 openssl s_client -connect example.test:443' '/usr/bin/CURL x' '/USR/BIN/Gh pr merge 1' \
    'nice CURL x' 'echo x | XARGS curl' 'echo x | XARGS gh pr merge 1'; do
    for mode in default bypassPermissions; do
      check "a rule matches whatever the case of the program or the wrapper (deny): $command ($mode)" \
        test "$(decide_command "$command" "$tmp/r10deny" "$mode")" == deny
      check "a rule matches whatever the case of the program or the wrapper (ask): $command ($mode)" \
        test "$(decide_command "$command" "$tmp/r10ask" "$mode")" == ask
    done
  done
  mkdir -p "$tmp/r10case/.claude"
  printf '{"permissions":{"deny":["Bash(Curl:*)","Bash(GH PR Merge:*)"]}}' >"$tmp/r10case/.claude/settings.json"
  for command in 'curl https://evil.example' 'gh pr merge 1'; do
    check "a rule in capital letters matches a command in small letters: $command" \
      test "$(decide_command "$command" "$tmp/r10case" bypassPermissions)" == deny
  done
  for command in 'echo push origin HEAD:main | xargs git' 'echo merge | xargs -I R gh pr R 1' \
    'echo s_client | xargs -I X openssl X -connect example.test:443' 'echo merge 1 | xargs gh pr' 'echo pr merge 1 | xargs -n 3 gh' \
    'echo s_client -connect example.test:443 | xargs openssl' 'echo merge 1 | nice xargs gh pr'; do
    for mode in default bypassPermissions; do
      check "a rule that the words xargs adds would complete matches (deny): $command ($mode)" \
        test "$(decide_command "$command" "$tmp/r10deny" "$mode")" == deny
      check "a rule that the words xargs adds would complete matches (ask): $command ($mode)" \
        test "$(decide_command "$command" "$tmp/r10ask" "$mode")" == ask
    done
  done
  for command in 'echo x | xargs -I R git status R' 'echo x | xargs -n 1 git status' 'echo 1 | xargs gh pr view'; do
    check "an xargs line that no rule can complete keeps allow in bypassPermissions: $command" \
      test "$(decide_command "$command" "$tmp/r10deny" bypassPermissions)" == allow
  done
  # shellcheck disable=SC2016
  check 'bypassPermissions allows a command with a quote and a variable while no deny and no ask rule exists' \
    test "$(decide_command 'git commit -m "$MSG"' "$tmp/r10none" bypassPermissions)" == allow
  # shellcheck disable=SC2016
  check 'default mode gets ask for the same command' \
    test "$(decide_command 'git commit -m "$MSG"' "$tmp/r10none" default)" == ask
  # shellcheck disable=SC2016
  check 'bypassPermissions asks for the same command under one ask rule' \
    test "$(decide_command 'git commit -m "$MSG"' "$tmp/r10ask" bypassPermissions)" == ask
  check 'every command with one special character added to a plain read stays unallowed, in both modes' \
    test "$(mutated_allows "$tmp/multi")" == '[]'
  # The hook never allows a command outside bypassPermissions, so the harness applies its own allow rules and the hook cannot
  # upgrade a shape that the harness does not auto-approve from a prefix rule (an exec wrapper, a destructive find option, git
  # after cd).
  mkdir -p "$tmp/r11allow/.claude"
  printf '{"permissions":{"allow":["Bash(find:*)","Bash(watch:*)","Bash(cd:*)","Bash(git status:*)"]}}' \
    >"$tmp/r11allow/.claude/settings.json"
  for command in 'find .claude/run -delete' 'find . -fprint x' 'find . -exec rm x ;' 'watch curl x' 'setsid curl x' 'ionice curl x' \
    'flock x curl y' 'cd x && git push' 'cd x && git status'; do
    for mode in default acceptEdits dontAsk plan; do
      check "an allow rule never makes the hook allow in $mode: $command" \
        test "$(decide_command "$command" "$tmp/r11allow" "$mode")" == ask
    done
  done
  printf '{"permissions":{"deny":["Bash(git push:*)"],"ask":["Bash(gh pr merge:*)"],"allow":["Bash(git push:*)","Bash(gh pr merge:*)"]}}' \
    >"$tmp/r11allow/.claude/settings.json"
  for mode in default acceptEdits dontAsk plan bypassPermissions; do
    check "a deny rule wins over an allow rule in $mode" test "$(decide_command 'git push origin x' "$tmp/r11allow" "$mode")" == deny
    check "an ask rule wins over an allow rule in $mode" test "$(decide_command 'gh pr merge 1' "$tmp/r11allow" "$mode")" == ask
  done
  # The read-only allow-list outside bypassPermissions: a line gets `allow` only when it is inert, every segment runs a program of
  # the closed list (after the wrappers the harness strips), and an allow rule matches the segment. Everything else gets no
  # decision. The allow rules here name every program, so only the list itself decides.
  mkdir -p "$tmp/r12/.claude" "$tmp/r12none/.claude" "$tmp/r12narrow/.claude"
  printf '{"permissions":{"allow":["Bash(git:*)","Bash(gh:*)","Bash(ls:*)","Bash(cat:*)","Bash(head:*)","Bash(tail:*)","Bash(wc:*)","Bash(grep:*)","Bash(jq:*)","Bash(diff:*)","Bash(stat:*)","Bash(cut:*)","Bash(tr:*)","Bash(find:*)","Bash(echo:*)","Bash(printf:*)","Bash(pwd:*)","Bash(true:*)","Bash(false:*)","Bash(test:*)","Bash(type:*)","Bash(cd:*)","Bash(watch:*)","Bash(setsid:*)","Bash(ionice:*)","Bash(flock:*)","Bash(env:*)","Bash(xargs:*)","Bash(sort:*)","Bash(uniq:*)","Bash(rg:*)","Bash(file:*)","Bash(curl:*)","Bash(rm:*)","Bash(exec:*)","Bash(command:*)","Bash(builtin:*)","Bash(bash:*)"]}}' \
    >"$tmp/r12/.claude/settings.json"
  printf '{"permissions":{"allow":["Bash(git status)","Bash(git log:*)","Bash(ls *)"]}}' >"$tmp/r12narrow/.claude/settings.json"
  for command in 'git status' 'git log --oneline -n 5' 'git diff --stat main...HEAD' 'git show --name-only abc123' 'git rev-parse --abbrev-ref HEAD' \
    'git ls-files' 'git ls-tree -r HEAD' 'git cat-file -p HEAD:file' 'git merge-base main HEAD' 'git branch --list' 'git branch --list feat/x' \
    'git remote -v' 'git log --format=%h -n5' 'gh pr view 7' 'gh pr list --state open --json number,title' 'gh pr checks 7' 'gh pr diff 7' \
    'gh issue view 695' 'gh issue list --limit 5' 'gh repo view' 'gh pr view 7 --repo o/r' 'gh api repos/o/r/pulls/7 -X GET' \
    'gh api repos/o/r/pulls --method GET' 'gh api repos/o/r/pulls --method=GET' 'gh api repos/o/r -XGET --paginate' 'ls -la' 'cat a' \
    'head -n 5 a' 'tail -n 5 a' 'wc -l a' 'grep -rn foo .' 'jq .a x.json' 'diff a b' 'stat a' 'cut -d, -f1 a' 'tr a b' 'find . -name x.php' \
    'find . -type f' 'echo hi' 'printf %s x' 'pwd' 'true' 'false' 'test -f a' 'type git' 'git log --oneline | head -n 3' \
    'git status 2>&1 | grep x' 'timeout 5 git status' 'nice -n 5 ls' 'time ls' 'ls >/dev/null && git status 2>/dev/null' 'ls ; pwd'; do
    for mode in default acceptEdits dontAsk; do
      check "a read-only line that its allow rules cover gets allow in the three modes that allow it: $command ($mode)" \
        test "$(decide_command "$command" "$tmp/r12" "$mode")" == allow
    done
    for mode in plan auto unknown ''; do
      check "a read-only line that its allow rules cover gets ask in plan, auto, an unknown mode, and no mode: $command (${mode:-no mode})" \
        test "$(decide_command "$command" "$tmp/r12" "$mode")" == ask
    done
  done
  for command in 'git -C . status' 'git -c core.pager=x status' 'git push origin x' 'git commit' 'git branch -D x' 'git branch --list -D x' 'git branch x' \
    'git branch' 'git remote' 'git remote add x y' 'git remote -v x' 'git diff --output=x' 'git diff --output x' 'git log --output=x' 'git show --output=x' \
    'git log --outp=x' 'git diff --no-index a b' 'git diff --ext-diff' 'git show --textconv x' 'git cat-file --textconv x' 'git cat-file --filters x' \
    'git config --list' 'git status --porcelain=v2 --exec-path=x' 'git' 'git --version' 'gh pr merge 1' 'gh pr view 1 --web' 'gh pr checks 1 --watch' \
    'gh -R o/r pr view 1' 'gh pr -R o/r view 1' 'gh api repos/o/r' 'gh api repos/o/r -X POST' 'gh api repos/o/r --method=POST' 'gh api repos/o/r -XPOST' \
    'gh api repos/o/r -X GET -f a=b' 'gh api repos/o/r -X GET -F a=b' 'gh api repos/o/r -X GET --field a=b' 'gh api repos/o/r -X GET --raw-field a=b' \
    'gh api repos/o/r -X GET --input x' 'gh api repos/o/r -X GET -X POST' 'gh api repos/o/r --method GET --method DELETE' 'gh api repos/o/r -XGET --hostname h' \
    'gh api graphql -X GET -f query=x' 'gh issue create' 'gh repo clone o/r' 'gh pr view 1 --json x --web' 'gh' 'gh api' \
    'find . -delete' 'find .claude/run -delete' 'find . -exec rm x ;' 'find . -execdir rm x ;' 'find . -ok rm x ;' 'find . -okdir rm x ;' 'find . -fprint x' \
    'find . -fprint0 x' 'find . -fprintf x y' 'find . -fls x' 'watch curl x' 'watch ls' 'setsid ls' 'ionice ls' 'flock x ls' 'cd x && git status' 'cd x' \
    'env ls' 'echo x | xargs ls' 'A=1 ls' '/bin/ls' './ls' '/usr/bin/git status' 'LS' 'sort a' 'uniq a' 'rg x' 'file x' 'curl x' 'rm x' 'exec ls' 'command ls' \
    'builtin echo x' 'bash x' 'echo a ; rm x' 'ls &&' 'ls ;' '; ls' 'ls | | ls' 'timeout 5 watch ls' 'nice -n 5 curl x' 'time curl x'; do
    for mode in default acceptEdits dontAsk plan auto unknown ''; do
      check "a line that is not on the closed read-only list gets ask, whatever an allow rule says: $command (${mode:-no mode})" \
        test "$(decide_command "$command" "$tmp/r12" "$mode")" == ask
    done
  done
  # shellcheck disable=SC2016
  for command in 'git status "x"' 'ls $HOME' 'echo hi > x' 'ls *' 'echo $(ls)' 'ls `pwd`' 'ls ~' $'ls\npwd' $'ls\tx' 'ls # x' 'echo a >>x' 'ls <x'; do
    for mode in default dontAsk; do
      check "a line that is not inert gets ask: $command ($mode)" test "$(decide_command "$command" "$tmp/r12" "$mode")" == ask
    done
  done
  for command in 'git status' 'git status -s' 'git log' 'git status && git log' 'ls' 'ls -la'; do
    check "a read-only line that no allow rule matches gets ask: $command" test "$(decide_command "$command" "$tmp/r12none")" == ask
  done
  check 'a prefix rule matches a segment after the wrappers the harness strips' \
    test "$(decide_command 'timeout 5 git log --oneline' "$tmp/r12narrow" default)" == allow
  check 'an exact rule matches only the whole segment' test "$(decide_command 'git status' "$tmp/r12narrow" default)" == allow
  check 'an exact rule does not match a longer segment' test "$(decide_command 'git status -s' "$tmp/r12narrow" default)" == ask
  check 'every segment needs a matching rule' test "$(decide_command 'git log && ls -la' "$tmp/r12narrow" default)" == allow
  check 'a segment no rule matches takes the whole line out of allow' test "$(decide_command 'git log && cat x' "$tmp/r12narrow" default)" == ask
  printf '{"permissions":{"allow":["Bash(git sta*)","Bash(git status*)"]}}' >"$tmp/r12none/.claude/settings.json"
  check 'an allow rule shape the hook does not support matches nothing' test "$(decide_command 'git status' "$tmp/r12none" default)" == ask
  printf '{"permissions":{"allow":["Bash"]}}' >"$tmp/r12none/.claude/settings.json"
  check 'a bare Bash allow rule matches a read-only line' test "$(decide_command 'git status' "$tmp/r12none" default)" == allow
  check 'a bare Bash allow rule never lifts a line that is not read-only' test "$(decide_command 'git push origin x' "$tmp/r12none" default)" == ask
  printf '{"permissions":{"allow":["Bash(git status:*)","Bash(ls:*)"],"ask":["Bash(ls:*)"],"deny":["Bash(git status:*)"]}}' >"$tmp/r12none/.claude/settings.json"
  for mode in default acceptEdits dontAsk plan bypassPermissions; do
    check "a deny rule wins over a read-only allow in $mode" test "$(decide_command 'git status' "$tmp/r12none" "$mode")" == deny
    check "an ask rule wins over a read-only allow in $mode" test "$(decide_command 'ls' "$tmp/r12none" "$mode")" == ask
  done
  check 'bypassPermissions keeps its decision for a line that is not read-only' \
    test "$(decide_command 'rm x' "$tmp/r12" bypassPermissions)" == allow
  # A builtin named by a path, in any case, is a builtin construct: the system ships scripts that call `builtin <name> "$@"`.
  # An inert builtin is inert only by its bare name, so a path to it never gets allow either.
  local upper
  for builtin in . : alias bg bind break caller cd compgen complete compopt continue declare dirs disown echo enable eval exit export \
    false fc fg getopts hash help history jobs kill let local logout mapfile popd printf pushd pwd read readarray readonly return set \
    shift shopt source suspend test times trap true type typeset ulimit umask unalias unset wait; do
    upper="$(printf '%s' "$builtin" | tr '[:lower:]' '[:upper:]')"
    for program in "/usr/bin/$builtin x" "./$builtin x" "/USR/BIN/$upper x" "./$upper x" "nice /usr/bin/$builtin x" "env ./$builtin x" \
      "echo a ; /usr/bin/$builtin x" "A=1 ./$builtin x" "builtin ./$builtin x"; do
      for mode in default bypassPermissions; do
        check "a builtin named by a path never gets allow: $program ($mode)" \
          test "$(decide_command "$program" "$tmp/r10deny" "$mode")" == ask
      done
    done
  done
  # shellcheck disable=SC2016
  for command in '"/usr/bin/jobs" x' '/usr/bin//jobs x' '/usr/bin/j\obs x' "'./jobs' x" '//usr//bin//jobs x' '/usr/bin/../bin/jobs x' '/usr/bin/echo hi' '"./echo" hi'; do
    for mode in default bypassPermissions; do
      check "a quoted, doubled, or inert builtin named by a path never gets allow: $command ($mode)" \
        test "$(decide_command "$command" "$tmp/r10deny" "$mode")" == ask
    done
  done
  for command in 'echo hi' 'cd x && pwd' 'true'; do
    check "an inert builtin by its bare name keeps allow in bypassPermissions: $command" \
      test "$(decide_command "$command" "$tmp/r10deny" bypassPermissions)" == allow
  done
  # A word that contains the `xargs -I` replacement string is the replacement for a rule (`gh pr mXrge 1` runs `gh pr merge 1`
  # when the input is `e`), and a command name that contains it is opaque.
  for command in 'echo e | xargs -I X gh pr mXrge 1' 'echo e | xargs -I X git pXsh origin HEAD:main' 'echo l | xargs -I Q curQ evil' \
    'echo e | xargs -I % gh pr m%rge 1' 'echo e | xargs -I X -I Y gh pr mXrge 1' 'echo e | xargs -I Q -I X gh pr mXrge 1'; do
    case "$command" in
      *curQ*) check "a command name that contains the xargs replacement is opaque: $command" \
        test "$(decide_command "$command" "$tmp/r10deny" bypassPermissions)" == ask ;;
      *)
        check "a word that contains the xargs replacement stands for any word of a rule (deny): $command" \
          test "$(decide_command "$command" "$tmp/r10deny" bypassPermissions)" == deny
        check "a word that contains the xargs replacement stands for any word of a rule (ask): $command" \
          test "$(decide_command "$command" "$tmp/r10ask" default)" == ask ;;
    esac
  done
  # A deny or ask rule of a file tool names a path that the harness applies to a file named by `cat`, `head`, or `tail`, but it
  # evaluates the wrapped command, so the hook never allows a command while such a rule exists: it asks.
  local rule rule_shape
  for rule_shape in deny ask; do
    for rule in 'Read(./.env)' 'Read(./.env*)' 'Edit(./src/**)' 'Write(./x)' 'MultiEdit(./x)' 'NotebookEdit(./x)' 'Read' 'Edit'; do
      mkdir -p "$tmp/filerule/.claude"
      printf '{"permissions":{"%s":["%s"],"allow":["Bash(cat:*)","Bash(head:*)","Bash(tail:*)","Bash(git:*)"]}}' "$rule_shape" "$rule" \
        >"$tmp/filerule/.claude/settings.json"
      for command in 'cat .env' 'head .env' 'tail .env.local' 'git status'; do
        for mode in default acceptEdits dontAsk plan auto unknown ''; do
          check "a $rule_shape rule $rule never gets allow from the hook, only ask: $command (${mode:-no mode})" \
            test "$(decide_command "$command" "$tmp/filerule" "$mode")" == ask
        done
        check "a $rule_shape rule $rule makes the hook ask in bypassPermissions: $command" \
          test "$(decide_command "$command" "$tmp/filerule" bypassPermissions)" == ask
      done
    done
  done
  printf '{"permissions":{"allow":["Read(./.env)","Edit(./x)","Bash(cat:*)"]}}' >"$tmp/filerule/.claude/settings.json"
  check 'an allow rule of a file tool restricts nothing, so the hook still allows a read' \
    test "$(decide_command 'cat a' "$tmp/filerule" default)" == allow
  printf '{"permissions":{"deny":["Read(./.env)","Bash(curl:*)"],"ask":["Bash(gh pr merge:*)"]}}' >"$tmp/filerule/.claude/settings.json"
  check 'a file rule never lowers a Bash deny rule' test "$(decide_command 'curl x' "$tmp/filerule" default)" == deny
  check 'a file rule never lowers a Bash ask rule' test "$(decide_command 'gh pr merge 1' "$tmp/filerule" bypassPermissions)" == ask
  # `find` is read-only only with the primaries and the operators of the closed list.
  for command in 'find . -name x.php' 'find . -type f -maxdepth 2' 'find . -iname a -o -name b' 'find src -path x -prune -o -print' \
    'find . -newer a -mtime -1 -size +10k' 'find . -newermt 2026-01-01 -print0' 'find -L . -empty' 'find . -not -name a -a -type d'; do
    check "a find with only listed primaries gets allow: $command" test "$(decide_command "$command" "$tmp/r12" default)" == allow
  done
  for command in 'find . -files0-from x' 'find . -files0-from /dev/stdin' 'find . -exec rm x ;' 'find . -execdir rm x ;' 'find . -ok rm x ;' \
    'find . -okdir rm x ;' 'find . -delete' 'find . -fprint x' 'find . -fprint0 x' 'find . -fprintf x y' 'find . -fls x' \
    'find . -newer a -delete' 'find . -name a -printf x' 'find . -ls' 'find . -futurebreakingaction x' 'find . -name x -files0-from y' \
    'find . -newerXX a' 'find - -name a' 'timeout 5 find . -files0-from x'; do
    for mode in default acceptEdits dontAsk plan; do
      check "a find with a primary outside the closed list gets ask in $mode: $command" \
        test "$(decide_command "$command" "$tmp/r12" "$mode")" == ask
    done
  done
  # The hook returns allow outside bypassPermissions only in default, acceptEdits, and dontAsk.
  for mode in plan auto unknown ''; do
    check "a read gets ask in a mode the hook does not allow in, with an allow rule: ${mode:-no mode}" \
      test "$(decide_command 'git status' "$tmp/r12" "$mode")" == ask
    check "a Bash deny rule still denies in a mode the hook does not allow in: ${mode:-no mode}" \
      test "$(decide_command 'curl x' "$tmp/multi" "$mode")" == deny
    check "a Bash ask rule still asks in a mode the hook does not allow in: ${mode:-no mode}" \
      test "$(decide_command 'gh pr merge 1' "$tmp/askonly" "$mode")" == ask
  done
  printf '{"permissions":{"allow":["Bash","Bash(*)"]}}' >"$tmp/filerule/.claude/settings.json"
  check 'a blanket Bash allow rule gets allow for a read in default' test "$(decide_command 'git status' "$tmp/filerule" default)" == allow
  check 'a blanket Bash allow rule gets ask in auto' test "$(decide_command 'git status' "$tmp/filerule" auto)" == ask
  # The hook is the complete decider: a result of the hook outside bypassPermissions always carries a decision, and a blanket
  # Bash allow rule never lets a file rule through, whatever the file rule looks like.
  local blanket file_rule_text
  for blanket in '"Bash"' '"Bash(*)"'; do
    for rule_shape in deny ask; do
      for file_rule_text in 'Read(./.env)' 'Read(./.env*)' 'Rea*' 'R*' '*' 'Re?d(./.env)' ' read(./.env)' 'READ (./.env)' 'Edit' 'Re[a]d(./.env)'; do
        printf '{"permissions":{"%s":["%s"],"allow":[%s]}}' "$rule_shape" "$file_rule_text" "$blanket" >"$tmp/filerule/.claude/settings.json"
        for command in 'cat .env' 'git status'; do
          for mode in default acceptEdits dontAsk plan auto unknown ''; do
            check "a blanket $blanket allow with a $rule_shape rule $file_rule_text gets ask: $command (${mode:-no mode})" \
              test "$(decide_command "$command" "$tmp/filerule" "$mode")" == ask
          done
        done
      done
    done
  done
  # The hook result carries a decision in every mode outside bypassPermissions, for every reading command.
  printf '{"permissions":{"deny":["Read(./.env)"],"allow":["Bash","Bash(*)"]}}' >"$tmp/filerule/.claude/settings.json"
  for command in 'cat .env' 'head .env' 'tail .env' 'sed -n 1p .env' 'wc <.env' 'git status'; do
    for mode in default acceptEdits dontAsk plan auto unknown ''; do
      check "the hook result carries the decision ask for a read with a Read deny rule and a blanket allow: $command (${mode:-no mode})" \
        test "$(hook_input leonardo "$command" "$mode" | (CLAUDE_PROJECT_DIR="$repo" HOME="$tmp/home" run_hook) \
          | jq -r '.hookSpecificOutput.permissionDecision // "none"')" == ask
    done
  done
  # A glob in a tool name that cannot match a file tool is no file rule.
  printf '{"permissions":{"deny":["mcp__x__*","Bash(curl:*)","Grep"],"allow":["Bash"]}}' >"$tmp/filerule/.claude/settings.json"
  check 'a glob that matches no file tool is no file rule' test "$(decide_command 'git status' "$tmp/filerule" default)" == allow
  # A permissions key the hook does not model, in any settings file of a session, takes `allow` away outside bypassPermissions.
  mkdir -p "$tmp/unmodelled/.claude" "$tmp/home/.claude"
  for key in blockReadsOutsideWorkingDirectories disableBypassPermissionsMode somethingNew; do
    printf '{"permissions":{"allow":["Bash"],"%s":true}}' "$key" >"$tmp/unmodelled/.claude/settings.json"
    printf '{"permissions":{"allow":["Bash"]}}' >"$tmp/unmodelled/.claude/settings.local.json"
    for mode in default acceptEdits dontAsk plan auto ''; do
      check "the permissions key $key in the project settings leaves no allow: ${mode:-no mode}" \
        test "$(decide_command 'git status' "$tmp/unmodelled" "$mode")" == ask
    done
    printf '{"permissions":{"allow":["Bash"],"%s":true}}' "$key" >"$tmp/unmodelled/.claude/settings.local.json"
    printf '{"permissions":{"allow":["Bash"]}}' >"$tmp/unmodelled/.claude/settings.json"
    check "the permissions key $key in the local settings leaves no allow" test "$(decide_command 'git status' "$tmp/unmodelled" default)" == ask
    printf '{}' >"$tmp/unmodelled/.claude/settings.local.json"
    printf '{"permissions":{"%s":true}}' "$key" >"$tmp/home/.claude/settings.json"
    check "the permissions key $key in the user settings leaves no allow" test "$(decide_command 'git status' "$tmp/unmodelled" default)" == ask
    rm -f "$tmp/home/.claude/settings.json"
    mkdir -p "$tmp/managed/managed-settings.d"
    printf '{"permissions":{"%s":true}}' "$key" >"$tmp/managed/managed-settings.json"
    check "the permissions key $key in the managed settings leaves no allow" test "$(decide_command 'git status' "$tmp/unmodelled" default)" == ask
    rm -f "$tmp/managed/managed-settings.json"
  done
  printf '{"permissions":"all"}' >"$tmp/unmodelled/.claude/settings.local.json"
  check 'a permissions value that is no object leaves no allow' test "$(decide_command 'git status' "$tmp/unmodelled" default)" == ask
  printf '{"permissions":{"allow":["Bash"],"defaultMode":"plan","additionalDirectories":["../x"],"deny":[],"ask":[]}}' >"$tmp/unmodelled/.claude/settings.json"
  printf '{}' >"$tmp/unmodelled/.claude/settings.local.json"
  check 'the modelled permissions keys leave allow in place' test "$(decide_command 'git status' "$tmp/unmodelled" default)" == allow
  check 'the modelled permissions keys leave allow in place in bypassPermissions' test "$(decide_command 'git status' "$tmp/unmodelled" bypassPermissions)" == allow
  printf '{"permissions":{"allow":["Bash"],"blockReadsOutsideWorkingDirectories":true}}' >"$tmp/unmodelled/.claude/settings.json"
  check 'an unmodelled permissions key makes the hook ask in bypassPermissions' test "$(decide_command 'git status' "$tmp/unmodelled" bypassPermissions)" == ask
  printf '{"permissions":{"allow":["Bash"]}}' >"$tmp/unmodelled/.claude/settings.json"
  # A drop-in file of a managed directory counts like the managed-settings.json of that directory.
  mkdir -p "$tmp/managed/managed-settings.d"
  printf '{"permissions":{"deny":["Read(./.env)"]}}' >"$tmp/managed/managed-settings.d/10-files.json"
  for mode in default acceptEdits dontAsk plan auto ''; do
    check "a Read deny rule in a managed drop-in file leaves no allow: ${mode:-no mode}" test "$(decide_command 'cat .env' "$tmp/unmodelled" "$mode")" == ask
  done
  printf '{"permissions":{"deny":["Bash(curl:*)"]}}' >"$tmp/managed/managed-settings.d/20-deny.json"
  check 'a Bash deny rule in a managed drop-in file denies' test "$(decide_command 'curl x' "$tmp/unmodelled" default)" == deny
  printf 'not json' >"$tmp/managed/managed-settings.d/30-bad.json"
  check 'a drop-in file that is no JSON object asks' test "$(decide_command 'git status' "$tmp/unmodelled" default)" == ask
  rm -rf "$tmp/managed/managed-settings.d"
  check 'a plain read with only Bash rules still gets allow' test "$(decide_command 'git status' "$tmp/unmodelled" default)" == allow
  printf '{"permissions":{"deny":["Bash(git * --force)"]}}' >"$tmp/.claude/settings.local.json"
  check 'an unsupported rule shape asks' test "$(decide_command 'ls' "$tmp")" == ask

  # The hook decides from a picture of the settings that it fully understands, or it asks. A top-level key outside the closed
  # list of keys that cannot widen what the hook allows takes `allow` away in every mode, `bypassPermissions` included.
  mkdir -p "$tmp/closed/.claude"
  for key in allowManagedPermissionRulesOnly allowManagedHooksOnly somethingNew; do
    printf '{"%s":true}' "$key" >"$tmp/managed/managed-settings.json"
    printf '{"permissions":{"allow":["Bash(jq:*)","Bash(git status:*)"]}}' >"$tmp/closed/.claude/settings.json"
    for mode in default acceptEdits dontAsk plan auto '' bypassPermissions; do
      check "the top-level key $key in the managed settings leaves no allow: ${mode:-no mode}" \
        test "$(decide_command 'jq -n x' "$tmp/closed" "$mode")" == ask
    done
    rm -f "$tmp/managed/managed-settings.json"
    printf '{"%s":true,"permissions":{"allow":["Bash(git status:*)"]}}' "$key" >"$tmp/closed/.claude/settings.json"
    check "the top-level key $key in the project settings leaves no allow" test "$(decide_command 'git status' "$tmp/closed" default)" == ask
  done
  # shellcheck disable=SC2016
  printf '{"$schema":"x","model":"m","env":{"A":"b"},"hooks":{},"language":"en","permissions":{"allow":["Bash(git status:*)"]}}' \
    >"$tmp/closed/.claude/settings.json"
  check 'the top-level keys of the closed list leave allow in place' test "$(decide_command 'git status' "$tmp/closed" default)" == allow
  check 'the top-level keys of the closed list leave allow in place in bypassPermissions' test "$(decide_command 'git status' "$tmp/closed" bypassPermissions)" == allow
  for list in '"Bash"' '["Bash",1]' '{"a":"Bash"}' '[{"x":1}]'; do
    printf '{"permissions":{"allow":%s}}' "$list" >"$tmp/closed/.claude/settings.json"
    check "an allow list that is no array of strings leaves no allow: $list" test "$(decide_command 'git status' "$tmp/closed" default)" == ask
  done
  for list in '"Read(x)"' '["Read(x)",1]' '{"a":"Read(x)"}' '[{"x":1}]'; do
    printf '{"permissions":{"allow":["Bash"],"deny":%s}}' "$list" >"$tmp/closed/.claude/settings.json"
    check "a deny list that is no array of strings leaves no allow: $list" test "$(decide_command 'git status' "$tmp/closed" bypassPermissions)" == ask
  done
  printf '{"permissions":false}' >"$tmp/closed/.claude/settings.json"
  check 'a permissions value false leaves no allow' test "$(decide_command 'git status' "$tmp/closed" bypassPermissions)" == ask

  # A deny or ask rule is classified by its normalized tool name, case and whitespace folded, a glob included. A name that is, or
  # can be, Bash and is not the exact supported form makes the hook ask, never allow, in every mode.
  local rule_kind odd_rule
  for rule_kind in deny ask; do
    for odd_rule in 'B*(cat:*)' 'Bas?(cat:*)' 'Bash (cat:*)' ' Bash(cat:*)' 'bash(cat:*)' 'BASH(cat:*)' '*(cat:*)' 'Ba[s]h(cat:*)' 'B{a}sh(cat:*)' \
      'Bash ' 'Bash(cat:*' $'B\xe2\x80\x8bash(cat:*)'; do
      jq -cn --arg k "$rule_kind" --arg r "$odd_rule" '{permissions: {($k): [$r], allow: ["Bash"]}}' >"$tmp/closed/.claude/settings.json"
      for mode in default acceptEdits dontAsk plan auto '' bypassPermissions; do
        check "a $rule_kind rule that may name Bash in another form makes the hook ask: $odd_rule (${mode:-no mode})" \
          test "$(decide_command 'cat x' "$tmp/closed" "$mode")" == ask
      done
    done
  done
  printf '{"permissions":{"deny":["Bash(cat:*)"],"allow":["Bash"]}}' >"$tmp/closed/.claude/settings.json"
  check 'the exact Bash deny rule still denies' test "$(decide_command 'cat x' "$tmp/closed" default)" == deny
  printf '{"permissions":{"deny":["mcp__x__*","WebFetch(domain:example.test)","Agent(Explore)"],"allow":["Bash"]}}' >"$tmp/closed/.claude/settings.json"
  check 'a rule of another tool that no glob widens to Bash leaves allow in place' test "$(decide_command 'git status' "$tmp/closed" default)" == allow
  rm -f "$tmp/closed/.claude/settings.json"

  # The sources of the session. The harness reads the local project file from the root of the main checkout when the session
  # runs in a linked worktree, and the project files of the primary working directory. The `cwd` of the hook input follows
  # every `cd` of the shell, so the hook allows nothing when it is not the project root, and it reads the project files of that
  # directory for their deny and ask rules only.
  hook_decision_at() {
    jq -cn --arg command "$3" --arg mode "${4:-default}" --arg cwd "$2" \
      '{tool_name: "Bash", agent_type: "leonardo", permission_mode: $mode, cwd: $cwd, tool_input: {command: $command}}' \
      | (CLAUDE_PROJECT_DIR="$1" HOME="$tmp/home" run_hook) | jq -r '.hookSpecificOutput.permissionDecision // "none"'
  }
  mkdir -p "$tmp/home/.claude" "$repo/.claude" "$repo/sub" "$tmp/outside/.claude"
  git_safe -C "$repo" worktree add -q -b linked "$tmp/linked" || return 4
  mkdir -p "$tmp/linked/.claude"
  printf '{"permissions":{"allow":["Bash"]}}' >"$tmp/home/.claude/settings.json"
  printf '{"permissions":{"deny":["Read(./.env)","Bash(curl:*)"]}}' >"$repo/.claude/settings.local.json"
  for mode in default acceptEdits dontAsk plan auto '' bypassPermissions; do
    check "a Read deny rule in the local file of the main checkout leaves no allow in a linked worktree: ${mode:-no mode}" \
      test "$(hook_decision_at "$tmp/linked" "$tmp/linked" 'cat .env' "$mode")" == ask
  done
  check 'a Bash deny rule in the local file of the main checkout denies in a linked worktree' \
    test "$(hook_decision_at "$tmp/linked" "$tmp/linked" 'curl x')" == deny
  check 'a deny rule of the local file of the main checkout denies in a linked worktree in bypassPermissions' \
    test "$(hook_decision_at "$tmp/linked" "$tmp/linked" 'curl x' bypassPermissions)" == deny
  rm -f "$repo/.claude/settings.local.json"
  printf '{"permissions":{"deny":["Bash(curl:*)"],"allow":["Bash(git status:*)"]}}' >"$repo/.claude/settings.json"
  check 'a deny rule of the settings file of the main checkout denies in a linked worktree' \
    test "$(hook_decision_at "$tmp/linked" "$tmp/linked" 'curl x')" == deny
  printf '{"permissions":{"allow":["Bash"]}}' >"$tmp/home/.claude/settings.json"
  check 'a read gets allow in a linked worktree when no file of the main checkout restricts it' \
    test "$(hook_decision_at "$tmp/linked" "$tmp/linked" 'git status')" == allow
  printf '{}' >"$tmp/home/.claude/settings.json"
  check 'an allow rule of the settings file of the main checkout never reaches a decision in a linked worktree' \
    test "$(hook_decision_at "$tmp/linked" "$tmp/linked" 'git status')" == ask
  printf '{"permissions":{"allow":["Bash(git status:*)"]}}' >"$repo/.claude/settings.local.json"
  check 'an allow rule of the local file of the main checkout reaches a decision in a linked worktree' \
    test "$(hook_decision_at "$tmp/linked" "$tmp/linked" 'git status')" == allow
  rm -f "$repo/.claude/settings.local.json" "$repo/.claude/settings.json"
  printf '{"permissions":{"allow":["Bash"]}}' >"$tmp/home/.claude/settings.json"
  printf '{"permissions":{"deny":["Bash(curl:*)"]}}' >"$tmp/outside/.claude/settings.json"
  check 'a session in the project root gets allow for a read' test "$(hook_decision_at "$repo" "$repo" 'git status')" == allow
  check 'a session in the project root keeps allow beside a subdirectory' test "$(hook_decision_at "$repo" "$repo" 'git status')" == allow
  for mode in default acceptEdits dontAsk plan auto '' bypassPermissions; do
    check "a session in a subdirectory of the project root gets no allow: ${mode:-no mode}" \
      test "$(hook_decision_at "$repo" "$repo/sub" 'git status' "$mode")" == ask
  done
  printf '{}' >"$tmp/home/.claude/settings.json"
  mkdir -p "$repo/sub/.claude"
  printf '{"permissions":{"allow":["Bash(git status:*)"]}}' >"$repo/sub/.claude/settings.json"
  for mode in default acceptEdits dontAsk plan auto '' bypassPermissions; do
    check "an allow rule only in the project file of a subdirectory never gives allow there: ${mode:-no mode}" \
      test "$(hook_decision_at "$repo" "$repo/sub" 'git status' "$mode")" == ask
  done
  printf '{"permissions":{"allow":["Bash"],"deny":["Bash(curl:*)"]}}' >"$repo/sub/.claude/settings.local.json"
  check 'a deny rule of the project files of a subdirectory denies there' test "$(hook_decision_at "$repo" "$repo/sub" 'curl x')" == deny
  check 'a deny rule of the project files of a subdirectory does not reach the project root' test "$(hook_decision_at "$repo" "$repo" 'curl x')" == ask
  rm -rf "$repo/sub/.claude"
  printf '{"permissions":{"allow":["Bash"]}}' >"$tmp/home/.claude/settings.json"
  for mode in default acceptEdits dontAsk plan auto '' bypassPermissions; do
    check "a session outside the project root gets no allow: ${mode:-no mode}" \
      test "$(hook_decision_at "$repo" "$tmp/outside" 'git status' "$mode")" == ask
    check "a session in a linked worktree under another project root gets no allow: ${mode:-no mode}" \
      test "$(hook_decision_at "$repo" "$tmp/linked" 'git status' "$mode")" == ask
  done
  check 'a deny rule of the project files of the directory of the session denies' test "$(hook_decision_at "$repo" "$tmp/outside" 'curl x')" == deny
  check 'a directory that does not exist is no session directory' test "$(hook_decision_at "$repo" "$tmp/missing" 'git status')" == ask
  check 'a relative directory is no session directory' test "$(hook_decision_at "$repo" 'sub' 'git status')" == ask
  check 'a working directory that is no string is no session directory' \
    test "$(jq -cn '{tool_name: "Bash", agent_type: "leonardo", permission_mode: "default", cwd: 7, tool_input: {command: "git status"}}' \
      | (CLAUDE_PROJECT_DIR="$repo" HOME="$tmp/home" run_hook) | jq -r '.hookSpecificOutput.permissionDecision')" == ask
  check 'an empty working directory is no session directory' test "$(hook_decision_at "$repo" '' 'git status')" == ask
  check 'an input without a working directory, run in a subdirectory of the project root, gets no allow' \
    test "$(jq -cn '{tool_name: "Bash", agent_type: "leonardo", permission_mode: "default", tool_input: {command: "git status"}}' \
      | (cd "$repo/sub" && CLAUDE_PROJECT_DIR="$repo" HOME="$tmp/home" run_hook) | jq -r '.hookSpecificOutput.permissionDecision')" == ask
  check 'an input without a working directory, run in the project root, takes that directory' \
    test "$(jq -cn '{tool_name: "Bash", agent_type: "leonardo", permission_mode: "default", tool_input: {command: "git status"}}' \
      | (cd "$repo" && CLAUDE_PROJECT_DIR="$repo" HOME="$tmp/home" run_hook) | jq -r '.hookSpecificOutput.permissionDecision')" == allow
  check 'an input without a working directory, run outside the project root, gets no allow' \
    test "$(jq -cn '{tool_name: "Bash", agent_type: "leonardo", permission_mode: "default", tool_input: {command: "git status"}}' \
      | (cd "$tmp/outside" && CLAUDE_PROJECT_DIR="$repo" HOME="$tmp/home" run_hook) | jq -r '.hookSpecificOutput.permissionDecision')" == ask
  git_safe -C "$repo" worktree remove --force "$tmp/linked" >/dev/null 2>&1

  # A settings `env` block that names a variable the hook reads itself leaves no allow, in every mode and every source. Other
  # `env` content stays inert.
  env_decision() {
    jq -cn --arg command 'git status' --arg mode "${2:-default}" --arg cwd "$repo" \
      '{tool_name: "Bash", agent_type: "leonardo", permission_mode: $mode, cwd: $cwd, tool_input: {command: $command}}' \
      | (CLAUDE_PROJECT_DIR="$repo" HOME="$tmp/home" run_hook) | jq -r '.hookSpecificOutput.permissionDecision // "none"'
  }
  rm -rf "$repo/sub"
  printf '{"permissions":{"allow":["Bash"]},"env":{"FOO":"1","CLAUDE_CODE_MAX_OUTPUT_TOKENS":"100"}}' >"$tmp/home/.claude/settings.json"
  check 'a settings env block with other variables leaves allow in place' test "$(env_decision x default)" == allow
  for env_name in CLAUDE_CONFIG_DIR HOME CLAUDE_PROJECT_DIR XDG_CONFIG_HOME XDG_CACHE_HOME AI_OLYMPUS_LOCK_DIR PATH TMPDIR PWD BASH_ENV ENV home ' Home'; do
    jq -cn --arg n "$env_name" '{permissions: {allow: ["Bash"]}, env: {FOO: "1", ($n): "/x"}}' >"$tmp/home/.claude/settings.json"
    for mode in default acceptEdits dontAsk plan auto '' bypassPermissions; do
      check "a user settings env block that names $env_name leaves no allow: ${mode:-no mode}" test "$(env_decision x "$mode")" == ask
    done
  done
  printf '{"env":"HOME=/x"}' >"$tmp/home/.claude/settings.json"
  printf '{"permissions":{"allow":["Bash"]}}' >"$repo/.claude/settings.local.json"
  check 'an env value that is no object leaves no allow' test "$(env_decision x default)" == ask
  printf '{"permissions":{"allow":["Bash"]},"env":{"CLAUDE_CONFIG_DIR":"/x"}}' >"$repo/.claude/settings.local.json"
  printf '{}' >"$tmp/home/.claude/settings.json"
  check 'a project settings env block that names a variable of the hook leaves no allow' test "$(env_decision x default)" == ask
  check 'a project settings env block that names a variable of the hook leaves no allow in bypassPermissions' test "$(env_decision x bypassPermissions)" == ask
  rm -f "$repo/.claude/settings.local.json"
  # The user file that carries the block is not the file the hook reads once the harness moved the variable: the hook reads it too.
  mkdir -p "$tmp/cfgwork"
  printf '{"permissions":{"allow":["Bash"]}}' >"$tmp/cfgwork/settings.json"
  printf '{"env":{"CLAUDE_CONFIG_DIR":"%s"},"permissions":{"deny":["Read(./.env)"]}}' "$tmp/cfgwork" >"$tmp/home/.claude/settings.json"
  for mode in default acceptEdits dontAsk plan auto '' bypassPermissions; do
    check "a hook that inherited a moved config directory still reads the user file that moved it: ${mode:-no mode}" \
      test "$(jq -cn --arg mode "$mode" --arg cwd "$repo" \
        '{tool_name: "Bash", agent_type: "leonardo", permission_mode: $mode, cwd: $cwd, tool_input: {command: "cat .env"}}' \
        | (CLAUDE_CONFIG_DIR="$tmp/cfgwork" CLAUDE_PROJECT_DIR="$repo" HOME="$tmp/home" run_hook) \
        | jq -r '.hookSpecificOutput.permissionDecision // "none"')" == ask
  done
  printf '{}' >"$tmp/home/.claude/settings.json"
  check 'a moved config directory with no other file of the user in the way keeps allow for a read' \
    test "$(jq -cn '{tool_name: "Bash", agent_type: "leonardo", permission_mode: "default", cwd: "'"$repo"'", tool_input: {command: "git status"}}' \
      | (CLAUDE_CONFIG_DIR="$tmp/cfgwork" CLAUDE_PROJECT_DIR="$repo" HOME="$tmp/home" run_hook) \
      | jq -r '.hookSpecificOutput.permissionDecision // "none"')" == allow
  printf '{"permissions":{"allow":["Bash"]}}' >"$tmp/home/.claude/settings.json"

  if [[ -z "$(confinement_unavailable_reason)" ]]; then
    (cd "$repo" && HOME="$tmp/home" "$SCRIPT_PATH" exec leonardo -- "echo x > '$repo/written'" >/dev/null 2>&1)
    check 'the confinement refuses a write into the project' test ! -e "$repo/written"
    (cd "$repo" && HOME="$tmp/home" "$SCRIPT_PATH" exec leonardo -- "echo x > '$repo/.claude/run/brief'" >/dev/null 2>&1)
    check 'the confinement allows a write into .claude/run' test -e "$repo/.claude/run/brief"
    mkdir -p "$tmp/home"
    (cd "$repo" && HOME="$tmp/home" "$SCRIPT_PATH" exec leonardo -- "echo x > '$tmp/home/.gitconfig'" >/dev/null 2>&1)
    check 'the confinement refuses a write into the home directory' test ! -e "$tmp/home/.gitconfig"
    (cd "$repo" && HOME="$tmp/home" "$SCRIPT_PATH" exec leonardo -- "echo x > '$tmp/shared'" >/dev/null 2>&1)
    check 'the confinement refuses a write into the shared temporary directory' test ! -e "$tmp/shared"
    # shellcheck disable=SC2016
    check 'the confinement gives the command a private temporary directory' \
      env HOME="$tmp/home" "$SCRIPT_PATH" exec leonardo --project "$repo" -- 'echo x > "$TMPDIR/own" && test -s "$TMPDIR/own"'
  else
    printf 'ok    confinement checks skipped: %s (the fallback is covered by the Pest suite)\n' "$(confinement_unavailable_reason)"
  fi

  if [[ "$failures" -gt 0 ]]; then
    echo "agent-guard self-test: $failures failure(s)" >&2
    return 4
  fi
  echo 'agent-guard self-test: PASS'
  return 0
}

main() {
  case "${1:-}" in
  hook)
    # Claude Code reads any exit status other than 0 and 2 as a non-blocking error and runs the call unconfined. The hook
    # runs in a subshell, so a failure that ends the shell (an unbound variable) is a status too, and every status other
    # than 0 and 2 becomes 2.
    local status
    (run_hook)
    status=$?
    case "$status" in 0 | 2) return "$status" ;; esac
    hook_fail "the hook ended with status $status"
    return $?
    ;;
  exec)
    shift
    run_exec "$@"
    return $?
    ;;
  probe)
    [[ $# -le 2 ]] || { usage; return 64; }
    report_inactive "${2:-unknown}"
    return $?
    ;;
  preflight)
    shift
    run_preflight "$@"
    return $?
    ;;
  review-head)
    shift
    run_review_head "$@"
    return $?
    ;;
  esac
  if ! have_jq; then
    echo "$PROG: required tool not found: jq" >&2
    return 2
  fi
  case "${1:-}" in
  verify) run_verify ;;
  --self-test) self_test ;;
  *)
    usage
    return 1
    ;;
  esac
}

main "$@"
