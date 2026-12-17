#!/usr/bin/env bash
# check-install-current.sh — refuse to run a command on an installed copy of the
# command tree that differs from the package in vendor/pekral/ai-olympus.
#
# Why this exists
#   A Composer host project reads the command contracts and their shared
#   helpers from the installed copy (`.claude/commands`,
#   `.claude/command-support`, `.codex/commands`), never from vendor/. The
#   installer writes that copy only when it runs: the Composer plugin runs it
#   only with `extra.ai-olympus.auto-install: true`, and a project that calls the
#   installer from its own `post-update-cmd` script skips it on
#   `composer install`. After a `git pull` and a `composer install`, vendor/
#   holds the new package and the installed copy stays old. A command then runs
#   an old workflow that lacks a newer mandatory step, and nothing reports it.
#   This check compares the installed copy with vendor/ byte for byte before
#   the command starts, and fails closed on a difference.
#
# Scope
#   Only the command tree is compared: the public command files and the
#   `_shared` support tree. The installer keeps an edited rule, skill, or agent
#   file when it runs without `--force`, and it appends a section to every
#   installed SKILL.md, so those trees are not compared here.
#   A source file that is missing in the installed copy, or whose bytes differ,
#   is a difference. A file that exists only in the installed copy is not one.
#
# When the check applies
#   It compares only when its own command directory is a Composer installation:
#   `<root>/.claude/command-support` (Claude Code) or `<root>/.codex/commands`
#   (Codex). `<root>` comes from that path, never from the current directory.
#   It prints `skipped` and exits 0 when the command directory is another one
#   (a clone of this package, the native Claude Code plugin), or when `<root>`
#   has no vendor/pekral/ai-olympus/commands directory.
#
# Usage
#   check-install-current.sh [--package <dir>] [--commands <dir>]
#   check-install-current.sh --self-test
#
#   --package   the package directory (default: <root>/vendor/pekral/ai-olympus)
#   --commands  the installed command directory (default: the parent directory
#               of this script)
#
# Output (stdout)
#   `install-current: ok — <n> command files match <package>`, or
#   `install-current: skipped — <reason>`.
#   On a difference, stderr names each differing file (at most 20), the count,
#   and the command that repairs the copy.
#
# Exit codes
#   0  the installed copy matches the package, or the check does not apply
#   1  usage error
#   2  missing required tool (cmp)
#   3  the installed copy differs from the package: stop the command
set -euo pipefail

PROG="${0##*/}"
FIX_COMMAND='vendor/bin/ai-olympus install --force'
MAX_LISTED=20

usage() {
  cat >&2 <<'EOF'
Usage: check-install-current.sh [--package <dir>] [--commands <dir>]
       check-install-current.sh --self-test

Compares the installed command tree with vendor/pekral/ai-olympus/commands.
Exit 3 when they differ.
EOF
}

physical_dir() {
  (cd "$1" 2>/dev/null && pwd -P)
}

# Prints `<source>\t<installed>` for each pair of files to compare.
list_pairs() {
  local source_root="$1" support_root="$2" public_root="$3" path relative

  while IFS= read -r -d '' path; do
    relative="${path#"$source_root"/}"
    if [[ -z "$public_root" ]]; then
      printf '%s\t%s\n' "$path" "$support_root/$relative"
    elif [[ "$relative" == _shared/* ]]; then
      printf '%s\t%s\n' "$path" "$support_root/$relative"
    elif [[ "$relative" != */* && "$relative" == *.md ]]; then
      printf '%s\t%s\n' "$path" "$public_root/$relative"
    fi
  done < <(find "$source_root" -type f -print0 | LC_ALL=C sort -z)
}

