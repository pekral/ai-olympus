#!/usr/bin/env bash
# Krang's offline workflow checks. Only explicit installation accesses GitHub.
set -euo pipefail
umask 077
here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
assets="$here/agentic-vibes"
bin="$HOME/.local/bin"
home="${AI_OLYMPUS_HOME:-$HOME/.ai-olympus}"
fail() { echo "agentic-vibes: $*" >&2; exit 2; }

install_tools() {
  local name linux mac windows platform digest suffix='' version=0.1.0
  mkdir -p "$bin"
  while read -r name linux mac windows; do
    case "$(uname -s)-$(uname -m)" in
      Linux-x86_64) platform="linux-x86_64"; digest="$linux" ;;
      Darwin-arm64) platform="macos-aarch64"; digest="$mac" ;;
      MINGW*-x86_64|MSYS*-x86_64) platform="windows-x86_64"; digest="$windows"; suffix=.exe ;;
      *) fail 'Unsupported platform' ;;
    esac
    if [[ -e "$bin/$name$suffix" || -L "$bin/$name$suffix" ]]; then
      [[ "$("$bin/$name$suffix" --version)" == "$name $version" ]] || fail "Check existing $name"
      continue
    fi
    curl -q -fsSL --proto '=https' --proto-redir '=https' --retry 2 --max-time 90 -o "$tmp/release.zip" \
      "https://github.com/agentic-vibes/$name/releases/download/$version/$name-$version-$platform.zip"
    [[ "$(gate_sha256 "$tmp/release.zip")" == "$digest" ]] || fail "Invalid archive for $name"
    unzip -p "$tmp/release.zip" "$name$suffix" > "$tmp/$name$suffix"
    chmod 700 "$tmp/$name$suffix"
    [[ "$("$tmp/$name$suffix" --version)" == "$name $version" ]] || fail "Invalid version for $name"
    mv -n "$tmp/$name$suffix" "$bin/"
  done < "$assets/releases.txt"
}

replay() {
  local base head traces
  base="$(git rev-parse --verify --end-of-options "$1^{commit}")"
  head="$(git rev-parse --verify HEAD)"
  traces="$(cd -- "$2" && pwd -P)"
  shift 2
  [[ -f "$traces/olympus.jsonl" && ! -L "$traces/olympus.jsonl" ]] || fail 'Expected a regular olympus.jsonl'
  cp "$traces/olympus.jsonl" "$tmp/olympus.jsonl"
  bash "$here/plan-route.sh" "$@" > "$tmp/plan.json"
  # Evals 0.1.0 checks only the literal review action's role. Bind all specialist stages.
  jq -es --slurpfile plan "$tmp/plan.json" '
    ($plan[0].stages | map(select(.role) | {key:.id,value:.role}) | from_entries) as $roles |
    all(.[]; .source!="runner" or ($roles[.action] == null or $roles[.action] == .role))
  ' "$tmp/olympus.jsonl" >/dev/null || fail "Trace does not match the specialist roles"
  jq -e --arg head "$head" '
    .plan_id as $plan | [.stages[].id] as $ids | if ($ids|length)==0 then error("empty route") else
    {version:1,id:"krang",cases:[{id:"olympus",revision:$head,assignment:"Execute the Olympus route",
      fields:{"/plan_id":$plan},files:{},stages:$ids,allowed:$ids,forbidden:[],counts:{},reviewer:"leonardo",
      max_actions:($ids|length),timeout_ms:86400000}]} end' "$tmp/plan.json" > "$tmp/suite.json"
  # Keep the policy outside the checkout. Encode every argv as a TOML-compatible JSON array.
  {
    printf 'version = 1\ntoolchain = "agentic-vibes-0.1.0"\n[tiers]\nfull = ["integrity","replay"]\npr = ["integrity"]\n'
    printf '[checks.integrity]\nkind = "cacheable"\ncwd = "."\ntimeout_seconds = 120\nargv = '
    jq -nc --args '$ARGS.positional' -- "$bin/ai-test-integrity" scan --base "$base" --head "$head"
    printf '[checks.replay]\nkind = "fresh"\ncwd = "."\ntimeout_seconds = 120\nargv = '
    jq -nc --args '$ARGS.positional' -- "$bin/ai-agent-evals" replay "$tmp" --traces "$tmp"
  } > "$tmp/gate.toml"
  "$bin/ai-quality-gate" run --store "$tmp/workflow-gate" --tier full --rev "$head" --policy "$tmp/gate.toml" --format json
}

# The existing stream interleaves anonymous run summaries and agent-v1 calls.
# Preserve one stable line per record so the native importer can verify its prefix.
metrics() {
  jq -c 'if .kind=="agent-v1" then
    {run,id,parent,role:.agent,model,phase,revision:.sha,attempt,iteration,outcome,
     start_ms:.start,end_ms:.end,rollup,input,output,cache:.cached,
     reported_microusd:.microUSD,estimated_microusd:.estimateMicroUSD,estimate_source:.priceSource}
    elif has("final_tier") then
    {timestamp,initial_tier,final_tier,status,reviews:.review_rounds,dispatches:.agent_dispatches,
     critical:.findings.critical,moderate:.findings.moderate,input_tokens,output_tokens,
     gate_ms:(if .gate_seconds then .gate_seconds*1000 else null end)}
    else error("unknown Olympus metric") end' "$home/metrics.jsonl" > "$tmp/metrics.jsonl"
  "$bin/ai-agent-metrics" --store "$home/metrics" import --source olympus \
    --format olympus-jsonl --file "$tmp/metrics.jsonl" --strict >&2
  "$bin/ai-agent-metrics" --store "$home/metrics" stats --last all
}

tmp="$(mktemp -d)"
trap 'rm -rf -- "$tmp"' EXIT
case "${1:-}" in
  install|replay)
    # shellcheck source=gate-record.sh
    . "$here/gate-record.sh"
    if [[ "$1" == install ]]; then
      install_tools
    else
      [[ $# -ge 5 ]] || fail 'replay BASE TRACES --tier TIER'
      shift
      replay "$@"
    fi ;;
  contracts)
    [[ $# == 4 && ( "$2" == plan || "$2" == install || "$2" == update ) ]] || fail 'contracts plan|install|update PROJECT TARGET'
    # Claude discovers every Markdown file under commands as a slash command.
    # Restore the bundle names in private staging before installer validation.
    skill=skills/ai-contracts
    mkdir -p "$tmp/$skill/references"
    cp "$assets/contracts/bundle.json" "$tmp/"
    for source in "$assets/contracts/$skill"/*.md.inc "$assets/contracts/$skill/references"/*.md.inc; do
      relative="${source#"$assets/contracts/"}"
      cp "$source" "$tmp/${relative%.inc}"
    done
    "$bin/ai-agent-installer" "$2" "$tmp" --project "$3" --target "$4" ;;
  stats) metrics ;;
  *) fail 'Expected install, contracts, replay BASE TRACES --tier TIER, or stats' ;;
esac
