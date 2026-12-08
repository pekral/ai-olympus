#!/usr/bin/env bash
# _lib.sh — shared helpers for the Bugsnag Data Access API entry points
# (load-issue.sh, upsert-comment.sh). Sourced, not executed. Keeps the URL/triple
# parse grammar, the status-checked HTTP helper, and the slug→id resolution in one
# place so a fix lands once instead of in every entry script.
#
# Contract for sourcing scripts:
#   - set PROG (used in error messages) before sourcing, or it defaults to $0's basename
#   - call bsnag_require_tools and bsnag_require_token once at startup
#   - TOKEN is exported into the caller's scope by bsnag_require_token
#
# All helpers honor the deterministic exit-code contract: 2 = missing tool/token,
# 3 = Bugsnag API/network failure. They never print the token.

API="https://api.bugsnag.com"
: "${PROG:=${0##*/}}"

# The shape of every paged read: 100 items per request, and at most 30 requests.
# The cap exists so a runaway `Link: rel="next"` chain terminates; hitting it is
# reported, never returned as a short answer that reads like a complete one.
BSNAG_PAGE_SIZE=100
BSNAG_MAX_PAGES=30

bsnag_require_tools() {
  local bin
  for bin in curl jq; do
    if ! command -v "$bin" >/dev/null 2>&1; then
      echo "${PROG}: required tool not found: $bin" >&2
      exit 2
    fi
  done
}

bsnag_require_token() {
  TOKEN="${BUGSNAG_TOKEN:-${BUGSNAG_AUTH_TOKEN:-}}"
  if [[ -z "$TOKEN" ]]; then
    echo "${PROG}: BUGSNAG_TOKEN is not set (export a Data Access API token)" >&2
    exit 2
  fi
}

