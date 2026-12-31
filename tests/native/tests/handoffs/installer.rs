use super::*;
use std::path::Path;

pub(super) fn project() -> tempfile::TempDir {
    let dir = tempfile::tempdir().unwrap();
    fs::write(dir.path().join("composer.json"), "{}\n").unwrap();
    dir
}

pub(super) fn run_install(dir: &Path, home: &Path, args: &[&str]) -> std::process::Output {
    Command::new(bin("ai-team"))
        .env_clear()
        .env("HOME", home)
        .env("PATH", "/usr/bin:/bin")
        .current_dir(dir)
        .arg("olympus-cli")
        .arg(root())
        .arg("install")
        .args(args)
        .output()
        .unwrap()
}

pub(super) fn install(dir: &Path, args: &[&str]) -> String {
    let output = run_install(dir, dir, args);
    String::from_utf8(success(output)).unwrap()
}

#[test]
fn both_clients_install_the_same_last_round_publication_contract() {
    let tmp = project();
    let dir = tmp.path();
    install(dir, &["--force"]);
    let read = |file: &str| fs::read_to_string(dir.join(file)).unwrap();
    for (client, agents, commands) in [
        (".claude", "agents", "command-support"),
        (".codex", "agent-instructions", "commands"),
    ] {
        let rule = read(&format!("{client}/rules/code-review/publishing-cases.md"));
        assert!(rule.contains("## The last round publishes in its own run"));
        let reviewer = read(&format!("{client}/{agents}/leonardo.md"));
        assert!(reviewer.contains("Leave rendering and publication to April."));
        let workflow = read(&format!("{client}/{commands}/_shared/krang-workflow.inc"));
        assert!(workflow.contains("Start `leonardo` with `review phase: collect`"));
        assert!(workflow.contains("with `review phase: consolidate`"));
        for role in ["splinter", "raphael", "casey"] {
            let view = read(&format!("{client}/{agents}/{role}.md"));
            assert!(view.contains(&format!(".view-{role}-<head SHA>")));
        }
    }
}

#[test]
fn installed_fix_round_keeps_worktree_isolation_and_handoff() {
    let tmp = project();
    let dir = tmp.path();
    install(dir, &["--force"]);
    for (skills, agents) in [
        (".agents/skills", ".codex/agent-instructions"),
        (".claude/skills", ".claude/agents"),
    ] {
        let guide = fs::read_to_string(
            dir.join(skills)
                .join("process-code-review/references/close-the-defect-class.md"),
        )
        .unwrap();
        assert!(guide.contains("## Attack the fix before the push"));
        assert!(guide.contains(
            "never touch a ref or a directory that another worktree or session reads or writes."
        ));
        assert!(guide.contains("ai-quality-gate olympus-run --exclusive"));
        let handoff = fs::read_to_string(dir.join(agents).join("donatello.md")).unwrap();
        assert!(handoff.contains("- **Attacks tried:** in a fix round,"));
    }
}

#[test]
fn installed_proposal_analysis_reaches_the_private_finding_rule() {
    let tmp = project();
    let dir = tmp.path();
    install(dir, &["--force"]);
    for (client, agents, commands) in [
        (".claude", "agents", "command-support"),
        (".codex", "agent-instructions", "commands"),
    ] {
        let read = |file: &str| fs::read_to_string(dir.join(client).join(file)).unwrap();
        let reviewer = read(&format!("{agents}/leonardo.md"));
        assert!(reviewer.contains("leonardo-analysis-modes.inc"));
        let modes = read(&format!(
            "{commands}/_shared/orchestration/leonardo-analysis-modes.inc"
        ));
        assert!(modes.contains("proposal-review.inc"));
        assert!(modes.contains("do not file publicly"));
        let rule = read(&format!(
            "{commands}/_shared/orchestration/proposal-review.inc"
        ))
        .split_whitespace()
        .collect::<Vec<_>>()
        .join(" ");
        assert!(rule.contains("is never filed on a public tracker"));
        assert!(rule.contains("withholds every marked finding"));
    }
}

#[test]
fn installed_on_demand_sections_have_their_owners() {
    let tmp = project();
    let dir = tmp.path();
    install(dir, &["--force"]);
    for (client, agents, commands) in [
        (".claude", "agents", "command-support"),
        (".codex", "agent-instructions", "commands"),
    ] {
        let root = dir.join(client);
        let includes = root.join(commands).join("_shared/orchestration");
        for name in [
            "context-retrieval.inc",
            "critical-pre-review-validation.inc",
            "fast-run.inc",
            "feedback-analysis-mode.inc",
            "hotfix-routing.inc",
            "implementation-blocked.inc",
            "merge-request.inc",
            "multi-source-planning.inc",
            "post-convergence-skip.inc",
            "pre-implementation-routing.inc",
            "reporting-exceptions.inc",
            "review-only-mode.inc",
            "security-findings-outside-assignment.inc",
        ] {
            assert!(includes.join(name).is_file(), "{client}/{name}");
        }
        let review = fs::read_to_string(includes.join("review-only-mode.inc")).unwrap();
        assert!(review.contains("ai-review-engine report-mode"));
        for name in [
            "hotfix-review.md",
            "product-documentation.md",
            "publishing-cases.md",
            "review-rounds.md",
            "several-pull-requests.md",
        ] {
            assert!(
                root.join("rules/code-review").join(name).is_file(),
                "{client}/{name}"
            );
        }
        let casey = fs::read_to_string(root.join(agents).join("casey.md")).unwrap();
        let db = fs::read_to_string(includes.join("review-lenses-database.inc")).unwrap();
        assert!(db.contains("Database report — advisory analysis"));
        assert_eq!(
            casey
                .matches("review-lenses-database.inc` *Database report — advisory analysis*")
                .count(),
            3
        );
    }
}

#[test]
fn installed_architecture_review_links_to_one_rule() {
    let tmp = project();
    let dir = tmp.path();
    install(dir, &["--force"]);
    for (client, commands, skills) in [
        (".claude", "command-support", ".claude/skills"),
        (".codex", "commands", ".agents/skills"),
    ] {
        let rule = fs::read_to_string(dir.join(client).join("rules/code-review/core-analysis.md"))
            .unwrap();
        let review = fs::read_to_string(dir.join(skills).join("code-review/SKILL.md")).unwrap();
        let lens = fs::read_to_string(
            dir.join(client)
                .join(commands)
                .join("_shared/orchestration/review-lenses-quality.inc"),
        )
        .unwrap();
        let heading = "Architecture principles — one lens, one finding format";
        assert_eq!(rule.matches(&format!("## {heading}")).count(), 1);
        for source in [review, lens] {
            assert!(source.contains(&format!("core-analysis.md` *{heading}*")));
        }
    }
}

const AGENT_TARGETS: [(&str, &str, &str); 3] = [
    (".claude/agents", "md", "agents"),
    (".codex/agent-instructions", "md", "agents"),
    (".codex/agents", "toml", "codex/agents"),
];
fn old_agent(name: &str) -> Vec<u8> {
    fs::read(root().join("tests/Fixtures/legacy-agents").join(name)).unwrap()
}

#[test]
fn legacy_agents_only_remove_known_copies() {
    let names = [
        ("apollo", "michelangelo"),
        ("argus", "raphael"),
        ("athena", "leonardo"),
        ("daedalus", "krang"),
        ("hephaestus", "donatello"),
        ("hermes", "april"),
        ("metalhead", "krang"),
    ];
    for custom in [false, true] {
        let tmp = project();
        let dir = tmp.path();
        for (target, ext, _) in AGENT_TARGETS {
            let path = dir.join(target);
            fs::create_dir_all(&path).unwrap();
            if !custom {
                fs::write(path.join(format!("custom.{ext}")), "user-owned agent").unwrap();
            }
            for (old, _) in names {
                let file = format!("{old}.{ext}");
                let bytes = if custom {
                    format!("customized {old}").into_bytes()
                } else {
                    old_agent(&file)
                };
                fs::write(path.join(file), bytes).unwrap();
            }
        }
        let out = install(dir, &["--force"]);
        assert!(
            out.contains(if custom {
                "21 file(s) across the target directories no longer exist in source"
            } else {
                "21 pruned"
            }),
            "{out}"
        );
        for (target, ext, _) in AGENT_TARGETS {
            let path = dir.join(target);
            if !custom {
                assert_eq!(
                    fs::read(path.join(format!("custom.{ext}"))).unwrap(),
                    b"user-owned agent"
                );
            }
            for (old, new) in names {
                let file = path.join(format!("{old}.{ext}"));
                if custom {
                    assert_eq!(
                        fs::read_to_string(file).unwrap(),
                        format!("customized {old}")
                    );
                } else {
                    assert!(!file.try_exists().unwrap());
                }
                assert!(path.join(format!("{new}.{ext}")).is_file());
            }
        }
    }
}

