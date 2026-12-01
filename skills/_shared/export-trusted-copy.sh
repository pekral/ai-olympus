#!/usr/bin/env bash
# export-trusted-copy.sh — export the helper files of a trusted copy from git blobs into a fresh directory, and prove
# every exported file equals its blob, with no clone, no dependency install, no package install, and no gate lock.
#
# Why this exists
#   The merge gate, the merge preparation, and the code review run some package scripts as a trusted copy, never the
#   copy of the branch under review. The untouched clone of `skills/merge-github-pr/references/merge-exemptions.md`
#   *The trusted classifier* item 6 costs a full clone and, for a project that only tracks the installed copies, two
#   installs behind the machine gate lock. A trusted copy needs neither: a blob of a commit names its content by its
#   object id, so a file whose bytes hash to that id IS that blob. This script is the export that item 7 of that
#   section defines. That section owns when a step runs it.
#
# Usage
#   export-trusted-copy.sh [--verify-only] --repo <checkout> --commit <default-branch commit id> --dest <directory>
#                          <installed path>...
#   export-trusted-copy.sh --self-test
#
#   --repo   the absolute path of an existing git checkout. Only its object database is read and extended: no file of its
#            working tree, no ref, and no hook is used, and nothing is checked out.
#   --commit the full object id of the default-branch tip commit, as GitHub names it; never a ref name. A commit that the
#            checkout lacks is fetched by its object id from `origin`, with no destination ref.
#   --dest   the absolute path of a directory that `mktemp -d` created for this run below the run directory (`.claude/run/`
#            or `.codex/run/`), owned by the caller and writable by nobody else. It is empty, or it holds the marker file
#            `.trusted-export` that an earlier call of this script wrote. No other directory is accepted.
#   --verify-only  write nothing: every path must already be in the directory, and the script only re-proves it against the
#            commit. A caller uses it to reuse an export, after its own call, even when the tip moved since the export.
#   <installed path>  a path relative to the repository root, below `skills/`, `commands/`, `.claude/skills/`,
#            `.agents/skills/`, `.claude/commands/`, `.claude/command-support/`, or `.codex/commands/`, with no `..`.
#            A caller lists the exact helper files and every file they source, never a tree.
#
#   The script reads no file beside itself, so a caller runs it from the blob of the commit:
#   `git show "${TIP:?}:skills/_shared/export-trusted-copy.sh" | bash -s -- --repo ... --commit "${TIP:?}" --dest ... <path>...`
#   (the installed path of the script when the default branch tracks it instead of shipping `skills/`).
#   Every git command of the script reads the objects the commit names, with replacement objects, hooks, and the
#   file-system monitor off (`GIT_NO_REPLACE_OBJECTS=1`, `core.hooksPath=/dev/null`, `core.fsmonitor=false`).
#
# Where a file comes from (the first source that has a regular file wins)
#   1. The commit, at `skills/<rest>` or `commands/<rest>` when the path is an installed copy of that source, then at the
#      path itself. A project that ships the package, or tracks the installed copy, is served from its own commit.
#   2. For an installed path only (never for a path below `skills/` or `commands/`): the commit of the package that the
#      project pinned. The script reads the `pekral/ai-olympus` entry of `composer.lock` at the commit, takes its
#      `source.reference` (a full object id), fetches that commit from `https://github.com/pekral/ai-olympus.git` when the
#      checkout lacks it, and reads `skills/<rest>` or `commands/<rest>` from it. The object id fixes the content, so the
#      URL decides nothing. A helper that the project does not track, such as `.claude/command-support/**`, is served
#      this way and needs no install.
#   The file lands in the directory at the path that was asked for, so the installed layout of a project is kept.
#
# What it checks, for every path
#   1. The path resolves to a blob that is a regular file (mode 100644 or 100755). A path with no blob, a tree, a submodule,
#      and an empty path list are refused. A blob that is a symbolic link (mode 120000) is refused, and so is a path below
#      a symbolic link of the commit, because git names no blob there.
#   2. No component of the exported path below the directory is a symbolic link, and the file is a regular file.
#   3. `git hash-object --no-filters` of the exported file equals the object id of the blob, and its executable bit equals
#      the blob mode. A file the directory already holds is never overwritten: a difference is a refusal.
#
# Output (stdout)
#   `trusted-export=verified|<path>` or `trusted-export=refused|<path>|<reason>` for each path, then
#   `trusted-export-commit=<commit>`, `trusted-export-package=<package commit id|none>`, and the last line
#   `trusted-export-verdict=verified|refused`. The reason is one of `symlink`, `not-regular`, `no-default-branch-blob`,
#   `blob-mismatch`, `mode-mismatch`, `missing`, `no-package-pin`, `package-fetch-failed`, `write-failed`,
#   `not-an-export`, `unsafe-directory`, `commit-unavailable`. A caller runs a file of the directory only after it read the
#   verified verdict line: an empty output is a refusal too.
#
# Exit codes
#   0  every path is verified
#   1  usage error
#   2  missing required tool (git, and jq when a package pin is read)
#   3  at least one path is refused, or a git command failed

