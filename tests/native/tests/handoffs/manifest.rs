use super::common::*;
use std::{fs, process::Command};

#[test]
fn voice_cli_preserves_the_manifest_fallback_and_usage_status() {
    let run = |option: &str, data: &str| {
        invoke(
            Command::new(bin("ai-team")).args(["voice", option]),
            data.as_bytes(),
        )
    };
    for input in [
        "{}",
        r#"{"voice":true}"#,
        "not json",
        r#"{"voice":"relaxed"}"#,
        r#"{"voice":"sarcastic"}"#,
        r#"{"voice":"Technical"}"#,
    ] {
        assert_eq!(success(run("--stdin", input)), b"relaxed\n");
    }
    assert_eq!(
        success(run("--stdin", r#"{"voice":"technical"}"#)),
        b"technical\n"
    );
    assert!(run("--self-test", "").status.success());
    assert_eq!(run("--bogus", "").status.code(), Some(1));
}

#[test]
fn manifest_failures_are_reported_by_every_consumer() {
    for state in ["absent", "invalid", "unreadable", "valid"] {
        let temp = tempfile::tempdir().unwrap();
        let dir = temp.path();
        let g = |args: &[&str]| git(dir, args);
        g(&["init", "-q"]);
        if state != "absent" {
            let text = if state == "invalid" {
                "{ not json"
            } else {
                r#"{"extra":{"ai-olympus":{"voice":"technical"}}}"#
            };
            fs::write(dir.join("composer.json"), text).unwrap();
            g(&["add", "-f", "composer.json"]);
        }
        g(&["commit", "--allow-empty", "-qm", "base"]);
        g(&["update-ref", "refs/remotes/origin/master", "HEAD"]);
        g(&[
            "symbolic-ref",
            "refs/remotes/origin/HEAD",
            "refs/remotes/origin/master",
        ]);
        if state == "unreadable" {
            let id = g(&["rev-parse", "HEAD:composer.json"]);
            fs::remove_file(dir.join(".git/objects").join(&id[..2]).join(&id[2..])).unwrap();
        }
        let tools = std::env::home_dir()
            .unwrap()
            .join(".local/share/ai-olympus/bin");
        let run = |exe: &str, args: &[&str], input: &str| {
            let path = match exe {
                "ai-agent-router" | "ai-quality-gate" => tools.join(exe),
                _ => bin(exe),
            };
            invoke(
                Command::new(path).current_dir(dir).args(args),
                input.as_bytes(),
            )
        };
        let reader = run("ai-agent-policy", &["manifest"], "");
        let voice = run("ai-team", &["voice"], "");
        let broken = matches!(state, "invalid" | "unreadable");
        assert_eq!(
            reader.status.code(),
            Some(if broken { 3 } else { 0 }),
            "{state}: {reader:?}"
        );
        assert_eq!(voice.status.code(), Some(0));
        if state == "valid" {
            assert_eq!(voice.stdout, b"technical\n");
            continue;
        }
        assert_eq!(reader.stdout, b"{}\n");
        assert_eq!(voice.stdout, b"relaxed\n");
        for out in [&reader, &voice] {
            let err = String::from_utf8_lossy(&out.stderr);
            match state {
                "absent" => assert!(err.is_empty(), "{err}"),
                "unreadable" => assert!(err.contains("exists but cannot be read"), "{err}"),
                _ => assert!(err.contains("composer.json on"), "{err}"),
            }
        }
        let skills = root().join("skills");
        let validation=serde_json::json!({"head_sha":g(&["rev-parse","HEAD"]),"tests":["vendor/bin/pest tests/x.php"]}).to_string();
        let diff = "diff --git a/src/a.php b/src/a.php\n--- a/src/a.php\n+++ b/src/a.php\n@@ -1 +1 @@\n-a\n+b\n";
        let pr = r#"{"kind":"pr","url":"u","title":"t","body":"b","comments":[],"reviewComments":[],"reviews":[],"reviewCommentsComplete":true}"#;
        for (exe, args, input, stdout, needle) in [
            (
                "ai-review-engine",
                vec![
                    "recurrence",
                    skills.to_str().unwrap(),
                    "--store",
                    "/dev/null",
                ],
                "",
                false,
                "composer.json on",
            ),
            (
                "ai-agent-router",
                vec!["olympus-risk", "--merge-risk", "--diff", "-"],
                diff,
                true,
                "project-paths=unavailable",
            ),
            (
                "ai-agent-policy",
                vec!["history-scan", "text"],
                pr,
                true,
                "not-verified: default-branch manifest",
            ),
            (
                "ai-agent-router",
                vec!["parallel"],
                "a|STANDARD||f\n",
                false,
                "composer.json on",
            ),
            (
                "ai-agent-policy",
                vec!["manifest", "--switch", "interactive-testing"],
                "",
                false,
                "composer.json on",
            ),
            (
                "ai-agent-policy",
                vec!["manifest", "--switch", "helper-agents"],
                "",
                false,
                "composer.json on",
            ),
            (
                "ai-quality-gate",
                vec!["olympus-fast-checks"],
                "",
                true,
                "cannot be read as a manifest",
            ),
            (
                "ai-quality-gate",
                vec!["olympus-validation", "--manifest", "-", "--dry-run"],
                validation.as_str(),
                false,
                "composer.json on",
            ),
        ] {
            let out = run(exe, &args, input);
            let report = String::from_utf8_lossy(if stdout { &out.stdout } else { &out.stderr });
            assert_eq!(report.contains(needle), broken, "{state} {args:?}: {out:?}");
            if args[0] == "history-scan" && state == "unreadable" {
                assert_eq!(out.status.code(), Some(3));
            }
        }
    }
}
