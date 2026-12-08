#!/usr/bin/env bash
# Publish standalone Bugsnag comments or an actor-owned review report.
# A repeat report edits the exact existing comment on the bound error.
# Standalone questions use the plain create path without a marker.
#
# Usage:
#   upsert-comment.sh <URL|ORG/PROJECT/ERROR_ID> <BODY_FILE>
#   <body-producer> | upsert-comment.sh <URL|ORG/PROJECT/ERROR_ID> -
#
# Inputs:
#   URL|TRIPLE  an app.bugsnag.com error URL, or <org-slug>/<project-slug>/<error-id>
#   BODY_FILE   path to a file holding the comment body, or `-` to read stdin.
#
# Auth:
#   Reads a Data Access API token from BUGSNAG_TOKEN (BUGSNAG_AUTH_TOKEN alias).
#   Never read from a file, never written anywhere by this script. The shared
#   parse / HTTP / slug-resolution helpers live in _lib.sh alongside this script.
#
# Output:
#   The created comment id on stdout. `action=created` on stderr for the calling
#   skill to log in its summary line.
#
# Audit trail:
#   The POST appends its own line to the run's `.audit` file at the moment it
#   happens, through `commands/_shared/audit-trail.sh record`: an `external-write`
#   line with the error reference and the new comment id, or a `note` line for a
#   failed attempt, both with the acting role and the real exit status. The
#   ledger comes from AUDIT_TRAIL_FILE and AUDIT_TRAIL_ROLE; a missing ledger
#   prints a hint on stderr and never changes the output or the exit code.
#
# Exit codes:
#   1  usage / argument error
#   2  missing required tool (curl, jq) or missing BUGSNAG_TOKEN
#   3  Bugsnag API call failed
set -euo pipefail

PROG="${0##*/}"
# shellcheck source=_lib.sh
source "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/_lib.sh"
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=../../_shared/resolve-command-helper.sh
source "$SCRIPT_DIR/../../_shared/resolve-command-helper.sh"
AUDIT_TRAIL="$(resolve_command_helper audit-trail.sh)" || {
  echo 'upsert-comment.sh: command-owned audit helper is not installed' >&2
  exit 3
}

usage() {
  cat >&2 <<'EOF'
Usage: upsert-comment.sh [--create | --review-report | --comment-id ID] <URL|ORG/PROJECT/ERROR_ID> <BODY_FILE|->

  URL|TRIPLE  app.bugsnag.com error URL, or <org-slug>/<project-slug>/<error-id>
  BODY_FILE   path to a file containing the comment body, or `-` for stdin

Auth: export BUGSNAG_TOKEN with a Data Access API token.
EOF
}

