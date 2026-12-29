use super::installer::{install, project};
use super::*;
use std::path::Path;

#[test]
fn installed_command_payloads_and_codex_placeholders_match_the_package() {
    fn compare(source: &Path, targets: &[std::path::PathBuf]) -> usize {
        let mut files = 0;
        for entry in fs::read_dir(source).unwrap() {
            let entry = entry.unwrap();
            let paths = targets
                .iter()
                .map(|dir| dir.join(entry.file_name()))
                .collect::<Vec<_>>();
            if entry.file_type().unwrap().is_dir() {
                files += compare(&entry.path(), &paths);
            } else {
                let bytes = fs::read(entry.path()).unwrap();
                for path in paths {
                    assert_eq!(fs::read(&path).unwrap(), bytes, "{}", path.display());
                }
                files += 1;
            }
        }
        files
    }
    let tmp = project();
    install(tmp.path(), &[]);
    let dir = tmp.path();
    let commands = dir.join(".claude/commands");
    assert_eq!(
        fs::read_dir(&commands)
            .unwrap()
            .filter(|entry| entry
                .as_ref()
                .unwrap()
                .path()
                .extension()
                .is_some_and(|ext| ext == "md"))
            .count(),
        8
    );
    for entry in fs::read_dir(root().join("commands")).unwrap() {
        let path = entry.unwrap().path();
        if path.extension().is_some_and(|ext| ext == "md") {
            let name = path.file_name().unwrap();
            let bytes = fs::read(&path).unwrap();
            for target in [&commands, &dir.join(".codex/commands")] {
                assert_eq!(fs::read(target.join(name)).unwrap(), bytes);
            }
        }
    }
    assert!(!commands.join("_shared/krang-workflow.inc").exists());
    for name in [
        "verify-merge-readiness",
        "do-it",
        "merge-next-issue",
        "deliver-page-redesign",
    ] {
        assert!(
            dir.join(".agents/skills")
                .join(name)
                .join("SKILL.md")
                .is_file(),
            "{name}"
        );
    }
    let targets = [".claude/command-support/_shared", ".codex/commands/_shared"]
        .map(|path| tmp.path().join(path));
    let source = root().join("commands/_shared");
    assert!(source.join("skill-entry.inc").is_file());
    assert!(compare(&source, &targets) > 20);
    let mut definitions = fs::read_dir(root().join("codex/agents"))
        .unwrap()
        .map(|entry| entry.unwrap().path())
        .filter(|file| file.extension().is_some_and(|ext| ext == "toml"))
        .collect::<Vec<_>>();
    assert!(definitions.len() > 8);
    definitions.push(root().join("AGENTS.md"));
    for file in definitions {
        let text = fs::read_to_string(&file).unwrap();
        assert!(text.contains("`<skills>/<path>` means `.agents/skills/<path>` (`.codex/rules/general/general.md` *Installed script paths*)"));
        assert!(text.contains("`<commands>/<path>` means `.codex/commands/<path>`"));
        assert!(!text.contains("\n## Installed script paths\n"));
        for word in text.split_whitespace().filter(|word| {
            word.contains("skills/_shared/")
                || word.contains("commands/_shared/")
                || word.contains("<skills>/_shared/")
                || word.contains("<commands>/_shared/")
        }) {
            for ext in [".sh", ".py", ".jq", ".php"] {
                assert!(!word.contains(ext), "{} {word}", file.display());
            }
        }
    }
}

#[test]
fn project_owns_its_root_instructions_even_during_forced_updates() {
    let tmp = project();
    let dir = tmp.path();
    let claude = dir.join("CLAUDE.md");
    let agents = dir.join("AGENTS.md");
    assert!(!root().join("templates/CLAUDE.md").exists());
    install(dir, &[]);
    assert!(!claude.exists());
    let instructions = fs::read_to_string(&agents).unwrap();
    assert_eq!(
        instructions,
        fs::read_to_string(root().join("AGENTS.md")).unwrap()
    );
    for text in [
        "Finalization",
        "quality-gates.md",
        "`.codex/rules/`",
        "`.agents/skills/`",
        "`.codex/agents/`",
        "`.codex/run/`",
        "`$skill-name`",
    ] {
        assert!(instructions.contains(text), "{text}");
    }
    assert!(!instructions.contains("composer build"));
    assert!(!instructions.contains("Edit the tracked `rules/`"));
    fs::write(&agents, "project-owned instructions").unwrap();
    install(dir, &[]);
    assert!(!claude.exists());
    assert_eq!(
        fs::read_to_string(&agents).unwrap(),
        "project-owned instructions"
    );
    fs::write(&claude, "my custom CLAUDE.md").unwrap();
    install(dir, &["--force"]);
    assert_eq!(fs::read_to_string(claude).unwrap(), "my custom CLAUDE.md");
    assert_eq!(
        fs::read_to_string(agents).unwrap(),
        "project-owned instructions"
    );
    let fresh = project();
    fs::create_dir_all(fresh.path().join("vendor/laravel/boost")).unwrap();
    install(fresh.path(), &["--force"]);
    for name in ["CLAUDE.md", "AGENTS.md", ".ai/guidelines/ai-olympus.md"] {
        assert!(!fresh.path().join(name).exists(), "{name}");
    }
}

