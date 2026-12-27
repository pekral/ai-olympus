---
id: review
version: "0.1.0"
title: Review
description: Evaluate a candidate and return actionable findings to its owner.
category: reviews
sender: [agent]
receiver: [human, agent]
status: draft
---

# Review

## Subject

<!-- Identify the exact candidate and review recipient. -->
{{subject}}

## Review scope

<!-- Name the criteria, comparison baseline and exclusions. -->
{{review_scope}}

## Verdict

<!-- Choose approve, changes requested or inconclusive and explain why. -->
{{verdict}}

## Findings

<!-- For each issue give its location, evidence, impact and correction. If none, state the checks that found none. -->
{{findings}}

## Next action

<!-- Identify who should act and what would close the review. -->
{{next_action}}