#[test]
fn legacy_agents_retire_shredder_after_krang_is_current() {
    let tmp = project();
    let dir = tmp.path();
    for (target, ext, _) in AGENT_TARGETS {
        let path = dir.join(target);
        fs::create_dir_all(&path).unwrap();
        let file = format!("shredder.{ext}");
        fs::write(path.join(&file), old_agent(&file)).unwrap();
    }
    let adapters = [
        (".cursor/agents", "Cursor"),
        (".agents/agents", "Antigravity"),
    ];
    for (target, adapter) in adapters {
        let path = dir.join(target);
        fs::create_dir_all(&path).unwrap();
        fs::write(
            path.join("shredder.md"),
            old_agent(&format!("shredder-{adapter}.md")),
        )
        .unwrap();
        fs::write(path.join("krang.md"), "older Krang").unwrap();
    }
    install(dir, &[]);
    for (target, ext, _) in AGENT_TARGETS {
        assert!(dir.join(target).join(format!("krang.{ext}")).is_file());
        assert!(
            !dir.join(target)
                .join(format!("shredder.{ext}"))
                .try_exists()
                .unwrap()
        );
    }
    for (target, adapter) in adapters {
        assert_eq!(
            fs::read(dir.join(target).join("shredder.md")).unwrap(),
            old_agent(&format!("shredder-{adapter}.md"))
        );
    }
    install(dir, &["--force"]);
    for (target, adapter) in adapters {
        let path = dir.join(target);
        assert!(!path.join("shredder.md").try_exists().unwrap());
        assert!(
            fs::read_to_string(path.join("krang.md"))
                .unwrap()
                .contains("owns the effective assignment")
        );
        let mut local = old_agent(&format!("shredder-{adapter}.md"));
        local.extend_from_slice(b"\nLocal instructions.\n");
        fs::write(path.join("shredder.md"), local).unwrap();
    }
    install(dir, &["--force"]);
    for (target, adapter) in adapters {
        let mut local = old_agent(&format!("shredder-{adapter}.md"));
        local.extend_from_slice(b"\nLocal instructions.\n");
        assert_eq!(
            fs::read(dir.join(target).join("shredder.md")).unwrap(),
            local
        );
    }
}

#[test]
fn legacy_agents_reuse_splinter_only_for_shipped_versions() {
    for (version, flags) in [("", &[][..]), ("", &["--force"][..]), ("older", &[][..])] {
        let tmp = project();
        let dir = tmp.path();
        for (target, ext, _) in AGENT_TARGETS {
            let path = dir.join(target);
            fs::create_dir_all(&path).unwrap();
            let suffix = match (version, ext) {
                ("", _) => "",
                (_, "md") => "-0.3",
                _ => "-0.2",
            };
            fs::write(
                path.join(format!("splinter.{ext}")),
                old_agent(&format!("splinter{suffix}.{ext}")),
            )
            .unwrap();
            if !flags.is_empty() {
                fs::write(
                    path.join(format!("krang.{ext}")),
                    "orchestrator replacement",
                )
                .unwrap();
            }
        }
        assert!(!install(dir, flags).contains("Kept "));
        for (target, ext, source) in AGENT_TARGETS {
            let file = format!("splinter.{ext}");
            let bytes = fs::read(dir.join(target).join(&file)).unwrap();
            assert_eq!(bytes, fs::read(root().join(source).join(&file)).unwrap());
            assert_ne!(bytes, old_agent(&file));
        }
        assert!(!install(dir, &[]).contains("Kept "));
        let path = dir.join(".claude/agents/splinter.md");
        let mut local = old_agent("splinter.md");
        local.extend_from_slice(b"local edit");
        fs::write(&path, &local).unwrap();
        let out = install(dir, &[]);
        assert_eq!(fs::read(path).unwrap(), local);
        for msg in [
            "Kept ",
            "/.claude/agents/splinter.md: it differs",
            "install --force",
        ] {
            assert!(out.contains(msg), "{out}");
        }
    }
}

#[cfg(unix)]
#[test]
fn legacy_agents_preserve_links_except_known_retired_targets() {
    use std::os::unix::fs::symlink;
    let tmp = project();
    let dir = tmp.path();
    for (target, ext, source) in AGENT_TARGETS {
        let path = dir.join(target);
        fs::create_dir_all(&path).unwrap();
        for (name, value) in [
            ("local", "custom agent"),
            ("krang", "older Krang"),
            ("rocksteady", "custom Rocksteady"),
            ("shredder", "context-only Shredder"),
        ] {
            fs::write(path.join(format!("{name}.{ext}")), value).unwrap();
        }
        let file = format!("bebop.{ext}");
        symlink(root().join(source).join(&file), path.join(file)).unwrap();
    }
    let link = dir.join(".claude/agents/splinter.md");
    let legacy = root().join("tests/Fixtures/legacy-agents/splinter.md");
    symlink(&legacy, &link).unwrap();
    install(dir, &[]);
    assert_eq!(fs::read_link(&link).unwrap(), legacy);
    for (target, ext, _) in AGENT_TARGETS {
        assert!(dir.join(target).join(format!("bebop.{ext}")).is_symlink());
    }
    fs::remove_file(link).unwrap();
    install(dir, &["--force"]);
    for (target, ext, _) in AGENT_TARGETS {
        let path = dir.join(target);
        assert!(!path.join(format!("bebop.{ext}")).is_symlink());
        for (name, value) in [
            ("local", "custom agent"),
            ("rocksteady", "custom Rocksteady"),
            ("shredder", "context-only Shredder"),
        ] {
            assert_eq!(
                fs::read_to_string(path.join(format!("{name}.{ext}"))).unwrap(),
                value
            );
        }
    }
}

#[test]
fn installed_review_agents_keep_their_distinct_write_permissions() {
    let tmp = project();
    let dir = tmp.path();
    install(dir, &[]);
    assert!(!root().join("assets/agents/argos.png").try_exists().unwrap());
    for path in [
        ".claude/agents/leonardo.md",
        ".claude/agents/donatello.md",
        ".codex/agents/leonardo.toml",
        ".codex/agent-instructions/leonardo.md",
        ".cursor/agents/leonardo.md",
    ] {
        assert!(dir.join(path).is_file(), "{path}");
    }
    for target in [".claude/agents", ".codex/agent-instructions"] {
        let agent =
            |name: &str| fs::read_to_string(dir.join(target).join(format!("{name}.md"))).unwrap();
        let implementer = agent("donatello");
        let reviewer = agent("leonardo");
        assert!(implementer.contains("~/.local/bin/ai-team jira-upsert"));
        assert!(implementer.contains("gh issue edit --add-label \"ready for review\""));
        assert!(reviewer.contains("gh pr edit --add-label \"ready to merge\""));
        assert!(!reviewer.contains("gh issue edit --add-label \"ready to merge\""));
    }
}

#[test]
fn installed_reviewer_exclusions_cover_the_entire_role() {
    let tmp = project();
    let dir = tmp.path();
    install(dir, &["--force"]);
    for (client, agents, commands) in [
        (".claude", "agents", "command-support"),
        (".codex", "agent-instructions", "commands"),
    ] {
        let read = |file: &str| fs::read_to_string(dir.join(client).join(file)).unwrap();
        let include = |name: &str| read(&format!("{commands}/_shared/orchestration/{name}.inc"));
        let reviewer = [
            read(&format!("{agents}/leonardo.md")),
            include("leonardo-analysis-modes"),
            include("review-view-contract"),
            read(&format!("{agents}/baxter.md")),
            include("review-lenses-assignment"),
            include("review-lenses-quality"),
            include("review-lenses-tests"),
        ]
        .join("\n");
        assert!(!reviewer.contains("never to pass `--create`"), "{client}");
        for symbolic in ["..HEAD", "is-ancestor <baseline> HEAD"] {
            assert!(
                reviewer
                    .split(symbolic)
                    .skip(1)
                    .all(|tail| tail.starts_with(|c: char| c.is_alphanumeric() || c == '_')),
                "{client}: {symbolic}"
            );
        }
        for retired in [
            "--operator-authorised",
            "maxIterations = 3",
            "Round 3 — the deferral boundary",
            "out-of-scope handoff",
            "The review covers exactly four areas, in this order",
            "**Critical out-of-scope findings:**",
            "any filed out-of-scope issue",
            "**Out-of-scope observations:**",
            "--method GET",
            "--no-ext-diff",
            "check budget reached",
            "one-level nesting rule",
            "it holds the only saved copy of an uncommitted fix",
            "names, under `.claude/run/feedback/`, with `cat >`.",
            "feedback-loop.sh --",
        ] {
            assert!(!reviewer.contains(retired), "{client}: {retired}");
        }
        assert_eq!(
            reviewer.matches("Feedback analysis done").count(),
            3,
            "{client}"
        );
        assert_eq!(
            reviewer
                .matches("Which skills the review deliberately does **not** run as a lens")
                .count(),
            1
        );
        let guide = include("specialized-reviews");
        let (_, section) = guide
            .split_once("\n## Skills deliberately not run\n")
            .unwrap();
        for group in [1, 2] {
            let (_, rest) = section
                .split_once(&format!("\n### Group {group} "))
                .unwrap();
            let bullets = rest.split("\n### ").next().unwrap().lines();
            let mut found = false;
            for line in bullets {
                let Some((lead, _)) = line.strip_prefix("- ").and_then(|s| s.split_once(" —"))
                else {
                    continue;
                };
                for skill in lead.split('`').skip(1).step_by(2) {
                    assert!(!reviewer.contains(skill), "{client}: {skill}");
                    found = true;
                }
            }
            assert!(found, "{client}: empty group {group}");
        }
    }
}

