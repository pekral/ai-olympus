#!/usr/bin/env bash
# The per-user person-match store: where it lives and the guards every user of it applies.
# Sourced by skills/code-review-jira/scripts/person-match.sh (the writer) and by
# skills/_shared/review-owner-proof.sh (the reader), so the location and the guards have one definition.
#
# The store is ${XDG_STATE_HOME:-$HOME/.local/state}/ai-olympus/person-matches.json: one file per user,
# outside every git work tree, mode 0600 in a 0700 directory, never a symbolic link, owned by the user.

# Print the state directory. Return 1 when the base directory is not an absolute path.
person_match_state_dir() {
  local base="${XDG_STATE_HOME:-}"
  [[ -n "$base" ]] || base="${HOME:-}/.local/state"
  [[ "$base" == /* ]] || return 1
  printf '%s/ai-olympus' "$base"
}

person_match_owner_uid() {
  stat -c %u "$1" 2>/dev/null || stat -f %u "$1"
}

# Succeed when the path, or the nearest directory above it, sits inside a git work tree or a git directory.
person_match_inside_work_tree() {
  local probe="$1"
  while [[ ! -e "$probe" ]]; do
    probe="$(dirname "$probe")"
  done
  [[ -d "$probe" ]] || probe="$(dirname "$probe")"
  probe="$(cd "$probe" && pwd -P)"
  [[ "$(env -u GIT_DIR -u GIT_WORK_TREE -u GIT_CEILING_DIRECTORIES git -C "$probe" rev-parse --is-inside-work-tree 2>/dev/null || true)" == true \
    || "$(env -u GIT_DIR -u GIT_WORK_TREE -u GIT_CEILING_DIRECTORIES git -C "$probe" rev-parse --is-inside-git-dir 2>/dev/null || true)" == true ]]
}

# Print why a path of the store is refused and return 1. Print nothing and return 0 when it is safe.
person_match_path_problem() {
  local path="$1"
  if [[ -L "$path" ]]; then
    echo 'the match store is a symbolic link — refused.'
    return 1
  fi
  if [[ -e "$path" && "$(person_match_owner_uid "$path")" != "$(id -u)" ]]; then
    echo 'the match store is not owned by the current user — refused.'
    return 1
  fi
}

# Print the store file that a reader may trust, or return 1: the directory is 0700 and the file is 0600, both owned by
# the user, neither a symbolic link, no part of the directory path a link, and nothing inside a git work tree.
person_match_readable_store() {
  local state store actual uid mode
  state="$(person_match_state_dir)" || return 1
  store="$state/person-matches.json"
  [[ -d "$state" && -f "$store" ]] || return 1
  person_match_path_problem "$state" >/dev/null || return 1
  person_match_path_problem "$store" >/dev/null || return 1
  actual="$(cd "$state" && pwd -P)" || return 1
  [[ "$actual" == "$state" ]] || return 1
  if person_match_inside_work_tree "$state"; then
    return 1
  fi
  uid="$(id -u)"
  mode="$(stat -c '%u:%a' "$state" 2>/dev/null || stat -f '%u:%Lp' "$state")" || return 1
  [[ "$mode" == "$uid:700" ]] || return 1
  mode="$(stat -c '%u:%a' "$store" 2>/dev/null || stat -f '%u:%Lp' "$store")" || return 1
  [[ "$mode" == "$uid:600" ]] || return 1
  printf '%s' "$store"
}
