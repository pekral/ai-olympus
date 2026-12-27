#!/usr/bin/env bash
# Run in the standalone CI checkout with the pinned binaries installed.
set -euo pipefail
tools=("$HOME/.local/bin/ai-team" project-tools context)
pack=("$HOME/.local/bin/ai-team" pack-context)
"${tools[@]}" status
mkdir -p .claude/run
dir="$(mktemp -d .claude/run/context-test-XXXXXXXX)"
trap 'rm -rf -- "$dir"' EXIT
"${tools[@]}" graph build | jq -e '.files > 0 and .errors == 0'
"${tools[@]}" graph query GraphQuery --limit 5 >"$dir/slice.json"
jq -e '.graph.state == "fresh" and .entities[0].file == "src/GraphQuery.php" and (.related | length) <= 5' "$dir/slice.json"
"$HOME/.local/bin/ai-team" gate-context --task-type bug --path src/GraphQuery.php --symbol GraphQuery |
  jq '{gate: ., task: {type:"bug",description:"Graph test",paths:["src/GraphQuery.php"],symbols:["GraphQuery"]}}' >"$dir/request.json"
echo '{"queried":["repository"],"items":[]}' >"$dir/candidates.json"
args=(--request "$dir/request.json" --output "$dir/package.json")
code=0
"${pack[@]}" lookup --native "${args[@]}" --cache-dir "$dir/cache" || code=$?
test "$code" = 3
test ! -e "$dir/package.json"
args+=(--candidates "$dir/candidates.json" --run-dir .claude/run --graph-slice "$dir/slice.json")
"${pack[@]}" pack --native "${args[@]}" | jq -e '.status == "packed" and .graph == "hit"'
jq -e '.context.related_code[0].text == "src/GraphQuery.php" and
       .metadata.estimated_tokens <= .metadata.budget.max_tokens and
       .metadata.items_returned <= .metadata.budget.max_items' "$dir/package.json"
if "${tools[@]}" graph query --help --limit 5; then exit 1; fi
if "${pack[@]}" pack --native "${args[@]}" --output tracked.json; then exit 1; fi
test ! -e tracked.json
# A failed replacement must preserve both verified executables.
mkdir "$dir/bin"
cat >"$dir/bin/curl" <<'STUB'
#!/bin/sh
while [ "$1" != -o ]; do shift; done
echo invalid > "$2"
STUB
chmod +x "$dir/bin/curl"
if PATH="$PWD/$dir/bin:$PATH" "${tools[@]}" install --replace; then exit 1; fi
"${tools[@]}" status
if XDG_CACHE_HOME="$PWD/$dir" "${tools[@]}" graph build; then exit 1; fi
test ! -e "$dir/ai-olympus"
# ai-team tests the second rename failure directly in failed_second_rename_restores_graph.
