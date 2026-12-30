use super::*;

#[test]
fn redesign_routes_once_before_implementation_at_every_tier() {
    let plan = |args: &[&str]| {
        json(&success(
            Command::new(bin("ai-team"))
                .arg("route")
                .args(args)
                .output()
                .unwrap(),
        ))
    };
    for tier in ["FAST", "STANDARD", "CRITICAL"] {
        let result = plan(&["--tier", tier, "--redesign"]);
        let roles: Vec<_> = result["stages"]
            .as_array()
            .unwrap()
            .iter()
            .filter_map(|s| Some((s["role"].as_str()?, s["mode"].as_str()?)))
            .collect();
        assert_eq!(
            &roles[..2],
            &[
                ("michelangelo", "redesign"),
                ("donatello", "implementation")
            ]
        );
        assert_eq!(
            roles
                .iter()
                .filter(|(role, _)| *role == "michelangelo")
                .count(),
            1
        );
    }
    assert!(
        !plan(&[
            "--tier",
            "STANDARD",
            "--escalated-from",
            "FAST",
            "--redesign"
        ])
        .to_string()
        .contains("michelangelo")
    );
}

#[test]
fn review_tier_is_preserved_in_every_round() {
    for (arguments, expected) in [
        ("--tier CRITICAL", "escalated"),
        ("--tier CRITICAL --hotfix", "escalated"),
        ("--tier FAST", "default"),
        ("--tier CRITICAL --escalated-from STANDARD", "escalated"),
        ("--tier STANDARD", "default"),
        ("--tier FAST --thorough", "escalated"),
    ] {
        let plan = json(&success(
            Command::new(bin("ai-team"))
                .arg("route")
                .args(arguments.split_whitespace())
                .output()
                .unwrap(),
        ));
        assert_eq!(plan["loop_model_tier"], expected, "{arguments}");
    }
}

#[test]
fn the_installed_route_scenarios_cover_escalation_and_deterministic_stages() {
    let output = success(
        Command::new(bin("ai-team"))
            .arg("verify-routes")
            .output()
            .unwrap(),
    );
    let proof = String::from_utf8(output).unwrap();
    assert_eq!(
        proof
            .lines()
            .filter(|line| line.starts_with("ok    "))
            .count(),
        34
    );
    for phrase in [
        "FAST runs one agent and validates deterministically",
        "CRITICAL escalates every fix and review round from round 1",
        "STANDARD keeps the fix and review rounds at the default tier",
        "FAST keeps the fix and review rounds at the default tier",
        "a declared HOTFIX never lowers the CRITICAL loop tier",
        "STANDARD adds the review at the default model tier",
        "CRITICAL escalates the model and validates before review",
        "CRITICAL with a security question analyses first",
        "runtime acceptance adds raphael on CRITICAL",
        "runtime acceptance adds raphael on FAST",
        "runtime acceptance adds raphael on STANDARD",
        "--thorough runs the full pipeline over a FAST verdict",
        "no tracker means no reporting stage to run",
        "FAST escalated to STANDARD owes the review",
        "FAST escalated to CRITICAL owes both validations and the review",
        "a tier cannot be lowered by re-classification",
        "an escalation never replays the acceptance pass",
        "deterministic_validation",
        "deterministic_classification",
        "deterministic_reporting",
    ] {
        assert!(proof.contains(phrase), "{phrase}");
    }
}

#[test]
fn deterministic_handoffs_use_installed_tools_in_ci() {
    let guide = read("AGENTS.md");
    assert!(guide.contains("Deterministic work is not an LLM's job."));
    assert!(guide.contains("a green verdict needs no session"));
    let ci = read(".github/workflows/pr.yml");
    assert!(
        ci.contains("cargo test --locked --manifest-path tests/native/Cargo.toml --test handoffs")
    );
    assert!(ci.contains("rustc --edition 2024 --test tests/Installer/planning.rs"));
    let manifest = read("composer.json");
    for name in ["memory-read", "run-gate", "verify-gate"] {
        let old = format!("commands/_shared/{name}.sh");
        assert!(!root().join(&old).try_exists().unwrap() && !manifest.contains(&old));
    }
}

