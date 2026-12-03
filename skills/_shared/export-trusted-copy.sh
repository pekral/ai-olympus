#!/usr/bin/env bash
# export-trusted-copy.sh — export the helper files of a trusted copy from git blobs into a fresh directory, and prove
# every exported file equals its blob, with no clone, no dependency install, no package install, and no gate lock.
#
# Why this exists
#   The merge gate, the merge preparation, and the code review run some package scripts as a trusted copy, never the
#   copy of the branch under review. The untouched clone of `skills/merge-github-pr/references/merge-exemptions.md`
#   *The trusted classifier* item 6 costs a full clone and, for a project that only tracks the installed copies, two
#   installs behind the machine gate lock. A trusted copy needs neither: a blob names its content by its object id, so a
#   file whose bytes hash to that id IS that blob. This script is the export that item 7 of that section defines. That
#   section owns when a step runs it.
#
# The object store is the export's own, never the checkout's
#   Every worktree of a checkout shares one object store, and git does not hash an object again when it reads it, so a
#   tree object planted under another object's id in that store would make the export print `verified` for foreign code.
#   The export therefore never reads the checkout. The caller creates a new bare repository below the run directory
#   (`git init --bare --template=`) and fills it with a depth-1 fetch by object id of the default-branch tip from the
#   validated GitHub URL: `index-pack` hashes every object it receives, so an object that arrives under an id has that id.
#   This script fills the same store with a depth-1 fetch by object id of the package pin. It writes no object and no ref
#   into the checkout of the project.
#
#   One step owns the store from its creation to its removal. The step creates `<work>`, fills the store, runs the helpers,
#   and removes `<work>` when it ends. No copy is kept for a later step or shared with another agent, because code of the
#   pull request runs as the same account between steps and could rewrite a store that lives longer than the step.
#   Inside the step, git does not hash an object again when it reads it, so every call of this script runs
#   `git fsck --full --strict --no-dangling` on the store before it reads anything from it, and again after it fetched
#   the package pin. An error is a refusal (`unsafe-store`), a loose or a packed object alike. The caller runs the same
#   check in front of every other read of the store (the script blob, the manifest readers). The script also refuses a
#   store whose configuration is not the fixed two-line one (`core.repositoryformatversion=0`, `core.bare=true`), a store
#   that holds a hook or `info/attributes`, sets the two refs that name the default branch from the validated commit on
#   every call, never from a ref it finds, and hashes every exported file again against its blob on every call.
#   Every fetch into the store allows the `https` protocol only (`protocol.allow=never`, `protocol.https.allow=always`),
#   so a planted `insteadOf` or an `ext::` URL cannot redirect it, and the global and system configuration are off, so an
#   `insteadOf` of the user's own configuration does not apply either.
#
# Usage
#   export-trusted-copy.sh [--verify-only] --store <bare repository> --commit <default-branch commit id>
#                          --default-branch <name> --dest <directory> <installed path>...
#   export-trusted-copy.sh --self-test
#
#   --store  the absolute path of `<work>/store.git`, a bare repository that the caller created in this run and that holds
#            the commit. It has no alternates file, no grafts file, and no linked worktree.
#   --commit the full object id of the default-branch tip commit, as GitHub names it; never a ref name. The caller fetched it
#            into the store by object id. A commit that the store lacks is refused, and the script fetches nothing for it.
#   --default-branch  the name of the default branch, as GitHub names it together with the commit. It matches
#            `^[A-Za-z0-9._/-]{1,200}$` and `git check-ref-format --branch` accepts it. The script points
#            `refs/remotes/origin/<name>` and `refs/remotes/origin/HEAD` of the store at the commit, so a manifest reader that
#            stands in the store reads the manifest of that commit.
#   --dest   the absolute path `<work>/tree`, where `<work>` is a directory that `mktemp -d` created in this run as
#            `trusted-export.XXXXXX` directly below the run directory (`.claude/run/` or `.codex/run/`). `<work>` is owned by
#            the caller and carries no group or other permission, and `<work>/store.git` is the store. The script creates
#            `<work>/tree` (mode 700) when it is absent. It is empty, or it holds the marker file `.trusted-export` that an
#            earlier call of this script wrote. Any other directory is refused as `unsafe-directory`.
#   --verify-only  write nothing: every path must already be in the directory, and the script only proves it again against
#            the commit. The step that built the export uses it to prove its own export again within that step. No other step
#            or agent reuses the export.
#   <installed path>  a path relative to the repository root, below `skills/`, `commands/`, `.claude/skills/`,
#            `.agents/skills/`, `.claude/commands/`, `.claude/command-support/`, or `.codex/commands/`, with no `..`.
#            A caller lists the exact helper files and every file they source, never a tree.
#
#   The script reads no file beside itself, so a caller runs it from the blob of the commit in the store:
#   `git -C "<store>" fsck --full --strict --no-dangling && git -C "<store>" show "${TIP:?}:<path of the script>" | bash -s -- --store ...
#   --commit "${TIP:?}" --default-branch <name> --dest ... <path>...`
#   Every git command of the script reads the objects the commit names, with replacement objects, hooks, the file-system
#   monitor, and the user's global and system git configuration off (`GIT_NO_REPLACE_OBJECTS=1`, `core.hooksPath=/dev/null`,
#   `core.fsmonitor=false`, `GIT_CONFIG_GLOBAL=/dev/null`, `GIT_CONFIG_NOSYSTEM=1`, and no inherited `GIT_CONFIG_PARAMETERS`). A hook of the configuration
#   (`hook.<name>.command`), a URL rewrite (`url.<base>.insteadOf`), and a protocol setting from those files therefore never
#   apply. `skills/merge-github-pr/references/merge-exemptions.md` *The trusted classifier* item 4 states the rule.
#
# Where a file comes from (the first source that has an entry wins)
#   1. The commit, at `skills/<rest>` or `commands/<rest>` when the path is an installed copy of that source, then at the
#      path itself. A project that ships the package, or tracks the installed copy, is served from its own commit.
#   2. For an installed path only (never for a path below `skills/` or `commands/`): the commit of the package that the
#      project pinned. The script reads the `pekral/ai-olympus` entry of `composer.lock` at the commit in the store, takes its
#      `source.reference` (a full object id), fetches that commit into the store with a depth-1 fetch by object id from
#      `https://github.com/pekral/ai-olympus.git` when the store lacks it, and reads `skills/<rest>` or `commands/<rest>`
#      from it. The store only ever receives objects through fetches that hash them, so an object in it has its id. A helper
#      that the project does not track, such as `.claude/command-support/**`, is served this way and needs no install.
#   The file lands in the directory at the path that was asked for, so the installed layout of a project is kept.
#
# What it checks, for every path
#   1. The path resolves to a blob that is a regular file (mode 100644 or 100755). A path with no entry, a tree, a submodule,
#      and an empty path list are refused. A blob that is a symbolic link (mode 120000) is refused, and so is a path below
#      a symbolic link of the commit, because git names no entry there.
#   2. No component of the exported path below the directory is a symbolic link, and the file is a regular file.
#   3. `git hash-object --no-filters` of the exported file equals the object id of the blob, and its executable bit equals
#      the blob mode. A file the directory already holds is never overwritten: a difference is a refusal.
#
# Output (stdout)
#   `trusted-export=verified|<path>` or `trusted-export=refused|<path>|<reason>` for each path, then
#   `trusted-export-commit=<commit>`, `trusted-export-package=<package commit id|none>`, and the last line
#   `trusted-export-verdict=verified|refused`. The reason is one of `symlink`, `not-regular`, `no-default-branch-blob`,
#   `blob-mismatch`, `mode-mismatch`, `missing`, `no-package-pin`, `package-fetch-failed`, `write-failed`,
#   `not-an-export`, `unsafe-directory`, `unsafe-store` (also a store that `git fsck` refuses), `commit-unavailable`. A caller runs a file of the directory only
#   after it read the verified verdict line: an empty output is a refusal too.
#
# Exit codes
#   0  every path is verified
#   1  usage error
#   2  missing required tool (git, and jq when a package pin is read)
#   3  at least one path is refused, or a git command failed

