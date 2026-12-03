#!/usr/bin/env bash
# Drive the shipped loader and preflight from their CLI boundaries without network access.
set -Eeuo pipefail
trap 'printf "wide-merge-preflight fixture failed at line %s\n" "$LINENO" >&2' ERR
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
helper="$HERE/wide-merge-preflight.sh"
loader="$HERE/../../code-review-github/scripts/load-issue.sh"
fixture="$(mktemp -d)"
trap 'rm -rf -- "$fixture"' EXIT
export fixture
export WIDE_FIXTURE_OLD=1111111111111111111111111111111111111111
export WIDE_FIXTURE_MERGED=2222222222222222222222222222222222222222
export WIDE_FIXTURE_CANDIDATE=3333333333333333333333333333333333333333
export WIDE_FIXTURE_HEAD=4444444444444444444444444444444444444444
export WIDE_FIXTURE_UPDATED=5555555555555555555555555555555555555555
export branch_base="$WIDE_FIXTURE_OLD" row_head="$WIDE_FIXTURE_HEAD" identity=User_1 capable=true authors=known
export frame=paths
export first_path=$'folder/tab\tand newline\nž.txt' second_path='-name with spaces'
mkdir "$fixture/bin"
WIDE_FIXTURE_REAL_GIT="$(command -v git)"
export WIDE_FIXTURE_REAL_GIT
export PATH="$fixture/bin:$PATH"
cat >"$fixture/ambient.config" <<'CONFIG'
[merge "fixture"]
  driver = fixture-marker
[filter "fixture"]
  clean = fixture-marker
[url "file:///fixture-marker"]
  insteadOf = https://github.com/
[credential]
  helper = fixture-marker
CONFIG

cat >"$fixture/bin/git" <<'GIT'
#!/usr/bin/env bash
set -eu
# Inspect the actual Git configuration with the caller's command-line options.
# The synthetic marker values are data; the fake transport never runs a driver.
options=()
while [[ "${1:-}" == -c || "${1:-}" == -C ]]; do options+=("$1" "$2"); shift 2; done
effective() { "$WIDE_FIXTURE_REAL_GIT" "${options[@]}" config --get "$1"; }
if [[ "${GIT_CONFIG_GLOBAL:-}" != /dev/null || "${GIT_CONFIG_NOSYSTEM:-}" != 1 || "${GIT_ATTR_NOSYSTEM:-}" != 1 ||
      "${GIT_CONFIG_COUNT:-}" != '' || "${GIT_CONFIG_PARAMETERS:-}" != '' || "${GIT_TEMPLATE_DIR:-}" != '' ||
      "${GIT_DIR:-}" != '' || "${GIT_REPLACE_REF_BASE:-}" != '' || "${GIT_NO_REPLACE_OBJECTS:-}" != 1 ||
      "${GIT_ALLOW_PROTOCOL:-}" != https || "${GIT_TERMINAL_PROMPT:-}" != 0 ||
      "$(effective core.hooksPath)" != /dev/null || "$(effective core.fsmonitor)" != false ||
      "$(effective core.attributesFile)" != /dev/null || "$(effective credential.helper)" != '' ]] ||
   effective merge.fixture.driver || effective filter.fixture.clean || effective url.file:///fixture-marker.insteadOf; then
  printf '%s\n' 'ambient configuration reached the Git boundary' >"$fixture/unsafe-git"
  exit 2
fi
printf '%s\n' "$1" >>"$fixture/git-operations"
case "$1" in
  version) "$WIDE_FIXTURE_REAL_GIT" version ;;
  init) [[ "$*" == *' --template= '* ]] && "$WIDE_FIXTURE_REAL_GIT" "${options[@]}" "$@" ;;
  fetch) [[ "$*" == *"https://github.com/o/r.git "* && "$(effective credential.https://github.com.helper)" == '!gh auth git-credential' ]] ;;
  merge-tree)
    [[ "$*" == 'merge-tree --write-tree --name-only -z --no-messages '* ]] || exit 2
    printf '%s\0' "$WIDE_FIXTURE_CANDIDATE"
    case "$frame" in
      paths) printf '%s\0%s\0' "$first_path" "$second_path" ;;
      partial) printf '%s\0%s' "$first_path" truncated ;;
      empty) ;;
      clean) exit 0 ;;
      *) exit 2 ;;
    esac
    exit 1 ;;
  *) exit 2 ;;
