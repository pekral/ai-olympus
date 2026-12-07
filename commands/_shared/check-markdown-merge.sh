#!/usr/bin/env bash
# Usage: check-markdown-merge.sh <scope|check> <trusted-base-sha> <trusted-head-sha>
# Exit 0: eligible scope or passed check. Exit 4: failed check. Exit 5: use the full gate.
set -euo pipefail

mode=${1-}
base=${2-}
head=${3-}
if [[ $# != 3 || ( "$mode" != scope && "$mode" != check ) || ! "$base" =~ ^[0-9a-f]{40}$ || ! "$head" =~ ^[0-9a-f]{40}$ ]]; then
  exit 5
fi

git_read() {
  git --no-pager --no-lazy-fetch --no-replace-objects "$@"
}

markdown_blob_is_text() {
  local size without_nul
  size="$(git_read cat-file -s "$1")" || return 1
  without_nul="$(git_read cat-file blob "$1" | LC_ALL=C tr -d '\000' | wc -c)" || return 1
  (( size == without_nul ))
}

git_read merge-base --is-ancestor "$base" "$head" || exit 5
diff_args=(--no-ext-diff --no-textconv --no-renames --ignore-submodules=none "$base" "$head" --)

if ! git_read diff --raw --no-abbrev -z "${diff_args[@]}" | (
  count=0
  while IFS= read -r -d '' metadata; do
    IFS= read -r -d '' changed_path || exit 5
    IFS=' ' read -r old_mode new_mode old_blob new_blob status <<< "$metadata"
    [[ "$changed_path" == *.md ]] || exit 5
    case "$old_mode/$new_mode/$status" in
      :100644/100644/M|:000000/100644/A|:100644/000000/D) ;;
      *) exit 5 ;;
    esac
    [[ "$status" == A ]] || markdown_blob_is_text "$old_blob" || exit 5
    [[ "$status" == D ]] || markdown_blob_is_text "$new_blob" || exit 5
    count=$((count + 1))
  done
  (( count > 0 ))
); then
  exit 5
fi

if ! git_read diff --numstat -z "${diff_args[@]}" | (
  while IFS= read -r -d '' record; do
    [[ "$record" != $'-\t-\t'* ]] || exit 5
  done
); then
  exit 5
fi

if [[ "$mode" == check ]] && ! git_read diff --check "${diff_args[@]}"; then
  exit 4
fi

printf 'markdown-gate=%s head=%s base=%s\n' "$mode" "$head" "$base"
