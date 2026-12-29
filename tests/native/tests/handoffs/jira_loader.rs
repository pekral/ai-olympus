use super::*;
const KEY: &str = "ACME-1234";
const SITE: &str = "acme.atlassian.net";
struct Loader(tempfile::TempDir);
impl Loader {
    fn new() -> Self {
        let tmp = tempfile::tempdir().unwrap();
        let dir = tmp.path();
        let local = dir.join(".local/bin");
        fs::create_dir_all(&local).unwrap();
        for name in ["ai-agent-policy", "ai-review-engine", "ai-team"] {
            fs::copy(bin(name), local.join(name)).unwrap();
        }
        success(
            Command::new("rustc")
                .arg("--edition=2024")
                .arg(root().join("tests/native/tests/fixtures/jira_loader.rs"))
                .arg("-o")
                .arg(local.join("acli"))
                .output()
                .unwrap(),
        );
        Self(tmp)
    }
    fn command(&self) -> Command {
        let dir = self.0.path();
        let mut cmd = Command::new(bin("ai-team"));
        cmd.current_dir(dir)
            .env_clear()
            .env("PATH", dir.join(".local/bin"))
            .env("HOME", dir)
            .env("JIRA_SITE", SITE);
        cmd
    }
    fn write(&self, file: &str, v: &Value) {
        fs::write(self.0.path().join(file), v.to_string()).unwrap();
    }
    fn run(&self, key: &str, site: &str) -> std::process::Output {
        self.command()
            .env("JIRA_SITE", site)
            .args(["jira-load", key])
            .output()
            .unwrap()
    }
    fn load(&self, view: &Value) -> Value {
        self.write("view", view);
        json(&success(self.run(KEY, SITE)))
    }
}
fn paragraph(text: &str) -> Value {
    json!({"type":"paragraph","content":[{"type":"text","text":text}]})
}
fn doc(content: Value) -> Value {
    json!({"type":"doc","version":1,"content":content})
}
fn issue() -> Value {
    let actor = json!({"displayName":"Reporter","accountId":"acc-operator"});
    json!({"key":KEY,"changelog":{"histories":[history("acc-operator","description")],"total":1,"startAt":0},"fields":{
"summary":"Upload validation rejects valid PDFs","status":{"name":"In Progress"},"assignee":{"displayName":"Maintainer"},"reporter":actor,"creator":actor,
"parent":{"key":"ACME-1","fields":{"summary":"Epic"}},"issuelinks":[{"type":{"name":"Relates","outward":"relates to"},"outwardIssue":{"key":"ACME-5","fields":{"summary":"Linked"}}}],
"description":doc(json!([paragraph("Related: ACME-77, ACME-78, OTHER-9, ACME-77, ACME-1234, ACME-1 and ACME-5.")]))}})
}
fn history(actor: &str, field: &str) -> Value {
    json!({"author":{"accountId":actor},"items":[{"field":field}]})
}
fn comment(id: usize, name: &str, account: &str, body: &str) -> Value {
    json!({"id":id.to_string(),"author":{"displayName":name,"accountId":account,"accountType":"atlassian"},"body":body,"created":"2026-01-06T08:00:00.000+0100"})
}
#[test]
fn jira_keys_partial_reads_and_comment_parents() {
    let l = Loader::new();
    let dir = l.0.path();
    let fail = |key, exit, msg: &str| {
        let out = l.run(key, SITE);
        assert_eq!(out.status.code(), Some(exit), "{out:?}");
        assert!(
            out.stdout.is_empty() && String::from_utf8_lossy(&out.stderr).contains(msg),
            "{out:?}"
        );
    };
    fail("invalid", 1, "must be a bare key or a URL");
    assert!(!dir.join("calls").exists());
    let tool = dir.join(".local/bin/acli");
    fs::rename(&tool, dir.join("hidden")).unwrap();
    fail(KEY, 2, "required tool not found: acli");
    fs::rename(dir.join("hidden"), &tool).unwrap();
    fail(KEY, 3, "failed to fetch JIRA issue ACME-1234");
    let mut v = issue();
    let text = "A 2 MB PDF is rejected as too large.\nExpected: the upload succeeds.";
    v["fields"]["description"] = doc(Value::Array(text.lines().map(paragraph).collect()));
    let partial = l.load(&v);
    assert_eq!(partial["key"], KEY);
    assert_eq!(partial["comments"], json!([]));
    assert_eq!(partial["commentsComplete"], false);
    let mut second = comment(11, "Author", "author-1", "Ready for review.");
    second["parentId"] = json!(10);
    l.write(
        "comments",
        &json!({"comments":[comment(10,"Maintainer","author-1","Reproduced on staging."),second]}),
    );
    v["fields"]["comment"] = json!({"total":2,"comments":[]});
    l.write("view", &v);
    for input in [
        KEY,
        "https://acme.atlassian.net/browse/ACME-1234",
        "https://acme.atlassian.net/boards/1?a=b&selectedIssue=ACME-1234&c=d",
    ] {
        let data = json(&success(l.run(input, SITE)));
        assert_eq!(data["key"], KEY);
        assert!(data["url"].as_str().unwrap().contains(SITE));
        assert_eq!(data["summary"], "Upload validation rejects valid PDFs");
        assert_eq!(data["status"], "In Progress");
        assert_eq!(data["assignee"], "Maintainer");
        assert_eq!(data["descriptionText"], text);
        assert_eq!(data["descriptionAdf"], v["fields"]["description"]);
        assert_eq!(data["comments"][0]["author"], "Maintainer");
        assert_eq!(data["comments"][0]["body"], "Reproduced on staging.");
        for field in ["reportTimelineComplete", "commentParentsComplete"] {
            assert_eq!(data[field], true, "{field} {data}");
        }
        assert!(data["comments"][0]["parentId"].is_null());
        assert_eq!(data["comments"][1]["parentId"], "10");
        for c in data["comments"].as_array().unwrap() {
            assert_eq!(c["authorKind"], "human");
        }
    }
    assert!(
        fs::read_to_string(dir.join("calls"))
            .unwrap()
            .contains("workitem view ACME-1234")
    );
}
#[test]
fn jira_links_require_trusted_authorship_and_complete_history() {
    let l = Loader::new();
    l.write("comments",&json!({"comments":[comment(1,"Maintainer","other","Also ACME-80."),comment(2,"Stranger","stranger","ACME-81"),comment(3,"Maintainer","other","ACME-82 _cr-comment:actor=0123456789abcdef_")]}));
    let check = |v: &Value, trusted: bool| {
        let d = l.load(v);
        assert_eq!(d["descriptionTrusted"], trusted, "{d}");
        assert_eq!(
            d["mentionedKeys"],
            if trusted {
                json!(["ACME-77", "ACME-78", "ACME-80"])
            } else {
                json!(["ACME-80"])
            }
        );
        assert_eq!(
            d["mentionedKeysComplete"],
            l.0.path().join("search").exists()
        );
    };
    check(&issue(), false);
    l.write(
        "search",
        &json!({"fields":{"assignee":{"accountId":"acc-operator"}}}),
    );
    check(&issue(), true);
    for field in ["description", "reporter", "status"] {
        let mut v = issue();
        v["changelog"]["histories"]
            .as_array_mut()
            .unwrap()
            .push(history("stranger", field));
        v["changelog"]["total"] = json!(2);
        check(&v, field == "status");
    }
    for field in ["creator", "reporter"] {
        let mut v = issue();
        v["fields"][field]["accountId"] = json!("different-actor");
        check(&v, false);
    }
    let mut v = issue();
    v["fields"]["creator"] = Value::Null;
    check(&v, false);
    let mut v = issue();
    v["changelog"]["total"] = json!(2);
    check(&v, false);
    v["changelog"]["histories"] = json!("unreadable");
    check(&v, false);
    v.as_object_mut().unwrap().remove("changelog");
    check(&v, false);
    v["fields"]["reporter"]["accountId"] = json!("reporter");
    for (account, key) in [("acc-operator", "ACME-83"), ("reporter", "ACME-84")] {
        l.write("comments",&json!({"comments":[comment(1,"User",account,key),comment(2,"Other","other","ACME-85"),comment(3,"User",account,"ACME-88 _cr-comment:actor=0123456789abcdef_")]}));
        let d = l.load(&v);
        assert_eq!(d["mentionedKeys"], json!([key]));
        assert_eq!(d["descriptionTrusted"], false);
    }
    l.write("comments", &json!({"comments":[]}));
    for n in [0usize, 20, 21] {
        let mut v = issue();
        let text = (100..100 + n)
            .map(|i| format!("ACME-{i}"))
            .collect::<Vec<_>>()
            .join(" ");
        v["fields"]["description"] = doc(json!([paragraph(&text)]));
        let d = l.load(&v);
        assert_eq!(d["reporterAccountId"], "acc-operator");
        assert_eq!(d["mentionedKeys"].as_array().unwrap().len(), n.min(20));
        assert_eq!(d["mentionedKeysComplete"], n <= 20);
    }
}

