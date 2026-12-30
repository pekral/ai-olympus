use super::*;
#[test]
fn delegated_security_requires_exact_revision_evidence() {
    let check = |input: &str, expected: i32| {
        let out = invoke(
            Command::new(bin("ai-review-engine")).arg("security-delivery"),
            input.as_bytes(),
        );
        assert_eq!(out.status.code(), Some(expected), "{input} {out:?}");
    };
    for bad in ["", "not json", r#""0 Critical""#] {
        check(bad, 3);
    }
    check(&json!({"summary":"0 Critical · 0 Moderate"}).to_string(), 0);
    let summary = "0 Critical · security: owned by leonardo";
    let a = "a1".repeat(20);
    let b = "b2".repeat(20);
    for (owner, sha) in [
        (summary, &a),
        ("0 Critical · security: owned by review", &b),
    ] {
        check(
            &json!({"summary":owner,"head_sha":sha,"delivered_sha":sha}).to_string(),
            0,
        );
    }
    for value in [
        json!(b),
        json!(format!("{a}\n")),
        json!("g1".repeat(20)),
        json!("A1".repeat(20)),
        json!(["a1"]),
        Value::Null,
        json!("a1".repeat(4)),
    ] {
        check(
            &json!({"summary":summary,"head_sha":a,"delivered_sha":value}).to_string(),
            3,
        );
    }
    for record in [
        json!({"summary":"","head_sha":a,"delivered_sha":a}),
        json!({"summary":summary,"head_sha":a}),
        json!({"summary":summary,"delivered_sha":a}),
        json!({"summary":summary,"head_sha":"a1".repeat(4),"delivered_sha":"a1".repeat(4)}),
        json!({"summary":summary,"head_date":"2026-05-28T12:00:00Z","delivered_date":"2026-05-28T14:00:00Z"}),
        json!({"summary":"security: owned by leonardo","head_sha":"a".repeat(40),"delivered_sha":"b".repeat(40),"head_date":"2025-01-01","delivered_date":"2025-01-01"}),
    ] {
        check(&record.to_string(), 3);
    }
}

const STATE: &str = ".codex/run/review.json";
struct Review(tempfile::TempDir);
impl Review {
    fn new(cap: Option<u64>, no_ci: bool) -> Self {
        let dir = tempfile::tempdir().unwrap();
        let project = dir.path();
        fs::create_dir_all(project.join(".codex/run")).unwrap();
        let manifest = match cap {
            Some(n) => json!({"extra":{"ai-olympus":{"review":{"max-iterations":n}}}}),
            None => json!({}),
        };
        fs::write(project.join("composer.json"), manifest.to_string()).unwrap();
        fs::write(project.join("changes"), "src/example.rs\n").unwrap();
        for args in [
            &["init", "-q", "-b", "main"][..],
            &["add", "composer.json"],
            &["commit", "-qm", "fixture"],
            &["update-ref", "refs/remotes/origin/main", "HEAD"],
            &[
                "symbolic-ref",
                "refs/remotes/origin/HEAD",
                "refs/remotes/origin/main",
            ],
        ] {
            git(project, args);
        }
        let review = Self(dir);
        let mut args = vec!["--repo", "fixture/shop", "--pr", "7"];
        if no_ci {
            args.push("--no-ci");
        }
        let init = review.ok("init", &args, "");
        assert_eq!(
            init["max_iterations"],
            cap.unwrap_or(if no_ci { 3 } else { 2 })
        );
        assert_eq!(init["resumed"], false);
        review
    }
    fn run(&self, action: &str, args: &[&str], input: &str) -> std::process::Output {
        self.run_at(STATE, action, args, input)
    }
    fn run_at(&self, path: &str, action: &str, args: &[&str], input: &str) -> std::process::Output {
        use std::io::{Seek, Write};

        // Invalid flags and state can be rejected before the engine reads stdin.
        let mut stdin = tempfile::tempfile().unwrap();
        stdin.write_all(input.as_bytes()).unwrap();
        stdin.rewind().unwrap();
        Command::new(bin("ai-review-engine"))
            .current_dir(self.0.path())
            .args(["review-state", action, "--state", path])
            .args(args)
            .stdin(stdin)
            .output()
            .unwrap()
    }
    fn ok(&self, action: &str, args: &[&str], input: &str) -> Value {
        json(&success(self.run(action, args, input)))
    }
    fn rejected(&self, action: &str, args: &[&str], input: &str, code: Option<i32>) {
        let path = self.0.path().join(STATE);
        let before = fs::read(&path).unwrap();
        let out = self.run(action, args, input);
        assert!(!out.status.success(), "{out:?}");
        if code.is_some() {
            assert_eq!(out.status.code(), code, "{out:?}");
        }
        assert_eq!(fs::read(path).unwrap(), before);
    }
    fn state(&self) -> Value {
        json(&fs::read(self.0.path().join(STATE)).unwrap())
    }
    fn record(&self, report: &str) -> Value {
        self.ok(
            "record",
            &[
                "--skills",
                ".",
                "--input",
                "-",
                "--changed-files",
                "changes",
            ],
            report,
        )
    }
    fn late(&self, report: &str) -> Value {
        self.ok("late", &["--input", "-"], report)
    }
}