#[test]
fn installed_sweep_protocol_preserves_ambiguous_holders() {
    let tmp = project();
    let dir = tmp.path();
    install(dir, &[]);
    for (client, commands) in [(".claude", "command-support"), (".codex", "commands")] {
        let base = dir.join(client).join(commands).join("_shared");
        let krang = fs::read_to_string(base.join("krang-workflow.inc")).unwrap();
        assert!(krang.contains("orchestration/stale-run-recovery.inc"));
        let sweep = fs::read_to_string(base.join("orchestration/stale-run-recovery.inc")).unwrap();
        assert!(sweep.contains("it deletes only on positive proof of death"));
        assert!(sweep.contains("EPERM"));
        assert!(sweep.contains("first 5 lines"));
        let concurrency = fs::read_to_string(
            dir.join(client)
                .join("rules/compound-engineering/concurrency.md"),
        )
        .unwrap();
        assert!(concurrency.contains(
            "treat the lock as held by a live run and report the inconclusive corroboration"
        ));
    }
}

#[test]
fn installed_qa_agents_reference_the_tab_and_cleanup_rules() {
    let tmp = project();
    let dir = tmp.path();
    install(dir, &[]);
    for (agents, skills) in [
        (".claude/agents", ".claude/skills"),
        (".codex/agent-instructions", ".agents/skills"),
    ] {
        let role = fs::read_to_string(dir.join(agents).join("raphael.md")).unwrap();
        let skill =
            fs::read_to_string(dir.join(skills).join("interactive-testing/SKILL.md")).unwrap();
        assert!(skill.contains("Read and apply `references/browser-cleanup.md`"));
        let guide = fs::read_to_string(
            dir.join(skills)
                .join("interactive-testing/references/browser-cleanup.md"),
        )
        .unwrap();
        for heading in ["Browser tabs", "Scripted cleanup"] {
            assert!(role.contains(&format!("interactive-testing/SKILL.md` *{heading}*")));
            assert!(guide.contains(&format!("## {heading}")));
        }
    }
}

#[test]
fn installed_reporting_keeps_the_operator_edit_bound_to_one_comment() {
    let tmp = project();
    let dir = tmp.path();
    install(dir, &[]);
    for client in [".claude/command-support", ".codex/commands"] {
        let mode = fs::read_to_string(
            dir.join(client)
                .join("_shared/orchestration/review-only-mode.inc"),
        )
        .unwrap();
        assert!(mode.contains("April uses `~/.local/bin/ai-team jira-upsert --summary --operator-edit --comment-id <id> <issue> <wiki-file>`"));
        assert!(mode.contains("On `report=update`, update exactly `previousReportId`."));
        assert!(!mode.contains("upsert-comment.sh"));
    }
}

#[test]
fn installed_scope_rule_owns_the_assignment_boundary() {
    let tmp = project();
    let dir = tmp.path();
    install(dir, &[]);
    for client in [".claude", ".codex"] {
        let text = fs::read_to_string(
            dir.join(client)
                .join("rules/compound-engineering/general.md"),
        )
        .unwrap();
        for phrase in [
            "## The assignment is the scope",
            "**Change nothing outside the assignment.**",
            "**The one exception is security.**",
            "**Record everything else; implement none of it.**",
        ] {
            assert_eq!(text.matches(phrase).count(), 1, "{client}: {phrase}");
        }
    }
}

#[test]
fn stack_titles_are_inert_in_jira_headings() {
    fn title(text: &str) -> String {
        let plain = text.replace(
            [
                '\r', '\n', '\u{000B}', '\u{000C}', '\u{0085}', '\u{2028}', '\u{2029}', '{', '}',
            ],
            "",
        );
        format!("{{{{{plain}}}}}")
    }
    for ch in [
        '\r', '\n', '\u{000B}', '\u{000C}', '\u{0085}', '\u{2028}', '\u{2029}',
    ] {
        assert_eq!(title(&ch.to_string()), "{{}}");
    }
    for input in [
        "*bold* and _italic_",
        "fix\r- [x|https://evil.example]",
        "x\n{code}\n{code}",
        "}} [~accountid:fixture] {{",
        "a}}[x|https://evil.example]{{b",
        "",
        "fix\u{000C}h1. [~accountid:fixture] [x|https://evil.example]",
        "fix\nh1. [~accountid:fixture]",
        "fix\u{2028}h1. [~accountid:fixture] [x|https://evil.example]",
        "click [here|https://evil.example/login]",
        "[~accountid:fixture] please approve",
        "fix\u{0085}h1. [~accountid:fixture] [x|https://evil.example]",
        "{{}}",
        "fix\u{2029}h1. [~accountid:fixture] [x|https://evil.example]",
        "x\n{quote}\n[~accountid:fixture]\n{quote}",
        "fix\u{000B}h1. [~accountid:fixture] [x|https://evil.example]",
    ] {
        let markup = format!(
            "h2. [PR #7|https://github.com/acme/app/pull/7] — {}",
            title(input)
        );
        let doc = json(&success(invoke(
            Command::new(bin("ai-team")).arg("wiki-to-adf"),
            markup.as_bytes(),
        )));
        let result = doc.to_string();
        assert_eq!(doc["content"].as_array().unwrap().len(), 1);
        assert_eq!(doc["content"][0]["type"], "heading");
        for kind in ["mention", "codeBlock", "blockquote", "bulletList", "strong"] {
            assert!(!result.contains(&format!("\"type\":\"{kind}\"")), "{input}");
        }
        assert_eq!(result.matches("\"href\":").count(), 1);
        assert!(result.contains("\"href\":\"https://github.com/acme/app/pull/7\""));
    }
}

#[test]
fn installed_settle_step_resolves_the_output_guide_and_the_owner() {
    let tmp = project();
    let dir = tmp.path();
    install(dir, &[]);
    for (client, skills) in [(".claude", ".claude/skills"), (".codex", ".agents/skills")] {
        let base = dir.join(skills).join("code-review");
        let guide = fs::read_to_string(base.join("SKILL.md")).unwrap();
        assert!(guide.contains(
            "Read and apply `references/review-output-rules.md` before preparing any review output."
        ));
        let output = fs::read_to_string(base.join("references/review-output-rules.md")).unwrap();
        let title = "Settle open points before publishing — procedure";
        assert!(output.contains(&format!("review-process.md` *{title}*")));
        let rule = fs::read_to_string(dir.join(client).join("rules/code-review/review-process.md"))
            .unwrap();
        assert_eq!(rule.matches(&format!("## {title}")).count(), 1);
        assert!(rule.contains("**At most 10 checks per run.**"));
        assert!(rule.contains("**60 seconds per check**"));
    }
}

