use super::common::{bin, git, json, root, success};
use serde_json::{Value, json};
use sha2::{Digest, Sha256};
use std::{
    fs,
    os::unix::fs::{PermissionsExt, symlink},
    path::PathBuf,
    process::{Command, Output},
};

struct Project {
    temp: tempfile::TempDir,
    dir: PathBuf,
    home: PathBuf,
    gate: PathBuf,
}

impl Project {
    fn new() -> Self {
        let temp = tempfile::tempdir().unwrap();
        let dir = temp.path().join("project");
        let home = temp.path().join("home");
        fs::create_dir(&dir).unwrap();
        fs::create_dir_all(home.join(".local/bin")).unwrap();
        for name in ["ai-quality-gate", "ai-agent-policy", "ai-team"] {
            symlink(bin(name), home.join(".local/bin").join(name)).unwrap();
        }
        let gate = std::env::home_dir()
            .unwrap()
            .join(".local/share/ai-olympus/bin/ai-quality-gate");
        git(&dir, &["init", "-q"]);
        fs::write(dir.join(".gitignore"), "/.claude/run/\n").unwrap();
        Self {
            temp,
            dir,
            home,
            gate,
        }
    }
    fn run(&self, args: &[&str]) -> Output {
        let paths = std::env::join_paths(
            std::iter::once(self.home.join(".local/bin"))
                .chain(std::env::split_paths(&std::env::var_os("PATH").unwrap())),
        )
        .unwrap();
        Command::new(&self.gate)
            .current_dir(&self.dir)
            .env("PATH", paths)
            .env_remove("AI_OLYMPUS_LOCK_HELD_BY")
            .env("HOME", &self.home)
            .env("FIXTURE_GATE", &self.gate)
            .env("AI_OLYMPUS_LOCK_DIR", self.temp.path().join("locks"))
            .args(args)
            .output()
            .unwrap()
    }
    fn commit(&self, manifest: Value) {
        fs::write(
            self.dir.join("composer.json"),
            json!({"extra":{"ai-olympus":manifest}}).to_string(),
        )
        .unwrap();
        git(&self.dir, &["add", "composer.json", ".gitignore"]);
        git(&self.dir, &["commit", "-qm", "manifest"]);
        git(
            &self.dir,
            &["update-ref", "refs/remotes/origin/master", "HEAD"],
        );
        git(
            &self.dir,
            &[
                "symbolic-ref",
                "refs/remotes/origin/HEAD",
                "refs/remotes/origin/master",
            ],
        );
    }
    fn verify(&self, code: i32, status: &str) -> Value {
        let sha = git(&self.dir, &["rev-parse", "HEAD"]);
        verdict(
            self.run(&["olympus-verify", "--tier", "full", &sha]),
            code,
            status,
        )
    }
    fn full(&self) -> Value {
        json(&success(self.run(&["olympus-run", "--tier", "full"])))
    }
}

fn verdict(output: Output, code: i32, status: &str) -> Value {
    assert_eq!(output.status.code(), Some(code), "{output:?}");
    let result = json(&output.stdout);
    assert_eq!(result["status"], status, "{result}");
    result
}

#[test]
fn gate_requires_private_proof_and_respects_empty_fresh_list() {
    let p = Project::new();
    p.commit(json!({"gate":["make --version"],"gate-fresh":["make --version"]}));
    let result = p.full();
    let record = p.dir.join(result["record"].as_str().unwrap());
    assert_eq!(
        json(&fs::read(record).unwrap())["quality_gate"],
        "ai-quality-gate"
    );
    p.verify(0, "valid");
    fs::rename(
        p.home.join(".ai-quality-gate"),
        p.temp.path().join("old-store"),
    )
    .unwrap();
    p.verify(12, "stale");
    p.commit(json!({"gate":["make --version"],"gate-fresh":[]}));
    let empty = p.full();
    assert_eq!(empty["status"], "passed");
    assert_eq!(empty["fresh"], json!([]));
}

