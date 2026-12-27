#!/usr/bin/env bash
# Run in the standalone CI checkout with the pinned binaries installed.
set -euo pipefail
tools=commands/_shared/context-tools.sh
pack=commands/_shared/pack-context.sh
bash "$tools" status
mkdir -p .claude/run
dir="$(mktemp -d .claude/run/context-test-XXXXXXXX)"
trap 'rm -rf -- "$dir"' EXIT
bash "$tools" graph build | jq -e '.files > 0 and .errors == 0'
bash "$tools" graph query GraphQuery --limit 5 >"$dir/slice.json"
jq -e '.graph.state == "fresh" and .entities[0].file == "src/GraphQuery.php" and (.related | length) <= 5' "$dir/slice.json"
bash commands/_shared/gate-context.sh --task-type bug --path src/GraphQuery.php --symbol GraphQuery |
  jq '{gate: ., task: {type:"bug",description:"Graph test",paths:["src/GraphQuery.php"],symbols:["GraphQuery"]}}' >"$dir/request.json"
echo '{"queried":["repository"],"items":[]}' >"$dir/candidates.json"
args=(--request "$dir/request.json" --output "$dir/package.json")
code=0
bash "$pack" lookup --native "${args[@]}" --cache-dir "$dir/cache" || code=$?
test "$code" = 3
test ! -e "$dir/package.json"
args+=(--candidates "$dir/candidates.json" --run-dir .claude/run --graph-slice "$dir/slice.json")
bash "$pack" pack --native "${args[@]}" | jq -e '.status == "packed" and .graph == "hit"'
jq -e '.context.related_code[0].text == "src/GraphQuery.php" and
       .metadata.estimated_tokens <= .metadata.budget.max_tokens and
       .metadata.items_returned <= .metadata.budget.max_items' "$dir/package.json"
if bash "$tools" graph query --help --limit 5; then exit 1; fi
if bash "$pack" pack --native "${args[@]}" --output tracked.json; then exit 1; fi
test ! -e tracked.json
# A failed replacement must preserve both verified executables.
mkdir "$dir/bin"
cat >"$dir/bin/curl" <<'STUB'
#!/bin/sh
while [ "$1" != -o ]; do shift; done
echo invalid > "$2"
STUB
chmod +x "$dir/bin/curl"
if PATH="$PWD/$dir/bin:$PATH" bash "$tools" install --replace; then exit 1; fi
bash "$tools" status
if XDG_CACHE_HOME="$PWD/$dir" bash "$tools" graph build; then exit 1; fi
test ! -e "$dir/ai-olympus"
# Simulate a locked packer on a second installation.
unlink "$dir/bin/curl"
cat >"$dir/bin/mv" <<'STUB'
#!/bin/sh
case "$3" in
  */ai-context-packer) touch "$MARKER"; exit 1 ;;
esac
exec /bin/mv "$@"
STUB
chmod +x "$dir/bin/mv"
tools="$PWD/$tools"
(
  export MARKER="$PWD/$dir/blocked" PATH="$PWD/$dir/bin:$PATH"
  cd "$dir"
  git init -q
  echo '/.tools/' >.gitignore
  mkdir .tools
  echo previous >.tools/ai-code-graph
  if bash "$tools" install --replace; then exit 1; fi
  test -f "$MARKER"
  grep -qx previous .tools/ai-code-graph
)
bash "$tools" status
