mod common;
use common::*;
use serde_json::json;
use std::{env, fs, process::Command};

#[test]
fn graph_slice_pack_and_failed_tool_replacement() {
    let cache = tempfile::tempdir().unwrap();
    let checkout = tempfile::tempdir().unwrap();
    let repo = checkout.path();
    let tools = repo.join(".tools");
    fs::create_dir(&tools).unwrap();
    for name in ["ai-code-graph", "ai-context-packer"] {
        fs::copy(root().join(".tools").join(name), tools.join(name)).unwrap();
    }
    git(repo, &["init", "-q"]);
    fs::create_dir(repo.join("src")).unwrap();
    fs::write(
        repo.join("src/Installer.php"),
        "<?php\nfinal class Installer { public function install(): void {} }\n",
    )
    .unwrap();
    fs::write(repo.join(".gitignore"), "/.tools/\n/.claude/\n").unwrap();
    fs::write(
        repo.join("composer.json"),
        json!({"autoload":{"psr-4":{"App\\":"src/"}}}).to_string(),
    )
    .unwrap();
    git(repo, &["add", "src", ".gitignore", "composer.json"]);
    git(repo, &["commit", "-qm", "fixture"]);
    let tool = |args: &[&str]| {
        let mut cmd = Command::new(bin("ai-team"));
        cmd.current_dir(repo)
            .env("XDG_CACHE_HOME", cache.path().canonicalize().unwrap())
            .args(["project-tools", "context"])
            .args(args);
        cmd
    };
    let run = |args: &[&str]| success(invoke(&mut tool(args), b""));
    run(&["status"]);
    let work = repo.join(".claude/run/context-test");
    fs::create_dir_all(&work).unwrap();
    let built = json(&run(&["graph", "build"]));
    assert!(built["files"].as_u64().unwrap() > 0 && built["errors"] == 0);
    let slice = json(&run(&["graph", "query", "Installer", "--limit", "5"]));
    assert_eq!(slice["graph"]["state"], "fresh");
    assert_eq!(slice["entities"][0]["file"], "src/Installer.php");
    assert!(slice["related"].as_array().unwrap().len() <= 5);
    fs::write(work.join("slice.json"), slice.to_string()).unwrap();
    let gate = json(&success(
        Command::new(bin("ai-team"))
            .current_dir(repo)
            .env("XDG_CACHE_HOME", cache.path().canonicalize().unwrap())
            .args([
                "gate-context",
                "--task-type",
                "bug",
                "--path",
                "src/Installer.php",
                "--symbol",
                "Installer",
            ])
            .output()
            .unwrap(),
    ));
    let request = json!({"gate":gate,"task":{"type":"bug","description":"Graph test","paths":["src/Installer.php"],"symbols":["Installer"]}});
    fs::write(work.join("request.json"), request.to_string()).unwrap();
    fs::write(
        work.join("candidates.json"),
        r#"{"queried":["repository"],"items":[]}"#,
    )
    .unwrap();
    let package = work.join("package.json");
    let pack = |mode: &str, output: &str| {
        let mut cmd = Command::new(bin("ai-team"));
        cmd.current_dir(repo)
            .env("XDG_CACHE_HOME", cache.path().canonicalize().unwrap())
            .args([
                "pack-context",
                mode,
                "--native",
                "--request",
                ".claude/run/context-test/request.json",
                "--output",
                output,
            ]);
        if mode == "pack" {
            cmd.args([
                "--candidates",
                ".claude/run/context-test/candidates.json",
                "--run-dir",
                ".claude/run",
                "--graph-slice",
                ".claude/run/context-test/slice.json",
            ]);
        }
        cmd
    };
    let output = ".claude/run/context-test/package.json";
    let miss = pack("lookup", output)
        .args(["--cache-dir", ".claude/run/context-test/cache"])
        .output()
        .unwrap();
    assert_eq!(miss.status.code(), Some(3), "{miss:?}");
    assert!(!package.exists());
    let result = json(&success(pack("pack", output).output().unwrap()));
    assert_eq!(result["status"], "packed");
    assert_eq!(result["graph"], "hit");
    let payload = json(&fs::read(package).unwrap());
    assert_eq!(
        payload["context"]["related_code"][0]["text"],
        "src/Installer.php"
    );
    let meta = &payload["metadata"];
    for (used, max) in [
        ("estimated_tokens", "max_tokens"),
        ("items_returned", "max_items"),
    ] {
        assert!(meta[used].as_u64().unwrap() <= meta["budget"][max].as_u64().unwrap());
    }
    assert!(
        !tool(&["graph", "query", "--help", "--limit", "5"])
            .output()
            .unwrap()
            .status
            .success()
    );
    assert!(
        !pack("pack", "tracked.json")
            .output()
            .unwrap()
            .status
            .success()
    );
    assert!(!repo.join("tracked.json").exists());
    let stub = work.join("curl.rs");
    fs::write(&stub,r#"fn main(){let mut args=std::env::args().skip_while(|a|a!="-o");args.next();std::fs::write(args.next().unwrap(),"invalid").unwrap();std::fs::write("download-attempted",[]).unwrap();}"#).unwrap();
    assert!(
        Command::new("rustc")
            .arg(stub)
            .arg("-o")
            .arg(work.join("curl"))
            .status()
            .unwrap()
            .success()
    );
    let path = env::join_paths(
        std::iter::once(work.clone()).chain(env::split_paths(&env::var_os("PATH").unwrap())),
    )
    .unwrap();
    assert!(
        !tool(&["install", "--replace"])
            .env("PATH", path)
            .output()
            .unwrap()
            .status
            .success()
    );
    assert!(repo.join("download-attempted").is_file());
    run(&["status"]);
    for name in ["ai-code-graph", "ai-context-packer"] {
        assert_eq!(
            fs::read(tools.join(name)).unwrap(),
            fs::read(root().join(".tools").join(name)).unwrap(),
            "{name} changed after failed install"
        );
    }
    assert!(
        !tool(&["graph", "build"])
            .env("XDG_CACHE_HOME", &work)
            .output()
            .unwrap()
            .status
            .success()
    );
    assert!(!work.join("ai-olympus").exists());
}
