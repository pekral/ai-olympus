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
            "Usage: composer olympus -- graph build [--run-dir <dir>] | composer olympus -- graph query <path|class|symbol> [--limit <n>] [--run-dir <dir>]\n",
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

#[test]
fn revision_link_and_carried_edit_remain_visible_to_the_reviewer() {
    let dir = tempfile::tempdir().unwrap();
    let revision = "0123456789".repeat(4);
    let link = String::from_utf8(success(invoke(
        Command::new(bin("ai-team")).current_dir(dir.path()).args([
            "pr-code-link",
            "https://github.com/acme/app/pull/12",
            "src/Order Sync.rs",
            "42",
            &revision,
        ]),
        b"",
    )))
    .unwrap();
    assert_eq!(
        link,
        format!("https://github.com/acme/app/blob/{revision}/src/Order%20Sync.rs#L42\n")
    );
    let carry = |args: &[&str]| {
        String::from_utf8(success(invoke(
            Command::new(bin("ai-team"))
                .current_dir(dir.path())
                .args(["carry-lines", "markdown", "cr-comment", "draft"])
                .args(args),
            b"",
        )))
        .unwrap()
    };
    fs::write(dir.path().join("draft"), "First finding").unwrap();
    let first = carry(&[]);
    fs::write(
        dir.path().join("previous"),
        format!("{first}\nReviewed by hand."),
    )
    .unwrap();
    fs::write(dir.path().join("draft"), format!("Source: {}", link.trim())).unwrap();
    let updated = carry(&["previous"]);
    assert_eq!(updated.matches("Reviewed by hand.").count(), 1);
    assert!(!updated.contains("First finding"));
    assert!(updated.contains(link.trim()));
    let visible = |body: &str| {
        invoke(
            Command::new(bin("ai-review-engine"))
                .current_dir(root())
                .args([
                    "visible-text",
                    "--skills-root",
                    "skills",
                    "--commands-root",
                    "commands",
                    "--text",
                    "-",
                ]),
            body.as_bytes(),
        )
    };
    assert_eq!(
        json(&success(visible(&updated))),
        json!({"valid":true,"names":[]})
    );
    let leaked = visible(&format!("{updated}\nInternal: @rules/security/general.md"));
    assert_eq!(leaked.status.code(), Some(3));
    assert_eq!(
        json(&leaked.stdout),
        json!({"valid":false,"names":["rules/security/general.md"]})
    );
}
#[test]
fn tracker_failures_leave_no_scratch_and_only_local_jira_images_reach_policy() {
    let tmp = tempfile::tempdir().unwrap();
    let dir = tmp.path();
    let local = dir.join(".local/bin");
    fs::create_dir_all(&local).unwrap();
    let mock = local.join("ai-team");
    success(
        Command::new("rustc")
            .arg("--edition=2024")
            .arg(root().join("tests/native/tests/fixtures/tracker.rs"))
            .arg("-o")
            .arg(&mock)
            .output()
            .unwrap(),
    );
    for name in ["curl", "gh"] {
        fs::copy(&mock, local.join(name)).unwrap();
    }
    for name in ["file", "jq"] {
        let path = std::env::split_paths(&std::env::var_os("PATH").unwrap())
            .map(|p| p.join(name))
            .find(|p| p.is_file())
            .unwrap();
        symlink(path, local.join(name)).unwrap();
    }
    fs::copy(bin("ai-agent-policy"), local.join("ai-agent-policy")).unwrap();
    let scratch = dir.join("scratch");
    fs::create_dir(&scratch).unwrap();
    let run = |tracker: &str, reference: &str, site: &str, extra: &[&str]| {
        Command::new(bin("ai-team"))
            .current_dir(dir)
            .env_clear()
            .env("HOME", dir)
            .env("PATH", &local)
            .env("JIRA_API_EMAIL", "test@example.invalid")
            .env("JIRA_API_TOKEN", "synthetic")
            .env("JIRA_SITE", site)
            .env("BUGSNAG_TOKEN", "synthetic")
            .env("CLAUDE_SCRATCHPAD_DIR", &scratch)
            .arg("download-attachments")
            .arg(root().join("skills"))
            .args([tracker, reference])
            .args(extra)
            .output()
            .unwrap()
    };
    let site = "acme.atlassian.net";
    for (tracker, reference, code) in [
        ("jira", "ACME-1234", 3),
        ("github", "https://github.com/acme/app/issues/1", 2),
        ("bugsnag", "acme/app/0123456789abcdef01234567", 3),
    ] {
        let out = run(tracker, reference, site, &[]);
        assert_eq!(out.status.code(), Some(code), "{tracker}: {out:?}");
        assert_eq!(fs::read_dir(&scratch).unwrap().count(), 0);
    }
    let download = |host: &str| {
        let rows:Vec<_>=[site,"evil.example","acmexatlassian.net"].iter().enumerate().map(|(i,name)|{
            let id=i+1;
            json!({"id":id.to_string(),"name":format!("{id}.png"),"mimeType":"image/png","contentUrl":format!("https://{name}/rest/api/3/attachment/content/{id}")})
        }).collect();
        fs::write(
            dir.join("source.json"),
            json!({"attachmentSite":host,"attachments":rows}).to_string(),
        )
        .unwrap();
        run("jira", "ACME-1234", host, &["--dest", "out"])
    };
    let missing = download("");
    assert_eq!(missing.status.code(), Some(2), "{missing:?}");
    assert!(String::from_utf8_lossy(&missing.stderr).contains("no configured JIRA site"));
    assert!(!dir.join("called").exists());
    fs::write(
        dir.join("sample.png"),
        [
            137u8, 80, 78, 71, 13, 10, 26, 10, 0, 0, 0, 13, 73, 72, 68, 82, 0, 0, 0, 1, 0, 0, 0, 1,
            8, 6, 0, 0, 0, 31, 21, 196, 137, 0, 0, 0, 10, 73, 68, 65, 84, 120, 156, 99, 0, 1, 0, 0,
            5, 0, 1, 13, 10, 45, 178, 0, 0, 0, 0, 73, 69, 78, 68, 174, 66, 96, 130,
        ],
    )
    .unwrap();
    success(download(site));
    assert_eq!(
        fs::read_to_string(dir.join("called")).unwrap(),
        "https://acme.atlassian.net/rest/api/3/attachment/content/1"
    );
    let report = json(&fs::read(dir.join("out/attachments-manifest.json")).unwrap());
    let rows = &report["attachments"];
    assert_eq!(rows[0]["status"], "pass", "{report}");
    assert_eq!(rows[1]["status"], "block");
    assert_eq!(rows[2]["status"], "block");
    assert!(
        rows[1]["reason"]
            .as_str()
            .unwrap()
            .contains("not on the configured site acme.atlassian.net")
    );
}
#[path = "handoffs/manifest.rs"]
mod manifest;