esac
GIT

cat >"$fixture/bin/gh" <<'GH'
#!/usr/bin/env bash
set -eu
case "$*" in
  'repo view '*) echo true ;;
  'api --method GET --paginate '*) exit 0 ;;
  'pr view '*)
    n="$3"
    jq -cn --argjson n "$n" --arg base "$branch_base" --arg candidate "$WIDE_FIXTURE_CANDIDATE" --arg head "$row_head" --arg merged "$WIDE_FIXTURE_MERGED" '
      {number:$n,url:"https://github.com/o/r/pull/\($n)",title:"Change",body:"Body",updatedAt:"2026-01-02T00:00:00Z",
       state:(if $n == 1 then "MERGED" else "OPEN" end),headRefOid:(if $n == 1 then $candidate else $head end),
       baseRefOid:$base,baseRefName:"main",mergeCommit:{oid:$merged},closingIssuesReferences:[],commits:[]}' ;;
  *'pullRequests(states:OPEN'*)
    case "$*" in
      *'after=next'*) n=3; more=false ;;
      *after=*) exit 2 ;;
      *) n=2; more=true ;;
    esac
    printf '%s\n' "$n" >>"$fixture/pages"
    jq -cn --argjson n "$n" --argjson more "$more" --arg head "$row_head" --arg base "$branch_base" '
      {data:{repository:{pullRequests:{nodes:[{number:$n,id:"PR_\($n)",url:"https://github.com/o/r/pull/\($n)",
        headRefOid:$head,baseRefOid:$base,isCrossRepository:false}],
        pageInfo:{hasNextPage:$more,endCursor:(if $more then "next" else null end)}}}}}' ;;
  *'viewerCanUpdateBranch commits('*)
    n="${*: -1}"; n="${n#n=}"
    jq -cn --argjson n "$n" --arg head "$row_head" --arg base "$branch_base" --argjson capable "$capable" --arg who "$identity" --arg authors "$authors" '
      {hasNextPage:false,endCursor:null} as $page
      | {commit:{authors:{nodes:[{user:{__typename:"User",id:$who}}],pageInfo:$page}}} as $known
      | {data:{repository:{pullRequest:{id:"PR_\($n)",url:"https://github.com/o/r/pull/\($n)",headRefOid:$head,baseRefOid:$base,
          viewerCanUpdateBranch:$capable,isCrossRepository:false,commits:{pageInfo:$page,
          nodes:(if $authors == "empty" then [$known,($known|.commit.authors.nodes=[])] else [$known] end)}}}}}' ;;
  *'databaseId defaultBranchRef'*)
    view="$(gh pr view 1)"
    jq -cn --argjson item "$view" '{data:{repository:{databaseId:42,defaultBranchRef:{name:"main"},item:
      ($item+{id:"PR_1",lastEditedAt:null,editor:null,commits:{totalCount:0},closingIssuesReferences:{totalCount:0,nodes:[]}})}}}' ;;
  *'pullRequest(number:'*'authorAssociation}'*) echo '{"data":{"repository":{"pullRequest":{"authorAssociation":"OWNER"}}}}' ;;
  *'mutation('*)
    [[ "$*" == *'expectedHeadOid:$head,updateMethod:REBASE'* && "$*" == *"id=PR_2 -f head=$WIDE_FIXTURE_HEAD" ]] || exit 2
    printf '%s\n' "PR_2 $WIDE_FIXTURE_HEAD" >>"$fixture/mutations"
    jq -cn --arg head "$WIDE_FIXTURE_UPDATED" '{data:{updatePullRequestBranch:{pullRequest:{id:"PR_2",headRefOid:$head}}}}' ;;
  *) exit 2 ;;
