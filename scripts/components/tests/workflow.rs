//! Guard the status names required by the repository ruleset and the shard fan-in.
const WORKFLOW: &str = include_str!("../../../.github/workflows/pr.yml");

fn job(id: &str) -> String {
    let (_, body) = WORKFLOW.split_once(&format!("\n  {id}:\n")).unwrap();
    body.lines()
        .take_while(|line| line.is_empty() || line.starts_with("    "))
        .collect::<Vec<_>>()
        .join("\n")
}

#[test]
fn required_native_checks_execute_their_tools() {
    let rust = job("rust");
    let make = include_str!("../../../Makefile");
    for command in [
        "cargo fmt --manifest-path tests/native/Cargo.toml --check",
        "cargo clippy --locked --manifest-path tests/native/Cargo.toml --all-targets -- -D warnings",
    ] {
        assert!(make.contains(command), "missing {command}");
    }
    for command in [
        "name: Rust and Krang",
        "make rust-check",
        "verify-routes",
        "cargo test --locked --manifest-path tests/native/Cargo.toml --test handoffs",
        "cargo test --locked --manifest-path tests/native/Cargo.toml --test installation",
        "git ls-files -- agents/ codex/agents/ rules/",
        "cargo test --locked --manifest-path tests/native/Cargo.toml --test jira",
    ] {
        assert!(rust.contains(command), "missing {command}");
    }
    for (id, suite) in [
        ("skill-checker", "checkers skill_checker_"),
        ("instruction-checker", "checkers instruction_checker_"),
        ("context-tools", "context"),
    ] {
        let command = "cargo test --locked --manifest-path tests/native/Cargo.toml --test ";
        assert!(
            job(id).contains(&format!("{command}{suite}")),
            "missing {suite}"
        );
    }
    assert!(job("context-tools").contains("timeout-minutes: 25"));
    let lint = job("shellcheck");
    assert!(lint.contains("name: ShellCheck"));
    assert!(lint.contains("shellcheck --version"));
    assert!(lint.contains("composer shellcheck"));
    assert!(!WORKFLOW.contains("continue-on-error"));
}

#[test]
fn shell_summary_requires_every_shard() {
    let tests = job("shell-tests");
    assert!(tests.contains("shard: ['1/3', '2/3', '3/3']"));
    assert!(tests.contains("SHELL_SELF_TESTS_SHARD: ${{ matrix.shard }}"));
    let run = "ai-team self-tests --durations scripts/shell-self-test-durations.txt skills/laravel-public-files-audit/scripts/public-files-scan.sh";
    assert!(tests.contains(run));
    assert!(include_str!("../../../composer.json").contains(run));
    assert!(!tests.contains("setup-php"));
    let jobs = include_str!("../../shell-self-test-durations.txt")
        .lines()
        .filter(|line| !line.starts_with('#') && !line.trim().is_empty())
        .count();
    assert_eq!(jobs, 3);
    assert!(!tests.contains("matrix.php"));
    let summary = job("shell-result");
    for requirement in [
        "name: Shell self-tests",
        "needs: shell-tests",
        "if: always()",
        "RESULT: ${{ needs.shell-tests.result }}",
        "test \"$RESULT\" = success",
    ] {
        assert!(summary.contains(requirement), "missing {requirement}");
    }
}

#[test]
fn only_the_composer_installer_uses_a_php_matrix() {
    let installer = job("installer-compatibility");
    assert_eq!(WORKFLOW.matches("php: [").count(), 1);
    assert!(installer.contains("php: ['8.2', '8.3', '8.4', '8.5', '8.6']"));
    assert!(include_str!("../../../composer.json").contains("\"php\": \"^8.2\""));
    assert!(installer.contains("composer install --no-dev"));
    assert!(installer.contains("composer olympus -- install --force"));
}
