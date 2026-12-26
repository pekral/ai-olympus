#!/bin/sh
# Copy this file into a project and run it from that project's root.
set -eu

fail() { printf '%s\n' "$*" >&2; exit 1; }
case "$#:${1-}" in
    0:) replace=no ;;
    1:--replace) replace=yes ;;
    *) fail 'Usage: sh install-skill-checker.sh [--replace]' ;;
esac

version=0.1.0-beta.9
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
    darwin_amd64) expected=d8eb3fca595386b4b069052e98d408c87d86d1c7295116185f5bd13f59792e72 ;;
    darwin_arm64) expected=4b5ae06d0c7d3bf26fc5ffdf1ff085887eb4094cc3f8b1a81eb08331b49e6172 ;;
    linux_amd64) expected=f34f86edb67c44a1404e173652b07f40f2d7078782028f2ee38e698ab779bc54 ;;
    linux_arm64) expected=61e2c3bd19c56f79a272838b8af39d250f150d33e3587aca3ac4c7588546a6d3 ;;
    windows_amd64) expected=c3e2bdb9733bb230fceb9fd0f06c0c8120edd11f15a650ab71c9bb6668fc3997 ;;
    windows_arm64) expected=a472856ed7a6a7fbf03e96695576d04f35febf5a01f4c4c72fb5dfa1e5594be6 ;;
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
