use super::*;
use std::path::Path;
fn repository(
    dir: &Path,
    case: &str,
    path: &str,
    src: &str,
    base: &str,
    merge: &str,
    issue: bool,
) -> Value {
    let default_tip = "a".repeat(40);
    let head = "b".repeat(40);
    let merge_ref = "c".repeat(40);
    let merge_tree = "d".repeat(40);
    let default_blob = "e".repeat(40);
    let base_tip = "f".repeat(40);
    let base_blob = "1".repeat(40);
    let merge_blob = "2".repeat(40);
    let put = |file: &str, v: &str| fs::write(dir.join(file.replace('/', "_")), v).unwrap();
    let api = |file: &str, v: Value| put(file, &v.to_string());
    let reference = |name: &str, sha: &str, kind: &str| {
        api(
            &format!("ref/{name}"),
            json!({"ref":format!("refs/{name}"),"object":{"sha":sha,"type":kind}}),
        )
    };
    let tree = |rev: &str, entries: Value| {
        api(
            &format!("trees/{rev}?recursive=1"),
            json!({"truncated":case=="truncated","tree":entries}),
        )
    };
    let blob = |sha: &str, source: &str| {
        put(&format!("blobs/{sha}"), source);
        json!({"type":"blob","path":path,"sha":sha})
    };
    let mut pr = json!({"kind":"pr","author":"pat","title":"fix: dates (TEAM-42)","baseRefName":"release/2.0","headRefOid":head,"closingIssues":[]});
    if issue {
        pr["closingIssues"] = json!([{"url":"https://github.com/acme/app/issues/11"},{"url":"https://github.com/other/lib/issues/3"}]);
    }

    if case != "ref" {
        reference(
            "heads/main",
            &default_tip,
            if case == "tag" { "tag" } else { "commit" },
        );
    }
    if case != "base ref" {
        reference("heads/release/2.0", &base_tip, "commit");
    }
    if case != "merge ref" {
        reference(
            "pull/12/merge",
            &merge_ref,
            if case == "not commit" {
                "tag"
            } else {
                "commit"
            },
        );
    }
    if case != "tree" {
        tree(&default_tip, json!([blob(&default_blob, src)]));
        if case == "blob" {
            fs::remove_file(dir.join(format!("blobs_{default_blob}"))).unwrap();
        }
    }
    if case != "base tree" {
        let entry = if case == "submodule" {
            json!({"path":".github/workflows","type":"commit"})
        } else {
            blob(&base_blob, base)
        };
        tree(&base_tip, json!([entry]));
    }
    let parents = match case {
        "same base" | "head" => {
            pr["baseRefName"] = json!("main");
            vec![&default_tip, &head]
        }
        "stale" => vec![&default_tip, &head],
        "other head" => vec![&base_tip, &default_tip],
        "reversed" => vec![&head, &base_tip],
        "one" => vec![&base_tip],
        "three" => vec![&base_tip, &head, &default_tip],
        _ => vec![&base_tip, &head],
    };
    if case != "merge commit" {
        api(
            &format!("commits/{merge_ref}"),
            json!({"tree":{"sha":merge_tree},"parents":parents.iter().map(|id|json!({"sha":id})).collect::<Vec<_>>()}),
        );
    }
    if case == "invalid branch" {
        pr["baseRefName"] = json!("../release");
    }
    if case == "no head" {
        pr["headRefOid"] = Value::Null;
    }
    if case.starts_with("merged") {
        pr["mergedAt"] = json!("2026-11-20T10:00:00Z");
        pr["mergeCommit"] = match case {
            "merged missing" => Value::Null,
            "merged invalid" => json!("master"),
            _ => json!(merge_tree),
        };
    }
    if !matches!(case, "merge tree" | "merged unreadable") {
        let entry = match case {
            "symlink" => json!({"path":".github","type":"blob","mode":"120000"}),
            "mixed" => json!({"path":".GitHub/Workflows","type":"blob","mode":"120000"}),
            _ => blob(&merge_blob, merge),
        };
        tree(&merge_tree, json!([entry]));
    }

    pr
}
fn prepare(dir: &Path, case: &str, mut pr: Value) -> Vec<&'static str> {
    let put = |file: &str, v: &str| fs::write(dir.join(file.replace('/', "_")), v).unwrap();

    let labels = match case {
        "empty" => "",
        "lookalike" => "do not deploy\ndeploy-failed\nready to deploy later",
        "custom" | "custom-blocked" => "bug\nready to deploy\nDeploy Ready",
        "custom-long" => "deploy ready later\nready to deploy",
        "upper" => "do not deploy\nReady To Deploy",
        _ => "ready to deploy",
    };
    put("labels", labels);
    let mut opts = vec![];
    if case.starts_with("custom") {
        opts.extend(["--label", "deploy ready"]);
    }
    if case == "operator" {
        pr["author"] = json!("Operator");
    }
    if matches!(case, "email" | "unconfirmed" | "bot") {
        pr["authorAssociation"] = json!("MEMBER");
        opts.extend(["--email", "pat@example.invalid"]);
    }
    if case == "bot" {
        pr["author"] = json!("app/dependabot");
        opts.extend(["--jira-key", "TEAM-42"]);
    }

    if case == "lost" {
        put("lost", "");
    }
    for kind in ["pr", "issue"] {
        let mut item = if kind == "pr" {
            pr.clone()
        } else {
            json!({"kind":"issue"})
        };
        item["labels"] = json!(["LABEL"]);
        item["assignees"] = json!(["ASSIGNEE"]);
        put(
            kind,
            &item
                .to_string()
                .replace("\"LABEL\"", "LABEL")
                .replace("\"ASSIGNEE\"", "ASSIGNEE"),
        );
        if !matches!(case, "both" | "lost" | "bot") {
            put(&format!("{kind}-assignee"), pr["author"].as_str().unwrap());
        }
    }

    opts
}
fn verify(
    dir: &Path,
    case: &str,
    why: &str,
    pr_write: bool,
    issue_write: bool,
    out: &std::process::Output,
) {
    let ledger = dir.join(".codex/run/readiness.audit");
    let calls = fs::read_to_string(dir.join("calls")).unwrap_or_default();
    let audit = fs::read_to_string(&ledger).unwrap();
    let report = String::from_utf8_lossy(&out.stdout);
    assert_eq!(
        out.status.code(),
        Some(if matches!(case, "lost" | "unconfirmed") {
            3
        } else {
            0
        }),
        "{case}: {out:?} {calls}"
    );

    assert_eq!(
        calls.contains("gh pr edit 12 --repo acme/app --add-label"),
        pr_write,
        "{case} {out:?} {calls}"
    );
    assert_eq!(
        calls.contains("gh issue edit 11 --repo acme/app --add-label"),
        issue_write,
        "{case} {out:?} {calls}"
    );
    let writes = usize::from(pr_write)
        + usize::from(issue_write)
        + match case {
            "both" => 2,
            "lost" => 1,
            _ => 0,
        };
    assert_eq!(
        calls.matches(" edit ").count(),
        writes,
        "{case}: {out:?} {calls}"
    );

    let jira_writes = match case {
        "operator" | "email" | "unconfirmed" => 2,
        "bot" => 1,
        _ => 0,
    };
    assert_eq!(
        audit.lines().count(),
        writes + jira_writes,
        "{case} {audit}"
    );
    assert!(!calls.contains("gh label create"));
    if why == "not applied" {
        assert!(
            report.contains("https://github.com/acme/app/pull/12 | label | not applied — the ")
                && (report.contains("could not be read")
                    || report.contains("does not merge the base-branch tip with the head")),
            "{case} {report}"
        );
    }
    if issue_write {
        assert!(
            report.contains(
                "https://github.com/acme/app/issues/11 | label \"ready to deploy\" | applied"
            ),
            "{case} {report}"
        );
    }
    if case == "default" {
        assert!(report.contains("https://github.com/acme/app/issues/11 | label | not applied — the default-branch workflow"));
    }
    if case == "lost" {
        for field in ["label \"ready to deploy\"", "assignee pat"] {
            assert!(report.contains(&format!("https://github.com/acme/app/pull/12 | {field} | not done — the re-read does not show it (write exit 0)")),"{report}");
        }
    }
    if matches!(case, "lookalike" | "empty") {
        assert!(report.contains("missing — the repository has no label named \"ready to deploy\", \"ready for deploy\", \"ready-to-deploy\", or \"připraveno k nasazení\", and none was created"));
    }

    if why == "missing" {
        assert!(report.contains("none was created"));
    }
    if case == "custom" {
        assert!(calls.contains("--add-label Deploy Ready"));
    }
    if case == "upper" {
        assert!(calls.contains("--add-label Ready To Deploy"));
    }
    if jira_writes > 0 {
        assert!(
            report.contains("JIRA TEAM-42 | status | Ready to Deploy, confirmed by a re-read"),
            "{report}"
        );
        if case == "bot" {
            assert!(!calls.contains("--add-assignee") && !calls.contains("jira workitem assign"));
            assert!(report.contains("unchanged — the pull-request author is a bot account"));
        } else {
            assert!(audit.contains("jira assign TEAM-42 to the pull-request author"));
            assert_eq!(calls.matches("jira workitem assign").count(), 1);
            if case == "operator" {
                assert!(calls.contains("--assignee @me --yes --json"));
            }
            if case != "unconfirmed" {
                assert!(
                    report.contains("JIRA TEAM-42 | assignee | Pat Author, confirmed by a re-read")
                );
            }
            for text in [&report[..], &String::from_utf8_lossy(&out.stderr), &audit] {
                assert!(!text.contains("@example.invalid"));
            }
        }
    }
    if why != "clear" {
        assert!(report.contains(why), "{case}: {report}");
    } else if case != "lost" {
        assert!(report.contains("applied"));
    }
    if case.starts_with("merged") {
        assert!(!calls.contains("pull/12/merge"));
        if pr_write {
            assert!(calls.contains(&format!("trees/{}?recursive=1", "d".repeat(40))));
        }
    }
    if case == "both" {
        assert!(report.contains("JIRA TEAM-42 | - | found, not written — the pull-request author is not a trusted author"));
        assert_eq!(calls.matches("gh pr edit 12 ").count(), 2);
        assert_eq!(calls.matches("gh issue edit 11 ").count(), 2);
        assert!(
            !calls.contains("other/lib")
                && !calls.contains("jira-transition")
                && !calls.contains("jira-assign")
        );
        assert!(
            report.contains("found, not written — another repository")
                && report.contains("not a trusted author"),
            "{report}"
        );
    }
}
#[test]
fn readiness_checks_workflow_blobs_with_policy_before_any_label_write() {
    let tmp = tempfile::tempdir().unwrap();
    let home = tmp.path();
    let local = home.join(".local/bin");
    fs::create_dir_all(&local).unwrap();
    fs::create_dir_all(home.join("skills/code-review-github")).unwrap();
    fs::write(home.join("skills/code-review-github/SKILL.md"), "fixture").unwrap();
    success(
        Command::new("rustc")
            .args(["--edition=2024"])
            .arg(root().join("tests/native/tests/fixtures/readiness.rs"))
            .arg("-o")
            .arg(local.join("gh"))
            .output()
            .unwrap(),
    );
    for name in ["jq", "acli", "ai-team"] {
        fs::copy(local.join("gh"), local.join(name)).unwrap();
    }
    fs::copy(bin("ai-agent-policy"), local.join("ai-agent-policy")).unwrap();
    symlink("/usr/bin/git", local.join("git")).unwrap();
    symlink("/bin/date", local.join("date")).unwrap();

    fs::create_dir_all(home.join("skills/code-review-jira")).unwrap();
    fs::write(home.join("skills/code-review-jira/SKILL.md"), "fixture").unwrap();

    let run = |case: &str,
               path: &str,
               src: &str,
               why: &str,
               base: &str,
               merge: &str,
               issue: bool,
               pr_write: bool,
               issue_write: bool| {
        let temp = tempfile::tempdir_in(home).unwrap();
        let dir = temp.path();
        git(dir, &["init", "--quiet"]);
        fs::create_dir_all(dir.join(".codex/run")).unwrap();
        let ledger = dir.join(".codex/run/readiness.audit");
        fs::write(&ledger, []).unwrap();

        let pr = repository(dir, case, path, src, base, merge, issue);
        let opts = prepare(dir, case, pr);
        let out = Command::new(bin("ai-team"))
            .current_dir(dir)
            .env_clear()
            .env("PATH", &local)
            .env("HOME", home)
            .env("CASE", case)
            .env("AUDIT_TRAIL_ROLE", "session")
            .env("AUDIT_TRAIL_FILE", &ledger)
            .arg("mark-ready-to-deploy")
            .arg(home.join("skills"))
            .arg("https://github.com/acme/app/pull/12")
            .args(opts)
            .output()
            .unwrap();

        verify(dir, case, why, pr_write, issue_write, &out);
    };
    for label in ["", "ready,release"] {
        let out = Command::new(bin("ai-team"))
            .env_clear()
            .env("PATH", &local)
            .env("HOME", home)
            .current_dir(home)
            .arg("mark-ready-to-deploy")
            .arg(home.join("skills"))
            .args(["https://github.com/acme/app/pull/12", "--label", label])
            .output()
            .unwrap();
        assert_eq!(out.status.code(), Some(1));
        assert!(!home.join("calls").exists());
    }
    let rows: Vec<[String; 4]> =
        serde_json::from_str(include_str!("../fixtures/workflows.json")).unwrap();
    assert_eq!(rows.len(), 43);
    let clean = "on: push\n";
    let path = ".github/workflows/deploy.yml";
    for [case, src, file, why] in rows {
        run(
            &case,
            &file,
            &src,
            &why,
            clean,
            clean,
            false,
            why == "clear",
            false,
        );
    }
    for case in ["ref", "tag", "tree", "blob", "truncated"] {
        run(
            case,
            path,
            clean,
            "could not be read",
            clean,
            clean,
            true,
            false,
            false,
        );
    }
    for case in [
        "base tree",
        "merge tree",
        "base ref",
        "merge ref",
        "merge commit",
        "stale",
        "other head",
        "reversed",
        "one",
        "three",
        "not commit",
        "invalid branch",
        "symlink",
        "submodule",
        "mixed",
        "no head",
        "merged missing",
        "merged invalid",
        "merged unreadable",
    ] {
        run(
            case,
            path,
            clean,
            "not applied",
            clean,
            clean,
            true,
            false,
            true,
        );
    }
    let triggered = "on:\n  pull_request:\n    types: [labeled]\n";
    for (case, base, merge, why) in [
        ("both", clean, clean, "clear"),
        ("merged clean", "on: pull_request\n", clean, "clear"),
        ("base", triggered, triggered, "base-branch workflow"),
        (
            "target",
            "on:\n  pull_request_target:\n    types: [labeled]\n",
            clean,
            "base-branch workflow",
        ),
        ("merge", clean, triggered, "pull-request merge workflow"),
        (
            "merge name",
            clean,
            "on: pull_request\nenv:\n  GATE: ready-to-deploy\n",
            "names the label",
        ),
        (
            "event",
            clean,
            "on: pull_request\njobs:\n  d:\n    if: github.event.label.name == 'x'\n",
            "reads the label of the event",
        ),
        (
            "merge only",
            "on: pull_request\n",
            "on:\n  pull_request:\n    types: [labeled]\njobs: {}\n",
            "subscribes to label activity",
        ),
        ("merged blocked", clean, triggered, "merge-commit workflow"),
        ("merged base", triggered, clean, "base-branch workflow"),
        (
            "same base",
            "on: pull_request\n",
            "on: pull_request\n",
            "clear",
        ),
        (
            "release",
            "on: pull_request\n",
            "on: pull_request\n",
            "clear",
        ),
        ("head", clean, "on: pull_request\n", "clear"),
    ] {
        run(
            case,
            path,
            if case == "same base" { base } else { clean },
            why,
            base,
            merge,
            true,
            why == "clear",
            true,
        );
    }
    for case in ["email", "unconfirmed", "operator", "bot", "custom", "upper"] {
        run(case, path, clean, "clear", clean, clean, false, true, false);
    }
    for case in ["custom-long", "empty", "lookalike"] {
        run(
            case, path, clean, "missing", clean, clean, false, false, false,
        );
    }
    run(
        "custom-blocked",
        path,
        "on: push\nenv:\n  GATE: DEPLOY_READY\n",
        "names the label",
        clean,
        clean,
        false,
        false,
        false,
    );
    run(
        "lost", path, clean, "clear", clean, clean, false, true, false,
    );
    run(
        "default",
        path,
        triggered,
        "default-branch workflow",
        clean,
        clean,
        true,
        false,
        false,
    );
}
