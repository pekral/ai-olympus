#!/usr/bin/env bash
# load-issue.sh — single deterministic entry point for loading GitHub issue or PR context.
#
# Usage:
#   load-issue.sh <URL>
#
# Accepts:
#   - a GitHub URL, e.g. https://github.com/<owner>/<repo>/issues/445
#   - a GitHub URL, e.g. https://github.com/<owner>/<repo>/pull/123
#   - any GitHub URL containing /issues/<N> or /pull/<N>
#     (the optional `www.` host prefix is tolerated, e.g. https://www.github.com/...)
#
# Bare issue/PR numbers are rejected — always pass the full GitHub URL. A bare
# number would resolve against the caller's cwd git remote and silently load
# the wrong repo when run outside the target checkout. An unquoted `#445`-style
# argument never even reaches the script (the shell drops it as a comment);
# a quoted "#445" arrives and is rejected by the guard below.
#
# Emits one JSON document on stdout with the following stable shape:
#
#   {
#     "kind": "issue" | "pr",
#     "number": <int>,
#     "url": <string>,
#     "repo": { "owner", "name", "nameWithOwner", "isPrivate" },
#     "title", "body", "state", "stateReason",
#     "author", "assignees", "labels", "issueType", "milestone",
#     "createdAt", "updatedAt", "closedAt",
#     "comments":     [ { "author", "authorAssociation", "body", "createdAt", "updatedAt", "url" } ],
#     "reactionsCount": <int>,
#     "authorAssociation": <string|null>,
#
#     # issue-only (null / [] when kind == "pr")
#     "closingPullRequests": [ { "number", "title", "url", "state" } ],
#     "subIssues": [ {
#         "number", "title", "url", "state", "author", "body",
#         "labels", "createdAt", "updatedAt", "closedAt",
#         "comments": [ { "author", "body", "createdAt", "updatedAt", "url" } ]
#     } ],
#     "subIssuesComplete": <bool>,
#     "linkedIssues": [ { "relation": "parent"|"sub-issue"|"blocked-by"|"blocks"|"mentioned", "number", "title", "url", "state" } ],
#     "linkedIssuesComplete": <bool>,
#
#     # pr-only (null / [] when kind == "issue")
#     "baseRefName", "headRefName", "baseRefOid", "headRefOid",
#     "isDraft", "isCrossRepository", "mergeable", "mergeStateStatus",
#     "mergedAt", "mergedBy", "mergeCommit",
#     "additions", "deletions", "changedFiles",
#     "files":             [ { "path", "additions", "deletions" } ],
#     "commits":           [ { "oid", "messageHeadline", "messageBody", "authoredDate", "authors" } ],
#     "reviews":           [ { "author", "authorAssociation", "state", "body", "submittedAt", "url" } ],
#     "reviewComments":    [ { "author", "authorAssociation", "body", "createdAt", "url" } ],
#     "reviewCommentsComplete": <bool>,
#     "reviewRequests":    [ <login> ],
#     "reviewDecision":    <string|null>,
#     "statusCheckRollup": [ { "context", "state", "description", "targetUrl" } ],
#     "closingIssues":     [ { "number", "title", "url", "state" } ]
#   }
#
# Notes:
#   - The script is the single deterministic source of GitHub context. Skills must
#     never call `gh issue view`, `gh pr view`, or `gh api /repos/.../issues/...`
#     directly: changes to the JSON shape happen here, in one place.
#   - The full URL is mandatory, so the load never depends on the caller's
#     working directory or git remote — any issue/PR the current `gh` auth can
#     see is loadable from anywhere.
#   - The kind ("issue" vs "pr") is detected from the URL path (/issues/<N> vs
#     /pull/<N>). GitHub's REST issue endpoint exposes both numbers, but the
#     `gh` CLI uses different field sets, so the kind drives which command runs.
#   - `closingPullRequests` (for issues) is sourced from
#     `closedByPullRequestsReferences` and surfaces the PRs that will close the
#     issue when merged. `closingIssues` (for PRs) lists issues the PR closes.
#   - `authorAssociation` is the association of the author of the issue or the
#     pull request with the repository. For an issue it is read by the same
#     GraphQL call as `subIssues`; for a pull request by one GraphQL call of its
#     own. It is null when that call fails, so a caller reads null as untrusted.
#   - `linkedIssues` (for issues) lists every issue the task is linked to, once each, in this order: the parent, the
#     sub-issues, the issues that block it, the issues it blocks (the GitHub-native relations, read by one more GraphQL
#     call), and the issues of the same repository that the task text names as `#<N>` or as a link. The task text is
#     the issue body when its author holds write access (`authorAssociation`), and the comments of a trusted author
#     (rules/compound-engineering/tracker.md *Resolving trust per tracker*, `write_access` and `trusted_github_comment`
#     in skills/_shared/review-trust.jq); at most 20 named issues are listed, and a named issue carries only its number
#     and URL. The list is a pointer: the caller loads each issue through this script for its text and its author.
#     `linkedIssuesComplete` is false when the relation read or the sub-issue read failed (`subIssuesComplete` false),
#     or any list reached its cap (50 for a relation, 20 for the named issues), so an empty list reads as unverified
#     unless the flag is true.
#   - `issueType` is the native issue type name from the sub-issues query, or null.
#     `issueTypeComplete` distinguishes a verified null from an unavailable type.
#   - `subIssues` (for issues) is sourced from the GraphQL `subIssues` connection
#     (the `gh` CLI `--json` projection does not expose it). Each entry carries
#     the sub-issue's full body and comments so the assignment context is
#     complete from a single call. GitHub issues have no separate attachment
#     field — uploaded files live as inline URLs inside the body / comments, so
#     embedding both already covers "attachments". Sub-issues are loaded one
#     level deep (sub-issues of sub-issues are not traversed) and capped at the
#     first 50 sub-issues with the first 100 comments each. `subIssuesComplete` is false when the GraphQL
#     read failed and `subIssues` fell back to [], or when the list reached the cap of 50, so a caller can
#     tell an empty list from an unread one.
#   - `repo.isPrivate` is the repository visibility from `gh repo view --json isPrivate`: true, false, or null when
#     the read failed. A caller that decides what may be published reads null as public.
#   - `reviewComments` (for PRs) are the line-anchored review comments, read in full from the REST list of
#     the pull request. `reviewCommentsComplete` is false when that read failed and the list fell back to [].
#
# Known limitations (intentionally out of scope, fall back to GitHub MCP):
#   - Per-commit check runs and detailed CI logs
#   - Attachment binary contents (only URLs and metadata are returned)
#   - Sub-issues beyond one level / the first 50, and beyond 100 comments each
#
# Exit codes:
#   1  usage error (missing or unparseable argument)
#   2  missing required tool (gh, jq)
#   3  GitHub fetch failed
set -euo pipefail

