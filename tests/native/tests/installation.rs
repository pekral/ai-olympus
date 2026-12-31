use std::{collections::BTreeSet, fs, path::Path};

fn project_root() -> &'static Path {
    Path::new(env!("CARGO_MANIFEST_DIR"))
        .ancestors()
        .nth(2)
        .unwrap()
}

fn read(name: &str) -> String {
    fs::read_to_string(project_root().join(name)).unwrap()
}

fn stems(folder: &str, extension: &str) -> BTreeSet<String> {
    fs::read_dir(project_root().join(folder))
        .unwrap()
        .filter_map(|file| {
            let path = file.unwrap().path();
            path.extension()
                .is_some_and(|ext| ext == extension)
                .then(|| path.file_stem().unwrap().to_str().unwrap().to_owned())
        })
        .collect()
}

fn keys(text: &str) -> BTreeSet<&str> {
    text.split_once("\n## Project manifest\n")
        .unwrap()
        .1
        .lines()
        .take_while(|line| !line.starts_with("## "))
        .filter_map(|line| {
            line.strip_prefix("| `")?
                .split_once("` |")
                .map(|pair| pair.0)
        })
        .collect()
}

#[test]
fn validation_guide_tracks_effort_and_current_head_handoffs() {
    let text = read("docs/agents.md");
    assert!(text.contains("`krang` and `michelangelo` run at `high` by an explicit decision of the repository owner. `raphael` runs at `medium`"));
    for phrase in [
        "set to `max` on every agent",
        "set to `high` on every agent",
    ] {
        assert!(!text.contains(phrase), "{phrase}");
    }
    for phrase in [
        "and always once after the `leonardo` CR converges",
        "once after the `leonardo` CR converges (every run)",
        "always after the CR converges",
    ] {
        assert!(!text.contains(phrase), "{phrase}");
    }
    for phrase in [
        "unless `krang` skipped that pass because the converged head already carries a green validation from this run",
        "after the CR converges unless the converged head already carries a green validation from this run",
    ] {
        assert!(text.contains(phrase), "{phrase}");
    }
    assert!(!text.contains("`donatello`'s scoped-validation handoff (the executed tests"));
    assert!(text.contains("`donatello`'s handoff for the current head SHA (the executed tests, the coverage verdict, the acceptance-criteria statuses)"));
}

#[test]
fn retired_roles_guide() {
    assert!(
        !project_root()
            .join("assets/agents/zeus.svg")
            .try_exists()
            .unwrap()
    );
    let text = read("docs/agents.md");
    assert!(text.contains("never a tracker publish (that is `april`'s)"));
    assert!(!text.contains("`composer build`, publishing the post-convergence comment"));
    for phrase in [
        "## Retired agents",
        "| `apollon` — test engineer & post-convergence reporter |",
    ] {
        assert!(text.contains(phrase), "{phrase}");
    }
    assert!(text.contains("| `zeus` — backlog owner / project manager |"));
    assert!(!text.contains("### <img src=\"../assets/agents/zeus.svg\""));
}

#[test]
fn qa_sandbox_guide() {
    let text = read("docs/agents.md");
    assert!(text.contains("the project's own `interactive-testing` skill when it ships one"));
    assert!(text.contains("The former reviewer `argos` maps to `leonardo`; the former acceptance tester `argus` maps to `raphael`."));
}

#[test]
fn private_plan_guide() {
    let text = read("docs/agents.md");
    assert!(text.contains("tools: Read, Glob, Grep, Bash, WebSearch, WebFetch"));
    assert!(!text.contains("A read-only reviewer needs `Read, Glob, Grep, Bash` only."));
}

