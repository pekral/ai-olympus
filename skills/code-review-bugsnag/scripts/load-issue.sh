#!/usr/bin/env bash
# load-issue.sh — single deterministic entry point for loading Bugsnag error context.
#
# Usage:
#   load-issue.sh [--events N | --all-events] <URL|ORG_SLUG/PROJECT_SLUG/ERROR_ID>
#   load-issue.sh --self-test
#
# Accepts:
#   - a Bugsnag dashboard URL, e.g.
#     https://app.bugsnag.com/<org-slug>/<project-slug>/errors/<error-id>?filters[...]
#     (the optional `www.` host prefix is tolerated)
#   - a slash triple, e.g. your-org/your-project/0123456789abcdef01234567
#
# Auth:
#   Reads a personal Data Access API token from the BUGSNAG_TOKEN env var
#   (BUGSNAG_AUTH_TOKEN is accepted as an alias). This is the organization
#   data-access token, NOT the per-project notifier API key. The token is never
#   read from a file and never written anywhere by this script.
#
# Emits one JSON document on stdout with the following stable shape:
#
#   {
#     "kind": "bugsnag-error",
#     "id": <string>,
#     "url": <string>,                # app.bugsnag.com dashboard URL
#     "apiUrl": <string>,             # api.bugsnag.com error URL
#     "organization": { "id", "slug", "name" },
#     "project":      { "id", "slug", "name", "type", "language" },
#     "title":      <string>,         # error class (parity with GitHub/JIRA "title")
#     "errorClass": <string>,
#     "message":    <string>,
#     "context":    <string|null>,    # e.g. "PUT /lists/4/update-subscriber"
#     "status":     <string>,         # open | fixed | ignored | snoozed
#     "severity":   <string>,
#     "events":     <int>,            # occurrence count
#     "users":      <int>,
#     "firstSeen", "lastSeen", "createdAt": <string|null>,
#     "assignedCollaboratorId", "assignedTeamId": <string|null>,
#     "releaseStages": [ <string> ],
#     "linkedIssues":  [ { "type", "number", "url" } ],   # e.g. github-issues #25280
#     "commentCount": <int>,
#     "comments":      [ { "id", "author", "email", "body", "createdAt", "updatedAt" } ],   # id: the comment id the publisher prints
#     "groupingFields": { "errorClass", "file" },
#     "latestEvent": <event report|null>, # null when the latest event was pruned
#     "eventReports": [ <event report> ], # retained events, newest first
#     "eventsSummary": {
#       "eventCount": <int>, "truncated": <boolean>,
#       "receivedAt": { "min", "max" },
#       "counts": { "releaseStage", "unhandled", "context", "errorClass" }, # [{value, count}]
#       "metaData": [ { "path", "eventsWithPath", "distinctValues", "topValues" } ]
#     }
#   }
#
# Notes:
#   - The script is the single deterministic source of Bugsnag context. Skills must
#     never call api.bugsnag.com directly: changes to the JSON shape happen here,
#     in one place — mirroring code-review-github/scripts/load-issue.sh. The shared
#     parse / HTTP / slug-resolution helpers live in _lib.sh alongside this script.
#   - Bugsnag's Data Access API keys resources by numeric id, not by the slugs that
#     appear in dashboard URLs, so the script resolves org slug -> org id ->
#     project slug -> project id before fetching the error.
#   - `linkedIssues` surfaces issues linked to the error (e.g. the mirrored GitHub
#     issue), so downstream skills can route the technical report to the linked PR.
#   - Event reports retain the API fields and add stable aliases for known fields
#     in both casings. This includes dashboardUrl, receivedAt, featureFlags,
#     app.releaseStage, device.runtimeVersions and request.httpMethod. The first
#     exception still supplies stacktrace for existing readers. exceptions[]
#     carries every chained cause and its frames. metaData passes through as sent
#     by Bugsnag, including values filtered by the project.
#   - The summary counts paths up to 5 levels deep. Path arrays preserve exact keys
#     and use numeric indexes for arrays. The five most frequent distinct values
#     per path include a display limit of 120 characters. Counts use full values.
#   - Output can contain personal data. Callers must delete any files containing
#     the output after analysis.
#
# Known limitations:
#   - Events default to the 20 most recent retained reports. Use --events N or
#     --all-events to change that. Truncation is reported on stderr and in JSON.
#   - Comment threads longer than 3000 comments (30 pages of 100). The loader
#     reads every page up to that cap and reports the truncation on stderr.
#   - Trend / stability time series
#   - Attachment binary contents
#
# Exit codes:
#   1  usage error (missing or unparseable argument), or a failing self-test
#   2  missing required tool (curl, jq) or missing BUGSNAG_TOKEN
#   3  Bugsnag fetch failed (auth, not found, or API error)
set +x # Keep the authorization header out of shell tracing.
set -euo pipefail

