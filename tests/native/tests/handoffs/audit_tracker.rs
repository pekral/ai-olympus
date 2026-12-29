use super::*;

#[test]
fn simulated_tracker_writes_reach_the_real_policy_ledger() {
    let tmp = tempfile::tempdir().unwrap();
    let dir = tmp.path();
    let local = tracker_tools(dir);
    let skills = root().join("skills");
    let issue = "https://github.com/o/r/issues/5";
    let target = "delete comment 123 on https://github.com/o/r/issues/5";
    let child = "https://github.com/o/r/issues/8";
    let relation =
        "addSubIssue https://github.com/o/r/issues/8 under https://github.com/o/r/issues/5";
    let run =
        |mode: &str, cmd: &str, args: &[&str], body: &str, expected: Vec<(&str, &str, &str)>| {
            let file = dir.join(format!("{mode}.audit"));
            fs::write(&file, "").unwrap();
            let mut team = Command::new(bin("ai-team"));
            team.env_clear()
                .env("PATH", &local)
                .env("HOME", dir)
                .env("AUDIT_TRAIL_ROLE", "donatello")
                .env("AUDIT_TRAIL_FILE", &file)
                .env("BUGSNAG_TOKEN", "synthetic")
                .env("OUTCOME", mode)
                .current_dir(dir)
                .arg(cmd);
            if cmd == "file-deferred-moderate" {
                team.arg(skills.join("process-code-review/SKILL.md"));
            } else {
                team.arg(&skills);
            }
            let out = invoke(team.args(args), body.as_bytes());
            let data = fs::read_to_string(&file).unwrap();
            let rows: Vec<_> = data
                .lines()
                .map(|l| l.split('|').collect::<Vec<_>>())
                .collect();
            assert_eq!(rows.len(), expected.len(), "{mode} {out:?} {data}");
            for (row, (kind, dest, result)) in rows.iter().zip(expected) {
                assert_eq!(row.len(), 5);
                assert_eq!(row[0], "donatello");
                let timestamp: String = row[1]
                    .chars()
                    .map(|c| if c.is_ascii_digit() { '0' } else { c })
                    .collect();
                assert_eq!(timestamp, "0000-00-00T00:00:00Z");
                assert_eq!(row[2], kind);
                assert_eq!(row[3], dest);
                assert_eq!(row[4], result, "{data}");
            }
            out.status.code().unwrap()
        };
    let publish = ["o/p/abc123", "-"];
    assert_eq!(
        run(
            "created",
            "bugsnag-publish",
            &publish,
            "a comment body",
            vec![(
                "external-write",
                "bugsnag comment c9 on o/p/abc123",
                "created (exit 0)"
            )]
        ),
        0
    );
    assert_eq!(
        run(
            "reject",
            "bugsnag-publish",
            &publish,
            "a comment body",
            vec![(
                "note",
                "bugsnag comment on o/p/abc123",
                "write failed (exit 3); HTTP 500; the remote state was not verified"
            )]
        ),
        3
    );
    let delete = ["--", "github", issue, "123", "900", "901"];
    assert_eq!(
        run(
            "fail-delete",
            "delete-comment",
            &delete,
            "",
            vec![(
                "note",
                target,
                "write failed (exit 9); the remote state was not verified"
            )]
        ),
        9
    );
    assert_eq!(
        run(
            "deleted",
            "delete-comment",
            &delete,
            "",
            vec![("external-write", target, "ok (exit 0)")]
        ),
        0
    );
    let file = |mode, expected| {
        run(
            mode,
            "file-deferred-moderate",
            &["--", issue, "A deferred finding", "-"],
            "The finding body",
            expected,
        )
    };
    let created = (
        "external-write",
        child,
        "sub-issue created under https://github.com/o/r/issues/5 (exit 0)",
    );
    assert_eq!(
        file(
            "linked",
            vec![created, ("external-write", relation, "ok (exit 0)")]
        ),
        0
    );
    assert_ne!(
        file(
            "fail-create",
            vec![(
                "note",
                "gh issue create on o/r",
                "write failed (exit 5); the remote state was not verified",
            )],
        ),
        0
    );
    assert_ne!(
        file(
            "fail-link",
            vec![
                created,
                (
                    "note",
                    relation,
                    "write failed (exit 6); the remote state was not verified",
                ),
            ],
        ),
        0
    );
}

