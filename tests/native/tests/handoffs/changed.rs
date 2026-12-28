use super::*;
use std::path::{Path, PathBuf};

fn tool(name: &str) -> PathBuf {
    std::env::home_dir()
        .unwrap()
        .join(".local/share/ai-olympus/bin")
        .join(name)
}

fn fixture(name: &str) -> String {
    fs::read_to_string(root().join(format!("tests/Fixtures/changed-code/{name}.php.inc"))).unwrap()
}

fn write(dir: &Path, path: &str, source: &str) {
    let path = dir.join(path);
    fs::create_dir_all(path.parent().unwrap()).unwrap();
    fs::write(path, source).unwrap();
}

fn commit(dir: &Path) -> String {
    git(dir, &["add", "."]);
    git(dir, &["commit", "-qm", "fixture"]);
    git(dir, &["rev-parse", "HEAD"])
}

fn facts(dir: &Path, paths: &[&str]) -> Vec<u8> {
    let mut files: Vec<_> = paths
        .iter()
        .map(|path| json!({"file":path,"source":fs::read_to_string(dir.join(path)).unwrap()}))
        .collect();
    files.push(json!({"file":"stub","builtin":true,"source":fixture("stub")}));
    let input = json!({"files":files,"entry_points":["Listener::handle"],"include_functions":true});
    success(invoke(
        Command::new(tool("ai-code-graph"))
            .current_dir(dir)
            .arg("php-methods"),
        input.to_string().as_bytes(),
    ))
}

fn check(dir: &Path, base: &str, rows: &[u8], exit: i32) -> Value {
    let out = invoke(
        Command::new(tool("ai-quality-gate"))
            .current_dir(dir)
            .args(["check-callables", "--base", base, "--php-report"]),
        rows,
    );
    assert_eq!(out.status.code(), Some(exit), "{out:?}");
    let direct = json(&out.stdout);
    let mut team = Command::new(bin("ai-team"));
    team.current_dir(dir)
        .args([
            "changed-code",
            "--base",
            base,
            "--path",
            "app",
            "--path",
            "tests",
            "--entry-point",
            "Listener::handle",
            "--builtins",
        ])
        .arg(root().join("tests/Fixtures/changed-code/stub.php.inc"));
    if dir.join("vendor/framework/Contract.php").exists() {
        team.args(["--contract", "vendor/framework/Contract.php"]);
    }
    let orchestrated = team.output().unwrap();
    assert_eq!(orchestrated.status.code(), Some(exit), "{orchestrated:?}");
    assert_eq!(json(&orchestrated.stdout), direct);
    direct
}

#[test]
fn changed_rules_cover_new_committed_and_unchanged_sources() {
    let tmp = tempfile::tempdir().unwrap();
    let dir = tmp.path();
    git(dir, &["init", "-q"]);
    for (path, name) in [
        ("vendor/framework/Contract.php", "Contract"),
        ("tests/Éxisting.php", "Existing"),
        ("tests/Reflection.php", "Reflection"),
        ("tests/Unchanged.php", "Unchanged"),
        ("tests/OldName.php", "OldName"),
    ] {
        write(dir, path, &fixture(name));
    }
    let base = commit(dir);
    git(dir, &["mv", "tests/OldName.php", "tests/NewName.php"]);
    let rules = fixture("Rules");
    write(dir, "tests/Rules.php", &rules);
    write(dir, "app/Actions/Calculate.php", &fixture("Calculate"));
    git(dir, &["add", "app"]);
    write(
        dir,
        "tests/Éxisting.php",
        &fixture("Existing")
            .replace("    // deleted body line\n", "")
            .replace("$method->getName()", "$method->invoke($subject)")
            .replace("'open'); // switch method", "'hidden'); // switch method")
            .replace(
                "->visible; // switch property",
                "->secret; // switch property",
            ),
    );
    write(
        dir,
        "tests/Reflection.php",
        &fixture("Reflection").replace("PublicFixture::class", "PrivateFixture::class"),
    );
    let paths = [
        "vendor/framework/Contract.php",
        "tests/Éxisting.php",
        "tests/Reflection.php",
        "tests/Unchanged.php",
        "tests/NewName.php",
        "tests/Rules.php",
        "app/Actions/Calculate.php",
    ];
    let rows = facts(dir, &paths);
    let access = "aiOlympus.privateTestAccess";
    let limit = "aiOlympus.callableParameterLimit";
    let mut expected = vec![
        ("tests/Éxisting.php", 3, limit),
        ("app/Actions/Calculate.php", 4, limit),
        ("tests/Reflection.php", 6, access),
        ("tests/Reflection.php", 9, access),
    ];
    expected.extend([8, 14, 16, 18].map(|n| ("tests/Éxisting.php", n, access)));
    for (i, line) in rules.lines().enumerate() {
        if line.ends_with("// private") {
            expected.push(("tests/Rules.php", i + 1, access));
        }
        if line.ends_with("// long") {
            expected.push(("tests/Rules.php", i + 1, limit));
        }
    }
    expected.sort();
    assert_eq!(expected.len(), 53);
    let report = check(dir, &base, &rows, 1);
    let mut found = vec![];
    for (file, details) in report["files"].as_object().unwrap() {
        for msg in details["messages"].as_array().unwrap() {
            assert_eq!(msg["ignorable"], false);
            found.push((
                file.as_str(),
                msg["line"].as_u64().unwrap() as usize,
                msg["identifier"].as_str().unwrap(),
            ));
        }
    }
    found.sort();
    assert_eq!(found, expected);
    let head = commit(dir);
    assert_eq!(check(dir, &base, &facts(dir, &paths), 1), report);
    assert_eq!(check(dir, &head, &rows, 0)["files"], json!({}));
    for (base, reason) in [
        ("", "trusted target branch"),
        (&"0".repeat(40), "fetch the target commit"),
    ] {
        let invalid = check(dir, base, &rows, 1);
        let msg = &invalid["files"]["tests/Rules.php"]["messages"][0];
        assert_eq!(msg["identifier"], "aiOlympus.changedLineManifest");
        assert!(msg["message"].as_str().unwrap().contains(reason));
    }
}

