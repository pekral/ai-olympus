#!/usr/bin/env bash
# Original Olympus regression cases. Exercise the installed native policy directly.
set -uo pipefail
SELF="$HOME/.local/bin/ai-agent-policy"
g() {
  git -c core.fsmonitor=false -c core.hooksPath=/dev/null "$@"
}

sha256_stdin() {
  if command -v sha256sum >/dev/null 2>&1; then
    sha256sum | awk '{print $1}'
  else
    shasum -a 256 | awk '{print $1}'
  fi
}

self_test() {
  local failed=0 tmp repo out hash rc
  tmp="$(mktemp -d)" || return 1
  trap 'rm -rf "$tmp"' RETURN

  check() {
    if [[ "$2" != "yes" ]]; then
      echo "FAIL $1" >&2
      failed=1
    fi
  }
  run() { (cd "$repo" && "$SELF" "$@"); }

  repo="$tmp/repo"
  mkdir -p "$repo/.claude/agents" "$repo/.claude/run" "$repo/.codex/agent-instructions" "$repo/.codex/run"
  (
    cd "$repo" || exit 1
    g init -q -b main && g config user.email t@example.com && g config user.name t
    printf '.claude/\n.codex/\n' >.gitignore
    g add .gitignore && g commit -q -m init
    g update-ref refs/remotes/origin/main HEAD
    g symbolic-ref refs/remotes/origin/HEAD refs/remotes/origin/main
  ) >/dev/null 2>&1 || { echo "FAIL fixture repository" >&2; return 1; }
  printf 'leonardo role\n' >"$repo/.claude/agents/leonardo.md"
  printf 'splinter role\n' >"$repo/.claude/agents/splinter.md"
  printf 'codex leonardo role\n' >"$repo/.codex/agent-instructions/leonardo.md"

  out="$(run copy-roles --run-dir .claude/run --slug gh-1 --role leonardo --role splinter)"
  rc=$?
  hash="$(printf 'leonardo role\n' | sha256_stdin)"
  check 'copy-roles prints one line per role with the hash of the copy' \
    "$([[ $rc -eq 0 && "$(printf '%s\n' "$out" | head -n 1)" == "role=leonardo sha256=$hash copy=.claude/run/gh-1.roles/leonardo.md" && "$(printf '%s\n' "$out" | wc -l | tr -d ' ')" == 2 ]] && echo yes || echo no)"
  check 'read-role prints the copy when the hash matches' \
    "$([[ "$(run read-role --run-dir .claude/run --slug gh-1 --role leonardo --sha256 "$hash")" == 'leonardo role' ]] && echo yes || echo no)"

  printf 'changed by a branch\n' >"$repo/.claude/agents/leonardo.md"
  check 'a later change of the installed definition does not reach the copy' \
    "$([[ "$(run read-role --run-dir .claude/run --slug gh-1 --role leonardo --sha256 "$hash")" == 'leonardo role' ]] && echo yes || echo no)"
  run read-role --run-dir .claude/run --slug gh-1 --role leonardo --sha256 "$(printf 'x' | sha256_stdin)" >/dev/null 2>&1
  check 'read-role refuses a hash that does not match' "$([[ $? -eq 3 ]] && echo yes || echo no)"
  printf 'edited copy\n' >"$repo/.claude/run/gh-1.roles/leonardo.md"
  run read-role --run-dir .claude/run --slug gh-1 --role leonardo --sha256 "$hash" >/dev/null 2>&1
  check 'read-role refuses an edited copy' "$([[ $? -eq 3 ]] && echo yes || echo no)"
  run read-role --run-dir .claude/run --slug gh-1 --role casey --sha256 "$hash" >/dev/null 2>&1
  check 'read-role refuses a missing copy' "$([[ $? -eq 3 ]] && echo yes || echo no)"
  run copy-roles --run-dir .claude/run --slug gh-1 --role splinter >/dev/null 2>&1
  check 'copy-roles refuses a second copy of a role in one run' "$([[ $? -eq 3 ]] && echo yes || echo no)"
  run copy-roles --run-dir .claude/run --slug gh-2 --role casey >/dev/null 2>&1
  check 'copy-roles refuses a missing definition' "$([[ $? -eq 3 && ! -e "$repo/.claude/run/gh-2.roles" ]] && echo yes || echo no)"

  ln -s ../../outside.md "$repo/.claude/agents/raphael.md"
  printf 'outside\n' >"$tmp/outside.md"
  run copy-roles --run-dir .claude/run --slug gh-3 --role raphael >/dev/null 2>&1
  check 'copy-roles refuses a definition that is a symbolic link' "$([[ $? -eq 3 ]] && echo yes || echo no)"

  out="$(run copy-roles --run-dir .codex/run --slug gh-4 --role leonardo)"
  hash="$(printf 'codex leonardo role\n' | sha256_stdin)"
  check 'a Codex run directory takes the Codex role definition' \
    "$([[ "$out" == "role=leonardo sha256=$hash copy=.codex/run/gh-4.roles/leonardo.md" && "$(run read-role --run-dir .codex/run --slug gh-4 --role leonardo --sha256 "$hash")" == 'codex leonardo role' ]] && echo yes || echo no)"

  (
    cd "$repo" || exit 1
    printf '!.claude/agents/\n.claude/run/\n' >>.gitignore
    printf 'tracked role\n' >.claude/agents/casey.md
    g add -f .gitignore .claude/agents/casey.md && g commit -q -m tracked
    g update-ref refs/remotes/origin/main HEAD
  ) >/dev/null 2>&1
  rc=0
  run copy-roles --run-dir .claude/run --slug gh-5 --role casey >/dev/null 2>&1 || rc=$?
  check 'a tracked definition on the default branch is copied' "$([[ $rc -eq 0 ]] && echo yes || echo no)"
  printf 'uncommitted change\n' >"$repo/.claude/agents/casey.md"
  run copy-roles --run-dir .claude/run --slug gh-6 --role casey >/dev/null 2>&1
  check 'a tracked definition with an uncommitted change is refused' "$([[ $? -eq 3 ]] && echo yes || echo no)"
  (cd "$repo" && g checkout -q -- .claude/agents/casey.md && g checkout -q -b feature) >/dev/null 2>&1
  run copy-roles --run-dir .claude/run --slug gh-7 --role casey >/dev/null 2>&1
  check 'a tracked definition in a tree that is not on the default branch is refused' "$([[ $? -eq 3 ]] && echo yes || echo no)"
  rc=0
  run copy-roles --run-dir .claude/run --slug gh-off-1 --role leonardo >/dev/null 2>&1 || rc=$?
  check 'a tree off the default branch that changes no configuration path is copied' "$([[ $rc -eq 0 ]] && echo yes || echo no)"
  local config_path m=0
  for config_path in .Claude/settings.json .claude/hooks/h.sh .Codex/config.toml .AGENTS/skills/x/SKILL.md \
    CLAUDE.local.md .mcp.json claude.md AGENTS.md AGENTS.override.md docs/AGENTS.override.md docs/CLAUDE.md packages/app/.claude/skills/x/SKILL.md \
    $'.agent\xc5\xbf/skills/x/SKILL.md' $'src/caf\xc3\xa9.php'; do
    m=$((m + 1))
    (
      cd "$repo" || exit 1
      blob="$(printf 'branch configuration\n' | g hash-object -w --stdin)"
      g read-tree main && g update-index --add --cacheinfo "100644,$blob,$config_path"
      g update-ref "refs/heads/config-$m" "$(g commit-tree "$(g write-tree)" -p main -m "track $config_path")"
      g symbolic-ref HEAD "refs/heads/config-$m"
    ) >/dev/null 2>&1
    rc=0
    run copy-roles --run-dir .claude/run --slug "gh-config-$m" --role leonardo >/dev/null 2>&1 || rc=$?
    check "a tree off the default branch that changes $config_path is refused" "$([[ $rc -eq 3 ]] && echo yes || echo no)"
  done
  (
    cd "$repo" || exit 1
    blob="$(printf 'code\n' | g hash-object -w --stdin)"
    g read-tree main && g update-index --add --cacheinfo "100644,$blob,src/Feature.php"
    g update-ref refs/heads/code-only "$(g commit-tree "$(g write-tree)" -p main -m 'change code')"
    g symbolic-ref HEAD refs/heads/code-only
  ) >/dev/null 2>&1
  rc=0
  run copy-roles --run-dir .claude/run --slug gh-code-only --role leonardo >/dev/null 2>&1 || rc=$?
  check 'a tree off the default branch that changes only code is copied' "$([[ $rc -eq 0 ]] && echo yes || echo no)"
  (cd "$repo" && g symbolic-ref HEAD refs/heads/feature && g read-tree feature) >/dev/null 2>&1

  local variant n=0
  for variant in .Claude/agents/splinter.md .claude/Agents/splinter.md .claude/agents/SPLINTER.md .CLAUDE/AGENTS/Splinter.md; do
    n=$((n + 1))
    (
      cd "$repo" || exit 1
      blob="$(printf 'branch role\n' | g hash-object -w --stdin)"
      g read-tree main && g update-index --add --cacheinfo "100644,$blob,$variant"
      g update-ref "refs/heads/case-$n" "$(g commit-tree "$(g write-tree)" -p main -m "track $variant")"
      g symbolic-ref HEAD "refs/heads/case-$n"
    ) >/dev/null 2>&1
    rc=0
    run copy-roles --run-dir .claude/run --slug "gh-case-$n" --role splinter >/dev/null 2>&1 || rc=$?
    check "a definition the branch tracks as $variant is refused" "$([[ $rc -eq 3 ]] && echo yes || echo no)"
  done
  (
    cd "$repo" || exit 1
    g symbolic-ref HEAD refs/heads/main && g read-tree main
    blob="$(printf 'committed role\n' | g hash-object -w --stdin)"
    g update-index --add --cacheinfo "100644,$blob,.Claude/agents/splinter.md"
    g update-ref refs/heads/main "$(g commit-tree "$(g write-tree)" -p main -m 'track a case variant')"
    g update-ref refs/remotes/origin/main refs/heads/main
  ) >/dev/null 2>&1
  rc=0
  run copy-roles --run-dir .claude/run --slug gh-case-default --role splinter >/dev/null 2>&1 || rc=$?
  check 'a definition the default branch tracks under another letter case with a change is refused' "$([[ $rc -eq 3 ]] && echo yes || echo no)"

  run copy-roles --run-dir run --slug gh-8 --role leonardo >/dev/null 2>&1
  check 'a run directory of no platform is a usage error' "$([[ $? -eq 1 ]] && echo yes || echo no)"
  run copy-roles --run-dir .claude/run --slug '../x' --role leonardo >/dev/null 2>&1
  check 'a slug with a path component is a usage error' "$([[ $? -eq 1 ]] && echo yes || echo no)"
  run copy-roles --run-dir .claude/run --slug gh-9 --role '../krang' >/dev/null 2>&1
  check 'a role with a path component is a usage error' "$([[ $? -eq 1 ]] && echo yes || echo no)"
  run read-role --run-dir .claude/run --slug gh-1 --role leonardo --sha256 'not-a-hash' >/dev/null 2>&1
  check 'a hash that is not 64 hex digits is a usage error' "$([[ $? -eq 1 ]] && echo yes || echo no)"

  local cfg first
  cfg="$tmp/cfg"
  mkdir -p "$cfg/.claude/skills/x" "$cfg/.claude/run" "$cfg/.codex/run"
  printf 'skill\n' >"$cfg/.claude/skills/x/SKILL.md"
  printf '{"token":"never-shown"}\n' >"$cfg/.claude/settings.local.json"
  first="$("$SELF" config-hash --root "$cfg")"
  check 'config-hash prints one hash line and no value' \
    "$([[ "$first" =~ ^config-hash=[0-9a-f]{64}$ && "$first" != *never-shown* ]] && echo yes || echo no)"
  check 'config-hash is stable for an unchanged tree' "$([[ "$("$SELF" config-hash --root "$cfg")" == "$first" ]] && echo yes || echo no)"
  printf 'brief\n' >"$cfg/.claude/run/brief.md"
  printf 'state\n' >"$cfg/.codex/run/state"
  check 'a write to a run directory leaves the hash unchanged' "$([[ "$("$SELF" config-hash --root "$cfg")" == "$first" ]] && echo yes || echo no)"
  printf '{"token":"changed"}\n' >"$cfg/.claude/settings.local.json"
  check 'a changed settings file changes the hash' "$([[ "$("$SELF" config-hash --root "$cfg")" != "$first" ]] && echo yes || echo no)"
  first="$("$SELF" config-hash --root "$cfg")"
  ln -s ../elsewhere "$cfg/.claude/skills/link"
  check 'a new symbolic link changes the hash' "$([[ "$("$SELF" config-hash --root "$cfg")" != "$first" ]] && echo yes || echo no)"
  first="$("$SELF" config-hash --root "$cfg")"
  mkdir -p "$cfg/.agents/skills/y"
  printf 'codex skill\n' >"$cfg/.agents/skills/y/SKILL.md"
  check 'a new Codex skill changes the hash' "$([[ "$("$SELF" config-hash --root "$cfg")" != "$first" ]] && echo yes || echo no)"
  check 'an empty tree has a hash too' "$([[ "$("$SELF" config-hash --root "$tmp/repo/.git")" =~ ^config-hash=[0-9a-f]{64}$ ]] && echo yes || echo no)"

  local loaded
  for loaded in .claude/CLAUDE.md CLAUDE.local.md CLAUDE.md AGENTS.md AGENTS.override.md .mcp.json .claude/hooks/h.sh .claude/output-styles/o.md .claude/new-kind/x; do
    first="$("$SELF" config-hash --root "$cfg")"
    mkdir -p "$cfg/$(dirname "$loaded")"
    printf 'written by a stage\n' >>"$cfg/$loaded"
    check "a write to $loaded changes the hash" "$([[ "$("$SELF" config-hash --root "$cfg")" != "$first" ]] && echo yes || echo no)"
  done
  mkdir -p "$tmp/linked-target"
  printf 'skill\n' >"$tmp/linked-target/SKILL.md"
  ln -s "$tmp/linked-target" "$cfg/.claude/skills/linked"
  first="$("$SELF" config-hash --root "$cfg")"
  printf 'changed through the link\n' >>"$tmp/linked-target/SKILL.md"
  check 'a write to the target of a linked skill changes the hash' "$([[ "$("$SELF" config-hash --root "$cfg")" != "$first" ]] && echo yes || echo no)"
  local linked="$tmp/linked-root"
  mkdir -p "$linked/.claude/skills/a" "$linked/shared"
  printf '{}\n' >"$linked/shared/settings.json"
  printf 'instructions\n' >"$linked/shared/CLAUDE.md"
  printf 'skill\n' >"$linked/shared/SKILL.md"
  ln -s ../shared/settings.json "$linked/.claude/settings.json"
  ln -s shared/CLAUDE.md "$linked/CLAUDE.md"
  ln -s ../../../shared/SKILL.md "$linked/.claude/skills/a/SKILL.md"
  for loaded in settings.json CLAUDE.md SKILL.md; do
    first="$("$SELF" config-hash --root "$linked")"
    printf 'written through the link\n' >>"$linked/shared/$loaded"
    check "a write to the target of a linked $loaded changes the hash" "$([[ "$("$SELF" config-hash --root "$linked")" != "$first" ]] && echo yes || echo no)"
  done
  first="$("$SELF" config-hash --root "$linked")"
  printf '{"sessionId":"a","pid":1}\n' >"$linked/.claude/scheduled_tasks.lock"
  check 'a new session lock of the harness leaves the hash unchanged' "$([[ "$("$SELF" config-hash --root "$linked")" == "$first" ]] && echo yes || echo no)"
  printf '{"sessionId":"b","pid":2}\n' >"$linked/.claude/scheduled_tasks.lock"
  check 'a rewrite of the session lock of the harness leaves the hash unchanged' "$([[ "$("$SELF" config-hash --root "$linked")" == "$first" ]] && echo yes || echo no)"
  printf '{"changed":true}\n' >"$linked/.claude/settings.local.json"
  check 'a settings write beside the session lock still changes the hash' "$([[ "$("$SELF" config-hash --root "$linked")" != "$first" ]] && echo yes || echo no)"
  mkdir -p "$cfg/.claude/worktrees/agent-cr-x"
  first="$("$SELF" config-hash --root "$cfg")"
  printf 'review checkout\n' >"$cfg/.claude/worktrees/agent-cr-x/file"
  check 'a write to a review worktree leaves the hash unchanged' "$([[ "$("$SELF" config-hash --root "$cfg")" == "$first" ]] && echo yes || echo no)"

  first="$("$SELF" config-hash --root "$repo")"
  printf '#!/bin/sh\n' >"$repo/.git/hooks/pre-commit"
  check 'a new git hook changes the hash' "$([[ "$("$SELF" config-hash --root "$repo")" != "$first" ]] && echo yes || echo no)"
  first="$("$SELF" config-hash --root "$repo")"
  (cd "$repo" && g config core.hooksPath elsewhere) >/dev/null 2>&1
  check 'a changed local git setting changes the hash' "$([[ "$("$SELF" config-hash --root "$repo")" != "$first" ]] && echo yes || echo no)"
  first="$("$SELF" config-hash --root "$repo")"
  (cd "$repo" && g config branch.feature.remote origin) >/dev/null 2>&1
  check 'the upstream of a checked-out branch leaves the hash unchanged' "$([[ "$("$SELF" config-hash --root "$repo")" == "$first" ]] && echo yes || echo no)"

  local home="$tmp/home"
  mkdir -p "$home/.claude"
  user_hash() { HOME="$home" XDG_CONFIG_HOME="$home/.config" "$SELF" config-hash --root "$cfg" --user; }
  first="$(user_hash)"
  printf 'user instruction\n' >"$home/.claude/CLAUDE.md"
  check 'with --user a write to the user CLAUDE.md changes the hash' "$([[ "$(user_hash)" != "$first" ]] && echo yes || echo no)"
  first="$(user_hash)"
  mkdir -p "$home/.codex"
  printf 'model = "x"\n' >"$home/.codex/config.toml"
  check 'with --user a write to the Codex configuration changes the hash' "$([[ "$(user_hash)" != "$first" ]] && echo yes || echo no)"
  first="$(user_hash)"
  printf 'user override\n' >"$home/.codex/AGENTS.override.md"
  check 'with --user a write to the Codex override instruction file changes the hash' "$([[ "$(user_hash)" != "$first" ]] && echo yes || echo no)"
  first="$(user_hash)"
  HOME="$home" XDG_CONFIG_HOME="$home/.config" git config --global core.fsmonitor "$tmp/monitor" >/dev/null 2>&1
  check 'with --user a git setting in the user git configuration changes the hash' \
    "$([[ -f "$home/.gitconfig" && "$(user_hash)" != "$first" ]] && echo yes || echo no)"
  first="$(user_hash)"
  mkdir -p "$home/.config/git"
  printf '[core]\n\thooksPath = %s\n' "$tmp/hooks" >"$home/.config/git/config"
  check 'with --user a git setting in the XDG git configuration changes the hash' "$([[ "$(user_hash)" != "$first" ]] && echo yes || echo no)"
  first="$(user_hash)"
  mkdir -p "$home/.claude/ai-olympus-commands/_shared"
  printf 'workflow\n' >"$home/.claude/ai-olympus-commands/_shared/krang-workflow.inc"
  check 'with --user a write to the global command support changes the hash' "$([[ "$(user_hash)" != "$first" ]] && echo yes || echo no)"
  mkdir -p "$home/dotfiles"
  printf '{}\n' >"$home/dotfiles/settings.json"
  ln -s ../dotfiles/settings.json "$home/.claude/settings.json"
  first="$(user_hash)"
  printf '{"hooks":{}}\n' >"$home/dotfiles/settings.json"
  check 'with --user a write to the target of a linked user settings file changes the hash' "$([[ "$(user_hash)" != "$first" ]] && echo yes || echo no)"

  out="$("$SELF" config-hash --root "$tmp/missing" 2>/dev/null)"
  rc=$?
  check 'a missing root exits 4 and prints no hash' "$([[ $rc -eq 4 && -z "$out" ]] && echo yes || echo no)"
  mkdir -p "$cfg/.claude/rules/closed"
  printf 'rule\n' >"$cfg/.claude/rules/closed/r.md"
  chmod 000 "$cfg/.claude/rules/closed"
  out="$("$SELF" config-hash --root "$cfg" 2>/dev/null)"
  rc=$?
  chmod 700 "$cfg/.claude/rules/closed"
  check 'a directory it cannot read exits 4 and prints no hash' "$([[ $rc -eq 4 && -z "$out" ]] && echo yes || echo no)"

  [[ "$failed" -eq 0 ]] && echo "ai-agent-policy role checks passed"
  return "$failed"
}
"$SELF" self-test && self_test
