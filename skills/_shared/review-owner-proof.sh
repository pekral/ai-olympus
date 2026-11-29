#!/usr/bin/env bash
# Read the operator-confirmed identity matches from the same private store as person-match.sh.
# GitHub User and JIRA atlassian account types alone do not establish a human owner.
# shellcheck source=person-match-store.sh
. "$(dirname "${BASH_SOURCE[0]}")/person-match-store.sh"

review_owner_proof() {
  local repo="$1" repo_id="$2" tracker="$3" scope="$4" candidates="$5" store
  store="$(person_match_readable_store)" || return 1
  jq -er --arg repo "$repo" --arg rid "$repo_id" --arg tracker "$tracker" --arg scope "$scope" --argjson candidates "$candidates" '
    [.matches[] | select((.scope.repository | ascii_downcase) == ($repo | ascii_downcase)
      and .scope.repository_id == $rid and (.confirmed_at | type) == "string")
      | if $tracker == "github" then .github.id
        elif (.scope.site + "/" + .scope.project) == $scope then .jira.account_id else empty end
      | tostring | . as $id | select($candidates | index($id) != null)]
    | unique | select(length > 0) | first' "$store"
}
