#!/usr/bin/env bash
# Compatibility adapter for the portable Rust source classifier.
# Usage: classify-preparation-source.sh <github|jira|bugsnag> <loader-json|->
set -euo pipefail

if [[ $# -ne 2 ]]; then
  echo "Usage: ${0##*/} <github|jira|bugsnag> <loader-json|->" >&2
  exit 1
fi

# `read-manifest.sh` reads only the default branch. The resulting JSON is data
# for ai-team, never a command or configuration that it can execute.
team="$HOME/.local/bin/ai-team"
[[ -x "$team" ]] || { echo "${0##*/}: ai-team is required" >&2; exit 2; }

case "$1" in
  github)
    shared="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)"
    manifest="$(mktemp)"
    trap 'rm -f -- "$manifest"' EXIT
    "$shared/read-manifest.sh" >"$manifest"
    "$team" classify-source "$1" "$2" "$manifest"
    ;;
  *)
    exec "$team" classify-source "$1" "$2"
    ;;
esac
