#!/usr/bin/env bash
# The `Raised by` values of a review finding that the independent security view contributed.
# `skills/_shared/extract-findings.sh` sources this file to mark such a finding as security-relevant.
# Lowercase ERE, matched without anchors against the lowercased value.
# shellcheck disable=SC2034
SECURITY_VIEW_RE='splinter|leonardo-security|both'

# Canonical schema-2 attribution values consumed by the generic finding extractor.
# shellcheck disable=SC2034
SECURITY_VIEW_ORIGINS='{"raised":"splinter","inline":"leonardo-security","other":"not-splinter"}'