fn report(revision: char, finding: bool) -> String {
    let hash = revision.to_string().repeat(40);
    let (status, count) = if finding {
        ("needs-fix", 1)
    } else {
        ("clean", 0)
    };
    let body = if finding {
        r#"## Findings

### 🔴 Critical 1. Duplicate update

- **Location:** `src/example.rs:42`
- **Rule:** `@rules/code-review/core-analysis.md#structure`
- **Provenance:** `regression — introduced in this revision`
- **Impact:** The update runs twice.
- **Evidence:** logic-trace — both branches update the record.
- **Faulty Example:** Both paths write.
- **Expected behavior:** One update.
- **Test hint:** Count the writes.
- **Suggested fix:** Use one shared update.
"#
    } else {
        "## TL;DR\n\n- Fixed.\n"
    };
    format!(
        "# Code Review\n\n**Status:** {status}\n**Counts:** Critical {count} · Moderate 0\n**Reviewed revision:** {hash}\n**Last updated:** 2026-10-04T10:00:00Z\n\n{body}"
    )
}

#[test]
fn late_report_reopens_the_last_round_once_without_claiming_unproven_evidence() {
    let review = Review::new(Some(1), true);
    let clean = report('1', false);
    let late = report('1', true);
    let input = ["--input", "-"];
    review.rejected("late", &input, &late, Some(4));
    assert_eq!(review.record(&clean)["verdict"], "converged");
    for invalid in [clean, report('2', true)] {
        review.rejected("late", &input, &invalid, Some(4));
    }
    for _ in 0..2 {
        let result = review.late(&late);
        assert_eq!(result["verdict"], "security-round");
        assert_eq!(result["counts"]["security_blocking"], 1);
        let state = review.state();
        assert_eq!(state["iteration"], 1);
        assert_eq!(state["rounds"][0]["new"], 1);
        assert_eq!(state["findings"].as_array().unwrap().len(), 1);
        let row = &state["findings"][0];
        assert_eq!(row["security"], true);
        assert_eq!(row["splinter_provenance"], "splinter");
        assert_eq!(row["security_assessment"], "unknown");
        for key in ["s1", "s2", "s3"] {
            assert_eq!(row[key], json!({"result":"unknown","evidence":null}));
        }
    }
    assert_eq!(review.record(&report('2', false))["verdict"], "converged");
    review.rejected("late", &input, &late, Some(4));
}

#[test]
fn second_round_records_a_new_non_security_moderate() {
    let review = Review::new(Some(4), false);
    assert_eq!(review.record(&report('1', true))["verdict"], "continue");
    fs::write(
        review.0.path().join("changes"),
        "src/example.rs\nsrc/second.rs\n",
    )
    .unwrap();
    let moderate = report('2', true)
        .replace("Critical 1 · Moderate 0", "Critical 0 · Moderate 1")
        .replace("🔴 Critical 1.", "🟡 Moderate 1.")
        .replace("src/example.rs:42", "src/second.rs:55")
        .replace("Duplicate update", "Missed update");
    let result = review.record(&moderate);
    assert_eq!(result["verdict"], "continue", "{result}");
    assert_eq!(result["counts"]["remaining_blocking"], 1, "{result}");
    let state = review.state();
    let rows = state["findings"].as_array().unwrap();
    assert_eq!(rows.len(), 2);
    let row = rows
        .iter()
        .find(|row| row["description"] == "Missed update")
        .unwrap_or_else(|| panic!("{state}"));
    assert_eq!(row["security"], false);
    assert_eq!(row["severity"], "medium");
}