#[test]
fn capability_guide() {
    let security = read("SECURITY.md");
    let docs = read("docs/agents.md");
    fn section<'a>(text: &'a str, title: &str) -> &'a str {
        text.split_once(title)
            .unwrap()
            .1
            .split("\n## ")
            .next()
            .unwrap()
    }
    let residual = section(&security, "## Agent capability model & residual risk");
    let files = section(&security, "## Files this package writes");
    let architecture = section(&docs, "## Architecture constraint");
    let capability = section(&docs, "## Capability model");
    let roster = section(&docs, "## Agent roster");
    let agents = stems("agents", "md");
    assert!(!agents.is_empty());
    for name in agents {
        assert!(roster.contains(&format!("`{name}`")), "{name}");
    }
    for command in ["agent-skills bash-guard", "ai-olympus bash-guard"] {
        for file in ["README.md", "docs/agents.md", "docs/installation.md"] {
            assert!(!read(file).contains(command), "{file}");
        }
        for line in security.lines().filter(|line| line.contains(command)) {
            assert!(line.starts_with("- **If you ever installed the removed hook, `install` now removes its entry for you.**"));
        }
    }
    for entry in fs::read_dir(project_root().join("src")).unwrap() {
        let path = entry.unwrap().path();
        let name = path.file_name().unwrap().to_str().unwrap();
        assert!(!matches!(
            name,
            "InstallerHookSettings.php" | "BashCommandTokenizer.php"
        ));
        assert!(!(name.contains("BashBoundary") && name.ends_with(".php")));
    }
    for phrase in [
        "## Agent capability model & residual risk",
        "the installer writes no Bash restriction",
        "without an opt-in flag",
        "### `--deny-network-bash`",
        "It narrows the gap; it does not close it.",
        "this is not an egress control",
        "a **non-string** item inside `permissions.deny`",
    ] {
        assert!(security.contains(phrase), "{phrase}");
    }
    for phrase in [
        "### `--enforce-agent-bash-boundary`",
        "\"hooks\": [{ \"type\": \"command\"",
    ] {
        assert!(!security.contains(phrase), "{phrase}");
    }
    assert!(security.contains("### `--deny-network-bash`"));
    for phrase in [
        "**No mechanism makes the boundary per-agent.**",
        "the only tier that would cover child processes",
        "**If you ever installed the removed hook, `install` now removes its entry for you.**",
        "exits `1`",
        "the error is printed on **every** Bash call until the entry is gone",
        "Every `install` run now deletes it (issue #6)",
        "restart the session",
        "the flag itself wrote `agent-skills bash-guard`",
        "`…/agent-skills' bash-guard`",
        "reads `.claude/settings.local.json` on every run",
        "Cannot parse Claude settings file",
    ] {
        assert!(residual.contains(phrase), "{phrase}");
    }
    for phrase in [
        "deletes hook handlers pointing at the removed `bash-guard`",
        "read on every run (invalid JSON fails the install)",
    ] {
        assert!(files.contains(phrase), "{phrase}");
    }
    for phrase in [
        "## Architecture constraint",
        "**This package ships instructions, never a runtime.**",
        "not a permission engine, a logging daemon, or a consent broker",
    ] {
        assert!(docs.contains(phrase), "{phrase}");
    }
    for phrase in ["One deliberate exception", "src/AgentBashBoundary"] {
        assert!(!architecture.contains(phrase), "{phrase}");
    }
    for phrase in [
        "**Why Bash stays advisory.**",
        "The second mechanism, a per-agent `PreToolUse` hook, does **not** exist here.",
        "The per-agent half of the boundary is therefore advisory in full.",
    ] {
        assert!(capability.contains(phrase), "{phrase}");
    }
}

#[test]
fn reporting_exclusions_guide() {
    let text = read("docs/agents.md");
    for phrase in [
        "Handoff: `Reporting done` or `Reporting done (no tracker)`.",
        "└─ Reporting done (tracker comment link) | Reporting done (no tracker) (inline)",
        "judged on the comment's content, never its author",
    ] {
        assert!(!text.contains(phrase), "{phrase}");
    }
    for phrase in [
        "Handoff: `Reporting done`, `Reporting done (already covered)` with the covering comment's URL",
        "Reporting done (comment link, read back) | Reporting done (already covered) (covering comment URL)",
        "is admissible evidence; inside that set the skip is judged on the comment's content",
        "an unconfirmed write is `Blocked` rather than a reported success",
    ] {
        assert!(text.contains(phrase), "{phrase}");
    }
    for phrase in [
        "an unregistered `april` stops the run `Blocked` with the remediation",
        "no other agent publishes the report in its place",
    ] {
        assert!(text.contains(phrase), "{phrase}");
    }
}

#[test]
fn planner_guide() {
    let text = read("docs/agents.md");
    assert!(!text.contains("shared-resource entries of the project memory"));
    let text = read("CHANGELOG.md");
    assert!(text.contains("(#369)"));
    assert!(text.contains("after at most three decisions in total, the first included, when the blocker is a unit of the request"));
    let text = read("docs/agents.md");
    assert!(text.contains("Before it dispatches a step, `krang` also decides"));
    let text = read("CHANGELOG.md");
    assert!(text.contains("a file, a branch, a ledger, or a tree of a live run waits"));
    for path in ["AGENTS.md", "CLAUDE.md"] {
        assert!(read(path).contains("ai-quality-gate olympus-run --exclusive --command"));
    }
    assert!(
        !project_root()
            .join("commands/_shared/gate-record.sh")
            .try_exists()
            .unwrap()
    );
}

#[test]
fn splinter_history_and_assets() {
    let text = read("docs/agents.md");
    for phrase in [
        "**The identifier `splinter` is reused.**",
        "From this release `splinter` is the independent security agent",
        "dated before 2026-11-09 in a pull request, brief, or memory entry still means `krang`",
        "The installer never removes the new `splinter` definition",
        "### <a href=\"../assets/agents/splinter.png\">",
    ] {
        assert!(text.contains(phrase), "{phrase}");
    }
    let manifest: serde_json::Value =
        serde_json::from_str(&read("assets/agents/manifest.json")).unwrap();
    assert!(
        manifest["agents"]
            .as_array()
            .unwrap()
            .iter()
            .any(|entry| entry["id"] == "splinter")
    );
    let prompts: serde_json::Value =
        serde_json::from_str(&read("assets/agents/prompts.json")).unwrap();
    assert!(prompts["prompts"].get("splinter").is_some());
    for file in [
        "assets/agents/splinter.png",
        "assets/agents/thumbnails/splinter.png",
    ] {
        assert!(project_root().join(file).is_file());
    }
}

