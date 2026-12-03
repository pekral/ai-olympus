#!/usr/bin/env bash
# Permit a standalone documentation audit to preflight a scoped repair and then create only a Draft documentation PR.
set -euo pipefail

SCRIPT_PATH="$(cd -- "$(dirname -- "$0")" && pwd -P)/$(basename -- "$0")"
PROGRAM="${SCRIPT_PATH##*/}"
SCAN_DIR=''
SELF_TEST_TMP=''

cleanup() {
    [[ -z "$SCAN_DIR" ]] || rm -rf -- "$SCAN_DIR"
    [[ -z "$SELF_TEST_TMP" ]] || rm -rf -- "$SELF_TEST_TMP"
}
trap cleanup EXIT

usage() {
    printf 'Usage: %s <preflight|final> --base <commit> --findings <json> --scope <existing-doc-path> [--scope <existing-doc-path>] [--allow-new <docs-path>]...\n' "$PROGRAM" >&2
    printf '       %s --self-test\n' "$PROGRAM" >&2
}

is_safe_repo_path() {
    [[ -n "$1" && "$1" != /* && "$1" != */ && "$1" != *$'\n'* && "$1" != *$'\r'* ]] || return 1
    case "/$1/" in */../*|*///*|*/./*) return 1 ;; esac
}

is_regular_documentation_path() {
    local path="$1" lower
    lower="$(printf '%s' "$path" | tr '[:upper:]' '[:lower:]')"
    case "$path" in README.md|CHANGELOG.md|docs/*.md) ;; *) return 1 ;; esac
    case "/$lower/" in
        */.github/*|*/.codex/*|*/.claude/*|*/.agents/*|*/.ai/*|*/metadata/*|*/agents/*|*/rules/*|*/skills/*|*/product/*|*/memory/*|*/agents.md/*|*/claude.md/*|*/rules.md/*|*/skills.md/*|*/product.md/*) return 1 ;;
    esac
}

in_exact_scope() {
    local path="$1" allowed
    for allowed in "${SCOPE[@]}" ${ALLOW_NEW[@]+"${ALLOW_NEW[@]}"}; do
        [[ "$allowed" == "$path" ]] && return 0
    done
    return 1
}

new_path_allowed() {
    local path="$1" allowed
    for allowed in ${ALLOW_NEW[@]+"${ALLOW_NEW[@]}"}; do
        [[ "$allowed" == "$path" ]] && return 0
    done
    return 1
}

refuse() {
    emit_result refuse none "$1"
    exit 3
}

emit_result() {
    printf 'status=%s\npr_action=%s\nfindings=%s\nchanged_paths=%s\n' "$1" "$2" "$FINDING_COUNT" "$CHANGED_COUNT"
    [[ -z "${3:-}" ]] || printf 'reason=%s\n' "$3"
}

require_regular_base_or_index_entry() {
    local path="$1" entry
    if git cat-file -e "$BASE:$path" 2>/dev/null; then
        [[ "$(git cat-file -t "$BASE:$path")" == blob ]] || refuse "base-not-regular-file:$path"
        [[ "$(git ls-tree "$BASE" -- "$path")" == 100644\ * ]] || refuse "base-not-regular-file:$path"
    fi
    entry="$(git ls-files -s -- "$path")" || refuse "index-scan-failed:$path"
    [[ -z "$entry" || "$entry" == 100644\ * ]] || refuse "index-not-regular-file:$path"
}

require_non_symlink_parents() {
    local path="$1" rest="$1" parent='' component entry
    while [[ "$rest" == */* ]]; do
        component="${rest%%/*}"
        rest="${rest#*/}"
        parent="${parent:+$parent/}$component"
        [[ ! -L "$parent" ]] || refuse "symlink-parent:$path"
        if git cat-file -e "$BASE:$parent" 2>/dev/null; then
            [[ "$(git cat-file -t "$BASE:$parent")" == tree ]] || refuse "base-symlink-parent:$path"
        fi
        entry="$(git ls-files -s -- "$parent")" || refuse "index-scan-failed:$path"
        [[ -z "$entry" || "$entry" != 120000\ * ]] || refuse "index-symlink-parent:$path"
    done
}

