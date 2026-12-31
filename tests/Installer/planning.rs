//! Exercise the installed policy and router together from an isolated Git checkout.
use std::{
    fs,
    io::Write,
    path::PathBuf,
    process::{Command, Stdio},
};

struct Project(PathBuf);
impl Drop for Project {
    fn drop(&mut self) {
        fs::remove_dir_all(&self.0).unwrap();
    }
}

impl Project {
    fn git(&self, args: &[&str]) {
        let output = Command::new("git")
            .current_dir(&self.0)
            .args([
                "-c",
                "user.name=Fixture",
                "-c",
                "user.email=test@example.invalid",
                "-c",
                "core.hooksPath=/dev/null",
            ])
            .args(args)
            .output()
            .unwrap();
        assert!(output.status.success(), "{:?}", output.stderr);
    }
    fn plan(&self, args: &[&str], input: &str, code: i32) -> String {
        let mut child = Command::new(
            std::env::home_dir()
                .unwrap()
                .join(".local/share/ai-olympus/bin/ai-agent-router"),
        )
        .current_dir(&self.0)
        .arg("parallel")
        .args(args)
        .stdin(Stdio::piped())
        .stdout(Stdio::piped())
        .spawn()
        .unwrap();
        child
            .stdin
            .take()
            .unwrap()
            .write_all(input.as_bytes())
            .unwrap();
        let result = child.wait_with_output().unwrap();
        assert_eq!(result.status.code(), Some(code));
        String::from_utf8(result.stdout).unwrap()
    }
}

#[test]
fn the_default_branch_controls_parallelism() {
    let root = std::env::temp_dir().join(format!("olympus-planning-{}", std::process::id()));
    fs::create_dir(&root).unwrap();
    let p = Project(root);
    p.git(&["init", "-q"]);
    let manifest = p.0.join("composer.json");
    let units = "a|FAST||a\nb|STANDARD||b\nc|FAST||c\n";
    for limit in [1, 3] {
        let config = r#"{"extra":{"ai-olympus":{"parallel":{"max-units":LIMIT}}}}"#;
        fs::write(&manifest, config.replace("LIMIT", &limit.to_string())).unwrap();
        p.git(&["add", "composer.json"]);
        p.git(&["commit", "-qm", "fixture"]);
        p.git(&["update-ref", "refs/remotes/origin/stable", "HEAD"]);
        p.git(&[
            "symbolic-ref",
            "refs/remotes/origin/HEAD",
            "refs/remotes/origin/stable",
        ]);
        fs::write(&manifest, config.replace("LIMIT", "2")).unwrap();
        let plan = p.plan(&[], units, 0);
        assert!(plan.starts_with(&format!("max_concurrent={limit}\n")));
        assert!(plan.contains(if limit == 1 {
            "batches=3\n"
        } else {
            "batch.1=a,b,c\n"
        }));
    }
    let conflict = p.plan(&[], "a|FAST||dir\nb|STANDARD||dir/b", 0);
    assert!(conflict.contains("reason.b=files-overlap:a:dir/b\n"));
    assert!(p.plan(&[], "a|FAST|b|a\nb|FAST||b", 1).is_empty());
    assert_eq!(
        p.plan(
            &["--step"],
            "step|a|heavy|tree-a|||\nlive|b|heavy|tree-b||",
            0
        ),
        "step=a\ndecision=wait\nlock=gate\nblocker=b\nreason=heavy-job:b\n"
    );
}