fn project(data: &Value) -> Value {
    json(&success(invoke(
        Command::new(bin("ai-team")).args(["comments", "jira"]),
        data.to_string().as_bytes(),
    )))
}
#[test]
fn jira_adf_and_flattened_fallback_survive_projection() {
    let l = Loader::new();
    let mut v = issue();
    let intro = json!({"type":"paragraph","content":[{"type":"mention","attrs":{"id":"fixture","text":"@Operator"}},{"type":"text","text":" děkuju za dotazy:"},{"type":"hardBreak"},{"type":"text","text":"ad "},{"type":"emoji","attrs":{"shortName":":1_one_circle_red:","text":":1_one_circle_red:"}},{"type":"text","text":" . "},{"type":"text","text":"AC7 — „open (human)“","marks":[{"type":"strong"}]}]});
    let nested = json!({"type":"orderedList","attrs":{"order":1},"content":[{"type":"listItem","content":[{"type":"paragraph","content":[{"type":"text","text":"plán F2","marks":[{"type":"link","attrs":{"href":"https://example.com/f2"}}]}]}]}]});
    let decision = " tuhle část měření v rámci F1 úplně vynecháme. To by mělo být součástí až F2";
    let bullets = json!({"type":"bulletList","content":[{"type":"listItem","content":[paragraph(decision)]},{"type":"listItem","content":[paragraph("v F1 půjde čistě o rozdělování kontaktů"),nested]}]});
    let body = doc(
        json!([intro,bullets,{"type":"rule"},{"type":"paragraph","content":[{"type":"inlineCard","attrs":{"url":"https://acme.atlassian.net/browse/ACME-1"}}]}]),
    );
    v["fields"]["comment"] = json!({"total":2,"comments":[{"id":"116641","body":body}]});
    l.write("comments",&json!({"comments":[{"id":"116641","author":"Operator","body":"flattened"},{"id":"116700","author":"Maintainer","body":"Flattened text only."}]}));
    l.write("view", &v);
    let result = l.run(KEY, SITE);
    assert!(
        String::from_utf8_lossy(&result.stderr)
            .contains("embedded 1 fewer comments than ACME-1234 carries")
    );
    let d = json(&success(result));
    assert_eq!(d["comments"][0]["author"], "Operator");
    let expected = format!(
        "@Operator děkuju za dotazy:\nad :1_one_circle_red: . AC7 — „open (human)“\n- {decision}\n- v F1 půjde čistě o rozdělování kontaktů\n  1. plán F2 (https://example.com/f2)\n---\nhttps://acme.atlassian.net/browse/ACME-1"
    );
    for rows in [&d["comments"], &project(&d)] {
        assert_eq!(rows[0]["id"], "116641");
        assert_eq!(rows[0]["body"], expected);
        assert_eq!(rows[1]["id"], "116700");
        assert_eq!(rows[1]["body"], "Flattened text only.");
    }
    let dates: Vec<_> = ["1700000000000", "1e25", "-99999999999999999999"]
        .into_iter()
        .map(|timestamp| json!({"type":"date","attrs":{"timestamp":timestamp}}))
        .collect();
    v["fields"]["comment"]["comments"][0]["body"] =
        doc(json!([{"type":"paragraph","content":dates}]));
    assert_eq!(
        l.load(&v)["comments"][0]["body"],
        "2023-11-141e25-99999999999999999999"
    );
}
fn file(id: u64, name: &str) -> Value {
    json!({"id":id,"filename":name,"mimeType":"text/plain","content":format!("https://{SITE}/rest/api/3/attachment/content/{id}")})
}
fn media(name: &str) -> Value {
    json!({"type":"mediaSingle","content":[{"type":"media","attrs":{"id":format!("media-{name}"),"alt":name,"type":"file"}}]})
}
fn subtask(l: &Loader, v: &mut Value) {
    v["fields"]["subtasks"] = json!([{"key":"ACME-2","fields":{"summary":"Prepare"}}]);
    l.write("subtask",&json!({"key":"ACME-2","fields":{"attachment":[file(10600,"sub-notes.txt")],"description":doc(json!([media("sub-notes.txt")]))}}));
}
#[test]
fn jira_attachments_resolve_only_unique_names_and_configured_sites() {
    let l = Loader::new();
    let mut v = issue();
    let fetch = "~/.local/bin/ai-team download-attachments <skills> jira ACME-1234";
    l.write(
        "comments",
        &json!({"comments":[comment(10001,"Maintainer","user","flattened")]}),
    );
    assert!(l.load(&v)["attachmentsFetch"].is_null());
    v["fields"]["attachment"] = json!([
        file(10500, "error.png"),
        file(10501, "log.txt"),
        file(10502, "log.txt")
    ]);
    v["fields"]["comment"] = json!({"comments":[{"id":"10001","body":doc(json!([paragraph("The upload fails:"),media("error.png"),media("log.txt")]))}]});
    let d = l.load(&v);
    assert_eq!(d["attachmentsFetch"], fetch);
    assert_eq!(d["attachments"][0]["id"], "10500");
    assert_eq!(
        d["comments"][0]["body"],
        "The upload fails:\n[attachment: error.png]\n[attachment: log.txt]"
    );
    for rows in [&d["comments"], &project(&d)] {
        assert_eq!(
            rows[0]["mediaRefs"],
            json!([{"adfId":"media-error.png","altText":"error.png","attachmentId":"10500"},{"adfId":"media-log.txt","altText":"log.txt","attachmentId":null}])
        );
    }
    let mut v = issue();
    subtask(&l, &mut v);
    let d = l.load(&v);
    assert_eq!(d["attachmentsFetch"], fetch);
    let sub = &d["subtasks"][0];
    assert_eq!(sub["attachments"][0]["id"], "10600");
    assert_eq!(
        sub["descriptionMediaRefs"],
        json!([{"adfId":"media-sub-notes.txt","altText":"sub-notes.txt","attachmentId":"10600"}])
    );
    let mut v = issue();
    let internal =
        "https://jira-prod-eu-33-as-3.prod.atl-paas.net/rest/api/3/attachment/content/77223";
    let cdn = "https://cdn.example.com/rest/api/3/attachment/content/77224";
    v["fields"]["attachment"] = json!([{"id":"77223","filename":"error.png","content":internal},{"id":"77224","filename":"other.png","content":cdn}]);
    l.write("view", &v);
    for arg in [
        KEY,
        "https://evil.example/browse/ACME-1234",
        "https://evil.example:8443/browse/ACME-1234",
    ] {
        let d = json(&success(l.run(arg, SITE)));
        assert_eq!(
            d["attachments"][0]["contentUrl"],
            "https://acme.atlassian.net/rest/api/3/attachment/content/77223"
        );
        assert_eq!(d["attachments"][1]["contentUrl"], cdn);
    }
    let invalid = l.run(
        "https://acme.atlassian.net@evil.example/browse/ACME-1234",
        SITE,
    );
    assert_eq!(invalid.status.code(), Some(1));
    assert!(invalid.stdout.is_empty());
    for site in [
        "evil.example",
        "",
        "acme.atlassian.net:8443",
        "acme.atlassian.net@evil.example",
    ] {
        assert_eq!(
            json(&success(l.run(KEY, site)))["attachments"][0]["contentUrl"],
            internal
        );
    }
}