#[test]
fn a_record_requires_every_field_a_matching_log_and_complete_commands() {
    let p = Project::new();
    p.commit(json!({"gate":["make --version","make --help"],"gate-fresh":[]}));
    p.verify(10, "missing");
    let result = p.full();
    let record = p.dir.join(result["record"].as_str().unwrap());
    let log = p.dir.join(result["log"].as_str().unwrap());
    let evidence = json(&fs::read(&record).unwrap());
    let original = fs::read(&log).unwrap();
    assert_eq!(
        evidence["log_sha256"],
        format!("{:x}", Sha256::digest(&original))
    );
    assert_eq!(evidence["tree"], git(&p.dir, &["rev-parse", "HEAD^{tree}"]));
    assert_eq!(evidence["head"], git(&p.dir, &["rev-parse", "HEAD"]));
    for (path, mode) in [
        (record.parent().unwrap(), 0o700),
        (record.as_path(), 0o600),
        (log.as_path(), 0o600),
    ] {
        assert_eq!(path.metadata().unwrap().permissions().mode() & 0o777, mode);
    }
    assert_eq!(p.full()["status"], "taken-over");
    for key in [
        "schema",
        "tier",
        "tree",
        "head",
        "merge_base",
        "commands",
        "environment",
        "actor",
        "started_at",
        "finished_at",
        "duration_seconds",
        "exit_code",
        "log_sha256",
    ] {
        let mut v = evidence.clone();
        assert!(v.as_object_mut().unwrap().remove(key).is_some(), "{key}");
        fs::write(&record, v.to_string()).unwrap();
        p.verify(12, "stale");
    }
    let mut short = evidence.clone();
    short["commands"].as_array_mut().unwrap().truncate(1);
    fs::write(&record, short.to_string()).unwrap();
    p.verify(12, "stale");
    short["commands"][0]["exit_code"] = json!(1);
    short["exit_code"] = json!(1);
    fs::write(&record, short.to_string()).unwrap();
    assert_eq!(p.verify(11, "failed")["fresh_exit_code"], 0);
    fs::write(&record, evidence.to_string()).unwrap();
    fs::write(&log, "other output").unwrap();
    p.verify(12, "stale");
    fs::write(&log, &original).unwrap();
    p.verify(0, "valid");
    let outside = p.temp.path().join("outside");
    fs::rename(&record, &outside).unwrap();
    symlink(&outside, &record).unwrap();
    p.verify(12, "stale");
    verdict(p.run(&["olympus-run", "--tier", "full"]), 3, "refused");
    assert_eq!(json(&fs::read(outside).unwrap()), evidence);
}

#[test]
fn gate_requires_opt_in_and_ignores_branch_only_commands() {
    let p = Project::new();
    p.commit(json!({"gate":["make --version"]}));
    p.verify(5, "not-configured");
    verdict(
        p.run(&["olympus-run", "--tier", "full"]),
        5,
        "not-configured",
    );
    fs::write(
        p.dir.join("composer.json"),
        json!({"extra":{"ai-olympus":{"gate":["make --version"],"pr-gate":["make --help"]}}})
            .to_string(),
    )
    .unwrap();
    git(&p.dir, &["commit", "-qam", "branch"]);
    p.verify(5, "not-configured");
    p.commit(json!({"gate":["make --help"],"pr-gate":["make --version"]}));
    fs::write(p.dir.join("untracked"), "changed").unwrap();
    for tier in ["pr", "full"] {
        verdict(p.run(&["olympus-run", "--tier", tier]), 7, "dirty");
    }
    p.verify(10, "missing");
}

#[test]
fn exclusive_rejects_mixed_modes_and_unapproved_commands() {
    let p = Project::new();
    p.commit(json!({}));
    for args in [
        vec!["olympus-run", "--exclusive"],
        vec![
            "olympus-run",
            "--exclusive",
            "--tier",
            "full",
            "--command",
            "make --version",
        ],
        vec!["olympus-verify", "--tier", "full", "--help"],
    ] {
        assert_eq!(p.run(&args).status.code(), Some(1));
    }
    verdict(
        p.run(&[
            "olympus-run",
            "--exclusive",
            "--command",
            "make --version && make --help",
        ]),
        3,
        "refused",
    );
    let run = |cmd| {
        p.run(&[
            "olympus-run",
            "--exclusive",
            "--resource",
            "cpu",
            "--command",
            cmd,
            "--command",
            "make --version",
        ])
    };
    verdict(run("make missing-target"), 4, "failed");
    verdict(run("make --help"), 0, "passed");
}

