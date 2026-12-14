#!/usr/bin/env bash
# upsert-comment.sh — GitHub issue / PR comment publisher used by CR-track
# skills. Without `--create`, each invocation looks for a comment already
# carrying this actor's hidden marker on the target and PATCHes the newest
# match; only when no match exists does it POST a new one. Such a namespace
# keeps one comment per actor + namespace instead of a growing chain. With
# `--create`, every invocation POSTs a new comment: every code-review report
# is published that way, so each review run adds its own comment.
#
# This reverses the append-only behaviour a previous explicit request
# introduced (see CHANGELOG). The lookup-and-PATCH branch is restored on a
# newer explicit request from the same owner; the older CHANGELOG entry stays
# as history.
#
# Usage:
#   upsert-comment.sh [--create | --comment-id <ID>] <NUMBER|URL> <BODY_FILE> [<MARKER_KEY>]
#   <body-producer> | upsert-comment.sh [--create | --comment-id <ID>] <NUMBER|URL> - [<MARKER_KEY>]
#
# Inputs:
#   --comment-id <ID>
#               Optional. PATCH exactly that comment instead of the newest one of this actor and
#               namespace. The comment must be authored by this actor, sit on the target, and carry
#               this actor's marker of the namespace; otherwise nothing is written and the script exits 3.
#               `skills/merge-review-comments` uses it to put merged text into the comment that has a
#               reply. It never combines with `--create` or with the `agent-note` namespace.
#   --create    Optional. Always POST a new comment in the given namespace and
#               never look up or PATCH an existing one, so nothing is carried
#               over from an earlier comment. Every code-review report publish
#               passes it (the PR comment, the `pr-summary` tracker comment, and
#               the linked-issue mirror). Unlike `agent-note`, the marker
#               namespace stays unchanged, so every marker-based check reads
#               the newest comment, and a later run without the flag updates
#               the newest comment as usual.
#   NUMBER|URL  Bare GitHub issue / PR number (resolved against the current
#               git remote) or a full github.com URL containing /issues/<N> or
#               /pull/<N>. The optional `www.` host prefix is tolerated.
#   BODY_FILE   Path to a file holding the comment body, or `-` to read from
#               stdin. The body must already be in the target tracker markup
#               (GitHub Markdown).
#   MARKER_KEY  Optional. Marker namespace, defaults to `cr-comment`. Other
#               namespaces this package writes: `merge-readiness`,
#               `test-report`, `mysql-report`, `analysis-plan`, `pr-body-overflow`
#               (upserted, same as `cr-comment`),
#               and `agent-note` — the one namespace that
#               is create-only (see step 3 below). A project skill may pass its own
#               namespace; `@rules/code-review/general.md` *Authorship trust*
#               reads every `<namespace>:actor=` marker as agent output.
#
# Behavior:
#   1. Detect the actor login via `gh api user --jq .login`.
#   2. Append a hidden marker `<!-- <MARKER_KEY>:actor=<login> -->` to the body
#      (only when the body does not already carry the marker).
#   3. `agent-note` skips this step entirely and always POSTs (see below). Every
#      other namespace lists the target's comments and picks the newest one
#      this actor authored whose body carries that marker. The author filter is
#      load-bearing: a marker is visible text anyone can copy into their own
#      comment, so a lookup matching on the marker alone could PATCH a
#      stranger's comment.
#   4. Carry every line the operator added to the matched comment into the new
#      body verbatim (`skills/_shared/carry-operator-lines.php`). The operator
#      posts under the same account, so a line counts as the operator's when the
#      previous version's hidden `<!-- <MARKER_KEY>:lines=... -->` fingerprint of
#      agent-written lines does not know it. Every published body records that
#      fingerprint. `agent-note` is never rewritten, so it skips this step.
#   5. When a match exists, PATCH it via
#      `gh api repos/<nwo>/issues/comments/<id>`; otherwise POST a new comment
#      via `gh api repos/<nwo>/issues/<N>/comments`.
#
# One result is one comment, for every namespace except `agent-note` and every
# call with `--create`. A failing
# lookup publishes nothing and exits 3: without it, a POST could duplicate the
# comment this actor already owns, and a rerun once the API answers again
# updates that comment in place. `agent-note` is the deliberate exception:
# every call POSTs a fresh comment, by design — never a lookup, never a PATCH.
# It is for a separate agent comment (a runbook, a note) that must never be
# picked up and overwritten by a later `cr-comment` / `merge-readiness` publish.
#
# The marker stays at the bottom of the comment so it survives manual edits
# at the top. It is rendered by GitHub as an invisible HTML comment, and it is
# what the lookup in step 3 matches on, together with the comment's author.
#
# Output:
#   The published comment URL on stdout. `action=updated id=<id>` (an existing
#   comment was PATCHed) or `action=created id=<id>` (a new one was POSTed) on
#   stderr, for the calling skill to log in its summary line. On an update,
#   stderr also carries `carried_lines=<n>` and one `carried: <line>` per carried
#   operator line; the calling skill states every carried line in its report.
#
# Audit trail:
#   The write appends its own line to the run's `.audit` file at the moment it
#   happens, through `commands/_shared/audit-trail.sh record`: an `external-write`
#   line with the comment URL, or a `note` line for a failed attempt, both with
#   the acting role and the real exit status of the write request. The ledger
#   comes from AUDIT_TRAIL_FILE and AUDIT_TRAIL_ROLE. A missing ledger prints a
#   hint on stderr and never changes the output or the exit code of this script.
#
# Exit codes:
#   1  usage / argument error
#   2  missing required tool (gh, jq)
#   3  GitHub API call failed
set -euo pipefail

