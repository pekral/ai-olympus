#!/bin/sh
# Shared by the two Composer checker installers. Each supplies its pinned digest,
# matches_pin(), fail(), and the validated destination before calling this file.
context_ignores() {
    printf '%s\n' '/ai-code-graph' '/ai-code-graph.exe' '/ai-context-packer' '/ai-context-packer.exe' '/.install-*/' '/.olympus-context-tools'
}

instruction_ignores() {
    printf '%s\n' '/ai-instruction-checker' '/ai-instruction-checker.exe' '/.olympus-instruction-checker'
}

skill_ignores() {
    printf '%s\n' '/skill-checker' '/skill-checker.exe' '/.olympus-skill-checker'
}

# Never hide another installer's rejected collision on a later Composer run.
safe_to_ignore() {
    for path do
        if [ -e "$path" ] || [ -L "$path" ]; then
            git check-ignore -q -- "$path" 2>/dev/null || return 1
        fi
    done
}

prepare_checker_ignores() {
    ignore=.tools/.gitignore
    [ ! -L "$ignore" ] || fail 'Refusing a symbolic link at the install location.'
    layout=
    if [ -e "$ignore" ]; then
        [ -f "$ignore" ] || fail "Expected a regular file at $ignore"
        # A previous collision may have left only some of the generated groups.
        layout=$(tr -d '\r' <"$ignore"; echo end)
        [ "$layout" != end ] || return 0
        remaining=$layout
        # Groups can appear in any order as collisions are resolved.
        while [ "$remaining" != end ]; do
            before=$remaining
            for group in "$(printf '%s\n' /skill-checker /skill-checker.exe '/.install-*/')" \
                "$(context_ignores)" "$(instruction_ignores)" "$(skill_ignores)"; do
                remaining=${remaining#"$group
"}
            done
            [ "$remaining" != "$before" ] || return 0
        done
    fi
    if ! echo "$layout" | grep -Fxq '/ai-code-graph' && safe_to_ignore .tools/ai-code-graph .tools/ai-code-graph.exe .tools/ai-context-packer .tools/ai-context-packer.exe; then
        context_ignores >>"$ignore"
    fi
    if ! echo "$layout" | grep -Fxq '/ai-instruction-checker' && safe_to_ignore .tools/ai-instruction-checker .tools/ai-instruction-checker.exe; then
        instruction_ignores >>"$ignore"
    fi
    if ! echo "$layout" | grep -Fxq '/skill-checker' && safe_to_ignore .tools/skill-checker .tools/skill-checker.exe; then
        skill_ignores >>"$ignore"
    fi
}

prepare_checker() {
    checker_name=$1
    dest=$2
    receipt=.tools/.olympus-${checker_name#ai-}
    outside_git=no
    if [ -x "$dest" ] && matches_pin "$dest"; then
        if [ -f .tools/.gitignore ]; then prepare_checker_ignores; fi
        exit 0
    fi
    [ "${COMPOSER_DISABLE_NETWORK:-0}" = 0 ] || fail 'Composer disabled network access.'
    command -v git >/dev/null || fail 'Git is required for automatic installation.'
    [ ! -L .tools/.gitignore ] && [ ! -L "$receipt" ] || fail 'Refusing a symbolic link at the install location.'
    if ! git rev-parse --is-inside-work-tree >/dev/null 2>&1; then
        outside_git=yes
        if [ -e "$receipt" ]; then
            if [ ! -f "$receipt" ] || ! grep -Fxq "$checker_name" "$receipt"; then
                fail 'Invalid installation receipt.'
            fi
        elif [ -e "$dest" ]; then
            fail "Refusing to overwrite $dest."
        fi
    fi
    mkdir -p .tools
    prepare_checker_ignores
    if [ "$outside_git" = no ]; then
        git check-ignore -q -- "$dest" || fail "Ignore $dest before installation."
    fi
}

record_checker() {
    if [ "$outside_git" = yes ] && [ ! -e "$receipt" ]; then
        (set -C; echo "$checker_name" >"$receipt")
    fi
}