PROG="${0##*/}"
readonly DEFAULT_EVENT_LIMIT=20
readonly METADATA_DEPTH=5 SUMMARY_VALUE_LENGTH=120 SUMMARY_TOP_VALUES=5
# shellcheck source=_lib.sh
source "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/_lib.sh"

usage() {
  cat >&2 <<'EOF'
Usage: load-issue.sh [--events N | --all-events] <URL|ORG_SLUG/PROJECT_SLUG/ERROR_ID>
       load-issue.sh --self-test

  URL     an app.bugsnag.com URL of the form
          https://app.bugsnag.com/<org>/<project>/errors/<error-id>
  TRIPLE  <org-slug>/<project-slug>/<error-id>

  --events N   fetch at most N event reports (default: 20)
  --all-events fetch every retained event report
  --self-test  run the offline test suite (no network, `curl` is stubbed)

Auth: export BUGSNAG_TOKEN with a Data Access API token.
EOF
}

# --- self-test --------------------------------------------------------------

# Removed on exit by cleanup_self_test. Global, not local: the EXIT trap fires
# after the function's locals are gone.
SELF_TEST_TMP=""

cleanup_self_test() {
  if [[ -n "$SELF_TEST_TMP" ]]; then
    rm -rf "$SELF_TEST_TMP"
  fi
  return 0
}

# Writes the stand-in for every curl call the loader makes. It answers from the
# routing table in $BSNAG_STUB_ROUTES -- one `<url>|<status>|<body-file>|<next>|<retry-after>`
# line per request -- and writes the `Link: rel="next"` header back through
# curl's own -D file. The LAST matching line wins, so a case overrides one route
# by appending it after the base set. An unrouted URL exits 7 rather than 404:
# it means the run made a request the case did not expect, which is a failure.
write_curl_stub() {
  cat >"$1/curl" <<'STUB'
#!/usr/bin/env bash
set -euo pipefail

headers=''
url=''
output=''
want_headers=false
want_output=false

for arg in "$@"; do
  if [[ "$want_headers" == true ]]; then
    headers="$arg"
    want_headers=false
    continue
  fi
  if [[ "$want_output" == true ]]; then
    output="$arg"
    want_output=false
    continue
  fi
  case "$arg" in
    -D) want_headers=true ;;
    -o) want_output=true ;;
    http*) url="$arg" ;;
  esac
done

route="$(awk -F'|' -v u="$url" '$1 == u { found = $0 } END { print found }' "$BSNAG_STUB_ROUTES")"
if [[ -z "$route" ]]; then
  echo "curl stub: no route for $url" >&2
  exit 7
fi

status="${route#*|}"
status="${status%%|*}"
rest="${route#*|*|}"
body_file="${rest%%|*}"
rest="${rest#*|}"
next="${rest%%|*}"
retry_after="${rest#*|}"

# Only return success once the client honors Retry-After.
if [[ -n "$retry_after" && ! -f "${BSNAG_STUB_ROUTES}.slept" ]]; then
  status=429
fi

if [[ -n "$headers" ]]; then
  {
    printf 'HTTP/2 %s\r\n' "$status"
    if [[ -n "$next" ]]; then
      printf 'Link: <%s>; rel="next"\r\n' "$next"
    fi
    if [[ "$status" == 429 ]]; then
      printf 'Retry-After: %s\r\n' "$retry_after"
    fi
    printf '\r\n'
  } >"$headers"
fi

if [[ -n "$output" ]]; then
  cat "$body_file" >"$output"
  printf '%s' "$status"
else
  printf '%s\n%s' "$(cat "$body_file")" "$status"
fi
STUB
  cat >"$1/sleep" <<'STUB'
#!/usr/bin/env bash
printf '%s\n' "$1" >"${BSNAG_STUB_ROUTES}.slept"
STUB
  chmod +x "$1/sleep"
  chmod +x "$1/curl"
}

