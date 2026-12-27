#!/usr/bin/env bash
# screenshot-guard.sh — the one gate a defect screenshot passes before any publisher uploads it.
#
# Why this exists
#   The QA walkthrough and GitHub publisher share this gate so both verify identical canonical pixels.
#
# Usage
#   screenshot-guard.sh file --slug <source-slug> --out <dir> <png>
#   screenshot-guard.sh manifest <manifest.json> <slug>
#   screenshot-guard.sh evidence <screenshot-evidence.json> <slug> <approved-sha256> [--review <review.json>]
#   screenshot-guard.sh --self-test
#
# file
#   Accepts one file only when ALL hold: it is a regular file and not a symbolic link; after realpath it lies directly
#   inside `.claude/run/<slug>.artifacts/` (or `.codex/run/`) of the PHYSICAL git toplevel, and that directory is no
#   symbolic link either; its name matches `^[a-z0-9-]{1,100}\.png$`; it starts with the PNG signature; and it is
#   1 to 2097152 bytes. It writes the decoded, opaque static raster to a new <dir>/<name> through
#   ai-agent-policy sanitize-png and prints that path. Every refusal prints one reason on stderr and exits 1.
#
# manifest
#   Reads the screenshot manifest, a JSON array, and prints on stdout {"accepted":[...],"skipped":[{finding_id,reason}]}.
#   An entry is accepted only when it carries exactly the keys
#     finding_id, finding_type, do_not_file_publicly, state, default_branch, file, masking, crop, own_data_only,
#     not_error_page, masked_in_capture_session, observed, observed_review
#   and: `file` is the repo-root-relative path `.claude/run/<slug>.artifacts/<name>.png` (or `.codex/run/`, or the same path made
#   absolute; a bare name is refused with that shape in the reason); finding_id is `r-` or `f-` and 16 hex digits; finding_type is one of bug, tests, refactor, performance,
#   documentation (a `security` finding never gets a screenshot, and neither does a missing type);
#   do_not_file_publicly is false; state is `head` or `base`; default_branch matches `^[A-Za-z0-9._/-]{1,100}$` for
#   `base` and is null for `head`; masking is `none`; crop is `page` (the whole visible page, marked with ai-team mark-defect);
#   own_data_only and not_error_page are true, and masked_in_capture_session is false. `observed` (the language of the
#   tracker comment) and `observed_review` (the language of the GitHub review) each hold the one sentence that says what
#   the screen shows: one line of 1 to 160 characters of letters, digits, spaces and `.,;:'"%-`, no digit run of 6 or
#   more, no dot inside the sentence (so no URL), ending with a full stop. A finding carries at most one `head` and one
#   `base` entry, a `base` entry needs the `head` entry, and the manifest holds at most 20 entries. A refused entry is
#   listed in `skipped` with its reason, so the finding stays text only and the handoff says why.
#
# evidence
#   Reads the independent QA evidence only when it is the run artifact `<slug>.screenshot-evidence.json` and its SHA-256 is
#   the approved digest, and prints it on stdout with two added keys: `approved`, the captures that every publisher may use,
#   and `refused`, one {finding_id, reason} for each finding whose captures a rule below refuses, with the concrete reason.
#   Every approved capture gets `prefix`: {cs, en}, the version prefix of its caption (`Před změnou (BASE)` / `Before the
#   change (BASE)` for a regression baseline, `Po změně (HEAD)` / `After the change (HEAD)` for the head of a regression,
#   `HEAD` for a defect of the change alone). A publisher builds the caption as prefix + ` – ` + `observed` (tracker
#   comment) or `observed_review` (GitHub review); both sentences must pass the manifest rule above.
#   This is the one capture approval of the GitHub review, its asset upload, and the JIRA summary. A capture is approved only
#   when its whole finding group is: every capture of the finding is `ui`, `own_pixels`, `visually_verified` and `secret_free`,
#   is not marked `do_not_file_publicly`, carries the `file` of the manifest rule above, a finding type of the manifest, a 64-digit `sha256`, a `desktop` or `mobile`
#   viewport, a step and a boolean `regression`; a `head` capture is a `failed` step on the reviewed head, and a `base` capture
#   is a `passed` step on another full commit. A regression (any capture marked `regression` or `base`, or a finding text
#   that says so) needs exactly one `base` and one `head` capture of the same step, viewport and type, both marked
#   `regression`; any other finding needs exactly one `head` capture marked not a regression.
#   With `--review <file>` the approval also needs the reviewed findings: a JSON object {findings: [{finding_id, file, line,
#   text}], failed_steps: [{step, viewport}]}. The finding is listed once, no other finding shares its file and line, its
#   published text says "regression" (or the same word in another supported language, or BASE → HEAD) exactly when the group is
#   a regression, each step and viewport of the group is a failed step of the interactive test, and the text names its
#   area and versions once in a parenthesis, `(<area> · HEAD)` for a defect of the change alone and
#   `(<area> · BASE → HEAD)` for a regression (the area is 1 to 60 characters without `·`, `(` and `)`; after a change type
#   such as `(bug):` the parenthesis follows it at once, after the mention of the author when the finding carries one).
#   Every refusal names its reason: the capture rule that failed, the finding_id that is not in the published record, the step that
#   is no Failed or Not met row of `## Interactive testing`, or the missing regression pair. Without `--review` only the
#   capture rules apply. A publisher keeps the transport rules that need live state: the finding record, the manifest entry,
#   the default branch, and the asset.
#
# Exit codes: 0 done, 1 refused (file) or invalid manifest document, 2 usage error or missing tool.
set -euo pipefail
umask 077