# bsnag_parse_ref <input> -> echoes "<org-slug> <project-slug> <error-id>" or returns 1.
# Accepts an app.bugsnag.com error URL or an <org>/<project>/<error-id> triple.
bsnag_parse_ref() {
  local input="$1" parsed
  if [[ "$input" =~ ^https?://(www\.)?app\.bugsnag\.com/ ]]; then
    parsed="$(printf '%s' "$input" | sed -nE 's#^https?://(www\.)?app\.bugsnag\.com/([^/]+)/([^/]+)/errors/([0-9a-fA-F]+).*#\2 \3 \4#p')"
  elif [[ "$input" =~ ^[^/]+/[^/]+/[0-9a-fA-F]+$ ]]; then
    parsed="$(printf '%s' "$input" | awk -F/ '{print $1, $2, $3}')"
  else
    echo "${PROG}: argument must be an app.bugsnag.com URL or <org>/<project>/<error-id>: $input" >&2
    return 1
  fi
  if [[ -z "$parsed" ]]; then
    echo "${PROG}: could not extract org/project/error from input: $input" >&2
    return 1
  fi
  printf '%s' "$parsed"
}

# bsnag_get <url> -> echoes the response body or returns 3.
bsnag_get() (
  local url="$1"
  request_tmp="$(mktemp -d)" || return 3
  trap 'rm -rf -- "$request_tmp"' EXIT
  bsnag_get_page "$url" "$request_tmp/headers" "$request_tmp/body" 'loading Bugsnag data' || return 3
  cat "$request_tmp/body"
)

# bsnag_resolve_org_id <org-slug> -> echoes the numeric org id; aborts on failure.
bsnag_resolve_org_id() {
  local org_slug="$1" id
  id="$(bsnag_get "${API}/user/organizations" | jq -r --arg s "$org_slug" 'map(select(.slug == $s)) | .[0].id // empty')"
  if [[ -z "$id" ]]; then
    echo "${PROG}: organization slug not found or not accessible: $org_slug" >&2
    exit 3
  fi
  printf '%s' "$id"
}

# The authorization header stays on stdin for both reads and writes.
bsnag_curl() {
  curl -q -s --globoff -H @- -H 'X-Version: 2' -H 'Content-Type: application/json' "$@" \
    <<<"Authorization: token ${TOKEN}"
}

# bsnag_get_page <url> <headers-file> <body-file> <what> [allow-missing].
# Curl writes the payload straight to disk. Diagnostics never copy it.
bsnag_get_page() {
  local url="$1" headers="$2" body="$3" what="$4" allow_missing="${5:-false}"
  local http retry_after
  local retries=0
  while :; do
    if ! http="$(bsnag_curl -w '%{http_code}' -D "$headers" -o "$body" "$url")"; then
      echo "${PROG}: network error $what" >&2
      return 3
    fi
    if [[ "$http" != 429 || "$retries" -ge 3 ]]; then
      break
    fi
    # The Data Access API gives Retry-After in seconds.
    retry_after="$(awk 'tolower($1) == "retry-after:" {gsub(/\r/, "", $2); print $2; exit}' "$headers")"
    if [[ ! "$retry_after" =~ ^[0-9]+$ ]]; then
      retry_after=1
    fi
    sleep "$retry_after" || return 3
    retries=$((retries + 1))
  done
  if [[ "$http" == 404 && "$allow_missing" == true ]]; then
    printf '%s\n' null >"$body"
  elif [[ ! "$http" =~ ^2[0-9][0-9]$ ]]; then
    echo "${PROG}: Bugsnag API returned HTTP $http $what" >&2
    return 3
  fi
}

# bsnag_next_page_url <headers-file> -> echoes the URL the response's
# `Link: rel="next"` header points at, or nothing when this was the last page.
#
# The next page is the one request whose destination the response chooses rather
# than this script, and every paged request carries the Data Access token in an
# Authorization header. A link pointing off ${API} is therefore refused: the
# walk stops there and says so, instead of handing the token to whatever host
# the header named.
bsnag_next_page_url() {
  local next
  next="$(grep -i '^link:' "$1" | sed -nE 's/.*<([^>]+)>; *rel="next".*/\1/p' || true)"
  if [[ -n "$next" && "$next" != "${API}/"* ]]; then
    echo "${PROG}: refused a pagination link outside ${API}, so the read stops here" >&2
    return 3
  fi
  printf '%s' "$next"
}

# bsnag_get_all_pages <url> <what> [item-limit] [page-limit] [status-file].
# Emits a JSON array, as required by the loader and the comment publisher.
# Zero means unlimited. When supplied, the status file records truncation.
bsnag_get_all_pages() (
  local next="$1" what="$2" limit="${3:-0}" max_pages="${4:-$BSNAG_MAX_PAGES}" status_file="${5:-}"
  local pages=0 count=0 page_count page index truncated=false
  pages_tmp="$(mktemp -d)" || return 3
  trap 'rm -rf -- "$pages_tmp"' EXIT
  : >"$pages_tmp/visited" || return 3
  while [[ -n "$next" ]]; do
    if grep -Fxq -- "$next" "$pages_tmp/visited"; then
      echo "${PROG}: repeated pagination link while ${what} — the result is truncated" >&2
      truncated=true
      break
    fi
    printf '%s\n' "$next" >>"$pages_tmp/visited" || return 3
    pages=$((pages + 1))
    page="$pages_tmp/$pages.json"
    bsnag_get_page "$next" "$pages_tmp/headers" "$page" "$what" || return 3
    if ! page_count="$(jq -es 'select(length == 1 and (.[0] | type == "array")) | .[0] | length' "$page" 2>/dev/null)"; then
      echo "${PROG}: expected a JSON array while ${what}" >&2
      return 3
    fi
    count=$((count + page_count))
    if ! next="$(bsnag_next_page_url "$pages_tmp/headers")"; then
      truncated=true
    fi

    if [[ "$limit" -gt 0 ]] && { [[ "$count" -gt "$limit" ]] || [[ "$count" -eq "$limit" && -n "$next" ]]; }; then
      echo "${PROG}: reached the event limit (${limit}) — the result is truncated" >&2
      truncated=true
      break
    fi
    if [[ "$max_pages" -gt 0 && "$pages" -eq "$max_pages" && -n "$next" ]]; then
      echo "${PROG}: stopped after ${max_pages} pages ($((max_pages * BSNAG_PAGE_SIZE)) items) while ${what} — the result is truncated" >&2
      truncated=true
      break
    fi
  done
  {
    for ((index = 1; index <= pages; index++)); do
      cat "$pages_tmp/$index.json" || return 3
      printf '\n'
    done
  } | jq -cs --argjson limit "$limit" '
    (add // []) | if $limit > 0 then .[:$limit] else . end
  ' || return 3
  if [[ -n "$status_file" ]]; then
    printf '%s\n' "$truncated" >"$status_file"
  fi
)

# bsnag_resolve_project_json <org-id> <project-slug> -> echoes the matching project
# JSON object; aborts on failure. The walk stops at the first page carrying the
# slug, so a large organization costs one request in the common case, and a hit on
# the page cap is reported distinctly rather than silently collapsing into
# "not found".
bsnag_resolve_project_json() (
  local org_id="$1" proj_slug="$2"
  local next="${API}/organizations/${org_id}/projects?per_page=${BSNAG_PAGE_SIZE}&sort=created_at&direction=asc"
  local pages=0 match
  project_tmp="$(mktemp -d)" || return 3
  trap 'rm -rf -- "$project_tmp"' EXIT
  while [[ -n "$next" && "$pages" -lt "$BSNAG_MAX_PAGES" ]]; do
    pages=$((pages + 1))
    bsnag_get_page "$next" "$project_tmp/headers" "$project_tmp/body" 'listing projects' || return 3
    match="$(jq -c --arg s "$proj_slug" 'map(select(.slug == $s)) | .[0] // empty' "$project_tmp/body")" || return 3
    if [[ -n "$match" ]]; then
      printf '%s' "$match"
      return 0
    fi
    next="$(bsnag_next_page_url "$project_tmp/headers")" || return 3
  done
  if [[ "$pages" -ge "$BSNAG_MAX_PAGES" && -n "$next" ]]; then
    echo "${PROG}: stopped after ${BSNAG_MAX_PAGES} pages ($((BSNAG_MAX_PAGES * BSNAG_PAGE_SIZE)) projects) without finding slug: $proj_slug" >&2
  else
    echo "${PROG}: project slug not found in organization: $proj_slug" >&2
  fi
  return 3
)