esac
GH
chmod +x "$fixture/bin/git" "$fixture/bin/gh"
: >"$fixture/pages"
: >"$fixture/mutations"
jq -cn --arg head "$WIDE_FIXTURE_CANDIDATE" --arg base "$WIDE_FIXTURE_OLD" '{kind:"pr",repo:{nameWithOwner:"o/r"},number:1,url:"https://github.com/o/r/pull/1",headRefOid:$head,baseRefOid:$base}' >"$fixture/candidate"
preflight() {
  GIT_CONFIG_GLOBAL="$fixture/ambient.config" GIT_CONFIG_COUNT=1 GIT_CONFIG_KEY_0=core.fsmonitor GIT_CONFIG_VALUE_0=fixture-marker \
    GIT_CONFIG_PARAMETERS="'core.hooksPath'='fixture-marker'" GIT_ATTR_NOSYSTEM=0 GIT_DIR="$fixture/foreign" \
    GIT_REPLACE_REF_BASE=refs/fixture/ GIT_TEMPLATE_DIR="$fixture/template" \
    bash "$helper" preflight --candidate "$fixture/candidate" --output "$1"
}
preflight "$fixture/bundle"
if ! jq -e --arg p "$first_path" --arg q "$second_path" '
  .inventory == "complete" and .wide == true and [.rows[].number] == [2,3]
  and all(.rows[]; .conflict_status == "conflict" and .conflict_files == [$p,$q])' "$fixture/bundle" >/dev/null; then
  jq -c '{inventory,reason,wide,rows}' "$fixture/bundle" >&2
  exit 1
fi
[[ "$(cat "$fixture/pages")" == $'2\n3' ]]
printf '%s\n' 'ok    multipage inventory retains both rows and exact conflict filenames'
[[ ! -e "$fixture/unsafe-git" ]]
[[ "$(cat "$fixture/git-operations")" == $'version\ninit\nfetch\nmerge-tree\nfetch\nmerge-tree' ]]
printf '%s\n' 'ok    every Git operation uses the isolated configuration and HTTPS transport'
frame=partial preflight "$fixture/partial"
jq -e '.wide == null and .reason == "merge-tree-malformed"' "$fixture/partial" >/dev/null
frame=empty preflight "$fixture/empty"
jq -e '.wide == null and (.rows|length) == 2 and all(.rows[]; .conflict_status == "conflict" and .conflict_files == [])' "$fixture/empty" >/dev/null
frame=clean preflight "$fixture/clean"
jq -e '.wide == false and all(.rows[]; .conflict_status == "clean")' "$fixture/clean" >/dev/null

printf '%s\n' 'ok    truncated, empty and clean conflict frames keep separate outcomes'
jq '.rows[0]' "$fixture/bundle" >"$fixture/row"
jq '{answer:"merge-and-update-all",bundleFingerprint:.fingerprint,candidate:.candidate,updates:
    [.rows[]|{pullRequestId:.id,url,head:.headRefOid,contributorId}]}' "$fixture/bundle" >"$fixture/decision"
update() { bash "$helper" update --bundle "$1" --row "$fixture/row" --decision "$fixture/decision"; }
refused() {
  update "$1" | jq -e '.result == "human-needed"' >/dev/null
  [[ ! -s "$fixture/mutations" ]]
}

branch_base="$WIDE_FIXTURE_MERGED"
jq '.rows[1].conflict_files += ["changed"]' "$fixture/bundle" >"$fixture/forged"
refused "$fixture/forged"
branch_base="$WIDE_FIXTURE_OLD" refused "$fixture/bundle"
branch_base="$WIDE_FIXTURE_UPDATED" refused "$fixture/bundle"
row_head="$WIDE_FIXTURE_UPDATED" refused "$fixture/bundle"
identity=User_2 refused "$fixture/bundle"
capable=false refused "$fixture/bundle"
authors=empty "$loader" --branch-update-evidence https://github.com/o/r/pull/2 | jq -e '.branchUpdateEvidence.status == "unknown"' >/dev/null
authors=empty refused "$fixture/bundle"
"$loader" https://github.com/o/r/pull/2 | jq -e 'has("branchUpdateEvidence") | not' >/dev/null
update "$fixture/bundle" | jq -e --arg head "$WIDE_FIXTURE_UPDATED" '.result == "updated" and .headRefOid == $head' >/dev/null
if [[ "$(wc -l <"$fixture/mutations" | tr -d ' ')" != 1 ]] || ! grep -Fxq -- "PR_2 $WIDE_FIXTURE_HEAD" "$fixture/mutations"; then
  printf '%s\n' 'expected exactly one authorized update for PR_2 and its pinned head' >&2
  exit 1
fi
printf '%s\n' 'ok    only a confirmed merged base and current row authorize one update'