fn linked_skill_instructions(skill: &str) -> String {
    let folder = project_root().join("skills").join(skill);
    let main = fs::read_to_string(folder.join("SKILL.md")).unwrap();
    let mut sections = vec![main.clone()];
    for line in main.lines() {
        if let Some(link) = line.strip_prefix("Read and apply `references/") {
            let (file, _) = link.split_once('`').unwrap();
            assert!(file.ends_with(".md") && !file.contains('/'));
            sections.push(fs::read_to_string(folder.join("references").join(file)).unwrap());
        }
    }
    assert!(sections.len() > 1, "{skill}");
    sections.join("\n")
}

#[test]
fn feedback_stays_out_of_ordinary_workflows() {
    for skill in ["resolve-issue", "merge-github-pr"] {
        assert!(
            !linked_skill_instructions(skill).contains("feedback-loop"),
            "{skill}"
        );
    }
}

#[test]
fn route_access_checks_include_linked_instructions() {
    let security = linked_skill_instructions("security-review");
    assert_eq!(
        security
            .matches("### Route Access of Changed Routes (issue #586)")
            .count(),
        1
    );
    let authorization = linked_skill_instructions("laravel-authorization-review");
    assert!(!authorization.contains(
        "skip framework / vendor / `telescope` / `horizon` / `_ignition` routes unless asked"
    ));
}

#[test]
fn route_access_history_matches_the_review_step() {
    let history = read("CHANGELOG.md");
    let release = history
        .split_once("## [0.5.2]")
        .unwrap()
        .1
        .split_once("## [0.5.1]")
        .unwrap()
        .0;
    assert!(release.contains("(#586)"));
    assert!(release.contains("Route Access of Changed Routes"));
}

#[test]
fn krang_start_guide() {
    let section = "Starting the orchestrator — the top-level role and the nested hand-over";
    let readme = read("README.md");
    let docs = read("docs/agents.md");
    assert_eq!(readme.matches(section).count(), 1);
    assert_eq!(docs.matches(section).count(), 3);
    for command in [
        "claude --agent krang \"resolve https://github.com/owner/repo/issues/123\"",
        "Follow .codex/commands/_shared/krang-workflow.inc as krang and resolve https://github.com/owner/repo/issues/123",
    ] {
        assert_eq!(readme.matches(command).count(), 1);
    }
    for old in [
        "cannot spawn their own subagents",
        "single nesting level",
        "one-level limit",
        "one-level nesting",
        "third nesting level",
    ] {
        assert!(!docs.contains(old));
    }
    let paths = std::process::Command::new("git")
        .current_dir(project_root())
        .args([
            "ls-files",
            "-z",
            "--",
            "README.md",
            "docs/*.md",
            ":!docs/memory/**",
        ])
        .output()
        .unwrap();
    assert!(paths.status.success());
    let names = String::from_utf8(paths.stdout).unwrap();
    assert!(names.split_terminator('\0').any(|p| p == "docs/agents.md"));
    for path in names.split_terminator('\0') {
        let text = read(path);
        for phrase in [
            "Delegate this request to the `krang` agent",
            "Never run the steps in the main session instead",
            "registered `krang` agent",
            "@krang ",
            "Use the krang agent",
        ] {
            assert!(!text.contains(phrase), "{path}: {phrase}");
        }
    }
}

#[test]
fn queue_guide_limits_reuse_to_trusted_authors() {
    let docs = read("docs/workflows.md");
    let text = docs.split_whitespace().collect::<Vec<_>>().join(" ");
    assert!(text.contains("only when the author of that issue is trusted"));
    assert!(!text.contains("a recurring report"));
}

#[test]
fn memory_store_is_not_an_installer_dependency() {
    assert!(read("SECURITY.md").contains("| `.claude/run/code-review-memory.sqlite` (`.codex/run/` under Codex) | `composer olympus -- memory migrate`, `memory add`, `memory stats`, and `memory paths --update`, never `install` |"));
    let readme = read("README.md");
    assert!(readme.contains("### Code-review memory"));
    assert!(readme.contains("composer olympus -- memory migrate"));
    assert!(readme.contains(
        "Exit `0` is a result (possibly empty), `1` a usage error, `2` an unavailable memory."
    ));
    assert!(readme.contains("`krang` is the only writer: it adds one short TL;DR entry"));
    let changelog = read("CHANGELOG.md");
    assert!(changelog.contains("the agent memory is now a per-user SQLite database with FTS5"));
    assert!(changelog.contains("(#343)"));
    let composer: serde_json::Value = serde_json::from_str(&read("composer.json")).unwrap();
    for group in ["require", "suggest"] {
        assert!(composer[group].get("ext-pdo_sqlite").is_none());
    }
}

