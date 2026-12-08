---
name: build-prototype
description: "Use when an assignment should become a runnable prototype with an interactive acceptance pass and repairs for defects found in the walkthrough."
license: MIT
metadata:
  author: "Petr Král (pekral.cz)"
---

Entry contract: from this skill directory, read the file printed by `bash ../_shared/resolve-command-helper.sh --entry`.

## Constraints

- Apply `@rules/git/general.md` and `@rules/security/general.md`.

## Use when

- The user explicitly asks for a prototype and hands over an assignment or tracker reference.

## Execution

Follow the command mapped by the entry contract with the original assignment and target project.

## Done when

- The command returns a runnable local candidate with observed scenario results, or names the exact blocker.
