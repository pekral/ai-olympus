#!/usr/bin/env bash
# Only install and Composer's ensure may download tools. Retrieval stays offline.
set -euo pipefail
umask 077
here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=gate-record.sh
. "$here/gate-record.sh"

fail() { echo "context-tools: $*" >&2; exit 1; }
version=0.1.0
suffix=
case "$(uname -s)-$(uname -m)" in
  Linux-x86_64)
    platform=linux-x86_64
    graph_zip=32e289dc9bb713ccd366a8fdae351d4d8ec80d523c1cc6d0230ad8c9be70c79a
    graph_bin=96942852d762907238fad33e898c75296dca5077fd612093b3697a9258956f33
    packer_zip=96702942d1d57a4b6484f068507862f0271d1f2de5715f8fb1e53992b7786e30
    packer_bin=7949e71095bdf3f66774f76caf4195b0ddaef93f8e099cdc02c60256bd32ee37 ;;
  Darwin-arm64)
    platform=macos-aarch64
    graph_zip=ae9c40dad24b12f434503102933a21d67a341b764d30e1735cb57bfb864e55f6
    graph_bin=d989230508aed2255f6f8b96e550f7504b63495d6b08c7106349a1b78d92d6a4
    packer_zip=d6618301c761e9d95931ec97b34059e25af9d494400ca9b169b76186f5b1307b
    packer_bin=c5ad2b3f59583c8902005f4e054ccacedaf8d4a382a72bc54d9129db10fe30f3 ;;
  MINGW*-x86_64|MSYS*-x86_64)
    platform=windows-x86_64
    suffix=.exe
    graph_zip=1af011b79d7b2deaac1488c304e011e4a61f5a553b3c8a4e6ae74955ecafbf7c
    graph_bin=1e2c0ba8c0d4b4823807e70ce16fd5312d5d429f7a6d2dc5ec6326ba17929428
    packer_zip=d35d803f83dbde9c56a0c053b58326bde60fa6ea71c075140a0e335da2c18c95
    packer_bin=b8cfc9bab9c328c440b99c5bd9d632ae0ef38daf6bc752784c5950bd83cda42f ;;
  *) fail 'No native release for this platform.' ;;
esac
graph="./.tools/ai-code-graph$suffix"
packer="./.tools/ai-context-packer$suffix"

matches_pin() {
  [[ -f "$1" && ! -L "$1" && -x "$1" && "$(gate_sha256 "$1")" == "$2" ]]
}

verify() {
  matches_pin "$1" "$2" || fail "Missing or invalid executable: $1"
}

stage() {
  local name="$1" file="$work/$1$suffix" url
  url="https://github.com/agentic-vibes/$name/releases/download/$version/$name-$version-$platform.zip"
  curl -q -fsSL --proto '=https' --proto-redir '=https' --retry 2 --max-time 60 --retry-max-time 90 -o "$work/archive.zip" "$url"
  [[ "$(gate_sha256 "$work/archive.zip")" == "$2" ]] || fail 'Archive SHA-256 mismatch.'
  unzip -p "$work/archive.zip" "$name$suffix" >"$file"
  chmod 755 "$file"
  verify "$file" "$3"
  [[ "$("$file" --version)" == "$name $version" ]] || fail 'Unexpected CLI version.'
}

[[ ! -L .tools && ! -L "$graph" && ! -L "$packer" ]] || fail 'Refusing symbolic links.'
operation="${1:-}"
receipt=.tools/.olympus-context-tools
outside_git=false
if [[ "$operation" == ensure ]]; then
  if matches_pin "$graph" "$graph_bin" && matches_pin "$packer" "$packer_bin"; then exit 0; fi
  [[ "${COMPOSER_DISABLE_NETWORK:-0}" == 0 ]] || fail 'Composer disabled network access.'
  command -v git >/dev/null || fail 'Git is required for automatic installation.'
  [[ ! -L .tools/.gitignore ]] || fail 'Refusing symbolic links.'
  if ! git rev-parse --is-inside-work-tree >/dev/null 2>&1; then
    outside_git=true
    [[ ! -L "$receipt" ]] || fail 'Refusing symbolic links.'
    if [[ -e "$receipt" ]]; then
      if [[ ! -f "$receipt" ]] || ! grep -Fxq 'ai-code-graph ai-context-packer' "$receipt"; then
        fail 'Invalid installation receipt.'
      fi
    else
      [[ ! -e "$graph" ]] || verify "$graph" "$graph_bin"
      [[ ! -e "$packer" ]] || verify "$packer" "$packer_bin"
    fi
  fi
  mkdir -p .tools
  if [[ ! -e .tools/.gitignore ]]; then
    if [[ "$outside_git" == false ]]; then
      for dest in "$graph" "$packer"; do
        [[ ! -e "$dest" ]] || git check-ignore -q -- "$dest" || fail "Refusing to overwrite $dest."
      done
    fi
    (set -C; printf '%s\n' '/ai-code-graph' '/ai-code-graph.exe' '/ai-context-packer' '/ai-context-packer.exe' '/.install-*/' '/.olympus-context-tools' >.tools/.gitignore)
  fi
  set -- install --replace