require_current_scope_leaf() {
    local path="$1"
    [[ -f "$path" && ! -L "$path" && ! -x "$path" ]] || refuse "scope-worktree-not-regular-file:$path"
}

check_path() {
    local path="$1"
    CHANGED_COUNT=$((CHANGED_COUNT + 1))
    is_safe_repo_path "$path" || refuse "unsafe-path:$path"
    is_regular_documentation_path "$path" || refuse "outside-regular-docs-scope:$path"
    in_exact_scope "$path" || refuse "outside-trusted-docs-scope:$path"
    require_non_symlink_parents "$path"
    require_regular_base_or_index_entry "$path"
    if ! git cat-file -e "$BASE:$path" 2>/dev/null && ! new_path_allowed "$path"; then
        refuse "new-doc-path-not-authorized:$path"
    fi
    if [[ -e "$path" || -L "$path" ]]; then
        [[ -f "$path" && ! -L "$path" && ! -x "$path" ]] || refuse "worktree-not-regular-file:$path"
    fi
}

check_name_status() {
    local status first second
    while :; do
        if IFS= read -r -d '' status; then
            case "$status" in
                R*|C*)
                    IFS= read -r -d '' first || refuse truncated-rename-record
                    IFS= read -r -d '' second || refuse truncated-rename-record
                    check_path "$first"
                    check_path "$second"
                    ;;
                A|M|D|U|X|B) IFS= read -r -d '' first || refuse truncated-change-record; check_path "$first" ;;
                T) refuse type-change-record ;;
                *) refuse "unknown-change-status:$status" ;;
            esac
        else
            [[ -z "$status" ]] || refuse truncated-status-record
            return 0
        fi
    done
}

check_untracked() {
    local path
    while :; do
        if IFS= read -r -d '' path; then
            check_path "$path"
        else
            [[ -z "$path" ]] || refuse truncated-untracked-record
            return 0
        fi
    done
}

load_findings() {
    [[ -f "$FINDINGS" && ! -L "$FINDINGS" ]] || { printf '%s: findings file is unavailable\n' "$PROGRAM" >&2; return 2; }
    if ! FINDING_COUNT="$(jq -er '
        . as $findings
        | if ($findings | type) != "array" then error("findings are not an array")
          elif all($findings[];
            (.documentation.path | type == "string" and length > 0) and
            (.implementation.path | type == "string" and length > 0) and
            (.implementation.line | type == "number" and . >= 1 and . == floor)
          ) then ($findings | length)
          else error("invalid finding")
          end
    ' "$FINDINGS" 2>/dev/null)"; then
        printf '%s: findings must contain documentation.path and implementation.path:line\n' "$PROGRAM" >&2
        return 2
    fi
}

blocked() {
    emit_result blocked none "$1"
    exit 2
}

