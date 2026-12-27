#!/usr/bin/env bash
# Stable entry point for installed Olympus commands. AI Team owns the implementation.
set -euo pipefail
umask 077
case "${1:-}" in
  install|event-context|replay|contracts|stats) exec "$HOME/.local/bin/ai-team" "$@" ;;
  *) echo 'Expected install, event-context, replay, contracts or stats' >&2; exit 2 ;;
esac