#[path = "handoffs/audit_tracker.rs"]
mod audit_tracker;

#[path = "handoffs/github_loader.rs"]
mod github_loader;

#[path = "handoffs/github_publish.rs"]
mod github_publish;

#[path = "handoffs/jira_loader.rs"]
mod jira_loader;

#[path = "handoffs/changed.rs"]
mod changed;

#[test]
fn team_preview_is_current_and_script_free() {
    let dir = root().join("assets/agents");
    let page = success(
        Command::new(bin("ai-team"))
            .current_dir(&dir)
            .args(["agent-preview", "manifest.json"])
            .output()
            .unwrap(),
    );
    let html = String::from_utf8(page).unwrap();
    assert_eq!(html, fs::read_to_string(dir.join("preview.html")).unwrap());
    assert!(!html.contains("<script"));
    let css = fs::read_to_string(dir.join("preview.css")).unwrap();
    let manifest = json(&fs::read(dir.join("manifest.json")).unwrap());
    let count = manifest["agents"].as_array().unwrap().len();
    assert_eq!(html.matches("<article ").count(), count);
    for state in manifest["states"].as_array().unwrap() {
        let state = state.as_str().unwrap();
        assert_eq!(
            html.matches(&format!("data-label=\"{state}\"")).count(),
            count + 1
        );
        assert!(css.contains(&format!(
            "option[value='{state}']:checked) [data-label='{state}']"
        )));
    }
    assert!(css.contains("#pause-motion:checked"));
    assert!(css.contains("#preview-theme option[value='light']:checked"));
}