#[test]
fn emergency_routing_preserves_the_tier_validation_and_reviewer() {
    let verified = success(
        Command::new(bin("ai-team"))
            .arg("verify-routes")
            .output()
            .unwrap(),
    );
    let proof = String::from_utf8(verified).unwrap();
    assert!(proof.contains("--hotfix") && proof.contains("review_hotfix"));
    for tier in ["STANDARD", "CRITICAL"] {
        let route = |hotfix: bool| {
            let mut command = Command::new(bin("ai-team"));
            command.args(["route", "--tier", tier]);
            if hotfix {
                command.arg("--hotfix");
            }
            let plan = json(&success(command.output().unwrap()));
            assert_eq!(plan["tier"], tier);
            assert_eq!(plan["hotfix"], hotfix);
            plan["stages"]
                .as_array()
                .unwrap()
                .iter()
                .map(|stage| {
                    (
                        stage["type"].clone(),
                        stage["role"].clone(),
                        stage["mode"].clone(),
                    )
                })
                .collect::<Vec<_>>()
        };
        let mut expected = route(false);
        assert!(
            expected
                .iter()
                .any(|(kind, _, _)| kind == "deterministic_validation")
        );
        let reviewer = expected
            .iter_mut()
            .find(|(_, role, mode)| role == "leonardo" && mode == "review")
            .unwrap();
        reviewer.2 = json!("review_hotfix");
        assert_eq!(route(true), expected);
    }
}

#[test]
fn approved_designs_route_to_implementation_review_and_acceptance_on_every_tier() {
    for tier in ["FAST", "STANDARD", "CRITICAL"] {
        let output = Command::new(bin("ai-team"))
            .args([
                "route",
                "--tier",
                tier,
                "--runtime-acceptance",
                "--thorough",
                "--tracker",
                "no",
            ])
            .output()
            .unwrap();
        assert!(
            output.status.success(),
            "{tier}: {}",
            String::from_utf8_lossy(&output.stderr)
        );
        let plan = json(&output.stdout);
        let roles: Vec<_> = plan["stages"]
            .as_array()
            .unwrap()
            .iter()
            .filter_map(|stage| stage["role"].as_str())
            .collect();
        assert!(!roles.contains(&"michelangelo"), "{tier}");
        for role in ["donatello", "leonardo", "raphael"] {
            assert!(roles.contains(&role), "{tier} missing {role}");
        }
    }
}

#[test]
fn prevention_proposals_use_the_installed_team_cli_only() {
    let legacy = "commands/_shared/propose-prevention.sh";
    assert!(!root().join(legacy).try_exists().unwrap());
    assert!(!read("composer.json").contains(legacy));
    for command in ["propose-prevention", "promote-learning"] {
        let help = success(invoke(
            Command::new(bin("ai-team")).args([command, "--help"]),
            b"",
        ));
        assert!(
            String::from_utf8(help)
                .unwrap()
                .contains(&format!("ai-team {command}"))
        );
    }
}

fn read(path: &str) -> String {
    fs::read_to_string(root().join(path)).unwrap()
}

fn job<'a>(workflow: &'a str, name: &str) -> &'a str {
    let rest = workflow.split_once(&format!("\n  {name}:\n")).unwrap().1;
    let end = rest
        .split_inclusive('\n')
        .take_while(|line| line.trim().is_empty() || line.starts_with("    "))
        .map(str::len)
        .sum::<usize>();
    &rest[..end]
}

