use super::*;
const QUESTIONS: &str = "questions.wiki";
fn path(name: &str) -> String {
    env::current_dir()
        .unwrap()
        .join(name)
        .to_str()
        .unwrap()
        .into()
}
pub fn run(mode: &str) {
    let questions = mode.starts_with("questions-");
    let later = mode == "report-update-round";
    let edit = later || mode == "report-update" || questions;
    let mut previous = marked();
    if edit && !questions {
        previous = previous.replacen(
            "\n\n{expand:",
            &format!(
                "\n\nReviewed revision: {}\n\n{{expand:",
                if later { BASE } else { HEAD }
            ),
            1,
        );
    }
    if later {
        previous = previous.replace(
            OPEN,
            &format!("{OPEN}* ℹ️ *(question):* [~accountid:owner] Should staff retain access?\n"),
        )
    }
    let mut old = stored(convert(&previous));
    old["id"] = json!(if edit { "17" } else { "16" });
    old["updated"] = json!(if questions { UPDATED } else { PRIOR });
    let mut existing = json!([old]);
    if mode.starts_with("report-link-") && mode != "report-link-description" {
        let href = if matches!(mode, "report-link-other" | "report-link-label") {
            "https://github.com/example/other/pull/7"
        } else {
            PULL
        };
        let node = match mode {
            "report-link-label" | "report-link-removed" => {
                json!({"type":"text","text":PULL,"marks":[{"type":"link","attrs":{"href":href}}]})
            }
            "report-link-text-path" => {
                json!({"type":"text","text":format!("Pull request: {PULL}/../8")})
            }
            _ => {
                json!({"type":"inlineCard","attrs":{"url":format!("{href}{}",match mode{"report-link-comment"=>"/files#diff-1","report-link-path"=>"/../8",_=>""})}})
            }
        };
        let mut linked = stored(adf(node));
        linked["id"] = json!("15");
        existing.as_array_mut().unwrap().push(linked)
    }
    save("comments", &existing);
    let mut identity = json!({"actor":"qa","issue":URL,"issue_id":"123"});
    if edit {
        identity["comment_id"] = json!("17");
        identity["previous_updated"] = json!(PRIOR)
    }
    let snapshot = path("snapshot.json");
    let source = path("summary.wiki");
    let approved = path("approved.json");
    let question = path(QUESTIONS);
    save(&snapshot, &identity);
    let mut approval = json!({"repository":"example/project","pull_requests":["7"],"revision":HEAD,"criteria":"present","review_author":if later{"qa"}else{"none"},"product_owner":"owner"});
    if questions {
        let mut text="[~accountid:owner] Only staff can submit the form. I suggest keeping that rule. Do you agree?\n".to_string();
        if mode == "questions-invalid" {
            text.push_str("\nSee the pull request.\n")
        }
        fs::write(QUESTIONS, text).unwrap();
    } else {
        let mut text=wiki().replace("The change cannot be deployed yet.","The change cannot be deployed yet. [~accountid:owner] I added the product question in a separate comment.");
        if later {
            text=text.replace("Saving and sending deliveries fail. The change cannot be deployed yet.","[~accountid:owner] please decide the product question. [~accountid:qa] please check the technical question. The change cannot be deployed yet.").replace(OPEN,&format!("{OPEN}* ℹ️ *(question):* [~accountid:owner] Should staff retain access?\n* ℹ️ *(question):* [~accountid:qa] Does the technical retry preserve the previous behavior?\n  *What the documentation says:* [Retry guide|https://docs.example.test/retries#preserve]\n"));
            approval["documentation_links"] = json!(["https://docs.example.test/retries#preserve"])
        }
        fs::write(&source, text).unwrap();
        fs::write(
            QUESTIONS,
            "[~accountid:owner] Should we keep the current approval rule?\n",
        )
        .unwrap();
        approval["report_mode"] = json!(if edit { "update" } else { "new" });
        approval["review_pr"] = json!(PULL);
        approval["review_id"] = json!("9");
        approval["review_home"] = json!("review");
        approval["review_body_sha256"] = json!(review::build(mode, false));
    }
    approval["questions_sha256"] = json!(digest(
        fs::read(if later { &source } else { &question }).unwrap()
    ));
    save(&approved, &approval);
    let prep = || {
        prepare(&[
            if edit {
                "--prepare-edit"
            } else {
                "--prepare-create"
            },
            &snapshot,
            &source,
            &approved,
        ])
    };
    let ready = prep();
    expect(&ready, 0);
    let count = |method: &str| calls().iter().filter(|v| v.as_str() == method).count();
    let post = format!("POST {ISSUE}/comment");
    let put = format!("PUT {ISSUE}/comment/17");
    if questions {
        assert_eq!(String::from_utf8_lossy(&ready.stdout).trim(), path(CONTEXT));
        let mut plan = read(CONTEXT);
        let publish = || {
            upsert(&[
                "--create",
                "--questions-only",
                if mode == "questions-stale" {
                    "2026-11-20T10:03:00.000+0000"
                } else {
                    UPDATED
                },
                URL,
                &question,
            ])
        };
        let first = publish();
        if matches!(mode, "questions-invalid" | "questions-stale") {
            expect(&first, 3);
            assert_eq!(read("comments"), existing);
            assert!(writes().is_empty());
            return;
        }
        expect(&first, if mode == "questions-lost" { 3 } else { 0 });
        let second = publish();
        published(&second, "18");
        assert!(err(&second).contains("action=recovered id=18"));
        fs::write(
            QUESTIONS,
            fs::read_to_string(QUESTIONS)
                .unwrap()
                .replace("staff", "admins"),
        )
        .unwrap();
        plan["questions_sha256"] = json!(digest(fs::read(QUESTIONS).unwrap()));
        save(CONTEXT, &plan);
        let changed = publish();
        expect(&changed, 3);
        assert!(err(&changed).contains("questions-snapshot"));
        assert_eq!(count(&post), 1);
        let states: Vec<_> = fs::read_dir(".codex/run")
            .unwrap()
            .map(|p| p.unwrap().path())
            .filter(|p| {
                p.file_name()
                    .unwrap()
                    .to_string_lossy()
                    .starts_with("fixture.questions-")
                    && p.extension().is_some_and(|s| s == "json")
            })
            .collect();
        assert_eq!(states.len(), 1);
        assert_eq!(read(&states[0])["comment"], "18");
        assert_eq!(read("comments")[0], old);
        return;
    }
    let result = if edit {
        upsert(&[
            "--summary",
            "--operator-edit",
            "--comment-id",
            "17",
            KEY,
            &source,
        ])
    } else {
        upsert(&["--summary", "--create", "--operator-create", KEY, &source])
    };
    if matches!(
        mode,
        "report-link-other"
            | "report-link-label"
            | "report-link-path"
            | "report-link-text-path"
            | "report-link-removed"
    ) {
        expect(&result, 3);
        assert!(err(&result).contains("review"));
        assert!(writes().is_empty());
        if mode == "report-link-removed" {
            assert!(Path::new("reviews").exists())
        }
        return;
    }
    published(&result, "17");
    let comments = read("comments");
    let last = comments.as_array().unwrap().last().unwrap();
    assert!(edit || comments[0] == old);
    assert!(last["body"].to_string().contains(&format!(" head={HEAD}")));
    if later {
        for text in [
            "Should staff retain access?",
            "Does the technical retry preserve the previous behavior?",
        ] {
            assert!(last["body"].to_string().contains(text))
        }
        assert_eq!(count(&post), 0);
        assert_eq!(count(&put), 1);
        identity["previous_updated"] = last["updated"].clone();
        save(&snapshot, &identity);
        expect(&prep(), 0);
        assert_eq!(read(CONTEXT)["previous_updated"], UPDATED);
        identity["previous_updated"] = json!("2026-11-20T10:09:00.000+0000");
        save(&snapshot, &identity);
        let refused = prep();
        expect(&refused, 3);
        for message in [
            "fixture.jira-publication.json names another operation",
            "does not show as verified",
            &format!("/edit/17/{UPDATED}"),
        ] {
            assert!(err(&refused).contains(message))
        }
        assert_eq!(read(CONTEXT)["previous_updated"], UPDATED);
        return;
    }
    published(
        &upsert(&["--create", "--questions-only", UPDATED, KEY, &question]),
        "18",
    );
    assert_eq!(count(&post), if edit { 1 } else { 2 });
    assert_eq!(count(&put), usize::from(edit));
    assert!(edit || read("comments")[0] == old)
}
