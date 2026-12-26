#!/bin/sh
# Install the pinned release in this development checkout.
set -eu

fail() { printf '%s\n' "$*" >&2; exit 1; }
case "$#:${1-}" in
    0:) replace=no ;;
    1:--replace) replace=yes ;;
    *) fail 'Usage: sh install-instruction-checker.sh [--replace]' ;;
esac

version=0.1.0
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
    linux-x86_64) expected=e1b40ea26bccd175653e29789ddcf03f3786f98a8cb9ef0085534595ed8eb3fc ;;
    linux-aarch64) expected=a841e02b02f684983c15d8d9c849537b3872cb69f5c13407c62bcbb5f73912c5 ;;
    macos-x86_64) expected=68d2ab5d2cd8568c5645aa3db78721e5e22b455477a412d07519b04f79f0440c ;;
    macos-aarch64) expected=ee30d5a20943b410896d1c700a7681ba75d8ec871f70c6dc077263774d659ec9 ;;
    windows-x86_64) expected=68c4637931f8b7bdd615708ce86b65d94d2e8c79761423b9754291bf19c71e69 ;;
    windows-aarch64) expected=3d3487c03bcf69d3c4c6796bb1372187c1c1a43a3ffa2b7665c7a341014ad7cf ;;
    *) fail 'No binary for this platform.' ;;
esac

exe=ai-instruction-checker$suffix
dest=./.tools/$exe
[ ! -L .tools ] && [ ! -L "$dest" ] || fail 'Refusing a symbolic link at the install location.'
mkdir -p .tools
if [ -e "$dest" ]; then
    [ -f "$dest" ] || fail "Expected a regular file at $dest"
    [ "$replace" = yes ] || fail "$dest already exists. Use --replace to reinstall."
fi

work=$(mktemp -d ./.tools/.install-XXXXXXXX)
trap 'rm -rf "$work"' EXIT
file=ai-instruction-checker-$version-$os-$arch$suffix
url="https://github.com/agentic-vibes/ai-instruction-checker/releases/download/$version/$file"
curl -q -fsSL --proto '=https' --proto-redir '=https' -o "$work/$exe" "$url"
if command -v sha256sum >/dev/null 2>&1; then
    actual=$(sha256sum "$work/$exe")
else
    actual=$(shasum -a 256 "$work/$exe")
fi
[ "${actual%% *}" = "$expected" ] || fail 'Binary SHA-256 mismatch.'
chmod 755 "$work/$exe"
[ "$("$work/$exe" --version)" = "ai-instruction-checker $version" ] || fail 'Unexpected CLI version.'
mv -f "$work/$exe" "$dest"
printf 'Installed ai-instruction-checker %s at %s\n' "$version" "$dest"