set -uo pipefail
export GIT_NO_REPLACE_OBJECTS=1
export GIT_CONFIG_COUNT=2 GIT_CONFIG_KEY_0=core.hooksPath GIT_CONFIG_VALUE_0=/dev/null \
  GIT_CONFIG_KEY_1=core.fsmonitor GIT_CONFIG_VALUE_1=false

PACKAGE_NAME='pekral/ai-olympus'
PACKAGE_URL='https://github.com/pekral/ai-olympus.git'
MARKER='.trusted-export'
OID_RE='^([0-9a-f]{40}|[0-9a-f]{64})$'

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

# blob_info <repo> <commit> <path> — prints `<mode> <object id>` of the entry the path names in the commit, or nothing when
# the commit has no entry of that exact path, or the entry is a tree.
blob_info() {
  local line mode type oid
  line="$(git -C "$1" ls-tree "$2" -- "$3" </dev/null 2>/dev/null | head -n 1)"
  [[ -n "$line" ]] || return 0
  read -r mode type oid _ <<<"$line"
  [[ "$type" == 'blob' || "$type" == 'commit' ]] || return 0
  printf '%s %s' "$mode" "$oid"
}

# lock_package_commit <repo> <commit> — prints the `source.reference` of the package entry of composer.lock at the commit.
lock_package_commit() {
  local reference
  command -v jq >/dev/null 2>&1 || return 2
  reference="$(git -C "$1" cat-file blob "$2:composer.lock" </dev/null 2>/dev/null \
    | jq -r --arg name "$PACKAGE_NAME" '[(.packages // [])[], (."packages-dev" // [])[]] | map(select(.name == $name)) | .[0].source.reference // empty' 2>/dev/null)" || return 0
  [[ "$reference" =~ $OID_RE ]] && printf '%s' "$reference"
  return 0
}

# object_present <repo> <commit>
object_present() {
  [[ "$(git -C "$1" cat-file -t "$2^{commit}" </dev/null 2>/dev/null)" == 'commit' ]]
}

hash_of() {
  git -C "$1" hash-object --no-filters -- "$2" </dev/null 2>/dev/null
}

# Prints the refusal reason of the directory itself, or nothing when it is safe to write into and read from.
dest_refusal() {
  local dest="$1" verify_only="$2"
  [[ -d "$dest" && ! -L "$dest" && -O "$dest" ]] || { printf 'unsafe-directory'; return; }
  [[ -z "$(find "$dest" -maxdepth 0 \( -perm -020 -o -perm -002 \) 2>/dev/null)" ]] || { printf 'unsafe-directory'; return; }
  if [[ -e "$dest/$MARKER" || -L "$dest/$MARKER" ]]; then
    [[ -f "$dest/$MARKER" && ! -L "$dest/$MARKER" ]] || printf 'not-an-export'
  elif [[ -n "$(find "$dest" -mindepth 1 -maxdepth 1 2>/dev/null | head -n 1)" || "$verify_only" == 1 ]]; then
    printf 'not-an-export'
  fi
}

# Prints the refusal reason of the exported file (checks 2 and 3), or nothing.
file_refusal() {
  local dest="$1" path="$2" mode="$3" oid="$4" repo="$5" current="$1" component parts=() executable=0
  IFS='/' read -r -a parts <<<"$path"
  for component in "${parts[@]}"; do
    current="$current/$component"
    [[ ! -L "$current" ]] || { printf 'symlink'; return; }
  done
  [[ -e "$current" ]] || { printf 'missing'; return; }
  [[ -f "$current" ]] || { printf 'not-regular'; return; }
  [[ "$(hash_of "$repo" "$current")" == "$oid" ]] || { printf 'blob-mismatch'; return; }
  [[ -x "$current" ]] && executable=1
  if [[ "$mode" == '100755' && "$executable" -ne 1 ]] || [[ "$mode" != '100755' && "$executable" -ne 0 ]]; then
    printf 'mode-mismatch'
  fi
}