fn tracker_tools(dir: &std::path::Path) -> std::path::PathBuf {
    let local = dir.join(".local/bin");
    fs::create_dir_all(&local).unwrap();
    let date = std::env::split_paths(&std::env::var_os("PATH").unwrap())
        .map(|p| p.join("date"))
        .find(|p| p.is_file())
        .unwrap();
    symlink(date, local.join("date")).unwrap();
    let mock = local.join("gh");
    success(
        Command::new("rustc")
            .arg("--edition=2024")
            .arg(root().join("tests/native/tests/fixtures/audit_tracker.rs"))
            .arg("-o")
            .arg(&mock)
            .output()
            .unwrap(),
    );
    fs::copy(&mock, local.join("curl")).unwrap();
    fs::copy(bin("ai-agent-policy"), local.join("ai-agent-policy")).unwrap();
    fs::copy(bin("ai-review-engine"), local.join("ai-review-engine")).unwrap();
    local
}
#[test]
fn only_superseded_overflow_from_the_same_actor_can_be_removed() {
    let tmp = tempfile::tempdir().unwrap();
    let dir = tmp.path();
    let local = tracker_tools(dir);
    let heading = "## Pull-request body overflow";
    let marker = "<!-- pr-body-overflow:actor=bot -->";
    let legacy = "<!-- agent-note:actor=bot -->";
    let review = "<!-- cr-comment:actor=bot -->";
    let ready = "<!-- merge-readiness:actor=bot -->";
    let refused = "refusing to delete a pull-request body overflow comment";
    let plain = "deletes only a superseded pull-request body overflow comment";
    let copy = format!("{heading}\n\nAudit lines\n\n{marker}");
    let other = format!("{heading}\n\nAudit lines\n\n<!-- pr-body-overflow:actor=stranger -->");
    let old = format!("{heading}\n\nAudit lines\n\n{legacy}");
    let fence = format!("```\n{heading}\n```");
    let check = |body: &str, newer: &[&str], mode: &str, reason: &str| {
        let row = |id: usize, text: &str| json!({"id":id,"body":text,"user":{"login":if text==other {"stranger"}else{"bot"}},"issue_url":"https://api.github.com/repos/o/r/issues/5"});
        let target = row(123, body);
        let mut rows = vec![target.clone()];
        rows.extend(newer.iter().enumerate().map(|(i, b)| row(124 + i, b)));
        fs::write(dir.join("target.json"), target.to_string()).unwrap();
        fs::write(dir.join("list.json"), json!(rows).to_string()).unwrap();
        let out = Command::new(bin("ai-team"))
            .env_clear()
            .env("PATH", &local)
            .env("HOME", dir)
            .env("OUTCOME", mode)
            .current_dir(dir)
            .arg("delete-comment")
            .arg(root().join("skills"))
            .args(["--", "github", "https://github.com/o/r/pull/5", "123"])
            .output()
            .unwrap();
        let deleted = dir.join("deleted");
        if reason.is_empty() {
            assert!(String::from_utf8_lossy(&success(out)).contains("deleted id=123"));
            assert_eq!(fs::read_to_string(&deleted).unwrap(), "123");
            fs::remove_file(deleted).unwrap();
        } else {
            assert_eq!(out.status.code(), Some(4), "{out:?}");
            assert!(
                String::from_utf8_lossy(&out.stderr).contains(reason),
                "{out:?}"
            );
            assert!(!deleted.exists());
        }
    };
    check(&old, &[&copy, &other, "plain"], "ok", "");
    check(&copy, &[&other, "plain"], "ok", refused);
    check(
        &other,
        &["plain"],
        "ok",
        "not owned by the authenticated actor",
    );
    check("plain", &[], "ok", plain);
    check(&copy, &[&other], "ok", refused);
    check(
        &copy,
        &[
            &format!("> {heading}"),
            &format!("See the {heading} comment above"),
        ],
        "ok",
        refused,
    );
    check(&copy, &[&copy], "list-error", refused);
    for text in [
        format!("Merge readiness\n\n{fence}\n\n{ready}"),
        format!("Review\n\n{fence}\n\n{review}"),
        format!("{heading}\n\nMoved\n\n{ready}\n{marker}"),
        format!("{heading}\n\nOperator note"),
        format!("My note\n\n{heading}\n\nMore\n\n{marker}"),
    ] {
        check(&text, &[&copy], "ok", plain);
    }
    check(
        &copy,
        &[
            &format!("Test report\n\n{fence}\n\n<!-- test-report:actor=bot -->"),
            &format!("Note\n\n{fence}\n\n{marker}"),
            &format!("Note\n\n~~~\n{marker}\n~~~\n\n{heading}"),
            &old,
        ],
        "ok",
        refused,
    );
    for (open, inside) in [("```", "    ```"), ("```", "~~~"), ("````", "```")] {
        check(
            &copy,
            &[&format!("{heading}\n\n{open}\n{inside}\n{marker}\n{open}")],
            "ok",
            refused,
        );
    }
}

