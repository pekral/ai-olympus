#!/usr/bin/env bash
# changed-line-coverage.sh — fail when a Clover-covered changed PHP line is not executed.
set -euo pipefail

usage() {
  cat >&2 <<'EOF'
Usage: changed-line-coverage.sh --base <commit-or-ref> --clover <report.xml> [--source <path>]...

Compares the merge base of --base and the exact checked-out HEAD. The report format is
Clover XML (`--coverage-clover`); only Clover `type=stmt` entries are executable lines, except the verified
single-line empty promoted-constructor representation where Clover's method record replaces its statement record.
It prints each uncovered changed coverable PHP line as
`file:line` and exits non-zero. A changed PHP file missing from the report, an unreadable
or malformed report, or an invalid revision also exits non-zero. --source is an explicit,
trusted source-scope allowlist; paths outside it are reported as excluded.

Exit codes: 0 covered, 1 uncovered lines, 2 usage or missing PHP, 3 invalid input/report/git state.
EOF
}

if [[ "${1:-}" == '--help' || "${1:-}" == '-h' ]]; then
  usage
  exit 0
fi

command -v php >/dev/null 2>&1 || {
  echo 'changed-line-coverage.sh: PHP is required.' >&2
  exit 2
}

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
exec php "$SCRIPT_DIR/changed-line-coverage.php" "$@"
