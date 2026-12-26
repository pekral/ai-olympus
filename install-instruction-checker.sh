#!/bin/sh
# Install the pinned beta in this development checkout.
set -eu

fail() { printf '%s\n' "$*" >&2; exit 1; }
case "$#:${1-}" in
    0:) replace=no ;;
    1:--replace) replace=yes ;;
    *) fail 'Usage: sh install-instruction-checker.sh [--replace]' ;;
esac

version=0.1.0-beta.5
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
    linux-x86_64) expected=98140f6a3af9709013c51f84132815f5521de10e396f9827339341ff32330f34 ;;
    linux-aarch64) expected=a7a87e1a4aa4cfc398f5caeab8a6cf5c19ba3a3f9013671ca54b1d285598babb ;;
    macos-x86_64) expected=c657c3898b29333f20154841a9c15e4f7dcad70af0a0875fcd8ea4c23618b3c0 ;;
    macos-aarch64) expected=44784175d02a294908ce64671b851e0ac3353ecf0a22727a8d42bab2134084dc ;;
    windows-x86_64) expected=c20c3e87dbb4ce8fc8180816711e6e6362fcaacfc741572736c85ecf8129736a ;;
    windows-aarch64) expected=1f436e546b00321a0515e5f813b9f2def346d3867f54f6002c74cbd3b0027092 ;;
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
