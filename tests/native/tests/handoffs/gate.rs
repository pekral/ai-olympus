use super::common::{bin, git, json, root, success};
use serde_json::{Value, json};
use sha2::{Digest, Sha256};
use std::{
    fs,
    os::unix::fs::{PermissionsExt, symlink},
    path::PathBuf,
    process::{Command, Output},
};

#[test]
fn batch_validation_rejects_a_substitution_before_locking() {
    let p = Project::new();
    p.commit(json!({}));
    let head = git(&p.dir, &["rev-parse", "HEAD"]);
    let manifest =
        json!({"head_sha":head.trim(), "tests":["vendor/bin/pest --filter=$(touch marker)"]});
    fs::create_dir_all(p.dir.join("vendor/bin")).unwrap();
    symlink("/usr/bin/true", p.dir.join("vendor/bin/pest")).unwrap();
    fs::write(p.dir.join("manifest.json"), manifest.to_string()).unwrap();
    let out = p.run(&[
        "olympus-validation",
        "--manifest",
        "manifest.json",
        "--exclusive",
    ]);
    assert_eq!(out.status.code(), Some(3), "{out:?}");
    let result = json(&out.stdout);
    assert_eq!(result["status"], "invalid");
    assert_eq!(result["escalate"], true);
    assert!(!p.dir.join("marker").exists());
    assert!(!p.temp.path().join("locks").exists());
}

#[test]
fn batch_planner_explains_sibling_and_gate_contention() {
    let router = std::env::home_dir()
        .unwrap()
        .join(".local/share/ai-olympus/bin/ai-agent-router");
    let step = |kind: &str, paths: &str, live: &str| {
        let evidence = format!(
            "step|gh-1|{kind}|.claude/worktrees/agent-batch-gh-1-krang|feat/a||{paths}\n{live}"
        );
        let bytes = success(super::common::invoke(
            Command::new(&router).args(["parallel", "--step"]),
            evidence.as_bytes(),
        ));
        String::from_utf8(bytes).unwrap().trim().replace('\n', " ")
    };
    let other = "live|gh-2|write|.claude/worktrees/agent-batch-gh-2-krang|feat/b|src/A.php\n";
    assert_eq!(
        step("write", "src/A.php", other),
        "step=gh-1 decision=wait blocker=gh-2 reason=files-overlap:gh-2:src/A.php"
    );
    assert_eq!(
        step("write", "src/A.php", ""),
        "step=gh-1 decision=parallel"
    );
    let busy = "live|gh-2|heavy|.claude/worktrees/agent-batch-gh-2-krang|feat/b|\nlive|gate-lock|heavy|unknown||\n";
    assert_eq!(
        step("heavy", "", busy),
        "step=gh-1 decision=wait lock=gate blocker=gh-2 reason=heavy-job:gh-2"
    );
    assert_eq!(
        step("heavy", "", ""),
        "step=gh-1 decision=parallel lock=gate"
    );
}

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

#[test]
fn the_olympus_manifest_defers_rust_checks_until_review_converges() {
    let manifest = json(&fs::read(root().join("composer.json")).unwrap());
    let config = &manifest["extra"]["ai-olympus"];
    assert_eq!(config["pr-gate"], json!(["make rust-fmt"]));
    assert_eq!(config["fast-checks"], json!(["make rust-check"]));
    let docs = fs::read_to_string(root().join("docs/installation.md")).unwrap();
    assert!(docs.contains("| `fast-checks` | `~/.local/share/ai-olympus/bin/ai-quality-gate olympus-fast-checks`, the implementer once at convergence;"));
    assert!(
        fs::read_to_string(root().join("CHANGELOG.md"))
            .unwrap()
            .contains("(#605)")
    );
    for file in ["AGENTS.md", "CLAUDE.md", "docs/installation.md"] {
        let text = fs::read_to_string(root().join(file)).unwrap();
        if file != "docs/installation.md" {
            assert!(text.contains("The project's `fast-checks` run once, on the head the code review converged on, through `~/.local/share/ai-olympus/bin/ai-quality-gate olympus-fast-checks`, never before a push of the review loop"),"{file}");
        }
        for sentence in text.split(['.', '\n']) {
            let lower = sentence
                .to_ascii_lowercase()
                .replace("never before a push of the review loop", "");
            for label in ["fast check", "fast-check", "the checks"] {
                for (start, matched) in lower.match_indices(label) {
                    let suffix = &lower[start + matched.len()..];
                    for timing in ["before each push", "before every push", "before a push"] {
                        assert!(
                            suffix
                                .find(timing)
                                .is_none_or(|i| suffix[..i].chars().count() > 80),
                            "{file}: {sentence}"
                        );
                    }
                }
            }
        }
    }
}

