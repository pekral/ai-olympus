#!/usr/bin/env bash
# Bounded wide-merge inventory and guarded GraphQL branch update for issue #729.
set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
LOADER="$HERE/../../code-review-github/scripts/load-issue.sh"

usage() {
  printf '%s\n' 'Usage: wide-merge-preflight.sh preflight --candidate <loader-json> --output <json>' >&2
  printf '%s\n' '       wide-merge-preflight.sh update --bundle <json> --row <json> --decision <json>' >&2
}
unknown() { jq -cn --arg reason "$1" '{inventory:"unknown",reason:$reason,wide:null,rows:[]}'; }
valid_oid() { [[ "$1" =~ ^[0-9a-f]{40}$ ]]; }
valid_utf8() { printf '%s' "$1" | php -r 'exit(preg_match("//u", stream_get_contents(STDIN)) === 1 ? 0 : 1);'; }

append_row() {
  local rows="$1" row="$2" next
  next="$(mktemp "${rows}.XXXXXX")"
  jq -s '.[0] + [.[1]]' "$rows" "$row" >"$next"
  mv "$next" "$rows"
}

# --no-messages leaves the documented byte protocol: a tree OID followed by
# zero or more NUL-delimited conflict filenames.  Read it as bytes: a filename
# may contain a literal LF, tab, or UTF-8.  Exit status, not filename count,
# determines whether the merge conflicts.
parse_conflict_filenames() {
  local stream="$1" tree='' filename=''
  local -a filenames=()
  {
    IFS= read -r -d '' tree || return 1
    valid_oid "$tree" || return 1
    while IFS= read -r -d '' filename; do
      [[ -n "$filename" && "$filename" != /* ]] || return 1
      valid_utf8 "$filename" || return 1
      case "/$filename/" in */./*|*/../*) return 1 ;; esac
      filenames+=("p$filename")
    done
    [[ -z "$filename" ]] || return 1
  } <"$stream"
  jq -cn --arg tree "$tree" --args '{tree:$tree,conflictFiles:($ARGS.positional|map(.[1:]))}' "${filenames[@]+"${filenames[@]}"}"
}

bundle_fingerprint() {
  jq -ceS 'del(.fingerprint)' "$1" | shasum -a 256 | awk '{print $1}'
}

# All repository reads for this simulation start in the private scratch directory.
# Clear injected Git configuration before even asking Git for its version.
conflict_git() (
  local variable
  for variable in "${!GIT_@}"; do unset "$variable"; done
  unset SSH_ASKPASS BASH_ENV ENV
  export GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1 GIT_ATTR_NOSYSTEM=1
  export GIT_NO_REPLACE_OBJECTS=1 GIT_NO_LAZY_FETCH=1 GIT_ALLOW_PROTOCOL=https
  export GIT_TERMINAL_PROMPT=0 GIT_OPTIONAL_LOCKS=0 GIT_CEILING_DIRECTORIES="${scratch%/*}"
  cd "$scratch" || return 1
  command git -c core.hooksPath=/dev/null -c core.fsmonitor=false -c core.attributesFile=/dev/null \
    -c credential.helper= -c protocol.allow=never -c protocol.https.allow=always \
    -c submodule.recurse=false -c fetch.recurseSubmodules=false -c maintenance.auto=false "$@" </dev/null
)

preflight() (
  local candidate='' output='' scratch='' cursor='' raw='' page='' record='' status=0
  local repo='' number='' url='' head='' base='' parsed='' fingerprint=''
  local pages=0
  while [[ $# -gt 0 ]]; do
    case "$1" in
      --candidate) candidate="$2"; shift 2 ;;
      --output) output="$2"; shift 2 ;;
      *) usage; return 2 ;;
    esac
  done
  [[ -f "$candidate" && -n "$output" ]] || { usage; return 2; }
  if ! jq -e '
    .kind == "pr" and (.repo.nameWithOwner | type == "string" and test("^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$"))
    and (.number | type == "number" and floor == . and . > 0) and .url == ("https://github.com/" + .repo.nameWithOwner + "/pull/" + (.number|tostring))
    and (.url|type) == "string" and (.headRefOid|type) == "string" and (.headRefOid|test("^[0-9a-f]{40}$"))
    and (.baseRefOid|type) == "string" and (.baseRefOid|test("^[0-9a-f]{40}$"))
  ' "$candidate" >/dev/null; then
    unknown candidate-unpinned >"$output"; return 0
  fi
  repo="$(jq -r '.repo.nameWithOwner' "$candidate")"
  number="$(jq -r '.number' "$candidate")"
  scratch="$(mktemp -d)"
  trap 'rm -rf -- "$scratch"' EXIT
  scratch="$(cd -P -- "$scratch" && pwd)" || { unknown scratch-init-failed >"$output"; return 0; }
  local git_version
  git_version="$(conflict_git version)" || { unknown unsupported-git >"$output"; return 0; }
  if [[ ! "$git_version" =~ ^git\ version\ ([0-9]+)\.([0-9]+) ]] ||
     (( BASH_REMATCH[1] < 2 || (BASH_REMATCH[1] == 2 && BASH_REMATCH[2] < 38) )); then
    unknown unsupported-git >"$output"; return 0
  fi
  conflict_git init --bare --template= -q "$scratch/repo.git" || { unknown scratch-init-failed >"$output"; return 0; }
  printf '[]' >"$scratch/discovered.json"

  local list_query
  local -a pagination=()
  list_query="$(cat <<'GRAPHQL'
query($owner:String!,$name:String!,$after:String) {
  repository(owner:$owner,name:$name) {
    pullRequests(states:OPEN,first:50,after:$after) {
      nodes { number url id headRefOid baseRefOid isCrossRepository }
      pageInfo { hasNextPage endCursor }
    }
  }
}
GRAPHQL
)"
  while :; do
    pages=$((pages + 1)); (( pages <= 100 )) || { unknown pagination-limit >"$output"; return 0; }
    if [[ -n "$cursor" ]]; then pagination=(-f "after=$cursor"); fi
    if ! raw="$(gh api graphql -f query="$list_query" -F owner="${repo%%/*}" -F name="${repo#*/}" "${pagination[@]+"${pagination[@]}"}" 2>/dev/null)"; then
      unknown discovery-failed >"$output"; return 0
    fi
    if ! page="$(printf '%s' "$raw" | jq -ce --arg repo "$repo" --argjson candidate "$number" '
      def oid: type == "string" and test("^[0-9a-f]{40}$");
      .data.repository.pullRequests as $p
      | if (.errors // []) != [] or ($p|type) != "object" or ($p.nodes|type) != "array"
           or ($p.pageInfo|type) != "object" or ($p.pageInfo|has("endCursor")|not) or ($p.pageInfo.hasNextPage|type) != "boolean"
           or (($p.pageInfo.endCursor != null) and (($p.pageInfo.endCursor|type) != "string"))
           or ($p.pageInfo.hasNextPage and (($p.pageInfo.endCursor|type) != "string" or ($p.pageInfo.endCursor|length) == 0))
           or any($p.nodes[]; (.number|type) != "number" or (.url|type) != "string"
             or .url != ("https://github.com/" + $repo + "/pull/" + (.number|tostring))
             or (.id|type) != "string" or (.id|length) == 0 or (.headRefOid|oid|not)
             or (.baseRefOid|oid|not) or (.isCrossRepository|type) != "boolean")
        then error("malformed discovery")
        else {nodes:[$p.nodes[]|select(.number != $candidate)],pageInfo:$p.pageInfo}
        end
    ')"; then
      unknown discovery-malformed >"$output"; return 0
    fi
    jq -s '.[0] + .[1].nodes' "$scratch/discovered.json" <(printf '%s' "$page") >"$scratch/next.json"
    mv "$scratch/next.json" "$scratch/discovered.json"
    [[ "$(jq -r '.pageInfo.hasNextPage' <<<"$page")" == false ]] && break
    cursor="$(jq -r '.pageInfo.endCursor' <<<"$page")"
  done
  if ! jq -e '[.[].id]|length == (unique|length)' "$scratch/discovered.json" >/dev/null; then
    unknown discovery-duplicate >"$output"; return 0
  fi

  printf '[]' >"$scratch/rows.json"
  while IFS= read -r record <&9; do
    url="$(jq -r '.url' <<<"$record")"
    if ! "$LOADER" --branch-update-evidence "$url" >"$scratch/loaded.json"; then unknown loader-failed >"$output"; return 0; fi
    if ! jq -e --argjson listed "$record" '
      .kind == "pr" and (.branchUpdateEvidence.status == "complete")
      and .branchUpdateEvidence.pullRequestId == $listed.id and .branchUpdateEvidence.url == $listed.url
      and .branchUpdateEvidence.headRefOid == $listed.headRefOid and .branchUpdateEvidence.baseRefOid == $listed.baseRefOid
      and .branchUpdateEvidence.isCrossRepository == $listed.isCrossRepository
      and (.branchUpdateEvidence.contributorIds|type) == "array"
      and ((.branchUpdateEvidence.contributorIds|length) == 1)
      and (.branchUpdateEvidence.contributorIds[0]|type) == "string" and (.branchUpdateEvidence.contributorIds[0]|length) > 0
    ' "$scratch/loaded.json" >/dev/null; then unknown loader-pin-mismatch >"$output"; return 0; fi
    [[ "$(jq -r '.isCrossRepository' <<<"$record")" == false ]] || { unknown fork-human-needed >"$output"; return 0; }
    head="$(jq -r '.headRefOid' <<<"$record")"; base="$(jq -r '.headRefOid' "$candidate")"
    if ! conflict_git -C "$scratch/repo.git" -c 'credential.https://github.com.helper=!gh auth git-credential' fetch -q --no-tags --no-write-fetch-head "https://github.com/$repo.git" "$head" "$base"; then unknown object-fetch-failed >"$output"; return 0; fi
    set +e
    conflict_git -C "$scratch/repo.git" merge-tree --write-tree --name-only -z --no-messages "$head" "$base" >"$scratch/merge-tree.bin"
    status=$?
    set -e
    if [[ "$status" == 0 || "$status" == 1 ]]; then
      if ! parsed="$(parse_conflict_filenames "$scratch/merge-tree.bin")"; then unknown merge-tree-malformed >"$output"; return 0; fi
    fi
    if [[ "$status" == 0 ]] && ! jq -e '.conflictFiles == []' <<<"$parsed" >/dev/null; then
      unknown merge-tree-malformed >"$output"; return 0
    fi
    case "$status" in
      0) jq -cn --argjson row "$record" --arg contributor "$(jq -r '.branchUpdateEvidence.contributorIds[0]' "$scratch/loaded.json")" '$row + {contributorId:$contributor,conflict_status:"clean",conflict_files:[]}' >"$scratch/row.json" ;;
      1)
        jq -cn --argjson row "$record" --arg contributor "$(jq -r '.branchUpdateEvidence.contributorIds[0]' "$scratch/loaded.json")" --argjson protocol "$parsed" '$row + {contributorId:$contributor,conflict_status:"conflict",conflict_files:$protocol.conflictFiles}' >"$scratch/row.json"
        ;;
      *) unknown merge-tree-unknown >"$output"; return 0 ;;
    esac
    append_row "$scratch/rows.json" "$scratch/row.json"
  done 9< <(jq -c '.[]' "$scratch/discovered.json")

  jq -nc --slurpfile candidate "$candidate" --slurpfile rows "$scratch/rows.json" '
    {inventory:"complete",candidate:{url:$candidate[0].url,head:$candidate[0].headRefOid,base:$candidate[0].baseRefOid},rows:$rows[0]}
    | .wide = (if any(.rows[]; .conflict_status == "conflict" and (.conflict_files | length) == 0) then null else any(.rows[]; .conflict_status == "conflict") end)
  ' >"$scratch/bundle.json"
  fingerprint="$(bundle_fingerprint "$scratch/bundle.json")" || { unknown fingerprint-failed >"$output"; return 0; }
  jq -c --arg fingerprint "$fingerprint" '. + {fingerprint:$fingerprint}' "$scratch/bundle.json" >"$output"
)