#[test]
fn linked_context_projects_author_trust_and_bounds_cycles() {
    let tmp = tempfile::tempdir().unwrap();
    let dir = tmp.path();
    let tools = dir.join(".local/bin");
    fs::create_dir_all(&tools).unwrap();
    let stub = dir.join("stub.rs");
    fs::write(
        &stub,
        r#"fn main(){
let args=std::env::args().skip(1).collect::<Vec<_>>();
assert!(matches!(args[0].as_str(),"github-load"|"jira-load"));
assert!(matches!(args[1].as_str(),"root"|"child"));
print!("{}",std::fs::read_to_string(&args[1]).unwrap());
}"#,
    )
    .unwrap();
    success(
        Command::new("rustc")
            .arg(&stub)
            .arg("-o")
            .arg(tools.join("ai-team"))
            .output()
            .unwrap(),
    );
    let first = json!({"comments":[{"body":"Visible","visibility":"role"}],"descriptionAssignmentText":"Current","descriptionOriginalText":"Original","descriptionText":"Full","key":"root","kind":"issue","linkedIssues":[{"url":"child"}],"mentionedKeys":["child"],"number":1,"summary":"Root","title":"Root","url":"root"});
    let second = json!({"authorAssociation":"OWNER","comments":[{"body":"https://related.example/path"}],"descriptionTrusted":true,"key":"child","kind":"issue","linkedIssues":[{"url":"root"}],"mentionedKeys":["root"],"number":2,"summary":"Linked item","title":"Linked item"});
    for (name, doc) in [("root", first), ("child", second)] {
        fs::write(dir.join(name), serde_json::to_string_pretty(&doc).unwrap()).unwrap();
    }
    for tracker in ["jira", "github"] {
        let render = |depth: &str, max: &str| {
            String::from_utf8(success(
                Command::new(bin("ai-team"))
                    .current_dir(dir)
                    .env_clear()
                    .env("HOME", dir)
                    .env("PATH", &tools)
                    .env("GITHUB_CONTEXT_DEPTH", depth)
                    .env("JIRA_CONTEXT_DEPTH", depth)
                    .env("GITHUB_CONTEXT_MAX_ITEMS", max)
                    .env("JIRA_CONTEXT_MAX_ISSUES", max)
                    .args(["issue-context", tracker, "native", "root"])
                    .output()
                    .unwrap(),
            ))
            .unwrap()
        };
        let brief = render("3", "25");
        assert_eq!(brief.matches("Linked item").count(), 1, "{brief}");
        assert!(brief.contains("Generated by `ai-team issue-context`"));
        assert!(brief.contains("- https://related.example/path"));
        if tracker == "github" {
            assert!(brief.contains("## ISSUE #2 — Linked item"));
            assert!(
                brief.contains("Author association:** unknown")
                    && brief.contains("Author association:** OWNER")
            );
            assert!(!brief.contains("Assignees:"));
        } else {
            assert!(brief.contains("## child — Linked item"));
            assert!(
                brief.contains("Description by the operator account:** no")
                    && brief.contains("Description by the operator account:** yes")
            );
        }
        for (depth, max) in [("0", "25"), ("1", "1")] {
            assert!(!render(depth, max).contains("Linked item"));
        }
    }
}
#[test]
fn review_config_uses_the_default_branch_even_after_resume() {
    let docs = fs::read_to_string(root().join("docs/agents.md")).unwrap();
    assert!(
        docs.contains("`maxIterations` from the manifest key `review.max-iterations`, default 2")
    );
    assert!(!docs.contains("maxIterations = 3"));
    assert!(!docs.contains("Round 3 — the deferral boundary"));
    let review = Review::new(None, false);
    let args = ["--repo", "fixture/shop", "--pr", "7"];
    let dir = review.0.path();
    let manifest = |cap: Value, threshold: &str| {
        let config = json!({"review":{"max-iterations":cap,"blocking-threshold":threshold}});
        fs::write(
            dir.join("composer.json"),
            json!({"extra":{"ai-olympus":config}}).to_string(),
        )
        .unwrap();
    };
    let resume = || review.ok("init", &args, "");
    manifest(json!(10), "low");
    let status = resume();
    assert_eq!(status["max_iterations"], 2);
    assert_eq!(status["blocking_threshold"], "critical");
    for (cap, expected) in [
        (json!(1), 1),
        (json!(10), 10),
        (json!(11), 2),
        (json!(0), 2),
        (json!(-1), 2),
        (json!(2.5), 2),
        (json!("4"), 2),
        (json!(true), 2),
    ] {
        manifest(cap, "high");
        git(dir, &["add", "composer.json"]);
        git(dir, &["commit", "-qm", "Trusted manifest"]);
        git(dir, &["update-ref", "refs/remotes/origin/main", "HEAD"]);
        manifest(json!(8), "low");
        let status = resume();
        assert_eq!(status["max_iterations"], expected);
        assert_eq!(status["blocking_threshold"], "high");
    }
    review.record(&report('a', true));
    let before = review.state();
    let status = resume();
    assert_eq!(status["resumed"], true);
    assert_eq!(status["iteration"], 1);
    assert_eq!(review.state(), before);
    review.rejected("init", &["--repo", "fixture/shop", "--pr", "8"], "", None);
    for corrupt in [
        "{".to_owned(),
        {
            let mut state = before.clone();
            state["iteration"] = json!(0);
            state.to_string()
        },
        {
            let mut state = before.clone();
            state["rounds"] = json!([]);
            state["status"] = json!("converged");
            state.to_string()
        },
    ] {
        fs::write(dir.join(STATE), corrupt).unwrap();
        review.rejected("init", &args, "", None);
        review.rejected("evaluate", &["--skills", "."], "", None);
    }
}