# The fixture bodies the routes point at. Kept minimal: every field one of the
# assertions below reads, and nothing else.
write_fixtures() {
  local dir="$1"

  cat >"$dir/organizations.json" <<'JSON'
[{"id":"org-1","slug":"stub-org","name":"Stub Org"}]
JSON

  cat >"$dir/organizations-none.json" <<'JSON'
[]
JSON

  cat >"$dir/projects-page-1.json" <<'JSON'
[{"id":"proj-9","slug":"other-project","name":"Other","type":"laravel","language":"php"}]
JSON

  cat >"$dir/projects-page-2.json" <<'JSON'
[{"id":"proj-1","slug":"stub-project","name":"Stub","type":"laravel","language":"php"}]
JSON

  cat >"$dir/error.json" <<'JSON'
{
  "id": "0123456789abcdef01234567",
  "error_class": "RuntimeException",
  "message": "Undefined index",
  "context": "PUT /lists/4",
  "status": "open",
  "severity": "error",
  "events": 12,
  "users": 3,
  "release_stages": ["production"],
  "first_seen": "2026-01-01T00:00:00Z",
  "last_seen": "2026-01-02T00:00:00Z",
  "linked_issues": []
}
JSON

  cat >"$dir/latest-event.json" <<'JSON'
{
  "id": "ev-1",
  "received_at": "2026-01-02T00:00:00Z",
  "unhandled": false,
  "context": "worker",
  "app": {"release_stage": "production"},
  "device": {"runtime_versions": {"php": "8.4"}},
  "request": {
    "http_method": "PUT",
    "url": "https://example.invalid/lists?cursor=fixture-only",
    "headers": {"X-Example": "fixture-only"},
    "body": "fixture-only"
  },
  "hostname": "worker-1",
  "feature_flags": [{"featureFlag": "new-menu"}],
  "correlation": {"traceId": "trace-1"},
  "session": {"id": "fixture-only"},
  "metaData": {"unicorn orchard": {"nested.key": {"dial": "blue"}, "filtered": "[FILTERED]", "list": [null, false]}},
  "exceptions": [{
    "error_class": "RuntimeException",
    "message": "Undefined index",
    "stacktrace": [{"file": "app/Foo.php", "line_number": 42, "method": "run", "in_project": true,
      "locals": {"rows": [{"Refresh-Token": "fixture-only", "APP_KEY": "fixture-only",
        "AWS_ACCESS_KEY_ID": "fixture-only", "passwordHash": "fixture-only",
        "apiKeyValue": "fixture-only", "httpHeaders": {"X-Example": "fixture-only"}, "count": 2}]}}]
  }, {
    "error_class": "LogicException",
    "message": "Underlying cause",
    "stacktrace": [{"file": "app/Bar.php", "line_number": 14, "method": "parse", "in_project": true}]
  }],
  "breadcrumbs": []
}
JSON

  cat >"$dir/unauthorized.json" <<'JSON'
{"errors":["Unauthorized"]}
JSON

  cat >"$dir/camel-event.json" <<'JSON'
{
  "id": "ev-2",
  "receivedAt": "2026-01-01T00:00:00Z",
  "unhandled": true,
  "context": "worker",
  "app": {"releaseStage": "production"},
  "device": {"runtimeVersions": {"node": "24"}},
  "request": {"httpMethod": "GET"},
  "exceptions": [{"errorClass": "RuntimeException", "message": "Failure", "stacktrace": [{"lineNumber": 7, "inProject": false}]}],
  "metaData": {"violet engine": {"zero": 0}, "unicorn orchard": {"nested.key": {"dial": "blue"}},
    "diagnostics": {"api_key": "fixture-only", "details": [{"Password": "fixture-only", "count": 2}]}}
}
JSON
  # The first page alone exceeds common per-argument size limits.
  jq -s '.[0].metaData["unicorn orchard"].large = ("x" * 300000)' \
    "$dir/latest-event.json" >"$dir/events-page-1.json"
  jq -s '.[1].id = "ev-3" | .[1].metaData["unicorn orchard"]["nested.key"].dial = "green"' \
    "$dir/camel-event.json" "$dir/camel-event.json" >"$dir/events-page-2.json"
  printf '%s\n' '{"errors":["stub-token"]}' >"$dir/token-error.json"

  write_comment_fixtures "$dir"
}

# One comment per page, so a case that pages twice can assert on the bodies it
# got back rather than only on a count.
write_comment_fixtures() {
  local dir="$1"

  cat >"$dir/comments-page-1.json" <<'JSON'
[{
  "id": "comment-1",
  "collaborator": {"name": "Alice", "email": "alice@example.com"},
  "message": "first comment",
  "created_at": "2026-01-01T00:00:00Z",
  "updated_at": null
}]
JSON

  cat >"$dir/comments-page-2.json" <<'JSON'
[
  {
    "id": "comment-2",
    "collaborator": {"name": "Bob", "email": "bob@example.com"},
    "message": "second comment",
    "created_at": "2026-01-02T00:00:00Z",
    "updated_at": null
  },
  {
    "id": "comment-3",
    "collaborator": {"name": "Bob", "email": "bob@example.com"},
    "message": "third comment",
    "created_at": "2026-01-03T00:00:00Z",
    "updated_at": null
  }
]
JSON
}

