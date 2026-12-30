use super::*;
use std::cell::OnceCell;

struct Project(tempfile::TempDir, OnceCell<tempfile::TempDir>);
impl Project {
    fn new() -> Self {
        let temp = tempfile::tempdir().unwrap();
        let dir = temp.path();
        git(dir, &["init", "-q"]);
        fs::write(dir.join(".gitignore"), ".claude/run/\n.codex/run/\n").unwrap();
        fs::write(dir.join("composer.json"), "{}").unwrap();
        Self(temp, OnceCell::new())
    }
    fn tool(&self) -> Command {
        let mut cmd = Command::new(bin("ai-team"));
        cmd.current_dir(self.0.path())
            .env_remove("AI_AGENT_MEMORY_RUN")
            .env("FIXTURE_TEAM", bin("ai-team"))
            .env("FIXTURE_PACKAGE", root());
        cmd
    }
    fn store(&self, args: &[&str]) -> Value {
        json(&success(
            self.tool()
                .arg("olympus-cli")
                .arg(root())
                .arg("memory")
                .args(args)
                .args(["--run-dir", ".claude/run"])
                .output()
                .unwrap(),
        ))
    }
    fn seed(&self, role: &str) {
        let dir = self.0.path().join(".claude/run");
        fs::create_dir_all(&dir).unwrap();
        let data = json!({"added":"2026-11-11","evidence":"PR #9, tests/PathTest.php","lesson":"A joined path escaped the project","paths":["src/PathJoin.php"],"role":role,"rule":"Resolve the path and compare its prefix.","slug":"unsafe-path-join","source":"https://example.test/pull/9","trigger":"a path is joined from input"});
        fs::write(dir.join("entry.json"), data.to_string()).unwrap();
        assert_eq!(
            self.store(&["add", "--entry", ".claude/run/entry.json"])["added"],
            "unsafe-path-join"
        );
    }
    fn read(&self, action: &str, opts: &[&str], extra: &[&str], code: i32) -> String {
        let tools = self.1.get_or_init(|| {
            let tmp = tempfile::tempdir().unwrap();
            success(
                Command::new("rustc")
                    .arg("--edition=2024")
                    .arg(root().join("tests/native/tests/fixtures/memory_cli.rs"))
                    .arg("-o")
                    .arg(tmp.path().join("memory"))
                    .output()
                    .unwrap(),
            );
            tmp
        });
        let mut cmd = self.tool();
        cmd.arg("memory-read")
            .arg(root().join("commands/_shared"))
            .arg(action)
            .args(opts)
            .args(extra);
        if !opts.contains(&"--brief") {
            cmd.args(["--brief", ".claude/run/t.md"]);
        }
        if action != "report" && !extra.contains(&"--binary") {
            cmd.arg("--binary").arg(tools.path().join("memory"));
        }
        let out = cmd.output().unwrap();
        assert_eq!(out.status.code(), Some(code), "{out:?}");
        String::from_utf8(out.stdout).unwrap().trim_end().to_owned()
    }
    fn offers(&self) -> u64 {
        let result = self.store(&["stats"]);
        assert_eq!(result["items"][0]["slug"], "unsafe-path-join");
        result["items"][0]["offered"].as_u64().unwrap()
    }
}

#[test]
fn prevention_only_offers_a_delivered_role_and_path_match() {
    let p = Project::new();
    p.seed("donatello");
    let path = "src/PathJoin.php";
    let initial = ["--phase", "implementation", "--role", "donatello"];
    let reviewer = ["--phase", "review", "--role", "leonardo"];
    for (opts, requested) in [(&initial, "src/Other.php"), (&reviewer, path)] {
        let read = p.read("read", opts, &["--path", requested], 0);
        assert_eq!(json(read.as_bytes())["status"], "none", "{read}");
        assert!(!read.contains("unsafe-path-join"), "{read}");
        assert_eq!(p.offers(), 0);
    }
    let read = p.read("read", &initial, &["--path", path], 0);
    assert!(read.contains("unsafe-path-join"), "{read}");
    assert_eq!(p.offers(), 0);
    p.read("offer", &initial, &[], 0);
    assert_eq!(p.offers(), 1);
}

#[test]
fn advisory_search_failures_are_reported_but_do_not_block_dispatch() {
    let p = Project::new();
    p.seed("donatello");
    for (key, extra, status) in [
        ("r1", vec![], "no-terms"),
        (
            "r2",
            vec!["--path", "src/PathJoin.php", "--binary", "missing-binary"],
            "unavailable",
        ),
    ] {
        let opts = ["--phase", "critical", "--role", "donatello", "--key", key];
        p.read("require", &opts, &[], 3);
        let result = p.read("read", &opts, &extra, 0);
        assert_eq!(json(result.as_bytes())["status"], status, "{result}");
        p.read("require", &opts, &[], 0);
    }
    let report = p.read("report", &[], &[], 0);
    assert_eq!(report.lines().count(), 2, "{report}");
    assert!(
        report.contains("critical/r1 donatello: no-terms"),
        "{report}"
    );
    assert!(
        report.contains("critical/r2 donatello: unavailable"),
        "{report}"
    );
    assert_eq!(p.offers(), 0);
}

