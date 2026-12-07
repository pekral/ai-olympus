#!/usr/bin/env bash
# transition-to-waiting-for-author.sh — return one open JIRA issue to a verified waiting state.
# The target is supplied only after the caller read the issue's current available transitions.
set -euo pipefail

usage() {
  cat >&2 <<'EOF'
Usage: transition-to-waiting-for-author.sh <KEY|URL> <STATUS>
EOF
}

[[ $# -eq 2 && -n "${1:-}" && -n "${2:-}" ]] || { usage; exit 1; }
for bin in acli jq; do command -v "$bin" >/dev/null 2>&1 || exit 2; done

INPUT="$1"
TARGET="$2"
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=../../_shared/resolve-command-helper.sh
source "$SCRIPT_DIR/../../_shared/resolve-command-helper.sh" || exit 3
AUDIT_TRAIL="$(resolve_command_helper audit-trail.sh)" || exit 3
# shellcheck source=jira-write-guards.sh
source "$SCRIPT_DIR/jira-write-guards.sh"

KEY="$(jira_extract_key "$INPUT")"
[[ -n "$KEY" ]] || { usage; exit 1; }
LOWER_TARGET="$(printf '%s' "$TARGET" | tr '[:upper:]' '[:lower:]')"
if [[ "$LOWER_TARGET" == *done* || "$LOWER_TARGET" == *closed* || "$LOWER_TARGET" == *resolved* || "$LOWER_TARGET" == *deployed* || "$LOWER_TARGET" == *released* || "$LOWER_TARGET" == *cancel* || "$LOWER_TARGET" == *merged* || "$LOWER_TARGET" == *hotovo* || "$LOWER_TARGET" == *nasazeno* ]]; then
  echo "transition-to-waiting-for-author.sh: refused — '$TARGET' is a terminal status." >&2
  exit 1
fi
case "$LOWER_TARGET" in
  'waiting for feedback' | 'waiting for author' | 'awaiting feedback' | 'awaiting author' | 'čeká na zpětnou vazbu' | 'ceka na zpetnou vazbu') ;;
  *)
    if ! jira_name_in_list "$LOWER_TARGET" "${JIRA_WAITING_FOR_AUTHOR_SYNONYMS:-}"; then
      echo "transition-to-waiting-for-author.sh: refused — '$TARGET' is not a verified waiting-for-author status." >&2
      exit 1
    fi
    ;;
esac

contains_terminal() {
  local value="$1"
  [[ "$value" == *done* || "$value" == *closed* || "$value" == *resolved* || "$value" == *deployed* || "$value" == *released* || "$value" == *cancel* || "$value" == *merged* || "$value" == *hotovo* || "$value" == *nasazeno* ]]
}

ISSUE_JSON="$("$SCRIPT_DIR/load-issue.sh" "$KEY")" || exit 3
CURRENT_KEY="$(printf '%s' "$ISSUE_JSON" | jq -r '.key // empty')"
CURRENT_STATUS="$(printf '%s' "$ISSUE_JSON" | jq -r '.status // empty')"
CURRENT_CATEGORY="$(printf '%s' "$ISSUE_JSON" | jq -r '.statusCategory // empty')"
CURRENT_RESOLUTION="$(printf '%s' "$ISSUE_JSON" | jq -r '.resolution // empty')"
ISSUE_URL="$(printf '%s' "$ISSUE_JSON" | jq -r '.url // empty')"
[[ "$CURRENT_KEY" == "$KEY" && -n "$CURRENT_STATUS" && -n "$CURRENT_CATEGORY" ]] || { echo "transition-to-waiting-for-author.sh: the canonical issue snapshot is incomplete." >&2; exit 3; }
if [[ ( "$CURRENT_CATEGORY" != new && "$CURRENT_CATEGORY" != indeterminate ) || -n "$CURRENT_RESOLUTION" ]] || contains_terminal "$(printf '%s' "$CURRENT_STATUS" | tr '[:upper:]' '[:lower:]')"; then
  echo "transition-to-waiting-for-author.sh: $KEY is already finished — no transition." >&2
  exit 4
fi
if [[ "$INPUT" == http*://* ]]; then
  INPUT_HOST="$(printf '%s' "$INPUT" | sed -nE 's#https?://([^/]+)/.*#\1#p' | tr '[:upper:]' '[:lower:]')"
  LOADED_HOST="$(printf '%s' "$ISSUE_URL" | sed -nE 's#https?://([^/]+)/.*#\1#p' | tr '[:upper:]' '[:lower:]')"
  [[ -n "$INPUT_HOST" && "$INPUT_HOST" == "$LOADED_HOST" ]] || { echo "transition-to-waiting-for-author.sh: loaded issue host does not match the input URL." >&2; exit 3; }
fi
if [[ "$(printf '%s' "$CURRENT_STATUS" | tr '[:upper:]' '[:lower:]')" == "$LOWER_TARGET" ]]; then
  echo "${ISSUE_URL:-$KEY}"
  echo "action=noop status=${CURRENT_STATUS}" >&2
  exit 0
fi

RC=0
ERR="$(acli jira workitem transition --key "$KEY" --status "$TARGET" --yes 2>&1 >/dev/null)" || RC=$?
bash "$AUDIT_TRAIL" record --target "jira transition $KEY to waiting for pull-request author" --status "$RC" || true
[[ "$RC" -eq 0 ]] || { echo "transition-to-waiting-for-author.sh: transition failed: $ERR" >&2; exit 3; }

NEW_JSON="$("$SCRIPT_DIR/load-issue.sh" "$KEY")" || exit 3
NEW_KEY="$(printf '%s' "$NEW_JSON" | jq -r '.key // empty')"
NEW_STATUS="$(printf '%s' "$NEW_JSON" | jq -r '.status // empty')"
NEW_CATEGORY="$(printf '%s' "$NEW_JSON" | jq -r '.statusCategory // empty')"
NEW_RESOLUTION="$(printf '%s' "$NEW_JSON" | jq -r '.resolution // empty')"
[[ "$NEW_KEY" == "$KEY" && -n "$NEW_STATUS" && -n "$NEW_CATEGORY" ]] || { echo "transition-to-waiting-for-author.sh: the canonical read-back is incomplete." >&2; exit 3; }
if [[ ( "$NEW_CATEGORY" != new && "$NEW_CATEGORY" != indeterminate ) || -n "$NEW_RESOLUTION" ]] || contains_terminal "$(printf '%s' "$NEW_STATUS" | tr '[:upper:]' '[:lower:]')"; then
  echo "transition-to-waiting-for-author.sh: the transition finished the issue — not confirmed." >&2
  exit 4
fi
if [[ "$(printf '%s' "$NEW_STATUS" | tr '[:upper:]' '[:lower:]')" != "$LOWER_TARGET" ]]; then
  echo "transition-to-waiting-for-author.sh: status read-back did not confirm '$TARGET'." >&2
  exit 3
fi

echo "${ISSUE_URL:-$KEY}"
echo "action=transitioned from=${CURRENT_STATUS:-?} to=${NEW_STATUS}" >&2
