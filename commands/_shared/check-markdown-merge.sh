#!/usr/bin/env bash
# Compatibility adapter for the portable Rust Markdown gate.
set -euo pipefail

team="$HOME/.local/bin/ai-team"
[[ -x "$team" ]] || exit 5
exec "$team" markdown-merge "$@"