prepare_git_reader() {
    local variable key version
    for variable in "${!GIT_@}"; do unset "$variable"; done
    export GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1 GIT_ATTR_NOSYSTEM=1
    export GIT_NO_REPLACE_OBJECTS=1 GIT_NO_LAZY_FETCH=1 GIT_OPTIONAL_LOCKS=0
    export GIT_LITERAL_PATHSPECS=1 GIT_PAGER=cat GIT_TERMINAL_PROMPT=0 GIT_ALLOW_PROTOCOL=''
    export GIT_CONFIG_COUNT=6
    export GIT_CONFIG_KEY_0=core.fsmonitor GIT_CONFIG_VALUE_0=false
    export GIT_CONFIG_KEY_1=core.hooksPath GIT_CONFIG_VALUE_1=/dev/null
    export GIT_CONFIG_KEY_2=core.attributesFile GIT_CONFIG_VALUE_2=/dev/null
    export GIT_CONFIG_KEY_3=submodule.recurse GIT_CONFIG_VALUE_3=false
    export GIT_CONFIG_KEY_4=core.untrackedCache GIT_CONFIG_VALUE_4=false
    export GIT_CONFIG_KEY_5=core.fileMode GIT_CONFIG_VALUE_5=true

    version="$(git version)" || blocked unsupported-git-version
    [[ "$version" =~ ^git\ version\ ([0-9]+)\.([0-9]+) ]] || blocked unsupported-git-version
    # Older Git interprets core.fsmonitor=false as a program name.
    (( BASH_REMATCH[1] > 2 || (BASH_REMATCH[1] == 2 && BASH_REMATCH[2] >= 36) )) || blocked unsupported-git-version
    # Inspect names before reading objects or the index. Refuse includes before Git can load them.
    git config --no-includes --null --name-only --list > "$SCAN_DIR/config" || refuse config-scan-failed
    while IFS= read -r -d '' key; do
        case "$key" in
            include.path|includeif.*.path|hook.*.command|filter.*.clean|filter.*.process|filter.*.smudge|\
            diff.external|diff.*.command|diff.*.textconv|extensions.partialclone|remote.*.promisor|\
            core.alternaterefscommand|core.worktree) refuse unsupported-repository-config ;;
        esac
    done < "$SCAN_DIR/config"
    [[ -z "$key" ]] || refuse truncated-config-record
    [[ "$(git rev-parse --show-toplevel)" == "$(pwd -P)" ]] || refuse repository-root-required
}