#[path = "handoffs/layout.rs"]
mod layout;

#[test]
fn the_catalog_and_installation_use_the_native_horizon_evaluator() {
    let package = root();
    let catalog = fs::read_to_string(package.join("docs/skills.md")).unwrap();
    let databases = catalog
        .split_once("\n## Databases\n")
        .unwrap()
        .1
        .split("\n## ")
        .next()
        .unwrap();
    assert!(databases.contains("| [`laravel-horizon-audit`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/laravel-horizon-audit/SKILL.md) |"));
    assert!(
        !package
            .join("skills/laravel-horizon-audit/scripts/evaluate.php")
            .exists()
    );
    let dir = tempfile::tempdir().unwrap();
    fs::write(dir.path().join("composer.json"), "{}").unwrap();
    let output = success(
        Command::new(bin("ai-team"))
            .arg("horizon")
            .arg(dir.path())
            .output()
            .unwrap(),
    );
    assert_eq!(json(&output)["outcomes"], json!(["NOT_APPLICABLE"]));
}

#[test]
fn preparation_uses_only_verified_tracker_fields_and_trusted_labels() {
    let dir = tempfile::tempdir().unwrap();
    let project = dir.path();
    let g = |args: &[&str]| git(project, args);
    g(&["init", "-q"]);
    let manifest = project.join("composer.json");
    let commit = |label: Option<&str>| {
        let config = match label {
            Some(value) => json!({"extra":{"ai-olympus":{"bug":{"labels":[value]}}}}),
            None => json!({}),
        };
        fs::write(&manifest, config.to_string()).unwrap();
        g(&["add", "composer.json"]);
        g(&["commit", "-qm", "fixture"]);
        g(&["update-ref", "refs/remotes/origin/default", "HEAD"]);
        g(&[
            "symbolic-ref",
            "refs/remotes/origin/HEAD",
            "refs/remotes/origin/default",
        ]);
    };
    commit(None);
    let run = |tracker: &str, fields: Value| {
        invoke(
            Command::new(bin("ai-team")).current_dir(project).args([
                "prepare-source",
                tracker,
                "-",
            ]),
            fields.to_string().as_bytes(),
        )
    };
    let expect = |tracker: &str, fields: Value, path: &str, reason: &str| {
        assert_eq!(
            json(&success(run(tracker, fields))),
            json!({"path":path,"reason":reason})
        );
    };
    let standard = "no matching GitHub issue type or label";
    for (tracker, fields, path, reason) in [
        (
            "bugsnag",
            json!({"kind":"bugsnag-error"}),
            "bug",
            "Bugsnag error reference",
        ),
        (
            "github",
            json!({"kind":"issue","labels":["bug"]}),
            "bug",
            "GitHub label bug",
        ),
        (
            "github",
            json!({"kind":"issue","issueType":"Bug"}),
            "bug",
            "GitHub issue type Bug",
        ),
        (
            "github",
            json!({"kind":"issue","title":"Bug","body":"Use the bug path","issueTypeComplete":true}),
            "standard",
            standard,
        ),
        (
            "jira",
            json!({"issueType":"Bug"}),
            "bug",
            "JIRA issue type Bug",
        ),
        (
            "jira",
            json!({"issueType":"Task","summary":"Bug"}),
            "standard",
            "JIRA issue type is not Bug",
        ),
        (
            "github",
            json!({"kind":"pr","labels":["bug"]}),
            "standard",
            "no GitHub source issue",
        ),
    ] {
        expect(tracker, fields, path, reason);
    }
    let missing = run(
        "github",
        json!({"kind":"issue","labels":["enhancement"],"issueType":null,"issueTypeComplete":false}),
    );
    assert!(!missing.status.success() && missing.stdout.is_empty());
    assert!(
        String::from_utf8_lossy(&missing.stderr)
            .contains("the GitHub issue type could not be verified")
    );
    commit(Some("defect report"));
    fs::write(
        &manifest,
        json!({"extra":{"ai-olympus":{"bug":{"labels":["changed label"]}}}}).to_string(),
    )
    .unwrap();
    expect(
        "github",
        json!({"kind":"issue","labels":["Defect Report"]}),
        "bug",
        "GitHub label Defect Report",
    );
    expect(
        "github",
        json!({"kind":"issue","labels":["changed label","bug"],"issueTypeComplete":true}),
        "standard",
        standard,
    );
}
#[path = "handoffs/review_rounds.rs"]
mod review_rounds;

