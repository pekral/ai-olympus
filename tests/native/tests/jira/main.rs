//! Exercise the installed publication stack against local, synthetic transports.
mod edits;
mod mock;
mod reports;
mod review;
use serde_json::{Value, json};
use sha2::{Digest, Sha256};
use std::{
    env, fs,
    io::Write,
    os::unix::fs::{PermissionsExt, symlink},
    path::{Path, PathBuf},
    process::{Command, Output, Stdio},
};
const SITE: &str = "example.atlassian.net";
const KEY: &str = "TEST-1";
const ISSUE: &str = "/rest/api/3/issue/123";
const URL: &str = "https://example.atlassian.net/browse/TEST-1";
const PULL: &str = "https://github.com/example/project/pull/7";
const BACKEND: &str = "jira-prod-eu-33-as-3.prod.atl-paas.net";
const HEAD: &str = "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa";
const BASE: &str = "bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb";
const UPDATED: &str = "2026-11-20T10:02:00.000+0000";
const PRIOR: &str = "2026-11-20T10:01:00.000+0000";
const WIKI: &str = include_str!("summary.wiki");
const OPEN: &str = "* Staff can save and send a delivery. Both steps failed.\n";
const CONTEXT: &str = ".codex/run/fixture.jira-publication.json";
const MANIFEST: &str = ".codex/run/fixture.screenshots.json";
fn read(p: impl AsRef<Path>) -> Value {
    serde_json::from_slice(&fs::read(p).unwrap()).unwrap()
}
fn save(p: impl AsRef<Path>, v: &Value) {
    fs::write(&p, v.to_string()).unwrap();
    fs::set_permissions(p, fs::Permissions::from_mode(0o600)).unwrap();
}
fn digest(data: impl AsRef<[u8]>) -> String {
    format!("{:x}", Sha256::digest(data))
}
fn media_id(n: usize) -> String {
    format!("12345678-9012-3456-7890-{n:012}")
}
fn stored(body: Value) -> Value {
    json!({"id":"17","author":{"accountId":"qa"},"jsdPublic":true,"body":body})
}
fn adf(node: Value) -> Value {
    json!({"type":"doc","version":1,"content":[{"type":"paragraph","content":[node]}]})
}
fn wiki() -> String {
    WIKI.replace("Store", "Save").replace("Release", "Send")
}
fn marked() -> String {
    wiki().replace(
        "{agent-marker}",
        &format!("_cr-comment:actor={}_", &digest("qa@example.test")[..16]),
    )
}
fn calls() -> Vec<String> {
    fs::read_to_string("calls")
        .unwrap()
        .lines()
        .map(str::to_owned)
        .collect()
}
fn writes() -> Vec<String> {
    calls()
        .into_iter()
        .filter(|v| !v.starts_with("GET "))
        .collect()
}
fn err(out: &Output) -> String {
    String::from_utf8_lossy(&out.stderr).into_owned()
}
fn expect(out: &Output, code: i32) {
    let message = err(out);
    assert!(
        !["fixture-token", "internal response", "AI Olympus"]
            .iter()
            .any(|key| message.contains(key))
    );
    assert_eq!(out.status.code(), Some(code), "{message}")
}
fn published(out: &Output, id: &str) {
    expect(out, 0);
    assert_eq!(
        String::from_utf8_lossy(&out.stdout).trim(),
        format!("{URL}?focusedCommentId={id}")
    )
}
fn team(command: &str, args: &[&str]) -> Command {
    let mut cmd = Command::new(".local/bin/ai-team");
    cmd.arg(command).args(args);
    cmd
}
fn convert(text: &str) -> Value {
    let mut cmd = team("wiki-to-adf", &[])
        .stdin(Stdio::piped())
        .stdout(Stdio::piped())
        .spawn()
        .unwrap();
    cmd.stdin
        .take()
        .unwrap()
        .write_all(text.as_bytes())
        .unwrap();
    let out = cmd.wait_with_output().unwrap();
    assert!(out.status.success());
    serde_json::from_slice(&out.stdout).unwrap()
}
fn upsert(args: &[&str]) -> Output {
    team("jira-upsert", args).output().unwrap()
}
fn prepare(args: &[&str]) -> Output {
    team("jira-comment-api", args).output().unwrap()
}
fn setup(mode: &str) {
    for args in [
        &["init", "--quiet"][..],
        &[
            "remote",
            "add",
            "origin",
            "https://github.com/example/project.git",
        ],
    ] {
        assert!(Command::new("git").args(args).status().unwrap().success())
    }
    fs::create_dir_all(".codex/run").unwrap();
    fs::write(".codex/run/fixture.audit", []).unwrap();
    fs::set_permissions(
        ".codex/run/fixture.audit",
        fs::Permissions::from_mode(0o600),
    )
    .unwrap();
    save("comments", &json!([]));
    save("attachments", &json!([]));
    fs::write("calls", []).unwrap();
    let text = match mode {
        "wrong-link" => WIKI.replace("R2]", "R387]"),
        "no-area" => WIKI.replace("(Send form · BASE → HEAD) ", ""),
        "wrong-area" => WIKI.replace("(Send form · BASE → HEAD)", "(Send form · HEAD)"),
        _ => WIKI.into(),
    };
    fs::write("summary.wiki", text).unwrap();
}
fn fixture(mode: &str) {
    let tmp = tempfile::tempdir().unwrap();
    let dir = tmp.path().canonicalize().unwrap();
    let bin = dir.join(".local/bin");
    fs::create_dir_all(&bin).unwrap();
    let installed = env::home_dir().unwrap().join(".local/bin");
    let me = env::current_exe().unwrap();
    for name in ["gh", "curl", "acli"] {
        symlink(&me, bin.join(name)).unwrap()
    }
    let git = env::split_paths(&env::var_os("PATH").unwrap())
        .map(|p| p.join("git"))
        .find(|p| p.is_file())
        .unwrap();
    symlink(git, bin.join("git")).unwrap();
    symlink("/bin/date", bin.join("date")).unwrap();
    for tool in ["ai-team", "ai-review-engine", "ai-agent-policy"] {
        let src = if tool == "ai-agent-policy" && matches!(mode, "sync" | "sync-edit") {
            me.clone()
        } else {
            installed.join(tool)
        };
        symlink(src, bin.join(tool)).unwrap()
    }
    fs::write(dir.join(".fixture-run"), mode).unwrap();
    let out = Command::new(&me)
        .arg("--isolated-fixture")
        .current_dir(&dir)
        .env_clear()
        .env("PATH", &bin)
        .env("HOME", &dir)
        .env("JIRA_TEST_MODE", mode)
        .env("FIXTURE_POLICY", installed.join("ai-agent-policy"))
        .env("ACLI_CONFIG_DIR", dir.join("profile"))
        .env("JIRA_API_EMAIL", "qa@example.test")
        .env("JIRA_API_TOKEN", "fixture-token")
        .env("AUDIT_TRAIL_FILE", dir.join(".codex/run/fixture.audit"))
        .env("AUDIT_TRAIL_ROLE", "april")
        .env("GIT_CONFIG_NOSYSTEM", "1")
        .env("GIT_CONFIG_GLOBAL", "/dev/null")
        .env("GIT_ALLOW_PROTOCOL", "")
        .output()
        .unwrap();
    assert!(out.status.success(), "{mode}: {}", err(&out));
    println!("{mode} passed");
}
fn main() {
    if env::args().nth(1).as_deref() == Some("--isolated-fixture")
        || env::args_os().next().is_some_and(|v| {
            matches!(
                Path::new(&v).file_name().and_then(|s| s.to_str()),
                Some("gh" | "curl" | "acli" | "ai-agent-policy")
            )
        })
    {
        let mode = env::var("JIRA_TEST_MODE").unwrap();
        assert_eq!(fs::read_to_string(".fixture-run").unwrap(), mode);
        let exe = PathBuf::from(env::args_os().next().unwrap());
        let name = exe.file_name().unwrap().to_str().unwrap();
        if matches!(name, "gh" | "curl" | "acli" | "ai-agent-policy") {
            return mock::dispatch(name, &mode);
        }
        assert_eq!(env::current_dir().unwrap(), env::home_dir().unwrap());
        setup(&mode);
        if mode.starts_with("report-") || mode.starts_with("questions-") {
            reports::run(&mode)
        } else {
            edits::run(&mode)
        }
        return;
    }
    let modes = include_str!("cases.txt")
        .lines()
        .collect::<std::collections::BTreeSet<_>>();
    assert_eq!(modes.len(), 76, "incomplete Jira contract suite");
    for mode in modes {
        fixture(mode)
    }
}