#[test]
fn codex_installs_only_the_canonical_agent_adapters_with_their_declared_tiers() {
    let tmp = project();
    let dir = tmp.path();
    fs::write(dir.join("AGENTS.md"), "project-owned instructions").unwrap();
    fs::create_dir_all(dir.join("vendor/foreign")).unwrap();
    fs::write(dir.join("vendor/foreign/extra.toml"), "unrelated").unwrap();
    install(dir, &[]);
    assert_eq!(
        fs::read_to_string(dir.join("AGENTS.md")).unwrap(),
        "project-owned instructions"
    );
    for path in [
        ".agents/skills/code-review/SKILL.md",
        ".codex/agent-instructions/krang.md",
        ".codex/rules/php/core-standards.md",
    ] {
        assert!(dir.join(path).is_file(), "{path}");
    }
    let models = [
        ("april", "gpt-6-luna", "medium"),
        ("baxter", "gpt-6-luna", "medium"),
        ("casey", "gpt-6-luna", "high"),
        ("donatello", "gpt-5.6-terra", "high"),
        ("krang", "gpt-6.1-sol", "high"),
        ("leonardo", "gpt-6.1-sol", "high"),
        ("michelangelo", "gpt-6-astra", "high"),
        ("raphael", "gpt-6-luna", "medium"),
        ("splinter", "gpt-6.1-sol", "high"),
    ];
    let installed = dir.join(".codex/agents");
    for path in [
        root().join("agents"),
        root().join("codex/agents"),
        installed.clone(),
    ] {
        assert_eq!(fs::read_dir(path).unwrap().count(), models.len());
    }
    for (name, model, effort) in models {
        assert!(root().join(format!("agents/{name}.md")).is_file());
        let content = fs::read_to_string(installed.join(format!("{name}.toml"))).unwrap();
        assert_eq!(
            content,
            fs::read_to_string(root().join(format!("codex/agents/{name}.toml"))).unwrap()
        );
        for text in [
            &format!("name = \"{name}\""),
            "description = \"",
            "developer_instructions = \"\"\"",
            &format!("`.codex/agent-instructions/{name}.md`"),
            "`.agents/skills/",
            "`.codex/rules/",
            &format!("model = \"{model}\""),
            &format!("model_reasoning_effort = \"{effort}\""),
            &format!("Default tier: `{model}` at `{effort}` reasoning effort"),
        ] {
            assert!(content.contains(text), "{name}: {text}");
        }
    }
}

#[test]
fn broken_editor_sources_stop_before_generating_cursor_or_antigravity_files() {
    let package = project();
    let team = bin("ai-team");
    success(
        Command::new(&team)
            .arg("olympus")
            .arg(package.path())
            .output()
            .unwrap(),
    );
    for name in ["agents/krang.md", "rules/general/general.md"] {
        let path = package.path().join(name);
        let original = fs::read(&path).unwrap();
        fs::remove_file(&path).unwrap();
        symlink(package.path().join("missing.md"), &path).unwrap();
        let target = project();
        let out = Command::new(&team)
            .env_clear()
            .current_dir(target.path())
            .arg("deploy")
            .arg(package.path())
            .arg(target.path())
            .output()
            .unwrap();
        assert!(!out.status.success());
        let error = String::from_utf8_lossy(&out.stderr);
        assert!(
            error.contains("Invalid package file") && error.contains(name),
            "{error}"
        );
        assert!(!target.path().join(".cursor").exists());
        assert!(!target.path().join(".agents/rules").exists());
        fs::remove_file(&path).unwrap();
        fs::write(&path, original).unwrap();
    }
}