#[test]
fn memory_promotion_guide_matches_installed_skills() {
    let contract = "skills/code-review/references/learning-promotion.md";
    let workflow = read("commands/_shared/orchestration/learning-promotion.inc");
    assert!(workflow.contains(&format!("`@{contract}`")));
    assert!(project_root().join(contract).is_file());
    assert!(
        !project_root()
            .join("skills/compact-project-memory")
            .exists()
    );
    assert!(!read("docs/skills.md").contains("compact-project-memory"));
    let changelog = read("CHANGELOG.md");
    assert!(changelog.contains("Run `install --prune` to delete the installed `skills/compact-project-memory/` copy in a consuming project. The change touches `rules/compound-engineering/memory.md`"));
    assert!(!changelog.contains("delete the installed copy ("));

    assert!(changelog.contains(
        "After `written`, `krang` closes the proposal issue of the written candidate as completed"
    ));
}

#[test]
fn active_package_documents_reference_markdown_rules_outside_cursor() {
    assert!(
        !project_root()
            .join("assets/agents/metis.png")
            .try_exists()
            .unwrap()
    );
    let output = std::process::Command::new("git")
        .current_dir(project_root())
        .args([
            "ls-files",
            "-z",
            "--",
            "*.md",
            "*.mdc",
            "*.inc",
            "*.sh",
            "*.json",
            "*.yml",
            "*.yaml",
            "*.toml",
            ":!docs/memory/**",
            ":!CHANGELOG.md",
        ])
        .output()
        .unwrap();
    assert!(output.status.success());
    let names = String::from_utf8(output.stdout).unwrap();
    assert!(names.split_terminator('\0').any(|name| name == "README.md"));
    let mut retired = Vec::new();
    for entry in fs::read_dir(project_root().join("rules")).unwrap() {
        let entry = entry.unwrap();
        if entry.file_type().unwrap().is_dir() {
            let folder = format!("rules/{}", entry.file_name().to_str().unwrap());
            retired.extend(
                stems(&folder, "md")
                    .into_iter()
                    .map(|name| format!("{folder}/{name}.mdc")),
            );
        }
    }
    assert!(
        retired
            .iter()
            .any(|path| path == "rules/php/core-standards.mdc")
    );
    for file in names.split_terminator('\0') {
        if project_root().join(file).is_symlink() {
            continue;
        }
        let text = read(file);
        assert!(
            !text.contains("metis"),
            "{file} references the retired analysis agent"
        );
        assert!(
            !text.contains("*Inline review comments*"),
            "{file} cites the retired review section"
        );
        for retired in [
            "a concrete input value, a request / event payload, a boundary value, an expected output, or an expected error message",
            "If the assignment contains test data or test scenarios, verify they are covered by existing or new tests. Flag missing test coverage as a finding.",
        ] {
            assert!(
                !text.contains(retired),
                "{file} duplicates or weakens the profile's data coverage rule"
            );
        }
        for path in &retired {
            for (start, _) in text.match_indices(path) {
                assert!(
                    text[..start].ends_with(".cursor/"),
                    "{file} still references {path}"
                );
            }
        }
    }
}

#[test]
fn the_assignment_catalog_entry_and_walkthrough_guides_resolve() {
    let guide = read("docs/rules.md");
    assert!(guide.contains(
        "[`compound-engineering/assignment.md`](../rules/compound-engineering/assignment.md)"
    ));
    for path in [
        "rules/compound-engineering/assignment.md",
        "skills/interactive-testing/references/affected-parts.md",
        "skills/interactive-testing/references/restricted-paths.md",
    ] {
        assert!(project_root().join(path).is_file(), "{path}");
    }
}

#[test]
fn restored_php_scopes_include_the_shipped_composer_bridge() {
    assert!(project_root().join("src/Installer.php").is_file());
    for name in ["rules/laravel/laravel.md", "rules/php/core-standards.md"] {
        let rule = read(name);
        let header = rule
            .strip_prefix("---\n")
            .unwrap()
            .split_once("\n---\n")
            .unwrap()
            .0;
        let (_, paths) = header.split_once("\npaths:\n").unwrap();
        assert_eq!(paths, "  - \"**/*.php\"", "{name}");
    }
}