#[test]
fn dismissal_reloads_the_human_rejection_for_this_exact_finding() {
    let review = Review::new(Some(5), false);
    let dir = review.0.path();
    let tools = dir.join(".local/bin");
    fs::create_dir_all(&tools).unwrap();
    symlink(bin("ai-agent-policy"), tools.join("ai-agent-policy")).unwrap();
    fs::write(
        dir.join("origins"),
        success(
            Command::new(bin("ai-team"))
                .arg("security-view")
                .output()
                .unwrap(),
        ),
    )
    .unwrap();
    fs::write(dir.join("fixture.rs"), r#"fn main() {
        if std::env::args().nth(1).as_deref()==Some("security-view"){
            print!("{}",std::fs::read_to_string("origins").unwrap());
            return;
        }
        assert_eq!(std::env::args().skip(1).collect::<Vec<_>>(),["github-load","https://github.com/fixture/shop/pull/7"]);
        println!("{}",std::fs::read_to_string("pr.json").unwrap());
    }"#).unwrap();
    success(
        Command::new("rustc")
            .current_dir(dir)
            .args(["fixture.rs", "-o", ".local/bin/ai-team"])
            .output()
            .unwrap(),
    );
    let moderate = report('1', true)
        .replace("Critical 1 · Moderate 0", "Critical 0 · Moderate 1")
        .replace("🔴 Critical 1.", "🟡 Moderate 1.");
    review.record(&moderate);
    let before = review.state();
    let id = before["findings"][0]["finding_id"].as_str().unwrap();
    let url = "https://github.com/fixture/shop/pull/7#issuecomment-42";
    let args = ["--finding", id, "--comment", url];
    let dismiss = |rows: Value, number: u64, extra: &[&str]| {
        fs::write(dir.join("pr.json"),json!({"kind":"pr","number":number,"repo":{"nameWithOwner":"fixture/shop"},"comments":rows}).to_string()).unwrap();
        Command::new(bin("ai-review-engine"))
            .current_dir(dir)
            .env("HOME", dir)
            .args(["review-state", "dismiss", "--state", STATE])
            .args(args)
            .args(extra)
            .output()
            .unwrap()
    };
    let owner = json!({"url":url,"body":format!("Reject {id}"),"authorAssociation":"OWNER"});
    for rows in [
        json!([]),
        json!([owner, owner]),
        json!([{"url":url,"body":id}]),
        json!([{"url":url,"body":id,"authorAssociation":"CONTRIBUTOR"}]),
        json!([{"url":url,"body":"Reject a different finding","authorAssociation":"OWNER"}]),
        json!([{"url":url,"body":format!("<!-- cr-comment:actor=bot --> {id}"),"authorAssociation":"OWNER"}]),
    ] {
        let out = dismiss(rows, 7, &[]);
        assert_eq!(out.status.code(), Some(4), "{out:?}");
        assert_eq!(review.state(), before);
    }
    assert_eq!(dismiss(json!([owner]), 8, &[]).status.code(), Some(4));
    assert!(
        !dismiss(json!([owner]), 7, &["--association", "OWNER"])
            .status
            .success()
    );
    assert_eq!(review.state(), before);
    success(dismiss(json!([owner]), 7, &[]));
    assert_eq!(review.state()["findings"][0]["status"], "dismissed");
    review.record(&moderate.replace(&"1".repeat(40), &"2".repeat(40)));
    let state = review.state();
    assert_eq!(state["findings"][0]["finding_id"], id);
    assert_ne!(state["findings"][0]["status"], "dismissed");
}

#[test]
fn delta_scope_keeps_unseen_blockers_and_requires_full_recheck() {
    let review = Review::new(Some(4), false);
    let dir = review.0.path();
    let scope = |paths: &str| {
        fs::write(dir.join("changes"), paths).unwrap();
        review.ok("scope", &["--changed-files", "changes"], "")
    };
    assert_eq!(scope("src/example.rs\n")["scope"], "full");
    let first = report('1', true);
    let missing = first
        .lines()
        .filter(|l| !l.contains("**Evidence:**"))
        .collect::<Vec<_>>()
        .join("\n");
    review.rejected(
        "record",
        &[
            "--skills",
            ".",
            "--input",
            "-",
            "--changed-files",
            "changes",
        ],
        &missing,
        None,
    );
    review.record(&first);
    let clean = report('2', false);
    let result = scope("src/other.rs\n.\nsrc/other.rs\n");
    assert_eq!(result["scope"], "full");
    assert_eq!(result["delta"]["files"], 1);
    assert!(
        result["reasons"]
            .as_array()
            .unwrap()
            .contains(&json!("open-finding-outside-delta"))
    );
    let limited = scope("src/example.rs\n");
    assert_eq!(limited["scope"], "delta", "{limited}");
    fs::write(dir.join("changes"), "src/other.rs\n").unwrap();
    let carried = review.record(&clean);
    assert_eq!(carried["counts"]["remaining_blocking"], 1, "{carried}");
    assert_eq!(scope("src/other.rs\n")["scope"], "full");
    assert_eq!(review.record(&report('3', false))["verdict"], "converged");
    let sensitive = scope("app/Http/Middleware/Authenticate.php\n");
    assert_eq!(sensitive["scope"], "full", "{sensitive}");
    let capped = Review::new(Some(1), false);
    for rev in ['a', 'b', 'c'] {
        assert_eq!(capped.record(&report(rev, false))["verdict"], "converged");
    }
}

#[test]
fn review_identity_survives_line_moves_and_reopening() {
    let review = Review::new(Some(10), false);
    review.record(&report('1', true));
    let id = review.state()["findings"][0]["finding_id"].clone();
    assert!(id.is_string());
    let moved = report('2', true).replace("src/example.rs:42", "src/example.rs:95");
    review.record(&moved);
    let state = review.state();
    assert_eq!(state["findings"].as_array().unwrap().len(), 1);
    assert_eq!(state["findings"][0]["finding_id"], id);
    assert_eq!(state["rounds"][1]["new"], 0);
    assert_eq!(review.record(&report('3', false))["verdict"], "converged");
    review.record(&report('4', true));
    let reopened = review.state();
    assert_eq!(reopened["findings"][0]["finding_id"], id);
    assert_eq!(reopened["rounds"][3]["new"], 0);
    assert_eq!(reopened["rounds"][3]["reopened"], 1, "{reopened}");
    let other = report('5', true).replace("src/example.rs:42", "src/other.rs:42");
    review.record(&other);
    let state = review.state();
    assert_eq!(state["findings"].as_array().unwrap().len(), 2);
    assert_ne!(state["findings"][1]["finding_id"], id);
}
#[test]
fn known_points_require_an_inspected_snapshot_before_any_decision() {
    let review = Review::new(Some(4), false);
    let first = review.record(&report('1', true));
    assert_eq!(first["counts"]["remaining_blocking"], 1);
    let state = review.state();
    let id = state["findings"][0]["finding_id"].as_str().unwrap();
    let args = [
        "--skills",
        ".",
        "--finding",
        id,
        "--source",
        "DEMO-7",
        "--issue",
        "https://fixture.invalid/browse/DEMO-8",
    ];
    for flags in [
        vec!["--covers", "duplicate update"],
        vec!["--snapshot", "bad", "--covers", "duplicate update"],
        vec!["--inspect", "--covers", "duplicate update"],
        vec!["--inspect", "--owner", "operator"],
        vec!["--inspect", "--referenced-owner"],
        vec!["--reopen"],
    ] {
        review.rejected("known", &[args.as_slice(), &flags].concat(), "", None);
    }
    review.rejected(
        "known",
        &["--skills", ".", "--finding", id, "--reopen"],
        "",
        None,
    );
    review.rejected("known-check", &[], "", Some(1));
    assert_eq!(review.state(), state);
}

