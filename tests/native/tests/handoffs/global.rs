use super::installer::{project, run_install};
use super::*;
use std::path::Path;

#[test]
fn home_installation_requires_a_home_and_explicit_consent() {
    let tmp = project();
    let dir = tmp.path();
    let home = tempfile::tempdir().unwrap();
    let conflict = run_install(dir, home.path(), &["--global", "--prune-global"]);
    assert_eq!(conflict.status.code(), Some(1));
    assert!(
        String::from_utf8_lossy(&conflict.stderr)
            .contains("--global and --prune-global are mutually exclusive")
    );
    assert!(!dir.join(".claude/skills").exists());
    success(run_install(dir, home.path(), &[]));
    for editor in [".claude", ".agents"] {
        assert!(
            dir.join(editor)
                .join("skills/code-review/SKILL.md")
                .is_file()
        );
        assert!(!home.path().join(editor).join("skills").exists());
    }
    let fresh = project();
    let output = success(
        Command::new(bin("ai-team"))
            .env_clear()
            .current_dir(fresh.path())
            .arg("olympus-cli")
            .arg(root())
            .args(["install", "--global"])
            .output()
            .unwrap(),
    );
    assert!(
        String::from_utf8(output)
            .unwrap()
            .contains("--global had no effect")
    );
    assert!(
        fresh
            .path()
            .join(".claude/skills/code-review/SKILL.md")
            .is_file()
    );
}

#[test]
fn home_cleanup_distinguishes_owned_skills_and_unmodified_command_files() {
    let tmp = project();
    let dir = tmp.path();
    let home = tempfile::tempdir().unwrap();
    let cleanup =
        || String::from_utf8(success(run_install(dir, home.path(), &["--prune-global"]))).unwrap();
    assert!(cleanup().contains("No skills from this package were left"));
    for editor in [".claude", ".agents"] {
        let base = home.path().join(editor);
        for skill in ["code-review", "foreign-skill"] {
            let path = base.join("skills").join(skill);
            fs::create_dir_all(&path).unwrap();
            fs::write(path.join("SKILL.md"), "shadow").unwrap();
        }
        let support = base.join("ai-olympus-commands/_shared");
        fs::create_dir_all(&support).unwrap();
        fs::copy(
            root().join("commands/_shared/verification.inc"),
            support.join("verification.inc"),
        )
        .unwrap();
    }
    let support = home.path().join(".claude/ai-olympus-commands/_shared");
    fs::copy(
        root().join("commands/_shared/skill-entry.inc"),
        support.join("skill-entry.inc"),
    )
    .unwrap();
    fs::write(support.join("krang-workflow.inc"), "a local edit").unwrap();
    fs::write(support.join("local-note.txt"), "foreign").unwrap();
    symlink(
        root().join("commands/_shared/security-delivery.inc"),
        support.join("security-delivery.inc"),
    )
    .unwrap();
    assert!(cleanup().contains("code-review"));
    for editor in [".claude", ".agents"] {
        let base = home.path().join(editor);
        assert!(!base.join("skills/code-review").exists());
        assert_eq!(
            fs::read_to_string(base.join("skills/foreign-skill/SKILL.md")).unwrap(),
            "shadow"
        );
        assert!(
            dir.join(editor)
                .join("skills/code-review/SKILL.md")
                .is_file()
        );
    }
    assert!(
        home.path()
            .join(".agents/ai-olympus-commands/_shared/verification.inc")
            .is_file()
    );
    for name in [
        "skill-entry.inc",
        "verification.inc",
        "security-delivery.inc",
    ] {
        assert!(!support.join(name).is_symlink() && !support.join(name).exists());
    }
    assert_eq!(
        fs::read_to_string(support.join("krang-workflow.inc")).unwrap(),
        "a local edit"
    );
    assert_eq!(
        fs::read_to_string(support.join("local-note.txt")).unwrap(),
        "foreign"
    );
}

fn verify_metrics(project: &Path, skills: &Path, support: &Path, n: usize) {
    let state = format!(".codex/run/round-{n}.json");
    let run = |action: &str, args: &[&str], input: &str| {
        success(invoke(
            Command::new(bin("ai-review-engine"))
                .current_dir(project)
                .args(["review-state", action, "--state", &state])
                .args(args),
            input.as_bytes(),
        ))
    };
    run("init", &["--repo", "acme/shop", "--pr", &n.to_string()], "");
    let report = format!(
        "# Code Review\n\n**Status:** converged\n**Counts:** Critical 0 · Moderate 0\n**Reviewed revision:** {}\n**Last updated:** 2026-09-03T12:00:00Z\n\n## Findings\n",
        "a".repeat(40)
    );
    fs::write(project.join("changes"), "src/example.rs\n").unwrap();
    run(
        "record",
        &[
            "--skills",
            skills.to_str().unwrap(),
            "--changed-files",
            "changes",
            "--input",
            "-",
        ],
        &report,
    );
    let status = json(&run(
        "evaluate",
        &["--skills", skills.to_str().unwrap()],
        "",
    ));
    assert_eq!(status["iteration"], 1);
    assert_eq!(status["verdict"], "converged");
    let store = project.join(format!("metrics-{n}.jsonl"));
    success(
        Command::new(bin("ai-team"))
            .current_dir(project)
            .arg("record-metrics")
            .arg(support)
            .args([
                "--initial-tier",
                "STANDARD",
                "--final-tier",
                "STANDARD",
                "--status",
                "success",
                "--review-state",
                &state,
                "--store",
            ])
            .arg(&store)
            .output()
            .unwrap(),
    );
    assert!(
        fs::read_to_string(store)
            .unwrap()
            .contains("\"iterations\":1")
    );
}