#[test]
fn adaptive_routing_guides_keep_the_platform_contract() {
    assert!(!read("AGENTS.md").contains("model_reasoning_effort"));
    let agents = read("docs/agents.md");
    for term in [
        "## Adaptive routing (always on)",
        "~/.local/share/ai-olympus/bin/ai-agent-router olympus-risk",
        "What this trades away, stated rather than hidden",
        "It is platform-neutral.",
    ] {
        assert!(agents.contains(term), "{term}");
    }
    let readme = read("README.md");
    for term in [
        "### Adaptive routing — how much pipeline a task gets",
        "`--thorough`",
        "so Codex / OpenAI sessions route identically",
    ] {
        assert!(readme.contains(term), "{term}");
    }
    let files = std::process::Command::new("git")
        .current_dir(project_root())
        .args(["ls-files", "-z", "--", "docs/*.md", ":!docs/memory/**"])
        .output()
        .unwrap();
    assert!(files.status.success());
    let names = String::from_utf8(files.stdout).unwrap();
    assert!(
        names
            .split_terminator('\0')
            .any(|name| name == "docs/agents.md")
    );
    for name in names.split_terminator('\0') {
        let text = read(name);
        for claim in [
            "self-check runs `code-review`",
            "self-check runs `security-review`",
            "self-check with `code-review`",
            "self-check still runs `code-review`",
            "pass running `code-review`",
            "runs `code-review` + `security-review`",
            "`code-review` + `security-review` over its own diff",
            "`code-review` + `security-review` once over its own diff",
        ] {
            assert!(!text.contains(claim), "{name}: {claim}");
        }
    }
}

#[test]
fn restored_manifest_matches_the_installation_guide() {
    let guide = read("docs/installation.md");
    let rules = read("rules/general/general.md");
    let expected = keys(&rules);
    assert!(!expected.is_empty());
    let mut documented = keys(&guide);
    documented.remove("coverage.ci-check");
    assert_eq!(documented, expected);
    for key in ["recurrence.threshold", "recurrence.window-days"] {
        assert!(guide.contains(&format!(
            "| `{key}` | `ai-review-engine recurrence <skills>` |"
        )));
    }
    for key in [
        "promotion.min-occurrences",
        "promotion.min-distinct-tasks",
        "promotion.min-confidence",
    ] {
        assert!(guide.contains(&format!("| `{key}` | `ai-review-engine recurrence <skills> --patterns`, `~/.local/bin/ai-team promote-learning` |")));
    }
    let readme = read("README.md");
    assert!(readme.contains("(docs/installation.md#project-manifest)"));
    assert!(readme.contains("(docs/installation.md#cli-switches)"));
    assert!(guide.contains("\n## CLI Switches\n"));
}

#[test]
fn installation_explains_how_to_repair_the_default_branch() {
    let guide = read("docs/installation.md");
    assert!(guide.contains("The default branch is the branch `refs/remotes/origin/HEAD` names, and never a guessed `main` or `master`."));
    assert!(guide.contains("run `git remote set-head origin --auto` once in the project."));
}

#[test]
fn install_examples_select_the_development_branch() {
    let security = read("SECURITY.md");
    assert!(security.contains(
        "When you `composer require pekral/ai-olympus:dev-master --dev`, Composer may ask:"
    ));
    assert!(security.contains("composer require pekral/ai-olympus:dev-master --dev --no-plugins   # skip the plugin during install"));
    assert!(!security.contains("composer require pekral/ai-olympus`,"));
    assert!(!security.contains("composer require pekral/ai-olympus --dev --no-plugins"));
    let article = read("docs/marketing/launch-article.en.md");
    assert!(article.contains("composer require pekral/ai-olympus:dev-master --dev"));
    assert!(!article.contains("composer require pekral/ai-olympus --dev"));
}

#[test]
fn restored_audit_rule_describes_when_label_writes_are_linked() {
    let rule = read("rules/compound-engineering/orchestration.md");
    assert!(rule.contains("prints a `linked:` line for each issue that an earlier creation line names and that has at least one later label write"));
    assert!(rule.contains("or a wrapper line (`ai-team file-deferred-moderate`) whose target is the issue URL and whose result says `created`"));
}

#[test]
fn prose_skill_is_discoverable_from_the_installer_and_catalog() {
    let link = "[`unslop`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/unslop/SKILL.md)";
    for page in ["docs/skills.md", "docs/installation.md"] {
        assert!(read(page).contains(link), "{page}");
    }
    assert!(read("CHANGELOG.md").contains("the `unslop` skill"));
}

#[test]
fn restored_agents_have_rgba_portraits_and_thumbnails() {
    let assets = project_root().join("assets/agents");
    let manifest: serde_json::Value =
        serde_json::from_str(&read("assets/agents/manifest.json")).unwrap();
    let mut ids = stems("agents", "md");
    assert!(ids.contains("krang"));
    for key in ["stylesheet", "preview"] {
        assert!(assets.join(manifest[key].as_str().unwrap()).is_file());
    }
    for agent in manifest["agents"].as_array().unwrap() {
        let id = agent["id"].as_str().unwrap();
        assert!(ids.remove(id), "{id}");
        assert!(!agent["displayName"].as_str().unwrap().trim().is_empty());
        for (field, dimension) in [("portrait", 1254u32), ("thumbnail", 160)] {
            use std::io::Read;
            let mut header = [0u8; 26];
            let path = assets.join(agent[field].as_str().unwrap());
            fs::File::open(&path)
                .unwrap()
                .read_exact(&mut header)
                .unwrap();
            assert_eq!(&header[..16], b"\x89PNG\r\n\x1a\n\0\0\0\rIHDR", "{path:?}");
            assert_eq!(&header[16..20], dimension.to_be_bytes());
            assert_eq!(&header[20..24], dimension.to_be_bytes());
            assert_eq!(header[25], 6, "{path:?}");
        }
    }
    assert!(ids.is_empty(), "{ids:?}");
}