PROG="screenshot-guard.sh"
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
MAX_ENTRIES=20
SELF_TMP=""

die() {
  local code="$1"
  shift
  echo "$PROG: $*" >&2
  exit "$code"
}

require_tools() {
  local bin
  for bin in jq git "$HOME/.local/bin/ai-agent-policy"; do
    command -v "$bin" >/dev/null 2>&1 || die 2 "required tool not found: $bin"
  done
}

read_artifact() {
  local root
  root="$(git rev-parse --show-toplevel 2>/dev/null)" || return 1
  root="$(cd "$root" && pwd -P)" || return 1
  if git ls-files --error-unmatch -- "$3" >/dev/null 2>&1; then return 1; fi
  "$HOME/.local/bin/ai-agent-policy" read-artifact "$root" "$@" 2>/dev/null
}

cmd_file() {
  local slug="" out="" file="" name
  while [[ $# -gt 0 ]]; do
    case "$1" in
      --slug) [[ $# -ge 2 ]] || die 2 "--slug needs a value"; slug="$2"; shift 2 ;;
      --out) [[ $# -ge 2 ]] || die 2 "--out needs a value"; out="$2"; shift 2 ;;
      *) [[ -z "$file" ]] || die 2 "unexpected argument"; file="$1"; shift ;;
    esac
  done
  [[ -n "$slug" && -n "$out" && -n "$file" ]] || die 2 "usage: screenshot-guard.sh file --slug <slug> --out <dir> <png>"
  require_tools
  [[ -d "$out" && ! -L "$out" ]] || die 1 "the output directory does not exist or is a symbolic link"
  name="$(basename -- "$file")"
  [[ ! -e "$out/$name" && ! -L "$out/$name" ]] || die 1 "the output file already exists"
  if ! read_artifact "$slug" png "$file" | "$HOME/.local/bin/ai-agent-policy" sanitize-png - "$out/$name" 2>/dev/null; then
    die 1 "the screenshot path or PNG raster was refused"
  fi
  printf '%s\n' "$out/$name"
}

# The one rule of the state sentence, shared by the manifest and the evidence.
IFS= read -r -d '' JQ_SENTENCE <<'JQ' || true
def sentence_ok: type == "string" and length <= 160 and test("\\A[\\p{L}\\p{N}](?:[\\p{L}\\p{N} .,;:'\"%-]*[\\p{L}\\p{N},;:'\"%-])?\\.\\z")
  and (test("\\.[^ ]") | not) and (test("[0-9]{6,}") | not);
JQ

# The one rule of the `file` value of a manifest entry and of a capture: the repo-root-relative path of the run artifact, never a bare
# name, because the publishers hand the value unchanged to the `file` command from the repository root.
IFS= read -r -d '' JQ_FILE <<'JQ' || true
def file_problem($slug):
  if type != "string" or length < 1 then "the file is missing"
  elif (split("/") | last | test("^[a-z0-9-]{1,100}\\.png$") | not) then "the file name does not match ^[a-z0-9-]{1,100}\\.png$"
  elif test("^(.*/)?\\.(claude|codex)/run/" + ($slug | gsub("\\."; "\\.")) + "\\.artifacts/[^/]+$") | not then
    "the file is not the repo-root-relative path .claude/run/\($slug).artifacts/<name>.png of the run artifacts; a bare name is refused"
  else null end;
JQ

IFS= read -r -d '' JQ_MANIFEST <<'JQ' || true
def keys_ok: (keys | sort) == (["crop","default_branch","do_not_file_publicly","file","finding_id","finding_type","masked_in_capture_session","masking","not_error_page","observed","observed_review","own_data_only","state"]);
def problem:
  if type != "object" then "the entry is not an object"
  elif (keys_ok | not) then "the entry does not carry exactly the manifest keys"
  elif (.finding_id | type != "string" or (test("^[rf]-[0-9a-f]{16}$") | not)) then "the finding id is malformed"
  elif .finding_type == "security" then "a security finding never gets a screenshot"
  elif (.finding_type | IN("bug","tests","refactor","performance","documentation") | not) then "the finding type is missing or unknown, so the screenshot is refused"
  elif .do_not_file_publicly != false then "a finding marked do_not_file_publicly never gets a screenshot"
  elif (.state | IN("head","base") | not) then "the state is neither head nor base"
  elif .state == "base" and (.default_branch | type != "string" or (test("^[A-Za-z0-9._/-]{1,100}$") | not)) then "the default branch name is not a plain name"
  elif .state == "head" and .default_branch != null then "a head screenshot carries no default branch"
  elif (.file | file_problem($slug)) != null then (.file | file_problem($slug))
  elif .masking != "none" then "capture must use unmodified pixels"
  elif .crop != "page" then "the capture is not the whole visible page (crop must be page)"
  elif .own_data_only != true then "the page is not confirmed to show no other person's personal data"
  elif .not_error_page != true then "the page is not proven to be free of an error or debug view"
  elif .masked_in_capture_session != false then "capture contains masking"
  elif ((.observed | sentence_ok) and (.observed_review | sentence_ok) | not) then "the state sentence is not one plain line of 1 to 160 characters that ends with a full stop"
  else null end;
if type != "array" then error("the manifest is not a JSON array")
elif length > $max then error("the manifest holds more than \($max) entries")
else
  map({e: ., p: problem}) as $checked
  | [$checked[] | select(.p == null) | .e] as $ok
  | ($ok | group_by(.finding_id) | map(select(map(select(.state == "head")) | length == 1) | .[0].finding_id)) as $heads
  | ($ok | group_by([.finding_id, .state]) | map(select(length > 1) | .[0] | [.finding_id, .state])) as $dupes
  | [$ok[] | . as $e
      | if ([$e.finding_id, $e.state] | IN($dupes[])) then {skip: {finding_id: $e.finding_id, reason: "the finding has two \($e.state) screenshots, one is allowed"}}
        elif ($e.state == "base" and ($e.finding_id | IN($heads[]) | not)) then {skip: {finding_id: $e.finding_id, reason: "a base screenshot needs the head screenshot of the same finding"}}
        else {keep: $e} end] as $sorted
  | {
      accepted: [$sorted[] | select(.keep) | .keep],
      skipped: ([$checked[] | select(.p != null) | {finding_id: (if (.e | type == "object") and (.e.finding_id | type == "string" and test("^[rf]-[0-9a-f]{16}$")) then .e.finding_id else "unknown" end), reason: .p}] + [$sorted[] | select(.skip) | .skip])
    }
end
JQ

cmd_manifest() {
  [[ $# -eq 2 ]] || die 2 "usage: screenshot-guard.sh manifest <manifest.json> <slug>"
  require_tools
  read_artifact "$2" screenshots "$1" | jq -ce --argjson max "$MAX_ENTRIES" --arg slug "$2" "$JQ_SENTENCE"$'\n'"$JQ_FILE"$'\n'"$JQ_MANIFEST" || die 1 "the manifest is not a valid run artifact"
}

IFS= read -r -d '' JQ_EVIDENCE <<'JQ' || true
def regression_wording: type == "string" and test("(?i)\\b(regression|regrese|regresi|regresí|BASE[[:space:]]*→[[:space:]]*HEAD)\\b");
def printable: gsub("\\p{C}"; "?") | .[0:80];
def capture_problem($head; $slug):
  if (.file | file_problem($slug)) != null then (.file | file_problem($slug))
  elif .kind != "ui" or .own_pixels != true or .visually_verified != true or .secret_free != true then "a capture is not a visually verified ui capture of the tester's own pixels that is free of secrets"
  elif .do_not_file_publicly != false then "a capture is marked do_not_file_publicly"
  elif (.finding_type | IN("bug","tests","refactor","performance","documentation") | not) then "a capture carries no known finding type"
  elif (.sha256 | type != "string" or (test("^[0-9a-f]{64}$") | not)) then "a capture carries no 64-digit sha256"
  elif (.viewport | IN("desktop","mobile") | not) then "a capture carries no desktop or mobile viewport"
  elif (.step | type != "string" or length == 0) then "a capture carries no step"
  elif (.regression | type) != "boolean" then "a capture does not say whether it is a regression"
  elif has("preview") then "a marked page carries no preview; the marked PNG is the capture"
  elif .state == "head" then
    if .verdict != "failed" then "a head capture is not a failed step" elif .revision != $head then "a head capture is not of the reviewed head" else null end
  elif .state == "base" then
    if .verdict != "passed" then "a base capture is not a passed step"
    elif (.revision | type != "string" or (test("^[0-9a-f]{40}$") | not)) or .revision == $head then "a base capture is not of another full commit than the reviewed head"
    else null end
  else "a capture is neither head nor base" end;
def sentences_ok: (.observed | sentence_ok) and (.observed_review | sentence_ok);
def prefix($regression):
  if .state == "base" then {cs: "Před změnou (BASE)", en: "Before the change (BASE)"}
  elif $regression then {cs: "Po změně (HEAD)", en: "After the change (HEAD)"}
  else {cs: "HEAD", en: "HEAD"} end;
def change_type: "(bug|tests|refactor|performance|documentation)";
def area_paren: "\\(([^·()\\n\\s](?:[^·()\\n]{0,58}[^·()\\n\\s])?) · (BASE → HEAD|HEAD)\\)";
def area_problem($text; $regression):
  [$text | match(area_paren; "g")] as $m
  | if ($m | length) != 1 then "the finding text does not name its area and versions once in a parenthesis such as (Order export · HEAD)"
    elif $m[0].captures[1].string != (if $regression then "BASE → HEAD" else "HEAD" end) then "the versions in the parenthesis of the finding text do not match the captures"
    elif ($text | test("\\A\\(" + change_type + "\\):")) and ($text | test("\\A\\(" + change_type + "\\):\\s*" + area_paren) | not) then "the parenthesis of the finding text does not follow its change type"
    else null end;
def review_problem($review; $group; $id; $regression):
  [$review.findings[] | select(.finding_id == $id)] as $found
  | if ($found | length) == 0 then "the finding_id is not in the published review record; a capture carries the r- id that the record gives its finding\(if ($id | type == "string" and startswith("f-")) then "; an f- id is made up by the tester and never matches the record" else "" end)"
    elif ($found | length) > 1 then "the finding_id is listed more than once in the published review record"
    elif ($found[0].line | type) != "number" then "the published finding has no reviewed code line"
    elif ([$review.findings[] | select(.file == $found[0].file and .line == $found[0].line)] | length) != 1 then "another published finding shares the file and line of this finding"
    elif ($found[0].text | regression_wording) != $regression then
      (if $regression then "the captures are a regression pair but the finding text does not say regression" else "the finding text says regression but the captures are no regression pair" end)
    else first($group[] | . as $c | select(any($review.failed_steps[]; .step == $c.step and .viewport == $c.viewport) | not)
      | "the capture step \"\($c.step | printable)\" (\($c.viewport)) is not a Failed or Not met row of ## Interactive testing; the step is the exact scenario row text of the accepted report") // null
    end;
# One group is the captures of one finding: {} (not approved), {refused: {finding_id, reason}}, or {approved: [captures]}.
def classify($head; $review; $slug):
  . as $group | $group[0].finding_id as $id
  | (first($group[] | capture_problem($head; $slug) | select(. != null)) // null) as $capture_problem
  | if $capture_problem != null then {refused: {finding_id: $id, reason: $capture_problem}}
    else
      (any($group[]; .regression == true or .state == "base")
       or ($review != null and any($review.findings[]; .finding_id == $id and (.text | regression_wording)))) as $regression
      | ([$review.findings[]? | select(.finding_id == $id)]) as $found
      | if (if $regression
            then ($group | map(.state) | sort) == ["base","head"] and all($group[]; .regression == true)
              and ($group | map([.step, .viewport, .finding_type]) | unique | length) == 1
            else ($group | length) == 1 and $group[0].state == "head" and $group[0].regression == false end | not) then
          {refused: {finding_id: $id, reason: (if $regression
            then "a regression needs exactly one base and one head capture of the same step, viewport and type, both marked regression"
            else "a defect of the change alone needs exactly one head capture marked not a regression" end)}}
        elif (all($group[]; sentences_ok) | not) then {refused: {finding_id: $id, reason: "the state sentence of a capture is not one plain line of 1 to 160 characters that ends with a full stop"}}
        elif $review != null and ($found | length) == 1 and area_problem(($found[0].text | if type == "string" then . else "" end); $regression) != null then
          {refused: {finding_id: $id, reason: area_problem(($found[0].text | if type == "string" then . else "" end); $regression)}}
        elif $review != null and review_problem($review; $group; $id; $regression) != null then
          {refused: {finding_id: $id, reason: review_problem($review; $group; $id; $regression)}}
        else {approved: [$group[] | . + {prefix: prefix($regression)}]} end
    end;
if (.captures | type) != "array" or (.reviewed_head | type) != "string" then error("the evidence has no captures")
else
  .reviewed_head as $head
  | [(.captures | group_by(.finding_id))[] | classify($head; $review; $slug)] as $results
  | . + {approved: [$results[] | .approved // empty | .[]], refused: [$results[] | .refused // empty]}
end
JQ

cmd_evidence() {
  local review="" evidence json
  local -a args=()
  while [[ $# -gt 0 ]]; do
    case "$1" in
      --review) [[ $# -ge 2 && -z "$review" ]] || die 2 "--review needs a single value"; review="$2"; shift 2 ;;
      *) args+=("$1"); shift ;;
    esac
  done
  [[ ${#args[@]} -eq 3 ]] || die 2 "usage: screenshot-guard.sh evidence <screenshot-evidence.json> <slug> <approved-sha256> [--review <review.json>]"
  require_tools
  evidence="$(read_artifact "${args[1]}" screenshot-evidence "${args[0]}" "${args[2]}")" || die 1 "the independent QA evidence does not match the authorized digest"
  json=null
  if [[ -n "$review" ]]; then
    json="$(jq -ce 'select((.findings | type) == "array" and (.failed_steps | type) == "array")' "$review" 2>/dev/null)" || die 1 "the reviewed findings are not a valid review document"
  fi
  jq -ce --argjson review "$json" --arg slug "${args[1]}" "$JQ_SENTENCE"$'\n'"$JQ_FILE"$'\n'"$JQ_EVIDENCE" <<<"$evidence" 2>/dev/null || die 1 "the independent QA evidence is not a valid evidence document"
}

# --- self-test ------------------------------------------------------------------------------------------------

self_test() {
  local failures=0 total=0 repo out png rc
  SELF_TMP="$(mktemp -d)"
  tmp="$SELF_TMP"
  trap 'rm -rf "$SELF_TMP"' EXIT
  repo="$tmp/repo"
  mkdir -p "$repo/.claude/run/demo.artifacts" "$tmp/out"
  git -C "$repo" init -q
  repo="$(cd "$repo" && pwd -P)"
  png="$repo/.claude/run/demo.artifacts/step-head.png"
  # A 1x1 PNG with a tEXt chunk (Comment=secret) between IHDR and IDAT, built with php so the CRCs are right.
  # shellcheck disable=SC2016
  php -r '
    function chunk(string $t, string $d): string { return pack("N", strlen($d)) . $t . $d . pack("N", crc32($t . $d)); }
    $sig = "\x89PNG\r\n\x1a\n";
    $ihdr = chunk("IHDR", pack("NNCCCCC", 1, 1, 8, 2, 0, 0, 0));
    $idat = chunk("IDAT", gzcompress("\x00\xff\x00\x00"));
    $iend = chunk("IEND", "");
    file_put_contents($argv[1], $sig . $ihdr . chunk("tEXt", "Comment\0secret-value") . chunk("eXIf", "GPS") . $idat . $iend);
    file_put_contents($argv[2], $sig . $ihdr . $idat . $iend . "trailing");
    file_put_contents($argv[3], $sig . $ihdr . substr($idat, 0, -1) . "x" . $iend);
  ' "$png" "$tmp/trailing.png" "$tmp/badcrc.png"

  check() {
    total=$((total + 1))
    if [[ "$2" != yes ]]; then
      echo "FAIL: $1" >&2
      failures=$((failures + 1))
    fi
  }
  run_file() { (cd "$repo" && bash "$HERE/screenshot-guard.sh" file --slug demo --out "$tmp/out" "$@" 2>"$tmp/err"); }

  out="$(run_file "$png")" && rc=0 || rc=$?
  check 'a PNG in the artifacts directory is accepted' "$([[ $rc -eq 0 && "$out" == "$tmp/out/step-head.png" ]] && echo yes || echo no)"
  check 'the copy has no tEXt and no eXIf chunk' "$([[ -f "$tmp/out/step-head.png" ]] && ! grep -aq 'secret-value\|tEXt\|eXIf' "$tmp/out/step-head.png" && echo yes || echo no)"
  check 'the copy keeps the pixel data' "$(grep -aq IDAT "$tmp/out/step-head.png" && echo yes || echo no)"

  rc=0; run_file "$tmp/trailing.png" >/dev/null || rc=$?
  check 'a file outside the artifacts directory is refused' "$([[ $rc -eq 1 ]] && echo yes || echo no)"
  ln -s "$png" "$repo/.claude/run/demo.artifacts/link-head.png"
  rc=0; run_file "$repo/.claude/run/demo.artifacts/link-head.png" >/dev/null || rc=$?
  check 'a symbolic link is refused' "$([[ $rc -eq 1 ]] && echo yes || echo no)"
  cp "$png" "$repo/.claude/run/demo.artifacts/Bad_Name.png"
  rc=0; run_file "$repo/.claude/run/demo.artifacts/Bad_Name.png" >/dev/null || rc=$?
  check 'a file name outside the allowed pattern is refused' "$([[ $rc -eq 1 ]] && echo yes || echo no)"
  printf 'not a png at all' >"$repo/.claude/run/demo.artifacts/fake.png"
  rc=0; run_file "$repo/.claude/run/demo.artifacts/fake.png" >/dev/null || rc=$?
  check 'a file without the PNG signature is refused' "$([[ $rc -eq 1 ]] && echo yes || echo no)"
  cp "$tmp/trailing.png" "$repo/.claude/run/demo.artifacts/trailing.png"
  rc=0; run_file "$repo/.claude/run/demo.artifacts/trailing.png" >/dev/null || rc=$?
  check 'a PNG with bytes after IEND is refused' "$([[ $rc -eq 1 ]] && echo yes || echo no)"
  cp "$tmp/badcrc.png" "$repo/.claude/run/demo.artifacts/badcrc.png"
  rc=0; run_file "$repo/.claude/run/demo.artifacts/badcrc.png" >/dev/null || rc=$?
  check 'a PNG with a wrong chunk CRC is refused' "$([[ $rc -eq 1 ]] && echo yes || echo no)"
  { cat "$png"; head -c 2200000 /dev/zero; } >"$repo/.claude/run/demo.artifacts/huge.png"
  rc=0; run_file "$repo/.claude/run/demo.artifacts/huge.png" >/dev/null || rc=$?
  check 'a file over the size cap is refused' "$([[ $rc -eq 1 ]] && echo yes || echo no)"
  : >"$repo/.claude/run/demo.artifacts/empty.png"
  rc=0; run_file "$repo/.claude/run/demo.artifacts/empty.png" >/dev/null || rc=$?
  check 'an empty file is refused' "$([[ $rc -eq 1 ]] && echo yes || echo no)"
  mkdir -p "$repo/elsewhere"
  cp "$png" "$repo/elsewhere/step-head.png"
  rc=0; run_file "$repo/.claude/run/demo.artifacts/../../../elsewhere/step-head.png" >/dev/null || rc=$?
  check 'a path that climbs out of the artifacts directory is refused' "$([[ $rc -eq 1 ]] && echo yes || echo no)"
  rc=0; (cd "$repo" && bash "$HERE/screenshot-guard.sh" file --slug other --out "$tmp/out" "$png" 2>"$tmp/err") >/dev/null || rc=$?
  check 'a slug with no artifacts directory is refused' "$([[ $rc -eq 1 ]] && echo yes || echo no)"
  rc=0; (cd "$repo" && bash "$HERE/screenshot-guard.sh" file --slug '../x' --out "$tmp/out" "$png" 2>"$tmp/err") >/dev/null || rc=$?
  check 'a slug that is not a plain name is refused' "$([[ $rc -eq 1 ]] && echo yes || echo no)"

  rm -f "$tmp/out/step-head.png"
  mv "$repo/.claude/run" "$tmp/outside-run"
  ln -s "$tmp/outside-run" "$repo/.claude/run"
  rc=0; run_file "$png" >/dev/null || rc=$?
  check 'a symlinked run ancestor is refused even when its file has valid pixels' "$([[ $rc -eq 1 && ! -e "$tmp/out/step-head.png" ]] && echo yes || echo no)"
  rm "$repo/.claude/run"
  mv "$tmp/outside-run" "$repo/.claude/run"
  # PHP reads the fixture variables.
  # shellcheck disable=SC2016
  php -r '
    function pngChunk(string $type, string $data): string {
        return pack("N", strlen($data)) . $type . $data . pack("N", crc32($type . $data));
    }
    foreach (["animated", "too-wide", "bad-raster", "translucent", "hidden-data"] as $name) {
        $width = $name === "too-wide" ? 100000 : 1;
        $pixels = $name === "bad-raster" ? "\xff" : "\x00\xff\x00\x00";
        if ($name === "translucent") { $pixels .= "\xfe"; }
        $data = gzcompress($pixels) . ($name === "hidden-data" ? "private-text" : "");
        file_put_contents($argv[1]."/".$name.".png", "\x89PNG\r\n\x1a\n" . pngChunk("IHDR", pack("NNCCCCC", $width, 1, 8, $name === "translucent" ? 6 : 2, 0, 0, 0))
            . ($name === "animated" ? pngChunk("acTL", pack("NN", 2, 0)) : "") . pngChunk("IDAT", $data) . pngChunk("IEND", ""));
    }
  ' "$repo/.claude/run/demo.artifacts"
  for malicious in animated too-wide bad-raster translucent; do
    rc=0; run_file "$repo/.claude/run/demo.artifacts/$malicious.png" >/dev/null || rc=$?
    check "a $malicious PNG cannot reach an uploader" "$([[ $rc -ne 0 && ! -e "$tmp/out/$malicious.png" ]] && echo yes || echo no)"
  done
  rc=0; run_file "$repo/.claude/run/demo.artifacts/hidden-data.png" >/dev/null || rc=$?
  check 'a private suffix inside IDAT is discarded or refused' "$([[ $rc -ne 0 ]] || ! grep -aq private-text "$tmp/out/hidden-data.png" && echo yes || echo no)"
  local good base
  good='{"finding_id":"f-0123456789abcdef","finding_type":"bug","do_not_file_publicly":false,"state":"head","default_branch":null,"file":".claude/run/demo.artifacts/a.png","masking":"none","crop":"page","own_data_only":true,"not_error_page":true,"masked_in_capture_session":false,"observed":"Odeslání selhalo.","observed_review":"The dispatch failed."}'
  base="$(jq -c '.state = "base" | .default_branch = "master"' <<<"$good")"
  m() { printf '%s' "$1" >"$repo/.claude/run/demo.screenshots.json"; (cd "$repo" && bash "$HERE/screenshot-guard.sh" manifest "$repo/.claude/run/demo.screenshots.json" demo); }
  check 'a head entry is accepted and carries both state sentences, and no label' \
    "$([[ "$(m "[$good]" | jq -r '.accepted[0] | [.observed, .observed_review, (has("label") | tostring)] | join("|")')" == "Odeslání selhalo.|The dispatch failed.|false" ]] && echo yes || echo no)"
  check 'a regression keeps both entries' \
    "$([[ "$(m "[$good,$base]" | jq -r '[.accepted[].state] | join("|")')" == "head|base" ]] && echo yes || echo no)"
  local sentence
  for sentence in "" "No full stop" "Two lines.
Second line." "Ends with space ." "Markup *bold*." "A [link](x)." "A link http://x.test/a." "See example.test." "Mail a@b.test." "Digits 1234567." "<b>tag</b>." "Pipe | here." ".Starts with a dot." "Uses a – dash." "$(printf 'A%.0s' {1..160})."; do
    check "the state sentence '${sentence:0:24}' is skipped with its reason" \
      "$(m "[$(jq -c --arg s "$sentence" '.observed = $s' <<<"$good")]" | jq -e '(.accepted | length) == 0 and (.skipped[0].reason | test("state sentence"))' >/dev/null && echo yes || echo no)"
    check "the review sentence '${sentence:0:24}' is skipped" \
      "$(m "[$(jq -c --arg s "$sentence" '.observed_review = $s' <<<"$good")]" | jq -e '(.accepted | length) == 0' >/dev/null && echo yes || echo no)"
  done
  check 'a sentence of exactly 160 characters with a full stop is accepted' \
    "$(m "[$(jq -c --arg s "$(printf 'A%.0s' {1..159})." '.observed = $s' <<<"$good")]" | jq -e '(.accepted | length) == 1' >/dev/null && echo yes || echo no)"
  check 'a missing or non-string state sentence is skipped' \
    "$(m "[$(jq -c 'del(.observed_review)' <<<"$good"),$(jq -c '.finding_id = "f-0123456789abcde0" | .observed = 5' <<<"$good")]" | jq -e '(.accepted | length) == 0' >/dev/null && echo yes || echo no)"
  check 'a sentence with letters of the tracker language, digits and a percent sign is accepted' \
    "$(m "[$(jq -c '.observed = "Zásilka zůstala ve stavu Připraveno, 100 % hotovo."' <<<"$good")]" | jq -e '(.accepted | length) == 1' >/dev/null && echo yes || echo no)"
  check 'a bare file name is skipped with the shape the file needs' \
    "$(m "[$(jq -c '.file = "a.png"' <<<"$good")]" | jq -e '(.accepted | length) == 0 and (.skipped[0].reason | test("repo-root-relative path .claude/run/demo.artifacts/"))' >/dev/null && echo yes || echo no)"
  check 'a file of another slug directory is skipped' \
    "$(m "[$(jq -c '.file = ".claude/run/other.artifacts/a.png"' <<<"$good")]" | jq -e '(.accepted | length) == 0 and (.skipped[0].reason | test("bare name is refused"))' >/dev/null && echo yes || echo no)"
  check 'an absolute file path inside the run artifacts is accepted' \
    "$(m "[$(jq -c --arg f "$repo/.claude/run/demo.artifacts/a.png" '.file = $f' <<<"$good")]" | jq -e '(.accepted | length) == 1' >/dev/null && echo yes || echo no)"
  check 'a base entry without the head entry is skipped' "$(m "[$base]" | jq -e '(.accepted | length) == 0 and (.skipped[0].reason | test("needs the head"))' >/dev/null && echo yes || echo no)"
  check 'a security finding is skipped' "$(m "[$(jq -c '.finding_type = "security"' <<<"$good")]" | jq -e '(.accepted | length) == 0 and (.skipped[0].reason | test("security"))' >/dev/null && echo yes || echo no)"
  check 'a missing finding type is skipped' "$(m "[$(jq -c '.finding_type = null' <<<"$good")]" | jq -e '(.accepted | length) == 0' >/dev/null && echo yes || echo no)"
  check 'a do_not_file_publicly finding is skipped' "$(m "[$(jq -c '.do_not_file_publicly = true' <<<"$good")]" | jq -e '(.accepted | length) == 0 and (.skipped[0].reason | test("do_not_file_publicly"))' >/dev/null && echo yes || echo no)"
  check 'an element crop is skipped' "$(m "[$(jq -c '.crop = "element"' <<<"$good")]" | jq -e '(.accepted | length) == 0 and (.skipped[0].reason | test("whole visible page"))' >/dev/null && echo yes || echo no)"
  check 'an unknown masking state is skipped' "$(m "[$(jq -c '.masking = "unverified"' <<<"$good")]" | jq -e '(.accepted | length) == 0' >/dev/null && echo yes || echo no)"
  check 'data the run did not create is skipped' "$(m "[$(jq -c '.own_data_only = false' <<<"$good")]" | jq -e '(.accepted | length) == 0' >/dev/null && echo yes || echo no)"
  check 'an error or debug page is skipped' "$(m "[$(jq -c '.not_error_page = false' <<<"$good")]" | jq -e '(.accepted | length) == 0' >/dev/null && echo yes || echo no)"
  check 'a masked capture is skipped' "$(m "[$(jq -c '.masked_in_capture_session = true' <<<"$good")]" | jq -e '(.accepted | length) == 0' >/dev/null && echo yes || echo no)"
  check 'a default branch name with a space is skipped' "$(m "[$good,$(jq -c '.default_branch = "ma ster"' <<<"$base")]" | jq -e '(.accepted | length) == 1' >/dev/null && echo yes || echo no)"
  check 'an unknown key is skipped' "$(m "[$(jq -c '. + {extra: 1}' <<<"$good")]" | jq -e '(.accepted | length) == 0' >/dev/null && echo yes || echo no)"
  check 'two head entries for one finding are both skipped' "$(m "[$good,$good]" | jq -e '(.accepted | length) == 0' >/dev/null && echo yes || echo no)"
  rc=0; m '{"a":1}' >/dev/null 2>&1 || rc=$?
  local evidence capture
  capture='{"finding_id":"f-0123456789abcdef","finding_type":"bug","do_not_file_publicly":false,"kind":"ui","own_pixels":true,"visually_verified":true,"secret_free":true,"state":"head","verdict":"failed","revision":"'"$(printf 'a%.0s' {1..40})"'","sha256":"'"$(printf 'b%.0s' {1..64})"'","viewport":"desktop","step":"Send the delivery","regression":false,"file":".claude/run/demo.artifacts/a.png","observed":"Odeslání selhalo.","observed_review":"The dispatch failed."}'
  ev() {
    printf '%s' "{\"reviewed_head\":\"$(printf 'a%.0s' {1..40})\",\"captures\":[$1]}" >"$repo/.claude/run/demo.screenshot-evidence.json"
    (cd "$repo" && bash "$HERE/screenshot-guard.sh" evidence "$repo/.claude/run/demo.screenshot-evidence.json" demo "$(shasum -a 256 <"$repo/.claude/run/demo.screenshot-evidence.json" | cut -d' ' -f1)")
  }
  check 'a capture of the marked page is approved' "$(ev "$capture" | jq -e '(.approved | length) == 1 and (.refused | length) == 0' >/dev/null && echo yes || echo no)"
  check 'a capture that carries a preview is refused with its reason' \
    "$(ev "$(jq -c '. + {preview: {sha256: ("c" * 64), arrows: [{tail: [1, 1], tip: [2, 2]}]}}' <<<"$capture")" | jq -e '(.approved | length) == 0 and .refused[0].reason == "a marked page carries no preview; the marked PNG is the capture"' >/dev/null && echo yes || echo no)"
  check 'a manifest that is not an array is refused' "$([[ $rc -eq 1 ]] && echo yes || echo no)"
  rc=0; m "$(jq -nc --argjson g "$good" '[range(21) | $g]')" >/dev/null 2>&1 || rc=$?
  check 'a manifest of more than 20 entries is refused' "$([[ $rc -eq 1 ]] && echo yes || echo no)"

  if [[ "$failures" -gt 0 ]]; then
    echo "$PROG self-test: $failures of $total checks failed" >&2
    return 1
  fi
  echo "$PROG self-test: $total checks passed"
}

main() {
  case "${1:-}" in
    --self-test) self_test ;;
    file) shift; cmd_file "$@" ;;
    manifest) shift; cmd_manifest "$@" ;;
    evidence) shift; cmd_evidence "$@" ;;
    *) die 2 "usage: screenshot-guard.sh file|manifest|evidence|--self-test" ;;
  esac
}

main "$@"