#[test]
fn fast_checks_refuse_bad_refs_and_pass_each_selected_path_as_one_argument() {
    let p = Project::new();
    let fake = p.home.join(".local/bin/make");
    success(
        Command::new("rustc")
            .arg("--edition=2024")
            .arg(root().join("tests/native/tests/fixtures/fast_paths.rs"))
            .arg("-o")
            .arg(&fake)
            .output()
            .unwrap(),
    );
    p.commit(json!({"fast-checks":[{"command":"make lint","files":"[.]rs$"}]}));
    let run = |base: &str| p.run(&["olympus-fast-checks", "--base", base]);
    let base = git(&p.dir, &["rev-parse", "HEAD"]);
    verdict(run("--help"), 1, "refused");
    verdict(run("missing-ref"), 1, "refused");
    verdict(run(&base), 0, "skipped");
    for name in ["-a.rs", "space name.rs", "example.md"] {
        fs::write(p.dir.join(name), "test").unwrap();
    }
    symlink("space name.rs", p.dir.join("link.rs")).unwrap();
    fs::write(p.dir.join("composer.json"), "{}").unwrap();
    git(&p.dir, &["add", "."]);
    git(&p.dir, &["commit", "-qm", "branch files"]);
    let report = verdict(run(&base), 0, "passed");
    assert_eq!(report["checks"][0]["files"], 2);
    assert_eq!(report["log"], "");
    assert_eq!(
        fs::read_to_string(p.dir.join(".claude/run/selected")).unwrap(),
        "matched"
    );
    fs::write(p.dir.join("space name.rs"), "dirty").unwrap();
    verdict(run(&base), 7, "unclean");
}

#[test]
fn observing_a_candidate_does_not_opt_the_project_into_a_fast_merge() {
    verify_candidate(json!({}), "no", true);
}

#[test]
fn low_risk_merge_requires_both_manifest_settings_and_verified_coverage() {
    verify_candidate(json!({"merge":{"low-risk-path":true}}), "no", false);
    verify_candidate(
        json!({"risk":{"critical-paths":["private/**"]}}),
        "no",
        false,
    );
    verify_candidate(
        json!({"merge":{"low-risk-path":true},"risk":{"critical-paths":["private/**"]}}),
        "yes",
        false,
    );
}