#[test]
fn jira_downloads_use_fresh_private_directories_and_keep_source_references() {
    use std::os::unix::fs::PermissionsExt;
    let l = Loader::new();
    let dir = l.0.path();
    let local = dir.join(".local/bin");
    for name in ["file", "jq", "curl"] {
        fs::copy(local.join("acli"), local.join(name)).unwrap();
    }
    let scratch = dir.join("scratch");
    let safe = scratch.join("attachments/jira/safe");
    fs::create_dir_all(&safe).unwrap();
    fs::write(safe.join("000__notes.txt"), "left behind").unwrap();
    let mut v = issue();
    v["fields"]["attachment"] = json!([
        file(10500, "notes.txt"),
        file(10501, "log.txt"),
        file(10502, "other.txt")
    ]);
    v["fields"]["description"] = doc(json!([media("notes.txt")]));
    v["fields"]["comment"] =
        json!({"comments":[{"id":"10001","body":doc(json!([media("log.txt")]))}]});
    subtask(&l, &mut v);
    l.write("view", &v);
    l.write(
        "comments",
        &json!({"comments":[comment(10001,"Maintainer","user","flattened")]}),
    );
    for _ in 0..2 {
        success(
            l.command()
                .env("CLAUDE_SCRATCHPAD_DIR", &scratch)
                .env("JIRA_API_EMAIL", "test@example.invalid")
                .env("JIRA_API_TOKEN", "synthetic")
                .arg("download-attachments")
                .arg(root().join("skills"))
                .args(["jira", KEY])
                .output()
                .unwrap(),
        );
    }
    let mut count = 0;
    for entry in fs::read_dir(&scratch).unwrap() {
        let path = entry.unwrap().path();
        if path.ends_with("attachments") {
            continue;
        }
        count += 1;
        assert_eq!(path.metadata().unwrap().permissions().mode() & 0o777, 0o700);
        let data = json(&fs::read(path.join("jira/attachments-manifest.json")).unwrap());
        let rows = data["attachments"].as_array().unwrap();
        let refs: Vec<_> = rows
            .iter()
            .map(|r| json!([r["name"], r["referencedBy"]]))
            .collect();
        assert_eq!(
            json!(refs),
            json!([
                ["notes.txt", ["description"]],
                ["log.txt", ["comment:10001"]],
                ["other.txt", []],
                ["sub-notes.txt", ["ACME-2:description"]]
            ])
        );
    }
    assert_eq!(count, 2);
    assert!(
        !scratch
            .join("attachments/jira/attachments-manifest.json")
            .exists()
    );
    assert_eq!(
        fs::read_to_string(safe.join("000__notes.txt")).unwrap(),
        "left behind"
    );
}