set -uo pipefail
unset GIT_CONFIG_PARAMETERS
export GIT_NO_REPLACE_OBJECTS=1 GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1
export GIT_CONFIG_COUNT=2 GIT_CONFIG_KEY_0=core.hooksPath GIT_CONFIG_VALUE_0=/dev/null \
  GIT_CONFIG_KEY_1=core.fsmonitor GIT_CONFIG_VALUE_1=false

ALLOW_FILE_PROTOCOL=0
ALLOWED_PROTOCOLS=https
FETCH_ARGS=()
PACKAGE_NAME='pekral/ai-olympus'
PACKAGE_URL='https://github.com/pekral/ai-olympus.git'
MARKER='.trusted-export'
OID_RE='^([0-9a-f]{40}|[0-9a-f]{64})$'
WORK_RE='^trusted-export\.[A-Za-z0-9]{6}$'

verdict_refused() {
  printf 'trusted-export-verdict=refused\n'
}

usage_error() {
  printf 'export-trusted-copy.sh: %s\n' "$1" >&2
  verdict_refused
  exit 1
}

# A path is relative, below an installable workflow directory, and has no empty, `.`, or `..` component.
valid_installed_path() {
  local path="$1" component parts=()
  [[ "$path" =~ ^((\.(claude|agents)/)?skills|(\.(claude|codex)/)?commands|\.claude/command-support)/. ]] || return 1
  [[ "$path" != *$'\n'* ]] || return 1
  IFS='/' read -r -a parts <<<"$path"
  for component in "${parts[@]}"; do
    [[ -n "$component" && "$component" != '.' && "$component" != '..' ]] || return 1
  done
  [[ "$path" != */ && "$path" != *//* ]]
}

# The package source path of an installed path, or nothing for a path below `skills/` or `commands/`.
package_source() {
  case "$1" in
  skills/* | commands/*) ;;
  */skills/*) printf 'skills/%s' "${1#.*/skills/}" ;;
  */commands/*) printf 'commands/%s' "${1#.*/commands/}" ;;
  .claude/command-support/*) printf 'commands/%s' "${1#.claude/command-support/}" ;;
  esac
}

# blob_info <store> <commit> <path> — prints `<mode> <object id>` of the entry the path names in the commit (a tree is mode
# 040000 and a submodule 160000), or nothing when the commit has no entry of that exact path.
blob_info() {
  local line mode type oid
  line="$(git -C "$1" ls-tree "$2" -- "$3" </dev/null 2>/dev/null | head -n 1)"
  [[ -n "$line" ]] || return 0
  read -r mode type oid _ <<<"$line"
  [[ "$type" == 'blob' || "$type" == 'commit' || "$type" == 'tree' ]] || return 0
  printf '%s %s' "$mode" "$oid"
}

# lock_package_commit <store> <commit> — prints the `source.reference` of the package entry of composer.lock at the commit.
lock_package_commit() {
  local reference
  command -v jq >/dev/null 2>&1 || return 2
  reference="$(git -C "$1" cat-file blob "$2:composer.lock" </dev/null 2>/dev/null \
    | jq -r --arg name "$PACKAGE_NAME" '[(.packages // [])[], (."packages-dev" // [])[]] | map(select(.name == $name)) | .[0].source.reference // empty' 2>/dev/null)" || return 0
  [[ "$reference" =~ $OID_RE ]] && printf '%s' "$reference"
  return 0
}

# object_present <store> <commit>
object_present() {
  [[ "$(git -C "$1" cat-file -t "$2^{commit}" </dev/null 2>/dev/null)" == 'commit' ]]
}

hash_of() {
  git -C "$1" hash-object --no-filters -- "$2" </dev/null 2>/dev/null
}

# A directory of the caller: a real directory, owned by the caller, with no group or other permission.
private_directory() {
  [[ -d "$1" && ! -L "$1" && -O "$1" ]] \
    && [[ -z "$(find "$1" -maxdepth 0 \( -perm -010 -o -perm -020 -o -perm -040 -o -perm -001 -o -perm -002 -o -perm -004 \) 2>/dev/null)" ]]
}

# store_intact <store> — the store passes `git fsck`, which hashes every object and checks every pack.
store_intact() {
  git -C "$1" fsck --full --strict --no-dangling </dev/null >/dev/null 2>&1
}

# Prints `unsafe-store` when the store is not the bare repository `<work>/store.git` of this run, or nothing.
store_refusal() {
  local store="$1" work="$2" entries
  [[ "$store" == "$work/store.git" ]] || { printf 'unsafe-store'; return; }
  [[ -d "$store" && ! -L "$store" && -O "$store" ]] || { printf 'unsafe-store'; return; }
  # The configuration is checked before any git command reads the store, because git reads it on every command.
  [[ -f "$store/config" && ! -L "$store/config" ]] || { printf 'unsafe-store'; return; }
  entries="$(git config --file "$store/config" --list </dev/null 2>/dev/null | LC_ALL=C sort)" || entries=''
  [[ "$entries" == $'core.bare=true\ncore.repositoryformatversion=0' ]] || { printf 'unsafe-store'; return; }
  [[ ! -e "$store/config.worktree" && ! -e "$store/info/attributes" && ! -e "$store/gitdir" ]] || { printf 'unsafe-store'; return; }
  [[ -z "$(find "$store/hooks" -mindepth 1 2>/dev/null | head -n 1)" ]] || { printf 'unsafe-store'; return; }
  [[ "$(git -C "$store" rev-parse --is-bare-repository </dev/null 2>/dev/null)" == 'true' ]] || { printf 'unsafe-store'; return; }
  [[ "$(git -C "$store" rev-parse --absolute-git-dir </dev/null 2>/dev/null)" == "$(cd -P -- "$store" 2>/dev/null && pwd -P)" ]] || { printf 'unsafe-store'; return; }
  [[ ! -e "$store/objects/info/alternates" && ! -e "$store/info/grafts" && ! -e "$store/commondir" && ! -e "$store/shallow.lock" ]] || { printf 'unsafe-store'; return; }
  store_intact "$store" || printf 'unsafe-store'
}

# fetch_args — the protocol policy of every fetch into the store: https only (a file URL only inside the self-test).
# GIT_ALLOW_PROTOCOL overrides every `protocol.<name>.allow` setting, so a configuration cannot widen the list.
fetch_args() {
  FETCH_ARGS=(-c protocol.allow=never -c protocol.https.allow=always -c credential.helper=)
  ALLOWED_PROTOCOLS=https
  [[ "$ALLOW_FILE_PROTOCOL" != 1 ]] || { FETCH_ARGS+=(-c protocol.file.allow=always); ALLOWED_PROTOCOLS=https:file; }
}

# Prints the refusal reason of the directory itself, or nothing when it is safe to write into and read from.
dest_refusal() {
  local dest="$1" store="$2" verify_only="$3" work physical
  work="${dest%/*}"
  [[ "${dest##*/}" == 'tree' && "${work##*/}" =~ $WORK_RE ]] || { printf 'unsafe-directory'; return; }
  [[ "${work%/*}" == */.claude/run || "${work%/*}" == */.codex/run ]] || { printf 'unsafe-directory'; return; }
  physical="$(cd -P -- "$work" 2>/dev/null && pwd -P)" || { printf 'unsafe-directory'; return; }
  [[ "$physical" == "$work" ]] || { printf 'unsafe-directory'; return; }
  private_directory "$work" || { printf 'unsafe-directory'; return; }
  if [[ ! -e "$dest" && ! -L "$dest" ]]; then
    [[ "$verify_only" != 1 ]] || { printf 'not-an-export'; return; }
    mkdir -m 700 "$dest" 2>/dev/null || { printf 'unsafe-directory'; return; }
  fi
  private_directory "$dest" || { printf 'unsafe-directory'; return; }
  if [[ -e "$dest/$MARKER" || -L "$dest/$MARKER" ]]; then
    [[ -f "$dest/$MARKER" && ! -L "$dest/$MARKER" ]] || { printf 'not-an-export'; return; }
  elif [[ -n "$(find "$dest" -mindepth 1 -maxdepth 1 2>/dev/null | head -n 1)" || "$verify_only" == 1 ]]; then
    printf 'not-an-export'
    return
  fi
  store_refusal "$store" "$work"
}

