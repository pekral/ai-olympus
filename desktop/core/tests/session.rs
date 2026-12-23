#![cfg(unix)]
use cockpit_core::Backend;
use serde_json::Value;
use std::{env, fs, os::unix::fs::PermissionsExt, process::Command, time::Duration};

#[test]
fn provider_sessions() {
    if let Ok(provider) = env::var("COCKPIT_FIXTURE_PROVIDER") {
        exercise(&provider);
        return;
    }
    for provider in ["claude", "codex"] {
        let project = tempfile::tempdir().unwrap();
        let root = project.path();
        fs::write(
            root.join("composer.json"),
            r#"{"extra":{"ai-olympus":{"git-worktrees":false}}}"#,
        )
        .unwrap();
        for tool in ["gh", "acli"] {
            let path = root.join(tool);
            fs::write(&path, "#!/bin/sh\necho '[]'").unwrap();
            fs::set_permissions(path, fs::Permissions::from_mode(0o755)).unwrap();
        }
        let cli = root.join(provider);
        let fixture = concat!(env!("CARGO_MANIFEST_DIR"), "/tests/provider.php");
        fs::write(&cli, format!("#!/bin/sh\nexec php \"{fixture}\" \"$@\"\n")).unwrap();
        fs::set_permissions(&cli, fs::Permissions::from_mode(0o755)).unwrap();
        let folder = if provider == "claude" {
            ".claude"
        } else {
            ".codex"
        };
        for file in [
            "commands/do-it.md",
            "commands/_shared/krang-workflow.inc",
            "agents/krang.md",
            "command-support/_shared/krang-workflow.inc",
        ] {
            let path = root.join(folder).join(file);
            fs::create_dir_all(path.parent().unwrap()).unwrap();
            fs::write(path, "").unwrap();
        }
        let status = Command::new(env::current_exe().unwrap())
            .args(["--exact", "provider_sessions", "--nocapture"])
            .current_dir(root)
            .env("COCKPIT_FIXTURE_PROVIDER", provider)
            .env("AI_OLYMPUS_HOME", root)
            .env(
                "PATH",
                format!("{}:{}", root.display(), env::var("PATH").unwrap()),
            )
            .status()
            .unwrap();
        assert!(status.success(), "{provider}");
    }
}
fn exercise(provider: &str) {
    let (events, rx) = async_channel::bounded(256);
    let (tx, answers) = async_channel::bounded(16);
    let (_stop, cancel) = async_channel::bounded(1);
    let backend = Backend {
        cancel,
        root: concat!(env!("CARGO_MANIFEST_DIR"), "/../..").into(),
        php: "php".into(),
        browser: Some("http://localhost:8000".into()),
        events,
        answers,
    };
    let handle = std::thread::spawn(move || backend.run());
    let mut replies = vec![];
    let mut notified = false;
    let mut resumed = false;
    let mut ready = false;
    let start = std::time::Instant::now();
    loop {
        assert!(start.elapsed() < Duration::from_secs(20), "session timeout");
        let v: Value = match rx.try_recv() {
            Ok(v) => v,
            Err(async_channel::TryRecvError::Empty) => {
                std::thread::sleep(Duration::from_millis(10));
                continue;
            }
            Err(_) => panic!("unexpected end: {:?}", handle.join()),
        };
        let id = v["id"].as_u64().unwrap_or_default();
        let answer = match v["type"].as_str().unwrap() {
            "page" => match v["title"].as_str().unwrap() {
                "Výběr AI providera" => {
                    if provider == "claude" {
                        "0"
                    } else {
                        "1"
                    }
                }
                "Model" => {
                    assert_eq!(v["options"][1], "demo");
                    "1"
                }
                "Úsilí" => "1",
                "Vyřešit úkol" if ready => break,
                "Vyřešit úkol" => "input:ask.test questions.test github.com",
                "Spustit v tomto projektu?" => {
                    assert_eq!(v["workflow"], "do-it");
                    assert_eq!(v["lead"], "krang");
                    assert_eq!(v["worktrees"], false);
                    if provider == "claude" {
                        assert_eq!(v["model"], "demo");
                    } else {
                        assert!(v["model"].is_null());
                    }
                    assert!(v["detail"].as_str().unwrap().contains("ask.test"));
                    "1"
                }
                _ => panic!("unexpected page {v}"),
            },
            "toast" => {
                assert_eq!(
                    v["kind"],
                    if provider == "claude" {
                        "success"
                    } else {
                        "warning"
                    }
                );
                notified = true;
                continue;
            }
            "resume" => {
                assert!(notified);
                assert_eq!(
                    v["text"],
                    if provider == "claude" {
                        "claude --resume fixture"
                    } else {
                        "codex resume fixture"
                    }
                );
                resumed = true;
                continue;
            }
            "text" => {
                let text = v["text"].as_str().unwrap();
                replies.push(text.to_string());
                if text == "working" {
                    "Status?"
                } else {
                    continue;
                }
            }
            "prompt" => {
                if v["approval"] == true {
                    tx.send_blocking((0, "y".into())).unwrap();
                    "n"
                } else {
                    "2"
                }
            }
            "ready" if !ready => {
                ready = true;
                "continue"
            }
            "ready" => "/exit",
            "note" => panic!("provider error: {v}"),
            _ => continue,
        };
        tx.send_blocking((id, answer.into())).unwrap();
    }
    drop(tx);
    let _ = handle.join().unwrap();
    assert!(resumed);
    assert_eq!(
        replies,
        [
            "working",
            "Still working",
            "selected Second",
            "decision: no",
            "same session"
        ]
    );
    let received = fs::read_to_string("received").unwrap();
    assert!(received.contains("Write replies in Markdown"));
    assert!(received.contains("Stay in the current checkout"));
    assert!(received.contains("localhost:8000") && received.contains("server.cjs"));
}