# What this loader does across more than one HTTP response -- following a
# `Link: rel="next"` header, stopping at the first project that matches, keeping
# a pruned event from aborting the document -- is invisible in the source of any
# single line, so the proof RUNS the script against the stubbed curl above. The
# precedent is `skills/github-issue-triage/scripts/assign-priorities.sh
# --self-test`.
self_test() {
  local script stub routes fixtures err_file
  local failures=0 checks=0
  script="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/$(basename "${BASH_SOURCE[0]}")"

  SELF_TEST_TMP="$(mktemp -d)"
  trap cleanup_self_test EXIT

  stub="$SELF_TEST_TMP/bin"
  routes="$SELF_TEST_TMP/routes"
  fixtures="$SELF_TEST_TMP/fixtures"
  err_file="$SELF_TEST_TMP/stderr"
  mkdir -p "$stub" "$fixtures"

  write_curl_stub "$stub"
  write_fixtures "$fixtures"

  local error_id='0123456789abcdef01234567'
  local dash_host=app.bugsnag.com
  local url="https://$dash_host/stub-org/stub-project/errors/$error_id"
  local projects_1="${API}/organizations/org-1/projects?per_page=100&sort=created_at&direction=asc"
  local projects_2="${API}/organizations/org-1/projects?per_page=100&page=2"
  local unrouted="${API}/organizations/org-1/projects?per_page=100&page=unrouted"
  local comments="${API}/projects/proj-1/errors/${error_id}/comments"
  local comments_1="${comments}?per_page=${BSNAG_PAGE_SIZE}"
  local comments_2="${comments}?per_page=${BSNAG_PAGE_SIZE}&page=2"
  local latest="${API}/projects/proj-1/errors/${error_id}/latest_event"
  local events="${API}/projects/proj-1/errors/${error_id}/events?full_reports=true&sort=timestamp&direction=desc"
  local events_1="${events}&per_page=100"
  local events_2="${events_1}&page=2"
  local page

  # Appends one route. The last line matching a URL is the one the stub serves.
  route() {
    printf '%s|%s|%s|%s|%s\n' "$1" "$2" "$fixtures/$3" "${4:-}" "${5:-}" >>"$routes"
  }

  # Routes every request the happy path makes, with the wanted project on the
  # second page of projects. A case appends the one route it is about.
  base_routes() {
    : >"$routes"
    route "${API}/user/organizations" 200 organizations.json
    route "$projects_1" 200 projects-page-1.json "$projects_2"
    route "$projects_2" 200 projects-page-2.json
    route "${API}/projects/proj-1/errors/${error_id}" 200 error.json
    route "$comments_1" 200 comments-page-1.json
    route "$latest" 200 latest-event.json
    route "${events}&per_page=20" 200 events-page-1.json
  }

  # Runs the real loader over the routes written so far and compares three
  # things: the exit code, a jq projection of the emitted document, and the
  # whole of stderr. An empty filter skips the JSON comparison. Stderr is
  # compared exactly to detect both missing and unexpected diagnostics.
  run_load() {
    local label="$1" expect_rc="$2" filter="$3" expect_json="$4" expect_err="$5"
    shift 5
    local out rc err actual

    set +e
    out="$(PATH="$stub:$PATH" BUGSNAG_TOKEN='stub-token' BSNAG_STUB_ROUTES="$routes" \
      "$script" "$url" "$@" 2>"$err_file")"
    rc=$?
    set -e
    err="$(cat "$err_file")"

    checks=$((checks + 1))

    if [[ "$out" == *stub-token* || "$err" == *stub-token* ]]; then
      echo "self-test FAIL: $label -> leaked the API token" >&2
      failures=$((failures + 1))
      return 0
    fi

    if [[ "$rc" -ne "$expect_rc" ]]; then
      echo "self-test FAIL: $label -> exit $rc (expected $expect_rc)" >&2
      echo "$err" >&2
      failures=$((failures + 1))
      return 0
    fi

    if [[ -n "$filter" ]]; then
      actual="$(printf '%s' "$out" | jq -c "$filter" 2>/dev/null || true)"
      if [[ "$actual" != "$expect_json" ]]; then
        echo "self-test FAIL: $label -> $filter was '$actual', expected '$expect_json'" >&2
        failures=$((failures + 1))
        return 0
      fi
    fi

    if [[ "$err" != "$expect_err" ]]; then
      echo "self-test FAIL: $label -> stderr was '$err', expected '$expect_err'" >&2
      failures=$((failures + 1))
    fi
  }

  # The document carries the error, the project resolved off the second page of
  # projects, and the comments.
  base_routes
  run_load 'loads the error, its project and its comments' 0 \
    '[.title, .project.slug, (.comments | length), .comments[0].body, .comments[0].id]' \
    '["RuntimeException","stub-project",1,"first comment","comment-1"]' ''

  base_routes
  run_load 'passes through arbitrary latest-event metadata and every exception' 0 \
    '[.latestEvent | .metaData, [.exceptions[] | [.errorClass, .message, .stacktrace[0].line]], .hostname, .featureFlags, .correlation, .session, .dashboardUrl]' \
    '[{"unicorn orchard":{"nested.key":{"dial":"blue"},"filtered":"[FILTERED]","list":[null,false]}},[["RuntimeException","Undefined index",42],["LogicException","Underlying cause",14]],"worker-1",[{"featureFlag":"new-menu"}],{"traceId":"trace-1"},"[REDACTED]","'"$url"'?event_id=ev-1"]' ''

  run_load 'normalizes known snake_case fields and retains false' 0 \
    '[.latestEvent | .app.releaseStage, .device.runtimeVersions, .request.httpMethod, .unhandled]' \
    '["production",{"php":"8.4"},"PUT",false]' ''

  route "$latest" 200 camel-event.json
  run_load 'normalizes camelCase fields without changing a different metadata tab' 0 \
    '[.latestEvent | .app.releaseStage, .device.runtimeVersions, .request.httpMethod, .metaData, .stacktrace[0].line]' \
    '["production",{"node":"24"},"GET",{"violet engine":{"zero":0},"unicorn orchard":{"nested.key":{"dial":"blue"}},"diagnostics":{"api_key":"[REDACTED]","details":[{"Password":"[REDACTED]","count":2}]}},7]' ''

  base_routes
  route "$events_1" 200 events-page-1.json "$events_2"
  route "$events_2" 200 events-page-2.json
  run_load 'redacts sensitive values before emitting reports or summaries' 0 \
    '[(tostring | contains("fixture-only")), .latestEvent.request.url, .latestEvent.stacktrace[0].locals.rows[0],
      (.eventsSummary.metaData[] | select(.path == ["diagnostics", "api_key"]) | .topValues[0].value)]' \
    '[false,"https://example.invalid/lists",{"Refresh-Token":"[REDACTED]","APP_KEY":"[REDACTED]","AWS_ACCESS_KEY_ID":"[REDACTED]","passwordHash":"[REDACTED]","apiKeyValue":"[REDACTED]","httpHeaders":"[REDACTED]","count":2},"[REDACTED]"]' '' --all-events
  run_load 'follows full-report pagination and preserves a large report' 0 \
    '[.events, [.eventReports[].id], (.eventReports[0].metaData["unicorn orchard"].large | length),
      [.eventReports[1] | .app.releaseStage, .device.runtimeVersions, .request.httpMethod], .eventsSummary.truncated]' \
    '[12,["ev-1","ev-2","ev-3"],300000,["production",{"node":"24"},"GET"],false]' '' --all-events
  run_load 'summarizes nested metadata and generic fields across events' 0 \
    '[.eventsSummary | .receivedAt, .counts.unhandled, .counts.releaseStage, .counts.context, .counts.errorClass,
      (.metaData[] | select(.path == ["unicorn orchard", "nested.key", "dial"])),
      (.metaData[] | select(.path == ["unicorn orchard", "large"]) | .topValues[0] | [.count,.truncated,(.value | length)]),
      (.metaData[] | select(.path == ["unicorn orchard", "list", 0]) | .eventsWithPath)]' \
    '[{"min":"2026-01-01T00:00:00Z","max":"2026-01-02T00:00:00Z"},[{"value":false,"count":1},{"value":true,"count":2}],[{"value":"production","count":3}],[{"value":"worker","count":3}],[{"value":"RuntimeException","count":3}],{"path":["unicorn orchard","nested.key","dial"],"eventsWithPath":3,"distinctValues":2,"topValues":[{"value":"blue","count":2,"truncated":false},{"value":"green","count":1,"truncated":false}]},[1,true,120],1]' '' --all-events

  base_routes
  route "${events}&per_page=2" 200 events-page-1.json "$events_2"
  route "$events_2" 200 events-page-2.json
  run_load 'discloses a limit reached inside the last page' 0 \
    '[(.eventReports | length), .eventsSummary.truncated]' '[2,true]' \
    "${PROG}: reached the event limit (2) — the result is truncated" --events 2

  base_routes
  route "${events}&per_page=1" 200 events-page-1.json "$unrouted"
  run_load 'discloses a limit reached before the next page' 0 \
    '[(.eventReports | length), .eventsSummary.truncated]' '[1,true]' \
    "${PROG}: reached the event limit (1) — the result is truncated" --events 1

  base_routes
  route "${events}&per_page=20" 200 events-page-1.json '' 7
  run_load 'retries a rate-limited event page' 0 \
    '[.eventReports[].id]' '["ev-1"]' ''
  checks=$((checks + 1))
  if [[ "$(cat "${routes}.slept" 2>/dev/null || true)" != 7 ]]; then
    echo 'self-test FAIL: the retry did not wait for Retry-After' >&2
    failures=$((failures + 1))
  fi

  base_routes
  route "$latest" 401 token-error.json
  run_load 'reports a failed latest-event fetch without copying the response body' 3 '' '' \
    "${PROG}: Bugsnag API returned HTTP 401 loading the latest event"

  # Project paging stops at the first page carrying the slug: the next link on
  # that page points at a URL no route answers, so paging past it exits 7.
  base_routes
  route "$projects_1" 200 projects-page-2.json "$unrouted"
  run_load 'stops paging projects at the first match' 0 \
    '.project.slug' '"stub-project"' ''

  # A pruned latest event degrades to null instead of aborting the whole load.
  base_routes
  route "${API}/projects/proj-1/errors/${error_id}/latest_event" 404 unauthorized.json
  run_load 'degrades a pruned latest event to null' 0 \
    '.latestEvent' 'null' ''

  # A failed comments request aborts. An empty comments list must never stand in
  # for a fetch that did not happen.
  base_routes
  route "$comments_1" 401 unauthorized.json
  run_load 'aborts when the comments request fails' 3 '' '' \
    "${PROG}: Bugsnag API returned HTTP 401 listing comments"

  # An organization the token cannot see is named, not silently resolved.
  base_routes
  route "${API}/user/organizations" 200 organizations-none.json
  run_load 'reports an unknown organization slug' 3 '' '' \
    "${PROG}: organization slug not found or not accessible: stub-org"

  # A project slug on no page is reported as not found, distinctly from a page
  # cap being hit.
  base_routes
  route "$projects_2" 200 projects-page-1.json
  run_load 'reports a project slug that is on no page' 3 '' '' \
    "${PROG}: project slug not found in organization: stub-project"

  # A failing projects page names the HTTP cause. Reporting "slug not found"
  # over a 500 would send the reader looking for a slug that is in fact there.
  base_routes
  route "$projects_1" 500 unauthorized.json
  run_load 'reports the HTTP cause when a projects page fails' 3 '' '' \
    "${PROG}: Bugsnag API returned HTTP 500 listing projects"

  # The comment publisher also calls the shared helper with two arguments.
  base_routes
  route "$comments" 200 comments-page-1.json "$comments_2"
  route "$comments_2" 200 comments-page-2.json
  checks=$((checks + 1))
  if ! (
    export PATH="$stub:$PATH" BSNAG_STUB_ROUTES="$routes"
    TOKEN='stub-token'
    bsnag_get_all_pages "$comments" 'reading the bound comment'
  ) | jq -e 'map(.id) == ["comment-1", "comment-2", "comment-3"]' >/dev/null; then
    echo 'self-test FAIL: the comment publisher lost its paged array' >&2
    failures=$((failures + 1))
  fi

  # The defect this loader shipped with: the comments were fetched in one
  # request, so a thread longer than one API page came back silently short.
  base_routes
  route "$comments_1" 200 comments-page-1.json "$comments_2"
  route "$comments_2" 200 comments-page-2.json
  run_load 'follows comment pagination to the last page' 0 \
    '[.comments[].body]' \
    '["first comment","second comment","third comment"]' ''

  # A thread longer than the page cap is named on stderr. Coming back short in
  # silence is exactly what the cap must not reintroduce.
  base_routes
  route "$comments_1" 200 comments-page-1.json "${comments}?per_page=${BSNAG_PAGE_SIZE}&page=2"
  for ((page = 2; page <= BSNAG_MAX_PAGES + 1; page++)); do
    route "${comments}?per_page=${BSNAG_PAGE_SIZE}&page=${page}" 200 comments-page-1.json \
      "${comments}?per_page=${BSNAG_PAGE_SIZE}&page=$((page + 1))"
  done
  run_load 'discloses a comment thread that hits the page cap' 0 \
    '(.comments | length)' '30' \
    "${PROG}: stopped after 30 pages (3000 items) while listing comments — the result is truncated"

  # The next page is the one destination the response picks, and every request
  # carries the token, so a link off the API host stops the walk instead of
  # following it.
  base_routes
  route "$comments_1" 200 comments-page-1.json 'https://evil.example.com/comments'
  run_load 'refuses a pagination link that leaves the API host' 0 \
    '[.comments[].body]' '["first comment"]' \
    "${PROG}: refused a pagination link outside ${API}, so the read stops here"

  if [[ "$failures" -gt 0 ]]; then
    echo "${PROG}: self-test failed ($failures of $checks checks)" >&2
    return 1
  fi

  echo "${PROG}: self-test passed ($checks checks)"
}

