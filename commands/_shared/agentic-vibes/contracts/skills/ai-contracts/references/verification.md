---
id: verification
version: "0.1.0"
title: Verification
description: Test each acceptance criterion against a specific candidate.
category: verification
sender: [agent]
receiver: [human, agent]
status: draft
---

# Verification

## Subject

<!-- Identify the exact revisions or artifacts checked. -->
{{subject}}

## Environment

<!-- Identify the check surface, method and baseline. -->
{{environment}}

## Requirements

<!-- Repeat the row for each independently testable condition. Use pass, fail or unverified. -->

| Requirement | Expected | Actual | Result | Evidence |
| --- | --- | --- | --- | --- |
| {{requirement}} | {{expected}} | {{actual}} | {{result}} | {{evidence}} |

## Exceptions

<!-- Identify failed or unverified checks and scope limits. -->
{{exceptions}}

## Verdict

<!-- Use fail for any failed check, otherwise inconclusive for any unverified check, otherwise pass. Give the consequence. -->
{{verdict}}
