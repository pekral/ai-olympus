#!/bin/sh
# Copy this file into a project and run it from that project's root.
set -eu

fail() { printf '%s\n' "$*" >&2; exit 1; }
case "$#:${1-}" in
    0:) replace=no ;;
    1:--replace) replace=yes ;;
    *) fail 'Usage: sh install-skill-checker.sh [--replace]' ;;
esac

version=0.1.0
tag=$version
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
    darwin_amd64) expected=266a3268c0f2667a7e1176c65efb2bbeefdc56006a641c98a881128865b6aee0 ;;
    darwin_arm64) expected=87017e647a89b77edbb358f701889d5113350b4243cc85b8a873942c9cc6f002 ;;
    linux_amd64) expected=d4dcfed5b5f293a7ddd8eb3cc7ba9c6daa36bb20b0c80194b11283d541de25ea ;;
    linux_arm64) expected=7aee34222caa2c1a2cfd39406d665820581420bafabbc1eef8c77d17cac5b205 ;;
    windows_amd64) expected=cbb583742cc2a22af8c757acbc14e14218366c2154d1c3dac471a9f258bc962c ;;
    windows_arm64) expected=ca3950da731a32892ca0caa0e7d9db6ef43ea256a47f6f9919d1208ed7f3a751 ;;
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
file="skill-checker_${tag}_${os}_${arch}.$ext"
url="https://github.com/agentic-vibes/skill-checker/releases/download/$tag/$file"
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
