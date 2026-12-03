#!/usr/bin/env bash
# Deterministic routing for a bounded Splinter threat-area preflight.
set -euo pipefail

usage() {
  printf '%s\n' 'Usage: security-threat-preflight.sh --tier <tier> --forced <signal> --base <sha> --head <sha> --fingerprint <file> --artifact <file>' >&2
}

emit() {
  printf 'applicable=%s\naction=%s\nreason=%s\n' "$1" "$2" "$3"
}

artifact_is_reusable() {
  local base="$1" head="$2" fingerprint="$3" artifact="$4"
  [[ -f "$artifact" ]] && jq -e --arg base "$base" --arg head "$head" --arg fp "$fingerprint" '
    def nonblank: type == "string" and test("\\S");
    def pointer: nonblank and test("^[^[:space:]][^\\r\\n]*:[1-9][0-9]*$");
    def pointers: type == "array" and length > 0 and all(.[]; pointer);
    type == "object" and
    (.base | type == "string" and . == $base) and
    (.head | type == "string" and . == $head) and
    (.diff_fingerprint | type == "string" and . == $fp) and
    (.classification | type == "object" and .tier == "CRITICAL" and .forced == "auth-security-secrets") and
    (.threats | type == "array" and length > 0) and
    all(.threats[];
      type == "object" and
      (.id | nonblank) and
      (.safe_invariant | nonblank) and
      (.implementation | pointers) and
      (.proof | pointers)) and
    ((.threats | map(.id) | unique | length) == (.threats | length))
  ' "$artifact" >/dev/null 2>&1
}

route() {
  local tier="$1" forced="$2" base="$3" head="$4" fingerprint_file="$5" artifact="$6" fingerprint
  if [[ "$tier" != CRITICAL || "$forced" != auth-security-secrets ]]; then
    emit no not-applicable not-security-control
    return 0
  fi
  if [[ ! "$base" =~ ^[0-9a-f]{40,64}$ || ! "$head" =~ ^[0-9a-f]{40,64}$ ]]; then
    emit yes dispatch invalid-revision-pin
    return 0
  fi
  if [[ ! -r "$fingerprint_file" ]]; then
    emit yes dispatch missing-fingerprint
    return 0
  fi
  fingerprint="$(tr -d '\r\n' < "$fingerprint_file")"
  if [[ ! "$fingerprint" =~ ^[0-9a-f]{40,64}$ ]]; then
    emit yes dispatch invalid-fingerprint
    return 0
  fi
  if artifact_is_reusable "$base" "$head" "$fingerprint" "$artifact"; then
    emit yes reuse current-artifact
  else
    emit yes dispatch artifact-stale-or-invalid
  fi
}

cleanup_fixture() {
  local root="$1" fingerprint_file="$2" artifact="$3"
  rm -f -- "$fingerprint_file" "$artifact"
  rmdir -- "$root"
}

assert_action() {
  local expected="$1" base="$2" head="$3" fingerprint_file="$4" artifact="$5" output
  output="$(route CRITICAL auth-security-secrets "$base" "$head" "$fingerprint_file" "$artifact")"
  [[ "$output" == *$'\naction='"$expected"$'\n'* || "$output" == action="$expected"$'\n'* ]]
}

