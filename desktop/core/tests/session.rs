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
            r#"{"extra":{"ai-olympus":{"git-worktrees":false,"jira":{"project":"https://jira.example.test/browse/APP"}}}}"#,
        )
        .unwrap();
        for tool in ["gh", "acli"] {
            let path = root.join(tool);
            let script = if tool == "gh" {
                r#"#!/bin/sh
case "$1 $2" in
  "api user") echo '{"login":"fixture"}' ;;
  "pr list") echo '[{"title":"APP-52 update","url":"https://github.com/x/y/pull/9","state":"CLOSED","labels":[{"name":"docs"}]}]' ;;
  "api graphql")
    case "$*" in *"login=fixture"*"states:OPEN, filterBy:{assignee:\$login}"*) ;; *) exit 1 ;; esac
    echo '{"data":{"repository":{"issues":{"nodes":[{"number":42,"title":"Fix","url":"https://github.com/x/y/issues/42","labels":{"nodes":[{"name":"bug"},{"name":"ready"}]},"closedByPullRequestsReferences":{"nodes":[{"url":"https://github.com/x/y/pull/12","title":"Patch","labels":{"nodes":[{"name":"review"}]}}]}}]}}}}' ;;
  *) echo '[]' ;;
esac"#
            } else {
                r#"#!/bin/sh
echo '[{"key":"APP-52","self":"https://jira.example.test/rest/api/3/issue/1","fields":{"project":{"key":"APP"},"summary":"Fix Jira","labels":["team"],"description":"https://github.com/x/y/pull/9"}}]'"#
            };
            fs::write(&path, script).unwrap();
            fs::set_permissions(path, fs::Permissions::from_mode(0o755)).unwrap();
        }
        let cli = root.join(provider);
        let fixture = concat!(env!("CARGO_MANIFEST_DIR"), "/tests/provider.php");
        // Keep the first review process alive after it closes its input.
        let script = format!(
            "#!/bin/sh\nphp \"{fixture}\" \"$@\" || exit 1\nif test -f delay; then mv delay closing; sleep 1; fi\n"
        );
        fs::write(&cli, script).unwrap();
        fs::set_permissions(&cli, fs::Permissions::from_mode(0o755)).unwrap();
        let folder = if provider == "claude" {
            ".claude"
        } else {
            ".codex"
        };
        let skills = if provider == "claude" { ".claude" } else { ".agents" };
        let skill = root.join(skills).join("skills/resolve-issue");
        fs::create_dir_all(&skill).unwrap();
        fs::write(skill.join("SKILL.md"), "Resolve the selected issue").unwrap();
        for file in [
            "commands/do-it.md",
            "commands/report-code-review.md",
            "commands/_shared/krang-workflow.inc",
            "agents/krang.md",
            "command-support/_shared/krang-workflow.inc",
        ] {
            let path = root.join(folder).join(file);
            fs::create_dir_all(path.parent().unwrap()).unwrap();
            fs::write(path, "Execute fixture instructions for $ARGUMENTS").unwrap();
        }
        fs::write(
            root.join(folder).join("agents/krang.md"),
            "---\nmodel: opus\neffort: high\n---\nAgent",
        )
        .unwrap();
        fs::write(
            root.join(folder).join("agents/krang.toml"),
            r#"model="demo-codex"
model_reasoning_effort="high""#,
        )
        .unwrap();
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
    let mut github_loaded = false;
    let mut jira_loaded = false;
    let mut selected = false;
    let mut ready = false;
    let mut reviews = 0;
    let mut run = 0;
    let mut finished = vec![];
    let mut pending_approval = None;
    let mut followup = false;
    let mut warned = false;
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
                "Vyřešit úkol" if reviews == 2 => break,
                "Vyřešit úkol" if ready => "1",
                "Kontrola PR" => {
                    r#"queue:[["First","https://github.com/x/y/pull/42"],["Second","https://github.com/x/y/issues/8"]]"#
                }
                "Spustit v tomto projektu?" if ready => {
                    assert_eq!(v["workflow"], "report-code-review");
                    assert_eq!(v["queue"][0], "https://github.com/x/y/pull/42");
                    assert_eq!(v["queue"][1], "https://github.com/x/y/issues/8");
                    "1"
                }
                "Vyřešit úkol" if !selected => continue,
                "Spustit v tomto projektu?" if !selected => {
                    assert_eq!(v["workflow"], "resolve-issue");
                    assert_eq!(v["text"], "https://github.com/x/y/issues/42");
                    assert_eq!(v["label"], "#42    Fix");
                    let detail = v["detail"].as_str().unwrap();
                    assert!(detail.contains("skills/resolve-issue/SKILL.md"));
                    assert!(detail.contains("https://github.com/x/y/issues/42"));
                    assert!(!detail.contains("worktree"));
                    selected = true;
                    "0"
                }
                "Vyřešit úkol" => "input:ask.test questions.test github.com",
                "Spustit v tomto projektu?" => {
                    assert_eq!(v["workflow"], "do-it");
                    assert_eq!(v["lead"], "krang");
                    assert_eq!(v["worktrees"], false);
                    assert_eq!(
                        v["model"],
                        if provider == "claude" {
                            "opus"
                        } else {
                            "demo-codex"
                        }
                    );
                    assert_eq!(v["effort"], "high");
                    assert!(v["detail"].as_str().unwrap().contains("ask.test"));
                    "1"
                }
                _ => panic!("unexpected page {v}"),
            },
            "tasks" if !selected && v["source"] == "jira" => {
                assert_eq!(v["labels"][0], "APP-52    Fix Jira");
                let row = &v["details"][0];
                assert_eq!(row["labels"][0], "team");
                assert_eq!(row["pulls"].as_array().unwrap().len(), 1);
                assert_eq!(row["pulls"][0]["state"], "CLOSED");
                assert_eq!(row["pulls"][0]["labels"][0], "docs");
                jira_loaded = true;
                if !github_loaded {
                    continue;
                }
                "1:0"
            }
            "tasks" if !selected && v["source"] == "github" => {
                assert_eq!(v["labels"][0], "#42    Fix");
                let row = &v["details"][0];
                assert_eq!(row["labels"], serde_json::json!(["bug", "ready"]));
                assert_eq!(row["pulls"][0]["url"], "https://github.com/x/y/pull/12");
                assert_eq!(row["pulls"][0]["title"], "Patch");
                assert_eq!(row["pulls"][0]["labels"][0], "review");
                github_loaded = true;
                if !jira_loaded {
                    continue;
                }
                "1:0"
            }
            "toast" if v["kind"] == "warning" => {
                assert!(v["text"].as_str().unwrap().contains("znovu"));
                warned = true;
                continue;
            }
            "toast" => {
                assert_eq!(v["kind"], "success", "{v}");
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
            "queue" => {
                run = id;
                assert_eq!(v["labels"], serde_json::json!(["First", "Second"]));
                continue;
            }
            "open" if ready => {
                assert_eq!(v["slot"], reviews);
                assert_eq!(finished.len(), reviews);
                assert_eq!(
                    v["text"],
                    if reviews == 0 {
                        "https://github.com/x/y/pull/42"
                    } else {
                        "https://github.com/x/y/issues/8"
                    }
                );
                reviews += 1;
                continue;
            }
            "review_end" if finished.len() == 2 => {
                assert_eq!(v["slot"], 0);
                assert_eq!(v["error"], "Provider vrátil jinou relaci.");
                tx.send_blocking((run, r#"[1,0,"/exit"]"#.into())).unwrap();
                continue;
            }
            "review_end" => {
                assert!(v["error"].is_null(), "{v}");
                assert_eq!(v["resumable"], true);
                if v["initial"] == true {
                    finished.push(v["slot"].as_u64().unwrap());
                    if finished.len() == 2 {
                        fs::write("mismatch", "").unwrap();
                        tx.send_blocking((run, r#"[0,0,"Check identity"]"#.into()))
                            .unwrap();
                    }
                } else {
                    assert_eq!(v["slot"], 0);
                    followup = true;
                    let approval = pending_approval.take().unwrap();
                    tx.send_blocking((run, format!(r#"[1,{approval},"n"]"#)))
                        .unwrap();
                }
                continue;
            }
            "prompt" if reviews > 0 => {
                if reviews == 1 {
                    fs::write("delay", "").unwrap();
                    tx.send_blocking((run, format!(r#"[0,{id},"n"]"#))).unwrap();
                } else {
                    assert_eq!(v["slot"], 1);
                    pending_approval = Some(id);
                    tx.send_blocking((run, r#"[0,0,"Explain the first review"]"#.into()))
                        .unwrap();
                }
                continue;
            }
            "text" if reviews == 1 && v["text"] == "decision: no" => {
                while !std::path::Path::new("closing").exists() {
                    assert!(start.elapsed() < Duration::from_secs(15));
                    std::thread::sleep(Duration::from_millis(10));
                }
                tx.send_blocking((run, r#"[0,0,"During shutdown"]"#.into()))
                    .unwrap();
                continue;
            }
            "text" if finished.len() == 2 => panic!("unexpected output from another thread: {v}"),
            "text" if reviews > 0 => continue,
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
    assert_eq!(reviews, 2);
    assert_eq!(finished, vec![0, 1]);
    assert!(followup);
    assert!(warned, "lost follow-up during shutdown");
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
    let lines = received
        .lines()
        .filter(|l| l.contains("Execute fixture instructions for"))
        .collect::<Vec<_>>();
    assert_eq!(lines.len(), 3);
    assert!(lines[0].contains("ask.test"));
    assert!(
        lines[1].contains("for https://github.com/x/y/pull/42") && !lines[1].contains("issues/8")
    );
    assert!(
        lines[2].contains("for https://github.com/x/y/issues/8") && !lines[2].contains("pull/42")
    );
    assert_eq!(
        received
            .matches(if provider == "claude" {
                "--agent krang"
            } else {
                "app-server --listen"
            })
            .count(),
        5
    );
    assert!(received.contains("Explain the first review"));
    assert!(received.contains(if provider == "claude" {
        "--resume fixture"
    } else {
        "thread/resume"
    }));
    if provider == "claude" {
        assert!(
            received.contains("--agent krang")
                && !received.contains("--model")
                && !received.contains("--effort")
        )
    } else {
        assert!(received.contains("demo-codex") && received.contains("high"))
    }
    assert!(received.contains("Write replies in Markdown"));
    assert!(received.contains("Stay in the current checkout"));
    assert!(received.contains("localhost:8000") && received.contains("server.cjs"));
}