#[test]
fn jira_merge_plan_checks_ownership_replies_and_partial_threads() {
    let l = Loader::new();
    l.write(
        "search",
        &json!({"issues":[{"fields":{"assignee":{"accountId":"acc-agent"}}}]}),
    );
    let marker = "_cr-comment:actor=58a95c78e3beee83_";
    let review = |id, text: &str| {
        let mut c = comment(id, "Agent", "acc-agent", "");
        c["body"] = doc(json!([paragraph(text)]));
        c
    };
    let run = |rows: Vec<Value>, complete: bool| {
        let mut view = issue();
        view["fields"]["comment"] = json!({"comments":rows,"total":rows.len(),"startAt":0});
        l.write("view", &view);
        if complete {
            let mut list = rows;
            for c in &mut list {
                c.as_object_mut().unwrap().remove("visibility");
                c["author"].as_object_mut().unwrap().remove("accountId");
            }
            l.write("comments", &json!({"comments":list}));
        } else {
            fs::remove_file(l.0.path().join("comments")).unwrap();
        }
        let out = l
            .command()
            .args(["merge-plan", "skills", "plan", KEY])
            .output()
            .unwrap();
        assert_eq!(
            out.status.code(),
            Some(if complete { 0 } else { 5 }),
            "{out:?}"
        );
        json(&out.stdout)
    };
    let first = review(10001, &format!("Round 1: 3 findings. {marker}"));
    let last = review(10003, &format!("Round 3: 0 findings. {marker}"));
    let mut copied = review(10002, &format!("Round 2: copied. {marker}"));
    copied["author"]["accountId"] = json!("acc-other");
    let mut hidden = review(10004, &format!("Internal only. {marker}"));
    hidden["visibility"] = json!({"type":"role","value":"Developers"});
    let plan = run(vec![first.clone(), copied, last.clone(), hidden], true);
    assert_eq!(plan["tracker"], "jira");
    for (n, class) in ["review", "other", "review", "other"].iter().enumerate() {
        assert_eq!(plan["comments"][n]["class"], *class, "{plan}");
    }
    assert_eq!(plan["carrier"], "10003");
    assert_eq!(plan["delete"], json!(["10001"]));
    for prefix in ["", "🤖 "] {
        let summary = review(10002, &format!("\n{prefix}AI Olympus · A model summary."));
        let plan = run(vec![first.clone(), summary, last.clone()], true);
        assert_eq!(plan["comments"][1]["class"], "other");
        for key in ["operatorCandidates", "delete"] {
            assert!(!plan[key].as_array().unwrap().contains(&json!("10002")));
        }
    }
    let second = review(10002, &format!("Second review. {marker}"));
    let reply = review(
        10003,
        "AI Olympus · My reply to https://example.atlassian.net/browse/ACME-1234?focusedCommentId=10001",
    );
    let plan = run(vec![first.clone(), second, reply], true);
    assert_eq!(plan["comments"][2]["class"], "other");
    assert_eq!(plan["comments"][0]["reply"], true);
    assert!(!plan["delete"].as_array().unwrap().contains(&json!("10001")));
    let mut edited = first.clone();
    edited["body"] = doc(json!([
        paragraph("Round 1: 3 findings."),
        paragraph("Decision: keep the limit."),
        paragraph(&format!("{marker} lines=04786c35"))
    ]));
    let plan = run(vec![edited, last.clone()], true);
    assert_eq!(
        plan["comments"][0]["operatorLines"],
        json!(["Decision: keep the limit."])
    );
    assert_eq!(plan["comments"][1]["operatorLines"], json!([]));
    assert_eq!(plan["delete"], json!(["10001"]));
    let stopped = run(vec![first, last], false);
    assert!(
        stopped["stop"]
            .as_str()
            .unwrap()
            .contains("shorter than the thread")
    );
    assert_eq!(stopped["merge"], json!([]));
    assert_eq!(stopped["delete"], json!([]));
}
#[test]
fn jira_rechecks_replies_accounts_and_operator_edits_before_deleting() {
    let loader = Loader::new();
    let dir = loader.0.path();
    let marker = "_cr-comment:actor=58a95c78e3beee83_";
    let make = |id, account: &str, lines: &[&str]| {
        let mut c = comment(id, "Agent", account, "");
        c["body"] = doc(Value::Array(
            lines.iter().map(|line| paragraph(line)).collect(),
        ));
        c
    };
    let first = make(10001, "acc-agent", &["Round 1: the limit is 2 MB.", marker]);
    let last = make(10003, "acc-agent", &["Round 2: merged.", marker]);
    let run = |rows: &[Value], mode: &str, exit| {
        let total = rows.len() + usize::from(mode == "hidden");
        loader.write(
            "view",
            &json!({"key":KEY,"fields":{"comment":{"comments":rows,"total":total}}}),
        );
        loader.write(
            "after",
            &json!({"key":KEY,"fields":{"comment":{"comments":&rows[1..],"total":rows.len()-1}}}),
        );
        let account = if mode == "missing" {
            json!([])
        } else {
            json!({"issues":[{"fields":{"assignee":{"accountId":"acc-agent"}}}]})
        };
        loader.write("search", &account);
        fs::write(dir.join("deleted"), "").unwrap();
        fs::write(dir.join("calls"), "").unwrap();
        let id = if mode == "same" { "10003" } else { "10001" };
        let out = loader
            .command()
            .arg("delete-comment")
            .arg(root().join("skills"))
            .args(["--", "jira", "--review-merge", KEY, id, "10003"])
            .output()
            .unwrap();
        let calls = fs::read_to_string(dir.join("calls")).unwrap();
        assert_eq!(
            out.status.code(),
            Some(exit),
            "{mode} {rows:?} {out:?} {calls}"
        );
        assert_eq!(calls.contains("comment delete"), exit == 0);
        assert_eq!(
            fs::read_to_string(dir.join("deleted")).unwrap(),
            if exit == 0 { "10001" } else { "" }
        );
        if exit == 0 {
            assert!(String::from_utf8_lossy(&out.stdout).contains("deleted id=10001"));
        }
        if mode == "hidden" {
            assert!(String::from_utf8_lossy(&out.stderr).contains("embeds fewer comments"));
        }
    };
    let other = make(10002, "acc-other", &["Thanks, I will check it tomorrow."]);
    run(&[first.clone(), other, last.clone()], "ok", 0);
    for (mode, exit) in [("hidden", 3), ("same", 4), ("missing", 3)] {
        run(&[first.clone(), last.clone()], mode, exit);
    }
    let copied = make(10001, "acc-other", &["Copied.", marker]);
    run(&[copied.clone(), last.clone()], "copied", 4);
    run(
        &[copied, make(10003, "acc-other", &["Merged.", marker])],
        "both copied",
        4,
    );
    run(
        &[first.clone(), make(10003, "acc-agent", &["A plain note."])],
        "missing marker",
        4,
    );
    run(
        &[
            make(
                10001,
                "acc-agent",
                &[
                    "Round 1.",
                    marker,
                    "_merge-readiness:actor=abcdef0123456789_",
                ],
            ),
            last.clone(),
        ],
        "other marker",
        4,
    );
    let url = "https://example.atlassian.net/browse/ACME-1234?focusedCommentId=10001";
    let byline = make(
        10002,
        "acc-agent",
        &[&format!("AI Olympus · My reply to {url}")],
    );
    let quote = make(10002, "acc-other", &["Round 1: the limit is 2 MB. Why?"]);
    for mid in [byline, quote] {
        run(&[first.clone(), mid, last.clone()], "reply", 4);
    }
    for node in [
        json!({"type":"mention","attrs":{"id":"acc-agent","text":"@Agent"}}),
        json!({"type":"inlineCard","attrs":{"url":url}}),
        json!({"type":"blockCard","attrs":{"url":url}}),
        json!({"type":"text","text":"this finding","marks":[{"type":"link","attrs":{"href":url}}]}),
    ] {
        let mut reply = make(10002, "acc-other", &["please look again."]);
        reply["body"]["content"][0]["content"]
            .as_array_mut()
            .unwrap()
            .insert(0, node);
        run(&[first.clone(), reply, last.clone()], "linked", 4);
    }
    let line = "Decision: keep the 2 MB limit.";
    let marked = |mut c: Value| {
        let tail = c["body"]["content"]
            .as_array_mut()
            .unwrap()
            .last_mut()
            .unwrap();
        tail["content"][0]["marks"] = json!([{"type":"em"}]);
        c
    };
    let edited = marked(make(
        10001,
        "acc-agent",
        &[
            "Round 1: the limit is 2 MB.",
            line,
            "cr-comment:actor=58a95c78e3beee83 lines=1c281f44",
        ],
    ));
    for (text, exit) in [(line, 0), ("", 4), ("The operator kept the limit.", 4)] {
        let mut lines = vec!["Round 2: merged."];
        if !text.is_empty() {
            lines.push(text);
        }
        lines.push(marker.trim_matches('_'));
        run(
            &[edited.clone(), marked(make(10003, "acc-agent", &lines))],
            "edited",
            exit,
        );
    }
}
#[test]
fn jira_rechecks_explicit_update_targets() {
    let l = Loader::new();
    let dir = l.0.path();
    l.write(
        "search",
        &json!({"issues":[{"fields":{"assignee":{"accountId":"acc-agent"}}}]}),
    );
    let mut rows = Vec::new();
    for (id, account) in [
        (10001, "acc-agent"),
        (10002, "acc-other"),
        (10003, "acc-agent"),
        (10004, "acc-agent"),
    ] {
        let mut c = comment(id, "Agent", account, "");
        let mut lines = vec![paragraph("Previous")];
        if id != 10004 {
            lines.push(paragraph("_cr-comment:actor=58a95c78e3beee83_"));
        }
        c["body"] = doc(json!(lines));
        rows.push(c);
    }
    l.write(
        "view",
        &json!({"key":KEY,"fields":{"comment":{"comments":rows,"total":4}}}),
    );
    for (id, exit) in [("10002", 3), ("10004", 3), ("10099", 3), ("10001", 0)] {
        fs::write(dir.join("calls"), "").unwrap();
        let out = invoke(
            l.command()
                .args(["jira-upsert", "--comment-id", id, KEY, "-"]),
            b"h2. Current state\n\nMerged.\n",
        );
        let calls = fs::read_to_string(dir.join("calls")).unwrap();
        assert_eq!(out.status.code(), Some(exit), "{id} {out:?} {calls}");
        assert_eq!(
            calls.matches("comment update").count(),
            usize::from(exit == 0)
        );
        assert!(!calls.contains("comment create") && !calls.contains("comment add"));
        assert!(!calls.contains("comment delete"));
        assert_eq!(dir.join("updated").exists(), exit == 0);
        if exit == 0 {
            assert!(String::from_utf8_lossy(&out.stderr).contains("action=updated id=10001"));
            let payload = fs::read_to_string(dir.join("updated")).unwrap();
            assert!(
                payload.contains("Merged.")
                    && payload.contains("cr-comment:actor=58a95c78e3beee83")
            );
        }
    }
}