REVIEW_REPORT=0
COMMENT_ID=""
case "${1:-}" in
  --review-report) REVIEW_REPORT=1; shift ;;
  --comment-id)
    [[ $# -ge 2 && "$2" =~ ^[0-9a-fA-F]+$ ]] || { usage; exit 1; }
    COMMENT_ID="$2"; REVIEW_REPORT=1; shift 2 ;;
  --create) shift ;;
esac
if [[ $# -ne 2 || -z "${1:-}" || -z "${2:-}" ]]; then
  usage
  exit 1
fi

INPUT="$1"
BODY_SRC="$2"

bsnag_require_tools
bsnag_require_token

parsed="$(bsnag_parse_ref "$INPUT")" || exit 1
ORG_SLUG="$(printf '%s' "$parsed" | awk '{print $1}')"
PROJ_SLUG="$(printf '%s' "$parsed" | awk '{print $2}')"
ERROR_ID="$(printf '%s' "$parsed" | awk '{print $3}')"

if [[ "$BODY_SRC" == "-" ]]; then
  BODY="$(cat)"
else
  if [[ ! -r "$BODY_SRC" ]]; then
    echo "${PROG}: cannot read body file: $BODY_SRC" >&2
    exit 1
  fi
  BODY="$(cat "$BODY_SRC")"
fi
if [[ -z "$BODY" ]]; then
  echo "${PROG}: refusing to publish an empty comment" >&2
  exit 1
fi

# --- resolve org id -> project id (slugs are not API keys) ------------------
ORG_ID="$(bsnag_resolve_org_id "$ORG_SLUG")"
PROJ_ID="$(bsnag_resolve_project_json "$ORG_ID" "$PROJ_SLUG" | jq -r '.id')"

COMMENTS_URL="$API/projects/$PROJ_ID/errors/$ERROR_ID/comments"
ERROR_TARGET="$ORG_SLUG/$PROJ_SLUG/$ERROR_ID"

write_comment() {
  local method="$1" endpoint="$2" message="$3" payload response http rc=0
  payload="$(printf '%s' "$message" | jq -Rs '{message:.}')" || return 3
  # stdin carries the authorization header. Curl reads the JSON body from fd 3.
  response="$(bsnag_curl -w $'\n%{http_code}' -X "$method" --data-binary @/dev/fd/3 "$endpoint" 3<<<"$payload")" || rc=$?
  http="${response##*$'\n'}"
  if [[ "$rc" -ne 0 || ! "$http" =~ ^2[0-9][0-9]$ ]]; then
    local detail="$method write unconfirmed"
    if [[ "$rc" == 0 && "$http" =~ ^[0-9]{3}$ ]]; then detail="HTTP $http"; fi
    bash "$AUDIT_TRAIL" record --target "bugsnag comment on $ERROR_TARGET" --status 3 --detail "$detail" || true
    return 3
  fi
  printf '%s' "${response%$'\n'*}"
}

bound_comment() {
  local id="$1" comments
  comments="$(bsnag_get_all_pages "$COMMENTS_URL" 'reading the bound comment')" || return 3
  jq -ec --arg id "$id" '[.[] | select(.id==$id)] | select(length==1) | .[0]' <<<"$comments"
}

comment_actor() {
  jq -er '.collaborator.id | select(type=="string" and test("^[0-9a-fA-F]+$"))'
}

ACTION=created
if [[ -n "$COMMENT_ID" ]]; then
  stored="$(bound_comment "$COMMENT_ID")" || exit 3
  ACTOR="$(comment_actor <<<"$stored")" || exit 3
  MARKER="cr-comment:actor=$ACTOR"
  # This is the exact marked report on the error. BugSnag authenticates the
  # author of every PATCH, never an organization API token or another user.
  jq -e --arg marker "$MARKER" '(.message|split("\n")|last)==$marker' <<<"$stored" >/dev/null || exit 3
  NEW_ID="$COMMENT_ID"
  ACTION=updated
else
  POST_RC=0
  RESPONSE="$(write_comment POST "$COMMENTS_URL" "$BODY")" || POST_RC=$?
  [[ "$POST_RC" == 0 ]] || exit "$POST_RC"
  NEW_ID="$(jq -er '.id | select(type=="string" and test("^[0-9a-fA-F]+$"))' <<<"$RESPONSE")" || exit 3
  bash "$AUDIT_TRAIL" record --target "bugsnag comment $NEW_ID on $ERROR_TARGET" --status 0 --detail created || true
  if [[ "$REVIEW_REPORT" == 1 ]]; then
    # The documented create response supplies the authenticated collaborator.
    # Confirm that creator and the unchanged draft before stamping its marker.
    ACTOR="$(comment_actor <<<"$RESPONSE")" || { echo "action=unmarked id=$NEW_ID" >&2; exit 3; }
    stored="$(bound_comment "$NEW_ID")" || { echo "action=unmarked id=$NEW_ID" >&2; exit 3; }
    jq -e --arg actor "$ACTOR" --arg body "$BODY" '.collaborator.id==$actor and .message==$body' <<<"$stored" >/dev/null \
      || { echo "action=unmarked id=$NEW_ID" >&2; exit 3; }
    MARKER="cr-comment:actor=$ACTOR"
  fi
fi

if [[ "$REVIEW_REPORT" == 1 ]]; then
  BODY="$(printf '%s\n\n%s' "$BODY" "$MARKER")"
  RESPONSE="$(write_comment PATCH "$API/comments/$NEW_ID" "$BODY")" || {
    echo "action=unconfirmed id=$NEW_ID" >&2; exit 3;
  }
  confirmed="$(bound_comment "$NEW_ID")" || exit 3
  jq -e --arg actor "$ACTOR" --arg body "$BODY" '.collaborator.id==$actor and .message==$body' <<<"$confirmed" >/dev/null || exit 3
  bash "$AUDIT_TRAIL" record --target "bugsnag comment $NEW_ID on $ERROR_TARGET" --status 0 --detail "$ACTION report verified" || true
fi
printf '%s\n' "$NEW_ID"
echo "action=$ACTION id=$NEW_ID" >&2
