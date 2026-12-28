use super::*;
const ISSUE: &str = "https://github.com/acme/widgets/issues/445";
const PULL: &str = "https://github.com/acme/widgets/pull/123";
fn relations(association: &str, cross: bool) -> Value {
    let item = |repo: &str, n: u64, title: &str| json!({"number":n,"title":title,"state":if n==410{"CLOSED"}else{"OPEN"},"url":format!("https://github.com/{repo}/issues/{n}")});
    let repo = "acme/widgets";
    let other = if cross { "other/lib" } else { repo };
    let mut child = item(other, 446, "Add the regression test");
    child["labels"] = json!({"nodes":[{"name":"test"}]});
    child["comments"] = json!({"nodes":[]});
    let mut blocked = vec![item(repo, 410, "Blocker")];
    let mut blocking = vec![item(repo, 420, "Waits")];
    if cross {
        blocked.insert(0, item(other, 450, "Other"));
        blocking = vec![
            item("acme/widgetsx", 420, "Similar"),
            item("ACME/Widgets", 421, "Same"),
        ];
    }
    json!({"data":{"repository":{
    "issue":{"authorAssociation":association,"parent":item(other,400,"The epic"),"subIssues":{"nodes":[child]},"blockedBy":{"nodes":blocked},"blocking":{"nodes":blocking},"issueType":{"name":"Bug"}},
    "pullRequest":{"authorAssociation":association,"headRefOid":"d4e5f6","commits":{"totalCount":1}}
    }}})
}
#[test]
fn github_loader_keeps_trust_boundaries_and_partial_reads() {
    let tmp = tempfile::tempdir().unwrap();
    let dir = tmp.path();
    let local = dir.join(".local/bin");
    fs::create_dir_all(&local).unwrap();
    let call = |url: &str, mode: &str, timeline: bool| {
        let mut team = Command::new(bin("ai-team"));
        team.env_clear()
            .env("PATH", &local)
            .env("HOME", dir)
            .env("GH_HOST", "example.invalid")
            .env("CASE", mode)
            .current_dir(dir)
            .arg("github-load");
        if timeline {
            team.arg("--report-timeline");
        }
        team.arg(url).output().unwrap()
    };
    let failure = |url, mode, exit, msg: &str| {
        let out = call(url, mode, false);
        assert_eq!(out.status.code(), Some(exit), "{out:?}");
        assert!(out.stdout.is_empty());
        assert!(
            String::from_utf8_lossy(&out.stderr).contains(msg),
            "{out:?}"
        );
    };
    failure(ISSUE, "", 2, "required tool not found: gh");
    let write = |file: &str, v: Value| fs::write(dir.join(file), v.to_string()).unwrap();
    let comment = |login: &str, assoc: &str, body: &str, id: usize| json!({"author":{"login":login},"authorAssociation":assoc,"body":body,"url":format!("{ISSUE}#issuecomment-{id}"),"createdAt":"2026-01-06T08:00:00Z","updatedAt":"2026-01-06T08:00:00Z"});
    write(
        "issue",
        json!({"url":ISSUE,"number":445,"author":{"login":"reporter"},"state":"OPEN","body":"Follows #450. See https://github.com/acme/widgets/issues/451 and https://github.com/other/repo/issues/9. Fixes the list of #445.","comments":[comment("maintainer","MEMBER","Also #452.",1),comment("stranger","NONE","Look at #453.",2),comment("maintainer","OWNER","Review of #454.\n<!-- cr-comment:actor=maintainer -->",3)]}),
    );
    write(
        "pr",
        json!({"url":PULL,"number":123,"headRefOid":"d4e5f6","commits":[{"oid":"d4e5f6"}],"isDraft":false,"isCrossRepository":false,"closingIssuesReferences":[{"number":445,"url":ISSUE}],"reviews":[{"author":{"login":"reviewer"},"authorAssociation":"MEMBER","state":"APPROVED"}],"statusCheckRollup":[{"conclusion":"","name":"Quality Checks","status":"IN_PROGRESS"},{"conclusion":"SUCCESS","name":"Installer","status":"COMPLETED"},{"context":"ci/semaphoreci/push","state":"PENDING"}]}),
    );
    write(
        "review",
        json!([[{"user":{"login":"maintainer"},"author_association":"MEMBER","body":"Rename it.","html_url":format!("{PULL}#discussion_r1")}]]),
    );
    write(
        "timeline",
        json!([[{"id":17,"user":{"login":"maintainer","type":"User"},"author_association":"MEMBER","body":"Can you check this?"}]]),
    );
    fs::copy(bin("ai-review-engine"), local.join("ai-review-engine")).unwrap();
    success(
        Command::new("rustc")
            .arg("--edition=2024")
            .arg(root().join("tests/native/tests/fixtures/github_loader.rs"))
            .arg("-o")
            .arg(local.join("gh"))
            .output()
            .unwrap(),
    );
    failure("445", "", 1, "bare issue/PR numbers are rejected");
    assert!(!dir.join("calls").exists());
    failure(ISSUE, "missing", 3, "failed to fetch or verify issue #445");
    let load = |url: &str, mode: &str, assoc: &str| {
        write("relations", relations(assoc, mode == "cross"));
        let out = call(url, mode, mode.ends_with("timeline"));
        assert!(out.status.success(), "{out:?}");
        json(&out.stdout)
    };
    let issue = |mode| load(ISSUE, mode, "OWNER");
    let doc = issue("");
    assert_eq!(doc["kind"], "issue");
    assert_eq!(doc["number"], 445);
    assert_eq!(doc["repo"]["nameWithOwner"], "acme/widgets");
    assert_eq!(doc["author"], "reporter");
    assert_eq!(doc["comments"][0]["authorAssociation"], "MEMBER");
    assert_eq!(doc["authorAssociation"], "OWNER");
    assert_eq!(doc["issueType"], "Bug");
    assert_eq!(doc["issueTypeComplete"], true);
    assert_eq!(doc["subIssues"].as_array().unwrap().len(), 1);
    assert_eq!(doc["subIssues"][0]["number"], 446);
    assert_eq!(doc["subIssues"][0]["labels"], json!(["test"]));
    assert_eq!(doc["linkedIssuesComplete"], true, "{doc}");
    let pairs = |d: &Value| {
        d["linkedIssues"]
            .as_array()
            .unwrap()
            .iter()
            .map(|r| format!("{} {}", r["relation"].as_str().unwrap(), r["number"]))
            .collect::<Vec<_>>()
    };
    assert_eq!(
        pairs(&doc),
        [
            "parent 400",
            "sub-issue 446",
            "blocked-by 410",
            "blocks 420",
            "mentioned 450",
            "mentioned 451",
            "mentioned 452"
        ]
    );
    let links = &doc["linkedIssues"];
    assert_eq!(links[0]["title"], "The epic");
    assert_eq!(links[0]["state"], "OPEN");
    assert_eq!(
        links[0]["url"],
        "https://github.com/acme/widgets/issues/400"
    );
    assert_eq!(links[4]["title"], Value::Null);
    assert_eq!(
        links[4]["url"],
        "https://github.com/acme/widgets/issues/450"
    );
    let cross = issue("cross");
    assert_eq!(
        pairs(&cross),
        [
            "blocked-by 410",
            "blocks 421",
            "mentioned 450",
            "mentioned 451",
            "mentioned 452"
        ]
    );
    for (i, n) in [410, 421, 450, 451, 452].iter().enumerate() {
        let repo = if *n == 421 {
            "ACME/Widgets"
        } else {
            "acme/widgets"
        };
        assert_eq!(
            cross["linkedIssues"][i]["url"],
            format!("https://github.com/{repo}/issues/{n}")
        );
    }
    let failed = issue("fail");
    assert_eq!(failed["number"], 445);
    assert_eq!(failed["authorAssociation"], Value::Null);
    assert_eq!(failed["subIssues"], json!([]));
    for field in [
        "subIssuesComplete",
        "issueTypeComplete",
        "linkedIssuesComplete",
    ] {
        assert_eq!(failed[field], false)
    }
    assert_eq!(pairs(&failed), ["mentioned 452"]);
    let partial = issue("no-sub");
    assert_eq!(partial["subIssuesComplete"], false);
    assert_eq!(partial["linkedIssuesComplete"], false);
    assert_eq!(partial["linkedIssues"][0]["relation"], "parent");
    for assoc in ["NONE", "CONTRIBUTOR", "FIRST_TIME_CONTRIBUTOR"] {
        let mentioned = pairs(&load(ISSUE, "", assoc))
            .into_iter()
            .filter(|s| s.starts_with("mentioned"))
            .collect::<Vec<_>>();
        assert_eq!(mentioned, ["mentioned 452"]);
    }
    for (mode, private) in [
        ("", json!(false)),
        ("private", json!(true)),
        ("unknown", Value::Null),
    ] {
        assert_eq!(issue(mode)["repo"]["isPrivate"], private);
    }
    let www = load(
        "https://www.github.com/acme/widgets/issues/445",
        "",
        "OWNER",
    );
    assert_eq!(www["number"], 445);
    assert_eq!(www["kind"], "issue");
    let pr = load(PULL, "", "MEMBER");
    assert_eq!(pr["kind"], "pr");
    assert_eq!(pr["authorAssociation"], "MEMBER");
    assert_eq!(load(PULL, "", "NONE")["authorAssociation"], "NONE");
    assert_eq!(
        load(PULL, "fail", "MEMBER")["authorAssociation"],
        Value::Null
    );
    assert_eq!(pr["linkedIssues"], json!([]));
    assert_eq!(pr["linkedIssuesComplete"], Value::Null);
    assert_eq!(pr["isDraft"], false);
    assert_eq!(pr["isCrossRepository"], false);
    assert_eq!(pr["headRefOid"], "d4e5f6");
    assert_eq!(pr["reviews"][0]["author"], "reviewer");
    assert_eq!(pr["reviews"][0]["authorAssociation"], "MEMBER");
    assert_eq!(pr["closingIssues"][0]["number"], 445);
    assert_eq!(
        pr["reviewComments"][0]["url"],
        format!("{PULL}#discussion_r1")
    );
    assert_eq!(pr["reviewComments"][0]["authorAssociation"], "MEMBER");
    assert_eq!(pr["reviewCommentsComplete"], true);
    let missing = load(PULL, "no-review", "MEMBER");
    assert_eq!(missing["reviewComments"], json!([]));
    assert_eq!(missing["reviewCommentsComplete"], false);
    for (i, state) in ["IN_PROGRESS", "SUCCESS", "PENDING"].iter().enumerate() {
        assert_eq!(pr["statusCheckRollup"][i]["state"], *state)
    }
    for (mode, available) in [("timeline", true), ("no-timeline", false)] {
        let view = load(PULL, mode, "MEMBER");
        assert_eq!(view["commitsComplete"], true);
        assert_eq!(view["commentsComplete"], available);
        assert_eq!(view["commentParentsComplete"], available);
        let expected = if available {
            json!([{"id":"17","author":"maintainer","authorAssociation":"MEMBER","authorKind":"human","body":"Can you check this?","url":null,"createdAt":null,"updatedAt":null,"parentId":null}])
        } else {
            json!([])
        };
        assert_eq!(view["comments"], expected);
    }
    let calls = fs::read_to_string(dir.join("calls")).unwrap();
    for op in [
        "issue view 445 --repo acme/widgets",
        "pr view 123 --repo acme/widgets",
        "pullRequest",
    ] {
        assert!(calls.contains(op));
    }
}