#[test]
fn installer_documents_the_gate_contract() {
    let docs = fs::read_to_string(root().join("docs/installation.md")).unwrap();
    let history = fs::read_to_string(root().join("CHANGELOG.md")).unwrap();
    for key in ["pr-gate", "gate-fresh", "gate-evidence"] {
        assert!(docs.contains(&format!("| `{key}` |")));
        assert!(history.contains(&format!("`{key}`")));
    }
    assert!(docs.contains("| `lock.cpu-slots` |"));
}

#[test]
fn evidence_must_be_ignored_untracked_and_inside_the_checkout() {
    let p = Project::new();
    for path in [
        "public",
        "../outside",
        ".claude/run/link/store",
        ".claude/run/tracked",
    ] {
        if path.ends_with("store") {
            fs::create_dir_all(p.dir.join(".claude/run")).unwrap();
            symlink(&p.home, p.dir.join(".claude/run/link")).unwrap();
        }
        if path.ends_with("tracked") {
            fs::create_dir_all(p.dir.join(path)).unwrap();
            fs::write(p.dir.join(path).join("file"), "tracked").unwrap();
            git(&p.dir, &["add", "-f", path]);
        }
        p.commit(json!({"gate":["make --version"],"gate-evidence":path}));
        verdict(p.run(&["olympus-run", "--tier", "full"]), 3, "refused");
        p.verify(3, "refused");
    }
    assert!(!p.home.join("store").exists());
    assert!(!p.temp.path().join("outside").exists());
}

fn with_offline_audit() -> Project {
    let p = Project::new();
    let fake = p.home.join(".local/bin/composer");
    success(
        Command::new("rustc")
            .arg("--edition=2024")
            .arg(root().join("tests/native/tests/fixtures/gate_audit.rs"))
            .arg("-o")
            .arg(&fake)
            .output()
            .unwrap(),
    );
    p
}

#[test]
fn nested_gate_inherits_only_held_locks_and_cannot_reverse_the_order() {
    let p = with_offline_audit();
    p.commit(json!({}));
    fs::create_dir_all(p.dir.join(".claude/run")).unwrap();
    fs::write(p.dir.join(".claude/run/check-lock"), "").unwrap();
    let run = |cmd| {
        p.run(&[
            "olympus-run",
            "--exclusive",
            "--resource",
            "test-services",
            "--command",
            cmd,
        ])
    };
    verdict(run("composer audit"), 0, "passed");
    assert_eq!(
        fs::read_to_string(p.dir.join(".claude/run/calls")).unwrap(),
        "a"
    );
    verdict(run("make --version"), 0, "passed");
}

#[test]
fn a_lockfile_keeps_the_fresh_audit_even_when_the_list_is_empty() {
    let p = with_offline_audit();
    fs::write(p.dir.join("composer.lock"), "{}").unwrap();
    git(&p.dir, &["add", "composer.lock"]);
    for (index, manifest) in [
        json!({"gate":["make --version"],"pr-gate":["make --version"]}),
        json!({"gate":["make --version"],"pr-gate":["make --version"],"gate-fresh":[]}),
    ]
    .into_iter()
    .enumerate()
    {
        p.commit(manifest);
        assert_eq!(
            p.full()["fresh"],
            json!([{"command":"composer audit","exit_code":0}])
        );
        p.verify(0, "valid");
        fs::write(p.dir.join(".claude/run/fail"), "").unwrap();
        assert_eq!(p.verify(11, "failed")["fresh_exit_code"], 11);
        fs::remove_file(p.dir.join(".claude/run/fail")).unwrap();
        assert_eq!(
            fs::read_to_string(p.dir.join(".claude/run/calls")).unwrap(),
            "a".repeat(3 * (index + 1))
        );
    }
}
