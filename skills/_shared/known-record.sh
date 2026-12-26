#!/usr/bin/env bash
# Parse the decisions of a trusted review record outside quotes and code. Read only.
# shellcheck source=cr-header.sh
. "${BASH_SOURCE[0]%/*}/cr-header.sh"

# The shapes that known_record_step reads. A row number has one to three digits.
KR_DIGEST_SHAPE='^\*\*Review decisions:\*\* ([a-f0-9]{64})$'
KR_TRACKED_ROW='^[1-9][0-9]{0,2}\. \*\*(High|Moderate|Low)\*\* — Already on the default branch\. Fix tracked in (https://[^[:space:]]+)$'
KR_REGULAR_ROW='^[[:blank:]]{1,4}\*\*Linked issue:\*\* (https://[^[:space:]]+)$'
KR_OWNED_ROW='^[1-9][0-9]{0,2}\. \*\*Security point\*\* — \*\*Linked issue:\*\* (https://[^[:space:]]+)$'

# known_record_reset — start a walk of known_record_step. Call it beside cr_header_fence_reset.
known_record_reset() {
  KR_DIGEST=''
  KR_HEADER=1
  KR_MALFORMED=0
  KR_SECTION=''
  KR_ROW=''
}

# known_record_step <line> — read one line of the body, in order, after cr_header_fence_step read it and outside an
# HTML region. One walk serves both readers below, and check-cr-header.sh shares it with its own walk of the body.
#   KR_DIGEST     the decision digest of the header block, or empty;
#   KR_MALFORMED  1 once a `**Review decisions:**` line is malformed, repeated, or outside the header block;
#   KR_ROW        the decision row that this line holds (`<category>\t<URL>`), or empty.
known_record_step() {
  KR_ROW=''
  case "$1" in
    '## Known points') KR_HEADER=0; KR_SECTION=known; return 0 ;;
    '## Tracked security gaps') KR_HEADER=0; KR_SECTION=tracked; return 0 ;;
    '## '*) KR_HEADER=0; KR_SECTION=''; return 0 ;;
    '**Review decisions:**'*)
      if [[ "$KR_HEADER" -eq 1 && "$CR_PREV_TEXT" -ne 2 && -z "$KR_DIGEST" && "$1" =~ $KR_DIGEST_SHAPE ]]; then
        KR_DIGEST="${BASH_REMATCH[1]}"
      else
        KR_MALFORMED=1
      fi
      ;;
  esac
  if [[ "$KR_SECTION" == known ]]; then
    if [[ "$1" =~ $KR_OWNED_ROW ]]; then
      KR_ROW="owned-security"$'\t'"${BASH_REMATCH[1]}"
    elif [[ "$1" =~ $KR_REGULAR_ROW ]]; then
      KR_ROW="linked"$'\t'"${BASH_REMATCH[1]}"
    fi
  elif [[ "$KR_SECTION" == tracked && "$1" =~ $KR_TRACKED_ROW ]]; then
    KR_ROW="tracked-old:${BASH_REMATCH[1]}"$'\t'"${BASH_REMATCH[2]}"
  fi
  return 0
}

# known_record_read <file> — print the decision digest, or an empty line when the body has none. Fails when a
# `**Review decisions:**` line is malformed, repeated, or outside the header block.
known_record_read() {
  local line
  cr_header_fence_reset
  known_record_reset
  while IFS= read -r line || [[ -n "$line" ]]; do
    cr_header_fence_step "$line" && continue
    [[ -z "$CR_HTML_END" ]] || continue
    known_record_step "$line"
    [[ "$KR_MALFORMED" -eq 0 ]] || return 1
  done <"$1"
  printf '%s\n' "$KR_DIGEST"
}

# known_record_rows <file> — print one `<category>\t<URL>` line for each decision row of the body, in order.
known_record_rows() {
  local line
  cr_header_fence_reset
  known_record_reset
  while IFS= read -r line || [[ -n "$line" ]]; do
    cr_header_fence_step "$line" && continue
    [[ -z "$CR_HTML_END" ]] || continue
    known_record_step "$line"
    [[ -z "$KR_ROW" ]] || printf '%s\n' "$KR_ROW"
  done <"$1"
}

known_record_rows_match() {
  local observed expected
  observed="$(known_record_rows "$1" | LC_ALL=C sort)" || return 1
  expected="$(jq -r '(.known_points // [])[] | [(if .category == "tracked-old" then .category + ":" +
    (if .marked.severity == "high" then "High" elif .marked.severity == "medium" then "Moderate" else "Low" end) else .category end), .url] | @tsv' "$2" | LC_ALL=C sort)" || return 1
  [[ "$observed" == "$expected" ]]
}