#[test]
fn jira_cleanup_requires_ownership_and_readback_of_protected_comments() {
    let tmp = tempfile::tempdir().unwrap();
    let dir = tmp.path();
    let local = tracker_tools(dir);
    fs::copy(local.join("gh"), local.join("acli")).unwrap();
    let digest = success(invoke(
        Command::new(bin("ai-team")).args(["jira-actor", "digest"]),
        b"agent@example.com",
    ));
    assert_eq!(digest, b"58a95c78e3beee83");
    let mark = "_cr-comment:actor=58a95c78e3beee83_";
    let ready = "merge-readiness:actor=58a95c78e3beee83 lines=12345678";
    let row = |id: &str, text: &str| json!({"id":id,"author":{"accountId":"acc-agent"},"body":{"type":"doc","version":1,"content":[{"type":"paragraph","content":[{"type":"text","text":text}]}]}});
    let view = |rows: &[Value]| {
        json!({"key":"ACME-1234","fields":{"comment":{"total":rows.len(),"comments":rows}}})
            .to_string()
    };
    for (mode, code, why) in [
        ("protected", 4, "protected final comment"),
        ("url", 0, ""),
        ("foreign", 4, "not owned by the authenticated actor"),
        (
            "unmarked",
            4,
            "comment 123 is not on ACME-1234 or does not carry",
        ),
        ("fallback", 0, ""),
        (
            "missing",
            4,
            "protected comment 901 is not on ACME-1234 or has no resolvable author account",
        ),
        ("lost", 3, "lacks protected comment 900"),
        ("email", 4, "authored by another account"),
        ("stale", 3, "comment 123 is still on ACME-1234"),
        ("shared", 0, ""),
        ("ok", 0, ""),
        ("reject", 3, "comment delete failed"),
        ("ready", 0, ""),
        ("review", 4, "merge-readiness marker"),
    ] {
        let merge = matches!(mode, "ready" | "review");
        let target = match mode {
            "protected" => "900",
            "review" => "456",
            _ => "123",
        };
        let keep = if mode == "missing" { "901" } else { "900" };
        let mut dup = row("123", &format!("raw ## Markdown {mark}"));
        let mut saved = row("900", &format!("Final TL;DR {mark}"));
        let review = row("456", mark);
        match mode {
            "foreign" => dup["author"]["accountId"] = json!("stranger"),
            "email" => dup["author"]["emailAddress"] = json!("someone@example.com"),
            "unmarked" => dup = row("123", ""),
            "fallback" => saved = row("900", "Final TL;DR published through the MCP fallback"),
            "ready" | "review" => {
                saved = row("900", ready);
                dup = row("123", ready);
            }
            _ => {}
        }
        let mut before = vec![saved.clone()];
        if merge {
            before.push(review);
        }
        let mut after = before.clone();
        if mode != "review" {
            before.push(dup);
        }
        match mode {
            "lost" => after.clear(),
            "stale" => after = before.clone(),
            "shared" => after = vec![row("900", "Final")],
            _ => {}
        }
        fs::write(dir.join("before"), view(&before)).unwrap();
        fs::write(dir.join("after"), view(&after)).unwrap();
        let file = dir.join("delete.audit");
        fs::write(&file, "").unwrap();
        fs::write(dir.join("calls"), "").unwrap();
        let mut team = Command::new(bin("ai-team"));
        team.env_clear()
            .env("PATH", &local)
            .env("HOME", dir)
            .env("AUDIT_TRAIL_ROLE", "donatello")
            .env("AUDIT_TRAIL_FILE", &file)
            .env("OUTCOME", mode)
            .current_dir(dir)
            .arg("delete-comment")
            .arg(root().join("skills"))
            .args(["--", "jira"]);
        if merge {
            team.arg("--merge-readiness");
        }
        let key = if mode == "url" {
            "https://acme.atlassian.net/browse/ACME-1234"
        } else {
            "ACME-1234"
        };
        let out = team.args([key, target, keep, keep]).output().unwrap();
        let calls = fs::read_to_string(dir.join("calls")).unwrap();
        let ledger = fs::read_to_string(&file).unwrap();
        assert_eq!(out.status.code(), Some(code), "{mode} {out:?} {calls}");
        assert!(
            String::from_utf8_lossy(&out.stderr).contains(why),
            "{mode} {out:?}"
        );
        assert_eq!(
            String::from_utf8_lossy(&out.stdout).contains("deleted id=123 key=ACME-1234"),
            code == 0
        );
        if mode == "protected" {
            assert!(calls.is_empty());
        }
        let attempted = code != 4;
        assert_eq!(
            calls
                .matches("jira workitem comment delete --key ACME-1234 --id 123")
                .count(),
            usize::from(attempted)
        );
        assert_eq!(ledger.lines().count(), usize::from(attempted));
        if attempted {
            let parts = ledger.trim_end().split('|').collect::<Vec<_>>();
            assert_eq!(parts.len(), 5);
            assert_eq!(parts[0], "donatello");
            assert_eq!(parts[3], "jira comment 123 delete on ACME-1234");
            if mode == "reject" {
                assert_eq!(parts[2], "note");
                assert_eq!(
                    parts[4],
                    "write failed (exit 6); the remote state was not verified"
                );
            } else {
                assert_eq!(parts[2], "external-write");
                assert_eq!(parts[4], "ok (exit 0)");
            }
        }
        let deleted = dir.join("deleted");
        assert_eq!(deleted.exists(), attempted && mode != "reject");
        if deleted.exists() {
            fs::remove_file(deleted).unwrap();
        }
    }
}