#[test]
fn distribution_keeps_agent_assets_and_excludes_banners_and_local_style() {
    let composer: serde_json::Value = serde_json::from_str(&read("composer.json")).unwrap();
    let attributes = read(".gitattributes");
    let excluded = composer["archive"]["exclude"].as_array().unwrap();
    for keep in ["assets", "assets/agents"] {
        assert!(
            !excluded
                .iter()
                .any(|entry| entry.as_str().unwrap().trim_matches('/') == keep)
        );
        for line in attributes.lines() {
            let mut fields = line.split_whitespace();
            if fields
                .next()
                .is_some_and(|path| path.trim_matches('/') == keep)
            {
                assert!(!fields.any(|f| f == "export-ignore"));
            }
        }
    }
    for path in [
        "/assets/social-preview.png",
        "/assets/logo.png",
        "/assets/logo.webp",
        "/assets/brands",
        "/.x-brand-writing",
    ] {
        assert!(excluded.iter().any(|entry| entry == path));
        assert!(
            attributes
                .lines()
                .any(|line| line == format!("{path} export-ignore"))
        );
    }
}

#[test]
fn catalog_counts_installed_skills_and_lists_infrastructure_guidance() {
    let root = project_root();
    let n = fs::read_dir(root.join("skills"))
        .unwrap()
        .filter(|dir| dir.as_ref().unwrap().path().join("SKILL.md").is_file())
        .count();
    let catalog = read("docs/skills.md");
    let infra = catalog
        .split_once("\n## Infrastructure & performance\n")
        .unwrap()
        .1
        .split_once("\n## Refactoring & code quality\n")
        .unwrap()
        .0;
    let rows = infra.lines().filter(|l| l.starts_with("| [`")).count();
    assert!(catalog.contains(&format!(
        "| [Infrastructure & performance](#infrastructure--performance) | {rows} |"
    )));
    assert!(catalog.contains("[`agent-voice`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/agent-voice/SKILL.md)"));
    assert!(read("CHANGELOG.md").contains("`agent-voice`"));
    let installation = read("docs/installation.md");
    assert!(installation.contains("| `voice` |"));
    assert!(installation.contains("An absent, non-string, or unknown value means `relaxed`."));
    assert!(read("docs/agents.md").contains("`@skills/agent-voice/SKILL.md` *A review loop that needs the reader waits for their decision*"));
    assert!(catalog.contains(&format!("All {n} skills this package ships")));
    let readme = read("README.md");
    assert!(readme.contains(&format!("{n} reusable skills")));
    assert!(readme.contains(&format!("loads all {n} skills")));
    assert!(read("docs/installation.md").contains(&format!("| {n} skills (`skills/*/SKILL.md`)")));
    assert!(catalog.contains("| [`merge-github-pr-fast`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/merge-github-pr-fast/SKILL.md) |"));
    assert!(read("CHANGELOG.md").contains(
        "the `merge-github-pr-fast` skill merges a hotfix pull request as fast as possible (#406)"
    ));
    for name in ["php-memory-leak-audit", "digitalocean"] {
        assert!(infra.contains(&format!("| [`{name}`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/{name}/SKILL.md) |")),"{name}");
    }
    assert!(read("CHANGELOG.md").contains("`digitalocean` skill"));
}

#[test]
fn the_host_documents_the_low_risk_path_without_enabling_it() {
    assert!(
        read("skills/code-review/references/oversized-review.md").contains("ai-team review-size")
    );
    assert!(read("skills/code-review/references/restriction-impact.md").contains("pilot cohort"));
    let instructions = read("docs/installation.md");
    assert!(instructions.contains("| `merge.low-risk-path` |"));
    assert!(instructions.contains("The low-risk merge path needs at least one."));
    assert!(!read("composer.json").contains("low-risk-path"));
    let config = read("skill-checker.yaml");
    let limit: usize = config
        .split_once("QUALITY_BODY_TOKENS: {max:")
        .unwrap()
        .1
        .trim_start()
        .split_once('}')
        .unwrap()
        .0
        .trim()
        .parse()
        .unwrap();
    let skill = read("skills/merge-github-pr/SKILL.md");
    let body = skill.splitn(3, "---").nth(2).unwrap();
    assert!(body.chars().count().div_ceil(4) < limit);
}

