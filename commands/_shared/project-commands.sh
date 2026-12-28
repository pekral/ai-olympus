#!/usr/bin/env bash
# The globals this library sets are read by the script that sources it.
# shellcheck disable=SC2034
# project-commands.sh — shared library: validate a project command and run it
# without a shell, under the environment the project manifest declares.
#
# Sourced, not executed. `run-validation.sh`, `run-gate.sh`, and `verify-gate.sh`
# all run commands an agent or a manifest names, and all three must refuse the
# same things the same way. Before this library each would have carried its own
# copy of the checks; a fix to one copy would not reach the others.
#
# What a caller gets
#   load_project_manifest   reads the default-branch manifest through
#                           ai-agent-policy manifest, checks the policy for
#                           `validation.executables`, and exports the validated
#                           `env`. Sets PROJECT_MANIFEST (one line of JSON) and
#                           PROJECT_ENV. Returns 3 with PROJECT_REFUSAL set when
#                           an entry is refused — nothing is exported then.
#   validate_command <cmd>  prints the argv, one token per line, or returns 1
#                           with the reason on stderr.
#   run_command <cmd> <log> [<arg>...]
#                           validates, then executes the argv directly, with the
#                           extra arguments appended as argv elements of their
#                           own and stdin closed, and appends its output to
#                           <log>. Returns the command's exit status, or 126
#                           when the command was refused. An extra argument is
#                           data: it is never validated as command text and
#                           never reaches a shell.
#   valid_ref <ref>         returns 0 when <ref> is a name git resolves to a
#                           commit, never an option and never a path with a colon.
#
# SECURITY — why a command is never handed to a shell
#   1. No shell. A command is split on whitespace into an argv array and
#      executed directly. There is no `eval`, no `sh -c`, and no command
#      substitution, so `;`, `|`, `&&`, `$(…)`, and backticks are characters in
#      an argument, never operators.
#   2. A character allow-list refuses a command that carries any of them anyway,
#      so an attempt is visible rather than merely harmless.
#   3. An executable allow-list: the first token must name a project-local tool
#      in ai-agent-policy, or a `vendor/bin/<name>` the default-branch manifest adds.
set -euo pipefail

: "${PROG:=${0##*/}}"


PROJECT_MANIFEST='{}'
PROJECT_ENV=()
PROJECT_REFUSAL=''

safe_display() {
  printf '%s' "$1" | LC_ALL=C tr -cd '[:print:]' | cut -c1-200
}

# Validate one command string and echo its argv, one token per line.
#
# Returns 1 with a reason on stderr when the command is refused. A caller turns
# that into a refusal of the whole run: a list carrying one unacceptable command
# is not partially trustworthy.
validate_command() {
  printf '%s' "$PROJECT_MANIFEST" | "$HOME/.local/bin/ai-agent-policy" project-command -- "$1"
}

# Validate a command, then execute its argv directly and append the output to
# the log. The only place a project command is executed.
run_command() {
  local command="$1" log="$2" token parsed status=0
  local -a argv=()
  shift 2

  parsed="$(validate_command "$command" 2>/dev/null)" || return 126
  [[ -n "$parsed" ]] || return 126
  while IFS= read -r token; do
    argv+=("$token")
  done <<<"$parsed"

  # `|| status=$?` rather than toggling `set -e`: a function that re-enables
  # errexit changes the caller's shell too, and the caller's own `set +e`
  # around this call would stop protecting it.
  "${argv[@]}" "$@" </dev/null >>"$log" 2>&1 || status=$?

  return "$status"
}

# A ref is a name git resolves to a commit, never an option and never a path with a colon.
valid_ref() {
  [[ "$1" =~ ^[A-Za-z0-9._/@^~-]{1,200}$ && "$1" != -* ]] || return 1
  git rev-parse --verify --quiet "$1^{commit}" >/dev/null 2>&1
}

# Extend the executable allow-list and the environment from the project
# manifest. Every entry is checked before any command runs; one unacceptable
# entry refuses the run.
load_project_manifest() {
  local reader project entry
  reader="$HOME/.local/bin/ai-agent-policy"
  [[ -x "$reader" ]] || return 2
  project="$("$reader" manifest 2>/dev/null)" || { [[ $? -ne 3 ]] || "$reader" manifest >/dev/null || true; project='{}'; }
  PROJECT_MANIFEST="$project"

  if [[ "$project" == '{}' && -z "${PROJECT_DEFAULT_REF_HINTED:-}" ]]; then
    local ref_status=0
    "$reader" manifest --default-ref >/dev/null 2>&1 || ref_status=$?
    if [[ "$ref_status" -eq 5 ]]; then
      PROJECT_DEFAULT_REF_HINTED=1
      echo 'project-commands.sh: the default branch does not resolve, so the project manifest is empty; run: git remote set-head origin --auto' >&2
    fi
  fi

  local env_lines
  if ! env_lines="$(printf '%s' "$project" | "$reader" project-command 2>/dev/null)"; then
    env_lines="$(printf '%s' "$project" | "$reader" project-command 2>&1 >/dev/null || true)"
    PROJECT_REFUSAL="project manifest: $(safe_display "$env_lines")"
    return 3
  fi

  while IFS= read -r entry; do
    [[ -n "$entry" ]] || continue
    export "${entry?}"
    PROJECT_ENV+=("$entry")
  done <<<"$env_lines"
  return 0
}