#[test]
fn krang_triages_a_repeated_issue_once_with_one_audit_entry() {
    let temp = tempfile::tempdir().unwrap();
    let dir = temp.path();
    let local = tracker_tools(dir);
    fs::copy(bin("ai-team"), local.join("ai-team")).unwrap();
    let tools = dir.join(".local/share/ai-olympus/bin");
    fs::create_dir_all(&tools).unwrap();
    fs::copy(
        std::env::home_dir()
            .unwrap()
            .join(".local/share/ai-olympus/bin/ai-agent-router"),
        tools.join("ai-agent-router"),
    )
    .unwrap();
    let file = dir.join("issue.audit");
    fs::write(&file, "").unwrap();
    let out = Command::new(bin("ai-team"))
        .env_clear()
        .env("PATH", local)
        .env("HOME", dir)
        .env("OUTCOME", "triage")
        .env("AUDIT_TRAIL_ROLE", "krang")
        .env("AUDIT_TRAIL_FILE", &file)
        .current_dir(dir)
        .arg("assign-priorities")
        .arg(root().join("skills/github-issue-triage/SKILL.md"))
        .args(["--issue", "11", "--issue", "11"])
        .output()
        .unwrap();
    assert!(out.status.success(), "{out:?}");
    let log = fs::read_to_string(file).unwrap();
    let edits = fs::read_to_string(dir.join("edits")).unwrap();
    assert_eq!(
        edits,
        "issue edit 11 --add-label bug --add-label priority: high --add-label effort: small\n"
    );
    assert_eq!(log.lines().count(), 1, "{log}");
    assert!(log.starts_with("krang|"), "{log}");
    assert!(log.trim_end().ends_with("|external-write|gh issue edit 11 +label bug +label priority: high +label effort: small|ok (exit 0)"),"{log}");
}