#[test]
fn issue_forms_keep_choices_and_private_reporting_routes() {
    for name in ["bug_report.yml", "feature_request.yml"] {
        let form = read(&format!(".github/ISSUE_TEMPLATE/{name}"));
        assert!(!form.contains("not a duplicate"));
        assert!(!form.contains("type: checkboxes"));
        assert!(form.contains("body:") && form.matches("- type: ").count() > 1);
        assert!(!form.trim_end().ends_with(':'));
        let lines: Vec<_> = form
            .lines()
            .map(str::trim)
            .filter(|s| !s.is_empty())
            .collect();
        let options = lines
            .windows(2)
            .filter(|pair| pair[0] == "options:" && pair[1].starts_with("- "))
            .count();
        assert_eq!(options, form.matches("options:").count(), "{name}");
    }
    let chooser = read(".github/ISSUE_TEMPLATE/config.yml");
    assert!(chooser.contains("name: Ask a question"));
    for route in ["discussions/categories/q-a", "security/advisories/new"] {
        assert!(chooser.contains(&format!("https://github.com/pekral/ai-olympus/{route}")));
    }
}

#[test]
fn social_preview_labels_and_images_match_portrait_files() {
    let files = stems("assets/agents", "png");
    let agents = stems("agents", "md");
    assert!(!agents.is_empty() && agents.is_subset(&files));
    let portraits: Vec<_> = files.into_iter().collect();
    let svg = read("assets/social-preview.svg");
    let mut labels = vec![];
    let mut images = vec![];
    for line in svg.lines() {
        if let Some((_, label)) = line.split_once("<text data-agent=\"") {
            let (id, rest) = label.split_once('"').unwrap();
            let text = rest
                .split_once('>')
                .unwrap()
                .1
                .split_once("</text>")
                .unwrap()
                .0;
            assert_eq!(id, text);
            labels.push(text);
        }
        if let Some((_, path)) = line.split_once("xlink:href=\"agents/") {
            images.push(path.split_once(".png\"").unwrap().0);
        }
    }
    labels.sort();
    images.sort();
    assert_eq!(labels, portraits);
    assert_eq!(images, portraits);
}

#[test]
fn social_preview_raster_is_bound_to_the_source_svg() {
    use sha2::{Digest, Sha256};
    let svg = read("assets/social-preview.svg").replace("\r\n", "\n");
    let png = fs::read(project_root().join("assets/social-preview.png")).unwrap();
    assert_eq!(
        format!("{:x}", Sha256::digest(svg)),
        "e0c6f9f1f9447fbbd2cb2e5d5d6d45157e6c973d9a0ee4b133363337445c41cd"
    );
    assert_eq!(
        format!("{:x}", Sha256::digest(&png)),
        "41f8ebbc07a9349b338eeb6671f0bdfbf1c93629d1297e207bd32b8a9571a046"
    );
    assert_eq!(&png[16..20], 1280u32.to_be_bytes());
    assert_eq!(&png[20..24], 640u32.to_be_bytes());
}

#[test]
fn demo_replay_matches_the_verified_asset_and_installation_guide() {
    use sha2::{Digest, Sha256};
    let gif = "assets/demo-run.gif";
    let svg = "assets/demo-run.svg";
    let digest = Sha256::digest(fs::read(project_root().join(gif)).unwrap());
    assert_eq!(
        format!("{digest:x}"),
        "a433a57bc37690c958a1b899839e6187897208b94dbdf37ea73a86d4be1db151"
    );
    let composer: serde_json::Value = serde_json::from_str(&read("composer.json")).unwrap();
    let excludes = composer["archive"]["exclude"].as_array().unwrap();
    let attrs = read(".gitattributes");
    for asset in [gif, svg] {
        assert!(excludes.contains(&serde_json::json!(format!("/{asset}"))));
        assert!(
            attrs
                .lines()
                .any(|line| line == format!("/{asset} export-ignore"))
        );
    }
    let readme = read("README.md");
    let (screen, rest) = readme.split_once("## Why AI Olympus").unwrap();
    assert!(rest.contains("## Documentation"));
    let (value, after) = screen.split_once(gif).unwrap();
    assert!(value.contains("reviewed and tested pull request"));
    for expected in [
        "https://github.com/pekral/ai-olympus/issues/911",
        "https://github.com/pekral/ai-olympus/pull/916#pullrequestreview-6336011298",
        "https://github.com/pekral/ai-olympus/pull/916)",
        "composer require pekral/ai-olympus:",
    ] {
        assert!(after.contains(expected), "{expected}");
    }
    let (_, instructions) = after
        .split_once("composer olympus -- install --force\n```")
        .unwrap();
    assert!(
        instructions
            .trim()
            .starts_with("This needs PHP 8.2 or newer")
    );
    assert!(!instructions.contains("```"));
    assert!(
        !instructions
            .lines()
            .any(|line| (2..=6).any(|n| line.starts_with(&format!("{} ", "#".repeat(n)))))
    );
}

