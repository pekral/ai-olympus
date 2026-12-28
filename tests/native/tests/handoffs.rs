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
