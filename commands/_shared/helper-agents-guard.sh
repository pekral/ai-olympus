#!/usr/bin/env bash
# Compatibility entry point for the portable Agentic Vibes policy engine.
set -euo pipefail

policy_bin="$HOME/.local/bin/ai-agent-policy"

if [[ ! -x "$policy_bin" ]]; then
  printf '%s\n' 'helper-agents-guard.sh: ai-agent-policy is required. Run cargo run --locked --manifest-path scripts/components/Cargo.toml.' >&2
  exit 2
fi

case "${1:-}" in
  copy-roles|read-role|config-hash)
    exec "$policy_bin" "$@"
    ;;
  --self-test)
    exec "$policy_bin" self-test
    ;;
  *)
    printf '%s\n' 'Usage: helper-agents-guard.sh copy-roles --run-dir <dir> --slug <slug> --role <role>... | read-role --run-dir <dir> --slug <slug> --role <role> --sha256 <hex> | config-hash [--root <dir>] [--user]' >&2
    exit 1
    ;;
esac