fn verify_entry(
    home: &Path,
    skills: &Path,
    public: &Path,
    support: &Path,
    name: &str,
    command: &str,
) {
    let path = skills.join(name);
    let text = fs::read_to_string(path.join("SKILL.md")).unwrap();
    assert!(text.contains("~/.local/bin/ai-team command-helper SKILL.md skill-entry.inc"));
    assert!(!text.contains("For a bounded work step already in progress"));
    let out = success(
        Command::new(bin("ai-team"))
            .current_dir(&path)
            .env("HOME", home)
            .args(["command-helper", "SKILL.md", "skill-entry.inc"])
            .output()
            .unwrap(),
    );
    let file = support.join("skill-entry.inc").canonicalize().unwrap();
    assert_eq!(
        String::from_utf8(out).unwrap().trim(),
        file.to_str().unwrap()
    );
    let entry = fs::read_to_string(file).unwrap();
    assert!(entry.contains(&format!("| `${name}` | `commands/{command}.md` |")));
    assert!(entry.contains("An unmapped user invocation also stays in its current executor"));
    assert!(entry.contains("resume below the entry link"));
    assert!(
        fs::read_to_string(public.join(format!("{command}.md")))
            .unwrap()
            .contains(&format!("commands/_shared/orchestration/{name}.inc"))
    );
    assert!(support.join(format!("orchestration/{name}.inc")).is_file());
}

#[test]
fn all_five_layouts_resolve_their_own_workflows_and_record_review_metrics() {
    let tmp = project();
    let dir = tmp.path();
    let home = tempfile::tempdir().unwrap();
    let home = home.path().canonicalize().unwrap();
    let out = String::from_utf8(success(run_install(dir, &home, &["--global"]))).unwrap();
    assert!(out.contains("override the project copy"));
    for editor in [".claude", ".agents"] {
        let folder = home.join(editor);
        let skills = folder.join("skills");
        assert!(out.contains(skills.to_str().unwrap()));
        assert!(skills.join("code-review/SKILL.md").is_file());
        let resolved = success(
            Command::new(bin("ai-team"))
                .current_dir(&home)
                .env("HOME", &home)
                .arg("command-helper")
                .arg(skills.join("security-audit/SKILL.md"))
                .arg("skill-entry.inc")
                .output()
                .unwrap(),
        );
        assert_eq!(
            String::from_utf8(resolved).unwrap().trim(),
            folder
                .join("ai-olympus-commands/_shared/skill-entry.inc")
                .to_str()
                .unwrap()
        );
    }
    let instructions = dir.join("AGENTS.md");
    let custom = dir.join(".agents/skills/process-code-review/SKILL.md");
    fs::write(&instructions, "Custom project instructions.\n").unwrap();
    fs::write(&custom, "Custom review procedure.\n").unwrap();
    fs::copy(
        root().join("tests/Fixtures/legacy-skills/do-it-0.5.md"),
        dir.join(".agents/skills/do-it/SKILL.md"),
    )
    .unwrap();
    success(run_install(dir, &home, &[]));
    assert_eq!(
        fs::read_to_string(custom).unwrap(),
        "Custom review procedure.\n"
    );
    assert_eq!(
        fs::read_to_string(instructions).unwrap(),
        "Custom project instructions.\n"
    );
    git(dir, &["init", "-q"]);
    git(dir, &["commit", "--allow-empty", "-qm", "fixture"]);
    fs::create_dir_all(dir.join(".codex/run")).unwrap();
    let layouts = [
        (root(), "skills", "commands", "commands"),
        (
            dir.to_owned(),
            ".claude/skills",
            ".claude/commands",
            ".claude/command-support",
        ),
        (
            dir.to_owned(),
            ".agents/skills",
            ".codex/commands",
            ".codex/commands",
        ),
        (
            home.clone(),
            ".claude/skills",
            ".claude/ai-olympus-commands",
            ".claude/ai-olympus-commands",
        ),
        (
            home.clone(),
            ".agents/skills",
            ".agents/ai-olympus-commands",
            ".agents/ai-olympus-commands",
        ),
    ];
    for (i, (base, skills, public, support)) in layouts.iter().enumerate() {
        let skills = base.join(skills);
        let support = base.join(support).join("_shared");
        for (name, command) in [
            ("build-prototype", "build-prototype"),
            ("do-it", "do-it"),
            ("verify-merge-readiness", "prepare-issue-for-merge"),
        ] {
            verify_entry(&home, &skills, &base.join(public), &support, name, command);
        }
        assert!(
            !fs::read_to_string(skills.join("class-refactoring/SKILL.md"))
                .unwrap()
                .contains("ai-team command-helper SKILL.md skill-entry.inc")
        );
        verify_metrics(dir, &skills, &support, i + 1);
    }
}
