#!/usr/bin/env bash
# shellcheck shell=bash

set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

if [[ "${1:-}" == "--self-test" ]]; then
    php "$HERE/network-proxy-scan.php" --self-test
    exec php "$HERE/network-proxy-suite-scan.php" --self-test
fi

exec php "$HERE/network-proxy-scan.php" "$@"