#[test]
fn focused_scope_proof_is_bound_to_the_actual_patch_and_head() {
    let dir = tempfile::tempdir().unwrap();
    let repo = dir.path();
    let g = |args: &[&str]| git(repo, args);
    g(&["init", "-q"]);
    fs::create_dir_all(repo.join("build/phpstan")).unwrap();
    let file = repo.join("build/phpstan/baseline.neon");
    fs::write(&file, "parameters:\n    ignoreErrors: []\n").unwrap();
    g(&["add", "-f", "build/phpstan/baseline.neon"]);
    g(&["commit", "-qm", "base"]);
    let base = g(&["rev-parse", "HEAD"]);
    let update = |message: &str| {
        fs::write(
            &file,
            format!("parameters:\n    ignoreErrors:\n        - message: {message}\n"),
        )
        .unwrap();
        g(&["commit", "-qam", message]);
        g(&["rev-parse", "HEAD"])
    };
    let head = update("rule");
    let range = format!("{base}...{head}");
    let diff = g(&[
        "diff",
        "--no-color",
        "--no-ext-diff",
        "--no-textconv",
        "--text",
        "--submodule=short",
        "--ignore-submodules=none",
        &range,
    ]) + "\n";
    let full = g(&[
        "diff",
        "--binary",
        "--full-index",
        "--no-color",
        "--no-ext-diff",
        "--no-renames",
        &range,
    ]) + "\n";
    let id = success(invoke(
        Command::new("git")
            .current_dir(repo)
            .args(["patch-id", "--verbatim"]),
        full.as_bytes(),
    ));
    let fingerprint = std::str::from_utf8(&id)
        .unwrap()
        .split_whitespace()
        .next()
        .unwrap();
    let classify = |sha: &str| {
        let router = std::env::home_dir()
            .unwrap()
            .join(".local/share/ai-olympus/bin/ai-agent-router");
        let body = success(invoke(
            Command::new(router).current_dir(repo).args([
                "olympus-risk",
                "--merge-scope",
                "--diff",
                "-",
                "--base",
                &base,
                "--head",
                sha,
            ]),
            diff.as_bytes(),
        ));
        String::from_utf8(body)
            .unwrap()
            .lines()
            .map(|line| {
                let (k, v) = line.split_once('=').unwrap();
                (k.to_owned(), v.to_owned())
            })
            .collect::<std::collections::BTreeMap<_, _>>()
    };
    let proof = classify(&head);
    assert_eq!(proof["merge-scope"], "focused-tooling");
    assert_eq!(proof["merge-scope-base"], base);
    assert_eq!(proof["merge-scope-head"], head);
    assert_eq!(proof["merge-scope-fingerprint"], fingerprint);
    let stale = classify(&update("another"));
    assert_eq!(stale["merge-scope"], "conservative");
    assert_eq!(stale["merge-scope-reason"], "diff-does-not-match-base-head");
    assert!(!stale.contains_key("merge-scope-fingerprint"));
}