if [[ $# -eq 1 && "$1" == '--self-test' ]]; then
  bsnag_require_tools
  self_test || exit $?
  exit 0
fi

ref=''
event_limit=''
while [[ $# -gt 0 ]]; do
  case "$1" in
    --events)
      if [[ -n "$event_limit" || ! "${2:-}" =~ ^[1-9][0-9]{0,17}$ ]]; then
        usage
        exit 1
      fi
      event_limit="$2"
      shift
      ;;
    --all-events)
      if [[ -n "$event_limit" ]]; then
        usage
        exit 1
      fi
      event_limit=0
      ;;
    -*|'')
      usage
      exit 1
      ;;
    *)
      if [[ -n "$ref" ]]; then
        usage
        exit 1
      fi
      ref="$1"
      ;;
  esac
  shift
done
if [[ -z "$ref" ]]; then
  usage
  exit 1
fi
event_limit="${event_limit:-$DEFAULT_EVENT_LIMIT}"

bsnag_require_tools
bsnag_require_token

parsed="$(bsnag_parse_ref "$ref")" || exit 1
ORG_SLUG="$(printf '%s' "$parsed" | awk '{print $1}')"
PROJ_SLUG="$(printf '%s' "$parsed" | awk '{print $2}')"
ERROR_ID="$(printf '%s' "$parsed" | awk '{print $3}')"