usage() {
  cat >&2 <<'EOF'
Usage: load-issue.sh [--branch-update-evidence | --report-timeline] <URL>

  URL  any github.com URL containing /issues/<N> or /pull/<N>
       (bare issue/PR numbers are rejected — always pass the full GitHub URL,
       e.g. https://github.com/<owner>/<repo>/issues/1766)
EOF
}

BRANCH_UPDATE_EVIDENCE=false
REPORT_TIMELINE=false
if [[ "${1:-}" == --report-timeline ]]; then
  REPORT_TIMELINE=true
  shift
fi
if [[ "${1:-}" == --branch-update-evidence ]]; then
  BRANCH_UPDATE_EVIDENCE=true
  shift
fi
if [[ $# -lt 1 || $# -gt 2 || -z "${1:-}" || ( $# -eq 2 && "$2" != --known-proof ) ]]; then
  usage
  exit 1
fi

INPUT="$1"
KNOWN_PROOF="${2:-}"
if [[ -n "$KNOWN_PROOF" ]]; then export GH_HOST=github.com; fi

for bin in gh jq; do
  if ! command -v "$bin" >/dev/null 2>&1; then
    echo "load-issue.sh: required tool not found: $bin" >&2
    exit 2
  fi
done

extract_from_url() {
  # Echoes: "<owner> <repo> <number> <kind>"
  local url="$1"
  local path
  path="$(printf '%s' "$url" | sed -nE 's#^https?://(www\.)?github\.com/([^/]+)/([^/]+)/(issues|pull)/([0-9]+).*#\2 \3 \5 \4#p')"
  if [[ -z "$path" ]]; then
    return 1
  fi
  # Normalize "pull" -> "pr"
  printf '%s' "$path" | awk '{
    kind = $4
    if (kind == "pull") kind = "pr"
    else if (kind == "issues") kind = "issue"
    print $1, $2, $3, kind
  }'
}

OWNER=""
REPO=""
NUMBER=""
KIND=""

if [[ "$INPUT" =~ ^https?://(www\.)?github\.com/ ]]; then
  parsed="$(extract_from_url "$INPUT" || true)"
  if [[ -z "$parsed" ]]; then
    echo "load-issue.sh: could not extract issue/PR from URL: $INPUT" >&2
    exit 1
  fi
  OWNER="$(printf '%s' "$parsed" | awk '{print $1}')"
  REPO="$(printf '%s' "$parsed"  | awk '{print $2}')"
  NUMBER="$(printf '%s' "$parsed" | awk '{print $3}')"
  KIND="$(printf '%s' "$parsed"   | awk '{print $4}')"
elif [[ "$INPUT" =~ ^#?[0-9]+$ ]]; then
  echo "load-issue.sh: bare issue/PR numbers are rejected — always pass the full GitHub URL, e.g. https://github.com/<owner>/<repo>/issues/${INPUT#\#}" >&2
  exit 1
else
  echo "load-issue.sh: argument must be a full github.com issue/PR URL: $INPUT" >&2
  exit 1
fi

NWO="${OWNER}/${REPO}"

if [[ "$BRANCH_UPDATE_EVIDENCE" == true && "$KIND" != pr ]]; then
  echo 'load-issue.sh: --branch-update-evidence requires a pull request URL' >&2
  exit 1
fi

ISSUE_FIELDS="assignees,author,body,closed,closedAt,closedByPullRequestsReferences,comments,createdAt,labels,milestone,number,reactionGroups,state,stateReason,title,updatedAt,url"
PR_FIELDS="additions,assignees,author,baseRefName,baseRefOid,body,changedFiles,closed,closedAt,closingIssuesReferences,comments,commits,createdAt,deletions,files,headRefName,headRefOid,isCrossRepository,isDraft,labels,latestReviews,maintainerCanModify,mergeCommit,mergeStateStatus,mergeable,mergedAt,mergedBy,milestone,number,reactionGroups,reviewDecision,reviewRequests,reviews,state,statusCheckRollup,title,updatedAt,url"

ISSUE_JSON='null'
PR_JSON='null'

if [[ "$KIND" == "issue" ]]; then
  if ! ISSUE_JSON="$(gh issue view "$NUMBER" --repo "$NWO" --json "$ISSUE_FIELDS" 2>/dev/null)" || [[ -z "$ISSUE_JSON" ]]; then
    echo "load-issue.sh: failed to fetch issue #$NUMBER in $NWO" >&2
    exit 3
  fi
fi

if [[ "$KIND" == "pr" ]]; then
  if ! PR_JSON="$(gh pr view "$NUMBER" --repo "$NWO" --json "$PR_FIELDS" 2>/dev/null)" || [[ -z "$PR_JSON" ]]; then
    echo "load-issue.sh: failed to fetch PR #$NUMBER in $NWO" >&2
    exit 3
  fi
fi

BRANCH_UPDATE_EVIDENCE_JSON='null'
if [[ "$BRANCH_UPDATE_EVIDENCE" == true && "$KIND" == "pr" ]]; then
  # This is deliberately opt-in: ordinary loader calls stay one gh pr view.
  # viewerCanUpdateBranch is GraphQL-only and must never enter PR_FIELDS.
  BRANCH_EVIDENCE_QUERY="$(cat <<'GRAPHQL'
query($owner:String!,$repo:String!,$n:Int!){repository(owner:$owner,name:$repo){pullRequest(number:$n){id url headRefOid baseRefOid isCrossRepository viewerCanUpdateBranch commits(first:100){pageInfo{hasNextPage endCursor} nodes{commit{authors(first:100){pageInfo{hasNextPage endCursor} nodes{user{__typename id}}}}}}}}}
GRAPHQL
)"
  if RAW_BRANCH_EVIDENCE="$(gh api graphql -f query="$BRANCH_EVIDENCE_QUERY" -F owner="$OWNER" -F repo="$REPO" -F n="$NUMBER" 2>/dev/null)"; then
    BRANCH_UPDATE_EVIDENCE_JSON="$(printf '%s' "$RAW_BRANCH_EVIDENCE" | jq -ce '
      def oid: type == "string" and test("^[0-9a-f]{40,64}$");
      def identifier: type == "string" and length > 0;
      def terminal_page: type == "object"
        and has("endCursor") and (.hasNextPage | type) == "boolean"
        and ((.endCursor == null) or ((.endCursor | type) == "string"))
        and (.hasNextPage == false);
      .data.repository.pullRequest as $p
      | if (.errors // []) != [] or ($p | type) != "object"
           or ($p.id | identifier | not) or ($p.url | type) != "string"
           or ($p.headRefOid | oid | not) or ($p.baseRefOid | oid | not)
           or ($p.isCrossRepository | type) != "boolean"
           or ($p.viewerCanUpdateBranch | type) != "boolean"
           or ($p.commits | type) != "object" or ($p.commits.nodes | type) != "array"
           or ($p.commits.pageInfo | terminal_page | not)
           or any($p.commits.nodes[]; (.commit | type) != "object"
             or (.commit.authors | type) != "object" or (.commit.authors.nodes | type) != "array"
             or (.commit.authors.nodes | length) == 0 or (.commit.authors.pageInfo | terminal_page | not)
             or any(.commit.authors.nodes[]; (.user | type) != "object"
               or (.user.__typename != "User") or (.user.id | identifier | not)))
        then {status:"unknown"}
        else ([ $p.commits.nodes[] | .commit.authors.nodes[] | .user.id ] | unique) as $ids
          | if (($ids | length) == 1)
            then {status:"complete", pullRequestId:$p.id, url:$p.url, headRefOid:$p.headRefOid,
                  baseRefOid:$p.baseRefOid, isCrossRepository:$p.isCrossRepository,
                  viewerCanUpdateBranch:$p.viewerCanUpdateBranch, contributorIds:$ids}
            else {status:"unknown"} end
        end' 2>/dev/null || printf '{"status":"unknown"}')"
  else
    BRANCH_UPDATE_EVIDENCE_JSON='{"status":"unknown"}'
  fi
fi

if [[ "$KIND" == "issue" ]]; then
  PAYLOAD="$ISSUE_JSON"
else
  PAYLOAD="$PR_JSON"
fi

if ! printf '%s' "$PAYLOAD" | jq -e . >/dev/null 2>&1; then
  echo "load-issue.sh: unexpected non-JSON response from gh for #$NUMBER" >&2
  exit 3
fi

# For review decisions, verify the mutable text and account identities against a single native snapshot.
# The ordinary loader stays usable without the extra proof.
PROOF='null'
if [[ -n "$KNOWN_PROOF" ]]; then
  # shellcheck disable=SC2016
  if [[ "$KIND" == issue ]]; then
    PROOF_QUERY='query($owner:String!,$repo:String!,$n:Int!){repository(owner:$owner,name:$repo){databaseId item:issue(number:$n){id url number state title body updatedAt lastEditedAt authorAssociation author{__typename login} editor{__typename login} assignees(first:100){totalCount nodes{__typename databaseId login}} comments(first:100){totalCount nodes{body authorAssociation author{__typename login} editor{__typename login} lastEditedAt}}}}}'
  else
    PROOF_QUERY='query($owner:String!,$repo:String!,$n:Int!){repository(owner:$owner,name:$repo){databaseId defaultBranchRef{name} item:pullRequest(number:$n){id url number state title body updatedAt lastEditedAt authorAssociation author{__typename login} editor{__typename login} headRefOid baseRefOid commits{totalCount} closingIssuesReferences(first:100){totalCount nodes{url}}}}}'
  fi
  RAW_PROOF="$(gh api graphql -f query="$PROOF_QUERY" -F owner="$OWNER" -F repo="$REPO" -F n="$NUMBER" 2>/dev/null)" || exit 3
  PROOF="$(printf '%s\n' "$RAW_PROOF" "$PAYLOAD" | jq -nce '
    def same_author_edit: has("lastEditedAt") and has("editor")
      and ((.lastEditedAt == null and .editor == null)
        or (.editor.__typename == "User" and .author.__typename == "User" and .editor.login == .author.login));
    input | select((.errors // []) == []) | .data.repository as $r
    | $r.item as $i | input as $p
    | select(($r.databaseId | type) == "number" and ($i.id | type) == "string"
      and ($i.body | type) == "string" and ($i.title | type) == "string" and ($i.updatedAt | type) == "string"
      and all("url", "number", "state", "title", "body", "updatedAt"; . as $field | $p[$field] == $i[$field]))
    | {itemId: $i.id, repositoryId: ($r.databaseId | tostring), bodyTrusted: ($i | same_author_edit),
       association: $i.authorAssociation, authorType: $i.author.__typename, defaultBranch: $r.defaultBranchRef.name,
       comments: (if $i.comments.totalCount == ($i.comments.nodes | length)
         then [$i.comments.nodes[]? | select(same_author_edit)] else [] end),
       commentsComplete: ($i.comments.totalCount == ($i.comments.nodes | length)),
       assignees: (if $i.assignees.totalCount == ($i.assignees.nodes | length)
         then $i.assignees.nodes else null end),
       pullComplete: (if $i | has("commits") then
         $i.headRefOid == $p.headRefOid and $i.baseRefOid == $p.baseRefOid
         and ($p.commits | type) == "array" and $i.commits.totalCount == ($p.commits | length)
         and ($p.closingIssuesReferences | type) == "array"
         and $i.closingIssuesReferences.totalCount == ($p.closingIssuesReferences | length)
         and ([$i.closingIssuesReferences.nodes[].url] | sort) == ([$p.closingIssuesReferences[].url] | sort)
         else null end)}' 2>/dev/null)" || exit 3
fi

# Sub-issues are a GitHub-native relation exposed only through GraphQL (the `gh`
# CLI `--json` projection has no `subIssues` field). Only issues carry them; for
# PRs and on any GraphQL failure we fall back to an empty array so the script
# never breaks on a repo without the feature enabled.
SUBISSUES_JSON='[]'
ISSUE_TYPE='{"name":null,"complete":false}'
AUTHOR_ASSOCIATION='null'
if [[ "$KIND" == "issue" ]]; then
  # `$owner` / `$repo` / `$n` are GraphQL variables bound by the `-F` flags below, not shell ones.
  # The single quotes are what keeps the shell out of them, so expanding here would break the query.
  # shellcheck disable=SC2016
  SUBISSUES_QUERY='query($owner:String!,$repo:String!,$n:Int!){repository(owner:$owner,name:$repo){issue(number:$n){authorAssociation issueType{name} subIssues(first:50){nodes{number title url state body createdAt updatedAt closedAt author{login} labels(first:50){nodes{name}} comments(first:100){nodes{author{login} body createdAt updatedAt url}}}}}}}'
  if RAW_SUBISSUES="$(gh api graphql -f query="$SUBISSUES_QUERY" -F owner="$OWNER" -F repo="$REPO" -F n="$NUMBER" 2>/dev/null)" && [[ -n "$RAW_SUBISSUES" ]]; then
    SUBISSUES_JSON="$(printf '%s' "$RAW_SUBISSUES" | jq -c '
      [ (.data.repository.issue.subIssues.nodes // [])[] | {
          number: (.number // null),
          title: (.title // null),
          url: (.url // null),
          state: (.state // null),
          author: (.author.login // null),
          body: (.body // ""),
          labels: [ (.labels.nodes // [])[] | (.name // null) ],
          createdAt: (.createdAt // null),
          updatedAt: (.updatedAt // null),
          closedAt: (.closedAt // null),
          comments: [ (.comments.nodes // [])[] | {
            author: (.author.login // null),
            body: (.body // ""),
            createdAt: (.createdAt // null),
            updatedAt: (.updatedAt // null),
            url: (.url // null)
          } ]
        } ]' 2>/dev/null || printf '[]')"
    ISSUE_TYPE="$(jq -c '
      (if (.errors // []) == [] then .data.repository.issue else null end)
      | if type == "object" and has("issueType") and (.issueType == null or (.issueType.name | type) == "string")
        then {name: .issueType.name, complete: true}
        else {name: null, complete: false} end
    ' <<<"$RAW_SUBISSUES" 2>/dev/null || printf '{"name":null,"complete":false}')"
    AUTHOR_ASSOCIATION="$(printf '%s' "$RAW_SUBISSUES" | jq -c '.data.repository.issue.authorAssociation | if type == "string" then . else null end' 2>/dev/null || printf 'null')"
  fi
fi
if [[ "$KIND" == "pr" ]]; then
  # `$owner` / `$repo` / `$n` are GraphQL variables bound by the `-F` flags below, not shell ones.
  # shellcheck disable=SC2016
  PR_ASSOCIATION_QUERY='query($owner:String!,$repo:String!,$n:Int!){repository(owner:$owner,name:$repo){pullRequest(number:$n){authorAssociation}}}'
  if RAW_PR_ASSOCIATION="$(gh api graphql -f query="$PR_ASSOCIATION_QUERY" -F owner="$OWNER" -F repo="$REPO" -F n="$NUMBER" 2>/dev/null)" && [[ -n "$RAW_PR_ASSOCIATION" ]]; then
    AUTHOR_ASSOCIATION="$(printf '%s' "$RAW_PR_ASSOCIATION" | jq -c '.data.repository.pullRequest.authorAssociation | if type == "string" then . else null end' 2>/dev/null || printf 'null')"
  fi
fi
if ! printf '%s' "$SUBISSUES_JSON" | jq -e . >/dev/null 2>&1; then
  SUBISSUES_JSON='[]'
fi
# The sub-issue list is complete only when the GraphQL read succeeded and stayed under its cap of 50.
SUBISSUES_COMPLETE=false
if [[ "$KIND" == "issue" && -n "${RAW_SUBISSUES:-}" ]] \
  && printf '%s' "$RAW_SUBISSUES" | jq -e '(.data.repository.issue.subIssues.nodes | type) == "array"' >/dev/null 2>&1 \
  && printf '%s' "$SUBISSUES_JSON" | jq -e 'length < 50' >/dev/null 2>&1; then
  SUBISSUES_COMPLETE=true
fi

# The issues the task is linked to: the GitHub-native relations the sub-issue read does not carry (parent, blocked-by,
# blocking), the sub-issues, and the issues of this repository that the task text names. A failed read leaves a list
# empty and linkedIssuesComplete false, so the caller never reads a short list as a whole one. Only issues carry them.
# The list holds only issues of this repository, each once by its URL: the trust fact of an issue (its author
# association) holds only in its own repository, and an issue of another repository can carry the number of an issue
# of this one.
LINKED_JSON='[]'
LINKED_COMPLETE=false
if [[ "$KIND" == "issue" ]]; then
  # `$owner` / `$repo` / `$n` are GraphQL variables bound by the `-F` flags below, not shell ones.
  # shellcheck disable=SC2016
  RELATIONS_QUERY='query($owner:String!,$repo:String!,$n:Int!){repository(owner:$owner,name:$repo){issue(number:$n){parent{number title url state} blockedBy(first:50){nodes{number title url state}} blocking(first:50){nodes{number title url state}}}}}'
  RAW_RELATIONS=''
  if RAW_RELATIONS="$(gh api graphql -f query="$RELATIONS_QUERY" -F owner="$OWNER" -F repo="$REPO" -F n="$NUMBER" 2>/dev/null)" && [[ -n "$RAW_RELATIONS" ]]; then
    :
  else
    RAW_RELATIONS=''
  fi
  SHARED_DIR="${BASH_SOURCE[0]%/*}/../../_shared"
  if [[ -f "$SHARED_DIR/review-trust.jq" ]]; then
    if LINKED_OUT="$(jq -n -c -L "$SHARED_DIR" --arg owner "$OWNER" --arg repo "$REPO" --argjson self "$NUMBER" \
      --argjson payload "$PAYLOAD" --argjson sub "$SUBISSUES_JSON" --argjson subComplete "$SUBISSUES_COMPLETE" \
      --argjson association "$AUTHOR_ASSOCIATION" --argjson proof "$PROOF" --arg rel "${RAW_RELATIONS:-null}" '
      include "review-trust";
      def ref($relation): {relation: $relation, number: (.number // null), title: (.title // null), url: (.url // null), state: (.state // null)};
      def esc: gsub("\\."; "\\.");
      def here: (.url | type) == "string"
        and (.url | ascii_downcase | test("^https://github\\.com/\($owner | ascii_downcase | esc)/\($repo | ascii_downcase | esc)/issues/[1-9][0-9]{0,8}$"));
      def named: [ scan("(?<![A-Za-z0-9_/&])#([1-9][0-9]{0,8})(?![0-9A-Za-z_])") | .[0] | tonumber ]
        + [ scan("https://github\\.com/\($owner | esc)/\($repo | esc)/issues/([1-9][0-9]{0,8})(?![0-9])") | .[0] | tonumber ];
      ($rel | fromjson? // null) as $r
      | ($r.data.repository.issue // null) as $i
      | ([ if ($association | write_access) and ($proof == null or ($proof.bodyTrusted and $proof.association == $association))
           then ($payload.body // "") else empty end ]
         + [ (if $proof == null then ($payload.comments // []) else $proof.comments end)[]
             | select(trusted_github_comment) | .body ]
         | map(select(type == "string") | named) | add // [] | unique | map(select(. != $self))) as $named_all
      | ($named_all | .[0:20]) as $named
      | ( [ ($i.parent // empty) | ref("parent") ]
        + [ $sub[] | ref("sub-issue") ]
        + [ ($i.blockedBy.nodes // [])[] | ref("blocked-by") ]
        + [ ($i.blocking.nodes // [])[] | ref("blocks") ]
        + [ $named[] | {relation: "mentioned", number: ., title: null, url: "https://github.com/\($owner)/\($repo)/issues/\(.)", state: null} ]
        ) as $all
      | ($all | map(select(here)) | reduce .[] as $e ([]; if any(.[]; (.url | ascii_downcase) == ($e.url | ascii_downcase)) then . else . + [$e] end)
         | map(select(.number != $self))) as $linked
      | {linked: $linked,
         complete: (($i | type) == "object" and (($i.blockedBy.nodes // []) | length) < 50 and (($i.blocking.nodes // []) | length) < 50
                    and ($named_all | length) <= 20 and $subComplete == true
                    and ($proof == null or $proof.commentsComplete == true))}' 2>/dev/null)" \
      && [[ -n "$LINKED_OUT" ]]; then
      LINKED_JSON="$(printf '%s' "$LINKED_OUT" | jq -c '.linked' 2>/dev/null || printf '[]')"
      LINKED_COMPLETE="$(printf '%s' "$LINKED_OUT" | jq -c '.complete' 2>/dev/null || printf 'false')"
    fi
  fi
fi
if ! printf '%s' "$LINKED_JSON" | jq -e 'type == "array"' >/dev/null 2>&1; then
  LINKED_JSON='[]'
fi
if [[ "$LINKED_COMPLETE" != true && "$LINKED_COMPLETE" != false ]]; then
  LINKED_COMPLETE=false
fi

# The repository visibility. A failed read stays null, never a guessed value.
REPO_PRIVATE='null'
if RAW_PRIVATE="$(gh repo view "$NWO" --json isPrivate --jq '.isPrivate' 2>/dev/null)" && [[ "$RAW_PRIVATE" == true || "$RAW_PRIVATE" == false ]]; then
  REPO_PRIVATE="$RAW_PRIVATE"
fi

# The line-anchored review comments of a pull request come from the REST list of the pull request, read in
# full with --paginate. A failed read degrades to [] and REVIEW_COMMENTS_COMPLETE records that it did.
REVIEW_COMMENTS_JSON='[]'
REVIEW_COMMENTS_COMPLETE=false
if [[ "$KIND" == "pr" ]] \
  && RAW_REVIEW_COMMENTS="$(gh api --method GET --paginate "repos/$NWO/pulls/$NUMBER/comments" \
    --jq '.[] | {author: (.user.login // null), authorAssociation: (.author_association // null), body: (.body // ""), createdAt: (.created_at // null), url: (.html_url // null), id: (.id // null), parentId: (.in_reply_to_id // null)}' 2>/dev/null)" \
  && PARSED_REVIEW_COMMENTS="$(printf '%s' "$RAW_REVIEW_COMMENTS" | jq -s -c '.' 2>/dev/null)" && [[ -n "$PARSED_REVIEW_COMMENTS" ]]; then
  REVIEW_COMMENTS_JSON="$PARSED_REVIEW_COMMENTS"
  REVIEW_COMMENTS_COMPLETE=true
fi
# Issue comments use a flat timeline. Inline review replies have their own identities and never reply to a tracker report.
REPORT_COMMENTS='null'
REPORT_COMMITS='null'
if [[ "$REPORT_TIMELINE" == true ]]; then
  if RAW_REPORT_COMMENTS="$(gh api --method GET --paginate "repos/$NWO/issues/$NUMBER/comments" \
    --jq '.[] | {id: (.id | tostring), author: .user.login, authorAssociation: .author_association,
      authorKind: (if .user.type == "User" then "human" elif .user.type == "Bot" then "bot" else null end),
      body, createdAt: .created_at, updatedAt: .updated_at, url: .html_url, parentId: null}' 2>/dev/null)"; then
    REPORT_COMMENTS="$(printf '%s' "$RAW_REPORT_COMMENTS" | jq -s -c '.')"
  fi
  if [[ "$KIND" == pr ]]; then
    # shellcheck disable=SC2016
    REPORT_COMMIT_QUERY='query($owner:String!,$repo:String!,$n:Int!){repository(owner:$owner,name:$repo){pullRequest(number:$n){headRefOid commits{totalCount}}}}'
    REPORT_COMMITS="$(gh api graphql -f query="$REPORT_COMMIT_QUERY" -f owner="$OWNER" -f repo="$REPO" -F n="$NUMBER" \
      --jq '.data.repository.pullRequest | {headRefOid, count: .commits.totalCount}' 2>/dev/null)" || REPORT_COMMITS='null'
  fi
fi
if ! printf '%s' "$AUTHOR_ASSOCIATION" | jq -e 'type == "string" or . == null' >/dev/null 2>&1; then
  AUTHOR_ASSOCIATION='null'
fi

jq -n \
  --arg kind "$KIND" \
  --arg owner "$OWNER" \
  --arg repo "$REPO" \
  --argjson payload "$PAYLOAD" \
  --argjson subIssues "$SUBISSUES_JSON" \
  --argjson subIssuesComplete "$SUBISSUES_COMPLETE" \
  --argjson linkedIssues "$LINKED_JSON" \
  --argjson linkedIssuesComplete "$LINKED_COMPLETE" \
  --argjson reviewComments "$REVIEW_COMMENTS_JSON" \
  --argjson reviewCommentsComplete "$REVIEW_COMMENTS_COMPLETE" \
  --argjson association "$AUTHOR_ASSOCIATION" \
  --argjson issueType "$ISSUE_TYPE" \
  --argjson repoPrivate "$REPO_PRIVATE" \
  --argjson branchUpdateEvidence "$BRANCH_UPDATE_EVIDENCE_JSON" \
  --argjson reportTimeline "$REPORT_TIMELINE" \
  --argjson reportComments "$REPORT_COMMENTS" \
  --argjson reportCommits "$REPORT_COMMITS" \
  --argjson proof "$PROOF" '
def total_reactions:
  ([ (.reactionGroups // [])[] | (.users.totalCount // .reactors.totalCount // 0) ] | add) // 0;

def map_comments:
  [ (. // [])[] | {
      author: (.author.login // null),
      authorAssociation: (.authorAssociation // null),
      body: (.body // ""),
      createdAt: (.createdAt // null),
      updatedAt: (.updatedAt // null),
      url: (.url // null)
  } ];

def map_labels:    [ (. // [])[] | (.name // null) ];
def map_assignees: [ (. // [])[] | (.login // null) ];
def map_files:     [ (. // [])[] | { path: (.path // null), additions: (.additions // 0), deletions: (.deletions // 0) } ];
def map_commits:
  [ (. // [])[] | {
      oid: (.oid // null),
      messageHeadline: (.messageHeadline // null),
      messageBody: (.messageBody // null),
      authoredDate: (.authoredDate // null),
      committedDate: (.committedDate // null),
      authors: [ (.authors // [])[] | (.login // .name // null) ]
  } ];
def map_reviews:
  [ (. // [])[] | {
      author: (.author.login // null),
      authorAssociation: (.authorAssociation // null),
      state: (.state // null),
      body: (.body // ""),
      submittedAt: (.submittedAt // null),
      url: (.url // null)
  } ];
def map_status_checks:
  [ (. // [])[] | {
      context: (.context // .name // null),
      state: (.state // (if (.conclusion // "") == "" then .status else .conclusion end) // null),
      description: (.description // null),
      targetUrl: (.targetUrl // .detailsUrl // null)
  } ];
def map_refs:
  [ (. // [])[] | {
      number: (.number // null),
      title: (.title // null),
      url: (.url // null),
      state: (.state // null)
  } ];

$payload as $p
| {
    kind: $kind,
    number: ($p.number // null),
    url: ($p.url // null),
    repo: { owner: $owner, name: $repo, nameWithOwner: ($owner + "/" + $repo), isPrivate: $repoPrivate },
    title: ($p.title // null),
    body: ($p.body // ""),
    state: ($p.state // null),
    stateReason: ($p.stateReason // null),
    author: ($p.author.login // null),
    assignees: ($p.assignees | map_assignees),
    labels: ($p.labels | map_labels),
    issueType: $issueType.name,
    issueTypeComplete: $issueType.complete,
    milestone: ($p.milestone.title // null),
    createdAt: ($p.createdAt // null),
    updatedAt: ($p.updatedAt // null),
    closedAt: ($p.closedAt // null),
    comments: ($p.comments | map_comments),
    reactionsCount: ($p | total_reactions),

    authorAssociation: $association,
    knownProof: (if $proof == null then null else ($proof | del(.comments)) end),
    closingPullRequests: (if $kind == "issue"
      then ($p.closedByPullRequestsReferences | map_refs)
      else [] end),
    subIssues: (if $kind == "issue" then $subIssues else [] end),
    subIssuesComplete: (if $kind == "issue" then $subIssuesComplete else null end),
    linkedIssues: (if $kind == "issue" then $linkedIssues else [] end),
    linkedIssuesComplete: (if $kind == "issue" then $linkedIssuesComplete else null end),

    baseRefName: (if $kind == "pr" then ($p.baseRefName // null) else null end),
    headRefName: (if $kind == "pr" then ($p.headRefName // null) else null end),
    baseRefOid:  (if $kind == "pr" then ($p.baseRefOid  // null) else null end),
    headRefOid:  (if $kind == "pr" then ($p.headRefOid  // null) else null end),
    # No `// null` here: the jq alternative operator treats `false` as empty,
    # so `$p.isDraft // null` would collapse a non-draft PR `false` to `null`.
    isDraft:     (if $kind == "pr" then $p.isDraft else null end),
    # Same reason: a same-repository PR carries `false`, which `// null` would collapse.
    isCrossRepository: (if $kind == "pr" then $p.isCrossRepository else null end),
    mergeable:   (if $kind == "pr" then ($p.mergeable   // null) else null end),
    mergeStateStatus: (if $kind == "pr" then ($p.mergeStateStatus // null) else null end),
    mergedAt:    (if $kind == "pr" then ($p.mergedAt    // null) else null end),
    mergedBy:    (if $kind == "pr" then ($p.mergedBy.login // null) else null end),
    mergeCommit: (if $kind == "pr" then ($p.mergeCommit.oid  // null) else null end),
    additions:   (if $kind == "pr" then ($p.additions   // 0) else 0 end),
    deletions:   (if $kind == "pr" then ($p.deletions   // 0) else 0 end),
    changedFiles:(if $kind == "pr" then ($p.changedFiles// 0) else 0 end),
    files:           (if $kind == "pr" then ($p.files       | map_files)       else [] end),
    commits:         (if $kind == "pr" then ($p.commits     | map_commits)     else [] end),
    reviews:         (if $kind == "pr" then ($p.reviews     | map_reviews)     else [] end),
    reviewComments:  (if $kind == "pr" then $reviewComments else [] end),
    reviewCommentsComplete: (if $kind == "pr" then $reviewCommentsComplete else null end),
    reviewRequests:  (if $kind == "pr" then [ ($p.reviewRequests // [])[] | (.login // .slug // .name // null) ] else [] end),
    reviewDecision:  (if $kind == "pr" then ($p.reviewDecision // null) else null end),
    statusCheckRollup: (if $kind == "pr" then ($p.statusCheckRollup | map_status_checks) else [] end),
    closingIssues:   (if $kind == "pr" then ($p.closingIssuesReferences | map_refs) else [] end)
  }
| if $reportTimeline then . + {
    comments: ($reportComments // []), commentsComplete: ($reportComments != null), commentParentsComplete: ($reportComments != null),
    commitsComplete: ($reportCommits != null and $reportCommits.headRefOid == .headRefOid and $reportCommits.count == (.commits | length))
  } else . end
| if $branchUpdateEvidence == null then .
  else . + {branchUpdateEvidence: $branchUpdateEvidence}
  end
'