#[test]
fn shared_attachment_origin_requires_an_independently_bound_issue_id() {
    let host = "jira-prod-eu-33-as-3.prod.atl-paas.net";
    let view = json!({
        "key": "TEST-1",
        "id": "7",
        "self": format!("https://{host}/rest/api/3/issue/7"),
        "fields": {"attachment": [{
            "id": "24",
            "content": format!("https://{host}/rest/api/3/attachment/content/24")
        }]}
    })
    .to_string();
    for issue in [None, Some("8"), Some("7")] {
        let out = invoke(
            Command::new(bin("ai-agent-policy"))
                .args(["jira-origin", "example.atlassian.net", "TEST-1"])
                .args(issue),
            view.as_bytes(),
        );
        if issue == Some("7") {
            assert_eq!(success(out), format!("{host}\n").as_bytes());
        } else {
            assert!(!out.status.success());
            assert!(out.stdout.is_empty());
        }
    }
}

#[test]
fn claim_checks_ownership_without_reopening_finished_work() {
    let l = Loader::new();
    let dir = l.0.path();
    git(dir, &["init", "--quiet"]);
    fs::create_dir_all(dir.join("skills/code-review-jira")).unwrap();
    fs::write(dir.join("skills/code-review-jira/SKILL.md"), "fixture").unwrap();
    fs::create_dir_all(dir.join(".codex/run")).unwrap();
    symlink("/usr/bin/git", dir.join(".local/bin/git")).unwrap();
    symlink("/bin/date", dir.join(".local/bin/date")).unwrap();
    let ledger = dir.join(".codex/run/claim.audit");
    let run = |phase: &str, state: &str, target: &str, owner: &str, fail: bool, code: i32| {
        let mut v = issue();
        v["fields"]["status"]["name"] = json!(state);
        if state == "Archived" {
            v["fields"]["status"]["statusCategory"] = json!({"key":"done"});
        }
        if state == "Final" {
            v["fields"]["resolution"] = json!({"name":"Fixed"});
        }
        l.write("view", &v);
        v["fields"]["status"]["name"] = json!(target);
        l.write("after", &v);
        fs::write(dir.join("target"), target).unwrap();
        fs::write(&ledger, []).unwrap();
        fs::write(dir.join("calls"), []).unwrap();
        l.write("comments", &json!({"comments":[]}));
        l.write(
            "search",
            &match owner {
                "mine" => json!([{"key":KEY}]),
                "other" => json!([]),
                _ => Value::Null,
            },
        );
        if owner == "error" {
            fs::remove_file(dir.join("search")).unwrap();
        }
        let mut cmd = l.command();
        cmd.env("AUDIT_TRAIL_ROLE", "donatello")
            .env("AUDIT_TRAIL_FILE", &ledger)
            .env("JIRA_CODE_REVIEW_SYNONYMS", "Ke kontrole")
            .env("JIRA_READY_TO_MERGE_SYNONYMS", "Schváleno")
            .args(["jira-transition", phase, "skills", KEY]);
        if target == "Rozpracováno" {
            cmd.arg(target);
        }
        if fail {
            cmd.env("FAIL_TRANSITION", "yes");
        }
        let out = cmd.output().unwrap();
        let calls = fs::read_to_string(dir.join("calls")).unwrap();
        let audit = fs::read_to_string(&ledger).unwrap();
        let err = String::from_utf8(out.stderr).unwrap();
        assert_eq!(
            out.status.code(),
            Some(code),
            "{state} {owner}: {err} {calls} {audit}"
        );
        let changed = state == "Open" || phase == "code-review";
        let assigned = changed && !fail && phase == "in-progress";
        assert_eq!(
            calls.matches("workitem transition").count(),
            usize::from(changed)
        );
        assert_eq!(
            calls.matches("workitem assign").count(),
            usize::from(assigned)
        );
        let status = json(&fs::read(dir.join("view")).unwrap());
        assert_eq!(
            status["fields"]["status"]["name"],
            if changed && !fail { target } else { state }
        );
        if code == 0 {
            assert_eq!(out.stdout, b"https://acme.atlassian.net/browse/ACME-1234\n");
        } else {
            assert!(out.stdout.is_empty());
        }
        let rows = audit
            .lines()
            .map(|s| s.split('|').collect::<Vec<_>>())
            .collect::<Vec<_>>();
        assert_eq!(
            rows.len(),
            usize::from(changed) + usize::from(assigned),
            "{audit}"
        );
        for (i, r) in rows.iter().enumerate() {
            assert_eq!(r.len(), 5);
            assert_eq!(r[0], "donatello");
            assert_eq!(r[2], if fail { "note" } else { "external-write" });
            assert_eq!(
                r[3],
                if i == 0 {
                    format!("jira transition {KEY} to {target}")
                } else {
                    format!("jira assign {KEY} to the current acli user")
                }
            );
            assert_eq!(
                r[4],
                if fail {
                    "write failed (exit 4); the remote state was not verified"
                } else {
                    "ok (exit 0)"
                }
            );
        }
        (err, calls)
    };
    for target in ["In Progress", "Rozpracováno"] {
        assert!(
            run("in-progress", "Open", target, "mine", false, 0)
                .0
                .contains("assignee=@me")
        );
    }
    let claim = |state: &str, owner: &str, code| {
        run("in-progress", state, "In Progress", owner, false, code)
    };
    assert!(
        claim("Open", "other", 3)
            .0
            .contains("not assigned to currentUser()")
    );
    for state in ["In Progress", "Code Review", "Ke kontrole"] {
        let own = claim(state, "mine", 0).0;
        if state == "In Progress" {
            assert!(own.contains("action=noop") && own.contains("assignee=@me"));
        } else {
            assert!(own.contains(&format!("action=unchanged status={state}")));
        }
        assert!(
            claim(state, "other", 4)
                .0
                .contains("claimed by another run")
        );
        assert!(
            claim(state, "error", 3)
                .0
                .contains("could not verify who owns ACME-1234")
        );
    }
    for state in [
        "Ready to Merge",
        "Released",
        "Archived",
        "Final",
        "Nasazeno",
        "Schváleno",
        "Done",
        "Closed",
        "Resolved",
        "Cancelled",
        "Canceled",
        "Merged",
        "Hotovo",
        "Ready to Deploy",
        "Deployed",
        "Testování",
        "testovani",
    ] {
        for owner in ["mine", "other", "error"] {
            let calls = claim(state, owner, 4).1;
            assert!(
                !calls.contains("key = ACME-1234 AND assignee = currentUser()"),
                "{state} {owner} {calls}"
            );
        }
    }
    run("in-progress", "Open", "In Progress", "mine", true, 3);
    for fail in [true, false] {
        run(
            "code-review",
            "In Progress",
            "Code Review",
            "mine",
            fail,
            if fail { 3 } else { 0 },
        );
    }
}