# --- resolve org id + project id (slugs are not API keys) -------------------
ORGS_JSON="$(bsnag_get "${API}/user/organizations")"
ORG_ID="$(printf '%s' "$ORGS_JSON" | jq -r --arg s "$ORG_SLUG" 'map(select(.slug == $s)) | .[0].id // empty')"
if [[ -z "$ORG_ID" ]]; then
  echo "${PROG}: organization slug not found or not accessible: $ORG_SLUG" >&2
  exit 3
fi
PROJ_JSON="$(bsnag_resolve_project_json "$ORG_ID" "$PROJ_SLUG")"
PROJ_ID="$(printf '%s' "$PROJ_JSON" | jq -r '.id')"

# Keep API data and page files private. Remove them when the loader exits.
load_tmp="$(mktemp -d)"
trap 'rm -rf -- "$load_tmp"' EXIT

error_api_url="${API}/projects/${PROJ_ID}/errors/${ERROR_ID}"
bsnag_get_page "$error_api_url" "$load_tmp/headers" "$load_tmp/error.json" 'loading the error'
bsnag_get_all_pages \
  "${API}/projects/${PROJ_ID}/errors/${ERROR_ID}/comments?per_page=${BSNAG_PAGE_SIZE}" \
  'listing comments' >"$load_tmp/comments.json"