#[test]
fn marketplace_exposes_one_assembled_plugin_without_runtime_overrides() {
    let load = |path| serde_json::from_str::<serde_json::Value>(&read(path)).unwrap();
    let market = load(".claude-plugin/marketplace.json");
    assert_eq!(market["name"], "ai-olympus");
    assert_eq!(market["owner"]["name"], "Petr Král");
    let entries = market["plugins"].as_array().unwrap();
    assert_eq!(entries.len(), 1);
    assert_eq!(entries[0]["name"], "ai-olympus");
    assert_eq!(entries[0]["source"], "./");
    let plugin = load(".claude-plugin/plugin.json");
    assert_eq!(plugin["name"], "ai-olympus");
    assert_eq!(plugin["license"], "MIT");
    assert_eq!(plugin["repository"], "https://github.com/pekral/ai-olympus");
    for key in [
        "skills",
        "agents",
        "commands",
        "hooks",
        "mcpServers",
        "version",
    ] {
        assert!(plugin.get(key).is_none(), "{key}");
    }
    for name in ["hooks", ".mcp.json"] {
        assert!(!project_root().join(name).try_exists().unwrap(), "{name}");
    }
}

#[test]
fn marketplace_installation_documents_composer_only_rules() {
    let guide = read("docs/installation.md");
    let section = guide
        .split_once("\n## Installing without Composer (plugin marketplace)\n")
        .unwrap()
        .1
        .split("\n## ")
        .next()
        .unwrap();
    for text in [
        "cargo run --locked --manifest-path scripts/components/Cargo.toml",
        "/plugin marketplace add .",
        "/plugin install ai-olympus@ai-olympus",
        "reads **neither `rules/` nor a `CLAUDE.md`**",
        "used to ship a `/ai-olympus:install-rules` command",
        "| Rules (`rules/**`) | ❌ Composer only |",
    ] {
        assert!(section.contains(text), "{text}");
    }
}

#[test]
fn casey_in_ci_and_the_database_report_guide() {
    assert!(read(".github/workflows/pr.yml").contains("for agent in krang donatello leonardo splinter bebop rocksteady baxter raphael michelangelo april casey shredder; do"));
    assert!(!read("docs/agents.md").contains("## MySQL report"));
}

#[test]
fn database_reading_rows_stay_out_of_the_agent_guide() {
    let guide = read("docs/agents.md");
    let reading = read("skills/mysql-problem-solver/references/explain-reading.md");
    let mut checked = 0;
    for row in reading.lines().filter(|line| line.starts_with("| `")) {
        let cell = row.split('|').nth(1).unwrap().trim();
        for line in guide.lines() {
            let line = line.trim().trim_start_matches('|');
            if let Some((first, rest)) = line.split_once('|') {
                assert!(
                    first.trim() != cell
                        || matches!(rest.trim(), "Reading |" | "Plain-language reading |"),
                    "{cell}"
                );
            }
        }
        checked += 1;
    }
    assert!(checked >= 52);
}

#[test]
fn database_guide_delegates_report_wording_to_the_skill() {
    let guide = read("docs/agents.md");
    for phrase in [
        "the plain database client |",
        "a table size the run read",
        "carries no `TL;DR`",
        "opens with the `TL;DR`",
        "opens with its `TL;DR`",
        "opens with a `TL;DR`",
    ] {
        assert!(!guide.contains(phrase), "{phrase}");
    }
    let lower = guide.to_lowercase();
    for article in ["a", "no"] {
        for verb in ["opens", "keeps", "carries"] {
            assert!(!lower.contains(&format!("report with {article} critical item {verb}")));
        }
    }
}

#[test]
fn both_client_guides_use_the_private_review_database() {
    for file in ["AGENTS.md", "CLAUDE.md"] {
        let guide = read(file);
        for term in [
            "per-user, git-ignored SQLite database",
            "composer olympus -- memory migrate",
            "docs/memory/PROJECT_MEMORY.md",
        ] {
            assert!(guide.contains(term), "{file}: {term}");
        }
    }
}

#[test]
fn feature_request_names_each_installed_agent_once() {
    let agents = stems("agents", "md");
    assert!(!agents.is_empty());
    let form = read(".github/ISSUE_TEMPLATE/feature_request.yml");
    let (_, list) = form.split_once("or subagent (").unwrap();
    let (list, _) = list.split_once(')').unwrap();
    let mut names: Vec<_> = list
        .split(',')
        .map(|s| s.trim().trim_matches('`'))
        .collect();
    names.sort_unstable();
    assert_eq!(names, agents.into_iter().collect::<Vec<_>>());
}

#[test]
fn agent_guide_delegates_comment_trust_to_the_tracker_rule() {
    assert!(
        read("docs/agents.md")
            .contains("*Analyze every comment before you act on a tracker assignment*")
    );
    assert!(
        !project_root()
            .join("skills/code-review-jira/scripts/load-issue.sh")
            .exists()
    );
    assert!(
        read("rules/compound-engineering/tracker.md")
            .contains("`authorAccountId` — `~/.local/bin/ai-team jira-load` output —")
    );
}