#[test]
fn known_point_requires_current_proof_and_reopens_when_the_link_changes() {
    let review = Review::new(Some(5), false);
    let dir = review.0.path();
    let tools = dir.join(".local/bin");
    fs::create_dir_all(&tools).unwrap();
    let git = std::env::split_paths(&std::env::var_os("PATH").unwrap())
        .map(|p| p.join("git"))
        .find(|p| p.is_file())
        .unwrap();
    symlink(git, tools.join("git")).unwrap();
    symlink("/bin/date", tools.join("date")).unwrap();
    symlink(bin("ai-agent-policy"), tools.join("ai-agent-policy")).unwrap();
    fs::write(
        dir.join("origins"),
        success(
            Command::new(bin("ai-team"))
                .arg("security-view")
                .output()
                .unwrap(),
        ),
    )
    .unwrap();
    fs::write(
        dir.join("fixture.rs"),
        r#"fn main() {
        if std::env::args().nth(1).as_deref()==Some("security-view"){
            print!("{}",std::fs::read_to_string("origins").unwrap());
            return;
        }
        let args=std::env::args().skip(1).collect::<Vec<_>>();
        assert_eq!(args[0],"github-load");
        assert_eq!(args[2],"--known-proof");
        let file=match args[1].as_str(){
        "https://github.com/fixture/shop/pull/7"=>"pr.json",
        "https://github.com/fixture/shop/issues/11"=>"task.json",
        "https://github.com/fixture/shop/issues/12"=>"linked.json",
        _=>panic!(),
        };
        println!("{}",std::fs::read_to_string(file).unwrap());
    }"#,
    )
    .unwrap();
    success(
        Command::new("rustc")
            .current_dir(dir)
            .args(["fixture.rs", "-o", ".local/bin/ai-team"])
            .output()
            .unwrap(),
    );
    let moderate = report('1', true)
        .replace("Critical 1 · Moderate 0", "Critical 0 · Moderate 1")
        .replace("🔴 Critical 1.", "🟡 Moderate 1.");
    review.record(&moderate);
    let before = review.state();
    let id = before["findings"][0]["finding_id"].as_str().unwrap();
    let source = "https://github.com/fixture/shop/issues/11";
    let issue = "https://github.com/fixture/shop/issues/12";
    let mut pr = json!({"kind":"pr","number":7,"state":"OPEN","url":"https://github.com/fixture/shop/pull/7","title":"Update","body":"","headRefName":"feature","headRefOid":"1".repeat(40),"baseRefOid":"a".repeat(40),"repo":{"nameWithOwner":"fixture/shop","isPrivate":true},"knownProof":{"repositoryId":"1","pullComplete":true},"closingIssues":[{"url":source}],"commits":[]});
    let task = json!({"kind":"issue","url":source,"linkedIssuesComplete":true,"linkedIssues":[{"url":issue}]});
    let mut linked = json!({"kind":"issue","url":issue,"state":"OPEN","authorAssociation":"OWNER","title":"Duplicate update","body":"Both branches update the record.","updatedAt":"2026-10-04T10:00:00Z","knownProof":{"repositoryId":"1","itemId":"12","authorType":"User","association":"OWNER","bodyTrusted":true}});
    let save = |name: &str, data: &Value| fs::write(dir.join(name), data.to_string()).unwrap();
    save("pr.json", &pr);
    save("task.json", &task);
    save("linked.json", &linked);
    let run = |cmd: &str, args: &[&str]| {
        Command::new(bin("ai-review-engine"))
            .current_dir(dir)
            .env("HOME", dir)
            .env("PATH", &tools)
            .env("GIT_ALLOW_PROTOCOL", "")
            .args(["review-state", cmd, "--state", STATE, "--skills", "."])
            .args(args)
            .output()
            .unwrap()
    };
    let known = |src: &str, url: &str, flags: &[&str]| {
        run(
            "known",
            &[
                &["--finding", id, "--source", src, "--issue", url][..],
                flags,
            ]
            .concat(),
        )
    };
    for (src, url) in [
        (source, "https://github.com/other/shop/issues/12"),
        ("DEMO-1", "https://fixture.invalid/browse/OTHER-2"),
    ] {
        assert!(!known(src, url, &["--inspect"]).status.success());
        assert_eq!(review.state(), before);
    }
    for (field, value) in [
        ("body", json!("Fixes #12")),
        ("title", json!("Closes gh-012")),
        ("headRefName", json!("fix-12")),
        (
            "commits",
            json!([{"messageHeadline":"Update","messageBody":"Resolves https://github.com/fixture/shop/issues/12"}]),
        ),
        (
            "commits",
            json!(vec![json!({"messageHeadline":"x","messageBody":""}); 100]),
        ),
    ] {
        let mut closing = pr.clone();
        closing[field] = value;
        save("pr.json", &closing);
        let refused = known(source, issue, &["--inspect"]);
        assert!(!refused.status.success(), "{field}: {refused:?}");
        assert_eq!(review.state(), before);
    }
    save("pr.json", &pr);
    let proof = json(&success(known(source, issue, &["--inspect"])));
    let digest = proof["digest"].as_str().unwrap();
    let mark = || {
        known(
            source,
            issue,
            &[
                "--covers",
                "The same update runs twice.",
                "--snapshot",
                digest,
            ],
        )
    };
    linked["body"] = json!("Another problem");
    save("linked.json", &linked);
    assert!(!mark().status.success());
    assert_eq!(review.state(), before);
    linked["body"] = json!("Both branches update the record.");
    save("linked.json", &linked);
    success(mark());
    assert_eq!(review.state()["findings"][0]["status"], "known");
    pr["closingIssues"] = json!([{"url":source},{"url":issue}]);
    save("pr.json", &pr);
    let result = json(&success(run("evaluate", &[])));
    assert_eq!(result["counts"]["remaining_blocking"], 1, "{result}");
    assert_ne!(review.state()["findings"][0]["status"], "known");
}
#[test]
fn known_merge_verification_binds_private_state_to_the_exact_pr_and_head() {
    let review = Review::new(None, false);
    let dir = review.0.path();
    let state = dir.join(STATE);
    let pr = "https://github.com/fixture/shop/pull/7";
    let head = "1".repeat(40);
    let verify = |path: &str, url: &str, sha: &str| {
        review.run_at(
            path,
            "known",
            &[
                "--skills",
                ".",
                "--verify",
                "--require-converged",
                "--pr",
                url,
                "--head",
                sha,
            ],
            "",
        )
    };
    review.record(&report('1', false));
    let before = fs::read(&state).unwrap();
    success(verify(STATE, pr, &head));
    assert_eq!(verify(STATE, pr, &"2".repeat(40)).status.code(), Some(4));
    assert_eq!(
        verify(STATE, "https://github.com/fixture/shop/pull/9", &head)
            .status
            .code(),
        Some(3)
    );
    assert_eq!(
        verify(".codex/run/missing.json", pr, &head).status.code(),
        Some(3)
    );
    symlink(&state, dir.join(".codex/run/link.json")).unwrap();
    assert_eq!(
        verify(".codex/run/link.json", pr, &head).status.code(),
        Some(3)
    );
    assert_eq!(fs::read(&state).unwrap(), before);
    git(dir, &["add", "-f", STATE]);
    assert_eq!(verify(STATE, pr, &head).status.code(), Some(3));
    assert_eq!(fs::read(&state).unwrap(), before);
    let open = Review::new(None, false);
    open.record(&report('1', true));
    open.rejected(
        "known",
        &[
            "--skills",
            ".",
            "--verify",
            "--require-converged",
            "--pr",
            pr,
            "--head",
            &head,
        ],
        "",
        Some(4),
    );
}
#[test]
fn cap_decides_the_moderate_before_the_security_round() {
    let cleared = Review::new(Some(1), false);
    cleared.record(&report('1', false));
    assert_eq!(
        cleared.late(&report('1', true))["verdict"],
        "security-round"
    );
    assert_eq!(cleared.record(&report('2', false))["verdict"], "converged");
    assert_eq!(cleared.record(&report('3', false))["verdict"], "converged");
    let changed = Review::new(Some(1), false);
    changed.record(&report('1', false));
    changed.late(&report('1', true));
    let other = report('2', true).replace("src/example.rs", "src/second.rs");
    assert_eq!(changed.record(&other)["verdict"], "fix-round");
    let review = Review::new(Some(1), false);
    let ordinary = report('1', true)
        .replace("Critical 1 · Moderate 0", "Critical 0 · Moderate 1")
        .replace("🔴 Critical 1.", "🟡 Moderate 1.");
    let first = review.record(&ordinary);
    assert_eq!(first["verdict"], "deferral-required", "{first}");
    let security = report('1', true).replace("src/example.rs", "src/security.rs");
    let mixed = review.late(&security);
    assert_eq!(mixed["verdict"], "deferral-required", "{mixed}");
    let state = review.state();
    let find = |file: &str| {
        state["findings"]
            .as_array()
            .unwrap()
            .iter()
            .find(|f| f["file"] == file)
            .unwrap()["finding_id"]
            .as_str()
            .unwrap()
    };
    let defer = |file: &str| {
        review.run(
            "defer",
            &[
                "--finding",
                find(file),
                "--reason",
                "Outside the requested correction",
                "--outside-assignment",
            ],
            "",
        )
    };
    assert!(!defer("src/security.rs").status.success());
    assert_eq!(review.state(), state);
    success(defer("src/example.rs"));
    assert_eq!(
        review.ok("evaluate", &["--skills", "."], "")["verdict"],
        "security-round"
    );
    fs::write(review.0.path().join("changes"), "src/security.rs\n").unwrap();
    assert_eq!(review.record(&report('2', false))["verdict"], "converged");
    let after = review.state();
    assert_eq!(after["rounds"].as_array().unwrap().len(), 2);
    assert_eq!(after["deferrals"].as_array().unwrap().len(), 1, "{after}");
    assert_eq!(after["deferrals"][0]["finding_id"], find("src/example.rs"));
    assert_eq!(after["deferrals"][0]["decision"], "outside-assignment");
}
#[test]
fn delta_depth_requires_a_small_exact_text_change() {
    let review = Review::new(Some(4), false);
    let dir = review.0.path();
    let depth = |paths: &str, stats: &str| {
        fs::write(dir.join("changes"), paths).unwrap();
        fs::write(dir.join("numstat"), stats).unwrap();
        review.ok(
            "scope",
            &["--changed-files", "changes", "--numstat", "numstat"],
            "",
        )
    };
    let file = "src/example.rs";
    let small = "1\t0\tsrc/example.rs\n";
    assert_eq!(depth(file, small)["depth"], "full");
    review.record(&report('1', false));
    for (removed, expected) in [(49, "light"), (50, "light"), (51, "full")] {
        let result = depth(file, &format!("50\t{removed}\t{file}\n"));
        assert_eq!(result["depth"], expected, "{result}");
    }
    for (n, expected) in [(4, "light"), (5, "light"), (6, "full")] {
        let paths = (0..n)
            .map(|i| format!("src/file{i}.rs"))
            .collect::<Vec<_>>();
        let stats = paths
            .iter()
            .map(|p| format!("1\t0\t{p}\n"))
            .collect::<String>();
        assert_eq!(depth(&paths.join("\n"), &stats)["depth"], expected);
    }
    for stats in [
        "",
        "-\t-\tsrc/example.rs",
        "1 0 src/example.rs",
        "1\t0\tother.rs",
        "1\t0\told => src/example.rs",
    ] {
        assert_eq!(depth(file, stats)["depth"], "full", "{stats}");
    }
    assert_eq!(
        review.ok("scope", &["--changed-files", "changes"], "")["depth"],
        "full"
    );
    let path = "app/Http/Middleware/Authenticate.php";
    assert_eq!(depth(path, &format!("1\t0\t{path}"))["depth"], "full");
    review.late(&report('1', true));
    assert_eq!(depth(file, small)["depth"], "full");
}
#[test]
fn post_cap_review_keeps_full_depth_even_on_a_small_delta() {
    let guide = fs::read_to_string(root().join("docs/agents.md")).unwrap();
    for phrase in [
        "fix and review only the listed security findings",
        "the review reports only them and any new Critical",
        "limited to the security findings",
        "limited to them",
    ] {
        assert!(!guide.contains(phrase));
    }
    let review = Review::new(Some(1), false);
    assert_eq!(review.record(&report('1', false))["verdict"], "converged");
    fs::write(review.0.path().join("numstat"), "1\t0\tsrc/example.rs\n").unwrap();
    let result = review.ok(
        "scope",
        &["--changed-files", "changes", "--numstat", "numstat"],
        "",
    );
    assert_eq!(result["depth"], "full", "{result}");
    assert!(
        result["depth_reasons"]
            .as_array()
            .unwrap()
            .contains(&json!("past-the-cap")),
        "{result}"
    );
}
#[test]
fn operator_round_requires_escalation_and_keeps_security_blocking() {
    let review = Review::new(Some(1), false);
    let args = [
        "--skills",
        ".",
        "--input",
        "-",
        "--changed-files",
        "changes",
        "--operator-round",
    ];
    review.rejected("record", &args, &report('1', false), Some(4));
    for rev in ['1', '2', '3'] {
        review.record(&report(rev, false));
        review.late(&report(rev, true));
    }
    assert_eq!(review.state()["escalation_reason"], "security-rounds-spent");
    let next = report('4', false);
    review.rejected("record", &args[..6], &next, Some(5));
    let mut retired = args;
    retired[6] = "--operator-authorised";
    review.rejected("record", &retired, &next, Some(1));
    assert_eq!(review.ok("record", &args, &next)["verdict"], "converged");
    let late = review.late(&report('4', true));
    assert_eq!(late["verdict"], "escalated");
    assert_eq!(late["counts"]["security_blocking"], 1);
    let mut state = review.state();
    assert_eq!(
        state["operator_rounds"],
        json!([{"iteration":4,"actor":"operator","after":"security-rounds-spent"}])
    );
    state["operator_rounds"][0]["actor"] = json!("comment");
    fs::write(review.0.path().join(STATE), state.to_string()).unwrap();
    review.rejected("record", &args, &report('5', false), None);
}
#[test]
fn dispatched_review_uses_the_feature_revision_even_on_main() {
    let review = Review::new(Some(4), false);
    let dir = review.0.path();
    git(dir, &["switch", "-qc", "feature"]);
    let commit = || {
        git(dir, &["add", "src", "app"]);
        git(dir, &["commit", "-qm", "fixture"]);
        git(dir, &["rev-parse", "HEAD"])
    };
    fs::create_dir_all(dir.join("app/Http/Middleware")).unwrap();
    fs::create_dir(dir.join("src")).unwrap();
    fs::write(dir.join("src/A.php"), "example\n").unwrap();
    let base = commit();
    let path = "app/Http/Middleware/Authenticate.php";
    fs::write(dir.join(path), "fixture\n").unwrap();
    let head = commit();
    git(dir, &["mv", path, "src/B.php"]);
    let renamed = commit();
    git(dir, &["switch", "-q", "main"]);
    review.record(&report('1', false).replace(&"1".repeat(40), base.trim()));
    let scope = |from: &str, to: &str| {
        let range = format!("{}..{}", from.trim(), to.trim());
        for (file, flag) in [("changes", "--name-only"), ("stats", "--numstat")] {
            fs::write(
                dir.join(file),
                git(dir, &["diff", "--no-renames", flag, &range]),
            )
            .unwrap();
        }
        review.ok(
            "scope",
            &["--changed-files", "changes", "--numstat", "stats"],
            "",
        )
    };
    let actual = scope(&base, &head);
    assert_eq!(actual["depth"], "full");
    assert!(
        actual["depth_reasons"]
            .as_array()
            .unwrap()
            .contains(&json!("security-surface"))
    );
    assert_eq!(actual["delta"], json!({"files":1,"lines":1}));
    let symbolic = scope(&base, "HEAD");
    assert_eq!(symbolic["depth"], "light");
    assert_eq!(symbolic["delta"], actual["delta"]);
    let moved = scope(&head, &renamed);
    assert_eq!(moved["depth"], "full");
    assert_eq!(moved["delta"], json!({"files":2,"lines":2}));
}
#[test]
fn late_findings_follow_the_cap_and_stop_after_two_security_rounds() {
    let review = Review::new(None, false);
    for (rev, verdict) in [
        ('1', "continue"),
        ('2', "security-round"),
        ('3', "security-round"),
        ('4', "escalated"),
    ] {
        review.record(&report(rev, false));
        let result = review.late(&report(rev, true));
        assert_eq!(result["verdict"], verdict);
    }
    assert_eq!(review.state()["escalation_reason"], "security-rounds-spent");
    review.rejected("late", &["--input", "-"], &report('4', true), Some(5));
}

