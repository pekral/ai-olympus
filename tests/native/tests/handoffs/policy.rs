use super::common::{bin, git, invoke, success};
use sha2::{Digest, Sha256};
use std::{
    fs,
    os::unix::fs::{PermissionsExt, symlink},
    path::Path,
    process::{Command, Output},
};

#[test]
fn synthetic_memory_migration_preserves_the_installed_roster() {
    let tmp = tempfile::tempdir().unwrap();
    let dir = tmp.path();
    init(dir);
    let mut roles = vec!["shared".to_owned()];
    for entry in fs::read_dir(super::common::root().join("agents")).unwrap() {
        let path = entry.unwrap().path();
        if path.extension().is_some_and(|ext| ext == "md") {
            roles.push(path.file_stem().unwrap().to_str().unwrap().to_owned());
        }
    }
    assert_eq!(roles.len(), 10, "nine installed agents plus shared");
    assert!(roles.iter().any(|r| r == "krang"));
    let mut source = String::new();
    for role in &roles {
        let block = format!(
            "### sample-{role} — Test references\n- Role:    {role}\n- Trigger: touching `src/Parser.rs:2-5`\n- Rule: Keep `tests/Paths.rs` and https://example.invalid/review/3\n- Example: see `GUIDE.md` before PR #18\n- Source: example Added: 2020-03-01\n"
        );
        assert!(block.len() <= 1700);
        source.push_str(&block);
    }
    write(dir, "synthetic.md", &source);
    git(dir, &["add", "synthetic.md"]);
    git(dir, &["commit", "-qm", "synthetic roles"]);
    git(dir, &["update-ref", "refs/remotes/origin/main", "HEAD"]);
    let run = |args: &[&str]| {
        let tool = std::env::home_dir()
            .unwrap()
            .join(".local/share/ai-olympus/bin/ai-agent-memory");
        let out = invoke(
            Command::new(tool)
                .current_dir(dir)
                .arg("olympus-store")
                .args(args)
                .args(["--run-dir", ".codex/run"]),
            b"",
        );
        super::common::json(&success(out))
    };
    write(dir, "synthetic.md", "untrusted working copy");
    let report = run(&["migrate", "--source", "synthetic.md"]);
    assert_eq!(report["inserted"], roles.len());
    assert_eq!(report["rejected"], serde_json::json!([]));
    let repeat = run(&["migrate", "--source", "synthetic.md"]);
    assert_eq!(repeat["skipped"], roles.len());
    assert_eq!(repeat["inserted"], 0);
    for role in roles {
        let result = run(&["query", "--role", &role, "--path", "src/Parser.rs"]);
        let items = result["items"].as_array().unwrap();
        assert_eq!(items.len(), if role == "shared" { 1 } else { 2 });
        let item = items
            .iter()
            .find(|it| it["source"]["id"] == format!("sample-{role}"))
            .unwrap();
        assert_eq!(
            item["paths"],
            serde_json::json!(["src/Parser.rs", "tests/Paths.rs", "GUIDE.md"])
        );
        let text = item["text"].as_str().unwrap();
        for pointer in [
            "src/Parser.rs:2-5",
            "https://example.invalid/review/3",
            "PR #18",
        ] {
            assert!(text.contains(pointer));
        }
    }
}

#[test]
fn local_step_hides_private_components_and_rejects_file_urls() {
    let label = |data: &[u8]| invoke(Command::new(bin("ai-agent-policy")).arg("local-step"), data);
    let result = label(b"https://user:pw@private.example/secret?%74oken=value#private\n");
    assert!(result.stderr.is_empty());
    assert_eq!(success(result), b"Local UI step\n");
    let rejected = label(b"file:///private/example\n");
    assert_eq!(rejected.status.code(), Some(1));
    assert!(rejected.stdout.is_empty());
    let package: serde_json::Value =
        serde_json::from_slice(&fs::read(super::common::root().join("composer.json")).unwrap())
            .unwrap();
    let scripts = package["scripts"]["shell-self-tests"].as_array().unwrap();
    for command in scripts {
        for old in [
            "skills/_shared/screenshot-guard.sh",
            "skills/code-review-github/scripts/upload-review-asset.sh",
            "skills/code-review-jira/scripts/upload-attachment.sh",
        ] {
            assert!(!command.as_str().unwrap().contains(old));
        }
    }
}

#[test]
fn documentation_site_publishes_only_the_selected_pages_and_assets() {
    use super::common::root;
    use serde_json::{Value, json};
    let read = |path: &str| fs::read_to_string(root().join(path)).unwrap();
    let config: Value = serde_json::from_str(
        &read("_config.yml")
            .lines()
            .skip_while(|line| line.starts_with('#'))
            .collect::<Vec<_>>()
            .join("\n"),
    )
    .unwrap();
    let composer: Value = serde_json::from_str(&read("composer.json")).unwrap();
    assert_eq!(composer["homepage"], "https://pekral.github.io/ai-olympus/");
    let mut pages = json!({});
    for page in [
        "README.md",
        "docs/agents.md",
        "docs/commands.md",
        "docs/installation.md",
        "docs/rules.md",
        "docs/skills.md",
        "docs/workflows.md",
    ] {
        pages[page] = Value::String(read(page));
    }
    let listed = success(
        Command::new("git")
            .current_dir(root())
            .args([
                "ls-files",
                "-co",
                "--exclude-standard",
                "-z",
                "--",
                ".",
                ":!docs/memory/**",
            ])
            .output()
            .unwrap(),
    );
    let names = String::from_utf8(listed).unwrap();
    let files = names
        .split_terminator('\0')
        .filter(|p| root().join(p).is_file())
        .collect::<Vec<_>>();
    let excluded = [
        "skills/security-review/datasets",
        "tests",
        "docs/memory",
        "docs/marketing",
        "assets/agents/preview.html",
    ];
    for path in excluded {
        assert!(
            root().join(path).is_dir() || root().join(path).is_file(),
            "{path}"
        );
    }
    let mut input = json!({"config":config,"homepage":composer["homepage"],"pages":pages,"summary":read("llms.txt"),"files":files,"required_assets":["assets/demo-run.gif","assets/demo-run.svg","assets/agents/thumbnails/krang.png"],"required_exclusions":excluded});
    let validate = |doc: &Value| {
        invoke(
            Command::new(bin("ai-agent-policy")).arg("documentation-site"),
            &serde_json::to_vec(doc).unwrap(),
        )
    };
    success(validate(&input));
    let page = &mut input["pages"]["README.md"];
    *page = json!(format!("{}\n\n[Skills](skills/)\n", page.as_str().unwrap()));
    success(validate(&input));
}

