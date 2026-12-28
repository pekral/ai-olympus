mod common;
use common::*;
use serde_json::{Value, json};
use std::{fs, os::unix::fs::symlink, process::Command};

#[test]
fn krang_requires_consistent_events_and_fresh_proof() {
    let temp = tempfile::tempdir().unwrap();
    let dir = temp.path().join("project");
    let traces = temp.path().join("traces");
    let file = traces.join("olympus.jsonl");
    fs::create_dir_all(dir.join("tests")).unwrap();
    fs::create_dir(&traces).unwrap();
    let g = |args: &[&str]| git(&dir, args);
    g(&["init", "-q"]);
    fs::write(dir.join("tests/example.rs"), "fn exercise() {}\n").unwrap();
    g(&["add", "tests"]);
    g(&["commit", "-qm", "base"]);
    let base = g(&["rev-parse", "HEAD"]);
    fs::write(dir.join("README.md"), "example\n").unwrap();
    g(&["add", "README.md"]);
    g(&["commit", "-qm", "docs"]);
    let head = g(&["rev-parse", "HEAD"]);
    let run = |args: &[&str], input: &[u8]| {
        invoke(
            Command::new(bin("ai-team"))
                .current_dir(&dir)
                .env("AI_OLYMPUS_HOME", temp.path().join("metrics"))
                .args(args),
            input,
        )
    };
    let team = |args: &[&str]| success(run(args, b""));
    let install = || team(&["contracts", "install", dir.to_str().unwrap(), "codex"]);
    install();
    assert!(
        dir.join(".agents/skills/ai-contracts/references/handoff.md")
            .metadata()
            .unwrap()
            .len()
            > 0
    );
    let check = json(&success(
        Command::new(root().join(".tools/skill-checker"))
            .current_dir(&dir)
            .args([
                "check",
                "--fail-on",
                "warning",
                ".agents/skills/ai-contracts",
            ])
            .output()
            .unwrap(),
    ));
    assert!(check["complete"] == true && check["summary"]["skills"] == 1);
    install();
    fs::write(
        dir.join(".git/info/exclude"),
        "/.agents/\n/.agentic-vibes/\n",
    )
    .unwrap();
    let route = json(&team(&["route", "--tier", "FAST", "--tracker", "no"]));
    assert!(route["plan_id"].is_string());
    assert_eq!(route["stages"].as_array().unwrap().len(), 3);
    let write = |rows: &[Value]| {
        fs::write(
            &file,
            rows.iter().map(|v| format!("{v}\n")).collect::<String>(),
        )
        .unwrap()
    };
    let replay = |tier: &str| {
        run(
            &[
                "replay",
                &base,
                traces.to_str().unwrap(),
                "--tier",
                tier,
                "--tracker",
                "no",
            ],
            b"",
        )
    };
    let mut trusted = vec![];
    for tier in ["FAST", "STANDARD"] {
        let ctx = json(&team(&[
            "event-context",
            &base,
            "--tier",
            tier,
            "--tracker",
            "no",
        ]));
        assert_eq!(ctx["revision"], head);
        assert_eq!(ctx["output"]["base"], base);
        assert_eq!(ctx["output"]["version"], 1);
        assert!(ctx["output"]["plan_id"].is_string());
        let mut stages = vec![
            ("implementation", "donatello"),
            ("classification", "krang"),
            ("scoped-validation", "krang"),
            ("complete", "krang"),
        ];
        if tier == "STANDARD" {
            stages.insert(2, ("review", "leonardo"));
        }
        let rows=stages.into_iter().enumerate().map(|(i,(action,role))|{
        let mut row=ctx.clone();
        let event=json!({"seq":i+1,"run":if tier=="FAST"{"fixture"}else{"standard"},"source":"runner","role":role,"action":action,"outcome":"ok","elapsed_ms":i});
        row.as_object_mut().unwrap().extend(event.as_object().unwrap().clone());
        row
    }).collect::<Vec<_>>();
        write(&rows);
        let result = json(&success(replay(tier)));
        assert_eq!(result["verdict"], "valid");
        if tier == "FAST" {
            assert_eq!(result["data"]["fresh_passed"], true);
            trusted = rows;
        }
    }
    let reject = |rows: &[Value]| {
        write(rows);
        let out = replay("FAST");
        assert!(!out.status.success(), "{out:?}");
        out
    };
    for key in ["plan_id", "base", "version"] {
        let mut wrong = trusted.clone();
        wrong[1]["output"][key] = json!("stale");
        assert!(String::from_utf8_lossy(&reject(&wrong).stderr).contains("event context"));
    }
    let mut wrong = trusted.clone();
    wrong.last_mut().unwrap()["output"]["plan_id"] = json!("stale");
    reject(&wrong);
    let mut wrong = trusted.clone();
    wrong[0]["role"] = json!("april");
    reject(&wrong);
    let mut claims = trusted.clone();
    for row in &mut claims {
        row["source"] = json!("assistant");
    }
    assert_eq!(
        json(&reject(&claims).stdout)["reason"],
        "fresh_check_failed"
    );
    fs::write(
        dir.join("tests/SampleTest.php"),
        "test(\"example\", fn () => true)->skip();\n",
    )
    .unwrap();
    g(&["add", "tests"]);
    g(&["commit", "-qm", "skipped"]);
    for row in &mut trusted {
        row["revision"] = json!(g(&["rev-parse", "HEAD"]));
    }
    let rejected = json(&reject(&trusted).stdout);
    assert_eq!(rejected["data"]["steps"][0]["id"], "integrity");
    assert_eq!(rejected["data"]["steps"][0]["exit"], 1);
    fs::write(
        dir.join("tests/example.rs"),
        "#[ignore]\nfn exercise() {}\n",
    )
    .unwrap();
    g(&["commit", "-qam", "ignored"]);
    for binary in [false, true] {
        if binary {
            fs::write(dir.join("image.bin"), b"\0binary").unwrap();
            g(&["add", "image.bin"]);
            g(&["commit", "-qm", "binary"]);
        }
        let scan = Command::new(bin("ai-test-checks"))
            .current_dir(&dir)
            .args([
                "olympus-scan",
                "--base",
                &base,
                "--head",
                &g(&["rev-parse", "HEAD"]),
            ])
            .output()
            .unwrap();
        assert_eq!(scan.status.code(), Some(5));
        assert!(
            String::from_utf8_lossy(&scan.stdout)
                .lines()
                .any(|l| l == "candidate\ttest-skipped\ttests/example.rs\t1")
        );
    }
    success(run(&["record"],br#"{"run":"fixture","id":"a","agent":"donatello","model":"small","phase":"implementation","iteration":1,"attempt":1,"start":1,"end":10,"outcome":"passed"}"#));
    team(&[
        "record-metrics",
        root().join("commands/_shared").to_str().unwrap(),
        "--initial-tier",
        "FAST",
        "--final-tier",
        "FAST",
        "--status",
        "success",
        "--agent-dispatches",
        "1",
    ]);
    let table = success(run(&["table"], &team(&["summary", "--", "fixture"])));
    assert!(String::from_utf8_lossy(&table).contains("Wall time (ms)   9"));
    let stats = team(&["stats"]);
    assert_eq!(stats, team(&["stats"]));
    let totals = &json(&stats)["data"];
    assert_eq!(totals["calls"], 1);
    assert_eq!(totals["agent_ms"], 9);
    assert_eq!(totals["legacy_summaries"]["all"]["completions"], 1);
}

#[test]
fn gate_requires_private_proof_and_respects_empty_fresh_list() {
    let temp = tempfile::tempdir().unwrap();
    let dir = temp.path().join("project");
    let home = temp.path().join("home");
    fs::create_dir(&dir).unwrap();
    fs::create_dir_all(home.join(".local/bin")).unwrap();
    for name in ["ai-quality-gate", "ai-agent-policy"] {
        symlink(bin(name), home.join(".local/bin").join(name)).unwrap();
    }
    let gate = std::env::home_dir()
        .unwrap()
        .join(".local/share/ai-olympus/bin/ai-quality-gate");
    let run = |args: &[&str]| {
        Command::new(&gate)
            .current_dir(&dir)
            .env("HOME", &home)
            .env("AI_OLYMPUS_LOCK_DIR", temp.path().join("locks"))
            .args(args)
            .output()
            .unwrap()
    };
    let g = |args: &[&str]| git(&dir, args);
    g(&["init", "-q"]);
    fs::write(dir.join(".gitignore"), "/.claude/run/\n").unwrap();
    let manifest = |fresh: Value| {
        fs::write(
            dir.join("composer.json"),
            json!({"extra":{"ai-olympus":{"gate":["make --version"],"gate-fresh":fresh}}})
                .to_string(),
        )
        .unwrap();
        g(&["add", "composer.json", ".gitignore"]);
        g(&["commit", "-qm", "manifest"]);
        g(&["update-ref", "refs/remotes/origin/master", "HEAD"]);
        g(&[
            "symbolic-ref",
            "refs/remotes/origin/HEAD",
            "refs/remotes/origin/master",
        ]);
    };
    manifest(json!(["make --version"]));
    let result = json(&success(run(&["olympus-run", "--tier", "full"])));
    let record = dir.join(result["record"].as_str().unwrap());
    assert_eq!(
        json(&fs::read(record).unwrap())["quality_gate"],
        "ai-quality-gate"
    );
    let verify = || {
        run(&[
            "olympus-verify",
            "--tier",
            "full",
            &g(&["rev-parse", "HEAD"]),
        ])
    };
    assert_eq!(json(&success(verify()))["status"], "valid");
    fs::rename(home.join(".ai-quality-gate"), temp.path().join("old-store")).unwrap();
    let stale = verify();
    assert!(!stale.status.success());
    assert_eq!(json(&stale.stdout)["status"], "stale");
    manifest(json!([]));
    let empty = json(&success(run(&["olympus-run", "--tier", "full"])));
    assert_eq!(empty["status"], "passed");
    assert_eq!(empty["fresh"], json!([]));
}
#[path = "handoffs/policy.rs"]
mod policy;

#[test]
fn composer_installs_at_nearest_root_and_documents_every_switch() {
    let tmp = tempfile::tempdir().unwrap();
    let project = tmp.path().join("consumer");
    let nested = project.join("deep/subdir");
    fs::create_dir_all(&nested).unwrap();
    fs::write(tmp.path().join("composer.json"), "{}").unwrap();
    fs::write(project.join("composer.json"), "{}").unwrap();
    let run = |args: &[&str]| {
        Command::new(bin("ai-team"))
            .arg("olympus-cli")
            .arg(root())
            .args(args)
            .current_dir(&nested)
            .env("HOME", tmp.path())
            .output()
            .unwrap()
    };
    let help = String::from_utf8(success(run(&[]))).unwrap();
    for phrase in [
        "Usage:",
        "--prune",
        "--allow-bundled-scripts",
        "~/.claude/settings.json",
        "Opt-in",
        "--allow-subagent-writes",
        ".claude/settings.local.json",
        "--deny-network-bash",
        "permissions.deny in .claude/settings.local.json",
        "session-wide",
        "project-scoped",
    ] {
        assert!(help.contains(phrase), "{phrase}");
    }
    assert!(!help.contains("--editor"));
    let docs = fs::read_to_string(root().join("docs/installation.md")).unwrap();
    let section = |name: &str| {
        docs.split_once(name)
            .unwrap()
            .1
            .split("\n## ")
            .next()
            .unwrap()
    };
    for line in help.lines().filter(|s| s.starts_with("  --")) {
        let flag = line.split_whitespace().next().unwrap();
        assert!(section("## Available Commands").contains(flag), "{flag}");
        assert!(
            section("## CLI Switches").contains(&format!("`{flag}`")),
            "{flag}"
        );
    }
    for value in ["claude", "cursor", "codex", "all", "invalid"] {
        let out = run(&["install", &format!("--editor={value}")]);
        assert_eq!(out.status.code(), Some(1));
        assert!(
            String::from_utf8_lossy(&out.stderr).contains("The --editor option has been removed")
        );
    }
    success(run(&["install"]));
    let out = Command::new(bin("ai-team"))
        .args(["olympus-cli", "--ensure-project-tools"])
        .arg(root())
        .arg("install --force")
        .current_dir(&nested)
        .env("HOME", tmp.path())
        .env("COMPOSER_DISABLE_NETWORK", "1")
        .output()
        .unwrap();
    assert!(out.status.success(), "{out:?}");
    let err = String::from_utf8_lossy(&out.stderr);
    assert!(
        err.contains("Project tools unavailable")
            && err.contains("Built-in tools remain available"),
        "{err}"
    );
    assert!(!project.join(".tools").exists());
    assert!(!nested.join(".tools").exists());
    for path in [".claude/rules", ".codex/rules", ".agents/skills", ".cursor"] {
        assert!(project.join(path).is_dir(), "{path}");
        assert!(!nested.join(path).exists());
    }
    assert!(!tmp.path().join(".codex/rules").exists());
}
#[test]
fn composer_stats_uses_the_bundled_metrics_command() {
    let tmp = tempfile::tempdir().unwrap();
    let run = |last: &str| {
        Command::new(bin("ai-team"))
            .arg("olympus-cli")
            .arg(root())
            .args(["stats", last])
            .env("AI_OLYMPUS_HOME", tmp.path())
            .current_dir(tmp.path())
            .output()
            .unwrap()
    };
    let valid = success(run("--last=7d"));
    assert!(String::from_utf8_lossy(&valid).contains("No runs recorded for the last 7 day(s)."));
    let invalid = run("--last=lately");
    assert_eq!(invalid.status.code(), Some(1));
    assert!(String::from_utf8_lossy(&invalid.stderr).contains("--last takes a number of days"));
}

#[test]
fn public_file_proof_matches_the_compatibility_entry() {
    let tmp = tempfile::tempdir().unwrap();
    let dir = tmp.path();
    git(dir, &["init", "-q"]);
    fs::create_dir(dir.join("public")).unwrap();
    fs::write(dir.join("public/archive.sql"), "PRIVATE_FIXTURE").unwrap();
    git(dir, &["add", "public"]);
    git(dir, &["commit", "-qm", "fixture"]);
    let base = git(dir, &["rev-parse", "HEAD"]);
    let scan = |legacy: bool| {
        let policy = bin("ai-agent-policy");
        let mut cmd = if legacy {
            let mut cmd = Command::new("bash");
            cmd.arg(root().join("skills/laravel-public-files-audit/scripts/public-files-scan.sh"))
                .env_clear()
                .env("PATH", std::env::var_os("PATH").unwrap())
                .env("OLYMPUS_HISTORY_POLICY", policy);
            cmd
        } else {
            let mut cmd = Command::new(policy);
            cmd.arg("public-files");
            cmd
        };
        let out = cmd
            .args(["static", "--root"])
            .arg(dir)
            .args(["--proof-scope", "--changed-from", base.trim()])
            .output()
            .unwrap();
        assert_eq!(out.status.code(), Some(5), "{out:?}");
        String::from_utf8(out.stdout).unwrap()
    };
    let report = scan(false);
    assert!(report.contains("scope\tpublic\n"), "{report}");
    assert!(report.contains("dump-archive-backup\tcritical\tpublic/archive.sql"));
    assert!(!report.contains("PRIVATE_FIXTURE"));
    assert_eq!(report, scan(true));
}

#[test]
fn composer_cli_preserves_usage_failures() {
    let tmp = tempfile::tempdir().unwrap();
    fs::write(tmp.path().join("composer.json"), "{}").unwrap();
    for (args, prefix) in [
        (vec!["unknown"], "Unknown command: unknown"),
        (
            vec!["graph", "query"],
            "Usage: composer olympus -- graph build",
        ),
        (
            vec!["memory", "query", "--role", "donatello"],
            "Usage: composer olympus -- memory migrate",
        ),
    ] {
        let out = Command::new(bin("ai-team"))
            .arg("olympus-cli")
            .arg(root())
            .args(args)
            .current_dir(tmp.path())
            .output()
            .unwrap();
        assert_eq!(out.status.code(), Some(1), "{out:?}");
        assert!(out.stdout.is_empty());
        assert!(
            String::from_utf8_lossy(&out.stderr).starts_with(prefix),
            "{out:?}"
        );
        assert!(
            !tmp.path()
                .join(".claude/run/code-review-memory.sqlite")
                .exists()
        );
    }
}

#[test]
fn changed_lines_uses_the_installed_gate_and_a_full_base() {
    let tmp = tempfile::tempdir().unwrap();
    let dir = tmp.path();
    git(dir, &["init", "-q"]);
    fs::write(dir.join("sample.txt"), "alpha\nbeta\ngamma\n").unwrap();
    git(dir, &["add", "sample.txt"]);
    git(dir, &["commit", "-qm", "fixture"]);
    let base = git(dir, &["rev-parse", "HEAD"]);
    fs::write(dir.join("sample.txt"), "alpha\ngamma\n").unwrap();
    let gate = std::env::home_dir()
        .unwrap()
        .join(".local/share/ai-olympus/bin/ai-quality-gate");
    let run = |id: &str| {
        Command::new(&gate)
            .current_dir(dir)
            .args(["changed-lines", "--base", id])
            .output()
            .unwrap()
    };
    assert!(!run("HEAD").status.success());
    assert_eq!(
        json(&success(run(base.trim()))),
        json!({"sample.txt":[{"start":1,"count":0}]})
    );
    let facts = json!([{
        "file":"sample.txt", "name":"Relay.send", "first":1, "last":2,
        "parameters":["a","b","c","d","e"], "signature":"ordinary",
        "forwarding":{"owner":"Relay","required":false,"callers":["App","App"]}
    }]);
    let check = |nodes: &Value| {
        invoke(
            Command::new(&gate)
                .current_dir(dir)
                .args(["check-callables", "--base", base.trim()]),
            &serde_json::to_vec(nodes).unwrap(),
        )
    };
    let report = check(&facts);
    assert_eq!(report.status.code(), Some(1));
    assert_eq!(
        json(&report.stdout),
        json!([
            {"file":"sample.txt","line":1,"name":"Relay.send","rule":"aiOlympus.callableParameterLimit"},
            {"file":"sample.txt","line":1,"name":"Relay.send","rule":"aiOlympus.forwardingMethod","caller":"App"}
        ])
    );
    let mut exempt = facts;
    exempt[0]["signature"] = json!("fixed");
    exempt[0]["forwarding"]["required"] = json!(true);
    assert_eq!(json(&success(check(&exempt))), json!([]));
}
#[test]
fn graph_declarations_reach_the_changed_line_gate() {
    let tmp = tempfile::tempdir().unwrap();
    let dir = tmp.path();
    git(dir, &["init", "-q"]);
    let gate = std::env::home_dir()
        .unwrap()
        .join(".local/share/ai-olympus/bin/ai-quality-gate");
    let graph = std::env::home_dir()
        .unwrap()
        .join(".local/share/ai-olympus/bin/ai-code-graph");
    let source = b"<?php\nfunction historical($a,$b,$c,$d,$e) {}\nfunction fresh($a,$b,$c,$d) {}\n";
    fs::write(dir.join("unit"), source).unwrap();
    git(dir, &["add", "unit"]);
    git(dir, &["commit", "-qm", "declarations"]);
    let original = git(dir, &["rev-parse", "HEAD"]);
    let changed =
        b"<?php\nfunction historical($a,$b,$c,$d,$e) {}\nfunction fresh($a,$b,$c,$d,$e) {}\n";
    fs::write(dir.join("unit"), changed).unwrap();
    let facts = success(invoke(
        Command::new(graph)
            .current_dir(dir)
            .args(["php-functions", "--file", "unit"]),
        changed,
    ));
    assert_eq!(json(&facts).as_array().unwrap().len(), 2);
    let diagnostics = invoke(
        Command::new(&gate)
            .current_dir(dir)
            .args(["check-callables", "--base", original.trim()]),
        &facts,
    );
    assert_eq!(diagnostics.status.code(), Some(1));
    assert_eq!(
        json(&diagnostics.stdout),
        json!([{"file":"unit","line":3,"name":"fresh","rule":"aiOlympus.callableParameterLimit"}])
    );
}