#[test]
fn critical_findings_cannot_be_deferred_and_remain_blocking_after_two_fixes() {
    let review = Review::new(None, true);
    for rev in ['1', '2', '3'] {
        review.record(&report(rev, true));
    }
    let state = review.state();
    let id = state["findings"][0]["finding_id"].as_str().unwrap();
    for reasons in [&[][..], &["--reason", "unrelated"]] {
        let mut args = vec!["--finding", id, "--outside-assignment"];
        args.extend_from_slice(reasons);
        review.rejected("defer", &args, "", None);
    }
    assert_eq!(review.record(&report('4', true))["verdict"], "fix-round");
    let last = review.record(&report('5', true));
    assert_eq!(last["verdict"], "escalated");
    assert_eq!(last["counts"]["remaining_blocking"], 1);
    assert_eq!(review.state()["escalation_reason"], "fix-rounds-spent");
}

#[test]
fn late_moderate_cannot_be_deferred_or_resolve_an_unrelated_finding() {
    let review = Review::new(Some(1), false);
    let ordinary = report('1', true);
    assert_eq!(review.record(&ordinary)["verdict"], "fix-round");
    let moderate = ordinary
        .replace("Critical 1 · Moderate 0", "Critical 0 · Moderate 1")
        .replace("🔴 Critical 1.", "🟡 Moderate 1.")
        .replace("src/example.rs", "src/second.rs");
    let result = review.late(&moderate);
    assert_eq!(result["counts"]["remaining_blocking"], 2);
    let state = review.state();
    let rows = state["findings"].as_array().unwrap();
    assert_eq!(rows.len(), 2);
    let late = rows
        .iter()
        .find(|row| row["file"] == "src/second.rs")
        .unwrap();
    assert_eq!(late["security"], true);
    assert_ne!(late["severity"], "critical");
    let id = late["finding_id"].as_str().unwrap();
    review.rejected(
        "defer",
        &[
            "--finding",
            id,
            "--outside-assignment",
            "--reason",
            "unrelated",
        ],
        "",
        None,
    );
    let scope = review.ok("scope", &["--changed-files", "changes"], "");
    assert_eq!(scope["depth"], "full");
    assert!(
        scope["depth_reasons"]
            .as_array()
            .unwrap()
            .contains(&json!("open-security-finding"))
    );
}