verify_index_bytes() {
    local record header path parent mode oid raw_oid
    local index_header='^H (100644|100755|120000) ([0-9a-f]{40}|[0-9a-f]{64}) 0$'
    git ls-files -v --stage -z > "$SCAN_DIR/index" || refuse index-scan-failed
    while IFS= read -r -d '' record; do
        [[ "$record" == *$'\t'* ]] || refuse invalid-index-entry
        header="${record%%$'\t'*}"
        path="${record#*$'\t'}"
        # H is an ordinary tracked entry. Refuse hidden flags, unmerged stages and unknown modes.
        [[ "$header" =~ $index_header ]] || refuse unsupported-index-entry
        mode="${BASH_REMATCH[1]}"
        oid="${BASH_REMATCH[2]}"
        is_safe_repo_path "$path" || refuse unsafe-index-path
        if in_exact_scope "$path"; then continue; fi
        parent="$path"
        while [[ "$parent" == */* ]]; do
            parent="${parent%/*}"
            [[ ! -L "$parent" ]] || refuse changed-tracked-path
        done
        if [[ "$mode" == 120000 ]]; then
            [[ -L "$path" ]] || refuse changed-tracked-path
            readlink "./$path" > "$SCAN_DIR/link" || refuse unreadable-tracked-path
            git cat-file blob "$oid" > "$SCAN_DIR/blob" || refuse unreadable-index-blob
            printf '\n' >> "$SCAN_DIR/blob"
            cmp -s "$SCAN_DIR/link" "$SCAN_DIR/blob" || refuse changed-tracked-path
        else
            [[ -f "$path" && ! -L "$path" ]] || refuse changed-tracked-path
            if [[ "$mode" == 100755 ]]; then
                [[ -x "$path" ]] || refuse changed-tracked-path
            else
                [[ ! -x "$path" ]] || refuse changed-tracked-path
            fi
            raw_oid="$(git hash-object --no-filters -- "$path")" || refuse unreadable-tracked-path
            [[ "$raw_oid" == "$oid" ]] || refuse changed-tracked-path
        fi
    done < "$SCAN_DIR/index"
    [[ -z "$record" ]] || refuse truncated-index-record
}

run_guard() {
    local action="$1"
    shift
    BASE=''; FINDINGS=''; FINDING_COUNT=0; CHANGED_COUNT=0
    SCOPE=(); ALLOW_NEW=()
    while [[ $# -gt 0 ]]; do
        case "$1" in
            --base|--findings|--scope|--allow-new)
                [[ $# -ge 2 ]] || { usage; return 2; }
                case "$1" in
                    --base) BASE="$2" ;;
                    --findings) FINDINGS="$2" ;;
                    --scope)
                        if ! is_safe_repo_path "$2" || ! is_regular_documentation_path "$2"; then
                            printf '%s: --scope must be an existing regular documentation path\n' "$PROGRAM" >&2
                            return 2
                        fi
                        SCOPE+=("$2")
                        ;;
                    --allow-new)
                        if ! is_safe_repo_path "$2" || ! is_regular_documentation_path "$2"; then
                            printf '%s: --allow-new must be a safe regular documentation path\n' "$PROGRAM" >&2
                            return 2
                        fi
                        ALLOW_NEW+=("$2")
                        ;;
                esac
                shift 2
                ;;
            *) usage; return 2 ;;
        esac
    done
    [[ -n "$BASE" && -n "$FINDINGS" && ${#SCOPE[@]} -gt 0 ]] || { usage; return 2; }
    SCAN_DIR="$(mktemp -d)" || blocked scan-directory-unavailable
    prepare_git_reader
    BASE="$(git rev-parse --verify --end-of-options "$BASE^{commit}")" || blocked invalid-base
    for path in "${SCOPE[@]}"; do
        git cat-file -e "$BASE:$path" 2>/dev/null || { printf '%s: --scope must name an existing base document\n' "$PROGRAM" >&2; return 2; }
        require_regular_base_or_index_entry "$path"
        require_non_symlink_parents "$path"
        require_current_scope_leaf "$path"
    done
    for path in ${ALLOW_NEW[@]+"${ALLOW_NEW[@]}"}; do
        require_non_symlink_parents "$path"
        git cat-file -e "$BASE:$path" 2>/dev/null && refuse "allow-new-already-exists:$path"
        if [[ "$action" == preflight ]]; then
            [[ ! -e "$path" && ! -L "$path" ]] || refuse "allow-new-present-before-repair:$path"
        fi
    done
    load_findings || blocked invalid-findings
    verify_index_bytes
    git diff --no-ext-diff --no-textconv --ignore-submodules=all --name-status -z --find-renames "$BASE" -- > "$SCAN_DIR/base" || refuse scan-failed:base
    git diff --no-ext-diff --no-textconv --ignore-submodules=none --cached --name-status -z --find-renames "$BASE" -- > "$SCAN_DIR/cached" || refuse scan-failed:cached
    git diff --no-ext-diff --no-textconv --ignore-submodules=all --name-status -z --find-renames -- > "$SCAN_DIR/worktree" || refuse scan-failed:worktree
    git ls-files --others --exclude-standard -z > "$SCAN_DIR/untracked" || refuse scan-failed:untracked
    check_name_status < "$SCAN_DIR/base"
    check_name_status < "$SCAN_DIR/cached"
    check_name_status < "$SCAN_DIR/worktree"
    check_untracked < "$SCAN_DIR/untracked"
    case "$action" in
        preflight)
            [[ "$CHANGED_COUNT" -eq 0 ]] || refuse changes-before-repair
            if [[ "$FINDING_COUNT" -eq 0 ]]; then
                emit_result noop none
            else
                emit_result repair none
            fi
            ;;
        final)
            if [[ "$FINDING_COUNT" -eq 0 ]]; then
                [[ "$CHANGED_COUNT" -eq 0 ]] || refuse changes-without-findings
                emit_result noop none
                return 0
            fi
            [[ "$CHANGED_COUNT" -gt 0 ]] || refuse findings-without-doc-repair
            emit_result allow draft
            ;;
        *) usage; return 2 ;;
    esac
}

self_test() {
    local repo base findings empty malformed output status failures=0 scan unsafe_name system_git policy_dir
    SELF_TEST_TMP="$(mktemp -d)"
    repo="$SELF_TEST_TMP/repo"
    mkdir -p "$repo/docs/marketing" "$repo/src" "$repo/.github/workflows"
    printf 'Guide\n' > "$repo/docs/guide.md"
    printf 'Article\n' > "$repo/docs/marketing/article.md"
    printf 'Readme\n' > "$repo/README.md"
    printf '<?php\n' > "$repo/src/App.php"
    git -C "$repo" init -q
    git -C "$repo" add .
    git -C "$repo" -c user.name=test -c user.email=test@example.test commit -qm init
    base="$(git -C "$repo" rev-parse HEAD)"
    system_git="$(command -v git)"
    findings="$SELF_TEST_TMP/findings.json"; empty="$SELF_TEST_TMP/empty.json"; malformed="$SELF_TEST_TMP/malformed.json"
    printf '[{"documentation":{"path":"docs/guide.md"},"implementation":{"path":"src/App.php","line":1}}]\n' > "$findings"
    printf '[]\n' > "$empty"
    printf '[{"documentation":null}]\n' > "$malformed"
    clean() {
        git -C "$repo" reset --hard -q
        git -C "$repo" clean -fdq
    }
    fake_git() {
        local label="$1" dir="$SELF_TEST_TMP/fake-$1"
        mkdir -p "$dir"
        {
            printf '#!/usr/bin/env bash\nmode=%q\nbase=%q\nsystem_git=%q\n' "$label" "$base" "$system_git"
            cat <<'FAKE_GIT'
args=" $* "
case "$mode:$1" in
    policy:config)
        [[ "$("$system_git" config --get core.fsmonitor)" == false &&
           "$("$system_git" config --get core.hooksPath)" == /dev/null &&
           "${GIT_NO_REPLACE_OBJECTS:-}" == 1 && "${GIT_CONFIG_GLOBAL:-}" == /dev/null &&
           "${GIT_CONFIG_NOSYSTEM:-}" == 1 && "${GIT_ATTR_NOSYSTEM:-}" == 1 ]] || exit 97
        : > "$0.policy-observed"
        ;;
    base:diff) [[ "$args" == *" --name-status "* && "$args" == *" $base "* && "$args" != *" --cached "* ]] && exit 97 ;;
    cached:diff) [[ "$args" == *" --cached "* ]] && exit 97 ;;
    worktree:diff) [[ "$args" == *" --name-status "* && "$args" != *" $base "* && "$args" != *" --cached "* ]] && exit 97 ;;
    untracked:ls-files) [[ "$args" == *" --others "* ]] && exit 97 ;;
esac
exec "$system_git" "$@"
FAKE_GIT
        } > "$dir/git"
        chmod 755 "$dir/git"
        printf '%s' "$dir"
    }
    expect() {
        local label="$1" phase="$2" wanted_exit="$3" wanted_status="$4" wanted_action="$5" findings_file="$6" fake_dir="$7"
        shift 7
        set +e
        if [[ -n "$fake_dir" ]]; then
            output="$(cd "$repo" && PATH="$fake_dir:$PATH" "$SCRIPT_PATH" "$phase" --base "$base" --findings "$findings_file" "$@")"
        else
            output="$(cd "$repo" && "$SCRIPT_PATH" "$phase" --base "$base" --findings "$findings_file" "$@")"
        fi
        status=$?
        set -e
        if [[ "$status" -eq "$wanted_exit" && ( "$wanted_status" == '-' || "$output" == *$'status='"$wanted_status"$'\n'* ) && ( "$wanted_action" == '-' || "$output" == *$'pr_action='"$wanted_action"$'\n'* ) ]]; then
            printf 'ok    %s\n' "$label"
        else
            printf 'FAIL  %s: exit=%s output=%s\n' "$label" "$status" "$output" >&2
            failures=$((failures + 1))
        fi
    }
    expect_untracked_failure() {
        set +e
        output="$(cd "$repo" && PATH="$(fake_git untracked):$PATH" "$SCRIPT_PATH" final --base "$base" --findings "$findings" --scope docs/guide.md)"
        status=$?
        set -e
        if [[ "$status" -eq 3 && "$output" == *$'status=refuse\n'* && "$output" == *$'pr_action=none\n'* && "$output" == *$'reason=scan-failed:untracked'* ]]; then
            printf 'ok    untracked scan failure has exact reason\n'
        else
            printf 'FAIL  untracked scan failure: exit=%s output=%s\n' "$status" "$output" >&2
            failures=$((failures + 1))
        fi
    }
    expect_refusal_in_both_phases() {
        local label="$1" reason="$2" phase
        for phase in preflight final; do
            expect "$label ($phase)" "$phase" 3 refuse none "$findings" '' --scope docs/guide.md
            if [[ "$output" != *$'\nreason='"$reason" ]]; then
                printf 'FAIL  %s (%s): expected reason %s\n' "$label" "$phase" "$reason" >&2
                failures=$((failures + 1))
            fi
        done
    }
    expect 'empty findings and clean state noop' preflight 0 noop none "$empty" '' --scope docs/guide.md
    expect 'malformed findings are blocked' preflight 2 blocked none "$malformed" '' --scope docs/guide.md
    expect 'nonempty clean findings permit repair' preflight 0 repair none "$findings" '' --scope docs/guide.md
    # An index that omits ordinary tracked state cannot establish a clean checkout, even with no edits.
    git -C "$repo" update-index --assume-unchanged -- src/App.php
    expect_refusal_in_both_phases 'assume-unchanged index entry' unsupported-index-entry
    git -C "$repo" update-index --no-assume-unchanged -- src/App.php
    git -C "$repo" update-index --skip-worktree -- src/App.php
    expect_refusal_in_both_phases 'sparse index entry' unsupported-index-entry
    git -C "$repo" update-index --no-skip-worktree -- src/App.php
    printf '<?php\r\n' > "$repo/src/App.php"
    expect_refusal_in_both_phases 'tracked bytes with different line endings' changed-tracked-path
    clean
    # Use an inert setting. The verdict identifies the rejected configuration, independently of any executable.
    git -C "$repo" config filter.fixture.clean "$SELF_TEST_TMP/unavailable-filter"
    expect_refusal_in_both_phases 'repository clean-filter configuration' unsupported-repository-config
    git -C "$repo" config --unset filter.fixture.clean
    git -C "$repo" config core.fsmonitor "$SELF_TEST_TMP/unavailable-monitor"
    policy_dir="$(fake_git policy)"
    expect 'reader policy at preflight' preflight 0 repair none "$findings" "$policy_dir" --scope docs/guide.md
    [[ -f "$policy_dir/git.policy-observed" ]] || return 4
    rm "$policy_dir/git.policy-observed"
    printf 'Updated\n' >> "$repo/docs/guide.md"
    expect 'reader policy at final' final 0 allow draft "$findings" "$policy_dir" --scope docs/guide.md
    [[ -f "$policy_dir/git.policy-observed" ]] || return 4
    git -C "$repo" config --unset core.fsmonitor
    clean
    printf 'Updated\n' >> "$repo/docs/guide.md"
    expect 'preflight rejects any prior repair' preflight 3 refuse none "$findings" '' --scope docs/guide.md
    expect 'scoped regular documentation repair is Draft-only' final 0 allow draft "$findings" '' --scope docs/guide.md
    clean
    printf 'Staged update\n' >> "$repo/docs/guide.md"; git -C "$repo" add docs/guide.md
    expect 'staged documentation repair is Draft-only' final 0 allow draft "$findings" '' --scope docs/guide.md
    clean
    printf '<?php // changed\n' >> "$repo/src/App.php"
    expect 'worktree source change is refused' final 3 refuse none "$findings" '' --scope docs/guide.md
    clean
    printf '<?php // staged\n' >> "$repo/src/App.php"; git -C "$repo" add src/App.php
    expect 'staged source change is refused' final 3 refuse none "$findings" '' --scope docs/guide.md
    clean
    printf '<?php\n' > "$repo/src/New.php"
    expect 'untracked source change is refused' final 3 refuse none "$findings" '' --scope docs/guide.md
    clean
    printf 'Changed\n' >> "$repo/README.md"
    expect 'out-of-scope existing documentation is refused' final 3 refuse none "$findings" '' --scope docs/guide.md
    clean
    printf '<?php\n' > "$repo/docs/source.php"
    expect 'source file under docs is refused' final 3 refuse none "$findings" '' --scope docs/guide.md
    clean
    printf 'instructions\n' > "$repo/docs/AGENTS.md"
    expect 'instruction file under docs is refused' final 3 refuse none "$findings" '' --scope docs/guide.md
    clean
    rm "$repo/docs/guide.md"; ln -s ../src/App.php "$repo/docs/guide.md"
    expect 'symlink leaf is refused' final 3 refuse none "$findings" '' --scope docs/guide.md
    clean
    mv "$repo/docs" "$SELF_TEST_TMP/original-docs"
    mkdir "$SELF_TEST_TMP/external"
    printf 'Guide\n' > "$SELF_TEST_TMP/external/guide.md"
    ln -s "$SELF_TEST_TMP/external" "$repo/docs"
    expect 'symlink ancestor is refused' final 3 refuse none "$findings" '' --scope docs/guide.md
    rm "$repo/docs"
    mv "$SELF_TEST_TMP/original-docs" "$repo/docs"
    clean
    expect 'unsafe trusted scope is rejected' preflight 2 - - "$empty" '' --scope ../docs/guide.md
    expect 'harness root component in exact scope is rejected' preflight 2 - - "$empty" '' --scope docs/.codex/agent-instructions/reviewer.md
    git -C "$repo" update-index --assume-unchanged -- docs/guide.md
    git -C "$repo" update-index --skip-worktree -- docs/guide.md
    rm "$repo/docs/guide.md"; printf 'outside\n' > "$SELF_TEST_TMP/outside-unique"; ln -s "$SELF_TEST_TMP/outside-unique" "$repo/docs/guide.md"
    expect 'assume-unchanged/skip-worktree scoped symlink is refused before repair' preflight 3 refuse none "$empty" '' --scope docs/guide.md
    git -C "$repo" update-index --no-assume-unchanged -- docs/guide.md
    git -C "$repo" update-index --no-skip-worktree -- docs/guide.md
    clean
    git -C "$repo" mv docs/guide.md src/Renamed.md
    expect 'documentation-to-source rename is refused' final 3 refuse none "$findings" '' --scope docs/guide.md
    clean
    git -C "$repo" mv src/App.php docs/App.md
    expect 'source-to-documentation rename is refused' final 3 refuse none "$findings" '' --scope docs/guide.md
    clean
    unsafe_name=$'src/unsafe name\nline.php'; printf '<?php\n' > "$repo/$unsafe_name"
    expect 'NUL-framed newline source name is refused' final 3 refuse none "$findings" '' --scope docs/guide.md
    clean
    for scan in base cached worktree; do
        printf 'Updated\n' >> "$repo/docs/guide.md"
        expect "failed $scan scan is refused" final 3 refuse none "$findings" "$(fake_git "$scan")" --scope docs/guide.md
        clean
    done
    printf 'Updated\n' >> "$repo/docs/guide.md"
    expect_untracked_failure
    clean
    [[ "$failures" -eq 0 ]] || return 4
    printf 'documentation-sync-guard self-test: PASS\n'
}

case "${1:-}" in
    --self-test) [[ $# -eq 1 ]] || { usage; exit 2; }; self_test ;;
    preflight|final) action="$1"; shift; run_guard "$action" "$@" ;;
    *) usage; exit 2 ;;
esac