check_install() {
  local package="" commands=""

  while [[ $# -gt 0 ]]; do
    case "$1" in
    --package | --commands)
      [[ $# -ge 2 && -n "$2" ]] || { usage; return 1; }
      if [[ "$1" == --package ]]; then package="$2"; else commands="$2"; fi
      shift 2
      ;;
    *)
      usage
      return 1
      ;;
    esac
  done

  [[ -n "$commands" ]] || commands="$(dirname "${BASH_SOURCE[0]}")/.."

  local installed_root root support_root public_root source_root
  if ! installed_root="$(physical_dir "$commands")"; then
    echo "$PROG: the installed command directory does not exist: $commands" >&2
    return 1
  fi

  # The project root comes from the installed path, never from the current directory, so a call
  # from a subdirectory compares the same files as a call from the root.
  case "$installed_root" in
  */.claude/command-support)
    root="${installed_root%/.claude/command-support}"
    support_root="$installed_root"
    public_root="$root/.claude/commands"
    ;;
  */.codex/commands)
    root="${installed_root%/.codex/commands}"
    support_root="$installed_root"
    public_root=""
    ;;
  *)
    echo "install-current: skipped — $commands is not a Composer installation of the commands"
    return 0
    ;;
  esac

  [[ -n "$package" ]] || package="$root/vendor/pekral/ai-olympus"
  if ! source_root="$(physical_dir "$package/commands")"; then
    echo "install-current: skipped — no ${package#"$root"/}/commands in this project"
    return 0
  fi

  local source installed compared=0
  local -a differing=()
  while IFS=$'\t' read -r source installed; do
    compared=$((compared + 1))
    if [[ ! -f "$installed" ]] || ! cmp -s "$source" "$installed"; then
      differing+=("${installed#"$root"/}")
    fi
  done < <(list_pairs "$source_root" "$support_root" "$public_root")

  if [[ "${#differing[@]}" -eq 0 ]]; then
    echo "install-current: ok — $compared command files match ${package#"$root"/}"
    return 0
  fi

  {
    echo "install-current: STALE — ${#differing[@]} of $compared installed command files differ from ${package#"$root"/}:"
    printf '  %s\n' "${differing[@]:0:$MAX_LISTED}"
    [[ "${#differing[@]}" -le "$MAX_LISTED" ]] || echo "  … and $((${#differing[@]} - MAX_LISTED)) more"
    echo "The command stops: it would run an old workflow. Run '$FIX_COMMAND' in the project root, then start the command again."
  } >&2
  return 3
}

SELF_TEST_TMP=""
# Reached only through `trap cleanup_self_test EXIT`; ShellCheck does not credit a trap as an
# invocation (SC2317, and SC2329 in 0.11), so both are suppressed.
# shellcheck disable=SC2317,SC2329
cleanup_self_test() {
  [[ -n "$SELF_TEST_TMP" ]] && rm -rf "$SELF_TEST_TMP"
  return 0
}