#[test]
fn claim_context_keeps_the_preserved_assignment_out_of_current_criteria() {
    let l = Loader::new();
    l.write("comments", &json!({"comments":[]}));
    let mut v = issue();
    let wiki = "Current task.\n\n{expand:Acceptance criteria}\n# Keep the export.\n{expand}\n\n{expand:Original assignment}\nOld text.\n{expand}\n";
    let adf = json(&success(invoke(
        l.command().arg("wiki-to-adf"),
        wiki.as_bytes(),
    )));
    assert_eq!(adf["content"][1]["type"], "expand");
    assert_eq!(adf["content"][1]["content"][0]["type"], "orderedList");
    v["fields"]["description"] = adf;
    v["fields"]["attachment"] = json!([file(10500, "report.txt")]);
    let loaded = l.load(&v);
    assert_eq!(
        loaded["attachmentsFetch"],
        "~/.local/bin/ai-team download-attachments <skills> jira ACME-1234"
    );
    assert_eq!(loaded["descriptionOriginalText"], "Old text.");
    assert_eq!(
        loaded["descriptionSections"],
        json!([{"title":"Acceptance criteria","text":"1. Keep the export."}])
    );
    assert!(
        !loaded["descriptionAssignmentText"]
            .as_str()
            .unwrap()
            .contains("Old text.")
    );
    let brief = String::from_utf8(success(
        l.command()
            .args(["issue-context", "jira", "native", KEY])
            .output()
            .unwrap(),
    ))
    .unwrap();
    let (active,original)=brief.split_once("### Original assignment — preserved text, not a source of requirements, except a security requirement\n\n").unwrap();
    assert!(
        active.contains("### Description\n\nCurrent task.")
            && active.contains("1. Keep the export.")
    );
    assert!(!active.contains("Old text.") && original.starts_with("Old text."));
}