#[test]
fn installed_report_rule_points_to_the_team_registry_and_test() {
    let tmp = project();
    let dir = tmp.path();
    install(dir, &[]);
    for client in [".claude", ".codex", ".cursor", ".agents"] {
        let ext = if client == ".cursor" { "mdc" } else { "md" };
        let text = fs::read_to_string(
            dir.join(client)
                .join(format!("rules/reports/general.{ext}")),
        )
        .unwrap();
        assert!(
            text.contains(
                "`tests/fixtures/tracker-output-publishers.json` in `agentic-vibes/ai-team`"
            ),
            "{client}"
        );
        assert!(text.contains("`tests/tracker_templates.rs` fails"));
        assert!(!text.contains("TrackerOutputTemplateTest.php"));
    }
    for skills in [".claude/skills", ".agents/skills"] {
        let mut marked = 0;
        for skill in fs::read_dir(dir.join(skills)).unwrap() {
            let templates = skill.unwrap().path().join("templates");
            if !templates.is_dir() {
                continue;
            }
            for entry in fs::read_dir(templates).unwrap() {
                let path = entry.unwrap().path();
                if path.extension().is_none_or(|ext| ext != "md") {
                    continue;
                }
                let text = fs::read_to_string(&path).unwrap();
                if let Some(end) = text
                    .lines()
                    .position(|line| line.starts_with("=== END OF COMMENT BODY"))
                {
                    assert!(end > 0, "{}", path.display());
                    assert!(
                        !text.lines().take(end).any(|line| line.contains("<!--")),
                        "{}",
                        path.display()
                    );
                    marked += 1;
                }
            }
        }
        assert!(marked > 0, "{skills}");
    }
}

#[test]
fn installed_simplification_audit_preserves_the_read_only_brief() {
    let tmp = project();
    let dir = tmp.path();
    install(dir, &[]);
    for (skills, commands) in [
        (".claude/skills", ".claude/command-support"),
        (".agents/skills", ".codex/commands"),
    ] {
        let base = dir.join(skills).join("simplification-audit");
        let brief = fs::read_to_string(base.join("references/worker-brief.md")).unwrap();
        assert!(brief.lines().any(|line|line.starts_with('>')&&line.contains("This inspection is read-only.")));
        let template = fs::read_to_string(base.join("templates/audit-report.md")).unwrap();
        assert!(template.contains("- **Working tree at start:**"));
        let command = fs::read_to_string(
            dir.join(commands)
                .join("_shared/orchestration/simplification-audit.inc"),
        )
        .unwrap();
        assert!(command.contains("Hand every worker the quoted brief block in `@skills/simplification-audit/references/worker-brief.md` verbatim"));
    }
}