PROG="upsert-comment.sh"

usage() {
  cat >&2 <<'EOF'
Usage: upsert-comment.sh [--create | --comment-id <ID>] <NUMBER|URL> <BODY_FILE|-> [<MARKER_KEY>]

  --merge-decision-count N  validate N open decisions in a merge-readiness comment
  --merge-decision-language en|cs  select the decision template (default: en, requires --merge-decision-count)
  --report-head SHA  stamp the verified revision on a review-only tracker report
  --question-recipient LOGIN  verify an inline question names this confirmed recipient
  --documentation-link URL  verify an inline documentation answer uses this approved HTTPS URL
  --create    always POST a new comment; never look up or PATCH an existing one
  --comment-id <ID>
              PATCH exactly this comment of this actor and namespace; never POST
  NUMBER      bare GitHub issue or PR number (resolved against current git remote)
  URL         any github.com URL containing /issues/<N> or /pull/<N>
  BODY_FILE   path to a file containing the comment body, or `-` for stdin
  MARKER_KEY  optional marker namespace (default: cr-comment, the only
              namespace this package publishes into — one comment per
              review run, per destination).
EOF
}

CREATE_ONLY=0
REPORT_HEAD=""
QUESTION_RECIPIENTS=()
DOCUMENTATION_LINKS=()
TARGET_COMMENT_ID=""
MERGE_DECISION_COUNT=""
MERGE_DECISION_LANGUAGE=""
while [[ "${1:-}" == --* ]]; do
  case "$1" in
    --merge-decision-count)
      [[ $# -ge 2 && -z "$MERGE_DECISION_COUNT" && "$2" =~ ^(0|[1-9][0-9]{0,8})$ ]] || { usage; exit 1; }
      MERGE_DECISION_COUNT="$2"; shift 2 ;;
    --merge-decision-language)
      [[ $# -ge 2 && -z "$MERGE_DECISION_LANGUAGE" && "$2" =~ ^(en|cs)$ ]] || { usage; exit 1; }
      MERGE_DECISION_LANGUAGE="$2"; shift 2 ;;
    --report-head)
      [[ $# -ge 2 && -z "$REPORT_HEAD" && "$2" =~ ^([a-f0-9]{40}|[a-f0-9]{64})$ ]] || { usage; exit 1; }
      REPORT_HEAD="$2"; shift 2 ;;
    --question-recipient)
      [[ $# -ge 2 && "$2" =~ ^[A-Za-z0-9][A-Za-z0-9-]*$ ]] || { usage; exit 1; }
      QUESTION_RECIPIENTS+=("$2"); shift 2 ;;
    --documentation-link)
      [[ $# -ge 2 && "$2" =~ ^https://[^[:space:]]+$ ]] || { usage; exit 1; }
      DOCUMENTATION_LINKS+=("$2"); shift 2 ;;
    --create)
      CREATE_ONLY=1
      shift
      ;;
    --comment-id)
      if [[ $# -lt 2 || ! "$2" =~ ^[1-9][0-9]*$ ]]; then
        usage
        exit 1
      fi
      TARGET_COMMENT_ID="$2"
      shift 2
      ;;
    *)
      usage
      exit 1
      ;;
  esac
done
if [[ "$CREATE_ONLY" -eq 1 && -n "$TARGET_COMMENT_ID" ]]; then
  usage
  exit 1
fi

if [[ $# -lt 2 || $# -gt 3 || -z "${1:-}" || -z "${2:-}" ]]; then
  usage
  exit 1
fi

INPUT="$1"
BODY_SRC="$2"
MARKER_KEY="${3:-cr-comment}"
if [[ -n "$MERGE_DECISION_COUNT" && "$MARKER_KEY" != merge-readiness ]]; then
  usage; exit 1
fi
if [[ -n "$MERGE_DECISION_LANGUAGE" && -z "$MERGE_DECISION_COUNT" ]]; then
  usage; exit 1
fi
if [[ -n "$REPORT_HEAD" && ( "$MARKER_KEY" != cr-comment || ( "$CREATE_ONLY" == 0 && -z "$TARGET_COMMENT_ID" ) ) ]]; then
  usage; exit 1
fi

if [[ ! "$MARKER_KEY" =~ ^[a-z][a-z0-9-]*$ ]]; then
  echo "upsert-comment.sh: MARKER_KEY must match [a-z][a-z0-9-]* — got: $MARKER_KEY" >&2
  exit 1
fi

if [[ -n "$TARGET_COMMENT_ID" && "$MARKER_KEY" == "agent-note" ]]; then
  echo "upsert-comment.sh: --comment-id never combines with the create-only agent-note namespace" >&2
  exit 1
fi

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=../../_shared/resolve-command-helper.sh
source "$SCRIPT_DIR/../../_shared/resolve-command-helper.sh"
AUDIT_TRAIL="$(resolve_command_helper audit-trail.sh)" || {
  echo 'upsert-comment.sh: command-owned audit helper is not installed' >&2
  exit 3
}

for bin in gh jq php; do
  if ! command -v "$bin" >/dev/null 2>&1; then
    echo "upsert-comment.sh: required tool not found: $bin" >&2
    exit 2
  fi
done

# shellcheck source=../../_shared/github-target.sh
source "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/../../_shared/github-target.sh"

github_target_resolve "$INPUT" 'issues|pull' || exit 1

if [[ "$BODY_SRC" == "-" ]]; then
  BODY="$(cat)"
else
  if [[ ! -r "$BODY_SRC" ]]; then
    echo "upsert-comment.sh: cannot read body file: $BODY_SRC" >&2
    exit 1
  fi
  BODY="$(cat "$BODY_SRC")"
fi

if [[ -z "$BODY" ]]; then
  echo "upsert-comment.sh: refusing to publish an empty comment" >&2
  exit 1
fi

for recipient in "${QUESTION_RECIPIENTS[@]-}"; do
  [[ -n "$recipient" ]] || continue
  if ! grep -Eq "(^|[^A-Za-z0-9-])@${recipient}([^A-Za-z0-9-]|$)" <<<"$BODY"; then
    echo "upsert-comment.sh: inline question does not name confirmed recipient @${recipient}" >&2
    exit 3
  fi
done
for link in "${DOCUMENTATION_LINKS[@]-}"; do
  [[ -n "$link" ]] || continue
  if ! grep -Fq "$link" <<<"$BODY"; then
    echo "upsert-comment.sh: approved documentation link is absent from the report: ${link}" >&2
    exit 3
  fi
done

# An allowed recipient or link elsewhere in the report cannot authorize a
# different question. Check the actual inline question and documentation lines
# before the authenticated write. Carried report prose may contain ordinary
# mentions and links, so only the template's question and documentation forms
# participate in this binding.
while IFS= read -r line; do
  if [[ "$line" == *"?"* ]]; then
    question_mentions=0
    while IFS= read -r mention; do
      recipient="${mention#@}"
      [[ -n "$recipient" ]] || continue
      question_mentions=$((question_mentions + 1))
      confirmed=0
      for expected in "${QUESTION_RECIPIENTS[@]-}"; do
        [[ "$recipient" == "$expected" ]] && confirmed=1
      done
      if [[ "$confirmed" -ne 1 ]]; then
        echo "upsert-comment.sh: inline question names an unconfirmed recipient @${recipient}" >&2
        exit 3
      fi
    done < <(grep -oE '@[A-Za-z0-9][A-Za-z0-9-]*' <<<"$line" || true)
    if [[ "$question_mentions" -eq 0 && "${#QUESTION_RECIPIENTS[@]}" -gt 0 ]]; then
      echo 'upsert-comment.sh: inline question does not name a confirmed recipient' >&2
      exit 3
    fi
  fi

  if [[ "$line" == *"What the documentation says:"* || "$line" == *"Co říká dokumentace:"* ]]; then
    while IFS= read -r cited; do
      approved=0
      for expected in "${DOCUMENTATION_LINKS[@]-}"; do
        [[ "$cited" == "$expected" ]] && approved=1
      done
      if [[ "$approved" -ne 1 ]]; then
        echo "upsert-comment.sh: inline question cites an unapproved documentation link ${cited}" >&2
        exit 3
      fi
    done < <(grep -oE 'https://[^[:space:]]+' <<<"$line" | sed -E 's/[).,\]]$//' || true)
  fi
done <<<"$BODY"

# Resolve the current GitHub actor through `gh api user`. Earlier revisions
# discarded both stderr and the exit code, which collapsed every failure mode
# (expired token, rate limit, network blip) into the same misleading
# "is gh authenticated?" message. Capture stderr to surface the actual cause
# and retry up to three times so a single transient API hiccup does not abort
# the whole CR comment publish — see issue #519.
LOOKUP_STDERR="$(mktemp)"
NEW_BODY_FILE="$(mktemp)"
PREVIOUS_BODY_FILE="$(mktemp)"
trap 'rm -f "$LOOKUP_STDERR" "$NEW_BODY_FILE" "$PREVIOUS_BODY_FILE"' EXIT
github_actor_resolve "" || exit 3

MARKER="<!-- ${MARKER_KEY}:actor=${ACTOR} -->"

# Look for a comment this actor already published under the same marker. A
# failed lookup publishes nothing: a POST without it could duplicate the
# comment this actor already owns. `--paginate` emits one JSON array per page,
# so `jq -s 'add // []'` flattens them into a single array before the marker
# match runs. `agent-note` is the one namespace this skips entirely — it is
# create-only, so an existing agent-note comment (a runbook, a note the
# operator asked an agent to leave as its own comment) is never picked up or
# overwritten. `--create` skips it for the same reason, in any namespace.
EXISTING_ID=""
if [[ "$MARKER_KEY" != "agent-note" && "$CREATE_ONLY" -eq 0 ]]; then
  ALL_COMMENTS=""
  if [[ -n "$TARGET_COMMENT_ID" ]]; then
    # One named comment: it must be this actor's own, on this target, and carry this actor's marker.
    TARGET_COMMENT=""
    if ! TARGET_COMMENT="$(gh api "repos/${NWO}/issues/comments/${TARGET_COMMENT_ID}" 2>"$LOOKUP_STDERR")"; then
      echo "upsert-comment.sh: comment ${TARGET_COMMENT_ID} could not be read on ${NWO}#${NUMBER}, nothing was published: $(cat "$LOOKUP_STDERR")" >&2
      exit 3
    fi
    if ! printf '%s' "$TARGET_COMMENT" | jq -e --arg actor "$ACTOR" --arg marker "$MARKER" \
      --arg issueUrl "$(printf '%s' "https://api.github.com/repos/${NWO}/issues/${NUMBER}" | tr '[:upper:]' '[:lower:]')" \
      '(.user.login // "") == $actor
        and ((.issue_url // "") | ascii_downcase) == $issueUrl
        and ((.body // "") | contains($marker))' >/dev/null 2>&1; then
      echo "upsert-comment.sh: comment ${TARGET_COMMENT_ID} is not this actor's ${MARKER_KEY} comment on ${NWO}#${NUMBER}, nothing was published" >&2
      exit 3
    fi
    ALL_COMMENTS="[${TARGET_COMMENT}]"
  elif ! ALL_COMMENTS="$(gh api "repos/${NWO}/issues/${NUMBER}/comments" --paginate 2>"$LOOKUP_STDERR")"; then
    echo "upsert-comment.sh: comment lookup failed on ${NWO}#${NUMBER}, nothing was published: $(cat "$LOOKUP_STDERR")" >&2
    echo "upsert-comment.sh: a POST without the lookup could duplicate a comment this actor already owns; rerun once the API answers" >&2
    exit 3
  fi

  if [[ -n "$TARGET_COMMENT_ID" ]]; then
    EXISTING_ID="$TARGET_COMMENT_ID"
  elif [[ -n "$ALL_COMMENTS" ]]; then
    EXISTING_ID="$(printf '%s' "$ALL_COMMENTS" \
      | jq -s 'add // []' \
      | jq -r --arg marker "$MARKER" --arg actor "$ACTOR" \
          '[.[] | select((.user.login // "") == $actor) | select(.body // "" | contains($marker))] | sort_by(.created_at) | last | .id // empty' \
          2>/dev/null || true)"
  fi
fi

if [[ "$MARKER_KEY" != "agent-note" ]]; then
  CARRY_ARGS=(markdown "$MARKER_KEY" "$NEW_BODY_FILE")
  if [[ "$EXISTING_ID" =~ ^[0-9]+$ ]]; then
    printf '%s' "$ALL_COMMENTS" \
      | jq -s 'add // []' \
      | jq -r --argjson id "$EXISTING_ID" '.[] | select(.id == $id) | .body // ""' > "$PREVIOUS_BODY_FILE"
    if [[ -n "$REPORT_HEAD" ]]; then
      if ! grep -Eq '^<!-- cr-report-head:[a-f0-9]+ -->$|^\*\*Reviewed revision:\*\* [a-f0-9]+$' "$PREVIOUS_BODY_FILE"; then
        echo 'upsert-comment.sh: existing report has no verified revision; no edit' >&2
        exit 3
      fi
      sed -E '/^<!-- cr-report-head:[a-f0-9]+ -->$/d' "$PREVIOUS_BODY_FILE" > "$NEW_BODY_FILE"
      cat "$NEW_BODY_FILE" > "$PREVIOUS_BODY_FILE"
    fi
    CARRY_ARGS+=("$PREVIOUS_BODY_FILE")
  fi
  printf '%s' "$BODY" > "$NEW_BODY_FILE"
  if ! BODY="$(php "$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/../../_shared/carry-operator-lines.php" "${CARRY_ARGS[@]}")"; then
    echo "upsert-comment.sh: carrying the operator lines failed on ${NWO}#${NUMBER}, nothing was published" >&2
    exit 3
  fi
fi

if [[ -n "$REPORT_HEAD" ]]; then
  if grep -Fq 'cr-report-head:' <<<"$BODY"; then
    echo 'upsert-comment.sh: use --report-head to bind the revision' >&2
    exit 3
  fi
  BODY="${BODY}

<!-- cr-report-head:${REPORT_HEAD} -->"
fi

if ! grep -Fq "$MARKER" <<<"$BODY"; then
  BODY="${BODY}

${MARKER}"
fi

if [[ -n "$MERGE_DECISION_COUNT" ]]; then
  # shellcheck source=../../_shared/cr-header.sh
  source "$SCRIPT_DIR/../../_shared/cr-header.sh"
  template="$SCRIPT_DIR/../../verify-merge-readiness/templates/decisions-before-merge"
  if [[ "$MERGE_DECISION_LANGUAGE" == cs ]]; then
    template="${template}.cs"
  fi
  section="$(sed -n '1p' "${template}.md")" || exit 3
  options="$(awk '/^(Options|Možnosti): / { print }' "${template}.md")" || exit 3
  validation_status=0
  cr_header_fence_reset
  while IFS= read -r line; do
    if ! cr_header_fence_step "$line"; then printf '%s\n' "$line"; fi
  done <<<"$BODY" | awk -v section="$section" -v options="$options" -v expected="$MERGE_DECISION_COUNT" -v language="$MERGE_DECISION_LANGUAGE" '
    function finish_decision() {
      if (in_decision && option_rows != 1) invalid = 1
      in_decision = option_rows = 0
    }
    function finish_answered() {
      if (in_answered && !answer_rows) invalid_czech = 1
      in_answered = answer_rows = 0
    }
    language == "cs" && /^[[:blank:]]*#+[[:blank:]]+(\*\*)?Přehled([[:space:]*#]|$)/ { invalid_czech = 1 }
    /^## / {
      finish_decision()
      finish_answered()
      in_section = ($0 == section)
      in_changes = ($0 == "## Co se změnilo")
      sections += in_section
      next
    }
    /^### / {
      finish_answered()
      if (language == "cs" && /^### Už rozhodnuto([[:space:]]|$)/) {
        in_answered = 1
        if (!in_section || ++answered_sections != 1) invalid_czech = 1
      }
      if (!in_section) next
      finish_decision()
      in_decision = ($0 ~ /^### [1-9][0-9]*[.] /)
      decisions += in_decision
      if (in_decision && $2 != (decisions ".")) invalid = 1
      next
    }
    /^[[:space:]]*(\*\*)?(Options|Možnosti)(\*\*)?:/ {
      if (!in_decision || $0 != options) invalid = 1
      option_rows++
    }
    language == "cs" && in_changes && /^\*\*Příčina:\*\*/ {
      causes++
      if ($0 !~ /^\*\*Příčina:\*\*[[:blank:]]+[^[:space:]<]/) invalid_czech = 1
    }
    in_answered && /^[-*] .+ — ([ABC]|\*\*[ABC]\*\*) — .+ — .*https:\/\/github[.]com\/[^[:space:]]+#(issuecomment-|discussion_r|pullrequestreview-)[0-9]+/ { answer_rows++ }
    END {
      finish_decision()
      finish_answered()
      if (invalid || options == "" || sections != 1 || decisions != expected) exit 1
      if (language == "cs" && (invalid_czech || causes != 1)) exit 4
    }
  ' || validation_status=$?
  case "$validation_status" in
    0) ;;
    4) echo 'upsert-comment.sh: Czech report needs one visible Příčina, no Přehled heading, and an Už rozhodnuto subsection only with a linked answer' >&2; exit 3 ;;
    *) echo 'upsert-comment.sh: each merge decision must use the template A/B/C options and the decision count must match' >&2; exit 3 ;;
  esac
fi

# `gh api` body payloads are built via jq and fed through `--input -` so the
# body stays a string regardless of its content (a body that happens to be
# `true` or an integer would otherwise be coerced by `-F` type inference).
# The status of the write request is kept for the audit line: the script's own
# exit code stays 3 for any failed write.
WRITE_RC=0
if [[ "$EXISTING_ID" =~ ^[0-9]+$ ]]; then
  ACTION="updated"
  RESPONSE="$(jq -n --arg body "$BODY" '{body:$body}' | gh api \
    "repos/${NWO}/issues/comments/${EXISTING_ID}" \
    -X PATCH \
    --input -)" || WRITE_RC=$?
else
  ACTION="created"
  RESPONSE="$(jq -n --arg body "$BODY" '{body:$body}' | gh api \
    "repos/${NWO}/issues/${NUMBER}/comments" \
    -X POST \
    --input -)" || WRITE_RC=$?
fi

# A failed request is not always an empty response: `gh api` prints the API's own
# error JSON on stdout, so emptiness alone would let a 403 or a 422 report
# `action=updated id=null` and exit 0. The published URL is the evidence the
# write landed, so it is what the success check reads.
NEW_URL="$(printf '%s' "$RESPONSE" | jq -r '.html_url // empty' 2>/dev/null || true)"
if [[ -z "$NEW_URL" ]]; then
  [[ "$WRITE_RC" -ne 0 ]] || WRITE_RC=1
  bash "$AUDIT_TRAIL" record --target "comment ${ACTION} on ${NWO}#${NUMBER}" --status "$WRITE_RC" || true
  echo "upsert-comment.sh: ${ACTION} request failed on ${NWO}#${NUMBER}: $(printf '%s' "$RESPONSE" | jq -r '.message // "unknown error"' 2>/dev/null || echo 'unknown error')" >&2
  exit 3
fi
NEW_ID="$(printf '%s' "$RESPONSE" | jq -r '.id')"
bash "$AUDIT_TRAIL" record --target "$NEW_URL" --status 0 --detail "$ACTION" || true
printf '%s\n' "$NEW_URL"
echo "action=${ACTION} id=${NEW_ID}" >&2