bsnag_get_page "${error_api_url}/latest_event" "$load_tmp/headers" "$load_tmp/latest.json" \
  'loading the latest event' true

event_page_size="$BSNAG_PAGE_SIZE"
if [[ "$event_limit" -gt 0 && "$event_limit" -lt "$event_page_size" ]]; then
  event_page_size="$event_limit"
fi
bsnag_get_all_pages \
  "${error_api_url}/events?full_reports=true&sort=timestamp&direction=desc&per_page=${event_page_size}" \
  'listing events' "$event_limit" 0 "$load_tmp/truncated.json" >"$load_tmp/events.json"

DASH_URL="https://app.bugsnag.com/${ORG_SLUG}/${PROJ_SLUG}/errors/${ERROR_ID}"

# --- assemble stable JSON ---------------------------------------------------
jq -n \
  --arg dashUrl "$DASH_URL" \
  --arg orgSlug "$ORG_SLUG" \
  --arg orgId "$ORG_ID" \
  --argjson org "$ORGS_JSON" \
  --argjson project "$PROJ_JSON" \
  --slurpfile error "$load_tmp/error.json" \
  --slurpfile comments "$load_tmp/comments.json" \
  --slurpfile latest "$load_tmp/latest.json" \
  --slurpfile events "$load_tmp/events.json" \
  --slurpfile truncated "$load_tmp/truncated.json" \
  --argjson metadataDepth "$METADATA_DEPTH" \
  --argjson valueLength "$SUMMARY_VALUE_LENGTH" \
  --argjson topValues "$SUMMARY_TOP_VALUES" '