#[test]
fn label_seeding_uses_one_resolved_target_and_stops_on_failure() {
    let team = bin("ai-team");
    let list = String::from_utf8(success(
        Command::new(&team)
            .args(["seed-labels", "--list"])
            .output()
            .unwrap(),
    ))
    .unwrap();
    let labels = [
        "priority: critical|b60205|",
        "priority: high|d93f0b|",
        "priority: medium|fbca04|",
        "priority: low|0e8a16|",
        "bug|d73a4a|",
        "enhancement|a2eeef|",
        "documentation|0075ca|",
        "question|d876e3|",
        "test|bfd4f2|",
        "refactor|c5def5|",
        "chore|cfd3d7|",
        "security|ee0701|",
        "marketing|f9d0c4|",
        "plan|5319e7|",
        "effort: small|c2e0c6|",
        "effort: medium|fef2c0|",
        "effort: large|e99695|",
    ];
    assert_eq!(list.matches('\n').count(), 17);
    assert_eq!(list.matches("priority: ").count(), 4);
    assert_eq!(list.matches("effort: ").count(), 3);
    for name in labels {
        assert!(list.lines().any(|line| line.starts_with(name)), "{name}");
    }
    let tmp = tempfile::tempdir().unwrap();
    let dir = tmp.path();
    let stub = dir.join("fixture.rs");
    fs::write(&stub,r#"use std::{io::Write,env,fs::OpenOptions};
fn main(){
let args=env::args().skip(1).collect::<Vec<_>>();
writeln!(OpenOptions::new().append(true).open("calls").unwrap(),"{}",args.join(" ")).unwrap();
if args[0]=="repo"{println!("owner/project");if env::var("FAIL").unwrap()=="resolve"{std::process::exit(1);}}
else if env::var("FAIL").unwrap()=="write"{eprintln!("permission denied");std::process::exit(1);}
}"#).unwrap();
    success(
        Command::new("rustc")
            .arg(&stub)
            .arg("-o")
            .arg(dir.join("gh"))
            .output()
            .unwrap(),
    );
    for (failure, code, writes) in [("resolve", 3, 0), ("write", 3, 1), ("none", 0, 17)] {
        fs::write(dir.join("calls"), "").unwrap();
        let out = Command::new(&team)
            .env_clear()
            .current_dir(dir)
            .env("HOME", dir)
            .env("PATH", dir)
            .env("FAIL", failure)
            .arg("seed-labels")
            .output()
            .unwrap();
        assert_eq!(out.status.code(), Some(code));
        let calls = fs::read_to_string(dir.join("calls")).unwrap();
        let mut lines = calls.lines();
        assert_eq!(
            lines.next(),
            Some("repo view --json nameWithOwner --jq .nameWithOwner")
        );
        assert_eq!(lines.clone().count(), writes);
        for call in lines {
            assert!(
                call.starts_with("label create ") && call.ends_with("--force --repo owner/project")
            );
            assert!(
                out.stdout
                    .starts_with(b"ai-team seed-labels: target repository: owner/project")
            );
        }
        if failure == "write" {
            assert!(String::from_utf8_lossy(&out.stderr).contains("permission denied"));
        }
    }
}

#[test]
fn composer_lock_update_requires_a_full_history_range() {
    let project = super::installer::project();
    super::installer::install(project.path(), &["--force"]);
    for skills in [".claude/skills", ".agents/skills"] {
        let guide = fs::read_to_string(
            project
                .path()
                .join(skills)
                .join("composer-update-pr/SKILL.md"),
        )
        .unwrap();
        let scan = guide
            .find("~/.local/bin/ai-agent-policy history-scan range")
            .unwrap();
        let push = guide.find("`git push -u origin <branch>`").unwrap();
        assert!(
            scan < push,
            "{skills} must scan branch history before pushing"
        );
    }

    let root = super::common::root();
    let count = fs::read_dir(root.join("skills"))
        .unwrap()
        .filter(|e| e.as_ref().unwrap().path().join("SKILL.md").is_file())
        .count();
    let readme = fs::read_to_string(root.join("README.md")).unwrap();
    let catalog = fs::read_to_string(root.join("docs/skills.md")).unwrap();
    assert!(readme.contains(&format!("{count} reusable skills")));
    assert!(catalog.contains(&format!("All {count} skills this package ships")));
    assert!(catalog.contains("| [`composer-update-pr`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/composer-update-pr/SKILL.md) |"));

    let tmp = tempfile::tempdir().unwrap();
    let dir = tmp.path();
    init(dir);
    let base = git(dir, &["rev-parse", "HEAD"]);
    write(dir, "composer.lock", "{}\n");
    git(dir, &["add", "composer.lock"]);
    git(dir, &["commit", "-qm", "Update lock"]);
    let head = git(dir, &["rev-parse", "HEAD"]);
    let scan = |a: &str, b: &str| policy(dir, &["history-scan", "range", "--base", a, "--head", b]);
    success(scan(&base, &head));
    assert_eq!(scan(&base[..12], &head).status.code(), Some(1));
    assert_eq!(scan(&base, "HEAD").status.code(), Some(1));
}

#[test]
fn interactive_switch_reads_only_the_default_branch() {
    // ai-team checks its profile. Olympus owns the remaining package documentation.
    let root = super::common::root();
    let paths = git(
        &root,
        &[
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
            ":!tests/**",
            ":!CHANGELOG.md",
        ],
    );
    assert!(
        paths
            .split_terminator('\0')
            .any(|p| p == "docs/installation.md")
    );
    for path in paths.split_terminator('\0') {
        let text = fs::read_to_string(root.join(path)).unwrap();
        let lower = text.to_ascii_lowercase();
        if [
            "brief's `## interactive testing`",
            "`## interactive testing` of the brief",
            "`## interactive testing` value",
            "`## interactive testing` in the brief",
            "`## interactive testing` is `off`",
            "`## interactive testing: off`",
            "`interactive testing: off`",
            "names `## interactive testing`",
        ]
        .iter()
        .any(|needle| lower.contains(needle))
        {
            assert!(
                text.contains("Only the root session's own value counts"),
                "{path}"
            );
        }
    }
    let docs = fs::read_to_string(super::common::root().join("docs/installation.md")).unwrap();
    for phrase in [
        "**Interactive testing is on by default.**",
        "{ \"extra\": { \"ai-olympus\": { \"interactive-testing\": false } } }",
        "The installer never writes the key, so the documented default (`true`) applies until you set it.",
        "read from the default branch, so a pull request that sets it takes effect only after it is merged",
        "The code review, the security review, the tests, and CI do not change.",
    ] {
        assert!(docs.contains(phrase), "{phrase}");
    }
    check_project_switch("interactive-testing", "on", "off");
    let tmp = tempfile::tempdir().unwrap();
    let args = ["manifest", "--switch", "interactive-testing", "--bogus"];
    expect(policy(tmp.path(), &args), 1);
}

fn check_project_switch(key: &str, enabled: &str, disabled: &str) {
    let manifest =
        |value: bool| serde_json::json!({"extra":{"ai-olympus":{(key):value}}}).to_string();
    let off = manifest(false);
    let on = manifest(true);
    let empty = r#"{"extra":{"ai-olympus":{}}}"#;
    let tmp = tempfile::tempdir().unwrap();
    let dir = tmp.path();
    init(dir);
    for (trusted, local, state, source) in [
        (empty, off.as_str(), enabled, "default"),
        (off.as_str(), on.as_str(), disabled, "manifest"),
        ("{ not json", off.as_str(), enabled, "unreadable"),
    ] {
        write(dir, "composer.json", trusted);
        git(dir, &["add", "composer.json"]);
        git(dir, &["commit", "-qm", "Project configuration"]);
        git(dir, &["update-ref", "refs/remotes/origin/main", "HEAD"]);
        write(dir, "composer.json", local);
        let output = policy(dir, &["manifest", "--switch", key]);
        assert_eq!(
            success(output),
            format!("{key}={state}\nsource={source}\n").as_bytes()
        );
    }
}

#[test]
fn helper_switch_rejects_untrusted_inputs() {
    check_project_switch("helper-agents", "allowed", "forbidden");
    let tmp = tempfile::tempdir().unwrap();
    // Argument validation can exit before reading stdin.
    let input = tmp.path().join("input.json");
    fs::write(&input, br#"{"voice":false}"#).unwrap();
    for key in [".", "voice", ""] {
        let out = Command::new(bin("ai-agent-policy"))
            .current_dir(tmp.path())
            .args(["manifest", "--switch", key, "--stdin"])
            .stdin(fs::File::open(&input).unwrap())
            .output()
            .unwrap();
        assert!(out.stdout.is_empty());
        assert!(String::from_utf8_lossy(&out.stderr).contains("--switch"));
        expect(out, 1);
    }
    let args = [
        "manifest",
        "--switch",
        "interactive-testing",
        "--ref",
        "HEAD",
    ];
    let out = policy(tmp.path(), &args);
    assert!(out.stdout.is_empty());
    expect(out, 1);
}

#[test]
fn route_does_not_accept_a_helper_override() {
    let tmp = tempfile::tempdir().unwrap();
    let out = invoke(
        Command::new(bin("ai-team")).current_dir(tmp.path()).args([
            "route",
            "--tier",
            "FAST",
            "--helper-agents",
            "no",
        ]),
        b"",
    );
    assert!(out.stdout.is_empty());
    assert!(String::from_utf8_lossy(&out.stderr).contains("--helper-agents"));
    expect(out, 1);
}

#[test]
fn queue_parallelism_uses_the_trusted_manifest() {
    let output = success(
        Command::new(bin("ai-team"))
            .args(["queue", "order", "--self-test"])
            .output()
            .unwrap(),
    );
    assert!(String::from_utf8_lossy(&output).contains("order-work-queue self-test: PASS"));
    let router = std::env::home_dir()
        .unwrap()
        .join(".local/share/ai-olympus/bin/ai-agent-router");
    let tmp = tempfile::tempdir().unwrap();
    let dir = tmp.path();
    init(dir);
    for (limit, expected) in [(3, 3), (1, 1), (4, 2), (0, 2)] {
        let config = if limit == 0 {
            serde_json::json!({"gate":["make check"]})
        } else {
            serde_json::json!({"parallel":{"max-units":limit}})
        };
        write(
            dir,
            "composer.json",
            &serde_json::json!({"extra":{"ai-olympus":config}}).to_string(),
        );
        git(dir, &["add", "composer.json"]);
        git(dir, &["commit", "-qm", "Parallelism"]);
        git(dir, &["update-ref", "refs/remotes/origin/main", "HEAD"]);
        write(dir, "composer.json", "{}");
        let out = success(invoke(
            Command::new(&router).current_dir(dir).arg("parallel"),
            b"a|FAST||a.md\nb|FAST||b.md\nc|FAST||c.md\nd|FAST||d.md\n",
        ));
        let plan = String::from_utf8(out).unwrap();
        assert!(
            plan.lines()
                .any(|line| line == format!("max_concurrent={expected}")),
            "{plan}"
        );
        assert!(!plan.contains("max_concurrent=4"));
        match expected {
            1 => assert!(plan.contains("batches=4")),
            2 => assert!(plan.contains("batch.1=a,b") && plan.contains("batch.2=c,d")),
            3 => assert!(plan.contains("batch.1=a,b,c")),
            _ => unreachable!(),
        }
    }
}

#[test]
fn installed_krang_protocols_never_repeat_the_automatic_audit_entry() {
    let project = super::installer::project();
    super::installer::install(project.path(), &[]);
    for client in [".claude/command-support", ".codex/commands"] {
        let shared = project.path().join(client).join("_shared");
        let protocols = shared.join("orchestration");
        assert!(shared.join("krang-workflow.inc").is_file());
        assert!(protocols.join("fast-run.inc").is_file());
        for dir in [shared, protocols] {
            for entry in fs::read_dir(dir).unwrap() {
                let path = entry.unwrap().path();
                if path.extension().is_some_and(|ext| ext == "inc") {
                    let text = fs::read_to_string(&path).unwrap();
                    assert!(
                        !text.contains("each write of *Closing a `FAST` run* step 3"),
                        "{}",
                        path.display()
                    );
                }
            }
        }
    }
}

#[test]
fn audit_at_action_time_preserves_the_actual_result() {
    let history = include_str!("../../../../CHANGELOG.md");
    assert!(
        history
            .lines()
            .any(|line| line.contains("(#376)") && line.contains("audit-trail.sh"))
    );
    let temp = tempfile::tempdir().unwrap();
    let dir = temp.path();
    symlink("/bin/date", dir.join("date")).unwrap();
    let stub = dir.join("fixture.rs");
    fs::write(
        &stub,
        r#"fn main(){
std::fs::write("called", "yes").unwrap();
println!("fixture output");
eprintln!("fixture diagnostic");
std::process::exit(std::env::var("RESULT").unwrap().parse().unwrap());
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
    let ledger = dir.join(".codex/run/fixture.audit");
    write(dir, ".codex/run/fixture.audit", "");
    fs::set_permissions(&ledger, fs::Permissions::from_mode(0o600)).unwrap();
    let run = |action: &str, code: i32| {
        Command::new(bin("ai-agent-policy"))
            .current_dir(dir)
            .env_clear()
            .env("PATH", dir)
            .env("HOME", dir)
            .env("RESULT", code.to_string())
            .args(["audit-trail", "run", "--role", "krang", "--file"])
            .arg(&ledger)
            .args(["--", "gh", "pr", action, "17"])
            .output()
            .unwrap()
    };
    assert_eq!(run("comment", 0).status.code(), Some(64));
    assert!(!dir.join("called").exists());
    for code in [0, 19] {
        let out = run("ready", code);
        assert_eq!(out.status.code(), Some(code), "{out:?}");
        assert_eq!(out.stdout, b"fixture output\n");
        assert_eq!(out.stderr, b"fixture diagnostic\n");
        assert_eq!(fs::read_to_string(dir.join("called")).unwrap(), "yes");
        fs::remove_file(dir.join("called")).unwrap();
    }
    let log = fs::read_to_string(&ledger).unwrap();
    let rows = log.lines().collect::<Vec<_>>();
    assert_eq!(rows.len(), 2, "{log}");
    assert!(rows.iter().all(|l| l.starts_with("krang|")));
    assert!(rows[0].contains("|external-write|"));
    fs::rename(dir.join(".codex/run"), dir.join(".codex/saved")).unwrap();
    for code in [0, 19] {
        let out = run("ready", code);
        assert_eq!(out.status.code(), Some(code));
        assert_eq!(out.stdout, b"fixture output\n");
        assert!(out.stderr.starts_with(b"fixture diagnostic\n"));
        assert!(dir.join("called").exists());
        fs::remove_file(dir.join("called")).unwrap();
    }
    assert!(
        rows[1].contains("|note|")
            && rows[1].contains("write failed (exit 19); the remote state was not verified")
    );
}

fn policy(dir: &Path, args: &[&str]) -> Output {
    invoke(
        Command::new(bin("ai-agent-policy"))
            .current_dir(dir)
            .args(args),
        b"",
    )
}
fn write(dir: &Path, file: &str, data: &str) {
    let path = dir.join(file);
    fs::create_dir_all(path.parent().unwrap()).unwrap();
    fs::write(path, data).unwrap();
}
fn init(dir: &Path) {
    git(dir, &["init", "-q", "-b", "main"]);
    write(dir, ".gitignore", ".claude/\n.codex/\n");
    git(dir, &["add", ".gitignore"]);
    git(dir, &["commit", "-qm", "init"]);
    git(dir, &["update-ref", "refs/remotes/origin/main", "HEAD"]);
    git(
        dir,
        &[
            "symbolic-ref",
            "refs/remotes/origin/HEAD",
            "refs/remotes/origin/main",
        ],
    );
    for name in [".claude/run", ".codex/run"] {
        fs::create_dir_all(dir.join(name)).unwrap();
    }
    write(dir, ".claude/agents/leonardo.md", "leonardo role\n");
    write(dir, ".claude/agents/splinter.md", "splinter role\n");
    write(
        dir,
        ".codex/agent-instructions/leonardo.md",
        "codex leonardo role\n",
    );
}
fn digest(data: &str) -> String {
    format!("{:x}", Sha256::digest(data))
}
fn expect(out: Output, code: i32) {
    assert_eq!(out.status.code(), Some(code), "{out:?}");
}
#[test]
fn copies_are_immutable_bound_to_hash_and_platform() {
    let tmp = tempfile::tempdir().unwrap();
    let dir = tmp.path();
    init(dir);
    success(policy(dir, &["self-test"]));
    let copy = |platform: &str, slug: &str, role: &str| {
        policy(
            dir,
            &[
                "copy-roles",
                "--run-dir",
                platform,
                "--slug",
                slug,
                "--role",
                role,
            ],
        )
    };
    let read = |platform: &str, slug: &str, role: &str, hash: &str| {
        policy(
            dir,
            &[
                "read-role",
                "--run-dir",
                platform,
                "--slug",
                slug,
                "--role",
                role,
                "--sha256",
                hash,
            ],
        )
    };
    let run = ".claude/run";
    let lines = String::from_utf8(success(policy(
        dir,
        &[
            "copy-roles",
            "--run-dir",
            run,
            "--slug",
            "gh-1",
            "--role",
            "leonardo",
            "--role",
            "splinter",
        ],
    )))
    .unwrap();
    let hash = digest("leonardo role\n");
    assert_eq!(lines.lines().count(), 2);
    assert_eq!(
        lines.lines().next().unwrap(),
        format!("role=leonardo sha256={hash} copy=.claude/run/gh-1.roles/leonardo.md")
    );
    let current = || read(run, "gh-1", "leonardo", &hash);
    assert_eq!(success(current()), b"leonardo role\n");
    write(dir, ".claude/agents/leonardo.md", "changed by a branch\n");
    assert_eq!(success(current()), b"leonardo role\n");
    expect(read(run, "gh-1", "leonardo", &digest("x")), 3);
    write(dir, ".claude/run/gh-1.roles/leonardo.md", "edited copy\n");
    expect(current(), 3);
    expect(read(run, "gh-1", "casey", &hash), 3);
    expect(copy(run, "gh-1", "splinter"), 3);
    expect(copy(run, "gh-2", "casey"), 3);
    assert!(!dir.join(".claude/run/gh-2.roles").exists());
    write(dir, "outside.md", "outside\n");
    symlink("../../outside.md", dir.join(".claude/agents/raphael.md")).unwrap();
    expect(copy(run, "gh-3", "raphael"), 3);
    let hash = digest("codex leonardo role\n");
    let out = success(copy(".codex/run", "gh-4", "leonardo"));
    assert_eq!(
        String::from_utf8(out).unwrap().trim(),
        format!("role=leonardo sha256={hash} copy=.codex/run/gh-4.roles/leonardo.md")
    );
    assert_eq!(
        success(read(".codex/run", "gh-4", "leonardo", &hash)),
        b"codex leonardo role\n"
    );
    expect(copy("run", "gh-8", "leonardo"), 1);
    expect(copy(run, "../x", "leonardo"), 1);
    expect(copy(run, "gh-9", "../krang"), 1);
    expect(read(run, "gh-1", "leonardo", "not-a-hash"), 1);

    let path = ".claude/agents/splinter.md";
    git(dir, &["add", "-f", path]);
    git(dir, &["commit", "-qm", "Track reviewed role"]);
    git(dir, &["update-ref", "refs/remotes/origin/main", "HEAD"]);
    let saved = String::from_utf8(success(copy(run, "gh-10", "splinter"))).unwrap();
    let hash = digest("splinter role\n");
    assert!(saved.starts_with(&format!("role=splinter sha256={hash} ")));
    write(dir, path, "branch role\n");
    git(dir, &["checkout", "-qb", "feature"]);
    git(dir, &["commit", "-qam", "Change role"]);
    assert_eq!(
        success(read(run, "gh-10", "splinter", &hash)),
        b"splinter role\n"
    );
    let rejected = copy(run, "gh-11", "splinter");
    assert!(
        String::from_utf8_lossy(&rejected.stderr)
            .contains("Blocked: helper agents forbidden — trusted role definition not available")
    );
    expect(rejected, 3);
}
#[test]
fn role_trust_follows_the_default_branch_and_case_variants() {
    let tmp = tempfile::tempdir().unwrap();
    let dir = tmp.path();
    init(dir);
    let g = |args: &[&str]| git(dir, args);
    let copy = |slug: &str, role: &str| {
        policy(
            dir,
            &[
                "copy-roles",
                "--run-dir",
                ".claude/run",
                "--slug",
                slug,
                "--role",
                role,
            ],
        )
    };
    write(
        dir,
        ".gitignore",
        ".claude/\n.codex/\n!.claude/agents/\n.claude/run/\n",
    );
    write(dir, ".claude/agents/casey.md", "tracked role\n");
    g(&["add", "-f", ".gitignore", ".claude/agents/casey.md"]);
    g(&["commit", "-qm", "tracked"]);
    g(&["update-ref", "refs/remotes/origin/main", "HEAD"]);
    success(copy("gh-5", "casey"));
    write(dir, ".claude/agents/casey.md", "uncommitted change\n");
    expect(copy("gh-6", "casey"), 3);
    g(&["checkout", "-q", "--", ".claude/agents/casey.md"]);
    g(&["checkout", "-q", "-b", "feature"]);
    expect(copy("gh-7", "casey"), 3);
    success(copy("gh-off-1", "leonardo"));
    let blob = String::from_utf8(success(invoke(
        Command::new("git")
            .current_dir(dir)
            .args(["hash-object", "-w", "--stdin"]),
        b"branch configuration\n",
    )))
    .unwrap();
    let change = |name: &str, path: &str| {
        g(&["read-tree", "main"]);
        g(&[
            "update-index",
            "--add",
            "--cacheinfo",
            &format!("100644,{},{path}", blob.trim()),
        ]);
        let commit = g(&[
            "commit-tree",
            &g(&["write-tree"]),
            "-p",
            "main",
            "-m",
            "fixture",
        ]);
        let branch = format!("refs/heads/{name}");
        g(&["update-ref", &branch, &commit]);
        g(&["symbolic-ref", "HEAD", &branch]);
    };
    for (i, path) in [
        ".Claude/settings.json",
        ".claude/hooks/h.sh",
        ".Codex/config.toml",
        ".AGENTS/skills/x/SKILL.md",
        "CLAUDE.local.md",
        ".mcp.json",
        "claude.md",
        "AGENTS.md",
        "AGENTS.override.md",
        "docs/AGENTS.override.md",
        "docs/CLAUDE.md",
        "packages/app/.claude/skills/x/SKILL.md",
        ".agentſ/skills/x/SKILL.md",
        "src/café.php",
    ]
    .iter()
    .enumerate()
    {
        let name = format!("config-{i}");
        change(&name, path);
        expect(copy(&name, "leonardo"), 3);
    }
    change("code-only", "src/Feature.php");
    success(copy("gh-code-only", "leonardo"));
    for (i, path) in [
        ".Claude/agents/splinter.md",
        ".CLAUDE/agents/splinter.md",
        ".claude/Agents/splinter.md",
        ".claude/agents/SPLINTER.md",
        ".CLAUDE/AGENTS/Splinter.md",
    ]
    .iter()
    .enumerate()
    {
        let name = format!("case-{i}");
        change(&name, path);
        let rejected = copy(&name, "splinter");
        assert!(
            String::from_utf8_lossy(&rejected.stderr).contains(
                "Blocked: helper agents forbidden — trusted role definition not available"
            )
        );
        assert!(!dir.join(format!(".claude/run/{name}.roles")).exists());
        expect(rejected, 3);
    }
    change("main", ".Claude/agents/splinter.md");
    g(&["update-ref", "refs/remotes/origin/main", "HEAD"]);
    expect(copy("gh-case-default", "splinter"), 3);
}

#[test]
fn configuration_identity_covers_loaded_files_links_and_git_settings() {
    let tmp = tempfile::tempdir().unwrap();
    let root = tmp.path();
    let cfg = root.join("cfg");
    let home = root.join("home");
    fs::create_dir(&home).unwrap();
    let run = |dir: &Path, user: bool| {
        let mut cmd = Command::new(bin("ai-agent-policy"));
        cmd.arg("config-hash").arg("--root").arg(dir);
        if user {
            cmd.arg("--user")
                .env("HOME", &home)
                .env("XDG_CONFIG_HOME", home.join(".config"));
        }
        cmd.output().unwrap()
    };
    let hash = |dir: &Path, user: bool| {
        let output = run(dir, user);
        assert!(!String::from_utf8_lossy(&output.stderr).contains("never-shown"));
        let line = String::from_utf8(success(output)).unwrap();
        let value = line.trim_end().strip_prefix("config-hash=").unwrap();
        assert!(
            value.len() == 64
                && value
                    .bytes()
                    .all(|b| b.is_ascii_hexdigit() && !b.is_ascii_uppercase())
        );
        line
    };
    let current = || hash(&cfg, false);
    write(&cfg, ".claude/skills/x/SKILL.md", "skill\n");
    write(
        &cfg,
        ".claude/settings.local.json",
        r#"{"token":"never-shown"}"#,
    );
    let initial = current();
    assert_eq!(initial, current());
    write(&cfg, ".claude/run/brief.md", "brief");
    write(&cfg, ".codex/run/state", "state");
    assert_eq!(initial, current());
    write(
        &cfg,
        ".claude/settings.local.json",
        r#"{"token":"changed"}"#,
    );
    assert_ne!(initial, current());
    let before = current();
    symlink("../elsewhere", cfg.join(".claude/skills/link")).unwrap();
    assert_ne!(before, current());
    hash(&home, false);
    for path in [
        ".agents/skills/y/SKILL.md",
        ".claude/CLAUDE.md",
        "CLAUDE.local.md",
        "CLAUDE.md",
        "AGENTS.md",
        "AGENTS.override.md",
        ".mcp.json",
        ".claude/hooks/h.sh",
        ".claude/output-styles/o.md",
        ".claude/new-kind/x",
        ".codex/agents/splinter.toml",
        ".claude/agents/splinter.md",
        ".claude/rules/x.md",
        ".claude/settings.json",
        ".claude/skills/x/SKILL.md",
    ] {
        let before = current();
        write(&cfg, path, "written by a stage\n");
        assert_ne!(before, current(), "{path}");
    }
    write(root, "linked-target/SKILL.md", "skill\n");
    symlink(
        root.join("linked-target"),
        cfg.join(".claude/skills/linked"),
    )
    .unwrap();
    let before = current();
    write(root, "linked-target/SKILL.md", "changed through link");
    assert_ne!(before, current());
    let linked = root.join("linked");
    for (name, target, file) in [
        (
            "settings.json",
            "../shared/settings.json",
            ".claude/settings.json",
        ),
        ("CLAUDE.md", "shared/CLAUDE.md", "CLAUDE.md"),
        (
            "SKILL.md",
            "../../../shared/SKILL.md",
            ".claude/skills/a/SKILL.md",
        ),
    ] {
        let path = linked.join(file);
        fs::create_dir_all(path.parent().unwrap()).unwrap();
        write(&linked, &format!("shared/{name}"), "fixture");
        symlink(target, path).unwrap();
        let before = hash(&linked, false);
        write(&linked, &format!("shared/{name}"), "changed");
        assert_ne!(before, hash(&linked, false));
    }
    let before = hash(&linked, false);
    for content in [
        r#"{"sessionId":"a","pid":1}"#,
        r#"{"sessionId":"b","pid":2}"#,
    ] {
        write(&linked, ".claude/scheduled_tasks.lock", content);
        assert_eq!(before, hash(&linked, false));
    }
    write(
        &linked,
        ".claude/settings.local.json",
        r#"{"changed":true}"#,
    );
    assert_ne!(before, hash(&linked, false));
    fs::create_dir_all(cfg.join(".claude/worktrees/agent-cr-x")).unwrap();
    let before = current();
    write(&cfg, ".claude/worktrees/agent-cr-x/file", "review checkout");
    assert_eq!(before, current());
    let repo = root.join("project");
    fs::create_dir(&repo).unwrap();
    init(&repo);
    let before = hash(&repo, false);
    write(&repo, ".git/hooks/pre-commit", "fixture");
    assert_ne!(before, hash(&repo, false));
    let before = hash(&repo, false);
    git(&repo, &["config", "core.hooksPath", "elsewhere"]);
    assert_ne!(before, hash(&repo, false));
    let before = hash(&repo, false);
    git(&repo, &["config", "branch.feature.remote", "origin"]);
    assert_eq!(before, hash(&repo, false));
    for (path, content) in [
        (".claude/CLAUDE.md", "instruction"),
        (".codex/config.toml", "model='x'"),
        (".codex/AGENTS.override.md", "override"),
        (".gitconfig", "[core]\nfsmonitor = monitor\n"),
        (".config/git/config", "[core]\nhooksPath = hooks\n"),
        (
            ".claude/ai-olympus-commands/_shared/krang-workflow.inc",
            "workflow",
        ),
    ] {
        let before = hash(&cfg, true);
        write(&home, path, content);
        assert_ne!(before, hash(&cfg, true), "{path}");
    }
    write(&home, "dotfiles/settings.json", "{}");
    symlink(
        "../dotfiles/settings.json",
        home.join(".claude/settings.json"),
    )
    .unwrap();
    let before = hash(&cfg, true);
    write(&home, "dotfiles/settings.json", r#"{"hooks":{}}"#);
    assert_ne!(before, hash(&cfg, true));
    let missing = run(&root.join("missing"), false);
    assert!(missing.stdout.is_empty());
    expect(missing, 4);
    write(&cfg, ".claude/rules/closed/r.md", "rule");
    let closed = cfg.join(".claude/rules/closed");
    fs::set_permissions(&closed, fs::Permissions::from_mode(0o000)).unwrap();
    let blocked = run(&cfg, false);
    fs::set_permissions(&closed, fs::Permissions::from_mode(0o700)).unwrap();
    assert!(blocked.stdout.is_empty());
    expect(blocked, 4);
}

#[test]
fn demo_transcript_rejects_private_prompts_without_echoing_them() {
    let svg = fs::read_to_string(super::common::root().join("assets/demo-run.svg")).unwrap();
    let check = |data: &str| {
        invoke(
            Command::new(bin("ai-agent-policy")).arg("demo-transcript"),
            data.as_bytes(),
        )
    };
    success(check(&svg));
    let (start, styled) = svg.split_once("<style>").unwrap();
    let (_, end) = styled.split_once("</style>").unwrap();
    let still = check(&format!("{start}{end}"));
    assert_eq!(still.status.code(), Some(1));
    assert!(still.stdout.is_empty());
    assert_eq!(still.stderr, b"animation\n");
    let changed = svg.replace(
        "</svg>",
        r#"<text><tspan class="p">private-user$ </tspan></text></svg>"#,
    );
    let result = check(&changed);
    assert_eq!(result.status.code(), Some(1));
    assert!(result.stdout.is_empty());
    assert_eq!(result.stderr, b"prompt\n");
}

#[test]
fn history_audit_uses_the_installed_security_domain() {
    let root = Path::new(env!("CARGO_MANIFEST_DIR")).join("../..");
    let catalog = fs::read_to_string(root.join("docs/skills.md")).unwrap();
    assert!(catalog.contains("| [`git-history-exposure-audit`](https://github.com/agentic-vibes/ai-team/blob/main/profiles/olympus/skills/git-history-exposure-audit/SKILL.md) |"));
    let composer = fs::read_to_string(root.join("composer.json")).unwrap();
    assert!(!composer.contains("git-history-exposure-audit/scripts/history-scan.sh"));
    let result = Command::new(bin("ai-team"))
        .current_dir(root)
        .args(["gate-context", "--skill", "git-history-exposure-audit"])
        .output()
        .unwrap();
    let gate: serde_json::Value = serde_json::from_slice(&success(result)).unwrap();
    assert_eq!(gate["domains"], serde_json::json!(["security"]));
}

#[test]
fn history_audit_rejects_foreign_hosts_before_a_lookup() {
    let dir = tempfile::tempdir().unwrap();
    let result = policy(
        dir.path(),
        &["history-scan", "full", "--repo", "github.example/o/r"],
    );
    assert_eq!(result.status.code(), Some(4));
    assert!(result.stdout.is_empty());
    assert!(String::from_utf8_lossy(&result.stderr).contains("<owner>/<repo> on github.com"));
    assert_eq!(fs::read_dir(dir.path()).unwrap().count(), 0);
}

#[test]
fn history_range_uses_only_local_git_reads() {
    let tmp = tempfile::tempdir().unwrap();
    let dir = tmp.path();
    let tools = tempfile::tempdir().unwrap();
    let probe = tools.path().join("probe.rs");
    fs::write(&probe,r#"
use std::{env,fs,process::Command,os::unix::process::CommandExt};
fn main() {
    let args: Vec<_> = env::args().skip(1).collect();
    if std::path::Path::new(&env::args_os().next().unwrap()).file_name() != Some(std::ffi::OsStr::new("git")) ||
        args.iter().any(|a|matches!(a.as_str(),"clone"|"fetch"|"ls-remote")) {
        fs::write("unexpected", env::args().next().unwrap()).unwrap();
        std::process::exit(1);
    }
    panic!("{}", Command::new(env::var_os("REAL_GIT").unwrap()).args(args).exec());
}
"#).unwrap();
    let proxy = tools.path().join("git");
    success(
        Command::new("rustc")
            .arg(&probe)
            .arg("-o")
            .arg(&proxy)
            .output()
            .unwrap(),
    );
    for name in ["gh", "curl"] {
        symlink(&proxy, tools.path().join(name)).unwrap();
    }
    let real_git = std::env::split_paths(&std::env::var_os("PATH").unwrap())
        .map(|dir| dir.join("git"))
        .find(|path| path.is_file())
        .unwrap();
    git(dir, &["init", "-q", "-b", "main"]);
    git(dir, &["commit", "--allow-empty", "-qm", "root"]);
    let base = git(dir, &["rev-parse", "HEAD"]);
    write(dir, ".env", "fixture");
    git(dir, &["add", "-f", ".env"]);
    git(dir, &["commit", "-qm", "added"]);
    git(dir, &["rm", ".env"]);
    git(dir, &["commit", "-qm", "removed"]);
    let head = git(dir, &["rev-parse", "HEAD"]);
    let out = Command::new(bin("ai-agent-policy"))
        .current_dir(dir)
        .env_clear()
        .env("PATH", tools.path())
        .env("REAL_GIT", real_git)
        .args(["history-scan", "range", "--base", &base, "--head", &head])
        .output()
        .unwrap();
    assert!(
        !dir.join("unexpected").exists(),
        "{:?}",
        fs::read_to_string(dir.join("unexpected"))
    );
    assert_eq!(out.status.code(), Some(5), "{out:?}");
    let report = String::from_utf8(out.stdout).unwrap();
    assert!(report.contains("commits: 2\n"));
    assert!(report.contains("sensitive-file\tenv-file\tpath"));
}

#[test]
fn history_range_checks_the_tracked_package_without_private_memory() {
    let source = super::common::root();
    let files = success(
        Command::new("git")
            .current_dir(&source)
            .args(["ls-files", "-s", "-z", "--", ".", ":!docs/memory/**"])
            .output()
            .unwrap(),
    );
    assert!(!files.is_empty());
    let objects = git(
        &source,
        &[
            "rev-parse",
            "--path-format=absolute",
            "--git-path",
            "objects",
        ],
    );
    let temp = tempfile::tempdir().unwrap();
    let repo = temp.path();
    git(repo, &["init", "--template=", "-q", "-b", "main"]);
    write(
        repo,
        ".git/objects/info/alternates",
        &format!("{objects}\n"),
    );
    git(repo, &["commit", "--allow-empty", "-qm", "root"]);
    let base = git(repo, &["rev-parse", "HEAD"]);
    success(invoke(
        Command::new("git")
            .current_dir(repo)
            .args(["update-index", "-z", "--index-info"]),
        &files,
    ));
    git(repo, &["commit", "-qm", "package"]);
    let head = git(repo, &["rev-parse", "HEAD"]);
    let output = policy(
        repo,
        &["history-scan", "range", "--base", &base, "--head", &head],
    );
    let report = String::from_utf8(success(output)).unwrap();
    assert!(report.contains("summary: findings=0 status=clean"));
}

#[test]
fn tinker_author_trust_uses_shared_write_access() {
    use serde_json::json;
    for (association, expected) in [
        (json!("COLLABORATOR"), true),
        (json!("CONTRIBUTOR"), false),
        (json!("MEMBER"), true),
        (json!(null), false),
        (json!("NONE"), false),
        (json!("OWNER"), true),
    ] {
        let input = json!({"authorAssociation": association}).to_string();
        let out = success(invoke(
            Command::new(bin("ai-review-engine")).args(["issue-links", "write-access"]),
            input.as_bytes(),
        ));
        assert_eq!(
            String::from_utf8(out).unwrap().trim(),
            expected.to_string(),
            "{input}"
        );
    }
}
