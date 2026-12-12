#!/usr/bin/env bash
# shellcheck shell=bash

set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
exec php "$HERE/network-proxy-scan.php" "$@"