def map_comments:
  [ (. // [])[] | {
      id:        (.id // null),
      author:    (.collaborator.name // null),
      email:     (.collaborator.email // null),
      body:      (.message // ""),
      createdAt: (.created_at // null),
      updatedAt: (.updated_at // null)
  } ];

def map_linked:
  [ (. // [])[] | {
      type:   (.type // null),
      number: (.number // null),
      url:    (.url // null)
  } ];

def map_frame:
  . + {
    line: (.line // .lineNumber // .line_number),
    inProject: (if has("inProject") then .inProject else .in_project // false end)
  };

def map_exception:
  . + {errorClass: (.errorClass // .error_class), stacktrace: [(.stacktrace // [])[] | map_frame]};

def normalized_event_key: ascii_downcase | gsub("[^a-z0-9]"; "");

def sensitive_event_key:
  normalized_event_key
  | test("token|pass(word|wd|phrase)|secret|credential|authorization|cookie|session(id|key)|apikey|privatekey|signingkey|accesskey|accountkey|appkey|clientkey|masterkey|encryptionkey|databaseurl")
    or test("headers?$|^(auth|session|env|environment|environmentvariables|dsn)$");

def redact_event:
  walk(if type == "object" then
    with_entries(
      if (.key | sensitive_event_key)
        then .value = "[REDACTED]"
        elif (.key | normalized_event_key) == "request" and (.value | type) == "object" then
          .value |= (
            with_entries(select(.key | normalized_event_key
              | test("^(body|rawbody|data|payload|postdata|query|querystring|params|parameters|form|formdata)$") | not))
            | with_entries(if (.key | ascii_downcase | test("^(url|uri)$")) and (.value | type) == "string"
                then .value |= (split("?")[0] | split("#")[0] | sub("^(?<scheme>[a-zA-Z][a-zA-Z0-9+.-]*:)?//[^/]*@"; (.scheme // "") + "//"))
                else . end))
        else . end)
    else . end);

def map_event:
  if . == null then null else
    redact_event
    | [(.exceptions // [])[] | map_exception] as $exceptions
    | . + {
        receivedAt: (.receivedAt // .received_at),
        errorClass: (.errorClass // .error_class // $exceptions[0].errorClass),
        message: (.message // $exceptions[0].message),
        featureFlags: (.featureFlags // .feature_flags),
        dashboardUrl: (.dashboardUrl // .dashboard_url //
          (if (.url // "" | startswith("https://app.bugsnag.com/")) then .url
           elif .id != null then $dashUrl + "?event_id=" + (.id | tostring | @uri)
           else null end)),
        app: (.app + {releaseStage: (.app.releaseStage // .app.release_stage // .releaseStage // .release_stage)}),
        device: (.device + {
          osName: (.device.osName // .device.os_name),
          osVersion: (.device.osVersion // .device.os_version),
          runtimeVersions: (.device.runtimeVersions // .device.runtime_versions)
        }),
        request: (.request + {
          httpMethod: (.request.httpMethod // .request.http_method),
          clientIp: (.request.clientIp // .request.client_ip)
        }),
        exceptions: $exceptions,
        stacktrace: ($exceptions[0].stacktrace // [])
      }
  end;

def display_value:
  (if type == "string" then . else tojson end) as $text
  | if ($text | length) > $valueLength
    then {value: ($text[:$valueLength - 1] + "…"), truncated: true}
    else {value: ., truncated: false}
    end;

def counts:
  group_by(.) | map({value: .[0], count: length});

# Each report contributes at most one observation to a path. Array indexes
# stay numeric, and keys with dots do not collide with nested keys.
def metadata_values($path):
  {path: $path, value: .},
  (if ($path | length) < $metadataDepth and (type == "object" or type == "array")
   then to_entries[] | .key as $key | .value | metadata_values($path + [$key])
   else empty end);

def summarize($truncated):
  . as $reports
  | (map(.receivedAt | strings) | sort_by(rtrimstr("Z"))) as $times
  | {
      eventCount: length,
      truncated: $truncated,
      receivedAt: {min: $times[0], max: $times[-1]},
      counts: {
        releaseStage: (map(.app.releaseStage) | counts),
        unhandled: (map(.unhandled) | counts),
        context: (map(.context) | counts),
        errorClass: (map(.errorClass) | counts)
      },
      metaData: (
        [$reports[].metaData | objects | to_entries[] | .key as $tab | .value | metadata_values([$tab])]
        | group_by(.path)
        | map(.[0].path as $path | length as $total | (map(.value) | counts) as $values | {
            path: $path,
            eventsWithPath: $total,
            distinctValues: ($values | length),
            topValues: ($values | sort_by(-.count) | .[:$topValues]
              | map(.count as $count | .value | display_value + {count: $count}
                | {value, count, truncated}))
          })
      )
    };

$error[0] as $e
| $comments[0] as $comments
| ($events[0] | map(map_event)) as $reports
| {
    kind: "bugsnag-error",
    id: ($e.id // null),
    url: $dashUrl,
    apiUrl: ($e.url // null),
    organization: {
      id: $orgId,
      slug: $orgSlug,
      name: ($org | map(select(.slug == $orgSlug)) | .[0].name // null)
    },
    project: {
      id: ($project.id // null),
      slug: ($project.slug // null),
      name: ($project.name // null),
      type: ($project.type // null),
      language: ($project.language // null)
    },
    title: ($e.error_class // null),
    errorClass: ($e.error_class // null),
    message: ($e.message // ""),
    context: ($e.context // null),
    status: ($e.status // null),
    severity: ($e.severity // null),
    events: ($e.events // 0),
    users: ($e.users // 0),
    firstSeen: ($e.first_seen // null),
    lastSeen: ($e.last_seen // null),
    createdAt: ($e.first_seen // null),
    assignedCollaboratorId: ($e.assigned_collaborator_id // null),
    assignedTeamId: ($e.assigned_team_id // null),
    releaseStages: ($e.release_stages // []),
    linkedIssues: ($e.linked_issues | map_linked),
    commentCount: ($e.comment_count // ($comments | length)),
    comments: ($comments | map_comments),
    groupingFields: {
      errorClass: ($e.grouping_fields.errorClass // null),
      file: ($e.grouping_fields.file // null)
    },
    latestEvent: ($latest[0] | map_event),
    eventReports: $reports,
    eventsSummary: ($reports | summarize($truncated[0]))
  }
'