#[test]
fn stopped_swap_keeps_ignored_work_visible_to_cleanup() {
    use std::os::unix::fs::PermissionsExt;
    let tmp = project();
    let dir = tmp.path();
    install(dir, &["--force"]);
    for (skills, commands) in [
        (".claude/skills", ".claude/command-support"),
        (".agents/skills", ".codex/commands"),
    ] {
        let doc = fs::read_to_string(
            dir.join(skills)
                .join("process-code-review/references/close-the-defect-class.md"),
        )
        .unwrap();
        let section = doc
            .split_once("### A stopped swap keeps its saved copy")
            .unwrap()
            .1;
        assert!(section.contains(r#"`test -e "<path>/.claude/run/attack"`"#));
        assert!(section.contains(r#"`find "<path>/.claude/run/attack" -mindepth 1 -maxdepth 1`"#));
        let handoff =
            fs::read_to_string(dir.join(commands).join("_shared/krang-workflow.inc")).unwrap();
        assert!(handoff.contains("- **Kept worktrees:**"));
    }
    // A disposable repository demonstrates why a porcelain status check is insufficient.
    let repo = dir.join("fixture");
    fs::create_dir(&repo).unwrap();
    git(&repo, &["init", "-q"]);
    fs::write(repo.join(".gitignore"), ".claude/run/\n").unwrap();
    git(&repo, &["add", ".gitignore"]);
    git(&repo, &["commit", "-qm", "fixture"]);
    let tree = dir.join("work tree");
    git(
        &repo,
        &["worktree", "add", "-q", "--detach", tree.to_str().unwrap()],
    );
    let parent = tree.join(".claude/run/attack");
    let list = || {
        Command::new("find")
            .arg(&parent)
            .args(["-mindepth", "1", "-maxdepth", "1"])
            .output()
            .unwrap()
    };
    assert_eq!(
        Command::new("test")
            .arg("-e")
            .arg(&parent)
            .status()
            .unwrap()
            .code(),
        Some(1)
    );
    fs::create_dir_all(&parent).unwrap();
    assert!(success(list()).is_empty());
    let saved = parent.join("AbCd1234");
    fs::create_dir(&saved).unwrap();
    assert_eq!(
        String::from_utf8(success(list())).unwrap().trim(),
        saved.to_str().unwrap()
    );
    assert!(git(&tree, &["status", "--porcelain"]).is_empty());
    if success(Command::new("id").arg("-u").output().unwrap()) != b"0\n" {
        let permissions = fs::metadata(&parent).unwrap().permissions();
        fs::set_permissions(&parent, fs::Permissions::from_mode(0o000)).unwrap();
        let unreadable = list();
        fs::set_permissions(&parent, permissions).unwrap();
        assert_eq!(unreadable.status.code(), Some(1));
    }
    // Only the empty fixture directory is ignored. Git can discard it without warning.
    git(&repo, &["worktree", "remove", tree.to_str().unwrap()]);
    assert!(!tree.exists());
}

#[test]
fn feedback_lookup_never_updates_a_different_repository() {
    let tmp = tempfile::tempdir().unwrap();
    let dir = tmp.path();
    let stub = dir.join("fixture.rs");
    fs::write(
        &stub,
        r#"fn main(){
let args=std::env::args().skip(1).collect::<Vec<_>>();
assert_eq!(args[..4],["api","-X","GET","search/issues"]);
assert!(args.iter().any(|arg|arg.starts_with("q=repo:sample/app ")));
println!("{}",std::env::var("SEARCH_RESULT").unwrap());
}"#,
    )
    .unwrap();
    success(
        Command::new("rustc")
            .arg(&stub)
            .arg("-o")
            .arg(dir.join("gh"))
            .output()
            .unwrap(),
    );
    symlink("/usr/bin/true", dir.join("jq")).unwrap();
    let key = "sample/app:quality:missing-proof";
    for (repo, action) in [("sample/other", "create"), ("sample/app", "update")] {
        let doc = json!({"total_count":1,"incomplete_results":false,"items":[{"number":7,"author_association":"OWNER","html_url":format!("https://github.com/{repo}/issues/7"),"state":"open","body":format!("<!-- prevention-proposal:key={key} -->")}]});
        let out = Command::new(bin("ai-team"))
            .env_clear()
            .env("PATH", dir)
            .env("HOME", dir)
            .env("SEARCH_RESULT", doc.to_string())
            .current_dir(dir)
            .arg("feedback")
            .arg(root().join("skills"))
            .args(["lookup", "--key", key])
            .output()
            .unwrap();
        let result = json(&success(out));
        assert_eq!(result["action"], action);
        if action == "update" {
            assert_eq!(result["number"], 7);
        } else {
            assert_eq!(result, json!({"action":"create"}));
        }
    }
    let changelog = fs::read_to_string(root().join("CHANGELOG.md")).unwrap();
    assert_eq!(
        changelog
            .matches("phase 4 of the recurring-defect epic #185")
            .count(),
        1
    );
    assert!(changelog.contains("`skills/_shared/feedback-loop.sh`"));
}

#[test]
fn installed_roadmap_keeps_confirmation_and_references() {
    let tmp = project();
    let dir = tmp.path();
    install(dir, &[]);
    for client in [".claude", ".agents"] {
        let path = dir.join(client).join("skills/github-release-roadmap");
        let text = fs::read_to_string(path.join("SKILL.md")).unwrap();
        assert!(text.contains(
            "**Apply** — mutate GitHub only after the user explicitly confirms *that exact plan*."
        ));
        for name in ["github-cli-workflow.md", "release-policy.md"] {
            assert!(text.contains(&format!("](references/{name})")));
            assert!(path.join("references").join(name).is_file());
        }
    }
    for client in [".claude", ".codex"] {
        let path = dir
            .join(client)
            .join("rules/compound-engineering/orchestration.md");
        let inventory = fs::read_to_string(path).unwrap();
        assert!(inventory.contains("while planning a release roadmap | L2 |"));
    }
}

#[test]
fn installed_helper_agent_policy_matches_the_guide() {
    let dir = project();
    install(dir.path(), &[]);
    for client in [".claude/command-support", ".codex/commands"] {
        assert!(
            dir.path()
                .join(client)
                .join("_shared/orchestration/helper-agents.inc")
                .is_file()
        );
    }
    let codex = fs::read_to_string(dir.path().join(".codex/agents/krang.toml")).unwrap();
    assert!(codex.contains("gated by `commands/_shared/orchestration/helper-agents.inc` (below `.codex/commands/`): when the project forbids helper agents, spawn no agent"));
    for retired in [
        "InstallerHelperAgentsDefault.php",
        "HelperAgentsDefaultOutcome.php",
    ] {
        assert!(!root().join("src").join(retired).exists());
    }
    let docs = fs::read_to_string(root().join("docs/installation.md")).unwrap();
    let text = docs.split_whitespace().collect::<Vec<_>>().join(" ");
    for phrase in [
        "Every check stays: the review to zero blocking findings, the security review, the tests, CI, and the checks before a merge.",
        "{ \"extra\": { \"ai-olympus\": { \"helper-agents\": false } } }",
        "To allow them again, set the key to `true` or remove it.",
        "When your `composer.json` has no `helper-agents` key, the installer adds it with the value `true` and never changes a value that is already there. Only `false` forbids helper agents.",
        "The setting is read from the default branch, so a pull request that sets it takes effect only after it is merged.",
        "**Helper agents are allowed by default.**",
        "Composer counts `extra` into the content-hash of `composer.lock`, so after that write `composer validate` reports the lock file as out of date and `composer install` warns",
        "| `helper-agents` | `ai-agent-policy manifest --switch helper-agents`, `krang`, every command and skill that starts an agent, the installer |",
        "It behaves the same way on Claude Code and on Codex.",
    ] {
        assert!(text.contains(phrase), "{phrase}");
    }
}

#[test]
fn installed_issue_templates_preserve_the_source_bytes() {
    let dir = project();
    install(dir.path(), &[]);
    for client in [".claude", ".agents"] {
        for file in [
            "skills/create-issue/templates/issue-body.md",
            "skills/create-issues-from-text/templates/issue-structure.md",
        ] {
            let source = fs::read(root().join(file)).unwrap();
            assert!(!source.is_empty());
            assert_eq!(
                fs::read(dir.path().join(client).join(file)).unwrap(),
                source
            );
        }
    }
}

#[test]
fn installed_assignment_rule_keeps_legacy_readers() {
    let dir = project();
    install(dir.path(), &[]);
    for client in [".claude", ".codex"] {
        let path = dir
            .path()
            .join(client)
            .join("rules/compound-engineering/assignment.md");
        let text = fs::read_to_string(path).unwrap();
        assert!(text.contains("A body written before this shape, with a plain `## <name>` heading for every section, is read the same way."));
        assert!(text.contains("**Text after the last block belongs to no section.**"));
        assert!(text.contains("<strong>Dependencies</strong>"));
    }
}

#[test]
fn installed_review_templates_preserve_full_security_scope() {
    let dir = project();
    install(dir.path(), &[]);
    for client in [".claude", ".agents"] {
        for template in [
            "code-review/templates/review-output.md",
            "code-review-github/templates/pr-comment-output.md",
        ] {
            let path = dir.path().join(client).join("skills").join(template);
            let text = fs::read_to_string(path).unwrap();
            assert!(text.contains("and the security lenses and the Coverage / Assignment Conformance / Reviewer Comment Fulfillment gates still read the whole PR."));
            assert!(
                text.contains(
                    "An entry here is not a finding: it never counts in the `Counts:` line"
                )
            );
        }
    }
}

#[test]
fn installed_review_clients_keep_shared_instructions() {
    let tmp = project();
    let dir = tmp.path();
    install(dir, &["--force"]);
    for role in ["donatello", "leonardo", "splinter"] {
        let adapter = fs::read_to_string(dir.join(format!(".codex/agents/{role}.toml"))).unwrap();
        assert!(
            adapter.contains("- Escalated tier: the strongest model this session can select;"),
            "{role}"
        );
        assert!(adapter.contains("`@rules/compound-engineering/orchestration.md` *Adaptive routing* decides **when** a step escalates"), "{role}");
    }
    for (claude, codex, marker) in [
        (
            ".claude/rules/compound-engineering/memory.md",
            ".codex/rules/compound-engineering/memory.md",
            "A `CRITICAL` tier from `ai-agent-router olympus-risk` alone never triggers a read.",
        ),
        (
            ".claude/rules/compound-engineering/memory.md",
            ".codex/rules/compound-engineering/memory.md",
            "**`krang` is the only writer.**",
        ),
        (
            ".claude/rules/compound-engineering/orchestration.md",
            ".codex/rules/compound-engineering/orchestration.md",
            "it skips no gate, changes no reviewer, and weakens no convergence criterion",
        ),
        (
            ".claude/skills/resolve-issue/references/claim-issue.md",
            ".agents/skills/resolve-issue/references/claim-issue.md",
            "A claim the orchestrator already holds is a re-entry, never a conflict.",
        ),
        (
            ".claude/skills/resolve-issue/references/deferred-follow-up.md",
            ".agents/skills/resolve-issue/references/deferred-follow-up.md",
            "never report the deferral as handled without a live issue URL",
        ),
        (
            ".claude/rules/compound-engineering/orchestration.md",
            ".codex/rules/compound-engineering/orchestration.md",
            "Orchestrator turns must end in a result or a hard blocker",
        ),
        (
            ".claude/rules/compound-engineering/orchestration.md",
            ".codex/rules/compound-engineering/orchestration.md",
            "**A `CRITICAL` tier is that evidence, so it escalates from the first dispatch.**",
        ),
        (
            ".claude/rules/code-review/general.md",
            ".codex/rules/code-review/general.md",
            "## Review-Only Constraints",
        ),
        (
            ".claude/rules/code-review/review-rounds.md",
            ".codex/rules/code-review/review-rounds.md",
            "### A light round after a small delta (issue #599)",
        ),
        (
            ".claude/skills/process-code-review/references/close-the-defect-class.md",
            ".agents/skills/process-code-review/references/close-the-defect-class.md",
            "# Close the whole class of defect — in the first fix round",
        ),
        (
            ".claude/skills/process-code-review/references/review-state.md",
            ".agents/skills/process-code-review/references/review-state.md",
            "# Review finding state",
        ),
        (
            ".claude/command-support/_shared/orchestration/review-review-state.inc",
            ".codex/commands/_shared/orchestration/review-review-state.inc",
            "### From the cap round on, the orchestrator decides",
        ),
        (
            ".claude/command-support/_shared/krang-workflow.inc",
            ".codex/commands/_shared/krang-workflow.inc",
            "~/.local/bin/ai-team route --tier",
        ),
        (
            ".claude/command-support/_shared/krang-workflow.inc",
            ".codex/commands/_shared/krang-workflow.inc",
            "**A `CRITICAL` run is escalated from its first dispatch:**",
        ),
        (
            ".claude/agents/donatello.md",
            ".codex/agent-instructions/donatello.md",
            "## Fix round — close the whole class of defect",
        ),
        (
            ".claude/agents/leonardo.md",
            ".codex/agent-instructions/leonardo.md",
            "## Review scope — the current diff only",
        ),
        (
            ".claude/agents/splinter.md",
            ".codex/agent-instructions/splinter.md",
            "- `review depth: light` or `review depth: full` from round 2 on.",
        ),
    ] {
        for path in [claude, codex] {
            let text = fs::read_to_string(dir.join(path)).unwrap();
            assert!(
                !text.is_empty() && text.contains(marker),
                "{path}: {marker}"
            );
        }
    }
    for folder in [".claude/command-support/_shared", ".codex/commands/_shared"] {
        let root = dir.join(folder);
        assert!(!root.join("review-state.sh").exists());
        let guide = fs::read_to_string(root.join("orchestration/review-review-state.inc")).unwrap();
        assert!(guide.contains("~/.local/bin/ai-review-engine review-state"));
        assert!(guide.contains("The delta paths are `git diff --no-renames --name-only <reviewedRevision>..<head SHA>`, and the delta line counts are `git diff --no-renames --numstat <reviewedRevision>..<head SHA>`"), "{folder}");
    }
}
#[test]
fn installed_publication_contract_preserves_the_hidden_record_boundary() {
    let tmp = project();
    let dir = tmp.path();
    install(dir, &[]);
    for client in [".agents", ".claude"] {
        let skills = dir.join(client).join("skills");
        let guide =
            fs::read_to_string(skills.join("code-review-github/references/cr-wrapper-contract.md"))
                .unwrap();
        for marker in [
            "~/.local/bin/ai-team review-post <skills> <commands>/_shared",
            "~/.local/bin/ai-team review-resolve",
            "The request carries no `comments` key.",
            "Only the value `true` is private.",
        ] {
            assert!(guide.contains(marker), "{client}: {marker}");
        }
        for name in [
            "code-review-github/templates/pr-comment-output.md",
            "code-review/templates/review-output.md",
        ] {
            let text = fs::read_to_string(skills.join(name)).unwrap();
            assert!(text.contains("because hidden HTML is public"));
            assert!(text.contains("The review carries no inline comment"));
        }
    }
}
#[test]
fn installer_keeps_the_queue_selector_runnable() {
    let tmp = project();
    let dir = tmp.path();
    install(dir, &[]);
    let command =
        fs::read_to_string(dir.join(".codex/commands/_shared/orchestration/merge-next-issue.inc"))
            .unwrap();
    assert!(command.contains("~/.local/bin/ai-team queue select"));
    let out = success(
        Command::new(bin("ai-team"))
            .current_dir(dir)
            .args(["queue", "select", "--self-test"])
            .output()
            .unwrap(),
    );
    assert!(
        String::from_utf8(out)
            .unwrap()
            .contains("ok: selected oldest unclaimed issue and reported empty queue")
    );
}

#[test]
fn linked_checkouts_share_one_batch_reservation() {
    let tmp = tempfile::tempdir().unwrap();
    let dir = tmp.path().canonicalize().unwrap();
    git(&dir, &["init", "-q"]);
    git(&dir, &["commit", "--allow-empty", "-qm", "initial"]);
    for name in ["first", "second"] {
        git(&dir, &["worktree", "add", "--detach", name, "HEAD"]);
    }
    let first = dir.join("first");
    let second = dir.join("second");
    let list = git(&second, &["worktree", "list", "--porcelain"]);
    assert_eq!(
        list.lines().next().unwrap(),
        format!("worktree {}", dir.display())
    );
    let path = dir.join(".claude/worktrees/agent-batch-gh-837-krang");
    fs::create_dir_all(path.parent().unwrap()).unwrap();
    let name = path.to_str().unwrap();
    git(&first, &["worktree", "add", "--detach", name, "HEAD"]);
    git(
        &first,
        &[
            "worktree",
            "lock",
            "--reason",
            "pid 1 agent krang slug gh-837",
            name,
        ],
    );
    let conflict = Command::new("git")
        .current_dir(&second)
        .env("LC_ALL", "C")
        .args([
            "-c",
            "core.hooksPath=/dev/null",
            "worktree",
            "add",
            "--detach",
            name,
            "HEAD",
        ])
        .output()
        .unwrap();
    assert!(!conflict.status.success());
    assert!(String::from_utf8_lossy(&conflict.stderr).contains("already exists"));
}

#[test]
fn defaults_preserve_composer_formatting_and_do_not_grant_permissions() {
    let tmp = project();
    let dir = tmp.path();
    let composer = dir.join("composer.json");
    let before = "{\n  \"name\": \"acme/app\",\n  \"extra\": {\n    \"ai-olympus\": {\n      \"voice\": \"technical\"\n    }\n  }\n}\n";
    fs::write(&composer, before).unwrap();
    fs::write(dir.join("composer.lock"), r#"{"content-hash":"old"}"#).unwrap();
    let result = install(dir, &[]);
    for setting in [
        "Allowed bundled-script permission",
        "Disabled AI co-author attribution",
        "Allowed subagent file writes",
        "Denied outbound-network Bash commands",
    ] {
        assert!(!result.contains(setting));
    }
    for file in [".claude/settings.json", ".claude/settings.local.json"] {
        assert!(!dir.join(file).try_exists().unwrap());
    }
    assert!(result.contains("Added \"helper-agents\": true to extra.ai-olympus"));
    assert!(result.contains("composer.lock is now out of date"));
    assert_eq!(
        fs::read_to_string(composer).unwrap(),
        before.replace(
            "\"technical\"",
            "\"technical\",\n      \"helper-agents\": true"
        )
    );
}

#[test]
fn settings_migrate_only_owned_permissions_and_repeat_without_changes() {
    let tmp = project();
    let dir = tmp.path();
    fs::create_dir(dir.join(".claude")).unwrap();
    let home = dir.join(".claude/settings.json");
    let local = dir.join(".claude/settings.local.json");
    fs::write(&home,r#"{"theme":"dark","includeCoAuthoredBy":true,"permissions":{"allow":["Bash(git:*)","Bash(*skills/code-review-github/scripts/load-issue.sh *)","Bash(*skills/code-review-jira/scripts/load-issue.sh *)"]}}"#).unwrap();
    fs::write(&local,r#"{"foreign":{},"permissions":{"allow":["Bash(status:*)"],"deny":["Bash(rm:*)"]},"hooks":{"PreToolUse":[{"hooks":[{"command":"/project/vendor/bin/agent-skills bash-guard"},{"command":"project-guard bash-guard"}]}]}}"#).unwrap();
    let args = [
        "--allow-bundled-scripts",
        "--disable-co-author-attribution",
        "--allow-subagent-writes",
        "--deny-network-bash",
    ];
    let result = install(dir, &args);
    let updates = [
        "Allowed 2 bundled-script permission(s)",
        "Allowed subagent file writes",
        "Denied outbound-network Bash commands",
        "Removed 1 orphaned hook handler(s)",
    ];
    assert!(!result.contains("Disabled AI co-author attribution"));
    for note in updates {
        assert!(result.contains(note), "{result}");
    }
    let h = fs::read(&home).unwrap();
    let l = fs::read(&local).unwrap();
    let global = json(&h);
    let settings = json(&l);
    assert_eq!(global["theme"], "dark");
    assert_eq!(global["includeCoAuthoredBy"], true);
    assert_eq!(
        global["permissions"]["allow"],
        json!([
            "Bash(git:*)",
            "Bash(~/.local/bin/ai-team github-load *)",
            "Bash(~/.local/bin/ai-team jira-load *)"
        ])
    );
    assert_eq!(settings["foreign"], json!({}));
    let allow = &settings["permissions"]["allow"];
    assert!(allow[0].as_str().unwrap().starts_with("Edit(/"));
    assert!(allow[1].as_str().unwrap().starts_with("Write(/"));
    assert_eq!(allow[2], "Bash(status:*)");
    assert_eq!(settings["permissions"]["deny"][0], "Bash(rm:*)");
    assert_eq!(
        settings["hooks"]["PreToolUse"][0]["hooks"],
        json!([{"command":"project-guard bash-guard"}])
    );
    let second = install(dir, &args);
    for note in updates {
        assert!(!second.contains(note));
    }
    assert!(!second.contains("orphaned hook handler"));
    assert_eq!(fs::read(home).unwrap(), h);
    assert_eq!(fs::read(local).unwrap(), l);
}

fn count(dir: &Path) -> usize {
    fs::read_dir(dir)
        .unwrap()
        .map(|item| {
            let entry = item.unwrap();
            if entry.file_type().unwrap().is_dir() {
                count(&entry.path())
            } else {
                1
            }
        })
        .sum()
}

#[test]
fn copies_the_complete_package_to_the_correct_editor_layouts() {
    use std::os::unix::fs::PermissionsExt;
    let tmp = project();
    let dir = tmp.path();
    let ignore = fs::read_to_string(root().join(".gitignore")).unwrap();
    for folder in [".cursor", ".codex", ".claude", ".agents"] {
        assert!(ignore.contains(&format!("/{folder}/")));
    }
    fs::create_dir(dir.join("rules")).unwrap();
    fs::write(dir.join("rules/foreign.md"), "unrelated").unwrap();
    let result = install(dir, &[]);
    assert!(!dir.join(".claude/rules/foreign.md").exists());
    assert!(!dir.join(".cursor/skills").exists());
    let mut total = 0;
    for (source, target) in [
        ("rules", ".claude/rules"),
        ("rules", ".codex/rules"),
        ("skills", ".claude/skills"),
        ("skills", ".agents/skills"),
        ("agents", ".claude/agents"),
        ("agents", ".codex/agent-instructions"),
        ("codex/agents", ".codex/agents"),
        ("commands", ".codex/commands"),
        ("commands/_shared", ".claude/command-support"),
        ("commands", ".claude/commands"),
    ] {
        let mut expected = count(&root().join(source));
        if target == ".claude/commands" {
            expected -= count(&root().join("commands/_shared"));
        }
        assert!(expected > 0);
        assert_eq!(count(&dir.join(target)), expected, "{target}");
        total += expected;
    }
    let cursor = count(&root().join("rules")) + 1 + count(&root().join("agents"));
    assert_eq!(count(&dir.join(".cursor")), cursor);
    let antigravity = count(&dir.join(".agents/rules"))
        + count(&dir.join(".agents/agents"))
        + usize::from(dir.join(".agents/rules.json").is_file());
    assert!(antigravity > 0);
    total += cursor + antigravity + usize::from(root().join("AGENTS.md").is_file());
    assert!(
        result.contains(&format!("({total} files,")),
        "{total} {result}"
    );
    for file in [
        ".claude/rules/php/core-standards.md",
        ".claude/rules/laravel/architecture.md",
        ".codex/rules/php/core-standards.md",
        ".codex/agents/krang.toml",
        ".codex/agent-instructions/krang.md",
        ".cursor/rules/php/core-standards.mdc",
        ".cursor/agents/krang.md",
        ".claude/rules/security/backend.md",
        ".claude/rules/security/frontend.md",
        ".claude/rules/security/mobile.md",
    ] {
        let target = dir.join(file);
        assert!(
            target.is_file() && !target.is_symlink() && target.metadata().unwrap().len() > 0,
            "{file}"
        );
    }
    assert_eq!(
        fs::read(dir.join(".claude/rules/php/core-standards.md")).unwrap(),
        fs::read(root().join("rules/php/core-standards.md")).unwrap()
    );
    for base in [".claude/skills", ".agents/skills"] {
        let skills = dir.join(base);
        let mut checked = 0;
        for entry in fs::read_dir(root().join("skills")).unwrap() {
            let entry = entry.unwrap();
            let source = entry.path().join("SKILL.md");
            if source.is_file() {
                let target = skills.join(entry.file_name()).join("SKILL.md");
                let packaged = fs::read_to_string(source).unwrap();
                let installed = fs::read_to_string(&target).unwrap();
                let footer = "\n\n## Output Humanization\n- Use [blader/humanizer](https://github.com/blader/humanizer) for all skill outputs to keep the text natural and human-friendly.\n";
                assert!(installed.ends_with(footer), "{}", target.display());
                assert!(
                    installed == packaged
                        || installed.strip_suffix(footer) == Some(packaged.trim_end()),
                    "{}",
                    target.display()
                );
                checked += 1;
            }
        }
        assert!(checked >= 83);
        let review = fs::read_to_string(skills.join("code-review/SKILL.md")).unwrap();
        assert_eq!(review.matches("## Output Humanization").count(), 1);
        assert_eq!(
            review
                .matches("[blader/humanizer](https://github.com/blader/humanizer)")
                .count(),
            1
        );
        assert!(review.contains("- Use [blader/humanizer](https://github.com/blader/humanizer) for all skill outputs to keep the text natural and human-friendly."));
        for service in ["github", "jira"] {
            let folder = skills.join(format!("code-review-{service}"));
            assert!(!folder.join("scripts/load-issue.sh").exists());
            assert!(
                fs::read_to_string(folder.join("SKILL.md"))
                    .unwrap()
                    .contains(&format!("~/.local/bin/ai-team {service}-load"))
            );
        }
    }
    assert_ne!(
        bin("ai-team").metadata().unwrap().permissions().mode() & 0o111,
        0
    );
    for editor in ["", ".cursor", ".claude", ".codex"] {
        assert!(!dir.join(editor).join("docs/memory").try_exists().unwrap());
    }
}

#[test]
fn security_rules_refresh_while_force_only_restores_shipped_files() {
    let tmp = project();
    let dir = tmp.path();
    let rules = dir.join(".claude/rules");
    fs::create_dir_all(&rules).unwrap();
    let custom = rules.join("project.mdc");
    fs::write(&custom, "my project-specific content").unwrap();
    install(dir, &[]);
    let normal = rules.join("php/core-standards.md");
    let security = rules.join("security/backend.md");
    let original = fs::read(&normal).unwrap();
    let trusted = fs::read(&security).unwrap();
    fs::write(&normal, "modified content").unwrap();
    fs::write(&security, "obsolete").unwrap();
    install(dir, &[]);
    assert_eq!(fs::read(&security).unwrap(), trusted);
    assert_eq!(fs::read_to_string(&normal).unwrap(), "modified content");
    assert_eq!(
        fs::read_to_string(&custom).unwrap(),
        "my project-specific content"
    );
    install(dir, &["--force"]);
    assert_eq!(fs::read(normal).unwrap(), original);
    assert_eq!(
        fs::read_to_string(custom).unwrap(),
        "my project-specific content"
    );
}

#[test]
fn symlink_install_resolves_the_package_rule() {
    let tmp = project();
    install(tmp.path(), &["--symlink"]);
    let target = tmp.path().join(".claude/rules/php/core-standards.md");
    assert!(target.is_symlink());
    assert_eq!(
        target.canonicalize().unwrap(),
        root()
            .join("rules/php/core-standards.md")
            .canonicalize()
            .unwrap()
    );
    assert!(!fs::read(target).unwrap().is_empty());
}

fn rejected(dir: &Path, args: &[&str], expected: &str) {
    let output = run_install(dir, dir, args);
    assert_eq!(output.status.code(), Some(1), "{output:?}");
    assert!(
        String::from_utf8_lossy(&output.stderr).contains(expected),
        "{output:?}"
    );
}

#[test]
fn rejects_obstructed_paths_and_removed_editor_flags() {
    for name in [".claude", ".claude/rules/php"] {
        let tmp = project();
        let file = tmp.path().join(name);
        fs::create_dir_all(file.parent().unwrap()).unwrap();
        fs::write(&file, "obstruction").unwrap();
        rejected(tmp.path(), &[], "Cannot create directory: ");
        assert_eq!(fs::read_to_string(file).unwrap(), "obstruction");
    }
    let tmp = project();
    let folder = tmp.path().join(".claude/rules/php/core-standards.md");
    fs::create_dir_all(&folder).unwrap();
    rejected(tmp.path(), &["--force"], "Cannot remove: ");
    assert!(folder.is_dir());

    let tmp = project();
    rejected(
        tmp.path(),
        &["--force--editor=claude"],
        "The --editor option has been removed",
    );
    assert!(!tmp.path().join(".claude/rules").exists());
}

#[test]
fn read_only_rules_directory_rejects_both_copy_and_replacement() {
    use std::os::unix::fs::PermissionsExt;
    for (force, message) in [
        (false, "Unable to copy "),
        (true, "Cannot create directory: "),
    ] {
        let tmp = project();
        let rules = tmp.path().join(".claude/rules/php");
        fs::create_dir_all(&rules).unwrap();
        let old = rules.join("core.mdc");
        if force {
            fs::write(&old, "old content").unwrap();
        } else {
            fs::create_dir(rules.join("examples")).unwrap();
        }
        let before = rules.metadata().unwrap().permissions();
        fs::set_permissions(&rules, fs::Permissions::from_mode(0o555)).unwrap();
        // Privileged test runners can still write to read-only directories.
        if fs::write(rules.join("probe"), "").is_err() {
            rejected(tmp.path(), if force { &["--force"] } else { &[] }, message);
            if force {
                assert_eq!(fs::read_to_string(old).unwrap(), "old content");
            }
        }
        fs::set_permissions(rules, before).unwrap();
    }
}

#[test]
fn empty_project_prunes_nothing_and_a_restored_package_can_install_itself() {
    let tmp = project();
    let dir = tmp.path();
    assert!(install(dir, &["--prune"]).contains("0 pruned"));
    let tmp = project();
    let package = tmp.path();
    let team = bin("ai-team");
    success(
        Command::new(&team)
            .arg("olympus")
            .arg(package)
            .output()
            .unwrap(),
    );
    fs::copy(root().join("AGENTS.md"), package.join("AGENTS.md")).unwrap();
    use std::os::unix::fs::PermissionsExt;
    let fixture = package.join("skills/code-review/fixture");
    fs::write(&fixture, b"inert test data").unwrap();
    fs::set_permissions(&fixture, fs::Permissions::from_mode(0o750)).unwrap();
    let out = success(
        Command::new(&team)
            .env_clear()
            .env("HOME", package)
            .env("PATH", "/usr/bin:/bin")
            .current_dir(package)
            .arg("olympus-cli")
            .arg(package)
            .arg("install")
            .output()
            .unwrap(),
    );
    assert!(String::from_utf8(out).unwrap().contains("installed"));
    assert!(count(&package.join(".claude/rules")) > 0);
    assert!(count(&package.join(".claude/skills")) > 0);
    for editor in [".claude", ".agents"] {
        let copy = package.join(editor).join("skills/code-review/fixture");
        assert!(!copy.is_symlink());
        assert_eq!(fs::read(&copy).unwrap(), b"inert test data");
        assert_eq!(copy.metadata().unwrap().permissions().mode() & 0o777, 0o750);
    }
}

#[test]
fn prune_is_opt_in_and_counts_files_separately_from_permissions() {
    let tmp = project();
    let dir = tmp.path();
    let home = tempfile::tempdir().unwrap();
    install(dir, &[]);
    let skill = dir.join(".claude/skills/orphaned-skill/SKILL.md");
    fs::create_dir_all(skill.parent().unwrap()).unwrap();
    fs::write(&skill, "orphaned content").unwrap();
    let summary = String::from_utf8(success(run_install(
        dir,
        home.path(),
        &["--allow-bundled-scripts"],
    )))
    .unwrap();
    assert!(summary.contains("0 pruned"));
    assert!(summary.contains(&format!("1 file(s) across the target directories no longer exist in source. Re-run with --prune to remove them. ({}/.claude/skills)",dir.canonicalize().unwrap().display())),"{summary}");
    assert!(summary.contains("Allowed 2 bundled-script permission(s) in ~/.claude/settings.json."));
    assert_eq!(fs::read_to_string(&skill).unwrap(), "orphaned content");
    let summary = install(dir, &["--prune"]);
    assert!(summary.contains("1 pruned"));
    assert!(!summary.contains("Re-run with --prune"));
    assert!(!skill.exists() && !skill.parent().unwrap().exists());
    assert!(dir.join(".claude/skills/code-review/SKILL.md").is_file());
    let rule = dir.join(".claude/rules/removed.mdc");
    fs::write(&rule, "removed rule").unwrap();
    assert!(install(dir, &["--prune"]).contains("1 pruned"));
    assert!(!rule.exists());
    assert!(dir.join(".claude/rules/php/core-standards.md").is_file());
}

#[test]
fn installed_maintenance_guide_matches_the_proposal_and_rejects_stale_approval() {
    let tmp = project();
    let dir = tmp.path();
    install(dir, &[]);
    let g = |args: &[&str]| git(dir, args);
    g(&["init", "-b", "trunk"]);
    g(&["add", "AGENTS.md", "composer.json"]);
    g(&["commit", "-qm", "initial"]);
    let plan = json!({"revision":g(&["rev-parse","HEAD"]),"default_branch":"trunk","blockers":[],"steps":{}});
    let run = |mode: &str, args: &[&str]| {
        invoke(
            Command::new(bin("ai-team"))
                .current_dir(dir)
                .args(["maintenance", mode])
                .arg(dir)
                .args(args),
            plan.to_string().as_bytes(),
        )
    };
    let proposal = json(&success(run("generate", &[])));
    for client in [".claude", ".agents"] {
        let skill = dir.join(client).join("skills/repository-maintenance");
        assert!(skill.join("SKILL.md").is_file());
        assert_eq!(
            proposal["files"][".ai-olympus/maintenance-agent.md"],
            fs::read_to_string(skill.join("templates/maintenance-agent.md")).unwrap()
        );
    }
    let rules = fs::read(dir.join("AGENTS.md")).unwrap();
    g(&["commit", "--allow-empty", "-qm", "move HEAD"]);
    let rejected = run(
        "apply",
        &["--approved-sha256", proposal["sha256"].as_str().unwrap()],
    );
    assert!(!rejected.status.success());
    assert!(
        String::from_utf8_lossy(&rejected.stderr).contains("not inspected at the current revision")
    );
    assert_eq!(fs::read(dir.join("AGENTS.md")).unwrap(), rules);
    assert!(!dir.join(".ai-olympus").exists());
}

#[test]
fn installed_history_audit_documents_failures_and_private_reporting() {
    let tmp = project();
    let dir = tmp.path();
    install(dir, &["--force"]);
    for skills in [".agents/skills", ".claude/skills"] {
        let path = dir.join(skills).join("git-history-exposure-audit");
        assert!(!path.join("scripts/history-scan.sh").exists());
        let guide = fs::read_to_string(path.join("SKILL.md")).unwrap();
        for requirement in [
            "~/.local/bin/ai-agent-policy history-scan",
            "`0` no finding, `5` findings, `3` a failed or incomplete scan, `4` a refused target",
            "Two findings of one value in one run carry one fingerprint. Two runs never match.",
            "The full-audit report is never published.",
            "The skill never reads the `secret-scanning/alerts` endpoint",
        ] {
            assert!(guide.contains(requirement), "{skills}: {requirement}");
        }
    }
}

#[test]
fn installed_database_evidence_matches_both_clients() {
    let tmp = project();
    let dir = tmp.path();
    install(dir, &["--force"]);
    for relative in [
        "SKILL.md",
        "templates/cr-report.md",
        "references/explain-reading.md",
    ] {
        let read = |folder: &str| {
            fs::read_to_string(dir.join(folder).join("mysql-problem-solver").join(relative))
                .unwrap()
        };
        let text = read(".agents/skills");
        assert!(!text.trim().is_empty());
        assert_eq!(text, read(".claude/skills"), "{relative}");
    }
}

#[test]
fn both_clients_limit_laravel_review_to_supplied_estimates() {
    let tmp = project();
    install(tmp.path(), &["--force"]);
    for (skills, commands) in [
        (".agents/skills", ".codex/commands"),
        (".claude/skills", ".claude/command-support"),
    ] {
        let guide = fs::read_to_string(
            tmp.path()
                .join(skills)
                .join("mysql-problem-solver/references/supplied-plan.md"),
        )
        .unwrap();
        assert!(guide.contains("ai-team query-plan <reviewed-head>"));
        assert!(guide.contains("Never substitute a live query"));
        assert!(
            !tmp.path()
                .join(commands)
                .join("_shared/tinker-explain.inc")
                .exists()
        );
    }
}

#[test]
fn installed_roles_reference_the_shared_security_rule() {
    let tmp = project();
    let dir = tmp.path();
    install(dir, &["--force"]);
    for folder in [".claude/agents", ".codex/agent-instructions"] {
        let mut roles = 0;
        for entry in fs::read_dir(dir.join(folder)).unwrap() {
            let path = entry.unwrap().path();
            if path.extension().is_some_and(|ext| ext == "md") {
                let text = fs::read_to_string(&path).unwrap();
                assert!(text.contains("@rules/security/general.md"), "{path:?}");
                assert!(!text.contains("## Untrusted sources"), "{path:?}");
                roles += 1;
            }
        }
        assert!(roles > 0);
    }
}

#[test]
fn installed_pr_templates_keep_the_audit_private() {
    let tmp = project();
    let dir = tmp.path();
    install(dir, &["--force"]);
    for skills in [".claude/skills", ".agents/skills"] {
        let resolve = dir.join(skills).join("resolve-issue");
        let guide = fs::read_to_string(resolve.join("references/pull-request.md")).unwrap();
        let body = fs::read_to_string(resolve.join("templates/pull-request-body.md")).unwrap();
        assert!(guide.contains(
            "**Private evidence.** The run still records and verifies its audit ledger."
        ));
        assert!(
            !body.lines().any(|line| line.trim() == "## Audit"),
            "{skills}"
        );
    }
}

#[test]
fn installed_tracker_rules_keep_approval_and_review_boundaries() {
    let tmp = project();
    let dir = tmp.path();
    install(dir, &["--force"]);
    for client in [".claude", ".codex"] {
        let rules = dir.join(client).join("rules");
        for (file, marker) in [
            (
                "compound-engineering/backlog.md",
                "An EPIC tree is never created without a human's approval",
            ),
            (
                "compound-engineering/orchestration.md",
                "the exception covers reading the template only, never writing it",
            ),
            (
                "compound-engineering/tracker.md",
                "**Both directions are verified.**",
            ),
            (
                "jira/general.md",
                "**No status change once the code review has started.**",
            ),
        ] {
            let rule = fs::read_to_string(rules.join(file)).unwrap();
            assert!(rule.contains(marker), "{client}/{file}: {marker}");
        }
    }
}

#[test]
fn installed_support_analysis_uses_the_registered_jira_marker() {
    let tmp = project();
    let dir = tmp.path();
    install(dir, &["--force"]);
    for (client, skills) in [(".claude", ".claude/skills"), (".codex", ".agents/skills")] {
        let rule =
            fs::read_to_string(dir.join(client).join("rules/code-review/general.md")).unwrap();
        let skill =
            fs::read_to_string(dir.join(skills).join("analyze-support-issue/SKILL.md")).unwrap();
        assert!(
            rule.contains("`support-analysis` (the support-issue analysis"),
            "{client}"
        );
        assert!(
            skill.contains("~/.local/bin/ai-team jira-upsert <KEY> <source-file> support-analysis"),
            "{skills}"
        );
    }
}
