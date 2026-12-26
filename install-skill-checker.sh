#!/bin/sh
# Copy this file into a project and run it from that project's root.
set -eu

fail() { printf '%s\n' "$*" >&2; exit 1; }
case "$#:${1-}" in
    0:) replace=no ;;
    1:--replace) replace=yes ;;
    *) fail 'Usage: sh install-skill-checker.sh [--replace]' ;;
esac

version=0.1.0-beta.10
ext=tar.gz
exe=skill-checker
machine=$(uname -m)
case $(uname -s) in
    Darwin) os=darwin ;;
    Linux) os=linux ;;
    MINGW*|MSYS*)
        os=windows
        exe=skill-checker.exe
        ext=zip
        machine=${PROCESSOR_ARCHITEW6432:-${PROCESSOR_ARCHITECTURE:-$machine}}
        ;;
    *) fail 'Supported platforms are macOS, Linux and Windows (Git Bash).' ;;
esac
case "$machine" in
    x86_64|amd64|AMD64) arch=amd64 ;;
    arm64|aarch64|ARM64) arch=arm64 ;;
    *) fail 'Expected an AMD64 or ARM64 machine.' ;;
esac

# Release pins travel with the project. Never trust a checksum from the download itself.
case "${os}_$arch" in
    darwin_amd64) expected=19fe9426510b04c536dc364b8664d14ddca0de56e0ef5277e34a5c1702b9f173 ;;
    darwin_arm64) expected=210b32b99218cfe84daea6a2fdc090eed9e46f0133b48493ff37c38763be4003 ;;
    linux_amd64) expected=f5f300dc1b625dda0ca9f2bfdc9a23148c33d915992f7c0b65a7a623e3554a1b ;;
    linux_arm64) expected=c4bfea7bdce51aed3f68a9ac1437d96a7fa0285e8e11aeb8db65c596938ddef8 ;;
    windows_amd64) expected=6c6fbe29100ec5c60cdc641a7570f24402f9087d0137f3ae99b874acd6388fe8 ;;
    windows_arm64) expected=e77e1234acc006163eebb5b39c79acd1e5ebe109172f5e5c6fa25ca186860b10 ;;
esac

dest=./.tools/$exe
[ ! -L .tools ] && [ ! -L "$dest" ] || fail 'Refusing a symbolic link at the install location.'
if [ ! -d .tools ]; then
    mkdir .tools
    printf '%s\n' '/skill-checker' '/skill-checker.exe' '/.install-*/' > .tools/.gitignore
fi
if [ -e "$dest" ]; then
    [ -f "$dest" ] || fail "Expected a regular file at $dest"
    [ "$replace" = yes ] || fail "$dest already exists. Use --replace to reinstall."
fi

work=$(mktemp -d ./.tools/.install-XXXXXXXX)
trap 'rm -rf "$work"' EXIT
file="skill-checker_v${version}_${os}_${arch}.$ext"
url="https://github.com/agentic-vibes/skill-checker/releases/download/v$version/$file"
(
    cd "$work"
    curl -q -fsSL --proto '=https' --proto-redir '=https' -o "$file" "$url"
    if command -v sha256sum >/dev/null 2>&1; then
        actual=$(sha256sum "$file")
    else
        actual=$(shasum -a 256 "$file")
    fi
    [ "${actual%% *}" = "$expected" ] || fail 'Archive SHA-256 mismatch.'
    if [ "$ext" = zip ]; then
        # PowerShell expands its own environment variable.
        # shellcheck disable=SC2016
        ZIP_FILE="$file" powershell.exe -NoProfile -NonInteractive -Command \
            'Expand-Archive -LiteralPath $env:ZIP_FILE -DestinationPath . -ErrorAction Stop'
    else
        tar -xzf "$file" "$exe"
    fi
    [ "$("./$exe" --version)" = "skill-checker $version" ] || fail 'Unexpected CLI version.'
)
mv -f "$work/$exe" "$dest"
printf 'Installed skill-checker %s at %s\n' "$version" "$dest"