update() (
  local bundle='' row='' decision='' fresh='' id='' head='' response=''
  while [[ $# -gt 0 ]]; do
    case "$1" in
      --bundle) bundle="$2"; shift 2 ;;
      --row) row="$2"; shift 2 ;;
      --decision) decision="$2"; shift 2 ;;
      *) usage; return 2 ;;
    esac
  done
  [[ -f "$bundle" && -f "$row" && -f "$decision" ]] || { usage; return 2; }
  # Validate and use one snapshot even if a caller replaces its artifacts during a reload.
  local scratch
  scratch="$(mktemp -d)"
  trap 'rm -rf -- "$scratch"' EXIT
  cp "$bundle" "$scratch/bundle"
  cp "$row" "$scratch/row"
  cp "$decision" "$scratch/decision"
  bundle="$scratch/bundle"; row="$scratch/row"; decision="$scratch/decision"
  # The existing open-merge-decision gate authenticates the human.  This
  # command accepts only that decision's complete, exact bundle binding.
  local fingerprint merged default_branch merged_head
  fingerprint="$(bundle_fingerprint "$bundle")" || { jq -cn '{result:"human-needed"}'; return 0; }
  if ! jq -ne --arg fingerprint "$fingerprint" --slurpfile bundle "$bundle" --slurpfile row "$row" --slurpfile decision "$decision" '
    def oid: type == "string" and test("^[0-9a-f]{40}$");
    $bundle[0] as $b | $row[0] as $r | $decision[0] as $d
    | ([$bundle,$row,$decision] | all(length == 1)) and ($b.inventory == "complete" and $b.wide == true and ($b.fingerprint|type) == "string" and ($b.fingerprint|test("^[0-9a-f]{64}$")))
    and (($b.candidate.url|type) == "string") and ($b.candidate.head|oid)
    and (($r.id|type) == "string") and (($r.id|length) > 0) and (($r.url|type) == "string") and ($r.headRefOid|oid) and ($r.baseRefOid|oid)
    and ($r.isCrossRepository == false) and (($r.contributorId|type) == "string") and (($r.contributorId|length) > 0)
    and ($b.fingerprint == $fingerprint) and ([$b.rows[] | select(. == $r)] | length) == 1
    and ($d.answer == "merge-and-update-all") and ($d.bundleFingerprint == $b.fingerprint)
    and ($d.candidate.url == $b.candidate.url) and ($d.candidate.head == $b.candidate.head)
    and (($d.updates|type) == "array") and
       (($d.updates | sort_by(.pullRequestId)) == ($b.rows | map({pullRequestId:.id,url,head:.headRefOid,contributorId}) | sort_by(.pullRequestId)))
  ' >/dev/null; then jq -cn '{result:"human-needed"}'; return 0; fi

  # Verify the authorized change of the default base from GitHub after the merge.
  if ! merged="$("$LOADER" "$(jq -r '.candidate.url' "$bundle")" --known-proof)" ||
     ! merged_head="$(jq -er --slurpfile bundle "$bundle" '
       select(.kind == "pr" and .state == "MERGED" and .url == $bundle[0].candidate.url
         and .headRefOid == $bundle[0].candidate.head and .baseRefName == .knownProof.defaultBranch
         and (.baseRefName | type == "string" and length > 0) and (.mergeCommit | type == "string" and test("^[0-9a-f]{40}$")))
       | .mergeCommit' <<<"$merged")"; then jq -cn '{result:"human-needed"}'; return 0; fi
  default_branch="$(jq -r '.baseRefName' <<<"$merged")"
  # Reload immediately before the only mutation; its current fields alone
  # determine identity, fork status, and viewer capability.
  if ! fresh="$("$LOADER" --branch-update-evidence "$(jq -r '.url' "$row")")"; then jq -cn '{result:"human-needed"}'; return 0; fi
  if ! jq -e --arg base "$merged_head" --arg branch "$default_branch" --slurpfile row "$row" --slurpfile bundle "$bundle" '
    .kind == "pr" and (.branchUpdateEvidence.status == "complete")
    and .branchUpdateEvidence.pullRequestId == $row[0].id and .branchUpdateEvidence.url == $row[0].url
    and .branchUpdateEvidence.headRefOid == $row[0].headRefOid and .branchUpdateEvidence.baseRefOid == $base
    and .headRefOid == .branchUpdateEvidence.headRefOid and .url == .branchUpdateEvidence.url
    and .state == "OPEN" and .baseRefName == $branch and .baseRefOid == $base
    and $row[0].baseRefOid == $bundle[0].candidate.base
    and .branchUpdateEvidence.isCrossRepository == false and .branchUpdateEvidence.viewerCanUpdateBranch == true
    and (.branchUpdateEvidence.contributorIds|type) == "array" and ((.branchUpdateEvidence.contributorIds|length) == 1)
    and .branchUpdateEvidence.contributorIds[0] == $row[0].contributorId
  ' <<<"$fresh" >/dev/null; then jq -cn '{result:"human-needed"}'; return 0; fi
  id="$(jq -r '.branchUpdateEvidence.pullRequestId' <<<"$fresh")"; head="$(jq -r '.branchUpdateEvidence.headRefOid' <<<"$fresh")"
  local mutation
  mutation="$(cat <<'GRAPHQL'