#[test]
fn the_two_project_checkers_have_matching_local_and_ci_versions() {
    let workflow = read(".github/workflows/pr.yml");
    let package = json(read("composer.json").as_bytes());
    let scripts = &package["scripts"];
    let installer = read("scripts/components/src/main.rs");
    let pin = installer
        .split_once("\"ai-team\", \"")
        .unwrap()
        .1
        .split_once('"')
        .unwrap()
        .0;
    assert_eq!(pin.len(), 40);
    assert!(
        pin.bytes()
            .all(|b| b.is_ascii_hexdigit() && !b.is_ascii_uppercase())
    );
    assert!(installer.contains("--project-tools"));
    let ignored = read(".gitattributes");
    let excluded = package["archive"]["exclude"].as_array().unwrap();
    for path in [
        "/.tools",
        "/skill-checker.yaml",
        "/instruction-checker.toml",
    ] {
        assert!(ignored.contains(&format!("{path} export-ignore")));
        assert!(excluded.contains(&json!(path)));
    }
    assert!(!ignored.contains("/scripts/components/src/main.rs export-ignore"));
    assert!(!excluded.contains(&json!("/scripts/components/src/main.rs")));
    assert!(
        !scripts["fix"]
            .as_array()
            .unwrap()
            .contains(&json!("@skill-check-fix"))
    );
    for (id, script, tool, version, command) in [
        (
            "skill-checker",
            "skill-check",
            "skill-checker",
            "0.1.0",
            "./.tools/skill-checker check --config skill-checker.yaml --fail-on warning --format github skills/",
        ),
        (
            "instruction-checker",
            "instruction-check",
            "ai-instruction-checker",
            "0.2.0",
            "./.tools/ai-instruction-checker check . --config instruction-checker.toml --fail-on warning --format github",
        ),
    ] {
        let ci = job(&workflow, id);
        let install = format!("~/.local/bin/ai-team project-tools {tool}");
        let verify = format!(r#"test "$(./.tools/{tool} --version)" = "{tool} {version}""#);
        assert!(
            scripts["check"]
                .as_array()
                .unwrap()
                .contains(&json!(format!("@{script}")))
        );
        assert_eq!(scripts[script][0], format!("{install} --ensure"));
        assert!(
            scripts[script][1]
                .as_str()
                .unwrap()
                .starts_with(&format!("{verify} ||"))
        );
        assert!(
            scripts[script]
                .as_array()
                .unwrap()
                .contains(&json!(command))
        );
        for step in [
            "cargo run --locked --manifest-path scripts/components/Cargo.toml",
            &install,
            &verify,
            command,
        ] {
            assert!(
                ci.lines().any(|line| line.trim() == format!("run: {step}")),
                "{id} {step}"
            );
        }
        for forbidden in ["setup-node", "setup-php", "npm", "continue-on-error"] {
            assert!(!ci.contains(forbidden));
        }
        let tools = read(".tools/.gitignore");
        for suffix in ["", ".exe"] {
            assert!(tools.lines().any(|line| line == format!("/{tool}{suffix}")));
        }
    }
}

#[test]
fn shell_checks_propagate_failure_and_each_shard_runs_the_tracked_owner() {
    let package = json(read("composer.json").as_bytes());
    let scripts = &package["scripts"];
    let workflow = read(".github/workflows/pr.yml");
    for key in ["@shellcheck", "@shell-self-tests"] {
        assert!(scripts["check"].as_array().unwrap().contains(&json!(key)));
    }
    let lint = scripts["shellcheck"]
        .as_array()
        .unwrap()
        .iter()
        .map(|line| line.as_str().unwrap())
        .collect::<Vec<_>>()
        .join("\n");
    for term in [
        "if ! command -v shellcheck",
        "git ls-files -z '*.sh'",
        "shellcheck -x -P SCRIPTDIR",
    ] {
        assert!(lint.contains(term));
    }
    assert!(!lint.contains("|| echo"));
    let check = job(&workflow, "shellcheck");
    assert!(check.contains("shellcheck --version") && check.contains("composer shellcheck"));
    let run = scripts["shell-self-tests"]
        .as_array()
        .unwrap()
        .last()
        .unwrap()
        .as_str()
        .unwrap();
    assert!(run.contains("~/.local/bin/ai-team self-tests "));
    assert!(run.contains("--durations scripts/shell-self-test-durations.txt"));
    assert!(!run.contains(" skills/_shared/scan-attachments.sh"));
    assert!(
        read("tests/Installer/planning.rs")
            .contains("github_repository_access_is_verified_before_writes")
    );
    assert_eq!(
        run.split_whitespace()
            .filter(|arg| *arg == "skills/laravel-public-files-audit/scripts/public-files-scan.sh")
            .count(),
        1
    );
    assert!(job(&workflow, "shell-tests").contains(&format!("run: {run}")));
    assert!(job(&workflow, "shell-result").contains("test \"$RESULT\" = success"));
    assert!(
        read("tests/native/tests/handoffs/policy.rs").contains("policy(dir, &[\"self-test\"])")
    );
}

#[test]
fn long_composer_commands_disable_timeouts_and_keep_worker_flags() {
    let package = json(read("composer.json").as_bytes());
    let scripts = &package["scripts"];
    for script in [
        "coverage",
        "shell-self-tests",
        "test:coverage",
        "test-redundancy",
        "test-redundancy:check",
        "test-redundancy:map",
        "test-redundancy:verify",
    ] {
        assert_eq!(
            scripts[script][0], "Composer\\Config::disableProcessTimeout",
            "{script}"
        );
    }
    for script in ["coverage", "test:coverage"] {
        let line = scripts[script]
            .as_array()
            .unwrap()
            .last()
            .unwrap()
            .as_str()
            .unwrap();
        for flag in [
            "vendor/bin/pest --parallel",
            r#"--passthru-php="-d pcov.enabled=1 -d pcov.directory=src -d pcov.exclude=~tests~ -d xdebug.mode=off""#,
            "--coverage tests",
            "--min=100",
        ] {
            assert!(line.contains(flag), "{script} {flag}");
        }
    }
}

#[test]
fn project_guidance_agrees_on_pre_push_fixers() {
    for (path, phrase) in [
        (
            "docs/installation.md",
            "(the `pr-gate` fixers run before a push through `~/.local/share/ai-olympus/bin/ai-quality-gate olympus-run --exclusive` with `--resource cpu` instead, because a fixer rewrite fails `--tier pr`)",
        ),
        ("docs/installation.md", "\"pr-gate\": [\"composer fix\"]"),
        (
            "CLAUDE.md",
            "The pre-push gate runs the `pr-gate` fixers on every repository",
        ),
        (
            "AGENTS.md",
            "- Before each push run the `pr-gate` fixers on every repository",
        ),
        ("CHANGELOG.md", "(#555)"),
    ] {
        assert!(read(path).contains(phrase), "{path}");
    }
}

#[test]
fn the_project_uses_ci_regardless_of_visibility() {
    let claude = read("CLAUDE.md");
    assert!(claude.contains("It is never required before a push: this repository has CI, so CI is the check after a push."));
    for doc in [claude, read("AGENTS.md")] {
        assert!(doc.contains("On a repository with CI no local pre-push gate runs"));
        assert!(!doc.contains("public on GitHub"));
    }
    assert!(read("docs/installation.md").contains("Checkers and tests stay with CI and the pre-merge gate on a repository with CI (a `.yml` or `.yaml` workflow under `.github/workflows/` on the default branch)"));
}

#[test]
fn restored_krang_fits_the_review_budget_and_keeps_specialist_ownership() {
    let instructions = read("commands/_shared/krang-workflow.inc");
    assert!(instructions.len() < 135_000, "{} bytes", instructions.len());
    for statement in [
        "Leonardo owns technical review and security analysis",
        "Donatello implements and validates",
        "Only April publishes.",
        "decide whether the reviewed change fulfills it",
        "wait for their evidence",
    ] {
        assert!(instructions.contains(statement), "{statement}");
    }
}