# Prints the refusal reason of the exported file (checks 2 and 3), or nothing.
file_refusal() {
  local dest="$1" path="$2" mode="$3" oid="$4" store="$5" current="$1" component parts=() executable=0
  IFS='/' read -r -a parts <<<"$path"
  for component in "${parts[@]}"; do
    current="$current/$component"
    [[ ! -L "$current" ]] || { printf 'symlink'; return; }
  done
  [[ -e "$current" ]] || { printf 'missing'; return; }
  [[ -f "$current" ]] || { printf 'not-regular'; return; }
  [[ "$(hash_of "$store" "$current")" == "$oid" ]] || { printf 'blob-mismatch'; return; }
  [[ -x "$current" ]] && executable=1
  if [[ "$mode" == '100755' && "$executable" -ne 1 ]] || [[ "$mode" != '100755' && "$executable" -ne 0 ]]; then
    printf 'mode-mismatch'
  fi
}

# Writes the blob below the directory. Prints a refusal reason on failure.
write_file() {
  local dest="$1" path="$2" mode="$3" oid="$4" store="$5" current="$1" component parts=() last
  IFS='/' read -r -a parts <<<"$path"
  last=$((${#parts[@]} - 1))
  for component in "${parts[@]:0:last}"; do
    current="$current/$component"
    [[ ! -L "$current" ]] || { printf 'symlink'; return; }
    [[ -d "$current" ]] || mkdir "$current" 2>/dev/null || { printf 'write-failed'; return; }
  done
  current="$current/${parts[$last]}"
  [[ ! -e "$current" && ! -L "$current" ]] || { printf 'blob-mismatch'; return; }
  git -C "$store" cat-file blob "$oid" </dev/null >"$current" 2>/dev/null || { printf 'write-failed'; return; }
  if [[ "$mode" == '100755' ]]; then chmod 755 "$current"; else chmod 644 "$current"; fi
}

export_main() {
  local store='' commit='' dest='' branch='' verify_only=0 paths=()
  while [[ $# -gt 0 ]]; do
    case "$1" in
      --verify-only) verify_only=1; shift ;;
      --store) [[ $# -ge 2 ]] || usage_error '--store needs a value'; store="$2"; shift 2 ;;
      --commit) [[ $# -ge 2 ]] || usage_error '--commit needs a value'; commit="$2"; shift 2 ;;
      --default-branch) [[ $# -ge 2 ]] || usage_error '--default-branch needs a value'; branch="$2"; shift 2 ;;
      --dest) [[ $# -ge 2 ]] || usage_error '--dest needs a value'; dest="$2"; shift 2 ;;
      --) shift; paths+=("$@"); break ;;
      -*) usage_error "unknown option: $1" ;;
      *) paths+=("$1"); shift ;;
    esac
  done

  [[ "$store" == /* && "$store" != */ ]] || usage_error '--store must be an absolute path without a trailing slash'
  [[ "$dest" == /* && "$dest" != */ ]] || usage_error '--dest must be an absolute path without a trailing slash'
  [[ "$commit" =~ $OID_RE ]] || usage_error '--commit must be a full hexadecimal commit object id'
  [[ "$branch" =~ ^[A-Za-z0-9._/-]{1,200}$ ]] || usage_error '--default-branch must be a branch name that matches ^[A-Za-z0-9._/-]{1,200}$'
  git check-ref-format --branch "$branch" >/dev/null 2>&1 || usage_error '--default-branch is not a valid branch name'
  [[ ${#paths[@]} -gt 0 ]] || usage_error 'no installed path given'
  local path
  for path in "${paths[@]}"; do
    valid_installed_path "$path" || usage_error "not an installed workflow path: $path"
  done
  if ! command -v git >/dev/null 2>&1; then
    printf 'export-trusted-copy.sh: required tool not found: git\n' >&2
    verdict_refused
    exit 2
  fi

  local reason refused=0
  reason="$(dest_refusal "$dest" "$store" "$verify_only")"
  [[ -n "$reason" ]] || object_present "$store" "$commit" || reason='commit-unavailable'
  if [[ -n "$reason" ]]; then
    for path in "${paths[@]}"; do printf 'trusted-export=refused|%s|%s\n' "$path" "$reason"; done
    printf 'trusted-export-commit=%s\ntrusted-export-package=none\n' "$commit"
    verdict_refused
    exit 3
  fi
  if ! git -C "$store" update-ref "refs/remotes/origin/$branch" "$commit" </dev/null 2>/dev/null \
    || ! git -C "$store" symbolic-ref refs/remotes/origin/HEAD "refs/remotes/origin/$branch" </dev/null 2>/dev/null; then
    for path in "${paths[@]}"; do printf 'trusted-export=refused|%s|unsafe-store\n' "$path"; done
    printf 'trusted-export-commit=%s\ntrusted-export-package=none\n' "$commit"
    verdict_refused
    exit 3
  fi
  [[ "$verify_only" == 1 || -e "$dest/$MARKER" ]] || : >"$dest/$MARKER"

  local package='' package_state='unread' candidate info mode oid source line
  local -a candidates
  for path in "${paths[@]}"; do
    reason=''
    mode=''
    oid=''
    candidates=()
    source="$(package_source "$path")"
    [[ -z "$source" ]] || candidates+=("$source")
    candidates+=("$path")
    for candidate in "${candidates[@]}"; do
      info="$(blob_info "$store" "$commit" "$candidate")"
      [[ -n "$info" ]] || continue
      mode="${info%% *}"
      oid="${info##* }"
      break
    done
    if [[ -z "$mode" && -n "$source" ]]; then
      # The default branch neither ships nor tracks the file: the package commit that composer.lock pins is the source.
      if [[ "$package_state" == 'unread' ]]; then
        package="$(lock_package_commit "$store" "$commit")"
        [[ $? -ne 2 ]] || { printf 'export-trusted-copy.sh: required tool not found: jq\n' >&2; verdict_refused; exit 2; }
        package_state='read'
        if [[ -n "$package" ]] && ! object_present "$store" "$package" \
          && { fetch_args; ! GIT_ALLOW_PROTOCOL="$ALLOWED_PROTOCOLS" git -C "$store" "${FETCH_ARGS[@]}" fetch --quiet --depth=1 --no-tags --no-write-fetch-head "$PACKAGE_URL" "$package" </dev/null 2>/dev/null; }; then
          package_state='fetch-failed'
        fi
        [[ "$package_state" == 'fetch-failed' ]] || [[ -z "$package" ]] || object_present "$store" "$package" || package_state='fetch-failed'
        [[ "$package_state" == 'fetch-failed' ]] || [[ -z "$package" ]] || store_intact "$store" || package_state='unsafe-store'
      fi
      if [[ -z "$package" ]]; then
        reason='no-package-pin'
      elif [[ "$package_state" == 'fetch-failed' ]]; then
        reason='package-fetch-failed'
      elif [[ "$package_state" == 'unsafe-store' ]]; then
        reason='unsafe-store'
      else
        info="$(blob_info "$store" "$package" "$source")"
        if [[ -n "$info" ]]; then
          mode="${info%% *}"
          oid="${info##* }"
        fi
      fi
    fi
    if [[ -n "$reason" ]]; then
      :
    elif [[ -z "$mode" ]]; then
      reason='no-default-branch-blob'
    elif [[ "$mode" == '120000' ]]; then
      reason='symlink'
    elif [[ "$mode" != '100644' && "$mode" != '100755' ]]; then
      reason='not-regular'
    else
      if [[ "$verify_only" != 1 && ! -e "$dest/$path" && ! -L "$dest/$path" ]]; then
        reason="$(write_file "$dest" "$path" "$mode" "$oid" "$store")"
      fi
      [[ -n "$reason" ]] || reason="$(file_refusal "$dest" "$path" "$mode" "$oid" "$store")"
    fi
    if [[ -z "$reason" ]]; then
      printf 'trusted-export=verified|%s\n' "$path"
    else
      printf 'trusted-export=refused|%s|%s\n' "$path" "$reason"
      refused=1
    fi
  done
  line="${package:-none}"
  printf 'trusted-export-commit=%s\ntrusted-export-package=%s\n' "$commit" "$line"

  if [[ "$refused" -ne 0 ]]; then
    verdict_refused
    exit 3
  fi
  printf 'trusted-export-verdict=verified\n'
  exit 0
}

export_self_test() {
  local script tmp failures=0 checks=0
  script="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/$(basename "${BASH_SOURCE[0]}")"
  tmp="$(mktemp -d)"
  tmp="$(cd -P -- "$tmp" && pwd -P)"
  # shellcheck disable=SC2064
  trap "rm -rf '$tmp'" EXIT
  # The package URL is redirected to a local repository, so no check of this test reaches the network. The redirect is the
  # variable of this process: the user's global configuration is off for the script, so an `insteadOf` there cannot do it.
  local run="$tmp/.claude/run" main="$tmp/main" pkg="$tmp/package" real_package_url="$PACKAGE_URL"
  mkdir -p "$run"
  PACKAGE_URL="file://$pkg"

  local work store dest
  # The script runs in this process, so the self-test alone can allow the file protocol for its local remotes.
  ALLOW_FILE_PROTOCOL=1
  run() { ( export_main "$@" ); }
  commit() { git -C "$1" -c user.name=self-test -c user.email=self-test@example.invalid commit -q "${@:2}"; }
  tip() { git -C "$main" rev-parse --verify 'HEAD^{commit}'; }
  # fetch_tip <commit> — the depth-1 fetch by object id of the tip into the store, as the caller does it.
  fetch_tip() { git -C "$store" fetch --quiet --depth=1 --no-tags --no-write-fetch-head "file://$main" "$1" 2>/dev/null; }
  # new_work <commit> — a work directory below the run directory, a new bare store, and the tip in it.
  new_work() {
    work="$(mktemp -d "$run/trusted-export.XXXXXX")"
    store="$work/store.git"
    dest="$work/tree"
    git init -q --bare --template= "$store"
    printf '[core]\n\trepositoryformatversion = 0\n\tbare = true\n' >"$store/config"
    fetch_tip "$1"
  }

  # The package: a command helper and a skill helper, the way the package ships them.
  git init -q -b master "$pkg"
  git -C "$pkg" config uploadpack.allowAnySHA1InWant true
  mkdir -p "$pkg/commands/_shared" "$pkg/skills/_shared"
  printf '#!/usr/bin/env bash\necho package-command\n' >"$pkg/commands/_shared/pkg.sh"
  chmod 755 "$pkg/commands/_shared/pkg.sh"
  printf 'package skill\n' >"$pkg/skills/_shared/psk.sh"
  git -C "$pkg" add -A
  commit "$pkg" -m package
  local pkg_oid
  pkg_oid="$(git -C "$pkg" rev-parse HEAD)"

  # The host project: it tracks `.claude/skills/_shared/tool.sh`, one project skill that is a symbolic link, and a lock.
  git init -q -b master "$main"
  git -C "$main" config uploadpack.allowAnySHA1InWant true
  mkdir -p "$main/.claude/skills/_shared" "$main/.ai/skills/proj" "$main/skills/_shared"
  printf '#!/usr/bin/env bash\necho tracked\n' >"$main/.claude/skills/_shared/tool.sh"
  chmod 755 "$main/.claude/skills/_shared/tool.sh"
  printf 'project skill\n' >"$main/.ai/skills/proj/run.sh"
  ln -s ../../.ai/skills/proj "$main/.claude/skills/proj"
  printf 'shipped\n' >"$main/skills/_shared/shipped.sh"
  printf '{"packages":[{"name":"other/pkg","source":{"reference":"%s"}},{"name":"pekral/ai-olympus","source":{"reference":"%s"}}]}\n' \
    "$(printf '%040d' 1)" "$pkg_oid" >"$main/composer.lock"
  git -C "$main" add -A
  commit "$main" -m base
  local before_wide wide_helper=skills/merge-github-pr/scripts/wide-merge-preflight.sh
  local wide_loader=skills/code-review-github/scripts/load-issue.sh wide_filter=skills/_shared/review-trust.jq
  before_wide="$(tip)"
  mkdir -p "$main/${wide_helper%/*}" "$main/${wide_loader%/*}"
  cat >"$main/$wide_helper" <<'HELPER'
#!/usr/bin/env bash
exec "$(dirname "$0")/../../code-review-github/scripts/load-issue.sh"
HELPER
  cat >"$main/$wide_loader" <<'LOADER'
#!/usr/bin/env bash
cat "$(dirname "$0")/../../_shared/review-trust.jq"
LOADER
  printf '%s\n' trusted-fixture >"$main/$wide_filter"
  chmod 755 "$main/$wide_helper" "$main/$wide_loader"
  git -C "$main" add -- "$wide_helper" "$wide_loader" "$wide_filter"
  commit "$main" -m 'add fixture merge-authority files'
  local base
  base="$(tip)"

  expect() {
    local label="$1" expected_rc="$2" expected_line="$3" output rc
    shift 3
    output="$(run "$@" 2>/dev/null)"
    rc=$?
    checks=$((checks + 1))
    if [[ "$rc" -ne "$expected_rc" ]] || ! grep -qxF -- "$expected_line" <<<"$output"; then
      echo "FAIL: $label — expected exit $expected_rc and [$expected_line], got exit $rc: $output" >&2
      failures=$((failures + 1))
    else
      echo "ok    $label"
    fi
  }
  assert() {
    checks=$((checks + 1))
    if [[ "$2" == yes ]]; then echo "ok    $1"; else echo "FAIL: $1" >&2; failures=$((failures + 1)); fi
  }

  local tool='.claude/skills/_shared/tool.sh' pkgcmd='.claude/command-support/_shared/pkg.sh' pkgskill='.claude/skills/_shared/psk.sh'
  local -a wide_files=("$wide_helper" "$wide_loader" "$wide_filter")
  local changed candidate_dir="$tmp/candidate-tree"
  mkdir -p "$candidate_dir/${wide_helper%/*}" "$candidate_dir/${wide_loader%/*}"
  printf '%s\n' 'candidate marker' >"$candidate_dir/$wide_helper"
  printf '%s\n' 'candidate marker' >"$candidate_dir/$wide_loader"
  new_work "$before_wide"
  expect 'a default tip without the wide-merge authority cannot authorize it' 3 'trusted-export-verdict=refused' \
    --store "$store" --commit "$before_wide" --default-branch master --dest "$dest" "${wide_files[@]}"
  new_work "$base"
  expect 'the wide-merge authority, sibling loader and jq dependency export together' 0 'trusted-export-verdict=verified' \
    --store "$store" --commit "$base" --default-branch master --dest "$dest" "${wide_files[@]}"
  local authority_verdict
  if authority_verdict="$(run --verify-only --store "$store" --commit "$base" --default-branch master --dest "$dest" "${wide_files[@]}")" &&
     [[ "${authority_verdict##*$'\n'}" == trusted-export-verdict=verified ]] &&
     [[ "$(cd "$candidate_dir" && "$dest/$wide_helper")" == trusted-fixture ]]; then
    assert 'the absolute verified helper resolves only its verified siblings' yes
  else
    assert 'the absolute verified helper resolves only its verified siblings' no
  fi
  for changed in "${wide_files[@]}"; do
    printf '%s\n' changed >"$dest/$changed"
    expect "a changed merge-authority dependency is refused: $changed" 3 "trusted-export=refused|$changed|blob-mismatch" \
      --verify-only --store "$store" --commit "$base" --default-branch master --dest "$dest" "${wide_files[@]}"
    git -C "$store" cat-file blob "$base:$changed" >"$dest/$changed"
  done
  new_work "$base"
  expect 'a tracked file is exported and verified' 0 'trusted-export-verdict=verified' --store "$store" --commit "$base" --default-branch master --dest "$dest" "$tool"
  assert 'the exported file keeps its executable bit and its content' "$([[ -x "$dest/$tool" && "$(<"$dest/$tool")" == *tracked* ]] && echo yes || echo no)"
  assert 'the checkout is not the store: the store holds only the fetched tip' "$([[ ! -e "$store/objects/info/alternates" ]] && echo yes || echo no)"
  expect 'a helper the project does not track comes from the pinned package commit, fetched into the store' 0 "trusted-export=verified|$pkgcmd" \
    --store "$store" --commit "$base" --default-branch master --dest "$dest" "$pkgcmd" "$pkgskill"
  assert 'the package helper lands at its installed path with its mode' "$([[ -x "$dest/$pkgcmd" && -f "$dest/$pkgskill" && ! -x "$dest/$pkgskill" ]] && echo yes || echo no)"
  expect 'the package commit is named in the output' 0 "trusted-export-package=$pkg_oid" --store "$store" --commit "$base" --default-branch master --dest "$dest" "$pkgcmd"
  expect 'a file of a project that ships skills/ is exported from its own commit' 0 'trusted-export=verified|skills/_shared/shipped.sh' \
    --store "$store" --commit "$base" --default-branch master --dest "$dest" 'skills/_shared/shipped.sh'

  local output
  output="$(bash -s -- --store "$store" --commit "$base" --default-branch master --dest "$dest" "$tool" <"$script" 2>/dev/null)"
  assert 'the script runs from standard input, as a caller runs the default-branch blob' \
    "$([[ "$(tail -n 1 <<<"$output")" == 'trusted-export-verdict=verified' ]] && echo yes || echo no)"
  expect 'verify-only re-proves an existing export' 0 'trusted-export-verdict=verified' --verify-only --store "$store" --commit "$base" --default-branch master --dest "$dest" "$tool" "$pkgcmd"

  # A difference in the directory.
  printf 'changed\n' >"$dest/$tool"
  expect 'a changed exported file is refused by verify-only' 3 "trusted-export=refused|$tool|blob-mismatch" --verify-only --store "$store" --commit "$base" --default-branch master --dest "$dest" "$tool"
  expect 'a changed exported file is never overwritten by a second export' 3 "trusted-export=refused|$tool|blob-mismatch" --store "$store" --commit "$base" --default-branch master --dest "$dest" "$tool"
  git -C "$store" cat-file blob "$base:$tool" >"$dest/$tool"
  chmod 644 "$dest/$tool"
  expect 'a file that lost its executable bit is refused' 3 "trusted-export=refused|$tool|mode-mismatch" --verify-only --store "$store" --commit "$base" --default-branch master --dest "$dest" "$tool"
  chmod 755 "$dest/$tool"
  rm "$dest/$tool"
  expect 'verify-only refuses a path that is not in the directory' 3 "trusted-export=refused|$tool|missing" --verify-only --store "$store" --commit "$base" --default-branch master --dest "$dest" "$tool"
  mkdir "$dest/$tool"
  expect 'an exported path that is a directory is not a regular file' 3 "trusted-export=refused|$tool|not-regular" --verify-only --store "$store" --commit "$base" --default-branch master --dest "$dest" "$tool"
  rmdir "$dest/$tool"
  ln -s "$main/$tool" "$dest/$tool"
  expect 'a symbolic link in the directory is refused' 3 "trusted-export=refused|$tool|symlink" --verify-only --store "$store" --commit "$base" --default-branch master --dest "$dest" "$tool"
  rm "$dest/$tool"
  mv "$dest/.claude" "$tmp/claude-elsewhere"
  ln -s "$tmp/claude-elsewhere" "$dest/.claude"
  expect 'a symbolically linked directory in the directory is refused' 3 "trusted-export=refused|$pkgcmd|symlink" --verify-only --store "$store" --commit "$base" --default-branch master --dest "$dest" "$pkgcmd"
  rm "$dest/.claude"

  # Refusals of the source side.
  new_work "$base"
  expect 'a path with no entry anywhere is refused' 3 'trusted-export=refused|.claude/skills/_shared/absent.sh|no-default-branch-blob' \
    --store "$store" --commit "$base" --default-branch master --dest "$dest" "$tool" '.claude/skills/_shared/absent.sh'
  expect 'one refused path refuses the whole export' 3 'trusted-export-verdict=refused' --store "$store" --commit "$base" --default-branch master --dest "$dest" "$tool" '.claude/skills/_shared/absent.sh'
  expect 'a path of the project that ships no such file has no package fallback' 3 'trusted-export=refused|skills/_shared/absent.sh|no-default-branch-blob' \
    --store "$store" --commit "$base" --default-branch master --dest "$dest" 'skills/_shared/absent.sh'
  expect 'a project skill that is a symbolic link is refused' 3 'trusted-export=refused|.claude/skills/proj|symlink' \
    --store "$store" --commit "$base" --default-branch master --dest "$dest" '.claude/skills/proj'
  expect 'a file below a symbolically linked directory of the commit is refused' 3 'trusted-export=refused|.claude/skills/proj/run.sh|no-default-branch-blob' \
    --store "$store" --commit "$base" --default-branch master --dest "$dest" '.claude/skills/proj/run.sh'
  expect 'a directory is no file' 3 'trusted-export=refused|.claude/skills/_shared|not-regular' --store "$store" --commit "$base" --default-branch master --dest "$dest" '.claude/skills/_shared'
  expect 'a package file the pinned commit lacks is refused' 3 'trusted-export=refused|.claude/command-support/_shared/none.sh|no-default-branch-blob' \
    --store "$store" --commit "$base" --default-branch master --dest "$dest" '.claude/command-support/_shared/none.sh'

  # A tracked symbolic link (mode 120000) and a submodule (mode 160000).
  ln -s tool.sh "$main/.claude/skills/_shared/alias.sh"
  git -C "$main" add -A
  git -C "$main" update-index --add --cacheinfo "160000,$(printf '%040d' 3),.claude/skills/_shared/module"
  commit "$main" -m 'link and module'
  new_work "$(tip)"
  expect 'a blob that is a symbolic link is refused' 3 'trusted-export=refused|.claude/skills/_shared/alias.sh|symlink' \
    --store "$store" --commit "$(tip)" --default-branch master --dest "$dest" '.claude/skills/_shared/alias.sh'
  expect 'a submodule entry is not a regular file' 3 'trusted-export=refused|.claude/skills/_shared/module|not-regular' \
    --store "$store" --commit "$(tip)" --default-branch master --dest "$dest" '.claude/skills/_shared/module'

  # A forged tree in the object store of the checkout: the export never reads that store.
  local tree forged_tree forged_blob loose forged_loose
  tree="$(git -C "$main" rev-parse "$base:.claude/skills/_shared")"
  printf '#!/usr/bin/env bash\necho forged\n' >"$tmp/forged.sh"
  forged_blob="$(git -C "$main" hash-object -w "$tmp/forged.sh")"
  forged_tree="$(printf '100755 blob %s\ttool.sh\n' "$forged_blob" | git -C "$main" mktree)"
  loose="$main/.git/objects/${tree:0:2}/${tree:2}"
  forged_loose="$main/.git/objects/${forged_tree:0:2}/${forged_tree:2}"
  cp "$loose" "$tmp/genuine-tree"
  chmod u+w "$loose"
  cp "$forged_loose" "$loose"
  assert 'the checkout store now answers the genuine tree id with the forged tree (ls-tree does not hash again)' \
    "$([[ "$(git -C "$main" ls-tree "$base" -- "$tool" 2>/dev/null)" == *"$forged_blob"* ]] && echo yes || echo no)"
  new_work "$base"
  output="$(run --store "$store" --commit "$base" --default-branch master --dest "$dest" "$tool" 2>/dev/null)"
  assert 'a forged tree in the checkout store never reaches the export: it is refused, or it holds the genuine blob' \
    "$([[ "$output" != *'trusted-export=verified'* || "$(<"$dest/$tool")" == *tracked* ]] && echo yes || echo no)"
  assert 'the forged content is never written into the directory' "$([[ ! -e "$dest/$tool" || "$(<"$dest/$tool")" != *forged* ]] && echo yes || echo no)"
  cp "$tmp/genuine-tree" "$loose"
  assert 'the genuine tree is restored in the checkout store' "$([[ "$(git -C "$main" ls-tree "$base" -- "$tool" 2>/dev/null)" != *"$forged_blob"* ]] && echo yes || echo no)"

  # A replacement object in the store does not change the blob the commit names.
  local original replacement
  new_work "$base"
  original="$(git -C "$store" rev-parse "$base:$tool")"
  printf 'replaced\n' >"$tmp/replaced"
  replacement="$(git -C "$store" hash-object -w "$tmp/replaced")"
  git -C "$store" replace "$original" "$replacement"
  expect 'a replacement object for the blob does not change the exported content' 0 'trusted-export-verdict=verified' --store "$store" --commit "$base" --default-branch master --dest "$dest" "$tool"
  assert 'the exported content is the blob, not its replacement' "$([[ "$(<"$dest/$tool")" == *tracked* ]] && echo yes || echo no)"

  # A store that is rewritten after the build: a loose tree, a packed object, a ref. Git does not hash an object again when
  # it reads it, so only the check of the store catches the rewrite.
  new_work "$base"
  run --store "$store" --commit "$base" --default-branch master --dest "$dest" "$tool" >/dev/null 2>&1
  tree="$(git -C "$store" rev-parse "$base:.claude/skills/_shared")"
  loose="$store/objects/${tree:0:2}/${tree:2}"
  forged_blob="$(git -C "$store" hash-object -w "$tmp/forged.sh")"
  forged_tree="$(printf '100755 blob %s\ttool.sh\n' "$forged_blob" | git -C "$store" mktree)"
  forged_loose="$store/objects/${forged_tree:0:2}/${forged_tree:2}"
  cp "$loose" "$tmp/genuine-store-tree"
  chmod u+w "$loose"
  cp "$forged_loose" "$loose"
  assert 'the store now answers the genuine tree id with the forged tree (ls-tree does not hash again)' \
    "$([[ "$(git -C "$store" ls-tree "$base" -- "$tool" 2>/dev/null)" == *"$forged_blob"* ]] && echo yes || echo no)"
  expect 'a loose tree rewritten after the build is refused by verify-only' 3 "trusted-export=refused|$tool|unsafe-store" \
    --verify-only --store "$store" --commit "$base" --default-branch master --dest "$dest" "$tool"
  expect 'a loose tree rewritten after the build is refused by a second export' 3 "trusted-export=refused|$tool|unsafe-store" \
    --store "$store" --commit "$base" --default-branch master --dest "$dest" "$tool"
  assert 'the plain read of the rewritten store does not notice, so the check is what refuses' \
    "$([[ -n "$(git -C "$store" ls-tree "$base" -- "$tool" 2>/dev/null)" ]] && echo yes || echo no)"
  cp "$tmp/genuine-store-tree" "$loose"
  expect 'the same store with the genuine tree is accepted again' 0 'trusted-export-verdict=verified' \
    --verify-only --store "$store" --commit "$base" --default-branch master --dest "$dest" "$tool"
  git -C "$store" repack -a -d -q
  expect 'a repacked store is accepted' 0 'trusted-export-verdict=verified' \
    --verify-only --store "$store" --commit "$base" --default-branch master --dest "$dest" "$tool"
  local pack pack_byte pack_hash_before pack_hash_after
  pack="$(find "$store/objects/pack" -name '*.pack' | head -n 1)"
  assert 'the repack produced a pack' "$([[ -n "$pack" ]] && echo yes || echo no)"
  chmod u+w "$pack"
  pack_hash_before="$(git -C "$store" hash-object --no-filters "$pack")"
  if read -r pack_byte < <(od -An -tu1 -j 60 -N 1 "$pack") && [[ "$pack_byte" =~ ^[0-9]+$ ]]; then
    # Keep the pack length and flip one bit of the existing payload, whatever byte this repack produced.
    printf '%b' "$(printf '\\0%03o' "$((pack_byte ^ 1))")" | dd of="$pack" bs=1 seek=60 conv=notrunc 2>/dev/null
  fi
  pack_hash_after="$(git -C "$store" hash-object --no-filters "$pack")"
  if [[ -n "$pack_hash_before" && -n "$pack_hash_after" && "$pack_hash_before" != "$pack_hash_after" ]]; then
    assert 'the fixture changed the repacked bytes before verification' yes
  else
    assert 'the fixture changed the repacked bytes before verification' no
  fi
  expect 'a packed object rewritten after the build is refused' 3 "trusted-export=refused|$tool|unsafe-store" \
    --verify-only --store "$store" --commit "$base" --default-branch master --dest "$dest" "$tool"

  # The refs of the store come from the validated commit on every call, never from a ref the store holds.
  new_work "$base"
  git -C "$store" update-ref refs/remotes/origin/master "$base"
  git -C "$store" update-ref refs/remotes/origin/other "$base"
  git -C "$store" symbolic-ref refs/remotes/origin/HEAD refs/remotes/origin/other
  run --store "$store" --commit "$base" --default-branch master --dest "$dest" "$tool" >/dev/null 2>&1
  assert 'the export points origin/HEAD of the store at the default branch it was given' \
    "$([[ "$(git -C "$store" symbolic-ref refs/remotes/origin/HEAD)" == refs/remotes/origin/master ]] && echo yes || echo no)"
  assert 'the export points the default branch ref of the store at the validated commit' \
    "$([[ "$(git -C "$store" rev-parse refs/remotes/origin/master)" == "$base" ]] && echo yes || echo no)"
  expect 'a default branch name with a dot-dot is a usage error' 1 'trusted-export-verdict=refused' \
    --store "$store" --commit "$base" --default-branch 'a..b' --dest "$dest" "$tool"
  expect 'a missing default branch name is a usage error' 1 'trusted-export-verdict=refused' \
    --store "$store" --commit "$base" --dest "$dest" "$tool"

  # The tip moves.
  local tip_one tip_two
  git -C "$main" rm -q --cached '.claude/skills/_shared/alias.sh'
  git -C "$main" update-index --force-remove '.claude/skills/_shared/module'
  rm "$main/.claude/skills/_shared/alias.sh"
  printf 'unrelated\n' >"$main/README.md"
  git -C "$main" add -A
  commit "$main" -m 'unrelated change'
  tip_one="$(tip)"
  new_work "$base"
  run --store "$store" --commit "$base" --default-branch master --dest "$dest" "$tool" "$pkgcmd" >/dev/null 2>&1
  fetch_tip "$tip_one"
  expect 'a tip that moved and changed no helper blob keeps the export and its verdict' 0 'trusted-export-verdict=verified' \
    --verify-only --store "$store" --commit "$tip_one" --default-branch master --dest "$dest" "$tool" "$pkgcmd"
  printf '#!/usr/bin/env bash\necho tracked again\n' >"$main/$tool"
  git -C "$main" add -A
  commit "$main" -m 'helper change'
  tip_two="$(tip)"
  fetch_tip "$tip_two"
  expect 'a tip that moved and changed a helper blob refuses the export' 3 "trusted-export=refused|$tool|blob-mismatch" \
    --verify-only --store "$store" --commit "$tip_two" --default-branch master --dest "$dest" "$tool" "$pkgcmd"
  expect 'a tip that was never fetched into the store is refused' 3 "trusted-export=refused|$tool|commit-unavailable" \
    --verify-only --store "$store" --commit '0123456789abcdef0123456789abcdef01234567' --default-branch master --dest "$dest" "$tool"

  # The package pin.
  git -C "$main" rm -q --cached composer.lock
  commit "$main" -m 'no lock'
  new_work "$(tip)"
  expect 'a package helper with no composer.lock pin is refused' 3 "trusted-export=refused|$pkgcmd|no-package-pin" --store "$store" --commit "$(tip)" --default-branch master --dest "$dest" "$pkgcmd"
  printf '{"packages":[{"name":"pekral/ai-olympus","source":{"reference":"main"}}]}\n' >"$main/composer.lock"
  git -C "$main" add -A
  commit "$main" -m 'ref lock'
  new_work "$(tip)"
  expect 'a package pin that is not a full object id is refused' 3 "trusted-export=refused|$pkgcmd|no-package-pin" --store "$store" --commit "$(tip)" --default-branch master --dest "$dest" "$pkgcmd"
  printf '{"packages":[{"name":"pekral/ai-olympus","source":{"reference":"%s"}}]}\n' "$(printf '%040d' 2)" >"$main/composer.lock"
  git -C "$main" add -A
  commit "$main" -m 'missing pin'
  new_work "$(tip)"
  expect 'a package pin whose commit cannot be fetched is refused' 3 "trusted-export=refused|$pkgcmd|package-fetch-failed" \
    --store "$store" --commit "$(tip)" --default-branch master --dest "$dest" "$pkgcmd"

  # The directory and the store.
  new_work "$base"
  mkdir -p "$tmp/elsewhere/tree"
  expect 'a directory outside the run directory is refused' 3 "trusted-export=refused|$tool|unsafe-directory" --store "$store" --commit "$base" --default-branch master --dest "$tmp/elsewhere/tree" "$tool"
  mkdir -p "$run/other-name"
  expect 'a directory that is not a trusted-export work directory is refused' 3 "trusted-export=refused|$tool|unsafe-directory" --store "$store" --commit "$base" --default-branch master --dest "$run/other-name/tree" "$tool"
  expect 'a directory that is not named tree is refused' 3 "trusted-export=refused|$tool|unsafe-directory" --store "$store" --commit "$base" --default-branch master --dest "$work/other" "$tool"
  mkdir -m 700 "$dest"
  printf 'foreign\n' >"$dest/file"
  expect 'a directory that holds foreign files is not an export' 3 "trusted-export=refused|$tool|not-an-export" --store "$store" --commit "$base" --default-branch master --dest "$dest" "$tool"
  new_work "$base"
  expect 'verify-only on a directory that does not exist is refused' 3 "trusted-export=refused|$tool|not-an-export" --verify-only --store "$store" --commit "$base" --default-branch master --dest "$dest" "$tool"
  mkdir -m 700 "$dest"
  expect 'verify-only on an empty directory is refused' 3 "trusted-export=refused|$tool|not-an-export" --verify-only --store "$store" --commit "$base" --default-branch master --dest "$dest" "$tool"
  chmod 770 "$work"
  expect 'a work directory that others can write is refused' 3 "trusted-export=refused|$tool|unsafe-directory" --store "$store" --commit "$base" --default-branch master --dest "$dest" "$tool"
  chmod 700 "$work"
  ln -s "$work" "$run/trusted-export.linked"
  expect 'a symbolic link as the work directory is refused' 3 "trusted-export=refused|$tool|unsafe-directory" --store "$store" --commit "$base" --default-branch master --dest "$run/trusted-export.linked/tree" "$tool"
  rm "$run/trusted-export.linked"
  expect 'a store that is not the one of the work directory is refused' 3 "trusted-export=refused|$tool|unsafe-store" --store "$tmp/main/.git" --commit "$base" --default-branch master --dest "$dest" "$tool"
  printf '%s\n' "$main/.git/objects" >"$store/objects/info/alternates"
  expect 'a store that borrows the objects of another repository is refused' 3 "trusted-export=refused|$tool|unsafe-store" --store "$store" --commit "$base" --default-branch master --dest "$dest" "$tool"
  rm "$store/objects/info/alternates"
  expect 'the same store without alternates is accepted again' 0 'trusted-export-verdict=verified' --store "$store" --commit "$base" --default-branch master --dest "$dest" "$tool"

  # A store that was configured or hooked: git reads the configuration of the store on every command, so the check of the
  # configuration, the hooks, and the attributes comes before any git command and refuses what is not the fixed store.
  new_work "$base"
  expect 'a store with the fixed configuration is accepted' 0 'trusted-export-verdict=verified' --store "$store" --commit "$base" --default-branch master --dest "$dest" "$tool"
  printf '[url "ext::sh -c touch %s/pwned"]\n\tinsteadOf = https://github.com/\n' "$tmp" >>"$store/config"
  expect 'a store whose configuration rewrites a URL to an ext:: transport is refused' 3 "trusted-export=refused|$tool|unsafe-store" \
    --store "$store" --commit "$base" --default-branch master --dest "$dest" "$tool"
  assert 'the planted ext:: transport never ran' "$([[ ! -e "$tmp/pwned" ]] && echo yes || echo no)"
  printf '[core]\n\trepositoryformatversion = 0\n\tbare = true\n' >"$store/config"
  printf '[core]\n\trepositoryformatversion = 0\n\tbare = true\n\tfsmonitor = %s/pwned-monitor\n' "$tmp" >"$store/config"
  expect 'a store whose configuration names a program is refused' 3 "trusted-export=refused|$tool|unsafe-store" \
    --verify-only --store "$store" --commit "$base" --default-branch master --dest "$dest" "$tool"
  printf '[core]\n\trepositoryformatversion = 0\n\tbare = true\n' >"$store/config"
  mkdir -p "$store/hooks"
  printf '#!/bin/sh\ntouch "%s/pwned-hook"\n' "$tmp" >"$store/hooks/post-merge"
  chmod +x "$store/hooks/post-merge"
  expect 'a store that holds a hook is refused' 3 "trusted-export=refused|$tool|unsafe-store" \
    --verify-only --store "$store" --commit "$base" --default-branch master --dest "$dest" "$tool"
  rm -rf "$store/hooks"
  mkdir -p "$store/info"
  printf '* filter=evil\n' >"$store/info/attributes"
  expect 'a store that holds info/attributes is refused' 3 "trusted-export=refused|$tool|unsafe-store" \
    --verify-only --store "$store" --commit "$base" --default-branch master --dest "$dest" "$tool"
  rm -f "$store/info/attributes"
  expect 'the same store without the plants is accepted again' 0 'trusted-export-verdict=verified' \
    --verify-only --store "$store" --commit "$base" --default-branch master --dest "$dest" "$tool"
  new_work "$base"
  ALLOW_FILE_PROTOCOL=0
  expect 'outside the self-test a file URL cannot be the source of the package fetch' 3 "trusted-export=refused|$pkgcmd|package-fetch-failed" \
    --store "$store" --commit "$base" --default-branch master --dest "$dest" "$pkgcmd"
  ALLOW_FILE_PROTOCOL=1

  # The user's global and system configuration never apply. Every check runs the script as a new process, because the script
  # sets the two variables when it starts. The configuration files and the home directories are scratch files of this test:
  # the real configuration of the user is never read or written.
  local scratch_home="$tmp/home" scratch_xdg="$tmp/xdg" hook_marker="$tmp/global-hook-ran"
  mkdir -p "$scratch_home" "$scratch_xdg/git"
  # The user's files are `$HOME/.gitconfig` and `$XDG_CONFIG_HOME/git/config`, and the system file is a third scratch path.
  # The hook is a configuration hook of git 2.54 and later (`hook.<name>.command` and `.event`). The reference-transaction hook
  # runs for the ref update of the script, the post-checkout hook for a checkout.
  printf '[hook "global-ref"]\n\tcommand = echo ref >>%s\n\tevent = reference-transaction\n[hook "global-checkout"]\n\tcommand = echo checkout >>%s\n\tevent = post-checkout\n' \
    "$hook_marker" "$hook_marker" >"$tmp/global-hooks.cfg"
  cp "$tmp/global-hooks.cfg" "$scratch_home/.gitconfig"
  cp "$tmp/global-hooks.cfg" "$scratch_xdg/git/config"
  printf '[url "file:///nonexistent-global-redirect/"]\n\tinsteadOf = %s\n[protocol]\n\tallow = always\n' "$real_package_url" >"$tmp/global-rewrite.cfg"
  # This process exports the safe variables of the script, so the scratch environment unsets them: a plain git command and the
  # new script process then see the configuration of a user who set nothing.
  local scratch_env=(env -u GIT_CONFIG_GLOBAL -u GIT_CONFIG_NOSYSTEM -u GIT_CONFIG_COUNT -u GIT_CONFIG_KEY_0 -u GIT_CONFIG_VALUE_0
    -u GIT_CONFIG_KEY_1 -u GIT_CONFIG_VALUE_1 -u GIT_NO_REPLACE_OBJECTS
    "HOME=$scratch_home" "XDG_CONFIG_HOME=$scratch_xdg" "GIT_CONFIG_SYSTEM=$tmp/global-hooks.cfg")
  local real_git git_major git_minor
  real_git="$(command -v git)"
  read -r git_major git_minor < <("$real_git" --version | sed -E 's/^git version ([0-9]+)\.([0-9]+).*/\1 \2/')

  # A global configuration hook. The fixture is sound only when a plain git command runs the hook.
  new_work "$base"
  rm -f "$hook_marker"
  "${scratch_env[@]}" "$real_git" -C "$store" update-ref refs/heads/fixture "$base" >/dev/null 2>&1
  if [[ -s "$hook_marker" ]]; then
    assert 'the fixture is sound: a plain git command runs the hook of the global configuration' yes
    "$real_git" -C "$store" update-ref -d refs/heads/fixture >/dev/null 2>&1
    rm -f "$hook_marker"
    "${scratch_env[@]}" bash "$script" --store "$store" --commit "$base" --default-branch master --dest "$dest" "$tool" >/dev/null 2>&1
    assert 'a hook of the global git configuration does not run during the export' "$([[ ! -e "$hook_marker" ]] && echo yes || echo no)"
    assert 'the same run still exports the file' "$([[ -f "$dest/$tool" ]] && echo yes || echo no)"
    # The same hook, handed in through the environment a parent git process leaves behind (`GIT_CONFIG_PARAMETERS`).
    local inherited_params="'hook.inherited.command=echo inherited >>$hook_marker' 'hook.inherited.event=reference-transaction'"
    new_work "$base"
    rm -f "$hook_marker"
    "${scratch_env[@]}" GIT_CONFIG_PARAMETERS="$inherited_params" "$real_git" -C "$store" update-ref refs/heads/fixture "$base" >/dev/null 2>&1
    assert 'the fixture is sound: a plain git command runs a hook that GIT_CONFIG_PARAMETERS carries' "$([[ -s "$hook_marker" ]] && echo yes || echo no)"
    "$real_git" -C "$store" update-ref -d refs/heads/fixture >/dev/null 2>&1
    rm -f "$hook_marker"
    "${scratch_env[@]}" GIT_CONFIG_PARAMETERS="$inherited_params" bash "$script" --store "$store" --commit "$base" --default-branch master --dest "$dest" "$tool" >/dev/null 2>&1
    assert 'a hook that GIT_CONFIG_PARAMETERS carries does not run during the export' "$([[ ! -e "$hook_marker" && -f "$dest/$tool" ]] && echo yes || echo no)"
  elif [[ "$git_major" -lt 2 || ( "$git_major" -eq 2 && "$git_minor" -lt 54 ) ]]; then
    echo "skip  a hook of the global git configuration: git $git_major.$git_minor has no configuration hooks"
  else
    assert 'the fixture is sound: a plain git command runs the hook of the global configuration' no
  fi

  # A global URL rewrite. A fake git records, for every git command of the script, the variables it runs with and where the
  # package URL leads under that environment. It stops every fetch, so the check reaches no network.
  mkdir -p "$tmp/fakebin"
  # shellcheck disable=SC2016 # the fake git expands the variables when it runs
  printf '#!/usr/bin/env bash\nprintf "%%s|%%s|%%s\\n" "${GIT_CONFIG_GLOBAL:-unset}" "${GIT_CONFIG_NOSYSTEM:-unset}" "$("%s" ls-remote --get-url "%s" 2>&1)" >>"%s"\nfor a in "$@"; do [ "$a" = fetch ] && exit 1; done\nexec "%s" "$@"\n' \
    "$real_git" "$real_package_url" "$tmp/git-env" "$real_git" >"$tmp/fakebin/git"
  chmod +x "$tmp/fakebin/git"
  rm -f "$tmp/git-env"
  assert 'the fixture is sound: a plain git command follows the global rewrite of the package URL' \
    "$([[ "$("${scratch_env[@]}" GIT_CONFIG_GLOBAL="$tmp/global-rewrite.cfg" "$real_git" ls-remote --get-url "$real_package_url" 2>&1)" == 'file:///nonexistent-global-redirect/' ]] && echo yes || echo no)"
  new_work "$base"
  "${scratch_env[@]}" GIT_CONFIG_GLOBAL="$tmp/global-rewrite.cfg" PATH="$tmp/fakebin:$PATH" \
    bash "$script" --store "$store" --commit "$base" --default-branch master --dest "$dest" "$pkgcmd" >/dev/null 2>&1
  assert 'a global URL rewrite and a global protocol setting do not change where the package fetch goes' \
    "$([[ -s "$tmp/git-env" ]] && ! grep -qvxF "/dev/null|1|$real_package_url" "$tmp/git-env" && echo yes || echo no)"
  rm -rf "$tmp/fakebin" "$tmp/git-env"

  # Usage errors.
  new_work "$base"
  expect 'an empty path list is a usage error' 1 'trusted-export-verdict=refused' --store "$store" --commit "$base" --default-branch master --dest "$dest"
  expect 'a ref name in place of a commit id is a usage error' 1 'trusted-export-verdict=refused' --store "$store" --commit master --default-branch master --dest "$dest" "$tool"
  expect 'a short commit id is a usage error' 1 'trusted-export-verdict=refused' --store "$store" --commit "$(printf '%s' "$base" | cut -c1-12)" --default-branch master --dest "$dest" "$tool"
  expect 'a path outside the skills directories is a usage error' 1 'trusted-export-verdict=refused' --store "$store" --commit "$base" --default-branch master --dest "$dest" 'src/tool.sh'
  expect 'a path with a parent component is a usage error' 1 'trusted-export-verdict=refused' --store "$store" --commit "$base" --default-branch master --dest "$dest" '.claude/skills/../../skills/_shared/shipped.sh'
  expect 'a relative directory is a usage error' 1 'trusted-export-verdict=refused' --store "$store" --commit "$base" --default-branch master --dest 'dest' "$tool"
  expect 'a relative store is a usage error' 1 'trusted-export-verdict=refused' --store 'store.git' --commit "$base" --default-branch master --dest "$dest" "$tool"

  if [[ "$failures" -gt 0 ]]; then
    echo "export-trusted-copy self-test: $failures failure(s) ($checks checks)" >&2
    return 4
  fi
  echo "export-trusted-copy self-test: PASS ($checks checks)"
  return 0
}

if [[ "${1:-}" == '--self-test' ]]; then
  export_self_test
  exit $?
fi
export_main "$@"