#[test]
fn preparation_reads_configured_labels_only_from_the_default_branch() {
    let root = std::env::temp_dir().join(format!("olympus-labels-{}", std::process::id()));
    fs::create_dir(&root).unwrap();
    let p = Project(root);
    p.git(&["init", "-q"]);
    let manifest = p.0.join("composer.json");
    let config = r#"{"extra":{"ai-olympus":{"bug":{"labels":["defect report"]}}}}"#;
    fs::write(&manifest, config).unwrap();
    p.git(&["add", "composer.json"]);
    p.git(&["commit", "-qm", "fixture"]);
    p.git(&["update-ref", "refs/remotes/origin/stable", "HEAD"]);
    p.git(&[
        "symbolic-ref",
        "refs/remotes/origin/HEAD",
        "refs/remotes/origin/stable",
    ]);
    fs::write(&manifest, config.replace("defect report", "changed")).unwrap();
    for (labels, expected) in [
        ("Defect Report", "bug"),
        ("changed", "standard"),
        ("bug", "standard"),
    ] {
        fs::write(
            p.0.join("issue.json"),
            r#"{"kind":"issue","labels":["LABEL"],"issueTypeComplete":true}"#
                .replace("LABEL", labels),
        )
        .unwrap();
        let result = Command::new(std::env::home_dir().unwrap().join(".local/bin/ai-team"))
            .current_dir(&p.0)
            .args(["prepare-source", "github", "issue.json"])
            .output()
            .unwrap();
        assert!(
            result.status.success(),
            "{}",
            String::from_utf8_lossy(&result.stderr)
        );
        assert!(
            String::from_utf8(result.stdout)
                .unwrap()
                .contains(&format!(r#""path":"{expected}""#))
        );
    }
}

#[test]
fn trusted_switches_apply_in_a_bare_repository() {
    let root = std::env::temp_dir().join(format!("olympus-switch-{}", std::process::id()));
    fs::create_dir(&root).unwrap();
    let p = Project(root);
    p.git(&["init", "-q"]);
    fs::write(
        p.0.join("composer.json"),
        r#"{"extra":{"ai-olympus":{"helper-agents":false,"interactive-testing":true}}}"#,
    )
    .unwrap();
    p.git(&["add", "composer.json"]);
    p.git(&["commit", "-qm", "fixture"]);
    p.git(&["update-ref", "refs/remotes/origin/stable", "HEAD"]);
    p.git(&[
        "symbolic-ref",
        "refs/remotes/origin/HEAD",
        "refs/remotes/origin/stable",
    ]);
    p.git(&["config", "core.bare", "true"]);
    let policy = std::env::home_dir()
        .unwrap()
        .join(".local/bin/ai-agent-policy");
    for (name, expected) in [
        ("helper-agents", "forbidden"),
        ("interactive-testing", "on"),
    ] {
        let out = Command::new(&policy)
            .current_dir(p.0.join(".git"))
            .args(["manifest", "--switch", name])
            .output()
            .unwrap();
        assert!(out.status.success());
        assert_eq!(
            String::from_utf8(out.stdout).unwrap(),
            format!("{name}={expected}\nsource=manifest\n")
        );
    }
}

#[test]
fn security_delivery_is_bound_to_the_revision() {
    let engine = std::env::home_dir()
        .unwrap()
        .join(".local/bin/ai-review-engine");
    for (revision, code) in [("a".repeat(40), 0), ("b".repeat(40), 3), ("a".repeat(8), 3)] {
        let mut child = Command::new(&engine)
            .arg("security-delivery")
            .stdin(Stdio::piped())
            .stdout(Stdio::piped())
            .spawn()
            .unwrap();
        let data=r#"{"summary":"security: owned by leonardo","head_sha":"HEAD","delivered_sha":"REVIEW"}"#.replace("HEAD",&"a".repeat(40)).replace("REVIEW",&revision);
        child
            .stdin
            .take()
            .unwrap()
            .write_all(data.as_bytes())
            .unwrap();
        let result = child.wait_with_output().unwrap();
        assert_eq!(result.status.code(), Some(code));
        assert!(result.stdout.is_empty());
    }
}

#[test]
fn junit_rows_are_atomic_and_safe_to_split() {
    let root = std::env::temp_dir().join(format!("olympus-junit-{}", std::process::id()));
    fs::create_dir(&root).unwrap();
    let p = Project(root);
    let read = |xml: &str| {
        let path = p.0.join("report.xml");
        fs::write(&path, xml).unwrap();
        Command::new(
            std::env::home_dir()
                .unwrap()
                .join(".local/bin/ai-test-checks"),
        )
        .args(["junit", "--root", "/project"])
        .arg(path)
        .output()
        .unwrap()
    };
    let report = read(
        r#"<testsuite><testcase file="/project/test.rs::sum" name="add&#9;two"><failure message="mismatch">expected 3</failure></testcase></testsuite>"#,
    );
    assert!(report.status.success());
    assert_eq!(
        report.stdout,
        b"failed\ttest.rs\tadd two\tmismatch | expected 3\n"
    );
    for xml in ["<testsuite><testcase/>", "<!DOCTYPE test><testcase/>"] {
        let result = read(xml);
        assert_eq!(result.status.code(), Some(2));
        assert!(result.stdout.is_empty());
    }
}

#[test]
fn a_manual_note_survives_a_review_update() {
    let dir = Project(std::env::temp_dir().join(format!("notes-{}", std::process::id())));
    fs::create_dir(&dir.0).unwrap();
    let run = |args: &[&str]| {
        let out = Command::new(std::env::home_dir().unwrap().join(".local/bin/ai-team"))
            .current_dir(&dir.0)
            .args(args)
            .output()
            .unwrap();
        assert!(out.status.success(), "{:?}", out.stderr);
        String::from_utf8(out.stdout).unwrap()
    };
    fs::write(dir.0.join("draft"), "abc").unwrap();
    let first = run(&["carry-lines", "markdown", "cr-comment", "draft"]);
    assert!(first.contains("<!-- cr-comment:lines=ba7816bf -->"));
    fs::write(dir.0.join("previous"), format!("{first}\nManual note.")).unwrap();
    fs::write(dir.0.join("draft"), "Updated").unwrap();
    let next = run(&["carry-lines", "markdown", "cr-comment", "draft", "previous"]);
    assert!(next.starts_with("Updated\n\nManual note."));
    fs::write(dir.0.join("next"), next).unwrap();
    assert_eq!(
        run(&["operator-lines", "markdown", "previous", "draft"]),
        "Manual note.\n"
    );
    assert_eq!(run(&["operator-lines", "markdown", "previous", "next"]), "");
}

#[test]
fn visible_review_text_checks_command_names_against_project_paths() {
    let dir = Project(std::env::temp_dir().join(format!("visible-{}", std::process::id())));
    fs::create_dir(&dir.0).unwrap();
    let text = dir.0.join("text");
    let paths = dir.0.join("paths");
    let skills = dir.0.join("skills");
    let commands = dir.0.join("commands");
    fs::create_dir_all(skills.join("demo/scripts")).unwrap();
    fs::create_dir_all(commands.join("_shared")).unwrap();
    fs::create_dir_all(skills.join("_shared")).unwrap();
    fs::write(skills.join("demo/scripts/example-helper.sh"), "").unwrap();
    fs::write(&text, "Run example-helper&#46;sh").unwrap();
    for (files, expected) in [("", 3), ("bin/example-helper.sh\n", 0)] {
        fs::write(&paths, files).unwrap();
        let out = Command::new(
            std::env::home_dir()
                .unwrap()
                .join(".local/bin/ai-review-engine"),
        )
        .args([
            "visible-text",
            "--skills-root",
            skills.to_str().unwrap(),
            "--commands-root",
            commands.to_str().unwrap(),
            "--text",
        ])
        .arg(&text)
        .arg("--repo-paths")
        .arg(&paths)
        .output()
        .unwrap();
        assert_eq!(out.status.code(), Some(expected), "{:?}", out.stderr);
        assert_eq!(
            String::from_utf8(out.stdout)
                .unwrap()
                .contains("example-helper.sh"),
            expected == 3
        );
    }
}

#[test]
fn diagnostic_json_has_a_single_native_encoder() {
    let mut child = Command::new(std::env::home_dir().unwrap().join(".local/bin/ai-team"))
        .arg("json-string")
        .stdin(Stdio::piped())
        .stdout(Stdio::piped())
        .spawn()
        .unwrap();
    child
        .stdin
        .take()
        .unwrap()
        .write_all(b"a\xffb\n\"c\\\t\r")
        .unwrap();
    let result = child.wait_with_output().unwrap();
    assert!(result.status.success());
    assert_eq!(result.stdout, b"a\xffb\\\"c\\\\\\t");
}

#[test]
fn the_approved_marked_png_survives_sanitization_byte_for_byte() {
    let dir = Project(std::env::temp_dir().join(format!("capture-{}", std::process::id())));
    fs::create_dir(&dir.0).unwrap();
    let bin = std::env::home_dir().unwrap().join(".local/bin");
    // Solid white 160 x 90 RGB fixture.
    let white: &[u8] = &[
        137, 80, 78, 71, 13, 10, 26, 10, 0, 0, 0, 13, 73, 72, 68, 82, 0, 0, 0, 160, 0, 0, 0, 90, 8,
        2, 0, 0, 0, 176, 164, 202, 5, 0, 0, 0, 159, 73, 68, 65, 84, 120, 218, 237, 209, 1, 13, 0,
        0, 8, 195, 48, 66, 240, 111, 249, 248, 128, 78, 194, 58, 73, 74, 119, 107, 11, 0, 11, 176,
        0, 11, 176, 0, 11, 176, 0, 3, 22, 96, 1, 22, 96, 1, 22, 96, 1, 6, 44, 192, 2, 44, 192, 2,
        44, 192, 2, 44, 192, 128, 5, 88, 128, 5, 88, 128, 5, 88, 128, 1, 11, 176, 0, 11, 176, 0,
        11, 176, 0, 3, 22, 96, 1, 22, 96, 1, 22, 96, 1, 22, 96, 192, 2, 44, 192, 2, 44, 192, 2, 44,
        192, 128, 5, 88, 128, 5, 88, 128, 5, 88, 128, 1, 11, 176, 0, 11, 176, 0, 11, 176, 0, 11,
        48, 96, 1, 22, 96, 1, 22, 96, 1, 22, 96, 192, 2, 44, 192, 2, 44, 192, 2, 44, 192, 2, 12,
        88, 128, 5, 88, 128, 5, 88, 128, 5, 248, 87, 11, 133, 125, 3, 180, 125, 159, 6, 187, 0, 0,
        0, 0, 73, 69, 78, 68, 174, 66, 96, 130,
    ];
    fs::write(dir.0.join("page.png"), white).unwrap();
    let mark = Command::new(bin.join("ai-team"))
        .current_dir(&dir.0)
        .args([
            "mark-defect",
            "page.png",
            "marked.png",
            "120,4,20,10",
            "Chyba.",
        ])
        .output()
        .unwrap();
    assert!(
        mark.status.success(),
        "{}",
        String::from_utf8_lossy(&mark.stderr)
    );
    let marked = fs::read(dir.0.join("marked.png")).unwrap();
    assert_ne!(marked, white);
    let sanitize = |input: &str, output: &str| {
        Command::new(bin.join("ai-agent-policy"))
            .current_dir(&dir.0)
            .args(["sanitize-png", "-", output])
            .stdin(fs::File::open(dir.0.join(input)).unwrap())
            .output()
            .unwrap()
    };
    assert!(sanitize("marked.png", "safe.png").status.success());
    assert_eq!(fs::read(dir.0.join("safe.png")).unwrap(), marked);
    assert_eq!(sanitize("page.png", "safe.png").status.code(), Some(1));
    assert_eq!(fs::read(dir.0.join("safe.png")).unwrap(), marked);
    fs::write(dir.0.join("bad.png"), [white, b"trailing"].concat()).unwrap();
    assert_eq!(sanitize("bad.png", "refused.png").status.code(), Some(1));
    assert!(!dir.0.join("refused.png").exists());
}

#[test]
fn the_installed_command_tree_must_match_the_package() {
    let dir = Project(std::env::temp_dir().join(format!("current-{}", std::process::id())));
    fs::create_dir(&dir.0).unwrap();
    let package = dir.0.join("vendor/pekral/ai-olympus/commands/_shared");
    let installed = dir.0.join(".codex/commands/_shared");
    for path in [&package, &installed] {
        fs::create_dir_all(path).unwrap();
        fs::write(path.join("step.inc"), "v2").unwrap();
    }
    let run = || {
        Command::new(std::env::home_dir().unwrap().join(".local/bin/ai-team"))
            .current_dir(&installed)
            .args(["install-current", "--commands", ".."])
            .output()
            .unwrap()
    };
    let result = run();
    assert!(result.status.success());
    assert!(String::from_utf8_lossy(&result.stdout).contains("1 command files match"));
    fs::write(installed.join("step.inc"), "v1").unwrap();
    let stale = run();
    assert_eq!(stale.status.code(), Some(3));
    assert!(String::from_utf8_lossy(&stale.stderr).contains("composer olympus -- install --force"));
}

#[test]
fn commands_and_skills_use_the_same_distribution() {
    let bin = std::env::home_dir().unwrap().join(".local/bin/ai-team");
    let root = std::env::current_dir().unwrap().canonicalize().unwrap();
    let resolve = |args: &[&str]| Command::new(&bin).args(args).output().unwrap();
    let helper = resolve(&[
        "command-helper",
        "skills/code-review-github/SKILL.md",
        "skill-entry.inc",
    ]);
    assert!(helper.status.success());
    assert_eq!(
        String::from_utf8(helper.stdout).unwrap().trim(),
        root.join("commands/_shared/skill-entry.inc")
            .to_str()
            .unwrap()
    );
    let skills = resolve(&["skill-root", "commands/_shared/skill-entry.inc"]);
    assert!(skills.status.success());
    assert_eq!(
        String::from_utf8(skills.stdout).unwrap().trim(),
        root.join("skills").to_str().unwrap()
    );
    let refused = resolve(&[
        "command-helper",
        "skills/security-audit/SKILL.md",
        "../_shared/skill-entry.inc",
    ]);
    assert_eq!(refused.status.code(), Some(1));
    assert!(refused.stdout.is_empty());
}

#[test]
fn jira_description_preserves_structure_and_rejects_controls_before_conversion() {
    let run = |program: &str, args: &[&str], input: &[u8]| {
        let mut child = Command::new(program)
            .args(args)
            .stdin(Stdio::piped())
            .stdout(Stdio::piped())
            .stderr(Stdio::piped())
            .spawn()
            .unwrap();
        child.stdin.take().unwrap().write_all(input).unwrap();
        child.wait_with_output().unwrap()
    };
    let bin = std::env::home_dir().unwrap().join(".local/bin/ai-team");
    let team = bin.to_str().unwrap();
    let prepare = &["normalize-adf", "--prepare-wiki"];
    let rejected = run(team, prepare, b"x\x01");
    assert_eq!(rejected.status.code(), Some(5));
    assert!(rejected.stdout.is_empty());
    let wiki = run(
        team,
        prepare,
        "h2. Příliš\n\n*Důležité* [~accountid:abc123]".as_bytes(),
    );
    assert!(wiki.status.success());
    let adf = run(team, &["wiki-to-adf"], &wiki.stdout);
    assert!(adf.status.success());
    let shape = run(
        "jq",
        &[
            "-e",
            r#".type=="doc" and .content[0].attrs.level==2 and .content[0].content[0].text=="Příliš" and .content[1].content[0].marks[0].type=="strong" and .content[1].content[2].attrs.id=="abc123""#,
        ],
        &adf.stdout,
    );
    assert!(shape.status.success());
}

#[test]
fn jira_summary_keeps_the_opening_only_when_requested() {
    let bin = std::env::home_dir()
        .unwrap()
        .join(".local/bin/ai-review-engine");
    let adf = r#"{"type":"doc","version":1,"content":[{"type":"paragraph","content":[{"type":"text","text":"Úvod"}]},{"type":"expand","attrs":{"title":"✅ Nálezy z kontroly kódu"},"content":[]}]}"#;
    for keep in [false, true] {
        let mut command = Command::new(&bin);
        command.arg("jira-summary");
        if keep {
            command.arg("--keep-opening");
        }
        let mut child = command
            .stdin(Stdio::piped())
            .stdout(Stdio::piped())
            .spawn()
            .unwrap();
        child
            .stdin
            .take()
            .unwrap()
            .write_all(adf.as_bytes())
            .unwrap();
        let output = child.wait_with_output().unwrap();
        assert!(output.status.success());
        let body = String::from_utf8(output.stdout).unwrap();
        assert_eq!(body.contains("Úvod"), keep);
        assert!(body.contains("✅ Nálezy z kontroly kódu"));
    }
}

#[test]
fn review_state_guard_rejects_tracked_files_links_and_escaping_paths() {
    let root = std::env::temp_dir().join(format!("olympus-run-state-{}", std::process::id()));
    fs::create_dir(&root).unwrap();
    let project = Project(root);
    project.git(&["init", "-q"]);
    let bin = std::env::home_dir()
        .unwrap()
        .join(".local/bin/ai-agent-policy");
    let check = |path: &str, create: bool, problem: &str| {
        let mut cmd = Command::new(&bin);
        cmd.current_dir(&project.0).arg("state-path");
        if create {
            cmd.arg("--create");
        }
        let result = cmd.args(["--", path]).output().unwrap();
        assert_eq!(
            result.status.code(),
            Some(i32::from(!problem.is_empty())),
            "{result:?}"
        );
        if problem.is_empty() {
            assert!(result.stdout.is_empty());
        } else {
            assert!(
                String::from_utf8_lossy(&result.stdout).contains(problem),
                "{result:?}"
            );
        }
    };
    check(".codex/run/new/state", true, "");
    assert!(!project.0.join(".codex").exists());
    check(".codex/run/new/state", false, "directory does not exist");
    check(".codex/run/../state", true, "component");
    check("outside/state", true, "must live under");
    for base in [".claude/run", ".codex/run"] {
        fs::create_dir_all(project.0.join(base)).unwrap();
        check(&format!("{base}/state"), false, "");
    }
    fs::write(project.0.join(".claude/run/state"), "tracked").unwrap();
    project.git(&["add", "-f", ".claude/run/state"]);
    check(".claude/run/state", false, "tracked by git");
    #[cfg(unix)]
    {
        std::os::unix::fs::symlink("missing", project.0.join(".codex/run/link")).unwrap();
        check(".codex/run/link", true, "symbolic link");
    }
    let display = Command::new(bin)
        .args(["state-display", "--", &format!("a\nb{}", "x".repeat(200))])
        .output()
        .unwrap();
    assert!(display.status.success());
    assert_eq!(display.stdout, format!("ab{}", "x".repeat(158)).as_bytes());
}

#[test]
fn krang_refreshes_only_the_managed_brief_and_preserves_the_archive() {
    let root = std::env::temp_dir().join(format!("olympus-brief-{}", std::process::id()));
    fs::create_dir(&root).unwrap();
    let project = Project(root);
    let brief = project.0.join("task.md");
    let archive = project.0.join("task.archive.md");
    let state = project.0.join("state.json");
    let prefix = "# Assignment\nASSIGNMENT-724\n<!-- ai-olympus:current-state -->\n";
    fs::write(&brief, prefix).unwrap();
    let run = || {
        Command::new(std::env::home_dir().unwrap().join(".local/bin/ai-team"))
            .arg("brief-snapshot")
            .arg("--brief")
            .arg(&brief)
            .arg("--state")
            .arg(&state)
            .output()
            .unwrap()
    };
    let mut previous = 0;
    for i in 1..=2 {
        let bodies = (1..=i)
            .map(|round| format!("R{round}-BEBOP-BODY\nR{round}-LEONARDO-BODY\n"))
            .collect::<String>();
        fs::write(&archive, &bodies).unwrap();
        let data=r####"{"current_state":"head ROUND","open_findings":["F-ROUND"],"open_decisions":["D-1","D-2"],"decided_before_merge":["M-1"],"latest_verdicts":[{"role_mode":"bebop:cr","status":"clean","archive_heading":"### bebop — View done"},{"role_mode":"leonardo:cr","status":"open F-ROUND","archive_heading":"### leonardo — CR done"}]}"####.replace("ROUND",&i.to_string());
        fs::write(&state, data).unwrap();
        assert!(run().status.success());
        let snapshot = fs::read_to_string(&brief).unwrap();
        assert!(snapshot.starts_with(prefix));
        assert_eq!(snapshot.matches("ASSIGNMENT-724").count(), 1);
        assert!(snapshot.contains(&format!("head {i}")));
        assert!(snapshot.contains(&format!("open F-{i}")));
        assert!(snapshot.contains(
            "- role: `\"bebop:cr\"` | status: `\"clean\"` | archive: `\"### bebop — View done\"`"
        ));
        assert!(!snapshot.contains("BODY"));
        assert_eq!(fs::read_to_string(&archive).unwrap(), bodies);
        if i == 2 {
            assert!(!snapshot.contains("F-1"));
            assert!(snapshot.len() <= previous + 200);
        }
        previous = snapshot.len();
    }
    let before = fs::read(&brief).unwrap();
    fs::write(&state, "{}").unwrap();
    assert_eq!(run().status.code(), Some(2));
    assert_eq!(fs::read(&brief).unwrap(), before);
}

#[test]
fn task_scope_and_effort_share_criteria_and_the_loaded_classifier() {
    let root = std::env::temp_dir().join(format!("olympus-effort-{}", std::process::id()));
    fs::create_dir(&root).unwrap();
    let project = Project(root);
    let input = project.0.join("assignment.md");
    let bin = std::env::home_dir().unwrap().join(".local/bin/ai-team");
    let call = |action: &str, extra: &[&str]| {
        let output = Command::new(&bin)
            .args([action, "--assignment"])
            .arg(&input)
            .args(extra)
            .output()
            .unwrap();
        assert!(output.status.success(), "{output:?}");
        String::from_utf8(output.stdout).unwrap()
    };
    fs::write(&input,"# Pravidla\n- Úprava src/main.rs\n- Test src/main.rs\n~~~\n- src/hidden.rs\n~~~\n# Původní zadání\n- src/old.rs\n").unwrap();
    assert_eq!(
        call("count-assignment", &[]),
        "method=files-and-criteria\nfiles=1\ncriteria=2\ncriteria-source=sections\ncount=3\n"
    );
    let derived = call(
        "derive-effort",
        &["--origin", "skills/github-issue-triage/SKILL.md"],
    );
    assert!(derived.contains("tier-source=classify-risk\n"));
    assert!(derived.contains("count=3\n"));
    let headings = Command::new(&bin)
        .arg("assignment-headings")
        .output()
        .unwrap();
    assert!(headings.status.success());
    assert_eq!(
        String::from_utf8(headings.stdout).unwrap().trim(),
        "the rules|what the user must be able to do|pravidla|co musí uživatel umět"
    );
    assert!(
        derived
            .lines()
            .any(|line| matches!(line, "tier=FAST" | "tier=STANDARD" | "tier=CRITICAL"))
    );
    let original = "<details>\n<summary><strong>Original assignment</strong></summary>\n\n- q1\n# A heading inside\n- q2\n**A bold line**\n- q3\n<summary><strong>The rules</strong></summary>\n- q4\nsrc/Quoted/File.php\n- q5\n\n</details>\n";
    for (text,criteria,files) in [
        ("# The rules\n\n- one\n```text\n- two\n- three\nsrc/Late/File.php\n".to_owned(),3,1),
        ("# The rules\n- one\n~~~text\nsrc/Hidden/File.php\n- hidden\n~~~\n- two\n".to_owned(),2,0),
        ("# The rules\n- one\n```text\nsrc/Hidden/File.php\n- hidden\n```\n- two\n".to_owned(),2,0),
        ("# The rules\n- one\n~~~text\n- inside\n```\n- still inside\n~~~\n- after\n".to_owned(),2,0),
        ("# How we break the rules of the game\n- a\n- b\n# The rules\n- c\n".to_owned(),1,0),
        ("# The rules\n- a\n- b\nTouch skills/a/SKILL.md and skills/a/SKILL.md, see https://example.com/docs/page.html.\n".to_owned(),2,1),
        (format!("- own\n\n{original}"),1,0),
        (format!("# The rules\n\n- own\n\n{original}"),1,0),
        (format!("# The rules\n\n- own\n\n{original}\n# Out\n- after\n"),1,0),
        (format!("- own\n\n{original}").replace('\n',"\r\n"),1,0),
        (format!("- own\n\n{original}").replace("Original assignment","Původní zadání"),1,0),
        (format!("# The rules\n- own\n\n{}",original.replace("</details>","")),1,0),
        ("- own\n\n<details>\n<summary><strong>Original assignment</strong></summary>\n- a\n```text\n</details>\n```\n- b\nsrc/Quoted/File.php\n</details>\n- after\n".to_owned(),2,0),
        ("- own\n\n<details>\n<summary><strong>Original assignment</strong></summary>\n- a\n<details>\n<summary>inner</summary>\n- b\n</details>\n- c\nsrc/Inner.php\n</details>\n- after\n".to_owned(),2,0),
        ("## The rules\n- one\n## Original assignment\n- a\n# The rules\n- b\n".to_owned(),2,0),
        ("# The rules\n- one\n# Original assignment\n- a\n## Sub\n- b\nsrc/Quoted/File.php\n# Out\n- after\n".to_owned(),1,0)
    ]{
        fs::write(&input,&text).unwrap();
        let count=call("count-assignment",&[]);
        for field in [format!("criteria={criteria}"),format!("files={files}"),format!("count={}",criteria+files)]{
            assert!(count.lines().any(|line|line==field),"{field}: {count} {text}");
        }
    }
    fs::write(&input, "# Rules and limits\n- a\n- b\n- c\n").unwrap();
    assert!(call("count-assignment", &[]).contains("criteria-source=bullets\n"));
    let details = |title: &str, items: &str| {
        format!(
            "<details open>\n<summary><strong>{title}</strong></summary>\n\n{items}\n\n</details>\n\n"
        )
    };
    fs::write(
        &input,
        details("Co musí uživatel umět", "- a")
            + &details("Pravidla", "- b\n- c")
            + &details("Co teď neděláme", "- d\n- e\n- f\n- g"),
    )
    .unwrap();
    let counted = call("count-assignment", &[]);
    assert!(counted.contains("criteria=3\ncriteria-source=sections\n"));
    for (size, tier, expected) in [
        (5, "STANDARD", "small"),
        (6, "FAST", "medium"),
        (6, "CRITICAL", "large"),
    ] {
        fs::write(&input, "- item\n".repeat(size)).unwrap();
        let result = call("derive-effort", &["--tier", tier]);
        assert_eq!(result, call("derive-effort", &["--tier", tier]));
        for term in [
            "method=files-and-criteria",
            "thresholds=small<=5 medium<=10 large>=11",
            &format!("label=effort: {expected}"),
            &format!("count={size}"),
        ] {
            assert!(result.lines().any(|line| line == term), "{result}");
        }
        if tier == "CRITICAL" {
            assert!(result.contains("tier-raise=yes\n"));
        }
    }
    for (count, tier, size) in [
        (5, "FAST", "small"),
        (5, "CRITICAL", "medium"),
        (6, "STANDARD", "medium"),
        (10, "STANDARD", "medium"),
        (10, "CRITICAL", "large"),
        (11, "STANDARD", "large"),
    ] {
        fs::write(&input, "- item\n".repeat(count)).unwrap();
        let effort = call("derive-effort", &["--tier", tier]);
        assert!(effort.starts_with(&format!("label=effort: {size}\n")));
        assert!(effort.contains(if size == "large" {
            "split-candidate=yes"
        } else {
            "split-candidate=no"
        }));
    }
}

#[test]
fn shared_patterns_preserve_request_order_and_reject_partial_results() {
    let bin = std::env::home_dir().unwrap().join(".local/bin/ai-team");
    let query = |keys: &[&str]| {
        Command::new(&bin)
            .arg("vocabulary")
            .args(keys)
            .output()
            .unwrap()
    };
    let pattern = |key| {
        let output = query(&[key]);
        assert!(output.status.success());
        let value = String::from_utf8(output.stdout).unwrap();
        assert!(!value.trim().is_empty());
        value.trim_end().to_owned()
    };
    let tests = pattern("TEST_RE");
    let format = pattern("FORMAT_RE");
    assert_ne!(tests, format);
    let both = query(&["TEST_RE", "FORMAT_RE"]);
    assert!(both.status.success());
    assert_eq!(both.stdout, format!("{tests}\t{format}\n").as_bytes());
    let missing = query(&["TEST_RE", "UNKNOWN"]);
    assert!(!missing.status.success());
    assert!(missing.stdout.is_empty());
}

#[test]
fn github_repository_access_is_verified_before_writes() {
    let dir = Project(std::env::temp_dir().join(format!("github-access-{}", std::process::id())));
    fs::create_dir(&dir.0).unwrap();
    let bin = std::env::home_dir().unwrap().join(".local/bin/ai-team");
    let call = |args: &[&str]| {
        Command::new(&bin)
            .current_dir(&dir.0)
            .env("PATH", &dir.0)
            .arg("github")
            .args(args)
            .output()
            .unwrap()
    };
    assert_eq!(call(&["verify", "owner/repo"]).status.code(), Some(2));
    let source = dir.0.join("fixture.rs");
    fs::write(
        &source,
        r#"fn main(){
 let args=std::env::args().skip(1).collect::<Vec<_>>();
 assert_eq!(&args[..3],["api","--hostname","github.com"]);
 assert_eq!(&args[4..],["--jq","if .permissions.push == true then .full_name else empty end"]);
 match args[3].as_str(){
 "repos/owner/repo"=>println!("Owner/Repo"),
 "repos/owner/readonly"=>{},
 "repos/owner/bad"=>println!("not-a-repository"),
 _=>std::process::exit(1)
 }
}"#,
    )
    .unwrap();
    assert!(
        Command::new("rustc")
            .arg(source)
            .arg("-o")
            .arg(dir.0.join("gh"))
            .status()
            .unwrap()
            .success()
    );
    for name in [
        "owner/repo",
        "https://github.com/owner/repo/issues/1",
        "https://github.com/owner/repo/pull/42",
    ] {
        let out = call(&["verify", name]);
        assert!(out.status.success());
        assert_eq!(out.stdout, b"Owner/Repo\n");
    }
    for (name, code) in [
        ("owner/readonly", 4),
        ("owner/bad", 5),
        ("owner/error", 5),
        ("https://github.com.evil/owner/repo", 1),
        ("owner/..", 1),
    ] {
        let out = call(&["verify", name]);
        assert_eq!(out.status.code(), Some(code));
        assert!(out.stdout.is_empty());
    }
}

#[test]
fn github_gate_and_numeric_review_share_the_same_origin() {
    let dir = Project(std::env::temp_dir().join(format!("github-origin-{}", std::process::id())));
    fs::create_dir(&dir.0).unwrap();
    dir.git(&["init", "-q"]);
    let bin = std::env::home_dir().unwrap().join(".local/bin/ai-team");
    let target = || {
        Command::new(&bin)
            .current_dir(&dir.0)
            .args(["github", "target", "pull", "13"])
            .output()
            .unwrap()
    };
    for url in [
        "ssh://git@github.com/Owner/Repo.git",
        "https://user@github.com/Owner/Repo",
        "git@github.com:Owner/Repo.git",
    ] {
        dir.git(&["config", "remote.origin.url", url]);
        let out = target();
        assert!(out.status.success());
        assert_eq!(out.stdout, b"Owner\tRepo\t13\tOwner/Repo\n");
        let out = Command::new(&bin)
            .current_dir(&dir.0)
            .args(["github", "origin"])
            .output()
            .unwrap();
        assert!(out.status.success(), "{:?}", out.stderr);
        assert_eq!(out.stdout, b"Owner/Repo\n");
    }
    dir.git(&[
        "config",
        "remote.origin.url",
        "https://example.invalid/Owner/Repo",
    ]);
    assert_eq!(target().status.code(), Some(1));
}

#[test]
fn krang_context_gate_can_skip_escalate_or_load_within_budget() {
    let bin = std::env::home_dir().unwrap().join(".local/bin/ai-team");
    let read = |args: &[&str], query: &str| {
        let out = Command::new(&bin)
            .arg("gate-context")
            .args(args)
            .output()
            .unwrap();
        assert!(out.status.success());
        let mut check = Command::new("jq")
            .args(["-e", query])
            .stdin(Stdio::piped())
            .stdout(Stdio::null())
            .spawn()
            .unwrap();
        check.stdin.take().unwrap().write_all(&out.stdout).unwrap();
        assert!(
            check.wait().unwrap().success(),
            "{}",
            String::from_utf8_lossy(&out.stdout)
        );
    };
    read(
        &[],
        r#".context_required == false and .classifier == "deterministic" and .confidence == 1 and .domains == [] and (.sources|all(.==false)) and .budget == {max_items:0,max_tokens:0}"#,
    );
    read(
        &["--path", "lib/unknown"],
        r#".classifier=="llm" and .confidence==0.5 and .budget=={max_items:5,max_tokens:1500}"#,
    );
    read(
        &[
            "--label",
            "docs",
            "--file",
            "src/OrderQuery.php",
            "--symbol",
            "OrderQuery",
            "--budget-items",
            "2",
            "--budget-tokens",
            "500",
        ],
        r#".context_required and .domains==["application","database"] and .sources.rules and .sources.architecture and .sources.learnings and (.sources.memory|not) and .budget=={max_items:2,max_tokens:500}"#,
    );
    read(
        &[
            "--skill",
            "git-history-exposure-audit",
            "--paths",
            "app/DO_NOT_ECHO",
        ],
        r#".domains == ["application","security"] and (.reason|all(contains("DO_NOT_ECHO")|not))"#,
    );
    let invalid = Command::new(bin)
        .args(["gate-context", "--budget-tokens", "-1"])
        .output()
        .unwrap();
    assert_eq!(invalid.status.code(), Some(1));
    assert!(invalid.stdout.is_empty());
}

#[test]
fn krang_packages_only_authorized_evidence_and_rechecks_the_checkout() {
    let dir = Project(std::env::temp_dir().join(format!("package-{}", std::process::id())));
    fs::create_dir(&dir.0).unwrap();
    dir.git(&["init", "-q"]);
    fs::write(dir.0.join(".gitignore"), "/scratch/\n/vendor/\n").unwrap();
    dir.git(&["add", ".gitignore"]);
    dir.git(&["commit", "-qm", "fixture"]);
    let scratch = dir.0.join("scratch");
    fs::create_dir(&scratch).unwrap();
    let bin = std::env::home_dir().unwrap().join(".local/bin/ai-team");
    let gate = Command::new(&bin)
        .args([
            "gate-context",
            "--path",
            "src/OrderQuery.php",
            "--budget-items",
            "1",
        ])
        .output()
        .unwrap();
    assert!(gate.status.success());
    let verdict = String::from_utf8(gate.stdout).unwrap();
    fs::write(scratch.join("request"),format!(r#"{{"gate":{verdict},"task":{{"description":"PRIVATE_TASK","symbols":["OrderQuery"]}}}}"#)).unwrap();
    let input = scratch.join("candidates");
    fs::write(&input,r#"{"queried":["architecture","repository"],"items":[{"kind":"architecture","text":"First unrelated note.","source":{"type":"architecture","id":"a"}},{"kind":"architecture","text":"Graph lookup.","symbols":["OrderQuery"],"source":{"type":"architecture","id":"b"}},{"kind":"architecture","text":"graph lookup","source":{"type":"repository","id":"c"}}]}"#).unwrap();
    let call = |action: &str, output: &str, code: i32| {
        let mut cmd = Command::new(&bin);
        cmd.current_dir(&dir.0).args([
            "pack-context",
            action,
            "--request",
            "scratch/request",
            "--output",
            output,
            "--cache-dir",
            "scratch/cache",
        ]);
        if action == "pack" {
            cmd.args(["--candidates", "scratch/candidates"]);
        }
        let out = cmd.output().unwrap();
        assert_eq!(out.status.code(), Some(code), "{out:?}");
    };
    call("lookup", "scratch/package", 3);
    assert!(!scratch.join("package").exists());
    call("pack", "scratch/package", 0);
    call("lookup", "scratch/hit", 0);
    let package = fs::read_to_string(scratch.join("hit")).unwrap();
    assert!(!package.contains("PRIVATE_TASK"));
    let check=Command::new("jq").current_dir(&dir.0).args(["-e",r#".metadata.cache=="hit" and .metadata.items_returned==1 and .metadata.items_merged==1 and .metadata.truncated and .metadata.estimated_tokens<=.metadata.budget.max_tokens and .context.architecture[0].text=="Graph lookup." and (.context.architecture[0].sources|length)==2"#,"scratch/hit"]).output().unwrap();
    assert!(check.status.success(), "{package}");
    call("pack", "unignored", 1);
    assert!(!dir.0.join("unignored").exists());
    fs::write(&input, r#"{"queried":["memory"],"items":[]}"#).unwrap();
    call("pack", "scratch/refused", 1);
    assert!(!scratch.join("refused").exists());
    fs::write(dir.0.join("dirty"), "new").unwrap();
    call("lookup", "scratch/dirty", 3);
    assert!(!scratch.join("dirty").exists());
}

#[test]
fn report_action_holds_on_missing_history_and_keeps_human_feedback() {
    let dir = Project(std::env::temp_dir().join(format!("timeline-{}", std::process::id())));
    fs::create_dir(&dir.0).unwrap();
    let source = dir.0.join("comments.json");
    let pr = dir.0.join("pr.json");
    let sha = "a".repeat(40);
    fs::write(&pr,r#"{"headRefOid":"HEAD","commitsComplete":true,"commits":[{"oid":"HEAD","committedDate":"2026-01-01T10:00:00Z"}]}"#.replace("HEAD",&sha)).unwrap();
    let run = || {
        let out = Command::new(std::env::home_dir().unwrap().join(".local/bin/ai-review-engine"))
            .args([
                "report-mode",
                "--tracker",
                "github",
                "--actor",
                "owner",
                "--pr-json",
            ])
            .arg(&pr)
            .arg("--source-json")
            .arg(&source)
            .output()
            .unwrap();
        assert!(out.status.success(), "{:?}", out.stderr);
        String::from_utf8(out.stdout).unwrap()
    };
    assert!(run().contains(r#""report":"hold""#));
    fs::write(&source,r#"{"commentsComplete":true,"comments":[{"id":1,"author":"owner","authorAssociation":"OWNER","createdAt":"2026-01-02T10:00:00Z","body":"<!-- cr-comment:actor=owner -->\n<!-- cr-report-head:HEAD -->"},{"id":2,"author":"reader","authorKind":"human","createdAt":"2026-01-03T10:00:00Z","body":"Question"}]}"#.replace("HEAD",&sha)).unwrap();
    let output = run();
    assert!(output.contains(r#""report":"new""#));
    assert!(output.contains(r#""feedbackIds":["2"]"#));
    assert!(output.contains(r#""previousReportId":"1""#));
}

#[test]
fn console_metrics_deduplicate_retries_and_redact_prompts() {
    let dir = Project(std::env::temp_dir().join(format!("telemetry-{}", std::process::id())));
    fs::create_dir(&dir.0).unwrap();
    let team = std::env::home_dir().unwrap().join(".local/bin/ai-team");
    let invoke = |args: &[&str], input: &str, ok: bool| {
        let mut child = Command::new(&team)
            .args(args)
            .env("AI_OLYMPUS_HOME", &dir.0)
            .stdin(Stdio::piped())
            .stdout(Stdio::piped())
            .stderr(Stdio::piped())
            .spawn()
            .unwrap();
        child
            .stdin
            .take()
            .unwrap()
            .write_all(input.as_bytes())
            .unwrap();
        let out = child.wait_with_output().unwrap();
        assert_eq!(out.status.success(), ok, "{:?}", out.stderr);
        String::from_utf8(out.stdout).unwrap()
    };
    let event = r#"{"run":"r","agent":"raphael","model":"small","phase":"qa","id":"a","attempt":1,"iteration":1,"input":50,"output":20,"start":20,"end":40,"outcome":"failed","microUSD":100,"prompt":"PRIVATE"}"#;
    let record = |input: &str| {
        invoke(&["record"], input, true);
    };
    record(
        &event
            .replace("\"a\"", "\"root\"")
            .replace("\"start\":20", "\"rollup\":true,\"start\":0")
            .replace("\"end\":40", "\"end\":90"),
    );
    record(event);
    record(event);
    record(
        r#"{"run":"r","agent":"raphael","model":"small","phase":"qa","id":"b","attempt":2,"iteration":2,"input":50,"output":20,"start":40,"end":70,"outcome":"passed","estimateMicroUSD":150,"priceSource":"prices-v1"}"#,
    );
    record(
        r#"{"run":"r","agent":"leonardo","model":"small","phase":"qa","id":"c","attempt":1,"iteration":1,"input":50,"output":20,"start":10,"end":75,"outcome":"cancelled","microUSD":100}"#,
    );
    let path = dir.0.join("metrics.jsonl");
    fs::OpenOptions::new()
        .append(true)
        .open(&path)
        .unwrap()
        .write_all(b"{\"final_tier\":\"FAST\"}\nbroken\n")
        .unwrap();
    let summary = invoke(&["summary", "--", "r"], "", true);
    let check = |data: &str, query: &str| {
        let mut child = Command::new("jq")
            .args(["-e", query])
            .stdin(Stdio::piped())
            .stdout(Stdio::null())
            .spawn()
            .unwrap();
        child
            .stdin
            .take()
            .unwrap()
            .write_all(data.as_bytes())
            .unwrap();
        assert!(child.wait().unwrap().success());
    };
    check(
        &summary,
        ".wallMs==90 and (.total | .calls==3 and .input==150 and .cached==null and .retries==1 and .iterations==2 and .cancelled==1 and .microUSD==350 and .agentMs==115)",
    );
    assert!(invoke(&["table"], &summary, true).contains("prices-v1"));
    assert!(!fs::read_to_string(path).unwrap().contains("PRIVATE"));
    invoke(&["record"], &event.replace("raphael", "<script>"), false);
    record(
        &event
            .replace("\"r\"", "\"partial\"")
            .replace(":100", ":null"),
    );
    check(
        &invoke(&["summary", "--", "partial"], "", true),
        ".total.microUSD==null",
    );
}

#[test]
fn krang_runs_queue_order_and_selection_with_the_installed_team() {
    let team = std::env::home_dir().unwrap().join(".local/bin/ai-team");
    for action in ["order", "select"] {
        let result = Command::new(&team)
            .args(["queue", action, "--self-test"])
            .output()
            .unwrap();
        assert!(result.status.success(), "{:?}", result.stderr);
    }
    let mut order = Command::new(&team)
        .args(["queue", "order"])
        .stdin(Stdio::piped())
        .stdout(Stdio::piped())
        .spawn()
        .unwrap();
    let items = "fix|critical|FAST|3|files-and-criteria|base|existing:23|confirmed\nbase|low|STANDARD|8|files-and-criteria||new|searched\n";
    order
        .stdin
        .take()
        .unwrap()
        .write_all(items.as_bytes())
        .unwrap();
    let result = order.wait_with_output().unwrap();
    assert!(result.status.success());
    let output = String::from_utf8(result.stdout).unwrap();
    assert!(
        output.starts_with("order=base,fix\ncreate=base\nreuse=fix\n"),
        "{output}"
    );
    assert!(output.contains("depends=base issue=existing:#23"));
}

#[test]
fn completion_report_uses_the_assignment_language_and_real_run_data() {
    let team = std::env::home_dir().unwrap().join(".local/bin/ai-team");
    // The unsupported language exits before reading stdin. Make the same input available
    // before spawn so the test cannot race the child closing a pipe.
    let dir = Project(std::env::temp_dir().join(format!("report-input-{}", std::process::id())));
    fs::create_dir(&dir.0).unwrap();
    let input = dir.0.join("report.json");
    fs::write(&input, br#"{"status":"passed","summary":"OK","validation":"passed","batch_steps":["batch"],"how_to_test":["first","second"]}"#).unwrap();
    for (lang, heading, steps) in [
        ("cs", "## Hotovo", "### Dávkové kroky"),
        ("en", "## Completed", "### Batched steps"),
        ("de", "", ""),
    ] {
        let result = Command::new(&team)
            .args(["render-report", "--data", "-", "--language", lang])
            .stdin(fs::File::open(&input).unwrap())
            .output()
            .unwrap();
        if lang == "de" {
            assert_eq!(result.status.code(), Some(1));
            assert!(result.stdout.is_empty());
            assert!(String::from_utf8_lossy(&result.stderr).contains("april"));
            continue;
        }
        assert!(result.status.success());
        let report = String::from_utf8(result.stdout).unwrap();
        assert!(report.starts_with(heading) && report.contains(steps));
        assert!(report.contains("- batch\n") && report.contains("1. first\n2. second\n"));
        assert!(!report.contains("Pull request"));
    }
}

#[test]
fn security_preflight_requires_the_same_revision_and_complete_proof() {
    let dir = Project(std::env::temp_dir().join(format!("preflight-{}", std::process::id())));
    fs::create_dir(&dir.0).unwrap();
    let base = "a".repeat(40);
    let head = "b".repeat(40);
    let fp = "c".repeat(40);
    let fingerprint = dir.0.join("diff");
    let artifact = dir.0.join("map.json");
    let run = || {
        let out = Command::new(
            std::env::home_dir()
                .unwrap()
                .join(".local/share/ai-olympus/bin/ai-agent-router"),
        )
        .args([
            "security-preflight",
            "--tier",
            "CRITICAL",
            "--forced",
            "auth-security-secrets",
            "--base",
            &base,
            "--head",
            &head,
            "--fingerprint",
        ])
        .arg(&fingerprint)
        .arg("--artifact")
        .arg(&artifact)
        .output()
        .unwrap();
        assert!(out.status.success());
        String::from_utf8(out.stdout).unwrap()
    };
    fs::write(&fingerprint, &fp).unwrap();
    assert!(run().contains("action=dispatch\n"));
    let map=r#"{"base":"BASE","head":"HEAD","diff_fingerprint":"FP","classification":{"tier":"CRITICAL","forced":"auth-security-secrets"},"threats":[{"id":"T","safe_invariant":"owner","implementation":["guard.rs:5"],"proof":["test.rs:21"]}]}"#.replace("BASE",&base).replace("HEAD",&head).replace("FP",&fp);
    fs::write(&artifact, map).unwrap();
    assert_eq!(
        run(),
        "applicable=yes\naction=reuse\nreason=current-artifact\n"
    );
    fs::write(&fingerprint, "d".repeat(40)).unwrap();
    assert!(run().contains("action=dispatch\n"));
}

#[test]
fn support_comment_is_validated_before_the_team_renders_jira_adf() {
    let dir = Project(std::env::temp_dir().join(format!("support-check-{}", std::process::id())));
    fs::create_dir(&dir.0).unwrap();
    let bin = std::env::home_dir().unwrap().join(".local/bin");
    let file = dir.0.join("source");
    let check = || {
        Command::new(bin.join("ai-review-engine"))
            .arg("support-comment")
            .arg(&file)
            .output()
            .unwrap()
    };
    let missing = check();
    assert_eq!(missing.status.code(), Some(1));
    assert!(String::from_utf8_lossy(&missing.stderr).contains("cannot read"));
    let source = r#"*Aplikace funguje správně — postup v nápovědě chybí.* Nastavení je snadný krok a jiná cesta je nemožná.
* *Co se děje:* Klient volal z čísla 777123456789 kvůli faktuře 2026100700.
* *Co udělat teď:* Support — pošle klientovi odpověď níže.
* *Co zatím nevíme:* Nic, všechno výše je ověřené.
* *Nápověda:* Článek [Chytrá rozesílka|https://support.example.com/cs/articles/15971707-chytra-rozesilka] tento postup nepopisuje.
* *Jak jsme to ověřili:* nastavení aplikace; související tiket PROJ-7373.
*Co odpovědět klientovi:*
{quote}Dobrý den, the error appears again jen při ručním odeslání.{quote}
----
_Analýzu připravil agent pro support. Uvádí jen ověřené informace._"#;
    fs::write(&file, source).unwrap();
    let accepted = check();
    assert!(
        accepted.status.success() && accepted.stdout.is_empty(),
        "{accepted:?}"
    );
    let rendered = Command::new(bin.join("ai-team"))
        .arg("wiki-to-adf")
        .stdin(fs::File::open(&file).unwrap())
        .output()
        .unwrap();
    assert!(rendered.status.success());
    let json = String::from_utf8(rendered.stdout).unwrap();
    assert!(!json.contains("{quote}") && !json.contains("TL;DR"));
    let adf = dir.0.join("adf.json");
    fs::write(&adf, json).unwrap();
    assert!(Command::new("jq").args(["-e",r#"[.content[].type]==["paragraph","bulletList","paragraph","blockquote","rule","paragraph"]"#]).arg(&adf).output().unwrap().status.success());
    fs::write(&file, format!("*Verdikt.*\n{}", "ž".repeat(1490))).unwrap();
    let too_long = check();
    assert_eq!(too_long.status.code(), Some(2));
    assert_eq!(
        too_long.stdout,
        b"violation: length: 1501 characters, the limit is 1500\n"
    );
    fs::write(&file, "*OK*\nAsi probably {code} {{x}} a3f9c2d41b\n- bad").unwrap();
    let rejected = check();
    assert_eq!(rejected.status.code(), Some(2));
    assert_eq!(rejected.stdout,b"violation: estimate: Asi\nviolation: estimate: probably\nviolation: developer token: {code\nviolation: developer token: {{\nviolation: developer token: a3f9c2d41b\nviolation: format: Markdown: - bad\n");
}

#[test]
#[cfg(unix)]
fn implementation_reconciles_a_lost_create_before_accepting_the_manifest() {
    let root = Project(std::env::temp_dir().join(format!("handoff-{}", std::process::id())));
    fs::create_dir(&root.0).unwrap();
    let dir = &root.0;
    let src = dir.join("fake.rs");
    fs::write(&src,r##"
use std::{env,fs,io::Write};
fn main(){
    let args: Vec<_>=env::args().skip(1).collect();
    match args[0].as_str(){
        "api"=>{
            assert!(args.contains(&"head=acme:codex/issue-42".into()));
            assert!(args.contains(&"base=master".into()));
            println!("{}",fs::read_to_string("remote").unwrap_or("[[]]".into()));
        }
        "pr"=>{
            assert_eq!(&args[1..3],["create","--draft"]);
            assert!(fs::metadata("journal").unwrap().len()>0);
            writeln!(fs::OpenOptions::new().append(true).create(true).open("creates").unwrap(),"create").unwrap();
            fs::copy("response","remote").unwrap();
            std::process::exit(1);
        }
        _=>panic!()
    }
}"##).unwrap();
    assert!(
        Command::new("rustc")
            .arg(src)
            .arg("-o")
            .arg(dir.join("gh"))
            .status()
            .unwrap()
            .success()
    );
    let path = std::env::join_paths(
        std::iter::once(dir.clone())
            .chain(std::env::split_paths(&std::env::var_os("PATH").unwrap())),
    )
    .unwrap();
    let helpers = std::env::current_dir().unwrap().join("commands/_shared");
    let run = |args: &[&str], code: i32| {
        let output = Command::new(std::env::home_dir().unwrap().join(".local/bin/ai-team"))
            .current_dir(dir)
            .env("PATH", &path)
            .env("AUDIT_TRAIL_ROLE", "donatello")
            .env("AUDIT_TRAIL_FILE", dir.join("audit"))
            .arg("implementation-handoff")
            .arg(if args.first() == Some(&"new-dispatch") {
                dir
            } else {
                &helpers
            })
            .args(args)
            .output()
            .unwrap();
        assert_eq!(output.status.code(), Some(code), "{args:?} {output:?}");
        if code != 0 {
            assert!(output.stdout.is_empty());
            return String::from_utf8(output.stderr).unwrap();
        }
        String::from_utf8(output.stdout).unwrap().trim().to_owned()
    };
    fs::write(dir.join("audit"), "").unwrap();
    fs::create_dir_all(dir.join(".claude/run")).unwrap();
    let dispatch = ["new-dispatch", ".claude/run/t.md"];
    assert!(run(&dispatch, 3).contains("no code-review memory search is recorded"));
    fs::write(dir.join(".claude/run/t.memory-reads"),concat!(r#"{"event":"read","phase":"implementation","role":"donatello","key":"initial","status":"none","slice":null}"#,"\n")).unwrap();
    let id = run(&dispatch, 0);
    assert_eq!(id.len(), 32);
    let sha = "a".repeat(40);
    let response=r#"[[{"number":42,"state":"open","html_url":"https://github.com/acme/app/pull/42","head":{"ref":"codex/issue-42","sha":"SHA","repo":{"full_name":"acme/app"}},"base":{"ref":"master","repo":{"full_name":"acme/app"}}}]]"#.replace("SHA",&sha);
    fs::write(dir.join("response"), &response).unwrap();
    fs::write(dir.join("body"), "Body").unwrap();
    let recover = ["recover-pr", "journal", "acme/app"];
    assert_eq!(run(&recover, 0), r#"{"status":"fresh"}"#);
    let mut open = [
        "open-pr",
        "journal",
        "acme/app",
        "acme/app",
        "codex/issue-42",
        "master",
        "Title",
        "body",
    ];
    assert!(run(&open, 3).contains("keep the journal"));
    let recovered = run(&recover, 0);
    assert!(recovered.contains("https://github.com/acme/app/pull/42") && recovered.contains(&sha));
    open[4] = "codex/retry";
    assert_eq!(run(&open, 0), recovered);
    fs::write(dir.join("manifest"), format!(r#"{{"head_sha":"{sha}"}}"#)).unwrap();
    fs::write(dir.join("result"),format!(r#"{{"version":1,"status":"completed","pr":"https://github.com/acme/app/pull/42","sha":"{sha}","validation":"manifest","dispatch":"{id}"}}"#)).unwrap();
    let accept = ["accept", "result", &id, "journal", "acme/app", "manifest"];
    assert!(run(&accept, 0).contains("completed"));
    assert!(
        run(
            &[
                "accept",
                "result",
                &run(&dispatch, 0),
                "journal",
                "acme/app",
                "manifest"
            ],
            3
        )
        .contains("dispatch mismatch")
    );
    fs::write(dir.join("remote"), response.replace(&sha, &"b".repeat(40))).unwrap();
    assert!(run(&accept, 3).contains("does not match the current PR head"));
    fs::remove_file(dir.join("remote")).unwrap();
    assert!(run(&open, 3).contains("PR creation outcome is unresolved"));
    assert_eq!(fs::read_to_string(dir.join("creates")).unwrap(), "create\n");
}

#[cfg(unix)]
#[test]
fn role_handoffs_keep_evidence_external_and_verify_the_ledger() {
    let root = Project(std::env::temp_dir().join(format!("handoff-audit-{}", std::process::id())));
    fs::create_dir(&root.0).unwrap();
    let dir = &root.0;
    std::os::unix::fs::symlink("/usr/bin/false", dir.join("gh")).unwrap();
    let path = std::env::join_paths(
        std::iter::once(dir.clone())
            .chain(std::env::split_paths(&std::env::var_os("PATH").unwrap())),
    )
    .unwrap();
    let ledger = dir.join("ledger");
    let file = dir.join("result");
    let run = |role: &str, args: &[&str], code: i32| {
        let result = Command::new(std::env::home_dir().unwrap().join(".local/bin/ai-team"))
            .env("PATH", &path)
            .arg("check-handoff")
            .arg(std::env::current_dir().unwrap().join("commands/_shared"))
            .args(["--file", "result", "--role", role])
            .args(args)
            .current_dir(dir)
            .output()
            .unwrap();
        assert_eq!(result.status.code(), Some(code), "{result:?}");
        String::from_utf8(result.stdout).unwrap()
    };
    fs::write(&file, "{").unwrap();
    assert!(run("reporting", &[], 3).contains("handoff is not valid JSON"));
    run("invalid", &[], 1);
    fs::write(&file, r#"{"status":"blocked","notes":"two words"}"#).unwrap();
    assert!(run("reporting", &[], 0).contains("\"budget\": 600"));
    assert!(run("reporting", &["--budget", "2"], 3).contains("3 prose words"));
    run("reporting", &["--budget", "3"], 0);
    assert!(run("review", &[], 3).contains("missing required key: findings"));
    let audit = ["--audit-file", "ledger"];
    fs::write(
        &ledger,
        "donatello|2026-11-11T10:00:00Z|external-write|git push origin feature|ok\n",
    )
    .unwrap();
    run("reporting", &audit, 0);
    std::os::unix::fs::symlink("/usr/bin/false", dir.join("git")).unwrap();
    assert!(
        run(
            "reporting",
            &["--audit-file", "ledger", "--audit-branch", "feature"],
            3
        )
        .contains("audit trail not verified: ")
    );
    assert!(
        run(
            "reporting",
            &["--audit-file", "ledger", "--audit-branch", "missing"],
            3
        )
        .contains("audit trail not verified: the remote head of origin/missing")
    );
    assert!(
        run(
            "reporting",
            &["--audit-file", "ledger", "--audit-pr", "5"],
            3
        )
        .contains("audit trail not verified: ")
    );
    fs::write(
        &ledger,
        "2026-11-11T10:00:00Z|donatello|external-write|git push origin feature|ok\n",
    )
    .unwrap();
    assert!(run("reporting", &audit, 3).contains("audit trail: "));
    fs::write(
        &file,
        r#"{"status":"completed","notes":["diff --git a b","PASS tests/Foo"]}"#,
    )
    .unwrap();
    let report = run("reporting", &[], 3);
    assert!(
        report.contains("reference the artifact path instead")
            && report.contains("reference the log path instead")
    );
}

#[test]
fn installed_network_scan_rejects_and_redacts_a_loopback_request() {
    use std::io::Read;
    if std::env::var_os("OLYMPUS_TEST_PROXY_CHILD").is_some() {
        let url = std::env::var("AI_OLYMPUS_NETWORK_PROXY").unwrap();
        assert!(url.starts_with("http://127.0.0.1:"));
        let mut client =
            std::net::TcpStream::connect(url.strip_prefix("http://").unwrap()).unwrap();
        // Exercise the gap between accept and the first request bytes on macOS.
        std::thread::sleep(std::time::Duration::from_millis(120));
        client
            .set_read_timeout(Some(std::time::Duration::from_secs(5)))
            .unwrap();
        client
            .write_all(b"GET http://fixture.invalid/private-path HTTP/1.1\r\n\r\n")
            .unwrap();
        let mut status = [0; 12];
        client.read_exact(&mut status).unwrap();
        assert_eq!(&status, b"HTTP/1.1 502");
        return;
    }
    let output = Command::new(
        std::env::home_dir()
            .unwrap()
            .join(".local/bin/ai-test-checks"),
    )
    .args(["network-proxy", "--test", "B", "--previous", "A", "--"])
    .arg(std::env::current_exe().unwrap())
    .args([
        "--exact",
        "installed_network_scan_rejects_and_redacts_a_loopback_request",
    ])
    .env("OLYMPUS_TEST_PROXY_CHILD", "1")
    .output()
    .unwrap();
    assert_eq!(output.status.code(), Some(4), "{output:?}");
    let report = String::from_utf8(output.stdout).unwrap();
    assert!(report.contains("test=B host=fixture.invalid previous=A"));
    assert!(!report.contains("private-path"));
}

#[test]
fn orchestration_metrics_store_only_typed_counts_and_verified_review_totals() {
    let root = Project(std::env::temp_dir().join(format!("metrics-run-{}", std::process::id())));
    fs::create_dir(&root.0).unwrap();
    let dir = &root.0;
    for (name, body) in [
        (
            "gate-full.json",
            r#"{"tier":"full","duration_seconds":120}"#,
        ),
        ("gate-pr.json", r#"{"tier":"pr","duration_seconds":30}"#),
        ("gate-broken.json", r#"{"tier":"pr"}"#),
        ("review-broken.json", r#"{"schema":1}"#),
        (
            "review.json",
            r#"{"schema":1,"repo":"acme/shop","pr":7,"iteration":1,"max_iterations":3,"blocking_threshold":"critical","status":"open","escalation_reason":null,"revision":"1111111111111111111111111111111111111111","scope":null,"findings":[{"schema":2,"finding_id":"r-0123456789abcdef","repo":"acme/shop","pr":7,"revision":"1111111111111111111111111111111111111111","time":"2026-10-01T10:00:00Z","category":"rules/php/core-standards","cause_key":"structure","severity":"medium","security":false,"file":"src/Foo/Bar.php","line":3,"description":"Copied step","impact":"drift","evidence":"rule-violation \u2014 copied","recommendation":"extract it","status":"new"}],"deferrals":[],"transitions":[{"iteration":1,"finding_id":"r-0123456789abcdef","from":null,"to":"new","actor":"reviewer"}],"rounds":[{"iteration":1,"revision":"1111111111111111111111111111111111111111","new":1,"confirmed":0,"resolved":0,"dismissed":0,"reopened":0,"needs_verification":0,"remaining_blocking":1,"verdict":"continue"}]}"#,
        ),
    ] {
        fs::write(dir.join(name), body).unwrap();
    }
    let store = dir.join("metrics.jsonl");
    let binary = std::env::home_dir().unwrap().join(".local/bin/ai-team");
    let helpers = std::env::current_dir().unwrap().join("commands/_shared");
    let original_review = fs::read(dir.join("review.json")).unwrap();
    for (expected, input) in [
        (
            0,
            "--initial-tier FAST --final-tier FAST --status success --agent-dispatches 1",
        ),
        (
            0,
            "--initial-tier FAST --final-tier CRITICAL --status success --agent-dispatches 3 --escalated-dispatches 2 --review-rounds 1 --critical 1 --moderate 2",
        ),
        (
            0,
            "--initial-tier STANDARD --final-tier STANDARD --status success --gate-record gate-full.json --gate-record gate-pr.json",
        ),
        (
            1,
            "--initial-tier STANDARD --final-tier STANDARD --status success --gate-record gate-broken.json",
        ),
        (
            0,
            "--initial-tier FAST --final-tier FAST --status success --context-gate-executed 2 --context-requested 1 --context-skipped 1 --sources-searched 2 --items-returned 3 --estimated-tokens-returned 900",
        ),
        (
            0,
            "--initial-tier STANDARD --final-tier STANDARD --status success --items-inspected 12 --context-cache-hits 1 --context-cache-misses 0 --retrieval-seconds 41",
        ),
        (
            0,
            "--initial-tier STANDARD --final-tier STANDARD --status success --review-state review.json",
        ),
        (
            1,
            "--initial-tier STANDARD --final-tier STANDARD --status success --review-state review-broken.json",
        ),
        (
            0,
            "--initial-tier STANDARD --final-tier STANDARD --status success --graph-hits 1 --graph-misses 2 --items-from-graph 4 --items-from-search 3 --files-avoided 35",
        ),
        (
            1,
            "--initial-tier FAST --final-tier FAST --status success --files-avoided many",
        ),
        (
            1,
            "--initial-tier FAST --final-tier FAST --status success --items-returned some",
        ),
        (1, "--initial-tier HOT --final-tier FAST --status success"),
        (1, "--initial-tier FAST --final-tier FAST --status vibes"),
        (
            1,
            "--initial-tier FAST --final-tier FAST --status success --agent-dispatches many",
        ),
        (
            1,
            "--initial-tier FAST --final-tier FAST --status success --branch feature/secret",
        ),
        (
            1,
            "--review-stdin yes --initial-tier FAST --final-tier FAST --status success",
        ),
    ] {
        let out = Command::new(&binary)
            .arg("record-metrics")
            .arg(&helpers)
            .args(input.split_ascii_whitespace())
            .arg("--store")
            .arg(&store)
            .current_dir(dir)
            .output()
            .unwrap();
        assert_eq!(out.status.code(), Some(expected), "{input} {out:?}");
    }
    assert_eq!(fs::read(dir.join("review.json")).unwrap(), original_review);
    let text = fs::read_to_string(&store).unwrap();
    assert_eq!(text.lines().count(), 7);
    for marker in [
        "branch",
        "diff",
        "prompt",
        "http",
        "Bar.php",
        "acme/shop",
        "Copied step",
        "private",
        "r-0123456789abcdef",
    ] {
        assert!(!text.contains(marker), "{marker}");
    }
    let query = r#"length==7 and .[0].input_tokens==null
        and (.[2]|.gate_runs==2 and .gate_seconds==150)
        and (.[3]|.context_gate_executed==2 and .context_requested==1 and .context_skipped==1 and .sources_searched==2 and .items_returned==3 and .estimated_tokens_returned==900)
        and (.[4]|.items_inspected==12 and .context_cache_hits==1 and .context_cache_misses==0 and .retrieval_seconds==41)
        and .[5].review=={iterations:1,new_per_iteration:[1],new:1,confirmed:0,resolved:0,dismissed:0,reopened:0,deferred:0,needs_verification:0,remaining_blocking:1,result:"open",escalation_reason:null}
        and (.[6]|.graph_hits==1 and .graph_misses==2 and .items_from_graph==4 and .items_from_search==3 and .files_avoided==35)"#;
    assert!(
        Command::new("jq")
            .args(["-se", query])
            .arg(store)
            .output()
            .unwrap()
            .status
            .success()
    );
}

#[test]
fn verification_report_uses_installed_layout_and_public_fields_only() {
    let dir = Project(std::env::temp_dir().join(format!("verification-{}", std::process::id())));
    fs::create_dir(&dir.0).unwrap();
    let input = dir.0.join("qa.json");
    fs::write(&input, r#"{"sha":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa","Tests":"passed","Acceptance":"failed","Review":"<script>","prompt":"PRIVATE","critical":2.0,"moderate":0.0,"beforeMs":120e0,"afterMs":0.5}"#).unwrap();
    let tool = std::env::home_dir().unwrap().join(".local/bin/ai-team");
    let run = || {
        Command::new(&tool)
            .args(["verification", "commands/_shared", "render"])
            .arg(&input)
            .arg(&dir.0)
            .output()
            .unwrap()
    };
    let result = run();
    assert!(result.status.success(), "{:?}", result.stderr);
    let md = fs::read_to_string(dir.0.join("verification.md")).unwrap();
    let svg = fs::read_to_string(dir.0.join("overview.svg")).unwrap();
    assert!(md.contains("| Review | unavailable |") && md.contains("](./overview.svg)"));
    for row in ["- Critical · 2", "- Moderate · 0", "- Before (ms) · 120"] {
        assert!(md.contains(row), "{row}");
    }
    assert!(svg.contains(">120</text>"));
    assert!(!md.contains("After (ms)"));
    for report in [&md, &svg] {
        assert!(report.contains("Changes needed"));
        assert!(!report.contains("PRIVATE") && !report.contains("<script>"));
    }
    fs::write(&input, r#"{"sha":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa","critical":9007199254740991.0,"moderate":9007199254740992.0}"#).unwrap();
    assert!(run().status.success());
    let md = fs::read_to_string(dir.0.join("verification.md")).unwrap();
    assert!(md.contains("Critical · 9007199254740991"));
    assert!(!md.contains("Moderate"));
    fs::write(&input, r#"{"sha":"stale"}"#).unwrap();
    assert!(!run().status.success());
    assert_eq!(
        fs::read_to_string(dir.0.join("verification.md")).unwrap(),
        md
    );
}

#[test]
fn prevention_proposal_matching_refuses_copies_and_incomplete_searches() {
    let run = |mode: &str, data: &str| {
        let mut cmd = Command::new(std::env::home_dir().unwrap().join(".local/bin/ai-team"));
        cmd.args(["proposal", mode, "o/r:api:invalid"]);
        if mode == "verify" {
            cmd.arg("https://github.com/o/r/issues/3");
        }
        let mut child = cmd
            .stdin(Stdio::piped())
            .stdout(Stdio::piped())
            .stderr(Stdio::piped())
            .spawn()
            .unwrap();
        child
            .stdin
            .take()
            .unwrap()
            .write_all(data.as_bytes())
            .unwrap();
        child.wait_with_output().unwrap()
    };
    let issue = r#"{"kind":"issue","authorAssociation":"MEMBER","url":"https://github.com/O/R/issues/3","body":"<!-- prevention-proposal:key=o/r:api:invalid -->"}"#;
    assert!(run("verify", issue).status.success());
    for bad in [
        issue.replace("MEMBER", "NONE"),
        issue.replace("O/R", "o/other"),
        issue.replace("<!--", "> <!--"),
    ] {
        assert!(!run("verify", &bad).status.success());
    }
    let missing = run(
        "find",
        r#"{"items":[],"total_count":1,"incomplete_results":false}"#,
    );
    assert!(!missing.status.success() && missing.stdout.is_empty());
}

#[test]
fn jira_actor_and_attachment_auth_agree_without_reading_operator_credentials() {
    let bin = std::env::home_dir().unwrap().join(".local/bin");
    let run = |tool: &str, args: &[&str], input: &str| {
        let mut child = Command::new(bin.join(tool))
            .args(args)
            .env_clear()
            .env("JIRA_API_EMAIL", "user@example.invalid")
            .env("JIRA_API_TOKEN", "sample-only")
            .stdin(Stdio::piped())
            .stdout(Stdio::piped())
            .stderr(Stdio::piped())
            .spawn()
            .unwrap();
        child
            .stdin
            .take()
            .unwrap()
            .write_all(input.as_bytes())
            .unwrap();
        child.wait_with_output().unwrap()
    };
    let email = run(
        "ai-team",
        &["jira-actor", "email"],
        "Site: example.atlassian.net\nEmail: user@example.invalid\n",
    );
    assert!(email.status.success());
    let email = String::from_utf8(email.stdout).unwrap();
    assert_eq!(email, "user@example.invalid");
    let digest = run("ai-team", &["jira-actor", "digest"], &email);
    assert_eq!(digest.stdout, b"34657fd697457c69");
    let args = ["jira-attachment-auth", "header"];
    let result = run("ai-agent-policy", &args, &email);
    assert!(
        result.status.success() && result.stdout.starts_with(b"Basic ") && result.stderr.is_empty()
    );
    let rejected = run("ai-agent-policy", &args, "other@example.invalid");
    assert!(!rejected.status.success() && rejected.stdout.is_empty());
    assert!(!String::from_utf8_lossy(&rejected.stderr).contains("sample-only"));
}

#[test]
fn jira_guards_check_references_synonyms_and_bot_accounts_offline() {
    let team = std::env::home_dir().unwrap().join(".local/bin/ai-team");
    let guard = |args: &[&str]| {
        Command::new(&team)
            .arg("jira-guard")
            .args(args)
            .env_clear()
            .output()
            .unwrap()
    };
    let key = guard(&["key", "https://example.invalid/browse/AB-123?x=1"]);
    assert!(key.status.success());
    assert_eq!(key.stdout, b"AB-123");
    assert!(guard(&["key", "ab-123"]).stdout.is_empty());
    assert!(guard(&["name", "ready", "Go, READY "]).status.success());
    assert_eq!(guard(&["name", "ready", "Already"]).status.code(), Some(1));
    for login in ["", "app/test", "actions[bot]"] {
        assert!(guard(&["bot", login]).status.success());
    }
    assert_eq!(guard(&["bot", "alice"]).status.code(), Some(1));
    let invalid = guard(&["matches", "invalid", "assignee = currentUser()"]);
    assert_eq!(invalid.status.code(), Some(3));
    assert!(invalid.stdout.is_empty() && invalid.stderr.is_empty());
}

#[test]
fn jira_transitions_refuse_invalid_targets_without_contacting_the_tracker() {
    let team = std::env::home_dir().unwrap().join(".local/bin/ai-team");
    for phase in [
        "in-progress",
        "code-review",
        "ready-to-deploy",
        "waiting-for-author",
    ] {
        let run = |target: &str| {
            Command::new(&team)
                .args(["jira-transition", phase, "skills", "--", "AB-123", target])
                .env_clear()
                .env("PATH", "")
                .output()
                .unwrap()
        };
        for target in ["--help", "-h", "--version", "--"] {
            let refused = run(target);
            assert_eq!(refused.status.code(), Some(1), "{phase} {target}");
            assert!(refused.stdout.is_empty());
        }
        let refused = run("Done");
        assert_eq!(refused.status.code(), Some(1), "{phase}");
        assert!(refused.stdout.is_empty());
        let target = match phase {
            "in-progress" => "Rozpracováno",
            "code-review" => "Code Review",
            "ready-to-deploy" => "Ready to Deploy",
            _ => "Waiting for feedback",
        };
        assert_eq!(
            run(target).status.code(),
            Some(2),
            "missing acli must block {phase}"
        );
    }
}

#[test]
fn jira_author_assignment_rejects_bots_and_ambiguous_intent_offline() {
    let team = std::env::home_dir().unwrap().join(".local/bin/ai-team");
    let run = |args: &[&str]| {
        Command::new(&team)
            .args(["jira-assign", "skills", "AB-123", "--pr-author"])
            .args(args)
            .env_clear()
            .env("PATH", "")
            .output()
            .unwrap()
    };
    assert_eq!(run(&["app/ci"]).status.code(), Some(6));
    assert_eq!(run(&["--help"]).status.code(), Some(1));
    let out = run(&[
        "alice",
        "--email",
        "user@example.invalid",
        "--use-confirmed-match",
        "--pr",
        "https://github.com/acme/app/pull/42",
    ]);
    assert_eq!(out.status.code(), Some(1));
    assert!(
        out.stdout.is_empty() && !String::from_utf8_lossy(&out.stderr).contains("@example.invalid")
    );
}

#[test]
fn jira_summary_matches_account_ids_and_refuses_duplicate_comments() {
    let binary = std::env::home_dir()
        .unwrap()
        .join(".local/bin/ai-review-engine");
    let run = |mode: &str, data: &str| {
        let mut child = Command::new(&binary)
            .args(["jira-content", mode])
            .stdin(Stdio::piped())
            .stdout(Stdio::piped())
            .spawn()
            .unwrap();
        child
            .stdin
            .take()
            .unwrap()
            .write_all(data.as_bytes())
            .unwrap();
        child.wait_with_output().unwrap()
    };
    let summary = "{expand:✅ Acceptance criteria}\n{expand:⚠️ Findings from the code review}\n{expand:Technical marker for AI agents}\n{agent-marker}\n{expand}";
    assert!(run("shape", summary).status.success());
    assert_eq!(run("shape", "ordinary note").status.code(), Some(1));
    let stored = r#"{"type":"mention","attrs":{"id":"a","text":"Display"}}"#;
    for (id, same) in [("a", true), ("b", false)] {
        let sent = format!(r#"{{"type":"mention","attrs":{{"id":"{id}"}}}}"#);
        let pair = format!(r#"{{"stored":{stored},"sent":{sent}}}"#);
        for mode in ["same", "same-text"] {
            let result = run(mode, &pair);
            assert!(result.status.success());
            assert_eq!(
                String::from_utf8(result.stdout).unwrap().trim(),
                same.to_string()
            );
        }
        let check = format!(r#"{{"comments":[{{"body":{stored}}}],"documents":[{sent}]}}"#);
        assert_eq!(run("unique", &check).status.code(), Some(i32::from(same)));
    }
    let pr = "https://github.com/o/r/pull/42";
    let doc = r#"{"type":"doc","version":1,"content":[{"type":"text","text":"https://github.com/o/r/pull/42"}]}"#;
    let summary_doc = doc.replace("]}",r#",{"type":"expand","attrs":{"title":"Findings from the code review"}},{"type":"expand","attrs":{"title":"Technical marker for AI agents"}}]}"#);
    for (body, extra, linked) in [
        (doc, "", true),
        (doc, r#","jsdPublic":false"#, false),
        (&summary_doc, "", false),
    ] {
        let input = format!(r#"{{"pr":"{pr}","comments":[{{"body":{body}{extra}}}]}}"#);
        let result = run("linked", &input);
        assert!(result.status.success());
        assert_eq!(
            String::from_utf8(result.stdout).unwrap().trim(),
            linked.to_string()
        );
    }
    assert_eq!(run("summary", &summary_doc).stdout, b"true\n");
}

#[test]
fn latest_github_report_must_still_belong_to_the_reviewed_head() {
    let dir = std::env::temp_dir().join(format!("olympus-current-{}", std::process::id()));
    fs::create_dir(&dir).unwrap();
    let project = Project(dir);
    let pages = project.0.join("pages.json");
    let head = "a".repeat(40);
    let snapshot=r#"{"reviews":[[],[{"id":7,"user":{"login":"qa"},"author_association":"MEMBER","state":"APPROVED","commit_id":"HEAD","submitted_at":"2026-03-01","body":"<!-- cr-comment:actor=qa -->"}]],"comments":[[]]}"#.replace("HEAD",&head);
    let run = |revision: &str| {
        Command::new(
            std::env::home_dir()
                .unwrap()
                .join(".local/bin/ai-review-engine"),
        )
        .args(["trusted-report", "current"])
        .arg(&pages)
        .arg(revision)
        .output()
        .unwrap()
    };
    fs::write(&pages, &snapshot).unwrap();
    assert!(run(&head).status.success());
    assert!(!run(&"b".repeat(40)).status.success());
    fs::write(&pages, snapshot.replace("APPROVED", "DISMISSED")).unwrap();
    assert!(!run(&head).status.success());
}

#[cfg(unix)]
#[test]
fn jira_summary_dispatches_once_and_recognizes_the_stored_body() {
    let dir = Project(std::env::temp_dir().join(format!("summary-{}", std::process::id())));
    fs::create_dir(&dir.0).unwrap();
    let source = dir.0.join("acli.rs");
    fs::write(&source,r##"
use std::{env,fs,io::Write};
fn main() {
    let a:Vec<_>=env::args().skip(1).collect();
    if a[1]=="auth" {println!("Site: example.invalid\nEmail: a@example.invalid");return}
    match a[2].as_str(){
        "search"=>println!(r#"{{"fields":{{"assignee":{{"accountId":"AAA"}}}}}}"#),
        "view"=>if let Ok(body)=fs::read_to_string("stored"){
            println!(r#"{{"fields":{{"comment":{{"startAt":0,"total":1,"comments":[{{"id":"42","author":{{"accountId":"AAA"}},"body":{body}}}]}}}}}}"#)
        }else{println!(r#"{{"fields":{{"comment":{{"startAt":0,"total":0,"comments":[]}}}}}}"#)},
        "comment"=>{
            assert_eq!(a[3],"create");
            writeln!(fs::OpenOptions::new().append(true).create(true).open("writes").unwrap(),"create").unwrap();
            fs::copy(&a[a.iter().position(|v|v=="--body-file").unwrap()+1],"stored").unwrap();
            println!(r#"{{"id":"42"}}"#)
        }
        _=>panic!()
    }
}
"##).unwrap();
    assert!(
        Command::new("rustc")
            .arg(source)
            .arg("-o")
            .arg(dir.0.join("acli"))
            .status()
            .unwrap()
            .success()
    );
    let path = std::env::join_paths(
        std::iter::once(dir.0.clone())
            .chain(std::env::split_paths(&std::env::var_os("PATH").unwrap())),
    )
    .unwrap();
    fs::write(dir.0.join("body"),"Opening\n{expand:✅ Acceptance criteria}\none\n{expand}\n{expand:⚠️ Findings from the code review}\ntwo\n{expand}\n{expand:Technical marker for AI agents}\n{agent-marker}\n{expand}\n").unwrap();
    let team = std::env::home_dir().unwrap().join(".local/bin/ai-team");
    for code in [0, 3] {
        let out = Command::new(&team)
            .args(["jira-upsert", "--summary", "--create", "AB-42", "body"])
            .current_dir(&dir.0)
            .env_clear()
            .env("PATH", &path)
            .env("HOME", std::env::home_dir().unwrap())
            .output()
            .unwrap();
        assert_eq!(out.status.code(), Some(code), "{out:?}");
        if code == 0 {
            assert_eq!(
                out.stdout,
                b"https://example.invalid/browse/AB-42?focusedCommentId=42\n"
            )
        } else {
            assert!(out.stdout.is_empty());
            assert!(String::from_utf8_lossy(&out.stderr).contains("duplicate comment"))
        }
        assert_eq!(
            fs::read_to_string(dir.0.join("writes")).unwrap(),
            "create\n"
        );
    }
}

#[test]
fn jira_rewrite_preserves_only_a_verified_original_and_refuses_ambiguous_targets() {
    let team = std::env::home_dir().unwrap().join(".local/bin/ai-team");
    let input = r#"{"type":"doc","content":[{"type":"paragraph"},{"type":"expand","attrs":{"title":"Požadavky na aplikaci"},"content":[{"type":"paragraph","content":[{"type":"text","text":"Nové zadání"}]}]},{"type":"expand","attrs":{"title":"Původní zadání"},"content":[{"type":"heading","content":[{"type":"text","text":"Původní text"}]}]}]}"#;
    let call = |mode: &str, data: &str| {
        let mut child = Command::new(&team)
            .args(["jira-description", mode])
            .stdin(Stdio::piped())
            .stdout(Stdio::piped())
            .spawn()
            .unwrap();
        child
            .stdin
            .take()
            .unwrap()
            .write_all(data.as_bytes())
            .unwrap();
        let out = child.wait_with_output().unwrap();
        assert!(out.status.success());
        String::from_utf8(out.stdout).unwrap()
    };
    let forged = input.replace("Požadavky na aplikaci", "Cizí sekce");
    assert_eq!(
        call(
            "originals",
            &format!(r#"{{"issue":{input},"subtask":{forged}}}"#)
        )
        .trim(),
        r#"{"issue":true,"subtask":false}"#
    );
    let plan = call("plan", input);
    assert!(
        plan.contains("\"kept\"") && plan.contains("Původní text") && !plan.contains("Nové zadání")
    );
    assert!(call("plan", &forged).contains("\"error\""));
    for key in ["--help", "AB-1,AB-2", "AB-1\nAB-2"] {
        let out = Command::new(&team)
            .env("PATH", "")
            .args(["jira-rewrite", "skills", "--", "fingerprint", key])
            .output()
            .unwrap();
        assert_eq!(out.status.code(), Some(1));
        assert!(out.stdout.is_empty());
    }
}

#[test]
fn comment_guards_protect_replies_and_refuse_incomplete_inputs() {
    let binary = std::env::home_dir()
        .unwrap()
        .join(".local/bin/ai-review-engine");
    let run = |args: &[&str], data: &str| {
        let mut child = Command::new(&binary)
            .arg("comment-replies")
            .args(args)
            .stdin(Stdio::piped())
            .stdout(Stdio::piped())
            .spawn()
            .unwrap();
        child
            .stdin
            .take()
            .unwrap()
            .write_all(data.as_bytes())
            .unwrap();
        child.wait_with_output().unwrap()
    };
    let gh = ["github-guard", "--", "bot", "1"];
    let rows = r#"[{"user":{"login":"bot"},"id":1,"body":"<!-- cr-comment:actor=bot -->"},{"user":{"login":"pat"},"id":2,"body":"&commat;bot"}]"#;
    assert_eq!(run(&gh, rows).stdout, b"reply\n");
    assert_eq!(
        run(&gh, &rows.replace("&commat;bot", "other")).stdout,
        b"clear\n"
    );
    assert!(!run(&gh, &rows.replace(":2", ":1")).status.success());
    let jira = ["jira-guard", "--", "bot", "abcdef1234567890", "1"];
    let rows = r#"[{"author":{"accountId":"bot"},"id":"1","body":"_cr-comment:actor=abcdef1234567890_"},{"author":{"accountId":"pat"},"id":"2","body":{"type":"doc","content":[{"type":"inlineCard","attrs":{"url":"https://example.invalid/?focusedCommentId=1"}}]}}]"#;
    assert_eq!(run(&jira, rows).stdout, b"reply\n");
    assert!(
        !run(&jira, &rows.replace("content", "missing"))
            .status
            .success()
    );
    assert_eq!(
        run(&["mentions"], "\0@b\0ot <b>").stdout,
        "�@b�ot <b>\n".as_bytes()
    );
}

#[test]
fn merged_comment_requires_the_complete_url_and_preserves_operator_lines() {
    let dir = Project(std::env::temp_dir().join(format!("merge-plan-{}", std::process::id())));
    fs::create_dir(&dir.0).unwrap();
    let binary = std::env::home_dir().unwrap().join(".local/bin/ai-team");
    fs::write(dir.0.join("plan"),r#"{"comments":[{"id":"1","body":"14 findings https://example.test/7.","operatorLines":["Keep this note"]}],"merge":["1"]}"#).unwrap();
    let check = |text: &str| {
        fs::write(dir.0.join("body"), text).unwrap();
        Command::new(&binary)
            .current_dir(&dir.0)
            .args(["merge-plan", ".", "--", "coverage", "plan", "body"])
            .output()
            .unwrap()
    };
    assert!(
        check("Keep   this note\n14 findings https://example.test/7")
            .status
            .success()
    );
    let short = check("14 findings https://else.test/7");
    assert_eq!(short.status.code(), Some(6));
    let msg = String::from_utf8(short.stdout).unwrap();
    assert!(msg.contains("missing: https://example.test/7"));
    assert!(msg.contains("missing line: Keep this note"));
    assert_eq!(
        check("<!-- cr-comment:actor=bot -->").status.code(),
        Some(9)
    );
}

#[test]
fn comment_cleanup_refuses_protected_ids_and_option_like_data_before_io() {
    let bin = std::env::home_dir().unwrap().join(".local/bin/ai-team");
    for (tracker, item) in [
        ("github", "https://github.com/x/y/issues/5"),
        ("jira", "AB-1"),
    ] {
        for (id, code) in [("11", 4), ("0", 1), ("--help", 1), ("12\n13", 1)] {
            let out = Command::new(&bin)
                .env("PATH", "")
                .args([
                    "delete-comment",
                    "absent",
                    "--",
                    tracker,
                    "--review-merge",
                    item,
                    id,
                    "11",
                ])
                .output()
                .unwrap();
            assert_eq!(out.status.code(), Some(code), "{out:?}");
            assert!(out.stdout.is_empty());
        }
    }
}

#[test]
fn wide_merge_refuses_an_unpinned_candidate_and_an_unbound_update_offline() {
    let dir = Project(std::env::temp_dir().join(format!("wide-merge-{}", std::process::id())));
    fs::create_dir(&dir.0).unwrap();
    let bin = std::env::home_dir().unwrap().join(".local/bin/ai-team");
    let run = |args: &[&str]| {
        Command::new(&bin)
            .current_dir(&dir.0)
            .env("PATH", "")
            .args(["wide-merge", "skills"])
            .args(args)
            .output()
            .unwrap()
    };
    fs::write(dir.0.join("candidate"), r#"{"kind":"pr","number":5}"#).unwrap();
    let pre = run(&[
        "preflight",
        "--candidate",
        "candidate",
        "--output",
        "bundle",
    ]);
    assert!(pre.status.success(), "{pre:?}");
    let doc = fs::read_to_string(dir.0.join("bundle")).unwrap();
    assert!(doc.contains(r#""reason":"candidate-unpinned""#) && doc.contains(r#""wide":null"#));
    let out = run(&[
        "update",
        "--bundle",
        "bundle",
        "--row",
        "candidate",
        "--decision",
        "candidate",
    ]);
    assert!(out.status.success());
    assert_eq!(out.stdout, b"{\"result\":\"human-needed\"}\n");
}

#[test]
fn review_artifact_does_not_expose_private_fields_when_github_is_unavailable() {
    let dir = Project(std::env::temp_dir().join(format!("review-artifact-{}", std::process::id())));
    fs::create_dir(&dir.0).unwrap();
    let bin = std::env::home_dir().unwrap().join(".local/bin/ai-team");
    let shared = fs::canonicalize("commands/_shared").unwrap();
    let input = r#"{"repo":"o/r","pr":"7","sha":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa","roundId":"12345678-1234-1234-1234-123456789012","version":1,"body":"Summary\n\n<!-- cr-review-meta\nSECRET\n-->","findings":["SECRET"],"areas":[],"changes":[],"scenarios":[]}"#;
    fs::write(dir.0.join("review.json"), input).unwrap();
    let run = |manifest: &str, hash: &str| {
        let out = Command::new(&bin)
            .current_dir(&dir.0)
            .env("PATH", "")
            .args(["review-artifact", "--"])
            .arg(&shared)
            .args(["review.json", manifest, hash])
            .output()
            .unwrap();
        assert_eq!(out.status.code(), Some(1), "{out:?}");
        assert!(out.stdout.is_empty());
        assert!(!String::from_utf8_lossy(&out.stderr).contains("SECRET"));
    };
    let report = dir.0.join("code-review.md");
    run("review.json", "wrong");
    assert!(!report.exists());
    run("", "");
    let body = fs::read_to_string(&report).unwrap();
    assert!(body.contains("Summary") && body.contains("CR v1"));
    assert!(!body.contains("SECRET") && !body.contains("cr-review-meta"));
    fs::write(&report, "existing").unwrap();
    run("", "");
    assert_eq!(fs::read_to_string(report).unwrap(), "existing");
}

#[test]
fn review_context_requires_an_explicit_jira_choice_and_current_head() {
    let dir = Project(std::env::temp_dir().join(format!("review-context-{}", std::process::id())));
    fs::create_dir(&dir.0).unwrap();
    let bin = std::env::home_dir().unwrap().join(".local/bin/ai-team");
    fs::write(dir.0.join("pr.json"),r#"{"url":"https://github.com/o/r/pull/7","headRefOid":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa","comments":[],"reviews":[],"reviewCommentsComplete":true,"reviewComments":[]}"#).unwrap();
    for (args, code) in [(&["pr.json"][..], 2), (&["pr.json", "--no-jira"][..], 1)] {
        let out = Command::new(&bin)
            .current_dir(&dir.0)
            .env("PATH", "")
            .arg("review-context")
            .args(args)
            .output()
            .unwrap();
        assert_eq!(out.status.code(), Some(code), "{out:?}");
        assert!(out.stdout.is_empty());
    }
}

#[test]
fn old_findings_must_be_outside_the_changed_lines_of_the_pinned_revision() {
    let dir = Project(std::env::temp_dir().join(format!("review-proof-{}", std::process::id())));
    fs::create_dir(&dir.0).unwrap();
    dir.git(&["init", "-q"]);
    let head = || {
        let out = Command::new("git")
            .current_dir(&dir.0)
            .args(["rev-parse", "HEAD"])
            .output()
            .unwrap();
        assert!(out.status.success());
        String::from_utf8(out.stdout).unwrap().trim().to_owned()
    };
    fs::write(dir.0.join("file"), "one\ntwo\nthree\n").unwrap();
    dir.git(&["add", "file"]);
    dir.git(&["commit", "--no-gpg-sign", "-qm", "baseline"]);
    let base = head();
    fs::write(dir.0.join("file"), "one\nnew\nthree\n").unwrap();
    dir.git(&["commit", "--no-gpg-sign", "-qam", "change"]);
    let current = head();
    let bin = std::env::home_dir().unwrap().join(".local/bin/ai-team");
    for (line, allowed) in [("1", true), ("2", false), ("3", true), ("4", false)] {
        let result = Command::new(&bin)
            .current_dir(&dir.0)
            .args([
                "whole-project-proof",
                ".",
                "--",
                "outside-diff",
                &base,
                &current,
                "file",
                line,
            ])
            .output()
            .unwrap();
        assert_eq!(result.status.success(), allowed, "{line}: {result:?}");
    }
}

#[cfg(unix)]
#[test]
fn attachment_gate_promotes_only_the_verified_image() {
    use std::os::unix::fs::PermissionsExt;
    let p = Project(std::env::temp_dir().join(format!("scan-attachments-{}", std::process::id())));
    fs::create_dir(&p.0).unwrap();
    let quarantine = p.0.join("_quarantine");
    fs::create_dir(&quarantine).unwrap();
    let png: &[u8] = &[
        137, 80, 78, 71, 13, 10, 26, 10, 0, 0, 0, 13, 73, 72, 68, 82, 0, 0, 0, 1, 0, 0, 0, 1, 8, 6,
        0, 0, 0, 31, 21, 196, 137, 0, 0, 0, 10, 73, 68, 65, 84, 120, 156, 99, 0, 1, 0, 0, 5, 0, 1,
        13, 10, 45, 178, 0, 0, 0, 0, 73, 69, 78, 68, 174, 66, 96, 130,
    ];
    let poly = [png, b"<script>evil()</script>"].concat();
    let mut entries = Vec::new();
    for (name, data) in [
        ("ok.png", png),
        ("active.svg", b"<svg><script>alert(1)</script></svg>"),
        ("page.html", b"<html><script>1</script></html>"),
        ("poly.png", poly.as_slice()),
        ("changed.png", png),
    ] {
        let path = quarantine.join(name);
        fs::write(&path, data).unwrap();
        fs::set_permissions(&path, fs::Permissions::from_mode(0o600)).unwrap();
        let digest = if name == "changed.png" {
            r#","sha256":"wrong""#
        } else {
            ""
        };
        entries.push(format!(
            r#"{{"name":"{name}","status":"downloaded","localPath":"{}"{digest}}}"#,
            path.display()
        ));
    }
    let manifest = p.0.join("attachments-manifest.json");
    fs::write(
        &manifest,
        format!(r#"{{"attachments":[{}]}}"#, entries.join(",")),
    )
    .unwrap();
    fs::set_permissions(&manifest, fs::Permissions::from_mode(0o600)).unwrap();
    let bin = std::env::home_dir()
        .unwrap()
        .join(".local/bin/ai-agent-policy");
    let mut scan = Command::new(bin);
    scan.arg("scan-attachments").arg(&p.0);
    assert!(scan.status().unwrap().success());
    let safe = p.0.join("safe");
    assert_eq!(fs::read_dir(&safe).unwrap().count(), 1);
    assert_eq!(fs::read(safe.join("ok.png")).unwrap(), png);
    assert_eq!(
        fs::metadata(safe.join("ok.png"))
            .unwrap()
            .permissions()
            .mode()
            & 0o777,
        0o600
    );
    assert!(
        Command::new("jq")
            .args([
                "-e",
                r#"[.attachments[].status] == ["pass","block","block","block","block"]"#
            ])
            .arg(&manifest)
            .status()
            .unwrap()
            .success()
    );
    assert!(!scan.status().unwrap().success());
}

#[test]
fn bugsnag_commands_reject_bad_targets_and_missing_credentials_before_io() {
    let bin = std::env::home_dir().unwrap().join(".local/bin/ai-team");
    for (args, expected) in [
        (&["bugsnag-load", "org/project/abcd"][..], 2),
        (&["bugsnag-load", "--events", "0", "org/project/abcd"], 1),
        (
            &[
                "bugsnag-load",
                "https://example.invalid/org/project/errors/abcd",
            ],
            1,
        ),
        (
            &[
                "bugsnag-publish",
                "skills",
                "--comment-id",
                "../other",
                "org/project/abcd",
                "-",
            ],
            1,
        ),
        (
            &[
                "bugsnag-publish",
                "skills",
                "--review-report",
                "org/project/abcd",
                "-",
            ],
            2,
        ),
        (
            &["issue-context", "bugsnag", "native", "org/project/abcd"],
            3,
        ),
    ] {
        let out = Command::new(&bin)
            .env_clear()
            .env("PATH", "")
            .args(args)
            .stdin(Stdio::null())
            .output()
            .unwrap();
        assert_eq!(out.status.code(), Some(expected), "{args:?} {out:?}");
        assert!(out.stdout.is_empty());
    }
}

#[cfg(unix)]
#[test]
fn contribution_policy_distinguishes_own_fork_and_unverified_guides() {
    let dir = Project(std::env::temp_dir().join(format!("contribution-{}", std::process::id())));
    fs::create_dir(&dir.0).unwrap();
    let source = dir.0.join("gh.rs");
    fs::write(&source,r##"
fn main(){
 let args:Vec<_>=std::env::args().collect();
 if args[1]=="repo"{
 match args[3].to_lowercase().as_str(){
 "mine/repo"=>println!("ADMIN"),"shared/repo"=>println!("WRITE"),"err/repo"=>std::process::exit(1),_=>println!("READ")}
 return
 }
 match args.last().unwrap().as_str(){
 "repos/upstream/strict/contents/CONTRIBUTING.md"=>println!("# Contributing\n\nRun the tests before you push.\n\nA pull request whose description an AI wrote\nis closed. Write the description yourself."),
 "repos/upstream/strict/contents/.github/PULL_REQUEST_TEMPLATE.md"=>println!("template"),
 "repos/upstream/lenient/contents/CONTRIBUTING.md"=>println!("Follow the [Code of Conduct](https://www.contributor-covenant.org/version/2/1/code_of_conduct/)."),
 "repos/upstream/linked/contents/.github/CONTRIBUTING.md"=>println!("# Contribution Guide\n\nThe contributing guide can be found in the [documentation](https://example.com/docs/contributions)."),
 s if s.starts_with("repos/upstream/broken/")=>std::process::exit(1),
 _=>{eprintln!("HTTP 404");std::process::exit(1)}
 }
}
"##).unwrap();
    assert!(
        Command::new("rustc")
            .arg(source)
            .arg("-o")
            .arg(dir.0.join("gh"))
            .status()
            .unwrap()
            .success()
    );
    let policy = std::env::home_dir()
        .unwrap()
        .join(".local/bin/ai-agent-policy");
    let run = |repo: &str, options: &[&str], code: i32| {
        let out = Command::new(&policy)
            .env_clear()
            .env("PATH", &dir.0)
            .current_dir(&dir.0)
            .args(["contribution-policy", "--base", repo])
            .args(options)
            .output()
            .unwrap();
        assert_eq!(out.status.code(), Some(code), "{out:?}");
        String::from_utf8(out.stdout).unwrap()
    };
    for repo in ["mine/repo", "shared/repo", "Mine/Repo"] {
        assert_eq!(
            run(repo, &["--head", &repo.to_lowercase()], 0),
            "repository=own\nreason=push-access\nai-policy=not-checked\n"
        );
    }
    assert!(run("shared/repo", &["--fork"], 0).contains("reason=fork-pull-request"));
    assert_eq!(
        run("upstream/strict", &["--head", "mine/fork"], 0),
        "repository=foreign\nreason=fork-pull-request\nai-policy=restricts\npolicy-source=CONTRIBUTING.md:5|A pull request whose description an AI wrote\npr-template=.github/PULL_REQUEST_TEMPLATE.md\n"
    );
    assert_eq!(
        run("upstream/lenient", &[], 0),
        "repository=foreign\nreason=no-push-access\nai-policy=none\n"
    );
    let broken = run("upstream/broken", &[], 0);
    assert!(broken.contains("ai-policy=unknown\nnot-verified="));
    for folder in ["", ".github/", "docs/"] {
        for name in ["CONTRIBUTING.md", "PULL_REQUEST_TEMPLATE.md"] {
            assert!(broken.contains(&format!("not-verified={folder}{name} — the read failed")));
        }
    }
    let linked = run("upstream/linked", &[], 0);
    assert!(linked.contains("ai-policy=unknown\nnot-verified=.github/CONTRIBUTING.md:3 — the guide links to a contribution guide outside the repository: https://example.com/docs/contributions"));
    assert!(run("err/repo", &[], 4).is_empty());
    assert!(run("../repo", &[], 2).is_empty());
}

#[test]
#[cfg(unix)]
fn screenshot_evidence_is_bound_to_approval_and_untracked_run_state() {
    let dir = Project(std::env::temp_dir().join(format!("shot-{}", std::process::id())));
    fs::create_dir_all(dir.0.join(".codex/run")).unwrap();
    dir.git(&["init", "-q"]);
    let file = ".codex/run/demo.screenshot-evidence.json";
    let data = r#"{"reviewed_head":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa","captures":[]}"#;
    let digest = "2494527a6c3cb5e9e572fe9423d217ab955e3cb006f5e6b62d0ce3a2f3735c21";
    fs::write(dir.0.join(file), data).unwrap();
    let policy = std::env::home_dir()
        .unwrap()
        .join(".local/bin/ai-agent-policy");
    let run = || {
        Command::new(&policy)
            .current_dir(&dir.0)
            .args(["screenshot-guard", "evidence", file, "demo", digest])
            .output()
            .unwrap()
    };
    let first = run();
    assert!(first.status.success(), "{first:?}");
    let response = String::from_utf8(first.stdout).unwrap();
    assert!(response.contains("\"approved\":[]"));
    assert!(response.contains("\"refused\":[]"));
    fs::write(dir.0.join(file), format!("{data}\n")).unwrap();
    assert_eq!(run().status.code(), Some(1));
    fs::write(dir.0.join(file), data).unwrap();
    dir.git(&["add", "-f", file]);
    assert_eq!(run().status.code(), Some(1));
}

#[test]
#[cfg(unix)]
fn documentation_sync_allows_only_a_scoped_draft() {
    let dir = Project(std::env::temp_dir().join(format!("documentation-{}", std::process::id())));
    let repo = Project(dir.0.join("repo"));
    fs::create_dir_all(&repo.0).unwrap();
    repo.git(&["init", "-q"]);
    fs::write(repo.0.join("README.md"), "Before").unwrap();
    repo.git(&["add", "README.md"]);
    repo.git(&["commit", "-qm", "init"]);
    let findings = dir.0.join("findings.json");
    fs::write(&findings,r#"[{"documentation":{"path":"README.md"},"implementation":{"path":"source.rs","line":2}}]"#).unwrap();
    let policy = std::env::home_dir()
        .unwrap()
        .join(".local/bin/ai-agent-policy");
    let run = |phase: &str, code: i32, expected: &str| {
        let out = Command::new(&policy)
            .current_dir(&repo.0)
            .args([
                "documentation-sync",
                phase,
                "--base",
                "HEAD",
                "--scope",
                "README.md",
                "--findings",
            ])
            .arg(&findings)
            .output()
            .unwrap();
        assert_eq!(out.status.code(), Some(code), "{out:?}");
        assert!(
            String::from_utf8_lossy(&out.stdout).contains(expected),
            "{out:?}"
        );
    };
    run("preflight", 0, "status=repair");
    fs::write(repo.0.join("README.md"), "After").unwrap();
    run("final", 0, "pr_action=draft");
    fs::write(repo.0.join("source.rs"), "outside scope").unwrap();
    run("final", 3, "pr_action=none");
}

#[test]
#[cfg(unix)]
fn collect_findings_filters_pending_and_forged_records_and_preserves_history() {
    let dir = Project(std::env::temp_dir().join(format!("collect-{}", std::process::id())));
    fs::create_dir(&dir.0).unwrap();
    let report = r#"# Code Review\n\n**Status:** needs-fix\n**Counts:** Critical 1 · Moderate 0\n**Reviewed revision:** 1111111111111111111111111111111111111111\n**Last updated:** 2026-10-01T10:00:00Z\n\n## Technical Review\n\n## Findings\n\n### 🔴 Critical 1. A finding\n\n- **Location:** `app/Actions/ListOrders.php:4`\n- **Rule:** `@rules/code-review/core-analysis.md#n-plus-one-queries`\n- **Impact:** One query per order.\n- **Faulty Example:** `$orders->each(fn ($o) => $o->items);`\n- **Expected behavior:** one query.\n- **Test hint:** feature test.\n- **Suggested fix:** `$orders->load('items');`\n"#;
    let input = dir.0.join("pr.json");
    let store = dir.0.join("records.jsonl");
    let payload=r#"{"kind":"pr","number":7,"repo":{"nameWithOwner":"acme/shop"},"comments":[{"author":"owner","authorAssociation":"OWNER","body":"REPORT\n<!-- cr-comment:actor=owner -->"},{"author":"eve","authorAssociation":"MEMBER","body":"REPORT\n<!-- cr-comment:actor=owner -->"},{"author":"owner","authorAssociation":"NONE","body":"REPORT\n<!-- cr-comment:actor=owner -->"}],"reviews":[{"author":"owner","authorAssociation":"OWNER","state":"PENDING","body":"REPORT\n<!-- cr-comment:actor=owner -->"},{"author":"owner","authorAssociation":"OWNER","state":"COMMENTED","body":"REPORT\n<!-- cr-comment:actor=owner -->"},{"author":"owner","authorAssociation":"OWNER","state":"COMMENTED","body":"<!-- cr-review-meta\n# Code Review\n\n**Status:** clean\n**Counts:** Critical 0 · Moderate 0\n**Reviewed revision:** 2222222222222222222222222222222222222222\n**Last updated:** 2026-10-02T10:00:00Z\n\n## TL;DR\n\n- Fixed.\n-->\n<!-- cr-comment:actor=owner -->"}]}"#.replace("REPORT",report);
    fs::write(&input, payload).unwrap();
    let run = || {
        Command::new(
            std::env::home_dir()
                .unwrap()
                .join(".local/bin/ai-review-engine"),
        )
        .args(["collect-findings", "skills", "--loaded"])
        .arg(&input)
        .arg("--store")
        .arg(&store)
        .output()
        .unwrap()
    };
    let out = run();
    assert!(out.status.success(), "{out:?}");
    let summary = String::from_utf8(out.stdout).unwrap();
    for field in [r#""collected":2"#, r#""reports":3"#, r#""refused":1"#] {
        assert!(summary.contains(field), "{summary} {:?}", out.stderr);
    }
    let stored = fs::read_to_string(&store).unwrap();
    assert!(stored.contains("\"status\":\"resolved\""), "{stored}");
    assert!(run().status.success());
    assert_eq!(fs::read_to_string(&store).unwrap(), stored);
    let state = dir.0.join("state.json");
    let recurrence = |flags: &[&str]| {
        Command::new(
            std::env::home_dir()
                .unwrap()
                .join(".local/bin/ai-review-engine"),
        )
        .args(["recurrence", "skills", "--store"])
        .arg(&store)
        .args(flags)
        .output()
        .unwrap()
    };
    let analyze = |flags: &[&str]| {
        let out = recurrence(flags);
        assert!(out.status.success(), "{out:?}");
        String::from_utf8(out.stdout).unwrap()
    };
    let flags = [
        "--state",
        state.to_str().unwrap(),
        "--threshold",
        "2",
        "--window-days",
        "90",
    ];
    assert!(analyze(&flags).contains("\"recurrences\":[]"));
    let single = analyze(&["--patterns"]);
    assert!(single.contains("\"memory_recurrences\":[{"), "{single}");
    assert!(single.contains("\"recurrences\":[]"));
    let second = fs::read_to_string(&input)
        .unwrap()
        .replace("\"number\":7", "\"number\":8");
    fs::write(&input, second).unwrap();
    assert!(run().status.success());
    let pair = analyze(&flags);
    assert!(pair.contains("\"prs\":2"), "{pair}");
    assert!(pair.contains("\"processed\":1"));
    let previous = fs::read(&state).unwrap();
    let repeated = analyze(&flags);
    assert!(repeated.contains("\"processed\":0"));
    assert!(repeated.contains("\"recurrences\":[]"));
    assert_eq!(fs::read(&state).unwrap(), previous);
    // The extractor also accepts positive whole numbers in decimal notation.
    let integers = fs::read_to_string(&store).unwrap();
    let decimals = integers
        .replace(r#""pr":7,"#, r#""pr":7.0,"#)
        .replace(r#""pr":8,"#, r#""pr":8.0,"#);
    assert!(decimals.contains(r#""pr":7.0,"#) && decimals.contains(r#""pr":8.0,"#));
    fs::write(&store, &decimals).unwrap();
    let decimal_pair = analyze(&["--threshold", "2", "--window-days", "90"]);
    assert!(decimal_pair.contains(r#""prs":2"#), "{decimal_pair}");
    assert_eq!(fs::read_to_string(&store).unwrap(), decimals);
    // Two spellings of a single PR must never trigger the two-PR threshold.
    for (second, expected) in [
        ("18446744073709551615.0", false),
        ("18446744073709551614.0", true),
    ] {
        let large = integers
            .replace(r#""pr":7,"#, r#""pr":18446744073709551615,"#)
            .replace(r#""pr":8,"#, &format!(r#""pr":{second},"#));
        fs::write(&store, &large).unwrap();
        let report = analyze(&["--threshold", "2", "--window-days", "90"]);
        assert_eq!(report.contains(r#""prs":2"#), expected, "{report}");
        assert_eq!(fs::read_to_string(&store).unwrap(), large);
    }
    let malformed = integers.replace(r#""pr":7,"#, r#""pr":{"$serde_json::private::Number":"7"},"#);
    fs::write(&store, &malformed).unwrap();
    assert_eq!(recurrence(&flags).status.code(), Some(3));
    assert_eq!(fs::read_to_string(&store).unwrap(), malformed);
    assert_eq!(fs::read(&state).unwrap(), previous);
    fs::write(&store, "invalid").unwrap();
    assert_eq!(run().status.code(), Some(3));
    assert_eq!(fs::read_to_string(&store).unwrap(), "invalid");
}

#[cfg(unix)]
#[test]
fn feedback_reuses_the_canonical_store_and_refuses_incomplete_searches() {
    use std::os::unix::fs::PermissionsExt;
    let dir = Project(std::env::temp_dir().join(format!("feedback-{}", std::process::id())));
    fs::create_dir(&dir.0).unwrap();
    let source = dir.0.join("gh.rs");
    fs::write(&source,r##"
fn main() {
    let args:Vec<_>=std::env::args().skip(1).collect();
    if args==["repo","view","old/name","--json","nameWithOwner","--jq",".nameWithOwner"] {
        println!("Acme/Shop");
    } else {
        assert_eq!(&args[..5],["api","-X","GET","search/issues","--paginate"]);
        assert!(args.contains(&"q=repo:Acme/Shop is:issue in:body \"prevention-proposal\"".to_string()));
        print!("{}", std::env::var("PAGES").unwrap());
    }
}
"##).unwrap();
    assert!(
        Command::new("rustc")
            .arg(source)
            .arg("-o")
            .arg(dir.0.join("gh"))
            .status()
            .unwrap()
            .success()
    );
    let team = std::env::home_dir().unwrap().join(".local/bin/ai-team");
    let store = dir.0.join("records");
    let run = |args: &[&str], pages: &str| {
        Command::new(&team)
            .args(["feedback", "skills"])
            .args(args)
            .env(
                "PATH",
                format!("{}:{}", dir.0.display(), std::env::var("PATH").unwrap()),
            )
            .env("PAGES", pages)
            .output()
            .unwrap()
    };
    let lookup = ["lookup", "--key", "Acme/Shop:quality:repeat"];
    let first = r#"{"total_count":2,"incomplete_results":false,"items":[{"number":1}]}"#;
    let second = r#"{"total_count":2,"incomplete_results":false,"items":[{"number":2,"html_url":"https://github.com/Acme/Shop/issues/2","state":"open","author_association":"OWNER","body":"<!-- prevention-proposal:key=Acme/Shop:quality:repeat -->"}]}"#;
    for pages in [
        first.to_string(),
        format!("{first}{first}"),
        format!("{first}{}", second.replace("false", "true")),
    ] {
        let out = run(&lookup, &pages);
        assert_eq!(out.status.code(), Some(3), "{out:?}");
        assert!(out.stdout.is_empty());
    }
    let out = run(&lookup, &format!("{first}{second}"));
    assert!(out.status.success(), "{out:?}");
    assert!(
        String::from_utf8(out.stdout)
            .unwrap()
            .contains(r#""action":"update""#)
    );
    let input = dir.0.join("report.md");
    fs::write(&input, "# Code Review\n\n**Status:** clean\n**Counts:** Critical 0 · Moderate 0\n**Reviewed revision:** 1111111111111111111111111111111111111111\n**Last updated:** 2026-10-01T10:00:00Z\n\n## Technical Review\n\n## Findings\n\nNo findings.\n").unwrap();
    let path = store.to_str().unwrap();
    let out = run(
        &[
            "record",
            "--dir",
            path,
            "--pr-url",
            "https://github.com/old/name/pull/7",
            "--input",
            input.to_str().unwrap(),
        ],
        "",
    );
    assert!(out.status.success(), "{out:?}");
    assert_eq!(
        fs::metadata(&store).unwrap().permissions().mode() & 0o077,
        0
    );
    let pr = store.join("pr-acme--shop--7.jsonl");
    assert!(pr.is_file());
    let analyze = ["analyze", "--dir", path];
    let out = run(&analyze, "");
    assert!(out.status.success(), "{out:?}");
    let report = store.join("report.json");
    assert_eq!(fs::read(&report).unwrap(), out.stdout);
    fs::write(pr, "invalid").unwrap();
    assert_eq!(run(&analyze, "").status.code(), Some(3));
    assert_eq!(fs::read(report).unwrap(), out.stdout);
}

#[test]
fn validate_round_security_before_reusing_evidence() {
    let dir = Project(std::env::temp_dir().join(format!("round-security-{}", std::process::id())));
    fs::create_dir(&dir.0).unwrap();
    let file = dir.0.join("round.jsonl");
    let row = r#"{"schema":2,"finding_id":"r-0123456789abcdef","repo":"acme/shop","pr":7.0,"revision":"abcdef0","time":"2026-01-02T03:04:05Z","severity":"medium","category":"quality","cause_key":"repeat","file":"a.rs","line":2,"description":"review","impact":"block","evidence":"proof","recommendation":"fix","security":true,"status":"confirmed","security_assessment":"met","splinter_provenance":"splinter","s1":{"result":"met","evidence":"guard"},"s2":{"result":"unknown","evidence":null},"s3":{"result":"not-met","evidence":"checked"}}"#;
    let run = |data: &str, flags: &[&str]| {
        fs::write(&file, data).unwrap();
        let out = Command::new(
            std::env::home_dir()
                .unwrap()
                .join(".local/bin/ai-review-engine"),
        )
        .arg("validate-records")
        .args(flags)
        .arg("--")
        .arg(&file)
        .output()
        .unwrap();
        assert_eq!(fs::read_to_string(&file).unwrap(), data);
        out
    };
    let valid = run(row, &[]);
    assert!(valid.status.success(), "{valid:?}");
    assert_eq!(valid.stdout, b"{\"valid\":true,\"records\":1}\n");
    assert_eq!(run(row, &["--history"]).status.code(), Some(3));
    for data in [
        row.replace("7.0", r#"{"$serde_json::private::Number":"7"}"#),
        row.replace(r#""schema":2"#, r#""schema":{"\u0024serde_json::private::Number":"2"}"#),
        format!("{row}\n{row}\n"),
        row.replace("confirmed", "dismissed"),
        row.replace("\"guard\"", "null"),
        row.replace("\"splinter\"", "\"unknown\""),
        row.replace("\"security\":true", "\"security\":false"),
    ] {
        let out = run(&data, &[]);
        assert_eq!(out.status.code(), Some(3), "{out:?}");
        assert!(out.stdout.is_empty());
    }
}

#[test]
#[cfg(unix)]
fn extract_review_preserves_history_round_identity_and_evidence() {
    let dir = Project(std::env::temp_dir().join(format!("extract-review-{}", std::process::id())));
    fs::create_dir(&dir.0).unwrap();
    let input = dir.0.join("report.md");
    let store = dir.0.join("store.jsonl");
    let report = r#"# Code Review

**Status:** needs-fix
**Counts:** Critical 0 · Moderate 1
**Reviewed revision:** 1111111111111111111111111111111111111111
**Last updated:** 2026-10-01T12:00:00+02:00

## Technical Review

## Findings

### 🔴 Moderate 1. Two writes

- **Location:** src/Action.rs:13
- **Rule:** @rules/code-review/general.md#retry
- **Impact:** Duplicates
- **Faulty Example:** Bad example
- **Expected behavior:** One write
- **Test hint:** check
- **Suggested fix:** Use an atomic write.
- **Evidence:** logic-trace — src/Action.rs:13 duplicate.

"#;
    let run = |source: &str, flags: &[&str], save: bool, code: i32| {
        fs::write(&input, source).unwrap();
        let mut cmd = Command::new(std::env::home_dir().unwrap().join(".local/bin/ai-review-engine"));
        cmd.arg("extract-findings");
        cmd.args(flags).args(["--repo", "acme/shop", "--pr", "7", "--input"]).arg(&input);
        if save {
            cmd.arg("--store").arg(&store);
        }
        let out = cmd.output().unwrap();
        assert_eq!(out.status.code(), Some(code), "{out:?}");
        if code != 0 {
            assert!(out.stdout.is_empty());
        }
        String::from_utf8(out.stdout).unwrap()
    };
    let history = run(report, &[], false, 0);
    assert!(history.contains("f-5fb20f9633293e19") && history.contains("d3956a7bb9653bd1"));
    assert!(history.contains("2026-10-01T10:00:00Z"));
    let round = run(report, &["--round"], false, 0);
    assert!(round.contains("r-e4811c921878b3bc") && round.contains("logic-trace"));
    let moved = report.replace("Two writes", "Repeated write").replace(":13", ":41");
    assert_eq!(run(&moved, &[], false, 0), history);
    assert!(run(&moved, &["--round"], false, 0).contains("r-e4811c921878b3bc"));
    let changed = report.replace("Action.rs", "Other.rs");
    assert!(!run(&changed, &["--round"], false, 0).contains("r-e4811c921878b3bc"));
    let no_proof = report.split("- **Evidence:**").next().unwrap();
    run(no_proof, &["--round"], false, 3);
    assert_eq!(run(no_proof, &[], false, 0), history);
    run(report, &[], true, 0);
    let reference = fs::read_to_string("skills/code-review/references/finding-records.md").unwrap();
    let table = reference.split_once("## The record").unwrap().1.split_once("## The fingerprint").unwrap().0;
    let mut keys: Vec<_> = table.lines()
        .filter_map(|line| line.strip_prefix("| `"))
        .flat_map(|line| line.split_once('|').unwrap().0.trim().trim_end_matches('`').split("`, `"))
        .collect();
    keys.sort_unstable();
    assert_eq!(keys.len(), 17);
    let actual = Command::new("jq").args(["-r", "keys[]"]).arg(&store).output().unwrap();
    assert!(actual.status.success());
    assert_eq!(String::from_utf8(actual.stdout).unwrap().lines().collect::<Vec<_>>(), keys);
    let before = fs::read(&store).unwrap();
    run(&format!("{report}\n- **Rule:** repeated"), &[], true, 3);
    assert_eq!(fs::read(&store).unwrap(), before);
    // An existing store records a leap second as the next UTC minute.
    fs::write(&store, history.replace("2026-10-01T10:00:00Z", "2017-01-01T00:00:00Z")).unwrap();
    let stronger = report.replace("2026-10-01T12:00:00+02:00", "2016-12-31T23:59:60Z")
        .replace("Critical 0 · Moderate 1", "Critical 1 · Moderate 0")
        .replace("Moderate 1.", "Critical 1.");
    let summary = run(&stronger, &[], true, 0);
    assert!(summary.contains(r#""updated":1"#), "{summary}");
    let updated = fs::read_to_string(&store).unwrap();
    assert!(updated.contains(r#""severity":"critical""#));
    assert!(updated.contains("2017-01-01T00:00:00Z"));
}

#[test]
fn native_publication_checks_both_header_lines_and_the_exact_decision_rows() {
    let dir = Project(std::env::temp_dir().join(format!("known-{}", std::process::id())));
    fs::create_dir(&dir.0).unwrap();
    let engine = std::env::home_dir()
        .unwrap()
        .join(".local/bin/ai-review-engine");
    let file = dir.0.join("report.md");
    let state = dir.0.join("state.json");
    let verdict = "**Merge verdict:** yes — assignment met: yes · open Critical: 0";
    let security = "**Security assessment:** untrusted data: reviewed · public exposure: none · regression test: not required · automatic rule: none";
    let url = "https://github.com/o/r/issues/1";
    let digest = "f".repeat(64);
    let known = format!(
        "**Review decisions:** {digest}\n\n## Known points\n\n1. **Security point** — **Linked issue:** {url}"
    );
    let valid =
        format!("{verdict}\n{security}\n**Security findings:** 1 total · 0 blocking\n{known}\n");
    let check = |body: &str, code| {
        fs::write(&file, body).unwrap();
        let out = Command::new(&engine)
            .args(["check-header", "--file"])
            .arg(&file)
            .output()
            .unwrap();
        assert_eq!(out.status.code(), Some(code), "{out:?}");
        let mut jq = Command::new("jq")
            .args([
                "-e",
                if code == 0 {
                    ".valid == true and .problems == []"
                } else {
                    ".valid == false and (.problems | length > 0)"
                },
            ])
            .stdin(Stdio::piped())
            .stdout(Stdio::null())
            .spawn()
            .unwrap();
        jq.stdin.take().unwrap().write_all(&out.stdout).unwrap();
        assert!(jq.wait().unwrap().success());
    };
    for bad in [
        valid.replace("open Critical: 0", "open Critical: 18446744073709551616"),
        valid.replace("untrusted data:", "public exposure:"),
        valid.replace(security, ""),
        valid.replace(url, &format!("{url}?leak=1")),
        valid.replace(url, "https://github.com/o/r/issues/0"),
        valid.replace(url, "https://example.test/browse/ABC-123 more"),
    ] {
        check(&bad, 3);
    }
    check(
        &valid.replace(url, "https://example.test/browse/ABC-123"),
        0,
    );
    check(&valid, 0);
    let read = |action| {
        let mut cmd = Command::new(&engine);
        cmd.args(["known-record", action]).arg(&file);
        if action == "match" {
            cmd.arg(&state);
        }
        cmd.output().unwrap()
    };
    assert_eq!(read("digest").stdout, format!("{digest}\n").as_bytes());
    assert_eq!(
        read("rows").stdout,
        format!("owned-security\t{url}\n").as_bytes()
    );
    fs::write(
        &state,
        format!(r#"{{"known_points":[{{"category":"owned-security","url":"{url}"}}]}}"#),
    )
    .unwrap();
    assert!(read("match").status.success());
    fs::write(
        &file,
        format!("{valid}2. **Security point** — **Linked issue:** {url}\n"),
    )
    .unwrap();
    assert!(!read("match").status.success());
    fs::write(&file, format!("**Review decisions:** {digest}\n{valid}")).unwrap();
    assert!(!read("digest").status.success());
}

#[test]
fn review_metadata_keeps_escaped_labels_and_refuses_ambiguous_decisions() {
    let run = |args: &[&str], body: &[u8], code| {
        let mut child = Command::new(
            std::env::home_dir()
                .unwrap()
                .join(".local/bin/ai-review-engine"),
        )
        .args(args)
        .stdin(Stdio::piped())
        .stdout(Stdio::piped())
        .spawn()
        .unwrap();
        child.stdin.take().unwrap().write_all(body).unwrap();
        let out = child.wait_with_output().unwrap();
        assert_eq!(out.status.code(), Some(code));
        out.stdout
    };
    let scope = |input: &[u8]| run(&["header-lines", "focused"], input, 0);
    assert_eq!(
        scope(b"**Status:** clean\n## Body\nFocused scope: x"),
        b"focused-marker=no\nfocused-marker-canonical=no\n"
    );
    assert_eq!(
        scope(b"**Focused scope:** dependency/configuration/security"),
        b"focused-marker=yes\nfocused-marker-canonical=yes\n"
    );
    for malformed in [
        "**Mode**: HOTFIX",
        "**FOCUSED-scope:** different",
        "focused-marker=no",
    ] {
        assert_eq!(
            scope(malformed.as_bytes()),
            b"focused-marker=yes\nfocused-marker-canonical=no\n"
        );
    }
    let comment = b"Status: clean\n\n## Body\n~~~\nMode: narrow\n~~~\n&amp; -->\n";
    let block = run(&["review-meta", "wrap"], comment, 0);
    assert_eq!(block, b"<!-- cr-review-meta\nStatus: clean\n\n## Body\n~~~\nMode: narrow\n~~~\n&amp;amp; --&gt;\n-->\n");
    let review = run(&["review-meta", "review"], &block, 0);
    assert_eq!(review, comment);
    assert_eq!(run(&["review-meta", "comment"], &block, 0), block);
    assert!(run(&["review-meta", "review"], &block.repeat(2), 3).is_empty());
    run(&["check-decision-body"], &review, 0);
    for marker in [
        "[Mo&#100;e](url)&colon;",
        "Reviewed\u{a0}assignment fingerprint：",
        "## <b>STATUS</b>:",
    ] {
        let mut modified = review.clone();
        modified.extend_from_slice(marker.as_bytes());
        run(&["check-decision-body"], &modified, 3);
    }
}

#[test]
fn separate_fix_requires_a_trusted_open_link_and_complete_pr_text() {
    let dir = Project(std::env::temp_dir().join(format!("known-tracker-{}", std::process::id())));
    fs::create_dir(&dir.0).unwrap();
    let task = dir.0.join("task.json");
    let linked = dir.0.join("linked.json");
    let pr = dir.0.join("current.json");
    let source = "https://github.com/acme/shop/issues/10";
    let fix = "https://github.com/acme/shop/issues/12";
    fs::write(&task,r#"{"kind":"issue","url":"https://github.com/acme/shop/issues/10","linkedIssuesComplete":true,"linkedIssues":[{"url":"https://github.com/acme/shop/issues/12"}]}"#).unwrap();
    let issue = r#"{"kind":"issue","url":"https://github.com/acme/shop/issues/12","state":"OPEN","authorAssociation":"OWNER","knownProof":{"association":"OWNER","bodyTrusted":true,"authorType":"User"}}"#;
    fs::write(&linked, issue).unwrap();
    let review = r#"{"url":"https://github.com/acme/shop/pull/7","kind":"pr","number":7,"repo":{"nameWithOwner":"acme/shop"},"closingIssues":[{"url":"https://github.com/acme/shop/issues/10"}],"knownProof":{"pullComplete":true},"title":"Export","body":"References #12","headRefName":"feat/export","commits":[{"messageHeadline":"check","messageBody":"total"}]}"#;
    let check = |data: &str, expected: &str| {
        fs::write(&pr, data).unwrap();
        let out = Command::new(
            std::env::home_dir()
                .unwrap()
                .join(".local/bin/ai-review-engine"),
        )
        .args(["known-tracker", "acme/shop", "7", fix])
        .arg(&linked)
        .arg(&pr)
        .args(["--source", source, "--task"])
        .arg(&task)
        .output()
        .unwrap();
        assert!(out.status.success(), "{out:?}");
        assert_eq!(String::from_utf8(out.stdout).unwrap().trim(), expected);
    };
    check(review, "ok");
    for (from, to, reason) in [
        (
            "issues/10",
            "issues/11",
            "the pull request does not close the task",
        ),
        (
            "Export",
            "Fixes gh-012",
            "the title of the pull request closes the linked issue",
        ),
        (
            "References #12",
            "Closes the total, then fixes#12",
            "the body of the pull request closes the linked issue",
        ),
        (
            "feat/export",
            "fix/12-export",
            "the branch name of the pull request names a closing keyword and the linked issue",
        ),
        (
            "total",
            "Fixes #12",
            "a commit of the pull request closes the linked issue",
        ),
        (
            "true",
            "false",
            "the loader may have cut the commit list at its page size of 100",
        ),
    ] {
        check(&review.replace(from, to), &format!("refused:{reason}"));
    }
    fs::write(&linked, issue.replace("true", "false")).unwrap();
    check(
        review,
        "refused:the author or editor of the linked issue is not trusted",
    );
}

#[test]
fn trust_selection_stops_at_the_latest_published_authorized_report() {
    let dir = Project(std::env::temp_dir().join(format!("trusted-{}", std::process::id())));
    fs::create_dir(&dir.0).unwrap();
    let file = dir.0.join("loader.json");
    let row = dir.0.join("selected.json");
    let engine = std::env::home_dir()
        .unwrap()
        .join(".local/bin/ai-review-engine");
    let payload = r#"{
        "comments":[{"author":"owner","authorAssociation":"OWNER","createdAt":"2026-01-01","body":"Earlier\n<!-- cr-comment:actor=owner -->"}],
        "reviews":[
          {"author":"peer","authorAssociation":"MEMBER","submittedAt":"2026-01-02","body":"<!-- cr-review-meta\nApproved\n-->\n<!-- cr-comment:actor=peer -->"},
          {"author":"guest","authorAssociation":"NONE","submittedAt":"2026-01-03","body":"<!-- cr-comment:actor=guest -->"},
          {"author":"peer","authorAssociation":"OWNER","submittedAt":"2026-01-04","body":"<!-- cr-comment:actor=owner -->"},
          {"author":"owner","authorAssociation":"OWNER","state":"PENDING","submittedAt":"2026-01-05","body":"<!-- cr-comment:actor=owner -->"}
        ]}"#;
    fs::write(&file, payload).unwrap();
    let read = |action| {
        Command::new(&engine)
            .args(["trusted-report", action])
            .arg(&file)
            .output()
            .unwrap()
    };
    let latest = read("newest");
    assert!(latest.status.success());
    fs::write(&row, latest.stdout).unwrap();
    let body = read("body");
    assert!(body.status.success());
    assert_eq!(body.stdout, b"Approved\n\n<!-- cr-comment:actor=peer -->\n");
    for (author, actor, expected) in [
        ("PEER", "peer", "pull-request-author"),
        ("other", "owner", "other-account"),
        ("other", "PEER", "authenticated-actor"),
    ] {
        let out = Command::new(&engine)
            .args(["trusted-report", "carry", "--"])
            .arg(&row)
            .args([author, actor])
            .output()
            .unwrap();
        assert!(out.status.success());
        assert_eq!(String::from_utf8(out.stdout).unwrap().trim(), expected);
    }
    fs::write(&file, payload.replace("Approved", "<invalid>")).unwrap();
    let scope = read("focused");
    assert_eq!(scope.status.code(), Some(3));
    assert!(scope.stdout.is_empty());
    let bad = read("body");
    assert_eq!(bad.status.code(), Some(3));
    assert!(bad.stdout.is_empty());
}

#[cfg(unix)]
#[test]
fn quiet_review_checks_both_snapshots_before_reporting_a_publish() {
    use std::os::unix::fs::PermissionsExt;
    let root = std::env::temp_dir().join(format!("quiet-review-{}", std::process::id()));
    fs::create_dir(&root).unwrap();
    let dir = Project(root);
    dir.git(&["init", "-q"]);
    let stub = dir.0.join("stub.rs");
    fs::write(&stub,r#"fn main(){
        let a=std::env::args().skip(1).collect::<Vec<_>>();
        let key=match a[0].as_str(){
            "--version"=>return,
            "api"=>{assert_eq!(a[1],"repos/acme/widgets/git/ref/heads/cr-assets");eprintln!("HTTP 404");std::process::exit(1)},
            "github-load"=>{assert_eq!(a[1],"https://github.com/acme/widgets/pull/42");"pull"},
            "jira-load"=>{assert_eq!(a[1],"ACME-9");"jira"},
            _=>panic!()
        };
        print!("{}",std::fs::read_to_string(key).unwrap());
    }"#).unwrap();
    let gh = dir.0.join("gh");
    assert!(
        Command::new("rustc")
            .arg(stub)
            .arg("-o")
            .arg(&gh)
            .status()
            .unwrap()
            .success()
    );
    let installed = dir.0.join(".local/bin");
    fs::create_dir_all(&installed).unwrap();
    fs::copy(&gh, installed.join("ai-team")).unwrap();
    std::os::unix::fs::symlink(
        std::env::home_dir().unwrap().join(".local/bin/ai-agent-policy"),
        installed.join("ai-agent-policy"),
    )
    .unwrap();
    let bin = std::env::home_dir().unwrap().join(".local/bin/ai-team");
    let path = std::env::join_paths(
        std::iter::once(dir.0.clone())
            .chain(std::env::split_paths(&std::env::var_os("PATH").unwrap())),
    )
    .unwrap();
    let state = ".codex/run/quiet-run/test.json";
    let run = |mode: &str, code| {
        let mut cmd = Command::new(&bin);
        cmd.current_dir(&dir.0)
            .env("PATH", &path)
            .env("HOME", &dir.0)
            .arg("quiet-run")
            .arg(&dir.0)
            .args([mode, "--state", state]);
        if mode == "record" {
            cmd.args([
                "--pr",
                "https://github.com/acme/widgets/pull/42",
                "--linked",
                "ACME-9",
                "--linked",
                "ACME-9",
            ]);
        }
        let out = cmd.output().unwrap();
        assert_eq!(out.status.code(), Some(code), "{out:?}");
        String::from_utf8(out.stdout).unwrap()
    };
    let before = r#"{"kind":"pr","repo":{"nameWithOwner":"acme/widgets"},"headRefOid":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa","reviewCommentsComplete":true,"comments":[]}"#;
    let pull = dir.0.join("pull");
    let jira = dir.0.join("jira");
    fs::write(&pull, before).unwrap();
    fs::write(&jira, r#"{"comments":[]}"#).unwrap();
    run("record", 0);
    let file = dir.0.join(state);
    let saved = fs::read_to_string(&file).unwrap();
    assert_eq!(saved.matches("ACME-9").count(), 1);
    assert_eq!(
        fs::metadata(&file).unwrap().permissions().mode() & 0o777,
        0o600
    );
    assert!(run("verify", 0).contains("settled by: list the comments of the JIRA issue with acli"));
    let moved = before.replace(&"a".repeat(40), &"b".repeat(40));
    fs::write(&pull, &moved).unwrap();
    assert!(run("verify", 3).starts_with("result: quiet-head-moved\nhead: moved "));
    fs::write(&jira, r#"{"attachments":[{"id":"88"}]}"#).unwrap();
    assert!(run("verify", 1).contains("new-attachment: ACME-9 (ID 88)"));
    fs::write(&pull, moved.replace("[]", r#"[{"url":"added"}]"#)).unwrap();
    fs::write(&jira, "invalid").unwrap();
    assert!(run("verify", 4).is_empty());
    assert!(run("record", 4).is_empty());
    assert_eq!(fs::read_to_string(file).unwrap(), saved);
}

#[test]
fn command_policy_checks_the_entire_snapshot_before_emitting_any_arguments() {
    let policy = std::env::home_dir()
        .unwrap()
        .join(".local/bin/ai-agent-policy");
    let run = |manifest: &str, cmd: Option<&str>, code: i32| {
        let mut op = Command::new(&policy);
        op.arg("project-command");
        if let Some(text) = cmd {
            op.args(["--", text]);
        }
        let mut child = op
            .stdin(Stdio::piped())
            .stdout(Stdio::piped())
            .stderr(Stdio::piped())
            .spawn()
            .unwrap();
        child
            .stdin
            .take()
            .unwrap()
            .write_all(manifest.as_bytes())
            .unwrap();
        let out = child.wait_with_output().unwrap();
        assert_eq!(out.status.code(), Some(code), "{out:?}");
        String::from_utf8(out.stdout).unwrap()
    };
    let valid = r#"{"validation":{"executables":["vendor/bin/custom"]},"env":{"CI":true}}"#;
    assert_eq!(run(valid, None, 0), "CI=true\n");
    assert_eq!(
        run(valid, Some("vendor/bin/custom  --filter=foo"), 0),
        "vendor/bin/custom\n--filter=foo\n"
    );
    for cmd in [
        "--help",
        "vendor/bin/custom | other",
        "/usr/bin/make",
        "make\nnext",
        "make --foo='x y'",
    ] {
        assert!(run(valid, Some(cmd), 1).is_empty());
    }
    for bad in [
        r#"{"validation":{"executables":["vendor/bin/one\nvendor/bin/two"]}}"#,
        r#"{"env":{"CI":true,"PATH":"."}}"#,
    ] {
        assert!(run(bad, None, 3).is_empty());
        assert!(run(bad, Some("make fmt"), 1).is_empty());
    }
}

#[test]
fn dispatch_checks_never_accept_unverified_coverage_or_another_round() {
    let root = std::env::temp_dir().join(format!("dispatch-evidence-{}", std::process::id()));
    fs::create_dir(&root).unwrap();
    let dir = Project(root);
    let home = std::env::home_dir().unwrap().join(".local");
    let bin = home.join("bin");
    let head = "1".repeat(40);
    let stale = "2".repeat(40);
    let run = |tool: &str, args: &[&str], code: i32| {
        let out = Command::new(bin.join(tool))
            .current_dir(&dir.0)
            .args(args)
            .output()
            .unwrap();
        assert_eq!(out.status.code(), Some(code), "{out:?}");
        String::from_utf8(if code == 0 { out.stdout } else { out.stderr }).unwrap()
    };
    fs::write(
        dir.0.join("manifest"),
        r#"{"coverage":{"ci-check":"Lines"}}"#,
    )
    .unwrap();
    let pull=r#"{"kind":"pr","headRefOid":"HEAD","changedFiles":1,"files":[{"path":"src/lib.rs"}],"repo":{"nameWithOwner":"a/b"},"statusCheckRollup":[{"context":"Lines","state":"SUCCESS","targetUrl":"https://github.com/a/b/actions/runs/42/job/21"}]}"#.replace("HEAD",&head);
    let coverage = |checkout: &str| {
        run(
            "ai-test-checks",
            &["coverage-ci", "manifest", "pull", &head, checkout],
            0,
        )
    };
    fs::write(dir.0.join("pull"), &pull).unwrap();
    assert!(coverage("").contains(r#""decision":"verify""#));
    assert!(coverage(&stale).contains(r#""decision":"local""#));
    assert!(coverage(&head).contains(r#""decision":"ci""#));
    fs::write(dir.0.join("pull"), pull.replace("SUCCESS", "FAILURE")).unwrap();
    assert!(coverage(&head).contains(r#""decision":"failed""#));
    fs::write(
        dir.0.join("pull"),
        pull.replace("src/lib.rs", ".github/workflows/ci.yml"),
    )
    .unwrap();
    assert!(coverage(&head).contains(r#""decision":"local""#));
    for candidate in [
        pull.replace(&head, "another revision"),
        pull.replace("Lines", "Other coverage"),
        pull.replace("SUCCESS", "SKIPPED"),
        pull.replace("github.com/a/b", "github.com/other/app"),
        {
            let check = pull
                .split_once("\"statusCheckRollup\":[")
                .unwrap()
                .1
                .strip_suffix("]}")
                .unwrap();
            pull.replace(check, &format!("{check},{check}"))
        },
    ] {
        fs::write(dir.0.join("pull"), candidate).unwrap();
        assert!(coverage(&head).contains(r#""decision":"local""#));
    }
    let plan=r#"{"head":"HEAD","round":"r1","scenarios":[{"id":"a","scenario":"Open","input":"page","channel":"browser"}]}"#.replace("HEAD",&head);
    let report = plan.replace(
        r#""id":"a""#,
        r#""id":"a","verdict":"Passed","observation":"Visible","exception":null"#,
    );
    fs::write(dir.0.join("plan"), plan).unwrap();
    fs::write(dir.0.join("report"), &report).unwrap();
    let verify = |rev: &str, code| {
        run(
            "ai-review-engine",
            &["scenarios", "verify", "--head", rev, "plan", "report"],
            code,
        )
    };
    assert!(verify(&head, 0).contains("status=verified"));
    assert!(verify(&stale, 1).contains("publication head"));
    let record = "## Interactive testing\n\n| Scenario | Viewport | Verdict | Observation |\n|---|---|---|---|\n| Open | desktop | Passed | Visible |\n";
    let shown = |code| {
        run(
            "ai-review-engine",
            &["scenarios", "rendered", "report", "record"],
            code,
        )
    };
    fs::write(dir.0.join("record"), record).unwrap();
    assert!(shown(0).contains("status=rendered"));
    fs::write(dir.0.join("record"), record.replace("Visible", "Hidden")).unwrap();
    assert!(shown(1).contains("do not match"));
    fs::write(dir.0.join("report"), report.replace("Passed", "Blocked")).unwrap();
    assert!(verify(&head, 1).contains("pending_ids=a"));
    fs::write(dir.0.join("report"), report.replace("page", "different")).unwrap();
    assert!(verify(&head, 1).contains("exactly match"));
}
#[test]
fn dispatched_review_requires_matching_memory_and_revision_for_each_role() {
    let root = std::env::temp_dir().join(format!("review-memory-{}", std::process::id()));
    fs::create_dir(&root).unwrap();
    let dir = Project(root);
    let team = std::env::home_dir().unwrap().join(".local/bin/ai-team");
    let head = "a".repeat(40);
    let brief = ".codex/run/check.md";
    let check = |revision: &str, code| {
        let out = Command::new(&team)
            .current_dir(&dir.0)
            .args([
                "review-evidence",
                ".",
                "verify-heads",
                &head,
                &head,
                &head,
                "run",
                revision,
                brief,
                ".codex/run/state",
            ])
            .output()
            .unwrap();
        assert_eq!(out.status.code(), Some(code), "{out:?}");
        if code == 0 {
            assert_eq!(
                String::from_utf8(out.stdout).unwrap(),
                format!("verified-head={head}\n")
            )
        }
    };
    check(&head, 3);
    for role in ["leonardo", "raphael"] {
        let out = Command::new(&team)
            .current_dir(&dir.0)
            .args([
                "memory-read",
                ".",
                "read",
                "--phase",
                "review",
                "--brief",
                brief,
                "--role",
                role,
            ])
            .output()
            .unwrap();
        assert!(out.status.success(), "{out:?}");
        assert!(
            String::from_utf8(out.stdout)
                .unwrap()
                .contains(r#""status":"no-terms""#)
        );
        if role == "leonardo" {
            check(&head, 3);
        }
    }
    check(&head, 0);
    check(&"b".repeat(40), 1);
    fs::write(
        dir.0.join(".codex/run/check.dispatches"),
        "donatello:fix|head|1|dispatched|now\n",
    )
    .unwrap();
    fs::write(
        dir.0.join(".codex/run/state"),
        r#"{"iteration":1,"findings":[{"severity":"critical","status":"confirmed"}]}"#,
    )
    .unwrap();
    check(&head, 3);
    let out = Command::new(&team)
        .current_dir(&dir.0)
        .args([
            "memory-read",
            ".",
            "read",
            "--phase",
            "critical",
            "--key",
            "r1",
            "--brief",
            brief,
            "--role",
            "donatello",
        ])
        .output()
        .unwrap();
    assert!(out.status.success());
    assert!(
        String::from_utf8(out.stdout)
            .unwrap()
            .contains(r#""late":true"#)
    );
    check(&head, 0);
    let report = Command::new(&team)
        .current_dir(&dir.0)
        .args(["memory-read", ".", "report", "--brief", brief])
        .output()
        .unwrap();
    assert!(report.status.success());
    let text = String::from_utf8(report.stdout).unwrap();
    assert!(text.contains("review/round1 leonardo: no-terms"));
    assert!(text.contains("critical/r1 donatello: no-terms"));
    assert!(text.contains("late: searched after its dispatch"));
}

#[test]
fn memory_migrates_only_the_default_branch_and_preserves_existing_entries() {
    let dir = std::env::temp_dir().join(format!("olympus-memory-store-{}", std::process::id()));
    fs::create_dir(&dir).unwrap();
    let p = Project(dir);
    p.git(&["init", "-q"]);
    fs::write(p.0.join(".gitignore"), ".codex/run/\n.claude/run/\n").unwrap();
    let file = p.0.join("lessons.md");
    fs::write(&file, "### old — Observe the join\n- Role: shared\n- Trigger: touching `src/Parser.rs:2-5`\n- Rule: Keep it\n  inside the root.\n- Source: test Added: 2020-03-01\n\n### incomplete — Missing\n- Role: qa\n").unwrap();
    p.git(&["add", "lessons.md", ".gitignore"]);
    p.git(&["commit", "-qm", "fixture"]);
    let memory = std::env::home_dir()
        .unwrap()
        .join(".local/share/ai-olympus/bin/ai-agent-memory");
    let run = |args: &[&str], status| {
        let out = Command::new(&memory)
            .current_dir(&p.0)
            .arg("olympus-store")
            .args(args)
            .args(["--run-dir", ".codex/run"])
            .output()
            .unwrap();
        assert_eq!(out.status.code(), Some(status), "{args:?} {out:?}");
        if status != 0 {
            assert!(out.stdout.is_empty());
        }
        String::from_utf8(out.stdout).unwrap()
    };
    let migrate = ["migrate", "--source", "lessons.md"];
    run(&migrate, 1);
    assert!(!p.0.join(".codex/run/code-review-memory.sqlite").exists());
    p.git(&["update-ref", "refs/remotes/origin/stable", "HEAD"]);
    p.git(&[
        "symbolic-ref",
        "refs/remotes/origin/HEAD",
        "refs/remotes/origin/stable",
    ]);
    fs::write(&file, "worktree replacement").unwrap();
    p.git(&["commit", "-qam", "local"]);
    p.git(&["branch", "origin/stable"]);
    let first = run(&migrate, 0);
    assert!(
        first.contains("\"inserted\":1") && first.contains("incomplete"),
        "{first}"
    );
    assert!(run(&migrate, 0).contains("\"skipped\":1"));
    let items = run(&["query", "--role", "qa", "--path", "src/Parser.rs"], 0);
    assert!(
        items.contains("Keep it inside the root.") && items.contains("\"id\":\"old\""),
        "{items}"
    );
    assert!(run(&["stats", "--offer", "old"], 0).contains("\"offered\":[\"old\"]"));
    assert!(run(&["stats", "--use", "old"], 0).contains("\"used\":[\"old\"]"));
}

#[test]
#[cfg(unix)]
fn triage_uses_native_commands_and_keeps_dry_runs_read_only() {
    let path = std::env::temp_dir().join(format!("olympus-triage-{}", std::process::id()));
    fs::create_dir(&path).unwrap();
    let p = Project(path);
    let fake = p.0.join("gh.rs");
    fs::write(&fake,r##"
fn main() {
    let args: Vec<_> = std::env::args().skip(1).collect();
    match (args[0].as_str(),args[1].as_str()) {
        ("repo","view") => println!("fixture/triage"),
        ("api","graphql") => {
            assert_eq!(args[2],"--paginate");
            println!("{}",r#"{"data":{"repository":{"defaultBranchRef":{"name":"main"},"issues":{"nodes":[],"pageInfo":{"hasNextPage":false}}}}}"#);
        }
        ("label","list") => println!("bug\npriority: high\neffort: small"),
        ("issue","view") => {
            assert_eq!(args[2],"7");
            println!("{}",r#"{"number":7,"state":"OPEN","title":"fix: x","body":"","labels":[{"name":"priority: critical"}]}"#);
        }
        _ => panic!("unexpected write or out-of-scope read {args:?}")
    }
}
"##).unwrap();
    assert!(
        Command::new("rustc")
            .arg("--edition=2024")
            .arg(&fake)
            .arg("-o")
            .arg(p.0.join("gh"))
            .status()
            .unwrap()
            .success()
    );
    let path = std::env::join_paths(
        std::iter::once(p.0.clone())
            .chain(std::env::split_paths(&std::env::var_os("PATH").unwrap())),
    )
    .unwrap();
    let run = |args: &[&str]| {
        let out = Command::new(std::env::home_dir().unwrap().join(".local/bin/ai-team"))
            .env("PATH", &path)
            .env_remove("AUDIT_TRAIL_FILE")
            .args(args)
            .output()
            .unwrap();
        assert!(out.status.success(), "{out:?}");
        String::from_utf8(out.stdout).unwrap()
    };
    assert!(run(&["sweep-evidence"]).contains("summary: 0 open issues"));
    let preview = run(&[
        "assign-priorities",
        "skills/github-issue-triage/SKILL.md",
        "--issue",
        "7",
        "--dry-run",
    ]);
    assert!(
        preview.contains("would apply: +bug +effort: small (kept the existing priority"),
        "{preview}"
    );
}

#[test]
fn graph_build_and_query_use_the_project_autoload_roots_and_the_selected_cache() {
    fn copy_tree(source: &std::path::Path, dest: &std::path::Path) {
        fs::create_dir(dest).unwrap();
        for entry in fs::read_dir(source).unwrap() {
            let path = entry.unwrap().path();
            let name = path.file_name().unwrap().to_str().unwrap();
            if path.is_dir() {
                copy_tree(&path, &dest.join(name));
            } else {
                fs::copy(
                    &path,
                    dest.join(name.strip_suffix(".fixture").unwrap_or(name)),
                )
                .unwrap();
            }
        }
    }
    for (tree, query, files, related, relation) in [
        (
            "graph-project",
            "src/UserRepository.php",
            8,
            5,
            "config:app",
        ),
        (
            "graph-laravel",
            "app/Models/Order.php",
            16,
            7,
            "HAS_RELATION",
        ),
    ] {
        let root = std::env::temp_dir().join(format!("olympus-{tree}-{}", std::process::id()));
        copy_tree(&PathBuf::from("tests/Fixtures").join(tree), &root);
        let p = Project(root);
        p.git(&["init", "-q"]);
        fs::write(p.0.join(".gitignore"), ".codex/run/\n.claude/run/\n").unwrap();
        let run = |args: &[&str], code| {
            let out = Command::new(
                std::env::home_dir()
                    .unwrap()
                    .join(".local/share/ai-olympus/bin/ai-code-graph"),
            )
            .current_dir(&p.0)
            .arg("olympus")
            .args(args)
            .output()
            .unwrap();
            assert_eq!(out.status.code(), Some(code), "{args:?} {out:?}");
            String::from_utf8(out.stdout).unwrap()
        };
        run(&["build", "--run-dir", "../run"], 1);
        let build = ["build", "--run-dir", ".codex/run"];
        assert!(run(&build, 0).contains(&format!(r#""parsed":{files}"#)));
        assert!(run(&build, 0).contains(&format!(r#""reused":{files}"#)));
        run(&["query", query], 1);
        assert!(run(&["query", query, "--run-dir", ".codex/run"], 0).contains(relation));
        let limited = run(
            &["query", query, "--run-dir", ".codex/run", "--limit", "2"],
            0,
        );
        assert!(
            limited.contains(&format!(r#""related":{related}"#)),
            "{limited}"
        );
        fs::write(p.0.join(".claude"), "preserve").unwrap();
        run(&["build"], 1);
        assert_eq!(fs::read_to_string(p.0.join(".claude")).unwrap(), "preserve");
        p.git(&["add", "-f", ".codex/run/graph.json"]);
        run(&build, 1);
    }
}

#[test]
fn discovery_uses_the_same_trusted_commits_as_the_policy_reader() {
    let path = std::env::temp_dir().join(format!("olympus-discovery-{}", std::process::id()));
    fs::create_dir(&path).unwrap();
    let p = Project(path);
    p.git(&["init", "-q"]);
    let policy = std::env::home_dir()
        .unwrap()
        .join(".local/bin/ai-agent-policy");
    let run = |args: &[&str], code: i32, filter: &str| {
        let out = Command::new(&policy)
            .current_dir(&p.0)
            .arg("discover-fixers")
            .args(args)
            .output()
            .unwrap();
        assert_eq!(out.status.code(), Some(code), "{args:?} {out:?}");
        if code != 0 {
            assert!(out.stdout.is_empty());
            return;
        }
        let mut jq = Command::new("jq")
            .args(["-e", filter])
            .stdin(Stdio::piped())
            .stdout(Stdio::null())
            .spawn()
            .unwrap();
        jq.stdin.take().unwrap().write_all(&out.stdout).unwrap();
        assert!(jq.wait().unwrap().success(), "{out:?}");
    };
    let save = |composer: &str, package: &str| {
        for (name, doc) in [("composer.json", composer), ("package.json", package)] {
            fs::write(p.0.join(name), doc).unwrap();
        }
        p.git(&["add", "."]);
        p.git(&["commit", "-qm", "fixture"]);
    };
    save(
        r#"{"scripts":{"fix && other":"ignored"},"require-dev":{"laravel/pint":"*","phpstan/phpstan":"*","php-cs-fixer/shim":"*","friendsofphp/php-cs-fixer":"*"}} "#,
        r#"{"devDependencies":{"eslint":"*","stylelint":"*","prettier":"*"}}"#,
    );
    run(&[], 5, "");
    p.git(&["update-ref", "refs/remotes/origin/stable", "HEAD"]);
    p.git(&[
        "symbolic-ref",
        "refs/remotes/origin/HEAD",
        "refs/remotes/origin/stable",
    ]);
    save(
        r#"{"extra":{"ai-olympus":{"pr-gate":["custom","vendor/bin/pint"]}},"require-dev":{"laravel/pint":"*"}}"#,
        "{}",
    );
    run(
        &[],
        0,
        r#".ref=="refs/remotes/origin/stable" and .commands==["vendor/bin/pint","vendor/bin/php-cs-fixer fix","npx --no eslint --fix .","npx --no prettier --write ."] and .unmapped==["package.json:stylelint"] and (.searched|length)==2"#,
    );
    run(
        &["--key", "fast-checks"],
        0,
        r#"[.commands[].command]==["vendor/bin/phpstan analyse --no-progress","npx --no eslint","npx --no stylelint"] and all(.commands[];has("files"))"#,
    );
    run(
        &["--ref", "HEAD"],
        0,
        r#".status=="configured" and .pr_gate==["custom","vendor/bin/pint"] and (has("commands")|not)"#,
    );
    save(
        r#"{"require-dev":{"rector/rector":"*","laravel/pint":"*"},"extra":{"ai-olympus":{"pr-gate":["untrusted"]}}}"#,
        "{}",
    );
    run(
        &["--compare", "HEAD^", "HEAD"],
        0,
        r#".status=="propose" and .commands==["custom","vendor/bin/rector process","vendor/bin/pint"] and .added==["composer.json:rector/rector"]"#,
    );
    run(&["--compare", "HEAD", "HEAD"], 0, r#".status=="unchanged""#);
    for invalid in ["--helpful", "HEAD:package.json", "missing"] {
        run(&["--ref", invalid], 1, "");
    }
    run(&["--key", "gate"], 1, "");
    run(&["--compare", "HEAD"], 1, "");
    save(r#"{"extra":"invalid"}"#, "{}");
    run(&["--ref", "HEAD"], 3, "");
    save(
        r#"{"scripts":{"fix":"ignored"}}"#,
        r#"{"scripts":{"format":"ignored"}}"#,
    );
    run(
        &["--ref", "HEAD"],
        0,
        r#".commands==["composer fix","npm run format"]"#,
    );
    let blob = Command::new("git")
        .current_dir(&p.0)
        .args(["rev-parse", "HEAD:composer.json"])
        .output()
        .unwrap();
    assert!(blob.status.success());
    let id = String::from_utf8(blob.stdout).unwrap();
    let id = id.trim();
    assert!(id.bytes().all(|c| c.is_ascii_hexdigit()));
    fs::remove_file(p.0.join(".git/objects").join(&id[..2]).join(&id[2..])).unwrap();
    run(&["--ref", "HEAD"], 3, "");
}

#[cfg(unix)]
#[test]
fn quiet_review_refuses_untrusted_snapshot_paths_before_loading() {
    use std::os::unix::fs::symlink;
    let base = std::env::temp_dir().join(format!("quiet-paths-{}", std::process::id()));
    fs::create_dir(&base).unwrap();
    let outer = Project(base);
    let repo = outer.0.join("repo");
    fs::create_dir(&repo).unwrap();
    let dir = Project(repo);
    dir.git(&["init", "-q"]);
    let run = dir.0.join(".claude/run/quiet-run");
    fs::create_dir_all(&run).unwrap();
    let target = outer.0.join("target.json");
    fs::write(&target, "unchanged").unwrap();
    let link = run.join("link.json");
    symlink(&target, &link).unwrap();
    let tracked = run.join("tracked.json");
    fs::write(&tracked, "preserve").unwrap();
    dir.git(&["add", "-f", ".claude/run/quiet-run/tracked.json"]);
    let bin = std::env::home_dir().unwrap().join(".local/bin/ai-team");
    let fake = dir.0.join("gh");
    symlink("/usr/bin/true", &fake).unwrap();
    let paths = std::env::join_paths(
        std::iter::once(dir.0.clone())
            .chain(std::env::split_paths(&std::env::var_os("PATH").unwrap())),
    )
    .unwrap();
    let check = |args: &[&str], message: &str| {
        let out = Command::new(&bin)
            .current_dir(&dir.0)
            .env("PATH", &paths)
            .arg("quiet-run")
            .arg(&dir.0)
            .args(args)
            .output()
            .unwrap();
        assert_eq!(out.status.code(), Some(2), "{args:?} {out:?}");
        assert!(
            String::from_utf8_lossy(&out.stderr).contains(message),
            "{args:?} {out:?}"
        );
    };
    check(&[], "Usage");
    for (path, reason) in [
        (outer.0.join("outside.json"), "not inside a git checkout"),
        (dir.0.join("state.json"), "must live under .claude/run/"),
        (
            dir.0.join(".claude/run/missing/../../../escape.json"),
            "\"..\" component",
        ),
        (link.clone(), "symbolic link"),
        (tracked.clone(), "tracked by git"),
    ] {
        check(
            &[
                "record",
                "--pr",
                "https://github.com/acme/widgets/pull/7",
                "--state",
                path.to_str().unwrap(),
            ],
            reason,
        );
    }
    assert!(link.is_symlink());
    assert_eq!(fs::read_to_string(target).unwrap(), "unchanged");
    assert_eq!(fs::read_to_string(tracked).unwrap(), "preserve");
    assert!(!outer.0.join("outside.json").exists());
    assert!(!dir.0.join("state.json").exists());
    assert!(!outer.0.join("escape.json").exists());
}

#[test]
fn review_selection_uses_the_installed_router_for_complete_and_unknown_inputs() {
    let router = std::env::home_dir()
        .unwrap()
        .join(".local/share/ai-olympus/bin/ai-agent-router");
    let missing = std::env::temp_dir().join(format!("absent-paths-{}", std::process::id()));
    assert!(!missing.exists());
    for (input, db, qa, off) in [
        (
            Some("commands/_shared/krang-workflow.inc"),
            "skip",
            "skip",
            false,
        ),
        (
            Some("database/migrations/2026_01_01_create_items.php"),
            "run",
            "skip",
            false,
        ),
        (
            Some("resources/views/items/index.blade.php"),
            "skip",
            "run",
            false,
        ),
        (Some("src/NewArea.php"), "run", "run", false),
        (None, "run", "run", false),
        (Some(""), "run", "run", false),
        (Some("\n"), "run", "run", false),
        (Some("src/NewArea.php"), "run", "skip", true),
    ] {
        let mut cmd = Command::new(&router);
        cmd.args([
            "review-dispatch",
            "--files",
            if input.is_none() {
                missing.to_str().unwrap()
            } else {
                "-"
            },
        ]);
        if off {
            cmd.arg("--interactive-testing-off");
        }
        let mut child = cmd
            .stdin(Stdio::piped())
            .stdout(Stdio::piped())
            .spawn()
            .unwrap();
        child
            .stdin
            .take()
            .unwrap()
            .write_all(input.unwrap_or_default().as_bytes())
            .unwrap();
        let out = child.wait_with_output().unwrap();
        assert!(out.status.success());
        let result = String::from_utf8(out.stdout).unwrap();
        let row = |key: &str, value: &str| {
            assert!(
                result.lines().any(|l| l == format!("{key}={value}")),
                "{input:?}: {result}"
            )
        };
        row("reviewer", "leonardo");
        row("database", db);
        row("raphael", qa);
        assert_eq!(result.matches("reviewer=").count(), 1);
        assert!(!result.contains("casey=") && !result.contains("round-views="));
        if db == "skip" && qa == "skip" {
            row(
                "database-reason",
                "no database path in complete known-non-database file list",
            );
            row(
                "raphael-reason",
                "no user-visible path in complete known-non-UI file list",
            );
        }
        if off {
            row(
                "raphael-reason",
                "interactive testing switched off for this project",
            );
        }
    }
}

#[test]
fn visible_merge_decisions_require_template_options_and_linked_czech_answers() {
    let binary = std::env::home_dir()
        .unwrap()
        .join(".local/bin/ai-review-engine");
    for language in ["en", "cs"] {
        let czech = language == "cs";
        let suffix = if czech { ".cs" } else { "" };
        let path =
            format!("skills/verify-merge-readiness/templates/decisions-before-merge{suffix}.md");
        let template = fs::read_to_string(&path).unwrap();
        let section = template.lines().next().unwrap();
        let options = template
            .lines()
            .find(|line| line.starts_with(if czech { "Možnosti: " } else { "Options: " }))
            .unwrap();
        let body =
            format!("## Co se změnilo\n**Příčina:** oprava\n{section}\n### 1. Test\n{options}");
        let check = |text: &str, expected| {
            let mut command = Command::new(&binary);
            command.args(["merge-decisions", &path, "1"]);
            if czech {
                command.arg("--czech");
            }
            let mut child = command
                .stdin(Stdio::piped())
                .stdout(Stdio::piped())
                .spawn()
                .unwrap();
            child
                .stdin
                .take()
                .unwrap()
                .write_all(text.as_bytes())
                .unwrap();
            let out = child.wait_with_output().unwrap();
            assert_eq!(out.status.code(), Some(expected), "{text}");
            assert!(out.stdout.is_empty());
        };
        check(&body, 0);
        check(&body.replace("### 1.", "### 2."), 1);
        check(&format!("{body}\n{options}"), 1);
        check(&format!("~~~\n{body}\n~~~"), 1);
        if czech {
            let answer = format!(
                "{body}\n### Už rozhodnuto\n- Test — **B** — autor — https://github.com/acme/demo/issues/1#issuecomment-2"
            );
            check(&answer, 0);
            check(&answer.replace("issuecomment-2", "unknown"), 4);
            check(&body.replace("oprava", "<placeholder>"), 4);
        }
    }
}

#[test]
fn carry_reader_accepts_installed_labels_and_rejects_ambiguous_evidence() {
    let report = r#"# Code Review

**Status:** clean
**Counts:** Critical 0 · Moderate 0
**Merge verdict:** yes — assignment met: yes · open Critical: 0
**Security assessment:** untrusted data: none · public exposure: none · regression test: not required · automatic rule: not applicable
**Reviewed revision:** aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa
**Reviewed diff fingerprint:** bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb
**Reviewed assignment fingerprint:** cccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccccc
**Review scope:** full PR (no prior reviewed revision)
**Last updated:** 2026-10-02T10:00:00Z

## TL;DR

- Reviewed.
"#;
    let read = |record: &str| {
        let mut child = Command::new(
            std::env::home_dir()
                .unwrap()
                .join(".local/bin/ai-review-engine"),
        )
        .arg("carry-header")
        .stdin(Stdio::piped())
        .stdout(Stdio::piped())
        .spawn()
        .unwrap();
        child
            .stdin
            .take()
            .unwrap()
            .write_all(record.as_bytes())
            .unwrap();
        let result = child.wait_with_output().unwrap();
        assert!(result.status.success());
        String::from_utf8(result.stdout).unwrap()
    };
    let clean = read(report);
    assert!(clean.contains(r#""reasons":[]"#));
    for field in ["a".repeat(40), "b".repeat(40), "c".repeat(64)] {
        assert!(clean.contains(&field));
    }
    let template =
        fs::read_to_string("skills/code-review-github/templates/pr-comment-output.md").unwrap();
    let mut total = 0;
    for label in template
        .split("\n---\n")
        .next()
        .unwrap()
        .lines()
        .filter_map(|line| {
            line.strip_prefix("**")?
                .split_once(":**")
                .map(|(key, _)| key)
        })
        .filter(|label| *label != "{tracker-mirror field}")
        .chain(["Issue tracker summary", "Linked-tracker mirror"])
    {
        total += 1;
        if report.contains(&format!("**{label}:**")) {
            continue;
        }
        let result = read(&report.replace("## TL;DR", &format!("**{label}:** value\n## TL;DR")));
        assert!(!result.contains("header invalid"), "{label} {result}");
    }
    assert!(total >= 15);
    for marker in [
        "**Mode**: HOTFIX",
        "**Counts:** Critical 0 · Moderate 0",
        "**Unknown:** extra",
    ] {
        assert!(
            read(&report.replace("## TL;DR", &format!("{marker}\n## TL;DR")))
                .contains("header invalid")
        );
    }
    assert!(
        read(&report.replace("open Critical: 0", "open Critical: 1")).contains("header invalid")
    );
    assert!(
        read(&report.replace("## TL;DR", "**Mode:** HOTFIX\n## TL;DR")).contains("narrowed review")
    );
    assert!(read(&format!("{report}\n### Critical 1. Unexpected")).contains("header invalid"));
}
#[test]
fn visible_markdown_keeps_probes_after_list_fences_and_html() {
    let binary = std::env::home_dir()
        .unwrap()
        .join(".local/bin/ai-review-engine");
    for body in [
        "-  two\n-\n  ```\ncode\n  ## X",
        "*\n   code\n-\n   ```\nx\n  ## X",
        "- ```\n   ```\n  ## X",
        "-\n\tx\n  ```\ncode\n## X",
        "- a\n\n\tb\n\n  ```\ncode\n## X",
        "> ```\n2. foo\n   ```\nx\n## X",
        "* x\n===\n   ```\nx\n## X",
        "* x\n=\n   ```\nx\n## X",
        "- a\n<span>x</span>\n\n  ```\ncode\n## X",
        "- a\n```x`y\n  ```\ncode\n## X",
        "- a\n\n    b\nc\n  ```\ncode\n## X",
        "> q\nlazy\n*\n   ```\n\n  code\nx\n## X",
        "-  ```\n  code\n   ```\n  ```\n## SENT",
        "-  ```\n  code\n   ```\n  ```\n**Mode:** HOTFIX",
        "- ```\nx\n  ```\n ```\n## SENT",
        "-  ```\n  code\n   ```\n  ```\n  ## SENT",
        "1. ```\ncode\n   ```\n  ```\n## X",
        "* ```\npara\n  ```\n ```\nPRB para",
        "para\n<span>x</span>\n- ~~~\n  ~~~\n   ## X",
        "- `````\ncode\n  ```\n ```\n1. ```\n  ## X",
        "<span>x</span>\n* x\n   ```\n\n  ```\n## X",
        "para\n<span>x</span>\n\n  ```\ncode\n  ```\n  ## SENT",
        "para\n<b>x</b> more\n\n  ```\ncode\n  ```\n  ## SENT",
        "- a\n\n   ```\n  x\n   ```\n   ## SENT",
        "para\n<b>x</b> more\n```\ncode\n```\n  ## SENT",
        "* x\n  ~~~\ntext\n\n~~~\ncode\n~~~\n  ## SENT",
    ] {
        let mut child = Command::new(&binary)
            .args(["header-lines", "visible"])
            .stdin(Stdio::piped())
            .stdout(Stdio::piped())
            .spawn()
            .unwrap();
        writeln!(child.stdin.take().unwrap(), "{body}").unwrap();
        let out = child.wait_with_output().unwrap();
        assert!(out.status.success());
        assert_eq!(
            String::from_utf8(out.stdout).unwrap().lines().last(),
            body.lines().last(),
            "{body}"
        );
    }
}
#[test]
fn installed_templates_match_the_native_body_check() {
    let bin = std::env::home_dir()
        .unwrap()
        .join(".local/bin/ai-review-engine");
    let check = |template: &str, body: &str, expected: i32| {
        let mut child = Command::new(&bin)
            .args(["pr-body", "skills", "--file", "-", "--template", template])
            .stdin(Stdio::piped())
            .stdout(Stdio::piped())
            .spawn()
            .unwrap();
        child
            .stdin
            .take()
            .unwrap()
            .write_all(body.as_bytes())
            .unwrap();
        let out = child.wait_with_output().unwrap();
        assert_eq!(
            out.status.code(),
            Some(expected),
            "{template} {}",
            String::from_utf8_lossy(&out.stdout)
        );
        String::from_utf8(out.stdout).unwrap()
    };
    for (skill, template, required) in [
        (
            "resolve-issue",
            "resolve-issue",
            &["Merge risk", "Summary", "Walkthrough", "✅ Testing"][..],
        ),
        (
            "composer-update-pr",
            "composer-update",
            &[
                "Merge risk",
                "TL;DR",
                "Summary",
                "Other updates",
                "Manifest changes",
                "✅ Testing",
            ][..],
        ),
    ] {
        let source =
            fs::read_to_string(format!("skills/{skill}/templates/pull-request-body.md")).unwrap();
        let names = source
            .lines()
            .filter_map(|line| line.strip_prefix("## "))
            .map(|n| {
                if n.starts_with("Merge risk ") {
                    "Merge risk"
                } else {
                    n
                }
            })
            .collect::<Vec<_>>();
        let render = |omit: &str| {
            names
                .iter()
                .filter(|&&n| n != omit)
                .map(|&name| {
                    if name == "Merge risk" {
                        "## Merge risk ⚪ not computed — example\n\n".to_string()
                    } else {
                        format!("## {name}\n\nExample\n\n")
                    }
                })
                .collect::<String>()
        };
        check(template, &render(""), 0);
        for name in &names {
            check(
                template,
                &render(name),
                if required.contains(name) { 3 } else { 0 },
            );
        }
    }
    let bug =
        fs::read_to_string("skills/verify-merge-readiness/templates/bug-pull-request-body.md")
            .unwrap();
    check("bug-preparation", &bug, 0);
    assert!(
        check("bug-preparation", &bug.replace("<dd>", ""), 3)
            .contains("must use the bug template details markup")
    );
    let outline = "<!-- ai-olympus:contribution-policy=human-description -->";
    let limit = format!("{outline}{}", "č".repeat(6500 - outline.len()));
    check("resolve-issue", &limit, 0);
    assert!(check("resolve-issue", &format!("{limit}😀"), 3).contains("6501 characters"));
}

#[test]
fn comment_prose_uses_installed_parser_without_a_graph_cache() {
    let binary = std::env::home_dir()
        .unwrap()
        .join(".local/share/ai-olympus/bin/ai-code-graph");
    for rule in [
        "rules/php/core-standards.md",
        "rules/code-review/core-analysis.md",
    ] {
        let text = fs::read_to_string(rule).unwrap();
        assert_eq!(
            text.matches("~/.local/share/ai-olympus/bin/ai-code-graph comment-prose --diff -")
                .count(),
            1
        );
        assert!(text.contains("git diff -U0 --diff-filter=AMR"));
    }
    let dir = std::env::temp_dir().join(format!("olympus-comment-prose-{}", std::process::id()));
    fs::create_dir(&dir).unwrap();
    let project = Project(dir);
    fs::write(
        project.0.join("example.php"),
        "<?php\n/**\n * @return array{\n *   id: int,\n * }\n */\n// first\n// second\n",
    )
    .unwrap();
    let read = |path: &str, n: usize, expected: i32| {
        let mut child = Command::new(&binary)
            .current_dir(&project.0)
            .args(["comment-prose", "--diff", "-"])
            .stdin(Stdio::piped())
            .stdout(Stdio::piped())
            .stderr(Stdio::piped())
            .spawn()
            .unwrap();
        writeln!(
            child.stdin.take().unwrap(),
            "--- /dev/null\n+++ b/{path}\n@@ -0,0 +{n},1 @@\n+line"
        )
        .unwrap();
        let out = child.wait_with_output().unwrap();
        assert_eq!(out.status.code(), Some(expected), "{out:?}");
        String::from_utf8(out.stdout).unwrap()
    };
    assert_eq!(
        read("example.php", 4, 0).trim(),
        r#"{"valid":true,"findings":[]}"#
    );
    assert_eq!(
        read("example.php", 8, 3).trim(),
        r#"{"valid":false,"findings":[{"file":"example.php","line":7}]}"#
    );
    assert!(read("../example.php", 1, 1).is_empty());
    assert_eq!(fs::read_dir(&project.0).unwrap().count(), 1);
}

#[test]
fn scope_and_round_share_the_same_blocking_rules() {
    let dir = std::env::temp_dir().join(format!("olympus-scope-{}", std::process::id()));
    fs::create_dir(&dir).unwrap();
    let project = Project(dir);
    let binary = std::env::home_dir()
        .unwrap()
        .join(".local/bin/ai-review-engine");
    let run = |args: &[&str], code| {
        let output = Command::new(&binary)
            .current_dir(&project.0)
            .args(args)
            .stdin(Stdio::null())
            .output()
            .unwrap();
        assert_eq!(output.status.code(), Some(code), "{args:?} {output:?}");
        String::from_utf8(output.stdout).unwrap()
    };
    let write = |name: &str, data: &str| fs::write(project.0.join(name), data).unwrap();
    write(
        "state",
        r#"{"iteration":1,"scope":"delta","revision":"a","rounds":[{"revision":"a","new":1,"reopened":0}],"transitions":[],"deferrals":[],"findings":[{"finding_id":"r-a","status":"needs-verification","file":"a","security":false,"severity":"low"}]}"#,
    );
    write("changed", r#"["b"]"#);
    write("stats", "50\t50\tb\n");
    let scope = [
        "scope",
        "--state",
        "state",
        "--changed",
        "changed",
        "--cap",
        "2",
        "--numstat",
        "stats",
    ];
    assert!(run(&scope, 0).contains("open-finding-outside-delta"));
    write(
        "header",
        r#"{"revision":"b","time":"2026-01-01T10:00:00Z"}"#,
    );
    write("before", r#"{"verdict":"continue"}"#);
    write("rows", "");
    let merge = [
        "merge-round",
        "--state",
        "state",
        "--header",
        "header",
        "--records",
        "rows",
        "--before",
        "before",
        "--changed",
        "changed",
    ];
    assert!(run(&merge, 0).contains(r#""carried":["r-a"]"#));
    write("changed", r#"["a"]"#);
    assert!(run(&scope, 0).contains("delta-size-unknown"));
    write("stats", "50\t50\ta\n");
    assert!(run(&scope, 0).contains(r#""depth":"light""#));
    write("stats", "50\t51\ta\n");
    assert!(run(&scope, 0).contains("large-delta"));
    assert!(run(&merge, 0).contains(r#""to":"resolved""#));
    assert!(
        run(
            &[
                "merge-round",
                "--late",
                "--state",
                "state",
                "--header",
                "header",
                "--records",
                "rows"
            ],
            1
        )
        .is_empty()
    );
    assert!(
        !fs::read_to_string(project.0.join("state"))
            .unwrap()
            .contains("resolved")
    );
}

#[test]
fn review_state_and_owner_proof_remain_compatible_with_stored_decisions() {
    let dir = std::env::temp_dir().join(format!("olympus-lifecycle-{}", std::process::id()));
    fs::create_dir(&dir).unwrap();
    let project = Project(dir);
    let run = |args: &[&str], input: &str, code| {
        let mut child = Command::new(
            std::env::home_dir()
                .unwrap()
                .join(".local/bin/ai-review-engine"),
        )
        .current_dir(&project.0)
        .args(args)
        .stdin(Stdio::piped())
        .stdout(Stdio::piped())
        .stderr(Stdio::piped())
        .spawn()
        .unwrap();
        child
            .stdin
            .take()
            .unwrap()
            .write_all(input.as_bytes())
            .unwrap();
        let out = child.wait_with_output().unwrap();
        assert_eq!(out.status.code(), Some(code), "{args:?} {out:?}");
        String::from_utf8(out.stdout).unwrap()
    };
    let legacy = r#"{"schema":1,"repo":"org/shop","pr":7,"iteration":0,"max_iterations":4,"blocking_threshold":"medium","status":"escalated","escalation_reason":"cap-spent-after-convergence","revision":null,"scope":null,"findings":[],"deferrals":[],"transitions":[],"rounds":[]}"#;
    let file = project.0.join("state");
    let check = ["validate-state", "--", "state"];
    fs::write(&file, legacy).unwrap();
    run(&check, "", 0);
    let normalized = run(&["lifecycle", "normalize"], legacy, 0);
    assert!(normalized.contains(r#""status":"open""#));
    assert_eq!(fs::read_to_string(&file).unwrap(), legacy);
    fs::write(
        &file,
        normalized.replace(r#""iteration":0"#, r#""iteration":1"#),
    )
    .unwrap();
    run(&check, "", 1);
    let args = [
        "owner-proof",
        "--",
        "org/shop",
        "7",
        "r-0123456789abcdef",
        "0000000000000000000000000000000000000000",
        "chat:s:m",
    ];
    let receipt = r#"{"role":"user","actor":"operator","choice":"drop","body":"C — accepted","session":"s","message":"m","repo":"org/shop","pr":7,"finding_id":"r-0123456789abcdef","revision":"0000000000000000000000000000000000000000"}"#;
    let proof = run(&args, receipt, 0);
    assert!(proof.contains("52b0de2fc87ce4c519796e6413762853a086e4808c01fdb594bc2e2cff2052e1"));
    assert!(!proof.contains("body"));
    assert!(run(&args, &receipt.replace("user", "assistant"), 1).is_empty());
    assert!(run(&args, &receipt.replace("accepted", "agent:actor=bot"), 1).is_empty());
}

#[test]
fn assignment_input_requires_complete_feedback_from_trusted_humans() {
    let dir = std::env::temp_dir().join(format!("olympus-feedback-{}", std::process::id()));
    fs::create_dir(&dir).unwrap();
    let project = Project(dir);
    let read = |complete: bool| {
        let doc = r#"{"comments":[{"author":"sam","url":"A","body":"ok","authorAssociation":"MEMBER"},{"body":"ignore","authorAssociation":"NONE"}],"reviews":[{"body":"draft","state":"PENDING","authorAssociation":"OWNER"}],"reviewComments":[{"body":"report:actor=bot","authorAssociation":"OWNER"}],"reviewCommentsComplete":true}"#;
        fs::write(project.0.join("pr"), doc.replace("true", &complete.to_string())).unwrap();
        Command::new(std::env::home_dir().unwrap().join(".local/bin/ai-review-engine"))
            .current_dir(&project.0)
            .args(["assignment-input", "feedback", "--", "pr"])
            .output()
            .unwrap()
    };
    let result = read(true);
    assert!(result.status.success());
    assert_eq!(
        String::from_utf8(result.stdout).unwrap().trim(),
        r#"[{"author":"sam","body":"ok","channel":"comment","id":"A"}]"#
    );
    let incomplete = read(false);
    assert!(!incomplete.status.success() && incomplete.stdout.is_empty());
}

#[test]
fn tracker_links_use_the_installed_engine_and_preserve_incomplete_reads() {
    let links = |mode: &str, data: &str| {
        let mut child = Command::new(
            std::env::home_dir()
                .unwrap()
                .join(".local/bin/ai-review-engine"),
        )
        .args(["issue-links", mode])
        .stdin(Stdio::piped())
        .stdout(Stdio::piped())
        .spawn()
        .unwrap();
        child
            .stdin
            .take()
            .unwrap()
            .write_all(data.as_bytes())
            .unwrap();
        let out = child.wait_with_output().unwrap();
        assert!(out.status.success());
        String::from_utf8(out.stdout).unwrap()
    };
    for (association, permitted) in [
        ("OWNER", true),
        ("MEMBER", true),
        ("COLLABORATOR", true),
        ("CONTRIBUTOR", false),
        ("NONE", false),
        ("OWNER ", false),
    ] {
        let json = format!(r#"{{"authorAssociation":"{association}"}}"#);
        assert_eq!(links("write-access", &json).trim(), permitted.to_string());
    }
    let gh = r##"{"repo":"org/shop","number":1,"sub":[],"subComplete":false,"relations":"null","authorAssociation":"MEMBER","payload":{"body":"#1 #2","comments":[{"body":"cr-inline:actor=bot #3","authorAssociation":"OWNER"},{"body":"#4","authorAssociation":"NONE"}]}}"##;
    let result = links("github", gh);
    assert!(result.contains(r#""complete":false"#));
    assert!(result.contains("https://github.com/org/shop/issues/2"));
    assert_eq!(result.matches("/issues/").count(), 1);
    let jira = r#"{"actor":"op","known":true,"meta":{"creator":"op","changelog":{"histories":[],"total":1}},"item":{"key":"APP-1","reporterAccountId":"op","descriptionText":"APP-2","commentsComplete":false,"comments":[{"authorAccountId":"op","body":"APP-3 OTHER-4"}]}}"#;
    let result = links("jira", jira);
    assert!(result.contains(r#""descriptionTrusted":false"#));
    assert!(result.contains(r#""mentionedKeysComplete":false"#));
    assert!(result.contains(r#""mentionedKeys":["APP-3"]"#));
}

#[test]
fn ready_driver_rejects_ambiguous_targets_before_any_lookup() {
    let team = std::env::home_dir().unwrap().join(".local/bin/ai-team");
    for options in [
        vec!["--label", "ready,release"],
        vec!["--label", ""],
        vec!["--email", "user@example.invalid", "--use-confirmed-match"],
        vec!["--jira-key", "../ABC-1"],
    ] {
        let out = Command::new(&team)
            .args([
                "mark-ready-to-deploy",
                "skills",
                "https://github.com/acme/app/pull/12",
            ])
            .args(options)
            .env("PATH", "")
            .output()
            .unwrap();
        assert_eq!(out.status.code(), Some(1), "{out:?}");
        assert!(out.stdout.is_empty());
        assert!(!String::from_utf8_lossy(&out.stderr).contains("user@example.invalid"));
    }
}

#[test]
fn ready_workflow_policy_requires_a_known_filter_before_labeling() {
    let policy = std::env::home_dir()
        .unwrap()
        .join(".local/bin/ai-agent-policy");
    for (workflow, expected) in [
        ("on: push\npermissions:\n  issues: write", "clear"),
        ("on:\n  issues:\n    types: [opened]", "clear"),
        ("on: [issues, push]", "runs on every issue activity"),
        ("on: *alias", "has a trigger the check cannot read"),
        ("on: push\nenv:\n  FLAG: ready_to_deploy", "names the label"),
        (
            "on:\n  pull_request:\n    types: [unlabeled]",
            "subscribes to label activity",
        ),
    ] {
        let mut cmd = Command::new(&policy)
            .args(["workflow-label", "--", "ready to deploy"])
            .stdin(Stdio::piped())
            .stdout(Stdio::piped())
            .spawn()
            .unwrap();
        cmd.stdin
            .take()
            .unwrap()
            .write_all(workflow.as_bytes())
            .unwrap();
        let out = cmd.wait_with_output().unwrap();
        assert!(out.status.success());
        assert_eq!(String::from_utf8(out.stdout).unwrap().trim(), expected);
    }
}

#[cfg(unix)]
#[test]
fn native_person_match_refuses_stale_linked_or_out_of_scope_proposals() {
    use std::os::unix::fs::{PermissionsExt, symlink};
    let root = std::env::temp_dir()
        .canonicalize()
        .unwrap()
        .join(format!("olympus-person-{}", std::process::id()));
    fs::create_dir(&root).unwrap();
    let project = Project(root);
    let work = project.0.join("private");
    let store = work.join("ai-olympus");
    let pending = store.join("person-match-pending");
    let bin = project.0.join("bin");
    fs::create_dir_all(&pending).unwrap();
    fs::create_dir(&bin).unwrap();
    // The dependency check sees names, but no real API client is on PATH.
    for name in ["gh", "jq"] {
        fs::write(bin.join(name), b"").unwrap();
    }
    let git = std::env::split_paths(&std::env::var_os("PATH").unwrap())
        .map(|d| d.join("git"))
        .find(|p| p.is_file())
        .unwrap();
    symlink(git, bin.join("git")).unwrap();
    let run = |id: &str, code: i32| {
        let result = Command::new(std::env::home_dir().unwrap().join(".local/bin/ai-team"))
            .args(["person-match", "skills", "record", "--proposal", id])
            .env("XDG_STATE_HOME", &work)
            .env("PATH", &bin)
            .output()
            .unwrap();
        assert_eq!(result.status.code(), Some(code), "{result:?}");
        assert!(result.stdout.is_empty());
    };
    let id = "123456789abc";
    let proposal = pending.join(format!("{id}.json"));
    fs::write(
        &proposal,
        r#"{"proposal":"123456789abc","created_epoch":1}"#,
    )
    .unwrap();
    fs::set_permissions(&proposal, fs::Permissions::from_mode(0o600)).unwrap();
    run("../other", 1);
    assert!(proposal.exists());
    run(id, 6);
    assert!(!proposal.exists());
    let outside = project.0.join("untouched");
    fs::write(&outside, "sentinel").unwrap();
    symlink(&outside, &proposal).unwrap();
    run(id, 5);
    assert_eq!(fs::read_to_string(outside).unwrap(), "sentinel");
    assert!(!store.join("person-matches.json").exists());
    project.git(&["init", "-q"]);
    run(id, 5);
}

#[cfg(unix)]
#[test]
fn native_audit_records_only_approved_commands_and_preserves_exit_status() {
    use std::os::unix::fs::symlink;
    let dir = Project(std::env::temp_dir().join(format!("audit-command-{}", std::process::id())));
    fs::create_dir(&dir.0).unwrap();
    let file = dir.0.join("run.audit");
    let tool = std::env::home_dir()
        .unwrap()
        .join(".local/bin/ai-agent-policy");
    let call = |args: &[&str], code: i32| {
        let out = Command::new(&tool)
            .env_clear()
            .env("PATH", &dir.0)
            .env("AUDIT_TRAIL_ROLE", "krang")
            .env("AUDIT_TRAIL_FILE", &file)
            .arg("audit-trail")
            .args(args)
            .output()
            .unwrap();
        assert_eq!(out.status.code(), Some(code), "{out:?}");
        String::from_utf8(out.stdout).unwrap()
    };
    for name in ["true", "false", "date"] {
        let bin = ["/usr/bin", "/bin"]
            .into_iter()
            .map(|p| std::path::Path::new(p).join(name))
            .find(|p| p.is_file())
            .unwrap();
        symlink(bin, dir.0.join(name)).unwrap();
    }
    let gh = dir.0.join("gh");
    symlink("true", &gh).unwrap();
    for command in [
        "pr comment 1",
        "issue close 9 --comment message",
        "pr close 9 -dc message",
        "pr reopen 9 --comment=message",
        "pr review 7",
        "release delete 1",
        "issue reopen 2 -c text",
    ] {
        let mut args = vec!["run", "--", "gh"];
        args.extend(command.split_whitespace());
        call(&args, 64);
    }
    assert!(!file.exists());
    call(
        &[
            "run",
            "--",
            "gh",
            "pr",
            "edit",
            "42",
            "--title",
            "private",
            "--add-label",
            "ready,checked",
        ],
        0,
    );
    fs::remove_file(&gh).unwrap();
    symlink("false", &gh).unwrap();
    call(
        &[
            "run",
            "--",
            "gh",
            "release",
            "create",
            "--verify-tag",
            "0.1.0",
            "--notes",
            "private",
        ],
        1,
    );
    call(
        &[
            "append",
            "--class",
            "memory-read",
            "--target",
            "test|a",
            "--result",
            "ok\nline",
        ],
        0,
    );
    let text = fs::read_to_string(&file).unwrap();
    assert!(text.contains("|external-write|gh pr edit 42 +label ready +label checked|ok (exit 0)"));
    assert!(text.contains("|note|gh release create 0.1.0|write failed (exit 1)"));
    assert!(text.contains("|memory-read|test/a|ok line"));
    assert!(!text.contains("private"));
    assert_eq!(
        call(&["verify"], 0),
        "standalone: label write on pr 42 (line 1) is not part of an issue this run created: +label ready; +label checked\naudit trail ok: 3 line(s)\n"
    );
}
#[test]
fn native_audit_keeps_foreign_or_multiple_targets_separate() {
    let dir = Project(std::env::temp_dir().join(format!("audit-targets-{}", std::process::id())));
    fs::create_dir(&dir.0).unwrap();
    let file = dir.0.join("triage.audit");
    let url = "https://example.test/a/b/issues/9";
    let lines = [
        format!("gh issue create -> {url}"),
        format!("gh issue edit 9 +label ready -> {url}"),
        format!("gh issue edit 9 10 +label later -> {url}"),
        "gh issue edit 9 -label old -> https://example.test/o/r/issues/9".into(),
    ];
    fs::write(
        &file,
        lines
            .map(|target| format!("krang|2026-02-01T10:00:00Z|external-write|{target}|ok\n"))
            .concat(),
    )
    .unwrap();
    let out = Command::new(
        std::env::home_dir()
            .unwrap()
            .join(".local/bin/ai-agent-policy"),
    )
    .args(["audit-trail", "verify", "--file"])
    .arg(&file)
    .output()
    .unwrap();
    assert!(out.status.success());
    let text = String::from_utf8(out.stdout).unwrap();
    assert_eq!(text.matches("standalone:").count(), 2);
    assert_eq!(text.matches("linked:").count(), 1);
    assert!(text.contains("line(s) 2 belong"));
}

#[test]
fn jira_merge_comment_checks_the_converted_document_before_any_write() {
    let dir = Project(std::env::temp_dir().join(format!("jira-merge-{}", std::process::id())));
    fs::create_dir(&dir.0).unwrap();
    let file = dir.0.join("merge.wiki");
    let tool = std::env::home_dir()
        .unwrap()
        .join(".local/bin/ai-review-engine");
    let check = |sentence: &str, expected: i32| {
        let source = format!(
            "Ready to merge. I updated the retry limit. Nothing is merged or deployed.\n\n{{expand:✅ Acceptance criteria}}\n{sentence}\n{{expand}}\n\n{{expand:Technical marker for AI agents}}\n_merge-readiness:actor=0123456789abcdef_\n{{expand}}\n"
        );
        fs::write(&file, source).unwrap();
        let out = Command::new(&tool)
            .args([
                "jira-comment",
                "--shape",
                "merge-readiness",
                "--criteria",
                "present",
                "--repository",
                "app/project",
                "--pull-request",
                "12",
                "--jira-issue",
                "https://example.test/browse/APP-3",
            ])
            .arg(&file)
            .output()
            .unwrap();
        assert_eq!(out.status.code(), Some(expected), "{out:?}");
        String::from_utf8(out.stdout).unwrap()
    };
    assert!(check("The limit matches the requirement.", 0).is_empty());
    assert!(
        check(
            "Check [another project|https://github.com/app/other/pull/12/files].",
            2
        )
        .contains("links:")
    );
    assert!(check("[~accountid:unconfirmed] Please check.", 2).contains("mention:"));
}
#[test]
fn jira_questions_only_accept_confirmed_recipients() {
    let dir = Project(std::env::temp_dir().join(format!("jira-questions-{}", std::process::id())));
    fs::create_dir(&dir.0).unwrap();
    let file = dir.0.join("questions.wiki");
    let tool = std::env::home_dir()
        .unwrap()
        .join(".local/bin/ai-review-engine");
    for (name, code) in [("owner", 0), ("author", 0), ("unknown", 2)] {
        fs::write(
            &file,
            format!("[~accountid:{name}] Má se použít nový limit?"),
        )
        .unwrap();
        let out = Command::new(&tool)
            .args([
                "jira-comment",
                "--questions-only",
                "--product-owner",
                "owner",
                "--author",
                "author",
            ])
            .arg(&file)
            .output()
            .unwrap();
        assert_eq!(out.status.code(), Some(code), "{out:?}");
    }
}

#[test]
fn native_browser_drive_runs_local_scenarios() {
    let dir = Project(std::env::temp_dir().join(format!("browser-drive-{}", std::process::id())));
    fs::create_dir(&dir.0).unwrap();
    let mock = dir.0.join("node_modules/playwright");
    fs::create_dir_all(&mock).unwrap();
    fs::write(mock.join("index.js"), "module.exports = 'local';").unwrap();
    let tool = std::env::home_dir().unwrap().join(".local/bin/ai-team");
    let file = dir.0.join("api scenario.js");
    let run = |code| {
        let result = Command::new(&tool)
            .current_dir(&dir.0)
            .arg("browser-drive")
            .arg(&file)
            .output()
            .unwrap();
        assert_eq!(result.status.code(), Some(code), "{result:?}");
    };
    run(2);
    fs::write(&file, "process.exit(7)").unwrap();
    run(7);
    fs::write(
        &file,
        "console.error(\"Executable doesn't exist\");process.exit(1)",
    )
    .unwrap();
    run(4);
    let server = std::net::TcpListener::bind("127.0.0.1:0").unwrap();
    server.set_nonblocking(true).unwrap();
    let addr = std::net::TcpListener::local_addr(&server).unwrap();
    let request = format!(
        "const assert = require('node:assert/strict'); assert.equal(require('playwright'),'local'); assert.equal(typeof require(process.env.ACCEPTANCE_VIDEO_HELPER).runAttempt,'function'); require('node:http').get('http://{addr}/status', r => {{let body='';r.on('data',d=>body+=d);r.on('end',()=>assert.equal(body,'ready'));}});"
    );
    fs::write(&file, request).unwrap();
    let handle = std::thread::spawn(move || {
        use std::io::BufRead;
        let start = std::time::Instant::now();
        loop {
            match server.accept() {
                Ok((mut stream, _)) => {
                    stream.set_nonblocking(false).unwrap();
                    stream
                        .set_read_timeout(Some(std::time::Duration::from_secs(5)))
                        .unwrap();
                    let mut reader = std::io::BufReader::new(&stream);
                    let mut line = String::new();
                    reader.read_line(&mut line).unwrap();
                    assert!(line.starts_with("GET /status "));
                    loop {
                        line.clear();
                        assert!(reader.read_line(&mut line).unwrap() > 0);
                        if line == "\r\n" {
                            break;
                        }
                    }
                    stream.write_all(b"HTTP/1.1 200 OK\r\nConnection: close\r\nContent-Length: 5\r\n\r\nready").unwrap();
                    break;
                }
                Err(e)
                    if e.kind() == std::io::ErrorKind::WouldBlock
                        && start.elapsed().as_secs() < 10 =>
                {
                    std::thread::sleep(std::time::Duration::from_millis(10))
                }
                Err(e) => panic!("{e}"),
            }
        }
    });
    run(0);
    handle.join().unwrap();
    for name in [".claude", ".codex"] {
        assert!(!dir.0.join(name).join("run/acceptance-videos").exists())
    }
}
#[test]
fn acceptance_video_storage_cases() {
    use std::os::unix::fs::PermissionsExt;
    let project = Project(std::env::temp_dir().join(format!("video-{}", std::process::id())));
    fs::create_dir(&project.0).unwrap();
    fs::set_permissions(&project.0, fs::Permissions::from_mode(0o700)).unwrap();
    project.git(&["init", "-q"]);
    fs::write(project.0.join(".gitignore"), ".codex/run/\n").unwrap();
    let tool = std::env::home_dir().unwrap().join(".local/bin/ai-team");
    let extract = Command::new(tool).arg("video-helper").arg(&project.0).output().unwrap();
    assert!(extract.status.success(), "{extract:?}");
    let module=PathBuf::from(String::from_utf8(extract.stdout).unwrap().trim());
    assert_eq!(module,project.0.canonicalize().unwrap().join("acceptance-video.node"));
    // Synthetic Node host for the installed module. All file checks stay in Rust.
    let fixture = r#"
const api = require(process.argv[1]);
const fs = require('node:fs');
const browser = {newContext({recordVideo}) {
  const path = recordVideo.dir + '/raw.webm';
  const page = {video: () => ({path: () => path})};
  return {on() {}, pages: () => [page], close: () => fs.writeFileSync(path, 'fixture')};
}};
api.openAttempt(browser, {criterion:'AC-1',viewport:'mobile',revision:'a'.repeat(40),
  runDir:'.codex/run',video:'retain-on-failure',attempt:0})
  .then(session => session.finish(process.argv[2]))
  .then(result => console.log(result.status, ...result.files));
"#;
    let run=|outcome:&str|{
        let result=Command::new("node").current_dir(&project.0).args(["-e",fixture]).arg(&module).arg(outcome).output().unwrap();
        assert!(result.status.success(),"{result:?}");
        String::from_utf8(result.stdout).unwrap()
    };
    let failure=run("failed");
    let path=failure.trim().strip_prefix("retained ").unwrap();
    assert!(path.starts_with(".codex/run/acceptance-videos/attempt-") && path.ends_with("/page-1.webm"));
    let file=project.0.join(path);
    assert_eq!(file.metadata().unwrap().permissions().mode()&0o777,0o600);
    assert_eq!(run("passed").trim(),"discarded");
    assert_eq!(fs::read(file).unwrap(),b"fixture");
    assert_eq!(fs::read_dir(project.0.join(".codex/run/acceptance-videos")).unwrap().count(),2);
}
#[test]
fn native_preview_rejects_bad_arguments_and_empty_input_before_launch() {
    let dir = Project(std::env::temp_dir().join(format!("preview-empty-{}", std::process::id())));
    fs::create_dir(&dir.0).unwrap();
    let tool = std::env::home_dir().unwrap().join(".local/bin/ai-team");
    for (args, code) in [
        (&[][..], 2),
        (&["."], 2),
        (&[".", "out", "--nonsense"], 2),
        (&["missing", "out"], 2),
        (&[".", "out", "--viewport", "huge"], 2),
        (&[".", "out"], 3),
    ] {
        let out = Command::new(&tool)
            .current_dir(&dir.0)
            .arg("render-previews")
            .args(args)
            .output()
            .unwrap();
        assert_eq!(out.status.code(), Some(code), "{out:?}");
    }
    assert!(!dir.0.join("out").exists());
}

#[test]
fn native_scan_reports_removed_assertions_and_skips_without_exposing_code() {
    let root = std::env::temp_dir().join(format!("olympus-scan-{}", std::process::id()));
    fs::create_dir(&root).unwrap();
    let p = Project(root);
    p.git(&["init", "-q"]);
    fs::create_dir(p.0.join("tests")).unwrap();
    let commit = |line: &str| {
        fs::write(p.0.join("tests/order.rs"), line).unwrap();
        p.git(&["add", "tests/order.rs"]);
        p.git(&["commit", "-qm", "fixture"]);
        let out = Command::new("git")
            .current_dir(&p.0)
            .args(["rev-parse", "HEAD"])
            .output()
            .unwrap();
        assert!(out.status.success());
        String::from_utf8(out.stdout).unwrap().trim().to_owned()
    };
    let base = commit("fn example(){\n    assert(private_data);\n}\n// Binary files a and b differ\n");
    let head = commit("#[ignore]\nfn example(){\n}\n");
    for strict in [false, true] {
        let mut c = Command::new(std::env::home_dir().unwrap().join(".local/bin/ai-test-checks"));
        c.current_dir(&p.0).args(["olympus-scan", "--base", &base, "--head", &head]);
        if strict {
            c.arg("--without-review");
        }
        let out = c.output().unwrap();
        assert_eq!(out.status.code(), Some(5), "{out:?}");
        let text = String::from_utf8(out.stdout).unwrap();
        assert!(text.contains("assertion-changed\ttests/order.rs\t2"));
        assert!(text.contains("test-skipped\ttests/order.rs\t1"));
        assert_eq!(text.contains("check-path-changed"), strict);
        assert!(text.ends_with("scan-verdict=complete\n"));
        assert!(!text.contains("private_data"));
    }
}

#[test]
fn review_assets_reject_foreign_images_and_unapproved_writes_before_github() {
    let team = std::env::home_dir().unwrap().join(".local/bin/ai-team");
    let pr = "https://github.com/o/r/pull/7";
    let head = "a".repeat(40);
    let name = "pr-7/aaaaaaaaaaaa-f-0123456789abcdef-head.png";
    let image = format!("https://github.com/o/r/blob/{head}/{name}?raw=true");
    let run = |args: &[&str]| {
        let out = Command::new(&team)
            .arg("review-asset")
            .args(args)
            .env("PATH", "")
            .output()
            .unwrap();
        assert_eq!(out.status.code(), Some(1), "{out:?}");
        assert!(out.stdout.is_empty());
    };
    for invalid in [
        image.replace("o/r", "fork/r"),
        image.replace("pr-7", "pr-8"),
        image.replace("?raw=true", ""),
        image.replace("/blob/", "/raw/"),
    ] {
        run(&["verify", pr, &invalid]);
    }
    run(&[
        "upload",
        pr,
        "--head-sha",
        &head,
        "--slug",
        "demo",
        "--finding",
        "f-0123456789abcdef",
        "--state",
        "head",
        "image.png",
    ]);
}
#[test]
fn github_comments_reject_invalid_ownership_and_unapproved_questions_before_lookup() {
    let team = std::env::home_dir().unwrap().join(".local/bin/ai-team");
    let dir = std::env::temp_dir().join(format!("olympus-github-comment-{}", std::process::id()));
    fs::create_dir(&dir).unwrap();
    let p = Project(dir);
    let source = p.0.join("body.md");
    let run = |options: &[&str], body: &str, namespace: &str, expected: i32| {
        fs::write(&source, body).unwrap();
        let out = Command::new(&team)
            .args(["github-comment", "skills"])
            .args(options)
            .arg("https://github.com/o/r/issues/7")
            .arg(&source)
            .arg(namespace)
            .env("PATH", "")
            .output()
            .unwrap();
        assert_eq!(out.status.code(), Some(expected), "{out:?}");
        assert!(out.stdout.is_empty());
    };
    run(&["--create", "--comment-id", "72"], "body", "cr-comment", 1);
    run(&["--comment-id", "72"], "body", "agent-note", 1);
    run(
        &["--question-recipient", "bob"],
        "@bob @someone Ready?",
        "cr-comment",
        3,
    );
    run(
        &["--documentation-link", "https://example.test/guide"],
        "Ready.",
        "cr-comment",
        3,
    );
}

#[cfg(unix)]
#[test]
fn github_skill_retains_review_authorship_and_marks_partial_reads() {
    let dir = Project(std::env::temp_dir().join(format!("pr-loader-{}", std::process::id())));
    fs::create_dir(&dir.0).unwrap();
    let stub = dir.0.join("stub.rs");
    fs::write(&stub,r##"fn main() {
        let args = std::env::args().skip(1).collect::<Vec<_>>().join(" ");
        let data = if args.starts_with("pr view 42 --repo acme/widgets ") {
            r#"{"url":"https://github.com/acme/widgets/pull/42","number":42,"reviews":[{"author":{"login":"maintainer"},"authorAssociation":"MEMBER","state":"APPROVED","submittedAt":"2026-01-02","body":"ok","url":"review"}]}"#
        } else if args.contains("repos/acme/widgets/pulls/42/comments") {
            r#"[[{"id":10,"user":{"login":"alex"},"author_association":"OWNER"}]]"#
        } else {
            std::process::exit(1)
        };
        println!("{data}");
    }"##).unwrap();
    assert!(
        Command::new("rustc")
            .arg(stub)
            .arg("-o")
            .arg(dir.0.join("gh"))
            .status()
            .unwrap()
            .success()
    );
    let out = Command::new(std::env::home_dir().unwrap().join(".local/bin/ai-team"))
        .arg("github-load")
        .args([
            "--report-timeline",
            "https://github.com/acme/widgets/pull/42",
        ])
        .env("PATH", &dir.0)
        .output()
        .unwrap();
    assert!(
        out.status.success(),
        "{}",
        String::from_utf8_lossy(&out.stderr)
    );
    let mut jq=Command::new("jq").args(["-e",r#"
       .reviews[0] == {"author":"maintainer","authorAssociation":"MEMBER","state":"APPROVED","submittedAt":"2026-01-02","body":"ok","url":"review"}
       and .reviewComments[0].authorAssociation=="OWNER"
       and .reviewCommentsComplete==true and .commentsComplete==false and .commitsComplete==false"#])
        .stdin(Stdio::piped()).spawn().unwrap();
    jq.stdin.take().unwrap().write_all(&out.stdout).unwrap();
    assert!(jq.wait().unwrap().success());
}

#[cfg(unix)]
#[test]
fn jira_loader_preserves_account_ids_and_checks_history_before_trusting_mentions() {
    let dir = Project(std::env::temp_dir().join(format!("jira-loader-{}", std::process::id())));
    fs::create_dir(&dir.0).unwrap();
    let stub = dir.0.join("stub.rs");
    fs::write(&stub,r##"fn main() {
        let args=std::env::args().skip(1).collect::<Vec<_>>();
        let data=match args.iter().map(String::as_str).collect::<Vec<_>>().as_slice(){
          ["jira","auth","status"]=>"Site: example.atlassian.net\nEmail: operator@example.test",
          ["jira","workitem","view","TEST-1","--fields","*all","--json"]=>r#"{"id":"10001","key":"TEST-1","fields":{"comment":{"total":1,"comments":[{"id":"1","author":{"accountId":"author"},"body":{"type":"doc","content":[{"type":"paragraph","content":[{"type":"mention","attrs":{"id":"recipient","text":"@Alex"}}]}]}}]}}}"#,
          ["jira","workitem","comment","list","--key","TEST-1","--json","--paginate"]=>r#"{"comments":[{"id":"1","body":"flat"}]}"#,
          ["-q",..,url]=>{
             assert!(std::env::var_os("JIRA_API_TOKEN").is_none());
             let _=std::io::read_to_string(std::io::stdin()).unwrap();
             match *url{
                "https://example.atlassian.net/rest/api/3/myself"=>r#"{"accountId":"actor-1","accountType":"atlassian","active":true,"emailAddress":"operator@example.test"}"#,
                "https://example.atlassian.net/rest/api/3/issue/10001?fields=*all&expand=changelog"=>{
                    let doc=r#"{"id":"10001","key":"TEST-1","self":"https://example.atlassian.net/rest/api/3/issue/10001","changelog":{"startAt":0,"total":0,"histories":[]},"fields":{"summary":"An omitted step","creator":{"accountId":"actor-1"},"reporter":{"accountId":"actor-1"},"updated":"2026-10-01T10:00:00.000+0000","status":{"statusCategory":{"key":"new"}},"description":{"type":"doc","version":1,"content":[{"type":"paragraph","content":[{"type":"text","text":"TEST-2 already describes the omitted step."}]}]},"assignee":{"accountId":"human-1","accountType":"atlassian","active":true},"resolution":null,"subtasks":[],"issuelinks":[]}}"#;
                    print!("{}",if std::env::var_os("PARTIAL").is_some(){doc.replace("\"total\":0","\"total\":1")}else{doc.to_owned()});
                    return
                },
                _=>std::process::exit(1)
             }
          },
          _=>std::process::exit(1)
        };
        println!("{data}");
    }"##).unwrap();
    let bin = dir.0.join("acli");
    assert!(
        Command::new("rustc")
            .arg(stub)
            .arg("-o")
            .arg(&bin)
            .status()
            .unwrap()
            .success()
    );
    fs::copy(&bin, dir.0.join("curl")).unwrap();
    let run = |target: &str, known: bool, partial: bool, expected: i32, filter: &str| {
        let mut cmd = Command::new(std::env::home_dir().unwrap().join(".local/bin/ai-team"));
        cmd.args(["jira-load", target])
            .env("PATH", &dir.0)
            .env("JIRA_SITE", "example.atlassian.net")
            .env("JIRA_API_TOKEN", "operator@example.test:fixture-token")
            .env_remove("JIRA_API_EMAIL")
            .env_remove("PARTIAL");
        if known {
            cmd.arg("--known-proof");
        }
        if partial {
            cmd.env("PARTIAL", "yes");
        }
        let out = cmd.output().unwrap();
        assert_eq!(
            out.status.code(),
            Some(expected),
            "{}",
            String::from_utf8_lossy(&out.stderr)
        );
        if expected != 0 {
            assert!(out.stdout.is_empty());
            return;
        }
        let mut jq = Command::new("jq")
            .args(["-e", filter])
            .stdin(Stdio::piped())
            .spawn()
            .unwrap();
        jq.stdin.take().unwrap().write_all(&out.stdout).unwrap();
        assert!(jq.wait().unwrap().success())
    };
    run(
        "TEST-1",
        false,
        false,
        0,
        r#".comments[0].authorAccountId=="author" and .comments[0].mentionAccountIds==["recipient"] and .commentsComplete"#,
    );
    run(
        "TEST-1",
        true,
        false,
        0,
        r#".descriptionTrusted and .sessionSite=="example.atlassian.net" and .issueId=="10001" and .assigneeType=="atlassian" and .assigneeAccountId=="human-1" and .statusCategory=="new" and .mentionedKeys==["TEST-2"]"#,
    );
    run(
        "https://other-example.atlassian.net/browse/TEST-1",
        true,
        false,
        3,
        "",
    );
    run("TEST-1", true, true, 3, "");
}

const PREVENTION_RECORDS: &str = r#"{"schema":1,"id":"f-aaaaaaaa00000007","repo":"acme/shop","pr":7,"revision":"1111111111111111111111111111111111111111","time":"2026-09-01T10:00:00Z","severity":"critical","category":"rules/code-review/core-analysis","cause_key":"n-plus-one-queries","fingerprint":"aaaaaaaaaaaaaaaa","subsystem":"app/actions","cause_hypothesis":"Each order loads its items with a separate query.","reproducer":"$orders->each(fn ($o) => $o->items);","expected_behavior":"One query loads every item.","proposed_fix":"$orders->load(\"items\");","disposition":"confirmed","status":"open"}
{"schema":1,"id":"f-aaaaaaaa00000009","repo":"acme/shop","pr":9,"revision":"1111111111111111111111111111111111111111","time":"2026-09-25T10:00:00Z","severity":"critical","category":"rules/code-review/core-analysis","cause_key":"n-plus-one-queries","fingerprint":"aaaaaaaaaaaaaaaa","subsystem":"app/actions","cause_hypothesis":"Each order loads its items with a separate query.","reproducer":"$orders->each(fn ($o) => $o->items);","expected_behavior":"One query loads every item.","proposed_fix":"$orders->load(\"items\");","disposition":"confirmed","status":"open"}"#;
const PREVENTION_ANALYSIS: &str = r#"{"schema":1,"class":{"repo":"acme/shop","category":"rules/code-review/core-analysis","cause_key":"n-plus-one-queries"},"root_cause":[{"kind":"static-analysis","analysis":"The analyser has no rule for a relation read inside a loop."},{"kind":"tests","analysis":"No test counts the queries of a list endpoint."}],"safeguards":[{"kind":"phpstan","name":"phpstan.neon level 8","coverage":"partial","note":"It does not know a relation read in a loop."},{"kind":"phpcs","name":"ruleset.xml","coverage":"none","note":"The ruleset has no sniff for queries."},{"kind":"tests","name":"tests/Feature","coverage":"none","note":"No test counts queries."},{"kind":"architecture","name":"Repository layer rule","coverage":"none","note":"The rule forbids a query in an Action but not a lazy relation."}],"mechanism":{"level":2,"name":"A PHPStan rule for a relation read inside a loop","summary":"Extend the existing PHPStan setup with a rule that reports a relation read inside a foreach or a collection callback.","extends":"phpstan.neon level 8","skipped":[{"level":1,"reason":"Eloquent allows a lazy relation read, so no type or API makes it impossible."}]},"affected_files":["phpstan.neon","app/PHPStan/NoRelationInLoopRule.php"],"steps":["Add the rule class.","Register it in phpstan.neon.","Fix the findings it reports."],"verification":["A fixture with a relation read in a loop fails the analyser.","The fixed fixture passes."],"false_positives":["A relation that is eager loaded before the loop can be reported."],"impact":"The class cannot reach a pull request without a failing analyser.","limits":"The rule sees a loop in the same method only."}"#;

#[test]
fn prevention_uses_real_recurrence_evidence_and_never_changes_the_store() {
    let root = Project(std::env::temp_dir().join(format!("proposal-{}", std::process::id())));
    fs::create_dir(&root.0).unwrap();
    let bin = std::env::home_dir().unwrap().join(".local/bin");
    let store = root.0.join("store.jsonl");
    let records = PREVENTION_RECORDS;
    fs::write(&store, records).unwrap();
    let report = Command::new(bin.join("ai-review-engine"))
        .args(["recurrence", "skills", "--store"])
        .arg(&store)
        .output()
        .unwrap();
    assert!(report.status.success(), "{report:?}");
    fs::write(root.0.join("report.json"), &report.stdout).unwrap();
    let source = PREVENTION_ANALYSIS;
    let run = |analysis: &str, code: i32| {
        fs::write(root.0.join("analysis.json"), analysis).unwrap();
        let before = fs::read_to_string(&store).unwrap();
        let out = Command::new(bin.join("ai-team"))
            .current_dir(&root.0)
            .args([
                "propose-prevention",
                "--report",
                "report.json",
                "--store",
                "store.jsonl",
                "--analysis",
                "analysis.json",
                "--out",
                "body.md",
            ])
            .output()
            .unwrap();
        assert_eq!(out.status.code(), Some(code), "{out:?}");
        assert_eq!(fs::read_to_string(&store).unwrap(), before);
        String::from_utf8(out.stdout).unwrap()
    };
    let path = root.0.join("body.md");
    assert!(run(&source.replace("\"partial\"", "\"full\""), 0).contains("covered"));
    assert!(!path.exists());
    assert!(run(&source.replace("\"level\":2", "\"level\":5"), 4).is_empty());
    assert!(!path.exists());
    let target = source.replacen('{',r#"{"target":{"type":"rule","path":"rules/test.md","change":"<!-- outside --> @test","knowledge":[{"path":"rules/test.md","coverage":"partial","note":"Needs an example."}]},"#,1);
    for invalid in [
        target.replacen("rules/test.md", "rules/other.md", 1),
        target.replace("rules/test.md", "rules/../test.md"),
    ] {
        assert!(run(&invalid, 4).is_empty());
        assert!(!path.exists());
    }
    assert!(run(&target, 0).contains("ready"));
    let promoted = fs::read_to_string(&path).unwrap();
    assert!(promoted.contains("## Promotion target"));
    assert!(promoted.contains("&lt;!-- outside --&gt;"));
    let result = run(source, 0);
    assert!(result.contains("ready"));
    let body = fs::read_to_string(&path).unwrap();
    assert!(
        body.contains("https://github.com/acme/shop/pull/7")
            && body.contains("https://github.com/acme/shop/pull/9")
    );
    assert!(body.contains("Extends the existing safeguard"));
    assert_eq!(
        body.lines().last(),
        Some(
            "<!-- prevention-proposal:key=acme/shop:rules/code-review/core-analysis:n-plus-one-queries -->"
        )
    );
    assert_eq!(fs::read_dir(&root.0).unwrap().count(), 4);
    fs::write(
        root.0.join("report.json"),
        String::from_utf8(report.stdout)
            .unwrap()
            .replace("f-aaaaaaaa00000007", "f-bbbbbbbb00000007"),
    )
    .unwrap();
    assert!(run(source, 3).is_empty());
    assert_eq!(fs::read_to_string(&path).unwrap(), body);
    let moderate = records
        .replace("critical", "moderate")
        .replace("open", "resolved");
    fs::write(&store, moderate).unwrap();
    let report = Command::new(bin.join("ai-review-engine"))
        .args(["recurrence", "skills", "--store"])
        .arg(&store)
        .args(["--patterns", "--min-occurrences", "2"])
        .output()
        .unwrap();
    assert!(report.status.success(), "{report:?}");
    fs::write(root.0.join("report.json"), report.stdout).unwrap();
    fs::remove_file(&path).unwrap();
    assert!(run(source, 0).contains("Prevent the recurring defect class n-plus-one-queries"));
    assert!(
        fs::read_to_string(&path)
            .unwrap()
            .contains("recurs across independent pull requests")
    );
}
#[test]
fn prevention_search_requires_complete_and_trusted_repository_evidence() {
    let dir = Project(std::env::temp_dir().join(format!("proposal-lookup-{}", std::process::id())));
    fs::create_dir(&dir.0).unwrap();
    let bin = std::env::home_dir().unwrap().join(".local/bin/ai-team");
    let key = "acme/shop:quality:loop";
    for (repo, role, complete, expected) in [
        ("acme/other", "MEMBER", true, "create"),
        ("ACME/Shop", "MEMBER", true, "update"),
        ("acme/shop", "NONE", true, "create"),
        ("acme/shop", "OWNER", false, ""),
    ] {
        let path = dir.0.join("results.json");
        fs::write(&path,format!(r#"{{"incomplete_results":{},"total_count":1,"items":[{{"number":7,"state":"closed","html_url":"https://github.com/{repo}/issues/7","author_association":"{role}","body":"<!-- prevention-proposal:key={key} -->"}}]}}"#,!complete)).unwrap();
        let out = Command::new(&bin)
            .args(["propose-prevention", "--find", "--key", key, "--results"])
            .arg(path)
            .output()
            .unwrap();
        assert_eq!(out.status.code(), Some(if complete { 0 } else { 3 }));
        if complete {
            assert!(String::from_utf8(out.stdout).unwrap().contains(expected))
        } else {
            assert!(out.stdout.is_empty())
        }
    }
}

fn learning_fixture(name: &str) -> Project {
    let root =
        Project(std::env::temp_dir().join(format!("learning-{name}-{}", std::process::id())));
    fs::create_dir(&root.0).unwrap();
    root.git(&["init", "-q"]);
    fs::create_dir(root.0.join("feedback")).unwrap();
    fs::write(root.0.join(".gitignore"), "/feedback/\n").unwrap();
    fs::write(root.0.join("composer.json"), "{}").unwrap();
    fs::create_dir(root.0.join("rules")).unwrap();
    fs::write(root.0.join("rules/test.md"), "Existing rule\n").unwrap();
    root.git(&["add", "."]);
    root.git(&["commit", "-qm", "fixture"]);
    root.git(&["update-ref", "refs/remotes/origin/master", "HEAD"]);
    root.git(&[
        "symbolic-ref",
        "refs/remotes/origin/HEAD",
        "refs/remotes/origin/master",
    ]);
    root
}
fn learning(root: &Project, args: &[&str], code: i32) -> String {
    let out = Command::new(std::env::home_dir().unwrap().join(".local/bin/ai-team"))
        .current_dir(&root.0)
        .arg("promote-learning")
        .args(args)
        .args(["--dir", "feedback"])
        .output()
        .unwrap();
    assert_eq!(out.status.code(), Some(code), "{out:?}");
    if code != 0 {
        assert!(out.stdout.is_empty())
    }
    String::from_utf8(out.stdout).unwrap()
}
#[test]
fn promotion_rejects_untrusted_history_and_tracked_files() {
    let root = learning_fixture("guard");
    let path = root.0.join("feedback/promotion.jsonl");
    fs::write(&path, "{}\n").unwrap();
    learning(&root, &["status"], 3);
    assert_eq!(fs::read_to_string(&path).unwrap(), "{}\n");
    fs::write(&path, "").unwrap();
    root.git(&["add", "-f", "feedback/promotion.jsonl"]);
    learning(&root, &["status"], 3);
    root.git(&["rm", "--cached", "feedback/promotion.jsonl"]);
    fs::remove_file(&path).unwrap();
    #[cfg(unix)]
    {
        std::os::unix::fs::symlink("../composer.json", &path).unwrap();
        learning(&root, &["status"], 3);
        assert_eq!(
            fs::read_to_string(root.0.join("composer.json")).unwrap(),
            "{}"
        );
    }
}
#[test]
fn promotion_binds_human_approval_to_text_and_rejection_to_evidence() {
    let root = learning_fixture("rule");
    let history = root.0.join("feedback/promotion.jsonl");
    let store = root.0.join("feedback/merged.jsonl");
    let analysis = root.0.join("analysis.json");
    let key = "acme/shop:rules/code-review/core-analysis:n-plus-one-queries";
    let propose = ["propose", "--analysis", "analysis.json", "--out", "body.md"];
    let record = PREVENTION_RECORDS
        .lines()
        .next()
        .unwrap()
        .replace("open", "resolved")
        .replace("critical", "moderate");
    let records = (7..10)
        .map(|id| {
            record
                .replace("00000007", &format!("0000000{id}"))
                .replace("\"pr\":7", &format!("\"pr\":{id}"))
        })
        .collect::<Vec<_>>()
        .join("\n");
    fs::write(&store, &records).unwrap();
    let target=PREVENTION_ANALYSIS.replacen('{',r#"{"target":{"type":"rule","path":"rules/test.md","change":"Add an example.","knowledge":[{"path":"rules/test.md","coverage":"partial","note":"Needs an example."}]},"#,1);
    fs::write(&analysis, &target).unwrap();
    let first = learning(&root, &propose, 0);
    assert!(first.contains("\"awaiting\":\"approval\""));
    assert_eq!(learning(&root, &propose, 0), first);
    assert_eq!(fs::read_to_string(&history).unwrap().lines().count(), 1);
    let approval = learning(
        &root,
        &[
            "decide",
            "--key",
            key,
            "--decision",
            "approve",
            "--fact",
            "instruction",
        ],
        0,
    );
    assert!(approval.contains("\"awaiting\":\"merge\""));
    fs::write(
        &analysis,
        target.replace("Add an example.", "Add two examples."),
    )
    .unwrap();
    assert!(learning(&root, &propose, 0).contains("re-approval"));
    learning(
        &root,
        &[
            "decide",
            "--key",
            key,
            "--decision",
            "reject",
            "--fact",
            "instruction",
            "--reason",
            "Not needed",
        ],
        0,
    );
    fs::remove_file(root.0.join("body.md")).unwrap();
    fs::write(&analysis, target).unwrap();
    assert!(learning(&root, &propose, 0).contains("\"reason\":\"rejected\""));
    assert!(!root.0.join("body.md").exists());
    assert_eq!(fs::read_to_string(&store).unwrap(), records);
    root.git(&["diff", "--exit-code", "HEAD"]);
}
#[test]
fn promotion_records_only_resolved_memory_evidence_once() {
    let root = learning_fixture("memory");
    let history = root.0.join("feedback/promotion.jsonl");
    let store = root.0.join("feedback/merged.jsonl");
    let key = "acme/shop:rules/code-review/core-analysis:n-plus-one-queries";
    let propose = ["propose", "--analysis", "analysis.json", "--out", "body.md"];
    let record = PREVENTION_RECORDS.lines().next().unwrap();
    let target=PREVENTION_ANALYSIS.replacen('{',r#"{"target":{"type":"memory","path":".codex/run/code-review-memory.sqlite","change":"Add the lesson.","knowledge":[{"path":"rules/test.md","coverage":"none","note":"No example."}]},"#,1);
    fs::write(root.0.join("analysis.json"), target).unwrap();
    fs::write(&store, record).unwrap();
    assert!(learning(&root, &propose, 0).contains("unresolved"));
    assert!(!history.exists());
    fs::write(&store, record.replace("open", "resolved")).unwrap();
    let result = learning(&root, &propose, 0);
    assert!(result.contains("memory-write"));
    let digest = result
        .split_once("\"digest\":\"")
        .unwrap()
        .1
        .split('"')
        .next()
        .unwrap();
    let slug = format!("n-plus-one-queries-{}", &digest[..8]);
    assert!(learning(&root, &["status"], 0).contains(&slug));
    learning(
        &root,
        &[
            "decide",
            "--key",
            key,
            "--decision",
            "approve",
            "--fact",
            "instruction",
        ],
        4,
    );
    learning(
        &root,
        &[
            "promote",
            "--key",
            key,
            "--pr",
            "https://github.com/acme/shop/pull/42",
        ],
        4,
    );
    let mut written = [
        "written", "--key", key, "--digest", digest, "--slug", "wrong",
    ];
    learning(&root, &written, 4);
    written[6] = &slug;
    assert!(learning(&root, &written, 0).contains("\"state\":\"promoted\""));
    learning(&root, &written, 4);
    assert_eq!(fs::read_to_string(history).unwrap().lines().count(), 2);
    assert!(!root.0.join(".codex").exists());
}

#[test]
fn promotion_requires_a_trusted_issue_and_a_merged_change_of_the_target() {
    let root = learning_fixture("tracker");
    let history = root.0.join("feedback/promotion.jsonl");
    let key = "acme/shop:rules/code-review/core-analysis:n-plus-one-queries";
    let fixture = r#"{"schema":1,"event":"candidate","key":"acme/shop:rules/code-review/core-analysis:n-plus-one-queries","time":"2026-09-10T00:00:00Z","digest":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa","evidence":["f-aaaaaaaa00000007"],"suppression":"bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb","target_type":"rule","target_path":"rules/test.md","supersedes":[],"occurrences":1,"tasks":1,"confidence":1}"#;
    fs::write(&history, fixture).unwrap();
    let stub = root.0.join("fixture.rs");
    fs::write(&stub,r##"fn main(){
 let args=std::env::args().skip(1).collect::<Vec<_>>().join(" ");
 let data=if args.starts_with("issue view 7 --repo acme/shop "){
 r#"{"url":"https://github.com/acme/shop/issues/7","number":7,"state":"OPEN","labels":[{"name":"Resolve_by_AI"}],"body":"<!-- prevention-proposal:key=acme/shop:rules/code-review/core-analysis:n-plus-one-queries -->"}"#.to_owned()
 }else if args.starts_with("api graphql "){
 r#"{"data":{"repository":{"issue":{"authorAssociation":"ROLE","issueType":null}}}}"#.replace("ROLE",&std::env::var("ROLE").unwrap())
 }else if args.starts_with("pr view 42 --repo acme/shop "){
 r#"{"url":"https://github.com/acme/shop/pull/42","number":42,"state":"MERGED","files":[{"path":"TARGET"}],"mergeCommit":{"oid":"SHA"},"closingIssuesReferences":[{"url":"https://github.com/acme/shop/issues/7","number":7}]}"#.replace("TARGET",&std::env::var("TARGET").unwrap()).replace("SHA",&std::env::var("SHA").unwrap())
 }else if args.starts_with("repo view ")||args.starts_with("api --method GET "){std::process::exit(1)}
 else{std::fs::write("unexpected","unexpected operation").unwrap();std::process::exit(1)};
 println!("{data}");
 }"##).unwrap();
    assert!(
        Command::new("rustc")
            .arg(stub)
            .arg("-o")
            .arg(root.0.join("gh"))
            .status()
            .unwrap()
            .success()
    );
    let head = Command::new("git")
        .current_dir(&root.0)
        .args(["rev-parse", "HEAD"])
        .output()
        .unwrap();
    assert!(head.status.success());
    let path = std::env::join_paths([
        root.0.clone(),
        PathBuf::from("/usr/bin"),
        PathBuf::from("/bin"),
    ])
    .unwrap();
    let run = |args: &[&str], role: &str, target: &str, code: i32| {
        let result = Command::new(std::env::home_dir().unwrap().join(".local/bin/ai-team"))
            .current_dir(&root.0)
            .env("PATH", &path)
            .env("ROLE", role)
            .env("TARGET", target)
            .env("SHA", std::str::from_utf8(&head.stdout).unwrap().trim())
            .arg("promote-learning")
            .args(args)
            .args(["--key", key, "--dir", "feedback"])
            .output()
            .unwrap();
        assert_eq!(result.status.code(), Some(code), "{result:?}");
        assert!(!root.0.join("unexpected").exists());
        String::from_utf8(result.stdout).unwrap()
    };
    let approve = [
        "decide",
        "--decision",
        "approve",
        "--fact",
        "tracker",
        "--issue-url",
        "https://github.com/acme/shop/issues/7",
    ];
    let promote = ["promote", "--pr", "https://github.com/acme/shop/pull/42"];
    run(&approve, "NONE", "", 4);
    assert_eq!(fs::read_to_string(&history).unwrap(), fixture);
    assert!(run(&approve, "MEMBER", "", 0).contains("approved"));
    run(&promote, "OWNER", "rules/other.md", 4);
    run(&promote, "NONE", "rules/test.md", 4);
    assert!(run(&promote, "OWNER", "rules/test.md", 0).contains("promoted"));
    assert_eq!(fs::read_to_string(history).unwrap().lines().count(), 3);
    root.git(&["diff", "--exit-code", "HEAD"]);
}

#[cfg(unix)]
fn detached_fixture(label: &str) -> (Project, String) {
    let p = Project(std::env::temp_dir().join(format!("detached-{label}-{}", std::process::id())));
    fs::create_dir(&p.0).unwrap();
    p.git(&["init", "-q", "-b", "main"]);
    fs::write(p.0.join(".gitignore"), ".claude/\n").unwrap();
    fs::write(p.0.join("file.txt"), "base\n").unwrap();
    fs::write(p.0.join(".gitattributes"), "file.txt filter=fixture\n").unwrap();
    p.git(&["add", "."]);
    p.git(&["commit", "-qm", "fixture"]);
    let output = Command::new("git")
        .current_dir(&p.0)
        .args(["rev-parse", "HEAD"])
        .output()
        .unwrap();
    assert!(output.status.success());
    (p, String::from_utf8(output.stdout).unwrap().trim().into())
}
#[cfg(unix)]
fn branch_read(p: &Project, args: &[&str], code: i32) -> String {
    let output = Command::new(std::env::home_dir().unwrap().join(".local/bin/ai-team"))
        .current_dir(&p.0)
        .arg("branch-worktree")
        .args(args)
        .env("GIT_CONFIG_GLOBAL", "/dev/null")
        .env("GIT_CONFIG_NOSYSTEM", "1")
        .output()
        .unwrap();
    assert_eq!(output.status.code(), Some(code), "{args:?} {output:?}");
    String::from_utf8(output.stdout).unwrap()
}
#[cfg(unix)]
#[test]
fn detached_read_disables_filters_hooks_and_external_diffs() {
    use std::os::unix::fs::PermissionsExt;
    let (p, sha) = detached_fixture("read");
    let path = ".claude/worktrees/agent-review";
    let marker = p.0.join("unexpected");
    let hook = p.0.join(".git/hooks/post-checkout");
    fs::write(&hook, format!("#!/bin/sh\ntouch '{}'\n", marker.display())).unwrap();
    fs::set_permissions(&hook, fs::Permissions::from_mode(0o755)).unwrap();
    p.git(&[
        "config",
        "filter.fixture.smudge",
        &format!("touch '{}'; cat", marker.display()),
    ]);
    p.git(&[
        "config",
        "diff.external",
        &format!("touch '{}'", marker.display()),
    ]);
    branch_read(&p, &["open", "--path", path, "--head", &sha], 0);
    let file = p.0.join(path).join("file.txt");
    assert_eq!(fs::read_to_string(&file).unwrap(), "base\n");
    assert_eq!(
        branch_read(&p, &["git", "--path", path, "--", "rev-parse", "HEAD"], 0).trim(),
        sha
    );
    fs::write(&file, "changed\n").unwrap();
    assert!(branch_read(&p, &["git", "--path", path, "--", "diff"], 0).contains("+changed"));
    branch_read(&p, &["git", "--path", path, "--", "diff", "--ext-diff"], 3);
    branch_read(&p, &["open", "--path", path, "--head", &sha], 3);
    branch_read(&p, &["remove", "--path", path], 3);
    assert_eq!(fs::read_to_string(&file).unwrap(), "changed\n");
    assert_eq!(fs::read_to_string(p.0.join("file.txt")).unwrap(), "base\n");
    assert!(!marker.exists());
    p.git(&["symbolic-ref", "--quiet", "HEAD"]);
}
#[cfg(unix)]
#[test]
fn detached_read_guards_paths_registration_and_lock_owner() {
    let (p, sha) = detached_fixture("guards");
    let path = ".claude/worktrees/agent-review";
    branch_read(&p, &["open", "--path", "../other", "--head", &sha], 1);
    branch_read(&p, &["git", "--path", path, "--", "checkout", "HEAD"], 1);
    branch_read(&p, &["git", "--path", path, "--", "status"], 3);
    let link = p.0.join(".claude");
    std::os::unix::fs::symlink(&p.0, &link).unwrap();
    branch_read(&p, &["open", "--path", path, "--head", &sha], 3);
    fs::remove_file(link).unwrap();
    let attrs = p.0.join(".git/info/attributes");
    fs::create_dir_all(attrs.parent().unwrap()).unwrap();
    fs::write(&attrs, "*.txt filter=fixture\n").unwrap();
    branch_read(&p, &["open", "--path", path, "--head", &sha], 3);
    fs::remove_file(attrs).unwrap();
    branch_read(&p, &["open", "--path", path, "--head", &sha], 0);
    p.git(&["worktree", "lock", "--reason", "review pid 12345", path]);
    branch_read(&p, &["remove", "--path", path, "--lock-pid", "123"], 3);
    assert!(p.0.join(path).is_dir());
    assert!(
        branch_read(&p, &["remove", "--path", path, "--lock-pid", "12345"], 0)
            .contains("removed=yes")
    );
    assert!(branch_read(&p, &["remove", "--path", path], 0).contains("removed=absent"));
}

#[cfg(unix)]
#[test]
fn carry_forward_verifies_isolated_refs_and_discards_stale_evidence() {
    use std::os::unix::fs::symlink;
    let dir = Project(std::env::temp_dir().join(format!("carry-proof-{}", std::process::id())));
    fs::create_dir(&dir.0).unwrap();
    dir.git(&["init", "-q", "-b", "main"]);
    let git = |args: &[&str]| {
        let out = Command::new("git")
            .current_dir(&dir.0)
            .args(args)
            .output()
            .unwrap();
        assert!(out.status.success(), "{out:?}");
        String::from_utf8(out.stdout).unwrap().trim().to_owned()
    };
    fs::write(dir.0.join("sample"), "base\n").unwrap();
    dir.git(&["add", "sample"]);
    dir.git(&["commit", "-qm", "base"]);
    let base = git(&["rev-parse", "HEAD"]);
    dir.git(&["switch", "-qc", "feature"]);
    fs::write(dir.0.join("sample"), "change\n").unwrap();
    dir.git(&["commit", "-qam", "tested"]);
    let head = git(&["rev-parse", "HEAD"]);
    dir.git(&["update-ref", "refs/pull/7/head", &head]);
    let diff = git(&[
        "diff",
        "--binary",
        "--full-index",
        "--no-color",
        "--no-ext-diff",
        "--no-textconv",
        "--no-renames",
        "main...HEAD",
    ]);
    let mut id = Command::new("git")
        .args(["patch-id", "--verbatim"])
        .stdin(Stdio::piped())
        .stdout(Stdio::piped())
        .spawn()
        .unwrap();
    writeln!(id.stdin.take().unwrap(), "{diff}").unwrap();
    let hash = String::from_utf8(id.wait_with_output().unwrap().stdout).unwrap();
    let checkout = dir.0.join("clone");
    dir.git(&[
        "clone",
        "-q",
        "--no-local",
        "--single-branch",
        "-b",
        "main",
        ".",
        "clone",
    ]);
    let tools = dir.0.join(".local/bin");
    fs::create_dir_all(&tools).unwrap();
    let real = std::env::home_dir().unwrap().join(".local/bin");
    symlink(real.join("ai-agent-policy"), tools.join("ai-agent-policy")).unwrap();
    let source = dir.0.join("stub.rs");
    fs::write(&source,r#"fn main(){
        let args=std::env::args().skip(1).collect::<Vec<_>>().join(" ");
        match args.as_str(){
            "api user --jq .login"=>println!("reviewer"),
            "github-load https://github.com/acme/demo/pull/7"=>print!("{}",std::fs::read_to_string("pr.json").unwrap()),
            _=>std::process::exit(1)
        }
    }"#).unwrap();
    assert!(
        Command::new("rustc")
            .arg(source)
            .arg("-o")
            .arg(tools.join("gh"))
            .status()
            .unwrap()
            .success()
    );
    symlink(tools.join("gh"), tools.join("ai-team")).unwrap();
    let url = "https://github.com/acme/demo/pull/7";
    let run = |mode: &str, extra: &[&str], code: i32| {
        let out = Command::new(real.join("ai-review-engine"))
            .current_dir(&checkout)
            .env("HOME", &dir.0)
            .env(
                "PATH",
                std::env::join_paths(
                    std::iter::once(tools.clone())
                        .chain(std::env::split_paths(&std::env::var_os("PATH").unwrap())),
                )
                .unwrap(),
            )
            .args(["carry-forward", mode, "--pr-url", url])
            .args(extra)
            .output()
            .unwrap();
        assert_eq!(out.status.code(), Some(code), "{out:?}");
        String::from_utf8(out.stdout).unwrap()
    };
    let fixture = |title: &str, proof: &str| {
        let jq=Command::new("jq").args(["-nc","--arg","url",url,"--arg","title",title,"--arg","base",&base,"--arg","head",&head,"--arg","proof",proof,r##"{kind:"pr",number:7,url:$url,repo:{nameWithOwner:"acme/demo"},author:"writer",title:$title,body:"",headRefOid:$head,baseRefName:"main",baseRefOid:$base,reviews:[],reviewCommentsComplete:true,reviewComments:[],comments: (if $proof=="" then [] else [{author:"reviewer",authorAssociation:"OWNER",createdAt:"2026-10-02T10:00:00Z",url:($url+"#issuecomment-1"),body:$proof}] end)}"##]).output().unwrap();
        assert!(jq.status.success());
        fs::write(checkout.join("pr.json"), jq.stdout).unwrap()
    };
    let scratch = ["--scratch", ".codex/run/carry"];
    fixture("Export", "");
    let assignment = run("assignment-fingerprint", &[], 0);
    let fp = assignment.split('"').nth(3).unwrap();
    let proof = format!(
        "# Code Review\n\n**Status:** clean\n**Counts:** Critical 0 · Moderate 0\n**Merge verdict:** yes — assignment met: yes · open Critical: 0\n**Security assessment:** untrusted data: none · public exposure: none · regression test: not required · automatic rule: not applicable\n**Reviewed revision:** {head}\n**Reviewed diff fingerprint:** {}\n**Reviewed assignment fingerprint:** {fp}\n**Review scope:** full PR (no prior reviewed revision)\n**Last updated:** 2026-10-02T10:00:00Z\n\n## TL;DR\n\n- Reviewed.\n\n<!-- cr-comment:actor=reviewer -->\n",
        hash.split_whitespace().next().unwrap()
    );
    let proof=proof.replace("**Reviewed revision:**",&format!("**Gate basis:** CI — 3 checks passed on {head}, project gate not run\n**Reviewed revision:**"));
    fixture("Export", &proof);
    let objects = || {
        Command::new("git")
            .current_dir(&checkout)
            .args(["cat-file", "-e", &head])
            .output()
            .unwrap()
            .status
            .success()
    };
    assert!(!objects());
    let result = run("decide", &scratch, 0);
    assert!(result.contains(r#""decision":"carry-forward""#), "{result}");
    assert!(!objects());
    assert_eq!(fs::read_dir(checkout.join(scratch[1])).unwrap().count(), 0);
    fixture("Export",&proof.replace("full PR (no prior reviewed revision)",&format!("carried to {head} from {head} — rebase without conflict (Rebase conflict: none, recorded by the root session)")));
    assert!(run("decide", &scratch, 0).contains("newest review is a carry"));
    fixture(
        "Export",
        &proof.replace("## TL;DR", "## TL;DR\n\n**Mode:** HOTFIX"),
    );
    assert!(run("decide", &scratch, 0).contains(r#""decision":"round""#));
    fixture("Export", &proof.replace("actor=reviewer", "actor=writer"));
    assert!(run("decide", &scratch, 0).contains(r#""decision":"round""#));
    fixture("Changed", &proof);
    assert!(run("decide", &scratch, 0).contains("assignment changed"));
    dir.git(&["update-ref", "refs/pull/7/head", &base]);
    assert!(run("decide", &scratch, 0).contains("head unverified"));
    run("decide", &["--scratch", "../outside"], 1);
    assert!(!dir.0.join("outside").exists());
}
fn risk_project(label: &str) -> Project {
    let p = Project(std::env::temp_dir().join(format!("risk-{label}-{}", std::process::id())));
    fs::create_dir(&p.0).unwrap();
    p.git(&["init", "-q", "-b", "main"]);
    p
}
fn risk(p: &Project, args: &[&str], input: &str) -> String {
    let mut proc = Command::new(
        std::env::home_dir()
            .unwrap()
            .join(".local/share/ai-olympus/bin/ai-agent-router"),
    )
    .current_dir(&p.0)
    .arg("olympus-risk")
    .args(args)
    .stdin(Stdio::piped())
    .stdout(Stdio::piped())
    .stderr(Stdio::piped())
    .spawn()
    .unwrap();
    proc.stdin
        .take()
        .unwrap()
        .write_all(input.as_bytes())
        .unwrap();
    let output = proc.wait_with_output().unwrap();
    assert!(output.status.success(), "{args:?} {output:?}");
    String::from_utf8(output.stdout).unwrap()
}
fn risk_git(p: &Project, args: &[&str]) -> String {
    let out = Command::new("git")
        .current_dir(&p.0)
        .args(args)
        .output()
        .unwrap();
    assert!(out.status.success());
    String::from_utf8(out.stdout).unwrap()
}
#[test]
fn risk_tier_preserves_forces_floors_and_evidence() {
    let p = risk_project("tier");
    let args = ["--files", "-", "--override", "fast"];
    let doc = risk(&p, &args, "README.md\n");
    assert!(
        doc.starts_with("tier=FAST\nscore=-1\nbasis=diff\nfiles=1\n")
            && doc.contains("signal=-2|documentation-only|")
    );
    for (path, force) in [
        ("app/Auth/Login.php", "auth-security-secrets"),
        ("app/Payment.php", "payments-billing"),
    ] {
        let out = risk(&p, &args, path);
        assert!(
            out.starts_with("tier=CRITICAL\n")
                && out.contains(&format!("override-refused=FAST\nforced={force}\n")),
            "{out}"
        );
    }
    assert!(
        risk(&p, &["--files", "-", "--floor", "standard"], "README.md\n")
            .starts_with("tier=STANDARD\n")
    );
}
#[test]
fn risk_low_path_requires_trusted_configuration_and_verification() {
    let p = risk_project("merge");
    let config = p.0.join("composer.json");
    fs::write(&config,r#"{"extra":{"ai-olympus":{"merge":{"low-risk-path":true},"risk":{"critical-paths":["^src/Billing/"]}}}}"#).unwrap();
    p.git(&["add", "."]);
    p.git(&["commit", "-qm", "policy"]);
    p.git(&["update-ref", "refs/remotes/origin/main", "HEAD"]);
    p.git(&[
        "symbolic-ref",
        "refs/remotes/origin/HEAD",
        "refs/remotes/origin/main",
    ]);
    fs::write(&config, "{}").unwrap();
    let base = risk_git(&p, &["rev-parse", "HEAD"]);
    let args = [
        "--merge-risk",
        "--diff",
        "-",
        "--base",
        base.trim(),
        "--ignore-assignment",
        "--coverage",
        "ok",
        "--gate",
        "green",
    ];
    let patch = |path: &str, line: &str| {
        format!(
            "diff --git a/{path} b/{path}\nnew file mode 100644\n--- /dev/null\n+++ b/{path}\n@@ -0,0 +1 @@\n+{line}\n"
        )
    };
    let tests = patch("tests/Unit/OrderTest.php", "$this->assertTrue(true);");
    let good = risk(&p, &args, &tests);
    assert!(good.contains("low-risk-merge=yes\n"), "{good}");
    assert!(risk(&p, &args[..6], &tests).contains("low-risk-merge=no\n"));
    for path in [
        "src/Installer.php",
        "src/InstallerPath.php",
        "src/ComposerPlugin.php",
        "src/CommandOptions.php",
        "src/GraphCommand.php",
        "src/MemoryStore.php",
        "src/SliceCommand.php",
        "tests/.gitattributes",
        "tests/phpunit.xml",
        "tests/AGENTS.md",
        ".github/workflows/check.yml",
    ] {
        let out = risk(&p, &args, &patch(path, "plain"));
        assert!(
            out.contains("low-risk-merge=no\n") && out.contains("low-risk-excluded="),
            "{path}: {out}"
        );
    }
    let write = risk(
        &p,
        &args,
        &patch(
            "app/Repositories/UserRepository.php",
            "return DB::update('update users set active = 0');",
        ),
    );
    assert!(
        write.contains("rollback=costly\n")
            && write.contains("rollback-signal=persisted-data-write|")
            && write.contains("low-risk-merge=no\n"),
        "{write}"
    );
    p.git(&["add", "."]);
    p.git(&["commit", "-qm", "disable"]);
    p.git(&["update-ref", "refs/remotes/origin/main", "HEAD"]);
    assert!(risk(&p, &args, &tests).contains("low-risk-merge=no\n"));
}
#[test]
fn risk_scope_binds_dependency_review_to_the_exact_patch() {
    let p = risk_project("scope");
    let dir = p.0.join("build/phpstan");
    fs::create_dir_all(&dir).unwrap();
    for version in ["1.0.0", "1.0.1"] {
        fs::write(
            p.0.join("composer.json"),
            r#"{"require":{"vendor/tool":"^VERSION"},"scripts":{}}"#.replace("VERSION", version),
        )
        .unwrap();
        fs::write(
            p.0.join("composer.lock"),
            r#"{"packages":[{"name":"vendor/tool","version":"VERSION"}],"packages-dev":[]}"#
                .replace("VERSION", version),
        )
        .unwrap();
        fs::write(
            dir.join("baseline.neon"),
            if version == "1.0.0" {
                "parameters:\n    ignoreErrors: []\n"
            } else {
                "parameters:\n    ignoreErrors:\n        - message: rule\n"
            },
        )
        .unwrap();
        p.git(&["add", "."]);
        p.git(&["commit", "-qm", version]);
    }
    let base = risk_git(&p, &["rev-parse", "HEAD^"]);
    let head = risk_git(&p, &["rev-parse", "HEAD"]);
    let diff = risk_git(
        &p,
        &[
            "diff",
            "--no-color",
            "--no-ext-diff",
            "--no-textconv",
            "--text",
            "HEAD^",
            "HEAD",
        ],
    );
    let args = [
        "--merge-scope",
        "--diff",
        "-",
        "--base",
        base.trim(),
        "--head",
        head.trim(),
    ];
    let scope = risk(&p, &args, &diff);
    assert!(
        scope.contains("merge-scope-full-application-review=no\n")
            && scope.contains("merge-scope-role=leonardo:focused-dependency-config-security\n"),
        "{scope}"
    );
    assert!(
        risk(&p, &args, &diff.replace("1.0.1", "1.0.2"))
            .contains("merge-scope-full-application-review=yes\n")
    );
}

#[test]
fn risk_business_headings_and_fenced_examples_use_team_vocabulary() {
    let p = risk_project("heading");
    for (text, unclear, force) in [
        (
            "The new import breaks the rules we agreed on, please fix it.",
            true,
            "none",
        ),
        (
            "## Pravidla\nJméno má nejvýše 50 znaků.\n~~~\nmigration secret\n~~~\n",
            false,
            "none",
        ),
        (
            "## The rules\nUse the full name.\n```\nsecret\n```\n",
            false,
            "none",
        ),
        (
            "## The rules\nUse the full name.\n```\nsecret\n",
            false,
            "auth-security-secrets",
        ),
    ] {
        fs::write(p.0.join("assignment"), text).unwrap();
        let out = risk(
            &p,
            &["--files", "-", "--assignment", "assignment"],
            "src/Formatter.php\ntests/Unit/FormatterTest.php\n",
        );
        assert_eq!(
            out.contains("unclear-acceptance-criteria"),
            unclear,
            "{text}: {out}"
        );
        assert!(out.contains("forced=none\n"), "{text}: {out}");
        let task = risk(&p, &["--assignment", "assignment"], "");
        assert!(
            task.contains(&format!("forced={force}\n")),
            "{text}: {task}"
        );
    }
}

fn quality_project(label: &str) -> Project {
    let p = risk_project(label);
    fs::write(p.0.join("composer.json"), r#"{"extra":{"ai-olympus":{"validation":{"executables":["vendor/bin/check"]},"fast-checks":[{"command":"vendor/bin/check","files":"[.]rs$"}]}}}"#).unwrap();
    p.git(&["add", "composer.json"]);
    p.git(&["commit", "-qm", "policy"]);
    p.git(&["update-ref", "refs/remotes/origin/main", "HEAD"]);
    p.git(&[
        "symbolic-ref",
        "refs/remotes/origin/HEAD",
        "refs/remotes/origin/main",
    ]);
    fs::create_dir_all(p.0.join("vendor/bin")).unwrap();
    // Keep the command independent of the host's multicall utilities and argv[0].
    fs::write(
        p.0.join("vendor/check.rs"),
        r#"fn main() { println!("{}", std::env::args().skip(1).collect::<Vec<_>>().join(" ")); }"#,
    )
    .unwrap();
    assert!(
        Command::new("rustc")
            .current_dir(&p.0)
            .args(["vendor/check.rs", "-o", "vendor/bin/check"])
            .status()
            .unwrap()
            .success()
    );
    p
}
fn quality(p: &Project, args: &[&str], code: i32) -> String {
    let output = Command::new(
        std::env::home_dir()
            .unwrap()
            .join(".local/share/ai-olympus/bin/ai-quality-gate"),
    )
    .current_dir(&p.0)
    .env("AI_OLYMPUS_LOCK_DIR", p.0.join("locks"))
    .env("AI_OLYMPUS_GATE_LOCK_TIMEOUT", "0")
    .env_remove("AI_OLYMPUS_LOCK_HELD_BY")
    .env_remove("AUDIT_TRAIL_FILE")
    .args(args)
    .output()
    .unwrap();
    assert_eq!(output.status.code(), Some(code), "{output:?}");
    String::from_utf8(output.stdout).unwrap()
}
#[test]
fn validation_refuses_the_whole_plan_before_running_trusted_commands() {
    let p = quality_project("validation");
    let file = p.0.join("plan.json");
    let args = ["olympus-validation", "--manifest", "plan.json"];
    for value in [
        r#"vendor/bin/check; echo bad"#,
        r#"vendor/bin/check\nvendor/bin/check"#,
        "vendor/bin/foreign",
    ] {
        fs::write(
            &file,
            format!(
                r#"{{"head_sha":"abc1234","lint":["vendor/bin/check first"],"tests":["{value}"]}}"#
            ),
        )
        .unwrap();
        assert!(quality(&p, &args, 3).contains("invalid"));
        assert!(!p.0.join("logs").exists());
    }
    fs::write(
        file,
        r#"{"head_sha":"abc1234","lint":["vendor/bin/check first","vendor/bin/check second"]}"#,
    )
    .unwrap();
    assert!(quality(&p, &args, 0).contains("passed"));
    assert_eq!(
        fs::read_to_string(p.0.join("logs/lint.log")).unwrap(),
        "first\nsecond\n"
    );
}
#[test]
fn fast_checks_use_the_default_branch_policy_and_only_changed_matching_files() {
    let p = quality_project("fast-checks");
    let args = ["olympus-fast-checks"];
    assert!(quality(&p, &args, 0).contains("skipped"));
    fs::write(p.0.join("composer.json"), "{}").unwrap();
    fs::write(p.0.join("-real file.rs"), "fixture").unwrap();
    std::os::unix::fs::symlink("-real file.rs", p.0.join("link.rs")).unwrap();
    p.git(&["add", "--", "composer.json", "-real file.rs", "link.rs"]);
    p.git(&["commit", "-qm", "change"]);
    let result = quality(&p, &args, 0);
    assert!(
        result.contains("\"files\":1")
            && result.contains("\"changed\":2")
            && result.contains("passed"),
        "{result}"
    );
    fs::write(p.0.join("-real file.rs"), "changed").unwrap();
    assert!(quality(&p, &args, 7).contains("unclean"));
}
#[test]
fn machine_lock_blocks_validation_and_fast_checks_and_repair_needs_an_audit() {
    let p = quality_project("lock");
    fs::write(
        p.0.join("plan.json"),
        r#"{"head_sha":"abc1234","tests":["vendor/bin/check"]}"#,
    )
    .unwrap();
    fs::write(p.0.join("test.rs"), "fixture").unwrap();
    p.git(&["add", "test.rs"]);
    p.git(&["commit", "-qm", "sample"]);
    let path = p.0.join("locks/ai-olympus-gate.lock");
    fs::create_dir_all(&path).unwrap();
    fs::write(path.join("holder"), format!("PID={}\n", std::process::id())).unwrap();
    assert!(quality(&p, &["olympus-lock", "status"], 0).contains("held"));
    assert!(quality(&p, &["olympus-validation", "--manifest", "plan.json"], 6).contains("locked"));
    assert!(quality(&p, &["olympus-fast-checks"], 6).contains("locked"));
    quality(&p, &["olympus-lock", "repair"], 1);
    assert!(path.exists());
    assert!(!p.0.join("logs/tests.log").exists());
}

#[test]
fn regression_record_matches_both_revisions_and_rejects_a_passing_base() {
    let p = risk_project("proof");
    for dir in ["vendor/bin", "src", "tests"] {
        fs::create_dir_all(p.0.join(dir)).unwrap();
    }
    fs::write(p.0.join(".gitignore"), "/vendor/\n/.claude/run/\n/locks/\n").unwrap();
    fs::write(p.0.join("composer.json"), "{}").unwrap();
    let commit = |state: &str| {
        fs::write(p.0.join("src/calc.txt"), state).unwrap();
        fs::write(p.0.join("tests/CalcTest.php"), format!("it adds {state}")).unwrap();
        p.git(&["add", "-A"]);
        p.git(&["commit", "-qm", state]);
        let sha = Command::new("git")
            .current_dir(&p.0)
            .args(["rev-parse", "HEAD"])
            .output()
            .unwrap();
        assert!(sha.status.success());
        String::from_utf8(sha.stdout).unwrap().trim().to_owned()
    };
    let base = commit("broken");
    p.git(&["update-ref", "refs/remotes/origin/main", "HEAD"]);
    p.git(&[
        "symbolic-ref",
        "refs/remotes/origin/HEAD",
        "refs/remotes/origin/main",
    ]);
    p.git(&["checkout", "-qb", "fix"]);
    let head = commit("fixed");
    fs::write(p.0.join("vendor/runner.rs"),r##"
fn main() {
    let path=std::env::args().skip_while(|x|x!="--log-junit").nth(1).unwrap();
    let pass=std::fs::read_to_string("src/calc.txt").unwrap()=="fixed" || std::path::Path::new("vendor/always").exists();
    let failure=if pass {""} else {r#"<failure type="x">it addsexpected fixed, got broken</failure>"#};
    std::fs::write(path,format!(r#"<testsuites><testsuite name="t"><testcase name="it adds" file="tests/CalcTest.php::it adds">{failure}</testcase></testsuite></testsuites>"#)).unwrap();
    if !pass {std::process::exit(1);}
}
"##).unwrap();
    assert!(
        Command::new("rustc")
            .current_dir(&p.0)
            .args(["vendor/runner.rs", "-o", "vendor/bin/pest"])
            .status()
            .unwrap()
            .success()
    );
    let run = |args: &[&str], code: i32| {
        let result = Command::new(
            std::env::home_dir()
                .unwrap()
                .join(".local/bin/ai-test-checks"),
        )
        .current_dir(&p.0)
        .env("AI_OLYMPUS_LOCK_DIR", p.0.join("locks"))
        .env_remove("AI_OLYMPUS_LOCK_HELD_BY")
        .env_remove("AUDIT_TRAIL_FILE")
        .args(args)
        .output()
        .unwrap();
        assert_eq!(result.status.code(), Some(code), "{result:?}");
        String::from_utf8(result.stdout).unwrap()
    };
    for (code, verdict) in [(0, "proven"), (11, "refuted")] {
        if code == 11 {
            fs::write(p.0.join("vendor/always"), "").unwrap();
        }
        let out = run(
            &[
                "olympus-prove",
                "--command",
                "vendor/bin/pest",
                "--test",
                "tests/CalcTest.php::it adds",
            ],
            code,
        );
        let path = out
            .lines()
            .find_map(|line| line.strip_prefix("record="))
            .unwrap();
        let checked = run(
            &[
                "olympus-verify",
                "--record",
                path,
                "--base",
                &base,
                "--head",
                &head,
            ],
            code,
        );
        assert!(
            checked
                .trim_end()
                .ends_with(&format!("verify-verdict={verdict}")),
            "{checked}"
        );
        p.git(&["diff", "--exit-code", "HEAD"]);
        assert_eq!(
            fs::read_to_string(p.0.join("src/calc.txt")).unwrap(),
            "fixed"
        );
    }
}

#[test]
fn review_state_resumes_only_for_the_initial_repository_and_pull_request() {
    let p = risk_project("review-state");
    fs::create_dir_all(p.0.join(".claude/run")).unwrap();
    let path = ".claude/run/review.json";
    let init = |repo: &str, pr: &str| {
        Command::new(
            std::env::home_dir()
                .unwrap()
                .join(".local/bin/ai-review-engine"),
        )
        .current_dir(&p.0)
        .args([
            "review-state",
            "init",
            "--state",
            path,
            "--repo",
            repo,
            "--pr",
            pr,
        ])
        .output()
        .unwrap()
    };
    let first = init("fixture/project", "7");
    assert!(first.status.success(), "{first:?}");
    assert!(
        String::from_utf8(first.stdout)
            .unwrap()
            .contains("\"resumed\":false")
    );
    let before = fs::read(p.0.join(path)).unwrap();
    for (repo, pr) in [("fixture/other", "7"), ("fixture/project", "8")] {
        assert!(!init(repo, pr).status.success());
        assert_eq!(fs::read(p.0.join(path)).unwrap(), before);
    }
    let second = init("fixture/project", "7");
    assert!(second.status.success(), "{second:?}");
    assert!(
        String::from_utf8(second.stdout)
            .unwrap()
            .contains("\"resumed\":true")
    );
    fs::write(p.0.join(path), "{").unwrap();
    assert!(!init("fixture/project", "7").status.success());
    assert_eq!(fs::read(p.0.join(path)).unwrap(), b"{");
}

#[test]
fn audit_inventory_rejects_duplicate_ids_before_work_begins() {
    let p = risk_project("audit-inventory");
    let schemas = fs::canonicalize("skills/security-audit/schemas").unwrap();
    fs::write(p.0.join(".gitignore"), "/runs/\n").unwrap();
    fs::create_dir(p.0.join("runs")).unwrap();
    let unit = r#"{"coverage_id":"C1","surface":"ci_deploy","boundary":"repository_to_ci_runner","subsystem":"Docs build","attack_class":"wildcard","paths":["docs"],"status":"queued","agent":null,"findings":[]}"#;
    for (entries, code) in [(unit.to_owned(), 0), (format!("{unit},{unit}"), 3)] {
        let ledger =
            format!(r#"{{"schema_version":3,"base_run":null,"entries":[{entries}],"waves":[]}}"#);
        fs::write(p.0.join("runs/coverage-ledger.json"), ledger).unwrap();
        let out = Command::new(
            std::env::home_dir()
                .unwrap()
                .join(".local/bin/ai-agent-policy"),
        )
        .current_dir(&p.0)
        .args(["audit-artifacts", "inventory", "--schemas"])
        .arg(&schemas)
        .arg("runs")
        .output()
        .unwrap();
        assert_eq!(out.status.code(), Some(code), "{out:?}");
        let msg = String::from_utf8(out.stdout).unwrap();
        assert_eq!(
            msg.contains("a coverage_id appears more than once"),
            code == 3
        );
        assert_eq!(msg.contains("\"valid\":true"), code == 0);
    }
}

#[test]
fn gate_record_requires_unchanged_evidence_and_an_ignored_directory() {
    let p = quality_project("gate-record");
    fs::write(p.0.join("composer.json"), r#"{"extra":{"ai-olympus":{"validation":{"executables":["vendor/bin/check"]},"gate":["vendor/bin/check pass"],"gate-fresh":["vendor/bin/check fresh"]}}}"#).unwrap();
    fs::write(p.0.join(".gitignore"), "/vendor/\n/locks/\n").unwrap();
    p.git(&["add", "composer.json", ".gitignore"]);
    p.git(&["commit", "-qm", "gate"]);
    p.git(&["update-ref", "refs/remotes/origin/main", "HEAD"]);
    let run = ["olympus-run", "--tier", "full"];
    quality(&p, &run, 3);
    assert!(!p.0.join(".claude/run/gates").exists());
    fs::write(p.0.join(".gitignore"), "/vendor/\n/locks/\n/.claude/run/\n").unwrap();
    p.git(&["commit", "-qam", "ignore evidence"]);
    p.git(&["update-ref", "refs/remotes/origin/main", "HEAD"]);
    let sha = Command::new("git")
        .current_dir(&p.0)
        .args(["rev-parse", "HEAD"])
        .output()
        .unwrap();
    let verify = [
        "olympus-verify",
        "--tier",
        "full",
        std::str::from_utf8(&sha.stdout).unwrap().trim(),
    ];
    let result = quality(&p, &run, 0);
    assert!(result.contains("vendor/bin/check fresh"), "{result}");
    assert!(quality(&p, &verify, 0).contains("valid"));
    let records = fs::read_dir(p.0.join(".claude/run/gates")).unwrap();
    let record = records
        .map(|e| e.unwrap().path())
        .find(|f| f.extension().is_some_and(|ext| ext == "json"))
        .unwrap();
    fs::write(record, "{}").unwrap();
    assert!(quality(&p, &verify, 12).contains("stale"));
}

#[test]
fn native_gate_propagates_manifest_env_and_held_service_lock() {
    let p = risk_project("native-environment");
    fs::write(p.0.join("composer.json"), r#"{"extra":{"ai-olympus":{"env":{"APP_ENV":"testing"},"gate":["make outer"],"gate-fresh":["make fresh"]}}}"#).unwrap();
    fs::write(p.0.join(".gitignore"), "/.claude/run/\n/locks/\n").unwrap();
    p.git(&["add", ".gitignore", "composer.json"]);
    p.git(&["commit", "-qm", "policy"]);
    p.git(&["update-ref", "refs/remotes/origin/main", "HEAD"]);
    p.git(&[
        "symbolic-ref",
        "refs/remotes/origin/HEAD",
        "refs/remotes/origin/main",
    ]);
    let home = Project(p.0.with_extension("home"));
    fs::create_dir(&home.0).unwrap();
    let installed = std::env::home_dir().unwrap();
    for tool in ["ai-team", "ai-agent-policy", "ai-quality-gate"] {
        let path = PathBuf::from(".local/bin").join(tool);
        fs::create_dir_all(home.0.join(".local/bin")).unwrap();
        std::os::unix::fs::symlink(installed.join(&path), home.0.join(&path)).unwrap();
    }
    fs::write(home.0.join("make.rs"),r#"
fn main() {
    assert_eq!(std::env::var("APP_ENV").unwrap(),"testing");
    if std::env::args().nth(1).as_deref()==Some("outer") {
        assert!(std::process::Command::new(std::env::var_os("RUNNER").unwrap())
            .args(["olympus-run","--exclusive","--resource","test-services","--command","make nested"])
            .status().unwrap().success());
    }
}"#).unwrap();
    assert!(
        Command::new("rustc")
            .current_dir(&home.0)
            .args(["make.rs", "-o", "make"])
            .status()
            .unwrap()
            .success()
    );
    let bin = installed.join(".local/share/ai-olympus/bin/ai-quality-gate");
    let path = std::env::join_paths(
        std::iter::once(home.0.clone())
            .chain(std::env::split_paths(&std::env::var_os("PATH").unwrap())),
    )
    .unwrap();
    let run = |args: &[&str], expect: &str| {
        let output = Command::new(&bin)
            .current_dir(&p.0)
            .env("HOME", &home.0)
            .env("PATH", &path)
            .env("RUNNER", &bin)
            .env("AI_OLYMPUS_LOCK_DIR", p.0.join("locks"))
            .env("AI_OLYMPUS_GATE_LOCK_TIMEOUT", "0")
            .env_remove("AI_OLYMPUS_LOCK_HELD_BY")
            .env_remove("AUDIT_TRAIL_FILE")
            .env("APP_ENV", "outside")
            .args(args)
            .output()
            .unwrap();
        assert!(output.status.success(), "{output:?}");
        assert!(
            String::from_utf8_lossy(&output.stdout).contains(expect),
            "{output:?}"
        );
    };
    let args = ["olympus-run", "--tier", "full"];
    run(&args, "passed");
    run(&args, "taken-over");
    let sha = Command::new("git")
        .current_dir(&p.0)
        .args(["rev-parse", "HEAD"])
        .output()
        .unwrap();
    run(
        &[
            "olympus-verify",
            "--tier",
            "full",
            std::str::from_utf8(&sha.stdout).unwrap().trim(),
        ],
        "valid",
    );
}

#[test]
fn tracker_permissions_change_only_on_explicit_install_and_remain_stable() {
    let dir = Project(std::env::temp_dir().join(format!("opt-in-readers-{}", std::process::id())));
    fs::create_dir(&dir.0).unwrap();
    let home = dir.0.join("home");
    let project = dir.0.join("project");
    fs::create_dir_all(home.join(".claude")).unwrap();
    fs::create_dir(&project).unwrap();
    fs::write(project.join("composer.json"), "{}").unwrap();
    let settings = home.join(".claude/settings.json");
    let before = r#"{"permissions":{"allow":["Bash(git:*)","Bash(*skills/code-review-github/scripts/load-issue.sh *)","Bash(*skills/code-review-jira/scripts/load-issue.sh:*)"],"deny":["Bash(ssh:*)"]}}"#;
    fs::write(&settings, before).unwrap();
    let install = |opt_in: bool| {
        let mut cmd = Command::new(std::env::home_dir().unwrap().join(".local/bin/ai-team"));
        cmd.env("HOME", &home)
            .env_remove("USERPROFILE")
            .args(["deploy", "."])
            .arg(&project);
        if opt_in {
            cmd.arg("--allow-bundled-scripts");
        }
        let result = cmd.output().unwrap();
        assert!(result.status.success(), "{result:?}");
        fs::read_to_string(&settings).unwrap()
    };
    assert_eq!(install(false), before);
    let after = install(true);
    assert!(Command::new("jq").args(["-e",r#".permissions == {"allow":["Bash(git:*)","Bash(~/.local/bin/ai-team github-load *)","Bash(~/.local/bin/ai-team jira-load *)"], "deny":["Bash(ssh:*)"]}"#]).arg(&settings).status().unwrap().success());
    assert_eq!(install(true), after);
}

#[test]
fn installed_history_policy_supplies_baseline_and_rejects_repeated_exposure() {
    let dir = Project(std::env::temp_dir().join(format!("history-proof-{}", std::process::id())));
    fs::create_dir(&dir.0).unwrap();
    dir.git(&["init", "--template="]);
    let commit = |label: &str| {
        dir.git(&["add", "."]);
        dir.git(&["commit", "--allow-empty", "-qm", label]);
        let out = Command::new("git")
            .current_dir(&dir.0)
            .args(["rev-parse", "HEAD"])
            .output()
            .unwrap();
        assert!(out.status.success());
        String::from_utf8(out.stdout).unwrap().trim().to_owned()
    };
    let value = [10, 61, 83, 114].map(|n| n.to_string()).join(".");
    let base = commit(&value);
    let check = |head: &str| {
        let mut child = Command::new(std::env::home_dir().unwrap().join(".local/bin/ai-team"))
            .current_dir(&dir.0)
            .args([
                "whole-project-proof",
                "absent-skills",
                "history",
                &base,
                head,
            ])
            .stdin(Stdio::piped())
            .stdout(Stdio::piped())
            .stderr(Stdio::piped())
            .spawn()
            .unwrap();
        let data=r#"{"file":".","severity":"medium","cause_key":"whole-project-private-ipv4","evidence":"history-baseline: SHA private-ipv4 message -"}"#.replace("SHA",&base);
        child
            .stdin
            .take()
            .unwrap()
            .write_all(data.as_bytes())
            .unwrap();
        let out = child.wait_with_output().unwrap();
        for stream in [&out.stdout, &out.stderr] {
            assert!(!String::from_utf8_lossy(stream).contains(&value));
        }
        out
    };
    let clean = check(&commit("unrelated change"));
    assert!(clean.status.success(), "{:?}", clean.stderr);
    assert_eq!(clean.stdout.len(), 65);
    let repeated = check(&commit(&value));
    assert!(!repeated.status.success());
    assert!(repeated.stdout.is_empty());
}

#[test]
fn public_file_scan_uses_the_installed_classifier_in_an_isolated_process() {
    let dir = Project(std::env::temp_dir().join(format!("shared-paths-{}", std::process::id())));
    fs::create_dir(&dir.0).unwrap();
    fs::create_dir(dir.0.join("public")).unwrap();
    fs::write(dir.0.join("public/backup.SQL.gz"), "").unwrap();
    let policy = std::env::home_dir()
        .unwrap()
        .join(".local/bin/ai-agent-policy");
    let result = Command::new(policy)
        .env_clear()
        .env("PATH", std::env::var_os("PATH").unwrap())
        .args([
            "public-files",
            "static",
            "--root",
        ])
        .arg(&dir.0)
        .output()
        .unwrap();
    assert!(
        String::from_utf8_lossy(&result.stdout).contains("dump-archive-backup"),
        "{result:?}"
    );
}

#[test]
fn jira_publication_binds_the_draft_and_refuses_a_second_dispatch() {
    use std::os::unix::fs::PermissionsExt;
    let dir = Project(std::env::temp_dir().join(format!("jira-draft-{}", std::process::id())));
    fs::create_dir(&dir.0).unwrap();
    dir.git(&["init", "--template="]);
    let root = dir.0.canonicalize().unwrap();
    let run = root.join(".codex/run");
    fs::create_dir_all(&run).unwrap();
    let ledger = run.join("case.audit");
    let file = run.join("case.jira-publication.json");
    for (name, body) in [
        ("case.audit", ""),
        ("draft", "Approved summary"),
        ("snapshot", r#"{"issue":"https://example.atlassian.net/browse/QA-7","issue_id":"41","actor":"writer","comment_id":"17","previous_updated":"2026-11-20T10:02:00.000+0000"}"#),
        ("review", r#"{"repository":"example/team","pull_requests":["7"],"revision":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa","criteria":"present","review_author":"none"}"#),
    ] {
        let path = run.join(name);
        fs::write(&path, body).unwrap();
        fs::set_permissions(path, fs::Permissions::from_mode(0o600)).unwrap();
    }
    let bin = std::env::home_dir().unwrap().join(".local/bin/ai-team");
    let call = |args: &[&str]| {
        Command::new(&bin)
            .current_dir(&run)
            .env_clear()
            .env("HOME", std::env::home_dir().unwrap())
            .env("PATH", std::env::var_os("PATH").unwrap())
            .env("AUDIT_TRAIL_FILE", &ledger)
            .args(args)
            .output()
            .unwrap()
    };
    let prepare = ["jira-comment-api", "--prepare-edit", "snapshot", "draft", "review"];
    let send = ["jira-upsert", "--summary", "--operator-edit", "--comment-id", "17", "QA-7", "draft"];
    let first = call(&prepare);
    assert!(first.status.success(), "{first:?}");
    let saved = fs::read(&file).unwrap();
    assert!(call(&prepare).status.success());
    fs::write(run.join("draft"), "Changed summary").unwrap();
    assert_eq!(call(&prepare).status.code(), Some(3));
    assert_eq!(fs::read(&file).unwrap(), saved);
    let rejected = call(&send);
    assert_eq!(rejected.status.code(), Some(3));
    assert!(String::from_utf8_lossy(&rejected.stderr).contains("approved-wiki"));
    fs::write(&ledger, "t|r|note|jira summary publication example.atlassian.net/QA-7/41/edit/17/2026-11-20T10:02:00.000+0000|publication reserved; check\n").unwrap();
    let retry = call(&send);
    assert_eq!(retry.status.code(), Some(3));
    assert!(String::from_utf8_lossy(&retry.stderr).contains("prior-attempt"));
    assert!(retry.stdout.is_empty());
}

#[test]
fn installed_network_scan_maps_serial_events_and_requires_a_complete_report() {
    let root = Project(std::env::temp_dir().join(format!("serial-proxy-{}", std::process::id())));
    fs::create_dir(&root.0).unwrap();
    let fixture = root.0.join("sync_queue");
    let build = Command::new("rustc")
        .args(["--edition=2021", "scripts/components/examples/sync_queue.rs", "-o"])
        .arg(&fixture)
        .output()
        .unwrap();
    assert!(build.status.success(), "{build:?}");
    let scan = Command::new(fixture).output().unwrap();
    assert!(scan.status.success(), "{scan:?}");

    let missing = Command::new(std::env::home_dir().unwrap().join(".local/bin/ai-test-checks"))
        .args(["network-proxy", "--phpunit", "--", "true"])
        .output()
        .unwrap();
    assert_eq!(missing.status.code(), Some(3), "{missing:?}");
    assert!(String::from_utf8_lossy(&missing.stderr).contains("incomplete PHPUnit source mapping"));
}

#[test]
fn profile_documents_the_installed_video_and_network_entry_points() {
    for path in ["agents/raphael.md", "skills/deliver-page-redesign/SKILL.md"] {
        let doc = fs::read_to_string(path).unwrap();
        assert!(doc.contains("~/.local/bin/ai-team browser-drive"), "{path}");
        assert!(!doc.contains("acceptance-video.cjs"), "{path}");
    }
    let audit = fs::read_to_string("skills/test-audit/SKILL.md").unwrap();
    for phrase in [
        "## Network proxy scan",
        "~/.local/bin/ai-test-checks network-proxy --test <test-file>",
        "~/.local/bin/ai-test-checks network-proxy --suite --",
        "AI_OLYMPUS_NETWORK_PROXY_TRACE",
        "~/.local/bin/ai-test-checks network-proxy --phpunit -- vendor/bin/pest",
        "--log-events-text",
        "--log-junit",
        "test=unattributed",
        "Exit `4` means the command passed but the proxy recorded a request.",
    ] {
        assert!(audit.contains(phrase), "{phrase}");
    }
}

#[test]
fn native_publisher_requires_a_current_revision_and_reconciles_ambiguous_writes() {
    let temp = Project(std::env::temp_dir().join(format!("publisher-{}", std::process::id())));
    let dir = &temp.0;
    fs::create_dir(dir).unwrap();
    let build = Command::new("rustc")
        .args(["--edition=2024", "tests/Fixtures/review-layout/gh.rs", "-o"])
        .arg(dir.join("gh"))
        .output()
        .unwrap();
    assert!(build.status.success(), "{build:?}");
    for name in [
        "record.md",
        "walkthrough.json",
        "files.json",
        "tree.json",
        "findings.json",
    ] {
        fs::copy(
            format!("tests/Fixtures/review-layout/{name}"),
            dir.join(name),
        )
        .unwrap();
    }
    fs::write(dir.join("round"),r#"{"repo":"o/r","pr":"7","sha":"7c1d2aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa","mode":"artifact","version":1,"roundId":"12345678-1234-1234-1234-123456789012","historyHash":"4f53cda18c2baa0c0354bb5f9a3ecbe5ed12ab4d8e11ba873c2f11161202b945"}"#).unwrap();

    let run = |head: &str, ambiguous: bool| {
        let mut cmd = Command::new(std::env::home_dir().unwrap().join(".local/bin/ai-team"));
        cmd.arg("review-post")
            .arg(fs::canonicalize("skills").unwrap())
            .arg(fs::canonicalize("commands/_shared").unwrap())
            .args([
                "https://github.com/o/r/pull/7",
                "--commit-id",
                head,
                "--meta-file",
                "record.md",
                "--walkthrough-file",
                "walkthrough.json",
                "--round-context",
                "round",
                "findings.json",
            ])
            .current_dir(dir)
            .env("PATH", dir)
            .env("AI_OLYMPUS_PR_ARTIFACTS", "1")
            .env("AUDIT_TRAIL_ROLE", "leonardo")
            .env("AUDIT_TRAIL_FILE", dir.join("ledger.audit"));
        if ambiguous {
            cmd.env("AMBIGUOUS", "1");
        }
        cmd.output().unwrap()
    };
    let stale = run(&"b".repeat(40), false);
    assert_eq!(stale.status.code(), Some(4), "{stale:?}");
    assert!(!dir.join("writes").exists());
    let uncertain = run("7c1d2aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa", true);
    assert_eq!(uncertain.status.code(), Some(3), "{uncertain:?}");
    assert!(String::from_utf8_lossy(&uncertain.stderr).contains("reconcile"));
    assert_eq!(fs::read_to_string(dir.join("writes")).unwrap(), "PUT\n");
    assert!(!dir.join("unexpected").exists());
    let ok = run("7c1d2aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa", false);
    assert!(ok.status.success(), "{ok:?}");
    assert!(
        String::from_utf8_lossy(&ok.stdout).contains("https://github.com/o/r/pull/7/artifacts/17")
    );
    assert_eq!(
        fs::read_to_string(dir.join("writes")).unwrap(),
        "PUT\nPUT\n"
    );
    let saved = fs::read_to_string(dir.join("saved")).unwrap();
    assert!(saved.contains("Change map"));
    assert!(saved.contains("The acceptance controller omits the required transaction"));
    assert!(saved.contains("The invitation expiry has no test"));
    assert!(!saved.contains("<!-- cr-"));
    assert!(!dir.join("unexpected").exists());
}

#[test]
fn pest_assertions_report_lines_without_disclosing_input() {
    let check = |source: &str| {
        let mut child = Command::new(
            std::env::home_dir()
                .unwrap()
                .join(".local/bin/ai-test-checks"),
        )
        .arg("pest-assertions")
        .stdin(Stdio::piped())
        .stdout(Stdio::piped())
        .stderr(Stdio::piped())
        .spawn()
        .unwrap();
        child
            .stdin
            .take()
            .unwrap()
            .write_all(source.as_bytes())
            .unwrap();
        child.wait_with_output().unwrap()
    };
    let valid = check("test('value', fn()=>expect(read())->toBe(1));");
    assert!(valid.status.success());
    assert!(valid.stdout.is_empty() && valid.stderr.is_empty());
    let invalid = check(
        "it('value', fn()=>expect('private-example')->toBe('x'));\nit('value', fn()=>work());",
    );
    assert!(!invalid.status.success());
    assert!(invalid.stdout.is_empty());
    let diagnostic = String::from_utf8(invalid.stderr).unwrap();
    assert!(diagnostic.contains("1: literal assertion"));
    assert!(diagnostic.contains("2: missing assertion"));
    assert!(!diagnostic.contains("private-example"));
}