mutation($id:ID!,$head:GitObjectID!) {
  updatePullRequestBranch(input:{pullRequestId:$id,expectedHeadOid:$head,updateMethod:REBASE}) {
    pullRequest { id headRefOid }
  }
}
GRAPHQL
)"
  if ! response="$(gh api graphql -f query="$mutation" -f id="$id" -f head="$head" 2>/dev/null)"; then jq -cn '{result:"human-needed"}'; return 0; fi
  if jq -e --arg expected "$head" --arg id "$id" '(.errors // []) == [] and .data.updatePullRequestBranch.pullRequest.id == $id and (.data.updatePullRequestBranch.pullRequest.headRefOid|type) == "string" and (.data.updatePullRequestBranch.pullRequest.headRefOid|test("^[0-9a-f]{40}$")) and .data.updatePullRequestBranch.pullRequest.headRefOid != $expected' <<<"$response" >/dev/null; then
    jq -cn --arg head "$(jq -r '.data.updatePullRequestBranch.pullRequest.headRefOid' <<<"$response")" '{result:"updated",headRefOid:$head}'
  else
    jq -cn '{result:"human-needed"}'
  fi
)

case "${1:-}" in
  preflight) shift; preflight "$@" ;;
  update) shift; update "$@" ;;
  --self-test) exec bash "$HERE/wide-merge-preflight-fixture.sh" ;;
  *) usage; exit 2 ;;
esac