#[test]
fn forwarding_requires_a_single_known_production_caller() {
    let tmp = tempfile::tempdir().unwrap();
    let dir = tmp.path();
    git(dir, &["init", "-q"]);
    write(dir, "app/Records.php", &fixture("original"));
    let base = commit(dir);
    let paths = [
        "app/Records.php",
        "app/GroupReport.php",
        "app/OtherReport.php",
        "app/global.php",
        "app/NamespacedReport.php",
        "tests/GroupReportTest.php",
    ];
    for path in paths {
        write(
            dir,
            path,
            &fixture(Path::new(path).file_stem().unwrap().to_str().unwrap()),
        );
    }
    let report = check(dir, &base, &facts(dir, &paths), 1);
    assert_eq!(report["totals"]["file_errors"], 3);
    let messages = &report["files"]["app/Records.php"]["messages"];
    for (i, name, line) in [(0, "byGroup", 7), (1, "negative", 16)] {
        assert_eq!(
            messages[i],
            json!({"line":line,"identifier":"aiOlympus.forwardingMethod","ignorable":false,"message":format!("PHP standard: Records::{name} only forwards one call and removes no repetition because every production caller is in GroupReport. Call the forwarded method directly, or make this a private method of GroupReport when it repeats there.")})
        );
    }
    assert_eq!(
        messages[2],
        json!({"line":57,"identifier":"aiOlympus.callableParameterLimit","ignorable":false,"message":"PHP standard: a callable takes at most four parameters. Replace the long parameter list with a dedicated typed object."})
    );
    symlink("Records.php", dir.join("app/linked.php")).unwrap();
    let linked = Command::new(bin("ai-team"))
        .current_dir(dir)
        .args(["changed-code", "--base", &base, "--path", "app"])
        .output()
        .unwrap();
    assert!(!linked.status.success());
    assert!(String::from_utf8_lossy(&linked.stderr).contains("symbolic link"));
    assert!(linked.stdout.is_empty());
    let malformed = json!({"files":[{"file":"unit","source":"<?php class Bad {function malformed( {return $this->load();}}"}]});
    let out = invoke(
        Command::new(tool("ai-code-graph"))
            .current_dir(dir)
            .arg("php-methods"),
        malformed.to_string().as_bytes(),
    );
    assert!(!out.status.success());
    assert!(out.stdout.is_empty());
}

#[test]
fn installed_preflight_and_review_use_the_same_changed_code_entry_point() {
    let entry = "ai-team changed-code --base <verified-target-commit> --path app --path tests";
    for relative in [
        "skills/resolve-issue/references/pre-pr-self-check.md",
        "rules/code-review/review-process.md",
    ] {
        let doc = std::fs::read_to_string(super::root().join(relative)).unwrap();
        assert_eq!(doc.matches(entry).count(), 1, "{relative}");
        assert!(
            !doc.contains("phpstan/changed-code-rules.neon"),
            "{relative}"
        );
    }
}