#[test]
fn a_dispatch_needs_its_read_record_and_receives_the_packed_lesson() {
    let p = Project::new();
    p.seed("donatello");
    let opts = ["--phase", "implementation", "--role", "donatello"];
    p.read("require", &opts, &[], 3);
    let read = p.read("read", &opts, &["--path", "src/PathJoin.php"], 0);
    assert!(
        read.contains("\"status\":\"matched\"")
            && read.contains("\"slugs\":[\"unsafe-path-join\"]"),
        "{read}"
    );
    p.read("require", &opts, &[], 0);
    p.read("offer", &opts, &[], 0);
    assert_eq!(p.offers(), 1);
    let dir = p.0.path().join(".claude/run");
    let slice =
        fs::read_to_string(dir.join("t.memory-read-donatello-implementation-initial.md")).unwrap();
    assert!(slice.contains("## Project memory — donatello\nKnown pitfalls to check:\n"));
    assert!(slice.contains("Source slugs: unsafe-path-join"));
    for entry in fs::read_dir(dir).unwrap() {
        let name = entry.unwrap().file_name();
        for suffix in [".request.json", ".candidates.json", ".package.json"] {
            assert!(!name.to_string_lossy().ends_with(suffix));
        }
    }
}

#[test]
fn an_empty_codex_search_is_recorded_only_in_codex() {
    let p = Project::new();
    let opts = [
        "--phase",
        "review",
        "--role",
        "leonardo",
        "--brief",
        ".codex/run/t.md",
    ];
    let result = p.read("read", &opts, &["--path", "src/Other.php"], 0);
    assert!(result.contains("\"status\":\"none\""), "{result}");
    p.read("require", &opts, &[], 0);
    assert!(p.0.path().join(".codex/run/t.memory-reads").is_file());
    assert!(!p.0.path().join(".claude/run/t.memory-reads").exists());
}

#[test]
fn delivered_lesson_survives_failed_statistics_and_late_searches_are_never_offered() {
    for (phase, key, role, dispatch) in [
        ("critical", "r1", "donatello", ""),
        ("critical", "r2", "donatello", "donatello:fix|abc|2"),
        ("review", "round1", "leonardo", "leonardo:collect|abc|1"),
    ] {
        let p = Project::new();
        p.seed(role);
        if !dispatch.is_empty() {
            fs::write(
                p.0.path().join(".claude/run/t.dispatches"),
                format!("{dispatch}|dispatched|2026-12-18T10:00:00Z\n"),
            )
            .unwrap();
        }
        let opts = ["--phase", phase, "--key", key, "--role", role];
        let read = p.read("read", &opts, &["--path", "src/PathJoin.php"], 0);
        assert!(read.contains("\"status\":\"matched\""), "{read}");
        let result = if dispatch.is_empty() {
            p.read("offer", &opts, &["--binary", "missing-binary"], 0);
            "offered unsafe-path-join (offer statistics not recorded)"
        } else {
            assert!(read.contains("\"late\":true"));
            p.read("offer", &opts, &[], 0);
            "matched unsafe-path-join, not offered; late: searched after its dispatch"
        };
        assert_eq!(p.offers(), 0);
        assert_eq!(
            p.read("report", &[], &[], 0),
            format!("{phase}/{key} {role}: matched; paths 1 (src/PathJoin.php); {result}")
        );
    }
}

#[test]
fn only_a_fix_dispatched_by_the_current_run_owes_a_search() {
    let p = Project::new();
    let dir = p.0.path().join(".claude/run");
    fs::create_dir_all(&dir).unwrap();
    let head = "1".repeat(40);
    let earlier = "2".repeat(40);
    let state = json!({"iteration":2,"revision":earlier,"findings":[{"finding_id":"r-a","severity":"critical","status":"confirmed"},{"finding_id":"r-b","severity":"medium","status":"new"}]});
    fs::write(dir.join("state.json"), state.to_string()).unwrap();
    let verify = || {
        p.tool()
            .arg("review-evidence")
            .arg(root().join("commands/_shared"))
            .args([
                "verify-heads",
                &head,
                &head,
                &head,
                "skip",
                "",
                ".claude/run/t.md",
                ".claude/run/state.json",
            ])
            .output()
            .unwrap()
    };
    assert_eq!(
        String::from_utf8(success(verify())).unwrap().trim(),
        format!("verified-head={head}")
    );
    fs::write(
        dir.join("t.dispatches"),
        format!("donatello:fix|{earlier}|2|dispatched|2026-12-18T10:00:00Z\n"),
    )
    .unwrap();
    let out = verify();
    assert_eq!(out.status.code(), Some(3), "{out:?}");
    let msg = String::from_utf8([out.stdout, out.stderr].concat()).unwrap();
    assert!(msg.trim_end().ends_with("blocked=no code-review memory search is recorded for the fix of the Critical findings of round 2"),"{msg}");
}