self_test() {
  local failures=0 script
  script="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/$PROG"
  SELF_TEST_TMP="$(mktemp -d)"
  trap cleanup_self_test EXIT
  local tmp
  tmp="$(cd "$SELF_TEST_TMP" && pwd -P)"

  expect() {
    local label="$1" dir="$2" expected_exit="$3" needle="$4" out actual
    shift 4
    set +e
    out="$(cd "$dir" && "$script" "$@" 2>&1)"
    actual=$?
    set -e
    if [[ "$actual" -ne "$expected_exit" || "$out" != *"$needle"* ]]; then
      printf 'FAIL  %-62s expected %s with "%s", got %s: %s\n' "$label" "$expected_exit" "$needle" "$actual" "$out" >&2
      failures=$((failures + 1))
      return 0
    fi
    printf 'ok    %-62s exit %s\n' "$label" "$actual"
  }

  local project="$tmp/project" package="$tmp/project/vendor/pekral/ai-olympus"
  mkdir -p "$package/commands/_shared/orchestration"
  printf 'review\n' >"$package/commands/report-code-review.md"
  printf 'flow v2\n' >"$package/commands/_shared/orchestration/review-only-mode.inc"
  printf 'gate v2\n' >"$package/commands/_shared/run-gate.sh"

  mkdir -p "$project/.claude/commands" "$project/.claude/command-support" "$project/.codex"
  cp "$package/commands/report-code-review.md" "$project/.claude/commands/"
  cp -R "$package/commands/_shared" "$project/.claude/command-support/_shared"
  cp -R "$package/commands" "$project/.codex/commands"

  expect 'a matching Claude Code copy passes' "$project" 0 'ok — 3 command files match' --commands .claude/command-support
  expect 'a matching Codex copy passes' "$project" 0 'ok — 3 command files match' --commands .codex/commands

  printf 'local note\n' >"$project/.claude/command-support/_shared/extra.inc"
  expect 'a file only in the installed copy is no difference' "$project" 0 'ok' --commands .claude/command-support

  printf 'flow v1\n' >"$project/.claude/command-support/_shared/orchestration/review-only-mode.inc"
  expect 'an older shared workflow stops the command' "$project" 3 '.claude/command-support/_shared/orchestration/review-only-mode.inc' --commands .claude/command-support
  expect 'the stop names the repair command' "$project" 3 "vendor/bin/ai-olympus install --force" --commands .claude/command-support
  cp "$package/commands/_shared/orchestration/review-only-mode.inc" "$project/.claude/command-support/_shared/orchestration/"

  rm "$project/.claude/commands/report-code-review.md"
  expect 'a missing public command stops the command' "$project" 3 '.claude/commands/report-code-review.md' --commands .claude/command-support
  cp "$package/commands/report-code-review.md" "$project/.claude/commands/"

  rm "$project/.codex/commands/_shared/run-gate.sh"
  expect 'a missing Codex helper stops the command' "$project" 3 '1 of 3 installed command files differ' --commands .codex/commands

  ln -s "$package/commands/_shared/run-gate.sh" "$project/.codex/commands/_shared/run-gate.sh"
  expect 'a symbolic-link install of the same file passes' "$project" 0 'ok' --commands .codex/commands

  expect 'a call from a subdirectory compares the same files' "$project/.claude" 0 'ok — 3 command files match vendor/pekral/ai-olympus' --commands command-support
  printf 'flow v1\n' >"$project/.codex/commands/_shared/orchestration/review-only-mode.inc"
  expect 'a call from a subdirectory still stops on a difference' "$project/.codex" 3 '.codex/commands/_shared/orchestration/review-only-mode.inc' --commands commands
  cp "$package/commands/_shared/orchestration/review-only-mode.inc" "$project/.codex/commands/_shared/orchestration/"

  expect 'the package itself is no installation' "$project" 0 'skipped — vendor/pekral/ai-olympus/commands is not a Composer installation' --commands vendor/pekral/ai-olympus/commands
  mkdir -p "$tmp/plugin/commands"
  expect 'a plugin command directory is skipped' "$project" 0 'skipped' --commands "$tmp/plugin/commands"

  mkdir -p "$tmp/bare/.claude/command-support"
  expect 'a project without the vendor package is skipped' "$tmp/bare" 0 'skipped — no vendor/pekral/ai-olympus/commands' --commands .claude/command-support

  expect 'a missing installed directory is a usage error' "$project" 1 'does not exist' --commands .claude/missing
  expect 'an unknown flag is a usage error' "$project" 1 'Usage' --nonsense

  if [[ "$failures" -gt 0 ]]; then
    echo "check-install-current self-test: $failures failure(s)" >&2
    return 4
  fi
  echo 'check-install-current self-test: PASS'
  return 0
}

if ! command -v cmp >/dev/null 2>&1; then
  echo "$PROG: required tool not found: cmp" >&2
  exit 2
fi

if [[ "${1:-}" == "--self-test" ]]; then
  self_test
  exit $?
fi

check_install "$@"