self_test() {
  local root fingerprint_file artifact base head fingerprint
  root="$(mktemp -d)"
  fingerprint_file="$root/fingerprint"; artifact="$root/preflight.json"
  base='aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'
  head='bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb'
  fingerprint='cccccccccccccccccccccccccccccccccccccccc'
  trap 'cleanup_fixture "$root" "$fingerprint_file" "$artifact"' RETURN
  printf '%s' "$fingerprint" >"$fingerprint_file"
  printf '%s' '{"base":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa","head":"bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb","diff_fingerprint":"cccccccccccccccccccccccccccccccccccccccc","classification":{"tier":"CRITICAL","forced":"auth-security-secrets"},"threats":[{"id":"T-1","safe_invariant":"request is authorized","implementation":["commands/_shared/security-threat-preflight.sh:20"],"proof":["commands/_shared/security-threat-preflight.sh:76"]}]}' >"$artifact"
  assert_action reuse "$base" "$head" "$fingerprint_file" "$artifact"
  local route_off
  route_off=$'applicable=no\naction=not-applicable\nreason=not-security-control'
  [[ "$(route STANDARD auth-security-secrets "$base" "$head" "$fingerprint_file" "$artifact")" == "$route_off" ]]
  [[ "$(route CRITICAL another-signal "$base" "$head" "$fingerprint_file" "$artifact")" == "$route_off" ]]
  jq '.classification.forced = "another-signal"' "$artifact" >"$root/other-classification"
  mv "$root/other-classification" "$artifact"
  assert_action dispatch "$base" "$head" "$fingerprint_file" "$artifact"
  printf '%s' '{' >"$artifact"
  assert_action dispatch "$base" "$head" "$fingerprint_file" "$artifact"
  printf '%s' 'null' >"$artifact"
  assert_action dispatch "$base" "$head" "$fingerprint_file" "$artifact"
  printf '%s' '{"base":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa","head":"bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb","diff_fingerprint":"cccccccccccccccccccccccccccccccccccccccc","classification":{"tier":"CRITICAL","forced":"auth-security-secrets"},"threats":"T-1"}' >"$artifact"
  assert_action dispatch "$base" "$head" "$fingerprint_file" "$artifact"
  printf '%s' '{"base":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa","head":"bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb","diff_fingerprint":"cccccccccccccccccccccccccccccccccccccccc","classification":{"tier":"CRITICAL","forced":"auth-security-secrets"},"threats":[]}' >"$artifact"
  assert_action dispatch "$base" "$head" "$fingerprint_file" "$artifact"
  printf '%s' '{"base":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa","head":"bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb","diff_fingerprint":"cccccccccccccccccccccccccccccccccccccccc","classification":{"tier":"CRITICAL","forced":"auth-security-secrets"},"threats":[{"id":"T-1","safe_invariant":"request is authorized","implementation":["commands/_shared/security-threat-preflight.sh:20"],"proof":["commands/_shared/security-threat-preflight.sh:76"]},{"id":"T-1","safe_invariant":"request is authorized","implementation":["commands/_shared/security-threat-preflight.sh:20"],"proof":["commands/_shared/security-threat-preflight.sh:76"]}]}' >"$artifact"
  assert_action dispatch "$base" "$head" "$fingerprint_file" "$artifact"
  printf '%s' '{"base":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa","head":"bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb","diff_fingerprint":"cccccccccccccccccccccccccccccccccccccccc","classification":{"tier":"CRITICAL","forced":"auth-security-secrets"},"threats":[{"id":"T-1","safe_invariant":"request is authorized","implementation":"commands/_shared/security-threat-preflight.sh:20","proof":[]}]}' >"$artifact"
  assert_action dispatch "$base" "$head" "$fingerprint_file" "$artifact"
  printf '%s' '{"base":"dddddddddddddddddddddddddddddddddddddddd","head":"bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb","diff_fingerprint":"cccccccccccccccccccccccccccccccccccccccc","classification":{"tier":"CRITICAL","forced":"auth-security-secrets"},"threats":[{"id":"T-1","safe_invariant":"request is authorized","implementation":["commands/_shared/security-threat-preflight.sh:20"],"proof":["commands/_shared/security-threat-preflight.sh:76"]}]}' >"$artifact"
  assert_action dispatch "$base" "$head" "$fingerprint_file" "$artifact"
  printf '%s' '{"base":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa","head":"dddddddddddddddddddddddddddddddddddddddd","diff_fingerprint":"cccccccccccccccccccccccccccccccccccccccc","classification":{"tier":"CRITICAL","forced":"auth-security-secrets"},"threats":[{"id":"T-1","safe_invariant":"request is authorized","implementation":["commands/_shared/security-threat-preflight.sh:20"],"proof":["commands/_shared/security-threat-preflight.sh:76"]}]}' >"$artifact"
  assert_action dispatch "$base" "$head" "$fingerprint_file" "$artifact"
  printf '%s' '{"base":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa","head":"bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb","diff_fingerprint":"dddddddddddddddddddddddddddddddddddddddd","classification":{"tier":"CRITICAL","forced":"auth-security-secrets"},"threats":[{"id":"T-1","safe_invariant":"request is authorized","implementation":["commands/_shared/security-threat-preflight.sh:20"],"proof":["commands/_shared/security-threat-preflight.sh:76"]}]}' >"$artifact"
  assert_action dispatch "$base" "$head" "$fingerprint_file" "$artifact"
  cleanup_fixture "$root" "$fingerprint_file" "$artifact"
  trap - RETURN
  [[ ! -e "$fingerprint_file" && ! -e "$artifact" && ! -d "$root" ]]
  printf '%s\n' 'security-threat-preflight.sh: self-test passed'
}

if [[ "${1:-}" == --self-test ]]; then
  self_test
  exit 0
fi

tier=''; forced=''; base=''; head=''; fingerprint_file=''; artifact=''
while [[ $# -gt 0 ]]; do
  case "$1" in
    --tier) [[ $# -ge 2 ]] || { usage; exit 2; }; tier="$2"; shift 2 ;;
    --forced) [[ $# -ge 2 ]] || { usage; exit 2; }; forced="$2"; shift 2 ;;
    --base) [[ $# -ge 2 ]] || { usage; exit 2; }; base="$2"; shift 2 ;;
    --head) [[ $# -ge 2 ]] || { usage; exit 2; }; head="$2"; shift 2 ;;
    --fingerprint) [[ $# -ge 2 ]] || { usage; exit 2; }; fingerprint_file="$2"; shift 2 ;;
    --artifact) [[ $# -ge 2 ]] || { usage; exit 2; }; artifact="$2"; shift 2 ;;
    *) usage; exit 2 ;;
  esac
done

[[ -n "$tier" && -n "$forced" && -n "$base" && -n "$head" && -n "$fingerprint_file" && -n "$artifact" ]] || { usage; exit 2; }
route "$tier" "$forced" "$base" "$head" "$fingerprint_file" "$artifact"