#[test]
fn explicit_late_assessments_retain_their_evidence() {
    for (grade, security) in [("not-met", false), ("met", true)] {
        let review = Review::new(Some(1), false);
        review.record(&report('1', false));
        let mut message = report('1', true)
            .replace("Critical 1 · Moderate 0", "Critical 0 · Moderate 1")
            .replace("🔴 Critical 1.", "🟡 Moderate 1.");
        message.push_str(&format!(
            "\n- **Raised by:** splinter\n- **Security assessment:** {grade}\n"
        ));
        for n in 1..=3 {
            let (value, proof) = if n == 1 && security {
                ("met", "present: verified exposure in a fixture.")
            } else {
                ("not-met", "absent: no matching condition in the fixture.")
            };
            message.push_str(&format!(
                "- **S{n} result:** {value}\n- **S{n} evidence:** {proof}\n"
            ));
        }
        let result = review.late(&message);
        assert_eq!(
            result["verdict"],
            if security {
                "security-round"
            } else {
                "deferral-required"
            }
        );
        let state = review.state();
        let row = &state["findings"][0];
        assert_eq!(row["security"], security);
        assert_eq!(row["splinter_provenance"], "splinter");
        assert_eq!(row["security_assessment"], grade);
        assert_eq!(row["s1"]["result"], grade);
        assert!(row["s1"]["evidence"].as_str().unwrap().contains("fixture"));
    }
}
