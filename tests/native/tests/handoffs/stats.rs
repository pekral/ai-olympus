use super::*;
use std::path::Path;

#[test]
fn orchestration_keeps_retrieval_and_graph_counters_including_zero() {
    let dir = tempfile::tempdir().unwrap();
    let store = dir.path().join("metrics.jsonl");
    let metrics = std::env::home_dir()
        .unwrap()
        .join(".local/share/ai-olympus/bin/ai-agent-metrics");
    let mut command = Command::new(metrics);
    command
        .args(["record-orchestration", "--store"])
        .arg(&store)
        .args([
            "--initial-tier",
            "FAST",
            "--final-tier",
            "STANDARD",
            "--status",
            "success",
        ]);
    let counters = [
        ("items_inspected", 12),
        ("context_cache_hits", 1),
        ("context_cache_misses", 0),
        ("retrieval_seconds", 41),
        ("graph_hits", 1),
        ("graph_misses", 2),
        ("items_from_graph", 4),
        ("items_from_search", 3),
        ("files_avoided", 35),
    ];
    for (key, value) in counters {
        command
            .arg(format!("--{}", key.replace('_', "-")))
            .arg(value.to_string());
    }
    success(command.output().unwrap());
    let row = json(&fs::read(store).unwrap());
    for (key, value) in counters {
        assert_eq!(row[key], value, "{key}");
    }
}

fn stats(dir: &Path, args: &[&str]) -> String {
    let output = success(
        Command::new(bin("ai-team"))
            .current_dir(dir)
            .env("AI_OLYMPUS_HOME", dir)
            .arg("olympus-cli")
            .arg(root())
            .args(args)
            .output()
            .unwrap(),
    );
    String::from_utf8(output).unwrap()
}

#[test]
fn the_selected_metrics_store_follows_the_override_and_home_priority() {
    let tmp = tempfile::tempdir().unwrap();
    let dir = tmp.path();
    fs::create_dir(dir.join(".ai-olympus")).unwrap();
    fs::write(
        dir.join(".ai-olympus/metrics.jsonl"),
        r#"{"initial_tier":"FAST","final_tier":"FAST"}"#,
    )
    .unwrap();
    fs::write(
        dir.join("metrics.jsonl"),
        r#"{"initial_tier":"STANDARD","final_tier":"CRITICAL"}"#,
    )
    .unwrap();
    let path = dir.to_str().unwrap();
    for (selected, home, profile, expected) in [
        (format!("{path}/"), path, "", "CRITICAL              1"),
        (String::new(), path, "", "FAST                  1"),
        (String::new(), "", path, "FAST                  1"),
    ] {
        let out = success(
            Command::new(bin("ai-team"))
                .current_dir(dir)
                .env_clear()
                .env("AI_OLYMPUS_HOME", selected)
                .env("HOME", home)
                .env("USERPROFILE", profile)
                .arg("olympus-stats")
                .output()
                .unwrap(),
        );
        assert!(String::from_utf8(out).unwrap().contains(expected));
    }
    let fresh = tempfile::tempdir().unwrap();
    let out = Command::new(bin("ai-team"))
        .current_dir(fresh.path())
        .env_clear()
        .arg("olympus-cli")
        .arg(root())
        .arg("stats")
        .output()
        .unwrap();
    assert_eq!(out.status.code(), Some(1));
    assert!(String::from_utf8_lossy(&out.stderr).contains("Cannot resolve a home directory"));
    assert_eq!(fs::read_dir(fresh.path()).unwrap().count(), 0);
}

#[test]
fn individual_agent_reports_do_not_inflate_routing_totals() {
    let tmp = tempfile::tempdir().unwrap();
    let dir = tmp.path();
    let help = stats(dir, &[]);
    assert!(help.contains("composer olympus -- stats [--last=7d|30d|all]"));
    assert!(help.contains("Summarise local orchestration metrics"));
    let date = success(
        Command::new("date")
            .args(["-u", "+%Y-%m-%dT%H:%M:%SZ"])
            .output()
            .unwrap(),
    );
    let row = json!({"initial_tier":"FAST","final_tier":"STANDARD","timestamp":String::from_utf8(date).unwrap().trim()});
    let event = json!({"kind":"agent-v1","run":"demo","id":"a","agent":"raphael","model":"small","phase":"qa","iteration":1,"attempt":1,"start":1,"end":10,"outcome":"passed"});
    fs::write(dir.join("metrics.jsonl"), format!("{row}\n\n{event}\n")).unwrap();
    let report = stats(dir, &["stats", "--run=demo"]);
    assert!(
        report.contains("raphael") && report.contains("Wall time (ms)   9"),
        "{report}"
    );
    let all = stats(dir, &["stats", "--last=all"]);
    assert_eq!(stats(dir, &["stats"]), all);
    for text in [all, stats(dir, &["stats", "--last=7d"])] {
        assert!(
            text.contains("Runs                  1")
                && text.contains("FAST escalations      1 / 1"),
            "{text}"
        );
    }
}