fi
if [[ "${1:-}" == install ]]; then
  [[ $# == 1 || ( $# == 2 && "$2" == --replace ) ]] || fail 'Usage: context-tools.sh install [--replace]'
  mkdir -p .tools
  for dest in "$graph" "$packer"; do
    [[ ! -e "$dest" || ( -f "$dest" && "${2:-}" == --replace ) ]] || fail "Use install --replace for $dest"
    if [[ "$outside_git" == false ]]; then
      git check-ignore -q -- "$dest" || fail "Ignore $dest before installation."
    fi
  done
  work="$(mktemp -d .tools/.install-XXXXXXXX)"
  trap '
    rm -f -- "$work/archive.zip" "$work/ai-code-graph$suffix" "$work/ai-context-packer$suffix" "$work/previous-graph"
    rmdir "$work"
  ' EXIT
  stage ai-code-graph "$graph_zip" "$graph_bin"
  stage ai-context-packer "$packer_zip" "$packer_bin"
  if [[ -f "$graph" ]]; then cp -p "$graph" "$work/previous-graph"; fi
  mv -f "$work/ai-code-graph$suffix" "$graph"
  if ! mv -f "$work/ai-context-packer$suffix" "$packer"; then
    if [[ -f "$work/previous-graph" ]]; then
      mv -f "$work/previous-graph" "$graph" || {
        trap - EXIT
        fail "Recover the previous graph from $work/previous-graph"
      }
    else
      rm -f -- "$graph"
    fi
    fail 'Cannot replace the packer. Restored the previous installation.'
  fi
  if [[ "$outside_git" == true && ! -e "$receipt" ]]; then
    (set -C; echo 'ai-code-graph ai-context-packer' >"$receipt")
  fi
  exit 0
fi

verify "$graph" "$graph_bin"
verify "$packer" "$packer_bin"
case "${1:-}" in
  status) "$graph" --version; "$packer" --version ;;
  graph)
    shift
    case "${1:-}" in
      build) [[ $# == 1 ]] || fail 'Expected graph build' ;;
      query)
        [[ $# == 4 && "$2" =~ ^[A-Za-z0-9_\\:./{}-]+$ && "$2" != -* && "$3" == --limit && "$4" =~ ^[1-9][0-9]*$ ]] || fail 'Expected graph query SYMBOL --limit N'
        set -- "$@" --format olympus ;;
      *) fail 'Expected graph build or graph query' ;;
    esac
    cache="${XDG_CACHE_HOME:-$HOME/.cache}"
    [[ "$cache" == /* && "$cache" != */../* && "$cache" != */.. ]] || fail 'Expected an absolute cache path.'
    index=/
    IFS=/ read -ra parts <<<"$cache/ai-olympus/code-graph"
    for part in "${parts[@]}"; do
      [[ -n "$part" && "$part" != . ]] || continue
      index="${index%/}/$part"
      [[ ! -L "$index" && ! "$index" -ef . ]] || fail 'Unsafe cache path.'
      if [[ "$1" == build && ! -d "$index" ]]; then mkdir "$index"; fi
      [[ -d "$index" ]] || fail 'Build the private graph index first.'
    done
    if [[ -z "$suffix" ]]; then
      case "$platform" in
        macos-*) permissions="$(stat -f %Lp "$index")" ;;
        *) permissions="$(stat -c %a "$index")" ;;
      esac
      [[ -O "$index" && "$permissions" == 700 ]] || fail 'Expected a private cache directory.'
    fi
    exec "$graph" --index-dir "$index" "$@" ;;
  pack) exec "$packer" "$@" ;;
  *) fail 'Expected install, status, graph or pack.' ;;
esac