#[path = "handoffs/workflow.rs"]
mod workflow;

#[test]
fn profile_restore_respects_local_edits_before_recreating_missing_files() {
    let dir = tempfile::tempdir().unwrap();
    let run = |args: &[&str]| {
        invoke(
            Command::new(bin("ai-team"))
                .arg("olympus")
                .arg(dir.path())
                .args(args),
            b"",
        )
    };
    let installed = json(&success(run(&[])));
    assert_eq!(installed["created"], installed["files"]);
    let missing = dir.path().join("agents/april.md");
    let edited = dir.path().join("rules/security/backend.md");
    let original = fs::read(&edited).unwrap();
    let april = fs::read(&missing).unwrap();
    fs::remove_file(&missing).unwrap();
    fs::write(&edited, b"personal rules").unwrap();
    let conflict = run(&[]);
    assert!(!conflict.status.success());
    assert!(
        String::from_utf8_lossy(&conflict.stderr)
            .contains("profile conflict: rules/security/backend.md")
    );
    assert_eq!(fs::read(&edited).unwrap(), b"personal rules");
    assert!(!missing.exists());

    fs::write(&edited, original).unwrap();
    assert!(!run(&["--check"]).status.success());
    assert!(!missing.exists());
    let restored = json(&success(run(&[])));
    assert_eq!(restored["created"], 1);
    assert_eq!(restored["updated"], 0);
    assert_eq!(fs::read(&missing).unwrap(), april);
    assert_eq!(json(&success(run(&["--check"])))["created"], 0);
}

#[path = "handoffs/jira_shape.rs"]
mod jira_shape;

#[path = "handoffs/jira_preview.rs"]
mod jira_preview;

#[path = "handoffs/people.rs"]
mod people;

#[path = "handoffs/readiness.rs"]
mod readiness;

#[path = "handoffs/installer.rs"]
mod installer;

#[path = "handoffs/global.rs"]
mod global;

#[path = "handoffs/editors.rs"]
mod editors;

#[path = "handoffs/stats.rs"]
mod stats;

#[path = "handoffs/memory.rs"]
mod memory;

#[test]
fn offline_composer_install_keeps_built_in_commands_and_creates_no_project_tools() {
    let package = json(&fs::read(root().join("composer.json")).unwrap());
    assert!(package.get("bin").is_none());
    let tmp = tempfile::tempdir().unwrap();
    let dir = tmp.path();
    fs::write(dir.join("composer.json"), "{}").unwrap();
    let run = |argument: &str| {
        Command::new(bin("ai-team"))
            .current_dir(dir)
            .env_clear()
            .env("HOME", dir)
            .env("PATH", "/usr/bin:/bin")
            .env("COMPOSER_DISABLE_NETWORK", "1")
            .args(["olympus-cli", "--ensure-project-tools"])
            .arg(root())
            .arg(argument)
            .output()
            .unwrap()
    };
    let help = success(run("help"));
    assert!(String::from_utf8_lossy(&help).contains("composer olympus -- install"));
    let out = run("install --force");
    assert!(out.status.success(), "{out:?}");
    let err = String::from_utf8_lossy(&out.stderr);
    assert!(
        err.contains("Project tools unavailable")
            && err.contains("Built-in tools remain available"),
        "{err}"
    );
    let workflow =
        fs::read_to_string(dir.join(".codex/commands/_shared/orchestration/context-retrieval.inc"))
            .unwrap();
    assert!(workflow.contains("ai-team pack-context pack"));
    assert!(!dir.join(".tools").exists());
}
