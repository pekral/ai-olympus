#!/bin/sh
# Install the pinned release in a checkout or a consuming Composer project.
set -eu
umask 077

fail() { printf '%s\n' "$*" >&2; exit 1; }
case "$#:${1-}" in
    0:) replace=no ;;
    1:--replace) replace=yes ;;
    1:--ensure) replace=auto ;;
    *) fail 'Usage: sh install-instruction-checker.sh [--replace|--ensure]' ;;
esac

version=0.2.0
suffix=
machine=$(uname -m)
case $(uname -s) in
    Darwin) os=macos ;;
    Linux) os=linux ;;
    MINGW*|MSYS*)
        os=windows
        suffix=.exe
        machine=${PROCESSOR_ARCHITEW6432:-${PROCESSOR_ARCHITECTURE:-$machine}}
        ;;
    *) fail 'Supported platforms are macOS, Linux and Windows (Git Bash).' ;;
esac
case "$machine" in
    x86_64|amd64|AMD64) arch=x86_64 ;;
    arm64|aarch64|ARM64) arch=aarch64 ;;
    *) fail 'Expected an AMD64 or ARM64 machine.' ;;
esac

# Pin the binary itself before granting execute permission.
case "$os-$arch" in
    linux-x86_64) expected=eff882b79c9e3e1b6c9106822ded33b656360a115ae88d2238cbb20deebd1031 ;;
    linux-aarch64) expected=9a042e6b589b884c9263920e3ca2f62d44df8e3df147f208345314a817f4638b ;;
    macos-x86_64) expected=b04ca627415434dfb617b7b95359a1770e74b313aa5c400049fe6dd0f21263b9 ;;
    macos-aarch64) expected=23702e983491e7a0220606b6e13bd34e37f95d8a98ed871a707ada15483aed46 ;;
    windows-x86_64) expected=1f813056bd3d61d66e9c1475ff6a4dfa594098033d32f9e5d564d995c839ff37 ;;
    windows-aarch64) expected=e0fa2d7debccb4247cc459e25e8b4a5e1bd5c9a0ef149ba52886f79c838be676 ;;
    *) fail 'No binary for this platform.' ;;
esac

exe=ai-instruction-checker$suffix
dest=./.tools/$exe

matches_pin() {
    if command -v sha256sum >/dev/null 2>&1; then
        actual=$(sha256sum "$1") || return 1
    else
        actual=$(shasum -a 256 "$1") || return 1
    fi
    [ "${actual%% *}" = "$expected" ]
}

[ ! -L .tools ] && [ ! -L "$dest" ] || fail 'Refusing a symbolic link at the install location.'
if [ -e "$dest" ]; then
    [ -f "$dest" ] || fail "Expected a regular file at $dest"
    [ "$replace" != no ] || fail "$dest already exists. Use --replace to reinstall."
fi

if [ "$replace" = auto ]; then
    # shellcheck source=commands/_shared/checker-install.sh
    . "$(dirname "$0")/commands/_shared/checker-install.sh"
    prepare_checker ai-instruction-checker "$dest"
else
    mkdir -p .tools
fi

work=$(mktemp -d ./.tools/.install-XXXXXXXX)
trap 'rm -f -- "$work/$exe"; rmdir "$work"' EXIT
file=ai-instruction-checker-$version-$os-$arch$suffix
url="https://github.com/agentic-vibes/ai-instruction-checker/releases/download/$version/$file"
curl -q -fsSL --proto '=https' --proto-redir '=https' --retry 2 --max-time 60 --retry-max-time 90 -o "$work/$exe" "$url"
matches_pin "$work/$exe" || fail 'Binary SHA-256 mismatch.'
chmod 755 "$work/$exe"
[ "$("$work/$exe" --version)" = "ai-instruction-checker $version" ] || fail 'Unexpected CLI version.'
mv -f "$work/$exe" "$dest"
if [ "$replace" = auto ]; then record_checker; fi
printf 'Installed ai-instruction-checker %s at %s\n' "$version" "$dest"
