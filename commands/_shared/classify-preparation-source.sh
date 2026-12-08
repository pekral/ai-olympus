#!/usr/bin/env bash
# Classify one trusted loader's source document. The tracker is resolved by the caller.
# Usage: classify-preparation-source.sh <github|jira|bugsnag> <loader-json|->
set -euo pipefail

if [[ $# -ne 2 ]]; then
  echo "Usage: ${0##*/} <github|jira|bugsnag> <loader-json|->" >&2
  exit 1
fi

tracker="$1"
manifest='{}'
case "$tracker" in
  github)
    shared="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
    manifest="$("$shared/read-manifest.sh")"
    ;;
  jira | bugsnag) ;;
  *) echo "${0##*/}: unsupported tracker" >&2; exit 1 ;;
esac

jq -sce --arg tracker "$tracker" --argjson manifest "$manifest" '
  def decision($path; $reason): {path: $path, reason: $reason};
  def bug($reason): decision("bug"; $reason);
  def standard($reason): decision("standard"; $reason);
  def bug_labels:
    ($manifest.bug // {} | if has("labels") then .labels else ["bug"] end)
    | if type == "array" and all(.[]; type == "string" and length > 0) then map(ascii_downcase)
      else error("bug.labels must be an array of non-empty strings") end;

  if length != 1 or (.[0] | type) != "object" then error("expected one tracker loader document")
  else .[0] end
  | if $tracker == "bugsnag" then
      if .kind == "bugsnag-error" then bug("Bugsnag error reference") else error("expected a Bugsnag error") end
    elif $tracker == "jira" then
      if .issueType == "Bug" then bug("JIRA issue type Bug") else standard("JIRA issue type is not Bug") end
    elif .kind != "issue" then standard("no GitHub source issue")
    elif .issueType == "Bug" then bug("GitHub issue type Bug")
    else
      bug_labels as $configured
      | [.labels[]? | strings | select(ascii_downcase as $name | $configured | index($name))][0] as $match
      | if $match != null then bug("GitHub label " + $match)
        elif .issueTypeComplete == true then standard("no matching GitHub issue type or label")
        else error("the GitHub issue type could not be verified") end
    end
' -- "$2"