fn verify_candidate(manifest: Value, expected: &str, observe_outcome: bool) {
    let p = Project::new();
    p.commit(manifest);
    let repo = &p.dir;
    let base = git(repo, &["rev-parse", "HEAD"]);
    fs::create_dir(repo.join("src")).unwrap();
    fs::write(repo.join("src/label.rs"), "const LABEL: &str = \"demo\";\n").unwrap();
    fs::create_dir(repo.join("tests")).unwrap();
    fs::write(
        repo.join("tests/label.rs"),
        r#"include!("../src/label.rs");
#[test] fn default_label() { assert_eq!(LABEL, "demo"); }
"#,
    )
    .unwrap();
    git(repo, &["add", "src", "tests"]);
    git(repo, &["commit", "-qm", "label"]);
    let head = git(repo, &["rev-parse", "HEAD"]);
    let tools = p.gate.parent().unwrap();
    let diff = git(
        repo,
        &[
            "diff",
            "--no-color",
            "--no-ext-diff",
            "--no-textconv",
            "--text",
            "--submodule=short",
            "--ignore-submodules=none",
            &format!("{base}...{head}"),
        ],
    ) + "\n";
    let classify = |coverage: &str| {
        String::from_utf8(success(super::common::invoke(
            Command::new(tools.join("ai-agent-router"))
                .current_dir(repo)
                .args([
                    "olympus-risk",
                    "--merge-risk",
                    "--base",
                    &base,
                    "--head",
                    &head,
                    "--ignore-assignment",
                    "--diff",
                    "-",
                    "--coverage",
                    coverage,
                    "--gate",
                    "green",
                ]),
            diff.as_bytes(),
        )))
        .unwrap()
    };
    let before = classify("ok");
    assert!(
        before
            .lines()
            .any(|line| line == format!("low-risk-merge={expected}")),
        "{before}"
    );
    let gap = classify("gap");
    assert!(gap.lines().any(|line| line == "low-risk-merge=no"), "{gap}");
    if !observe_outcome {
        return;
    }
    let candidate = before
        .lines()
        .find_map(|s| s.strip_prefix("low-risk-observation="))
        .unwrap();
    assert_eq!(candidate, "eligible", "{before}");
    let observe = |op: &str, args: &[&str]| {
        json(&success(
            Command::new(tools.join("ai-agent-metrics"))
                .current_dir(repo)
                .args(["observe-merge", op, "--state-dir"])
                .arg(p.temp.path().join("observations"))
                .args(args)
                .output()
                .unwrap(),
        ))
    };
    let record = |args: &[&str]| {
        let mut flags = vec![
            "--repository",
            "demo/app",
            "--pr",
            "7",
            "--head",
            &head,
            "--base",
            &base,
        ];
        flags.extend_from_slice(args);
        assert_eq!(observe("record", &flags)["recorded"], true);
    };
    record(&["--candidate", candidate]);
    let pending = observe("summary", &[]);
    assert_eq!(
        pending,
        json!({"records":1,"candidates":1,"misses":0,"pending":1,"unknown":0})
    );
    // An outcome observed against a different base cannot close this candidate.
    let other_base = git(
        repo,
        &["commit-tree", "HEAD^{tree}", "-m", "alternate base"],
    );
    let wrong = observe(
        "record",
        &[
            "--repository",
            "demo/app",
            "--pr",
            "7",
            "--head",
            &head,
            "--base",
            &other_base,
            "--outcome",
            "review-blocked",
            "--if-present",
        ],
    );
    assert_eq!(wrong["recorded"], false);
    assert_eq!(observe("summary", &[]), pending);
    record(&["--outcome", "review-blocked", "--if-present"]);
    assert_eq!(
        observe("summary", &[]),
        json!({"records":1,"candidates":1,"misses":1,"pending":0,"unknown":0})
    );
    assert_eq!(classify("ok"), before);
}

#[test]
fn router_report_refreshes_visible_pr_risk() {
    let dir = tempfile::tempdir().unwrap();
    let router = std::env::home_dir()
        .unwrap()
        .join(".local/share/ai-olympus/bin/ai-agent-router");
    let report = success(super::common::invoke(
        Command::new(router).current_dir(dir.path()).args(["olympus-risk", "--merge-risk", "--diff", "-"]),
        b"diff --git a/config/example.php b/config/example.php\n--- a/config/example.php\n+++ b/config/example.php\n@@ -1 +1 @@\n-old\n+new\n",
    ));
    let risk = dir.path().join("risk");
    let body = dir.path().join("body");
    fs::write(&risk, report).unwrap();
    let tail = "\n\n## Summary\nPreserve this line.\n";
    let original = format!(
        "## Merge risk 🔴 high\n\n**Door:** two-way no rollback signal\n**Blast radius:** STANDARD (old){tail}"
    );
    fs::write(&body, &original).unwrap();
    let refreshed = String::from_utf8(success(
        Command::new(bin("ai-review-engine"))
            .arg("pr-body")
            .arg(root().join("skills"))
            .arg("--file")
            .arg(&body)
            .arg("--refresh-risk")
            .arg(&risk)
            .output()
            .unwrap(),
    ))
    .unwrap();
    assert!(refreshed.starts_with("## Merge risk 🟡 medium\n\n**Door:** one-way config-infrastructure (config/example.php)\n**Blast radius:** CRITICAL (shared-core-architecture, "), "{refreshed}");
    assert!(refreshed.ends_with(tail));
    assert_eq!(fs::read_to_string(body).unwrap(), original);
}
