use super::*;
const PROOF: &str = ".codex/run/fixture.screenshot-evidence.json";
const QUESTION: &str = "* [~accountid:owner] Should staff retain access? Blocks the merge.\n";
fn prior(mode: &str, plan: &mut Value, source: &mut String) -> Value {
    let mut text = marked();
    if mode == "manual" {
        text = "Manual note from the operator.".into()
    }
    if mode == "legacy-byline" {
        text = format!(
            "AI Olympus · {}",
            wiki().split_once("{expand:Technical marker").unwrap().0
        )
    }
    if mode.starts_with("edit-discussed")
        || matches!(
            mode,
            "edit-answers" | "edit-mention" | "edit-mention-other" | "edit-dropped-question"
        )
    {
        text = text.replace(OPEN, &format!("{OPEN}{QUESTION}"));
    }
    let previous = convert(&text);
    save("prior.json", &previous);
    plan["comment_id"] = json!("17");
    let mut old = stored(previous);
    if mode == "foreign-comment" {
        old["author"]["accountId"] = json!("other")
    }
    if mode == "visibility" {
        old["jsdPublic"] = json!(false)
    }
    if matches!(mode, "platform-edit" | "jsm-unknown") {
        old.as_object_mut().unwrap().remove("jsdPublic");
    }
    if matches!(mode, "edit-answers" | "edit-mention" | "edit-mention-other") {
        *source=source.replace(OPEN,&format!("{OPEN}{QUESTION}  ✅ *Answer* (Owner, 21 Nov): Staff retain access. The code matches. This does not block the merge.\n"))
    }
    if mode.starts_with("edit-discussed") {
        let intro = format!(
            "You can go through the whole change here: [code of the change on GitHub|{PULL}/files]\n"
        );
        let link = if mode == "edit-discussed-unlinked" {
            "comment of 21 Nov".into()
        } else {
            format!("[comment of 21 Nov|{URL}?focusedCommentId=42]")
        };
        let verification = if mode == "edit-discussed-no-evidence" {
            "Verification: does not hold.".into()
        } else {
            format!(
                "Verification: holds in part — staff keep access, but the audit entry is still missing. Evidence: ran StaffAccessTest on the reviewed revision, expected: an audit entry, actual: Failed asserting that 0 is identical to 1. [StaffAccessTest →|https://github.com/example/project/blob/{HEAD}/src/Save.php#L2]"
            )
        };
        *source=source.replace(&intro,&format!("{intro}Discussed after the previous review: the question Should staff retain access? Blocks the merge. — {link}. {verification}\n"))
    }
    let rest = mode.starts_with("rest-edit")
        || mode.starts_with("edit-discussed")
        || matches!(
            mode,
            "edit-answers" | "edit-mention" | "edit-mention-other" | "edit-dropped-question"
        );
    if rest {
        plan["previous_updated"] = json!(PRIOR);
        old["updated"] = json!(if mode == "rest-edit-stale" {
            UPDATED
        } else {
            PRIOR
        });
        if mode == "rest-edit-unchanged" {
            *source = wiki()
        }
    } else {
        plan["previous_sha256"] = json!(digest(fs::read("prior.json").unwrap()))
    }
    if (rest && mode != "rest-edit-unchanged") || mode == "previous" {
        let field = &mut old["body"]["content"][0]["content"][0]["text"];
        *field = json!(format!(
            "{}{}",
            field.as_str().unwrap(),
            if rest {
                " Manually edited in Jira."
            } else {
                " The operator edited the note."
            }
        ))
    }
    if matches!(
        mode,
        "rest-edit-with-media" | "rest-edit-protect-media" | "rest-edit-no-capture"
    ) {
        let content = old["body"]["content"].as_array_mut().unwrap();
        content.insert(
            content.len() - 1,
            json!({"type":"mediaSingle","content":[{"type":"media","attrs":{"id":media_id(1)}}]}),
        );
    }
    if mode == "rest-edit-with-inline-media" {
        old["body"]["content"][0]["content"]
            .as_array_mut()
            .unwrap()
            .push(json!({"type":"mediaInline","attrs":{"id":media_id(1)}}))
    }
    save("comments", &json!([old]));
    old
}
pub fn run(mode: &str) {
    let edit = mode.starts_with("edit")
        || mode.starts_with("rest-edit")
        || matches!(
            mode,
            "legacy-byline"
                | "mismatched-readback"
                | "target"
                | "actor"
                | "issue"
                | "previous"
                | "foreign-comment"
                | "visibility"
                | "no-context"
                | "wiki-change"
                | "manual"
                | "platform-edit"
                | "jsm-unknown"
                | "unknown-project"
                | "sync-edit"
        );
    let mut plan = json!({"mode":if edit{"operator-edit"}else{"create"},"actor":"qa","issue":URL,"issue_id":"123","criteria":"present","review_author":"none","repository":"example/project","revision":HEAD,"pull_requests":["7"]});
    let mut source = fs::read_to_string("summary.wiki").unwrap();
    let dir = env::current_dir().unwrap();
    let path = |p: &str| dir.join(p).to_str().unwrap().to_string();
    let (file, previous, manifest) = (path("summary.wiki"), path("prior.json"), path(MANIFEST));
    let mut args = vec!["--summary"];
    let mut old = Value::Null;
    if edit {
        old = prior(mode, &mut plan, &mut source);
        args.extend(["--operator-edit", "--comment-id", "17"]);
        if plan.get("previous_sha256").is_some() {
            args.extend(["--previous-adf", &previous])
        }
    } else {
        args.push("--create")
    }
    plan["wiki_sha256"] = json!(digest(&source));
    if !edit
        || matches!(
            mode,
            "rest-edit-add-media" | "rest-edit-protect-media" | "rest-edit-no-capture"
        )
    {
        let captured = !matches!(
            mode,
            "create-lost" | "text" | "concurrent" | "rest-edit-no-capture"
        );
        let review = review::build(mode, captured);
        let legacy = mode == "legacy-review";
        plan["review_pr"] = json!(PULL);
        plan["review_id"] = json!(if legacy { "10" } else { "9" });
        plan["qa_sha256"] = json!(digest(fs::read(PROOF).unwrap()));
        plan["review_home"] = json!(if legacy { "comment" } else { "review" });
        plan["review_body_sha256"] = json!(review);
        if mode == "qa-flip" {
            let mut proof = read(PROOF);
            let replacement = fs::read(proof["captures"][1]["file"].as_str().unwrap()).unwrap();
            let item = &mut proof["captures"][0];
            fs::write(item["file"].as_str().unwrap(), &replacement).unwrap();
            item["sha256"] = json!(digest(replacement));
            save(PROOF, &proof)
        }
        args.extend(["--screenshots", &manifest, "--slug", "fixture"])
    }
    if mode != "no-context" {
        save(CONTEXT, &plan)
    }
    if mode == "wiki-change" {
        source = WIKI.replace("Store", "Save")
    }
    fs::write(&file, source).unwrap();
    args.extend([
        if mode == "target" {
            "https://other-example.atlassian.net/browse/TEST-1"
        } else {
            KEY
        },
        &file,
    ]);
    if mode == "invalid-issue-id" {
        for invalid in [json!("TEST-1"), json!(""), json!("0"), Value::Null] {
            plan["issue_id"] = invalid;
            save(CONTEXT, &plan);
            let result = upsert(&args);
            assert!(!result.status.success());
            assert!(writes().is_empty());
            assert!(!calls().iter().any(|line| line.contains("/attachments")));
        }
        return;
    }
    let result = if mode == "concurrent" {
        std::thread::scope(|s| {
            let other = s.spawn(|| upsert(&args));
            let mut pair = [upsert(&args), other.join().unwrap()];
            pair.sort_by_key(|v| v.status.code());
            let [first, second] = pair;
            expect(&second, 3);
            assert!(err(&second).contains("prior-attempt"));
            first
        })
    } else {
        upsert(&args)
    };
    match mode {
        "create-lost" | "upload-lost" => {
            expect(&result, 3);
            assert_eq!(writes().len(), 1);
            let before = calls();
            fs::remove_file(MANIFEST).unwrap();
            let text = WIKI.replace("Store", "Save");
            fs::write(&file, &text).unwrap();
            plan["wiki_sha256"] = json!(digest(text));
            plan["review_id"] = json!("10");
            save(CONTEXT, &plan);
            let retry = upsert(&args);
            expect(&retry, 3);
            assert!(err(&retry).contains("prior-attempt"));
            fs::remove_file(CONTEXT).unwrap();
            let fallback = upsert(&["--summary", "--create", KEY, &file]);
            expect(&fallback, 3);
            assert!(err(&fallback).contains("reconciliation"));
            assert_eq!(calls(), before)
        }
        "rest-edit-unchanged"
        | "edit-dropped-question"
        | "edit-discussed-unlinked"
        | "edit-discussed-no-evidence"
        | "rest-edit-with-media"
        | "rest-edit-with-inline-media"
        | "rest-edit-no-capture" => {
            let reason = match mode {
                "rest-edit-unchanged" => "action=unchanged id=17",
                "edit-dropped-question" | "edit-discussed-unlinked" => {
                    "prior questions must keep their exact text"
                }
                "edit-discussed-no-evidence" => "discussed entries",
                _ => "previous-comment media must be preserved",
            };
            expect(&result, if mode == "rest-edit-unchanged" { 0 } else { 3 });
            assert!(err(&result).contains(reason), "{}", err(&result));
            assert!(writes().is_empty());
            assert_eq!(read("comments")[0], old)
        }
        _ => verify(mode, edit, &result),
    }
}
fn verify(mode: &str, edit: bool, result: &Output) {
    let why = match mode {
        "legacy-byline" | "previous" | "foreign-comment" | "visibility" | "manual"
        | "jsm-unknown" => "previous-comment",
        "target" => "destination",
        "actor" => "identity",
        "issue" | "unknown-project" => "issue",
        "superseded" | "review-before-comment" | "head-moved" | "review-moved" => "review",
        "no-context" => "publication-context",
        "wiki-change" => "approved-wiki",
        "partial" => "comment-snapshot",
        "sync" => "media",
        "mismatched-readback" | "edit-mention-other" => "readback-body id=17",
        "sync-edit" => "comment-intent",
        "rest-edit-stale" => "readback-body",
        _ => "",
    };
    let post = format!("POST {ISSUE}/comment");
    let put = format!("PUT {ISSUE}/comment/17");
    let upload = format!("POST {ISSUE}/attachments");
    if !why.is_empty() {
        expect(result, 3);
        assert!(err(result).contains(why), "{}", err(result));
        let expected = match mode {
            "mismatched-readback" | "edit-mention-other" => vec![put],
            "review-before-comment" => vec![upload; 3],
            _ => vec![],
        };
        assert_eq!(writes(), expected);
        if matches!(mode, "sync" | "sync-edit") {
            assert!(Path::new("intent-blocked").is_file())
        }
        return;
    }
    published(result, "17");
    let comments = read("comments");
    let body = &comments[0]["body"];
    let text = body.to_string();
    if edit && !matches!(mode, "rest-edit-add-media" | "rest-edit-protect-media") {
        assert_eq!(writes(), vec![put]);
        assert!(
            text.contains("Store a complete delivery")
                && text.contains("Store and Release are available")
        );
        assert_eq!(
            calls()
                .iter()
                .filter(|v| **v == format!("GET {ISSUE}/comment/17"))
                .count(),
            3
        );
        if mode == "edit-discussed-question" {
            for phrase in [
                "Discussed after the previous review: the question Should staff retain access?",
                &format!("{URL}?focusedCommentId=42"),
                "actual: Failed asserting that 0 is identical to 1.",
                &format!("https://github.com/example/project/blob/{HEAD}/src/Save.php#L2"),
            ] {
                assert!(text.contains(phrase))
            }
        }
        if matches!(mode, "edit-answers" | "edit-mention" | "edit-mention-other") {
            assert!(
                text.contains("Should staff retain access? Blocks the merge.")
                    && text.contains("The code matches.")
            )
        }
    } else if matches!(mode, "text" | "concurrent" | "qa-flip") {
        assert_eq!(writes(), vec![post]);
        assert!(
            err(result).contains("no eligible verified images") && !text.contains("mediaSingle")
        );
    } else {
        let section = body["content"]
            .as_array()
            .unwrap()
            .iter()
            .find(|item| item["attrs"]["title"] == "❌ Findings from the code review")
            .unwrap();
        let items = section["content"][1]["content"].as_array().unwrap();
        assert_eq!(items.len(), 2);
        let first = items[0]["content"].as_array().unwrap();
        let second = items[1]["content"].as_array().unwrap();
        let n = match mode {
            "no-area" | "wrong-area" | "bad-sentence" | "no-base" | "late-base" => {
                let reason = match mode {
                    "no-area" => "does not name its area and versions",
                    "wrong-area" => "do not match the captures",
                    "bad-sentence" => "state sentence",
                    _ => "text only",
                };
                assert_eq!((first.len(), second.len()), (6, 4));
                assert!(err(result).contains(reason) && err(result).contains("text only"));
                if mode == "late-base" { 3 } else { 1 }
            }
            "capture-security" | "capture-unverified" | "wrong-link" | "fabricated-id"
            | "absent-id" | "missing-bold" | "wrong-alt" | "duplicate-asset" | "wrong-caption" => {
                let reason = match mode {
                    "capture-security" | "absent-id" => {
                        "is not a new, non-security finding of the reviewed head"
                    }
                    "fabricated-id" => "an f- id is made up by the tester",
                    "capture-unverified" => "the independent evidence approves 0 captures",
                    "wrong-link" => "the finding link line does not match the record line",
                    _ => "text only",
                };
                assert_eq!((first.len(), second.len()), (4, 8));
                assert!(err(result).contains(reason), "{mode} {}", err(result));
                2
            }
            "sentence-mismatch" => {
                assert_eq!((first.len(), second.len()), (4, 8));
                assert!(err(result).contains(
                    "the state sentence of the manifest differs from the independent capture"
                ));
                2
            }
            "media"
            | "legacy-review"
            | "platform"
            | "rest-edit-add-media"
            | "rest-edit-protect-media" => {
                if mode == "rest-edit-protect-media" {
                    assert!(!text.contains(&media_id(1)))
                }
                check_images(first, "❌ Saving", &[(41, "HEAD – Uložení selhalo.")]);
                check_images(
                    second,
                    "❌ Sending",
                    &[
                        (
                            40,
                            "Before the change (BASE) – Zásilka přešla do stavu Odesláno.",
                        ),
                        (42, "After the change (HEAD) – Odeslání selhalo."),
                    ],
                );
                3
            }
            _ => panic!("unrecognized test case {mode}"),
        };
        let mut expected = vec![upload; n];
        expected.push(if edit { put } else { post });
        assert_eq!(writes(), expected)
    }
    assert!(
        fs::read_to_string(".codex/run/fixture.audit")
            .unwrap()
            .contains("publication verified (exit 0)")
    )
}
fn check_images(items: &[Value], prefix: &str, captions: &[(usize, &str)]) {
    assert_eq!(items.len(), 4 + captions.len() * 2);
    assert_eq!(items[items.len() - 2]["content"][0]["text"], "Fix: ");
    assert!(
        items[0]["content"][0]["text"]
            .as_str()
            .unwrap()
            .starts_with(prefix)
    );
    assert_eq!(items[0]["content"][1]["text"], " (bug)");
    for (i, &(id, caption)) in captions.iter().enumerate() {
        let offset = (i + 1) * 2;
        assert_eq!(
            items[offset]["content"],
            json!([{"type":"text","text":caption,"marks":[{"type":"strong"}]}])
        );
        assert_eq!(items[offset + 1]["attrs"], json!({"layout":"align-start"}));
        let node = &items[offset + 1]["content"][0];
        assert_eq!(node["type"], "media");
        assert_eq!(node["attrs"]["id"], media_id(id));
        assert_eq!(node["attrs"]["alt"], caption);
        assert_eq!(node["attrs"]["type"], "file");
        assert_eq!(node["attrs"]["collection"], "");
    }
}
