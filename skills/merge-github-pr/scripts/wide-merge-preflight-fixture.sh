#!/usr/bin/env bash
# Drive the shipped loader and preflight from their CLI boundaries without network access.
set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
helper="$HERE/wide-merge-preflight.sh"
loader="$HERE/../../code-review-github/scripts/load-issue.sh"
fixture="$(mktemp -d)"
trap 'rm -rf -- "$fixture"' EXIT
export fixture
export old=1111111111111111111111111111111111111111
export merged=2222222222222222222222222222222222222222
export candidate=3333333333333333333333333333333333333333
export head=4444444444444444444444444444444444444444
export updated=5555555555555555555555555555555555555555
export branch_base="$old" row_head="$head" identity=User_1 capable=true authors=known
export frame=paths
export first_path=$'folder/tab\tand newline\nž.txt' second_path='-name with spaces'
mkdir "$fixture/bin"
export PATH="$fixture/bin:$PATH"

cat >"$fixture/bin/git" <<'GIT'
#!/usr/bin/env bash
set -eu
case "$*" in
  'init --bare -q '*|*' fetch -q '*) exit 0 ;;
  *' merge-tree --write-tree --name-only -z --no-messages '*)
    printf '%s\0' "$candidate"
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
    jq -cn --argjson n "$n" --arg base "$branch_base" --arg candidate "$candidate" --arg head "$row_head" --arg merged "$merged" '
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
    [[ "$*" == *'expectedHeadOid:$head,updateMethod:REBASE'* && "$*" == *"id=PR_2 -f head=$head" ]] || exit 2
    printf '%s\n' "$*" >>"$fixture/mutations"
    jq -cn --arg head "$updated" '{data:{updatePullRequestBranch:{pullRequest:{id:"PR_2",headRefOid:$head}}}}' ;;
  *) exit 2 ;;
esac
GH
chmod +x "$fixture/bin/git" "$fixture/bin/gh"
: >"$fixture/pages"
: >"$fixture/mutations"
jq -cn --arg head "$candidate" --arg base "$old" '{kind:"pr",repo:{nameWithOwner:"o/r"},number:1,url:"https://github.com/o/r/pull/1",headRefOid:$head,baseRefOid:$base}' >"$fixture/candidate"
preflight() { bash "$helper" preflight --candidate "$fixture/candidate" --output "$1"; }
preflight "$fixture/bundle"
jq -e --arg p "$first_path" --arg q "$second_path" '
  .inventory == "complete" and .wide == true and [.rows[].number] == [2,3]
  and all(.rows[]; .conflict_status == "conflict" and .conflict_files == [$p,$q])' "$fixture/bundle" >/dev/null
[[ "$(cat "$fixture/pages")" == $'2\n3' ]]
frame=partial preflight "$fixture/partial"
jq -e '.wide == null and .reason == "merge-tree-malformed"' "$fixture/partial" >/dev/null
frame=empty preflight "$fixture/empty"
jq -e '.wide == null and (.rows|length) == 2 and all(.rows[]; .conflict_status == "conflict" and .conflict_files == [])' "$fixture/empty" >/dev/null
frame=clean preflight "$fixture/clean"
jq -e '.wide == false and all(.rows[]; .conflict_status == "clean")' "$fixture/clean" >/dev/null

jq '.rows[0]' "$fixture/bundle" >"$fixture/row"
jq '{answer:"merge-and-update-all",bundleFingerprint:.fingerprint,candidate:.candidate,updates:
    [.rows[]|{pullRequestId:.id,url,head:.headRefOid,contributorId}]}' "$fixture/bundle" >"$fixture/decision"
update() { bash "$helper" update --bundle "$1" --row "$fixture/row" --decision "$fixture/decision"; }
refused() {
  update "$1" | jq -e '.result == "human-needed"' >/dev/null
  [[ ! -s "$fixture/mutations" ]]
}

branch_base="$merged"
jq '.rows[1].conflict_files += ["changed"]' "$fixture/bundle" >"$fixture/forged"
refused "$fixture/forged"
branch_base="$old" refused "$fixture/bundle"
branch_base="$updated" refused "$fixture/bundle"
row_head="$updated" refused "$fixture/bundle"
identity=User_2 refused "$fixture/bundle"
capable=false refused "$fixture/bundle"
authors=empty "$loader" --branch-update-evidence https://github.com/o/r/pull/2 | jq -e '.branchUpdateEvidence.status == "unknown"' >/dev/null
authors=empty refused "$fixture/bundle"
"$loader" https://github.com/o/r/pull/2 | jq -e 'has("branchUpdateEvidence") | not' >/dev/null
update "$fixture/bundle" | jq -e --arg head "$updated" '.result == "updated" and .headRefOid == $head' >/dev/null
[[ "$(wc -l <"$fixture/mutations" | tr -d ' ')" == 1 ]]