# Writes the blob below the directory. Prints a refusal reason on failure.
write_file() {
  local dest="$1" path="$2" mode="$3" oid="$4" repo="$5" current="$1" component parts=() last
  IFS='/' read -r -a parts <<<"$path"
  last=$((${#parts[@]} - 1))
  for component in "${parts[@]:0:last}"; do
    current="$current/$component"
    [[ ! -L "$current" ]] || { printf 'symlink'; return; }
    [[ -d "$current" ]] || mkdir "$current" 2>/dev/null || { printf 'write-failed'; return; }
  done
  current="$current/${parts[$last]}"
  [[ ! -e "$current" && ! -L "$current" ]] || { printf 'blob-mismatch'; return; }
  git -C "$repo" cat-file blob "$oid" </dev/null >"$current" 2>/dev/null || { printf 'write-failed'; return; }
  if [[ "$mode" == '100755' ]]; then chmod 755 "$current"; else chmod 644 "$current"; fi
}

export_main() {
  local repo='' commit='' dest='' verify_only=0 paths=()
  while [[ $# -gt 0 ]]; do
    case "$1" in
      --verify-only) verify_only=1; shift ;;
      --repo) [[ $# -ge 2 ]] || usage_error '--repo needs a value'; repo="$2"; shift 2 ;;
      --commit) [[ $# -ge 2 ]] || usage_error '--commit needs a value'; commit="$2"; shift 2 ;;
      --dest) [[ $# -ge 2 ]] || usage_error '--dest needs a value'; dest="$2"; shift 2 ;;
      --) shift; paths+=("$@"); break ;;
      -*) usage_error "unknown option: $1" ;;
      *) paths+=("$1"); shift ;;
    esac
  done

  [[ "$repo" == /* && -d "$repo" ]] || usage_error '--repo must be the absolute path of a directory'
  [[ "$dest" == /* ]] || usage_error '--dest must be an absolute path'
  [[ "$commit" =~ $OID_RE ]] || usage_error '--commit must be a full hexadecimal commit object id'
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

  repo="$(cd -P -- "$repo" 2>/dev/null && pwd -P)" || { verdict_refused; exit 3; }
  git -C "$repo" rev-parse --git-dir </dev/null >/dev/null 2>&1 || { printf 'export-trusted-copy.sh: --repo is not a git checkout\n' >&2; verdict_refused; exit 3; }

  local reason refused=0
  reason="$(dest_refusal "$dest" "$verify_only")"
  if [[ -n "$reason" ]]; then
    for path in "${paths[@]}"; do printf 'trusted-export=refused|%s|%s\n' "$path" "$reason"; done
    printf 'trusted-export-commit=%s\ntrusted-export-package=none\n' "$commit"
    verdict_refused
    exit 3
  fi

  if ! object_present "$repo" "$commit" && ! git -C "$repo" fetch --quiet --no-tags --no-write-fetch-head origin "$commit" </dev/null 2>/dev/null; then
    for path in "${paths[@]}"; do printf 'trusted-export=refused|%s|commit-unavailable\n' "$path"; done
    printf 'trusted-export-commit=%s\ntrusted-export-package=none\n' "$commit"
    verdict_refused
    exit 3
  fi
  object_present "$repo" "$commit" || { verdict_refused; exit 3; }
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
      info="$(blob_info "$repo" "$commit" "$candidate")"
      [[ -n "$info" ]] || continue
      mode="${info%% *}"
      oid="${info##* }"
      break
    done
    if [[ -z "$mode" && -n "$source" ]]; then
      # The default branch neither ships nor tracks the file: the package commit that composer.lock pins is the source.
      if [[ "$package_state" == 'unread' ]]; then
        package="$(lock_package_commit "$repo" "$commit")"
        [[ $? -ne 2 ]] || { printf 'export-trusted-copy.sh: required tool not found: jq\n' >&2; verdict_refused; exit 2; }
        package_state='read'
        if [[ -n "$package" ]] && ! object_present "$repo" "$package" \
          && ! git -C "$repo" -c credential.helper= fetch --quiet --no-tags --no-write-fetch-head "$PACKAGE_URL" "$package" </dev/null 2>/dev/null; then
          package_state='fetch-failed'
        fi
      fi
      if [[ -z "$package" ]]; then
        reason='no-package-pin'
      elif [[ "$package_state" == 'fetch-failed' ]]; then
        reason='package-fetch-failed'
      else
        info="$(blob_info "$repo" "$package" "$source")"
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
        reason="$(write_file "$dest" "$path" "$mode" "$oid" "$repo")"
      fi
      [[ -n "$reason" ]] || reason="$(file_refusal "$dest" "$path" "$mode" "$oid" "$repo")"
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
  # shellcheck disable=SC2064
  trap "rm -rf '$tmp'" EXIT
  # The package URL is redirected to a path that does not exist, so no check of this test reaches the network.
  printf '[url "file://%s/no-such-package.git"]\n\tinsteadOf = %s\n' "$tmp" "$PACKAGE_URL" >"$tmp/gitconfig"
  export GIT_CONFIG_GLOBAL="$tmp/gitconfig" GIT_CONFIG_NOSYSTEM=1

  local main="$tmp/main" pkg="$tmp/package" dest
  commit() { git -C "$1" -c user.name=self-test -c user.email=self-test@example.invalid commit -q "${@:2}"; }
  tip() { git -C "$main" rev-parse --verify 'HEAD^{commit}'; }
  new_dest() { dest="$tmp/dest.$RANDOM$RANDOM"; mkdir -m 700 "$dest"; }

  # The package: a command helper and a skill helper, the way the package ships them.
  git init -q -b master "$pkg"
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
  git -C "$main" fetch -q "$pkg" master
  local base
  base="$(tip)"

  expect() {
    local label="$1" expected_rc="$2" expected_line="$3" output rc
    shift 3
    output="$(bash "$script" "$@" 2>/dev/null)"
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
  new_dest
  expect 'a tracked file is exported and verified' 0 'trusted-export-verdict=verified' --repo "$main" --commit "$base" --dest "$dest" "$tool"
  assert 'the exported file keeps its executable bit and its content' "$([[ -x "$dest/$tool" && "$(<"$dest/$tool")" == *tracked* ]] && echo yes || echo no)"
  expect 'a helper the project does not track comes from the pinned package commit' 0 "trusted-export=verified|$pkgcmd" \
    --repo "$main" --commit "$base" --dest "$dest" "$pkgcmd" "$pkgskill"
  assert 'the package helper lands at its installed path with its mode' "$([[ -x "$dest/$pkgcmd" && -f "$dest/$pkgskill" && ! -x "$dest/$pkgskill" ]] && echo yes || echo no)"
  expect 'the package commit is named in the output' 0 "trusted-export-package=$pkg_oid" --repo "$main" --commit "$base" --dest "$dest" "$pkgcmd"
  expect 'a file of a project that ships skills/ is exported from its own commit' 0 'trusted-export=verified|skills/_shared/shipped.sh' \
    --repo "$main" --commit "$base" --dest "$dest" 'skills/_shared/shipped.sh'

  local output
  output="$(bash -s -- --repo "$main" --commit "$base" --dest "$dest" "$tool" <"$script" 2>/dev/null)"
  assert 'the script runs from standard input, as a caller runs the default-branch blob' \
    "$([[ "$(tail -n 1 <<<"$output")" == 'trusted-export-verdict=verified' ]] && echo yes || echo no)"
  expect 'verify-only re-proves an existing export' 0 'trusted-export-verdict=verified' --verify-only --repo "$main" --commit "$base" --dest "$dest" "$tool" "$pkgcmd"

  # A difference in the directory.
  printf 'changed\n' >"$dest/$tool"
  expect 'a changed exported file is refused by verify-only' 3 "trusted-export=refused|$tool|blob-mismatch" --verify-only --repo "$main" --commit "$base" --dest "$dest" "$tool"
  expect 'a changed exported file is never overwritten by a second export' 3 "trusted-export=refused|$tool|blob-mismatch" --repo "$main" --commit "$base" --dest "$dest" "$tool"
  git -C "$main" cat-file blob "$base:$tool" >"$dest/$tool"
  chmod 644 "$dest/$tool"
  expect 'a file that lost its executable bit is refused' 3 "trusted-export=refused|$tool|mode-mismatch" --verify-only --repo "$main" --commit "$base" --dest "$dest" "$tool"
  chmod 755 "$dest/$tool"
  rm "$dest/$tool"
  expect 'verify-only refuses a path that is not in the directory' 3 "trusted-export=refused|$tool|missing" --verify-only --repo "$main" --commit "$base" --dest "$dest" "$tool"
  ln -s "$main/$tool" "$dest/$tool"
  expect 'a symbolic link in the directory is refused' 3 "trusted-export=refused|$tool|symlink" --verify-only --repo "$main" --commit "$base" --dest "$dest" "$tool"
  rm "$dest/$tool"
  mv "$dest/.claude" "$tmp/claude-elsewhere"
  ln -s "$tmp/claude-elsewhere" "$dest/.claude"
  expect 'a symbolically linked directory in the directory is refused' 3 "trusted-export=refused|$pkgcmd|symlink" --verify-only --repo "$main" --commit "$base" --dest "$dest" "$pkgcmd"
  rm "$dest/.claude"

  # Refusals of the source side.
  new_dest
  expect 'a path with no blob anywhere is refused' 3 'trusted-export=refused|.claude/skills/_shared/absent.sh|no-default-branch-blob' \
    --repo "$main" --commit "$base" --dest "$dest" "$tool" '.claude/skills/_shared/absent.sh'
  expect 'one refused path refuses the whole export' 3 'trusted-export-verdict=refused' --repo "$main" --commit "$base" --dest "$dest" "$tool" '.claude/skills/_shared/absent.sh'
  expect 'a path of the project that ships no such file has no package fallback' 3 'trusted-export=refused|skills/_shared/absent.sh|no-default-branch-blob' \
    --repo "$main" --commit "$base" --dest "$dest" 'skills/_shared/absent.sh'
  expect 'a project skill that is a symbolic link is refused' 3 'trusted-export=refused|.claude/skills/proj|symlink' \
    --repo "$main" --commit "$base" --dest "$dest" '.claude/skills/proj'
  expect 'a file below a symbolically linked directory of the commit is refused' 3 'trusted-export=refused|.claude/skills/proj/run.sh|no-default-branch-blob' \
    --repo "$main" --commit "$base" --dest "$dest" '.claude/skills/proj/run.sh'
  expect 'a directory is no file' 3 'trusted-export=refused|.claude/skills/_shared|no-default-branch-blob' --repo "$main" --commit "$base" --dest "$dest" '.claude/skills/_shared'
  expect 'a package file the pinned commit lacks is refused' 3 'trusted-export=refused|.claude/command-support/_shared/none.sh|no-default-branch-blob' \
    --repo "$main" --commit "$base" --dest "$dest" '.claude/command-support/_shared/none.sh'

  # A tracked symbolic link: the blob itself is a link (mode 120000).
  ln -s tool.sh "$main/.claude/skills/_shared/alias.sh"
  git -C "$main" add -A
  commit "$main" -m link
  expect 'a blob that is a symbolic link is refused' 3 'trusted-export=refused|.claude/skills/_shared/alias.sh|symlink' \
    --repo "$main" --commit "$(tip)" --dest "$dest" '.claude/skills/_shared/alias.sh'

  # A replacement object does not change the blob the commit names.
  local original replacement
  original="$(git -C "$main" rev-parse "$base:$tool")"
  printf 'replaced\n' >"$tmp/replaced"
  replacement="$(git -C "$main" hash-object -w "$tmp/replaced")"
  git -C "$main" replace "$original" "$replacement"
  new_dest
  expect 'a replacement object for the blob does not change the exported content' 0 'trusted-export-verdict=verified' --repo "$main" --commit "$base" --dest "$dest" "$tool"
  assert 'the exported content is the blob, not its replacement' "$([[ "$(<"$dest/$tool")" == *tracked* ]] && echo yes || echo no)"
  git -C "$main" replace -d "$original" >/dev/null

  # The tip moves.
  local tip_one tip_two
  git -C "$main" rm -q --cached '.claude/skills/_shared/alias.sh'
  rm "$main/.claude/skills/_shared/alias.sh"
  printf 'unrelated\n' >"$main/README.md"
  git -C "$main" add -A
  commit "$main" -m 'unrelated change'
  tip_one="$(tip)"
  new_dest
  bash "$script" --repo "$main" --commit "$base" --dest "$dest" "$tool" "$pkgcmd" >/dev/null 2>&1
  expect 'a tip that moved and changed no helper blob keeps the export and its verdict' 0 'trusted-export-verdict=verified' \
    --verify-only --repo "$main" --commit "$tip_one" --dest "$dest" "$tool" "$pkgcmd"
  printf '#!/usr/bin/env bash\necho tracked again\n' >"$main/$tool"
  git -C "$main" add -A
  commit "$main" -m 'helper change'
  tip_two="$(tip)"
  expect 'a tip that moved and changed a helper blob refuses the export' 3 "trusted-export=refused|$tool|blob-mismatch" \
    --verify-only --repo "$main" --commit "$tip_two" --dest "$dest" "$tool" "$pkgcmd"

  # The package pin.
  git -C "$main" rm -q --cached composer.lock
  commit "$main" -m 'no lock'
  new_dest
  expect 'a package helper with no composer.lock pin is refused' 3 "trusted-export=refused|$pkgcmd|no-package-pin" --repo "$main" --commit "$(tip)" --dest "$dest" "$pkgcmd"
  printf '{"packages":[{"name":"pekral/ai-olympus","source":{"reference":"main"}}]}\n' >"$main/composer.lock"
  git -C "$main" add -A
  commit "$main" -m 'ref lock'
  expect 'a package pin that is not a full object id is refused' 3 "trusted-export=refused|$pkgcmd|no-package-pin" --repo "$main" --commit "$(tip)" --dest "$dest" "$pkgcmd"
  printf '{"packages":[{"name":"pekral/ai-olympus","source":{"reference":"%s"}}]}\n' "$(printf '%040d' 2)" >"$main/composer.lock"
  git -C "$main" add -A
  commit "$main" -m 'missing pin'
  expect 'a package pin whose commit cannot be fetched is refused' 3 "trusted-export=refused|$pkgcmd|package-fetch-failed" \
    --repo "$main" --commit "$(tip)" --dest "$dest" "$pkgcmd"

  # The directory.
  expect 'a directory that holds foreign files is not an export' 3 "trusted-export=refused|$tool|not-an-export" --repo "$main" --commit "$base" --dest "$tmp/main" "$tool"
  new_dest
  expect 'verify-only on an empty directory is refused' 3 "trusted-export=refused|$tool|not-an-export" --verify-only --repo "$main" --commit "$base" --dest "$dest" "$tool"
  chmod 770 "$dest"
  expect 'a directory that others can write is refused' 3 "trusted-export=refused|$tool|unsafe-directory" --repo "$main" --commit "$base" --dest "$dest" "$tool"
  ln -s "$dest" "$tmp/dest-link"
  expect 'a symbolic link as the directory is refused' 3 "trusted-export=refused|$tool|unsafe-directory" --repo "$main" --commit "$base" --dest "$tmp/dest-link" "$tool"

  # Usage errors.
  new_dest
  expect 'an empty path list is a usage error' 1 'trusted-export-verdict=refused' --repo "$main" --commit "$base" --dest "$dest"
  expect 'a ref name in place of a commit id is a usage error' 1 'trusted-export-verdict=refused' --repo "$main" --commit master --dest "$dest" "$tool"
  expect 'a short commit id is a usage error' 1 'trusted-export-verdict=refused' --repo "$main" --commit "$(printf '%s' "$base" | cut -c1-12)" --dest "$dest" "$tool"
  expect 'a path outside the skills directories is a usage error' 1 'trusted-export-verdict=refused' --repo "$main" --commit "$base" --dest "$dest" 'src/tool.sh'
  expect 'a path with a parent component is a usage error' 1 'trusted-export-verdict=refused' --repo "$main" --commit "$base" --dest "$dest" '.claude/skills/../../skills/_shared/shipped.sh'
  expect 'a relative directory is a usage error' 1 'trusted-export-verdict=refused' --repo "$main" --commit "$base" --dest 'dest' "$tool"
  expect 'a commit that the checkout lacks and origin cannot give is refused' 3 "trusted-export=refused|$tool|commit-unavailable" \
    --repo "$main" --commit '0123456789abcdef0123456789abcdef01234567' --dest "$dest" "$tool"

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
