use super::*;
const MARK: &str = "<!-- cr-comment:actor=bot -->";
const PR: &str = "https://github.com/acme/widgets/pull/42";
struct Publisher(tempfile::TempDir);
impl Publisher {
    fn new() -> Self {
        let tmp = tempfile::tempdir().unwrap();
        let local = tmp.path().join(".local/bin");
        fs::create_dir_all(&local).unwrap();
        for name in ["ai-agent-policy", "ai-review-engine"] {
            fs::copy(bin(name), local.join(name)).unwrap();
        }
        symlink(
            if std::path::Path::new("/bin/date").exists() {
                "/bin/date"
            } else {
                "/usr/bin/date"
            },
            local.join("date"),
        )
        .unwrap();
        success(
            Command::new("rustc")
                .arg("--edition=2024")
                .arg(root().join("tests/native/tests/fixtures/github_publish.rs"))
                .arg("-o")
                .arg(local.join("gh"))
                .output()
                .unwrap(),
        );
        Self(tmp)
    }
    fn run(
        &self,
        case: &str,
        list: Value,
        body: &str,
        ns: &str,
        opts: &[&str],
        expected: &str,
    ) -> (String, String) {
        let dir = self.0.path();
        fs::write(dir.join("list"), list.to_string()).unwrap();
        for file in ["calls", "payload", "publication.audit"] {
            fs::write(dir.join(file), "").unwrap();
        }
        let mut cmd = Command::new(bin("ai-team"));
        cmd.current_dir(dir)
            .env_clear()
            .env("PATH", dir.join(".local/bin"))
            .env("HOME", dir)
            .env("CASE", case)
            .env("AUDIT_TRAIL_ROLE", "publisher")
            .env("AUDIT_TRAIL_FILE", dir.join("publication.audit"))
            .arg("github-comment")
            .arg(root().join("skills"))
            .args(opts)
            .args([PR, "-"]);
        if ns != "cr-comment" {
            cmd.arg(ns);
        }
        let out = invoke(&mut cmd, body.as_bytes());
        let err = String::from_utf8(out.stderr).unwrap();
        let calls = fs::read_to_string(dir.join("calls")).unwrap();
        let payload = fs::read(dir.join("payload")).unwrap();
        let writes = calls
            .lines()
            .filter(|l| l.contains(" -X "))
            .collect::<Vec<_>>();
        let audit = fs::read_to_string(dir.join("publication.audit")).unwrap();
        if !matches!(expected, "502" | "959" | "960") {
            assert_eq!(out.status.code(), Some(3), "{body} {err} {calls}");
            assert!(
                out.stdout.is_empty() && err.contains(expected) && !err.contains("action=created"),
                "{err} {calls}"
            );
            assert_eq!(writes.len(), usize::from(case == "reject"), "{calls}");
            if case != "reject" {
                assert!(payload.is_empty());
            }
            return (String::new(), err);
        }
        assert!(out.status.success(), "{err} {calls}");
        let action = if expected == "960" {
            "created"
        } else {
            "updated"
        };
        let path = if expected == "960" {
            "42/comments -X POST".to_owned()
        } else {
            format!("comments/{expected} -X PATCH")
        };
        assert_eq!(
            writes,
            [format!("api repos/acme/widgets/issues/{path} --input -")]
        );
        if ns == "agent-note" || opts.contains(&"--create") {
            assert!(!calls.contains("--paginate") && !calls.contains("comments/901"));
        }
        assert!(
            err.contains(&format!("action={action} id={expected}")),
            "{err}"
        );
        let url = format!("{PR}#issuecomment-{expected}");
        assert!(String::from_utf8(out.stdout).unwrap().contains(&url));
        assert!(
            audit.contains(&format!("|external-write|{url}|{action} (exit 0)")),
            "{audit} {err}"
        );
        let data = json(&payload);
        let text = data["body"].as_str().unwrap();
        assert_eq!(data, json!({"body":text}));
        assert!(
            text.starts_with(&format!("{body}\n"))
                && text.contains(&format!("<!-- {ns}:actor=bot -->")),
            "{text}"
        );
        (text.to_owned(), err)
    }
}
fn row(id: u64, author: &str, body: &str) -> Value {
    json!({"id":id,"created_at":format!("2026-01-0{}T00:00:00Z",id%10),"user":{"login":author},"body":body})
}
#[test]
fn publication_respects_ownership_namespace_and_human_edits() {
    let p = Publisher::new();
    let ns = "cr-comment";
    let old = row(502, "bot", &format!("old round\n\n{MARK}"));
    let other = row(
        503,
        "someone",
        "other actor\n\n<!-- cr-comment:actor=someone -->",
    );
    p.run(
        "",
        json!([row(501, "someone", "unrelated"), old, other]),
        "Round two body",
        ns,
        &[],
        "502",
    );
    p.run(
        "",
        json!([old, row(503, "someone", MARK)]),
        "Next",
        ns,
        &[],
        "502",
    );
    p.run("", json!([other]), "Round one body", ns, &[], "960");
    p.run(
        "",
        json!([old]),
        "Namespaced body",
        "other-namespace",
        &[],
        "960",
    );
    p.run(
        "",
        json!([row(
            502,
            "bot",
            "## Pull-request body overflow\n\nAudit lines\n\n<!-- pr-body-overflow:actor=bot -->"
        )]),
        "## Pull-request body overflow\n\nAudit lines and one more",
        "pr-body-overflow",
        &[],
        "502",
    );
    p.run(
        "",
        json!([row(502, "bot", "<!-- agent-note:actor=bot -->")]),
        "New note",
        "agent-note",
        &[],
        "960",
    );
    p.run(
        "reject",
        json!([]),
        "Rejected body",
        ns,
        &[],
        "created request failed on acme/widgets#42: Resource not accessible by integration",
    );
    let (_, e) = p.run(
        "missing",
        json!([]),
        "Lookup down body",
        ns,
        &[],
        "comment lookup failed on acme/widgets#42, nothing was published",
    );
    assert!(e.contains("gh: Not Found (HTTP 404)"));
    let line = "Rozhodnuto: merge až po vydání 2.4.";
    let previous = format!("Round one body\n{line}\n\n<!-- cr-comment:lines=6047a8ca -->\n{MARK}");
    let (text, e) = p.run(
        "",
        json!([row(502, "bot", &previous)]),
        "Round two body",
        ns,
        &[],
        "502",
    );
    assert_eq!(
        text,
        format!("Round two body\n\n{line}\n\n<!-- cr-comment:lines=5a4be328 -->\n\n{MARK}")
    );
    assert!(e.contains(&format!("carried_lines=1\ncarried: {line}")));
    let (text, e) = p.run(
        "",
        json!([row(901, "bot", &previous)]),
        "Review findings",
        ns,
        &["--create"],
        "960",
    );
    assert!(!text.contains("Rozhodnuto") && !e.contains("carried:"));
}

#[test]
fn report_heads_and_inline_questions_are_bound_to_approved_arguments() {
    let p = Publisher::new();
    let ns = "cr-comment";
    let doc = "https://docs.example.com/forms";
    let question = "@author Which fixture covers that state?";
    let citation = format!("**What the documentation says:** {doc}");
    for (q, expected) in [
        (
            question.to_string(),
            "approved documentation link is absent",
        ),
        (
            format!("Which fixture covers that state?\n\n{citation}"),
            "does not name confirmed recipient",
        ),
        (
            format!(
                "@author is named elsewhere.\n\nWhich fixture covers that state?\n\n{citation}"
            ),
            "does not name a confirmed recipient",
        ),
        (
            format!(
                "Reference: {doc}\n\n{question}\n\n**What the documentation says:** https://docs.example.com/other"
            ),
            "unapproved documentation link",
        ),
        (
            format!(
                "@author is named elsewhere.\n\n@other Which fixture covers that state?\n\n{citation}"
            ),
            "unconfirmed recipient",
        ),
        (format!("{question}\n\n{citation}"), "960"),
    ] {
        p.run(
            "",
            json!([]),
            &q,
            ns,
            &[
                "--create",
                "--question-recipient",
                "author",
                "--documentation-link",
                doc,
            ],
            expected,
        );
    }
    let a = "a".repeat(40);
    let b = "b".repeat(40);
    fs::write(p.0.path().join("direct"),json!({"id":959,"user":{"login":"bot"},"issue_url":"https://api.github.com/repos/acme/widgets/issues/42","body":format!("Previous report\n\n<!-- cr-report-head:{a} -->\n{MARK}")}).to_string()).unwrap();
    let (text, _) = p.run(
        "",
        json!([]),
        "Updated review findings.",
        ns,
        &["--comment-id", "959", "--report-head", &b],
        "959",
    );
    assert!(text.contains(&format!("<!-- cr-report-head:{b} -->")) && !text.contains(&a));
    let (text, _) = p.run(
        "",
        json!([]),
        "I verified the scenario.",
        ns,
        &["--create", "--report-head", &a],
        "960",
    );
    assert_eq!(
        text,
        format!(
            "I verified the scenario.\n\n<!-- cr-comment:lines=92f42212 -->\n\n<!-- cr-report-head:{a} -->\n\n{MARK}"
        )
    );
}

#[test]
fn merge_decisions_are_validated_in_the_final_language_before_writing() {
    let p = Publisher::new();
    let ns = "merge-readiness";
    let opts = ["--merge-decision-count", "1"];
    let cs = [
        "--merge-decision-count",
        "1",
        "--merge-decision-language",
        "cs",
    ];
    let en_row =
        "Options: **A** implement in this PR · **B** file as a follow-up issue · **C** drop";
    let cs_row = "Možnosti: **A** zapracovat v tomto PR · **B** založit navazující úkol · **C** bod vypustit";
    let english = "## Decisions before merge";
    let wrong = "each merge decision must use the template A/B/C options";
    let body = format!(
        "Ready after the open decisions have an answer.\n\n{english}\n\n### 1. Link type\n{en_row}\nRecommendation: **B** — The example is outside the assignment.\n\n### 2. Usage note\n{en_row}\nRecommendation: **C** — The page already covers this."
    );
    p.run(
        "",
        json!([]),
        &body,
        ns,
        &["--merge-decision-count", "2"],
        "960",
    );
    let bad = "Options: **A** GitHub issue link · **B** pull-request link";
    for d in ["No decision required.".to_string(),format!("### 1. Link type\n{bad}"),format!("### 1. Link type\n```text\n{en_row}\n```"),"### 1. Link type\nOptions: **A** file as a follow-up issue · **B** implement in this PR · **C** drop".into()]{
p.run("",json!([]),&format!("Ready after the open decision has an answer.\n\n{english}\n\n{d}"),ns,&opts,wrong);
}
    let prev = format!(
        "Old report\n{bad}\n\n<!-- merge-readiness:lines=e187d860 -->\n<!-- merge-readiness:actor=bot -->"
    );
    p.run(
        "",
        json!([row(502, "bot", &prev)]),
        &format!("{english}\n\n### 1. Usage note\n{en_row}"),
        ns,
        &opts,
        wrong,
    );
    let heading = "## Rozhodnutí před sloučením\n\n### 1. Druh odkazu";
    for answer in [
        "",
        "\n\n### Už rozhodnuto\n- Ukázková věta — C — maintainer — [odpověď](https://github.com/acme/widgets/issues/42#issuecomment-286)",
    ] {
        let text = format!(
            "Připraveno ke sloučení po zodpovězení otázky.\n\n## Co se změnilo\n\n**Problém:** Chyběl příklad použití.\n**Příčina:** Dokumentace popisovala jen jednotlivé příkazy.\n**Výsledek:** Dokumentace teď ukazuje společný běh.\n\n{heading}\nMá druhý příklad odkazovat na úkol, nebo na pull request?\n{cs_row}\nDoporučení: **B** — Druhý příklad je mimo zadání.{answer}"
        );
        p.run("", json!([]), &text, ns, &cs, "960");
    }
    let visible = "## Co se změnilo\n\n**Příčina:** Chyběl popis společného běhu.";
    for (summary, answer) in [
        (visible, "\n\n### Už rozhodnuto\n- nic"),
        (visible, "\n\n### Už rozhodnuto"),
        ("## Co se změnilo\n\n**Příčina:**", ""),
        (
            "## Co se změnilo\n\n```text\n**Příčina:** Chyběl popis společného běhu.\n```",
            "",
        ),
        (
            "## Přehled\n\nKontroly prošly.\n\n## Co se změnilo\n\n**Příčina:** Chyběl popis společného běhu.",
            "",
        ),
        (
            "## Co se změnilo\n\n**Výsledek:** Dokumentace má příklad.",
            "",
        ),
    ] {
        p.run(
            "",
            json!([]),
            &format!("{summary}\n\n{heading}\n{cs_row}{answer}"),
            ns,
            &cs,
            "Czech report needs one visible Příčina",
        );
    }
    for options in [en_row.to_owned(), format!("{cs_row}\n{en_row}")] {
        p.run(
            "",
            json!([]),
            &format!("{visible}\n\n{heading}\n{options}"),
            ns,
            &cs,
            wrong,
        );
    }
}

const ISSUE: &str = "https://github.com/acme/widgets/issues/42";
fn issue_row(id: u64, login: &str, body: &str) -> Value {
    let mut c = row(id, login, body);
    c["issue_url"] = json!("https://api.github.com/repos/acme/widgets/issues/42");
    c["html_url"] = json!(format!("{ISSUE}#issuecomment-{id}"));
    c
}
impl Publisher {
    fn prepare(&self, rows: &[Value], login: &str) -> Command {
        let dir = self.0.path();
        for f in ["calls", "payload", "deleted", "publication.audit"] {
            fs::write(dir.join(f), "").unwrap();
        }
        for c in rows {
            fs::write(dir.join(c["id"].to_string()), c.to_string()).unwrap();
        }
        fs::write(dir.join("list"), json!(rows).to_string()).unwrap();
        let mut cmd = Command::new(bin("ai-team"));
        cmd.current_dir(dir)
            .env_clear()
            .env("PATH", dir.join(".local/bin"))
            .env("HOME", dir)
            .env("CASE", "ok")
            .env("ACTOR", login)
            .env("AUDIT_TRAIL_ROLE", "publisher")
            .env("AUDIT_TRAIL_FILE", dir.join("publication.audit"));
        cmd
    }
    fn remove(&self, rows: &[Value], login: &str, exit: i32) -> String {
        let dir = self.0.path();
        fs::write(dir.join("item"), r#"{"number":42}"#).unwrap();
        let out = self
            .prepare(rows, login)
            .arg("delete-comment")
            .arg(root().join("skills"))
            .args(["--", "github", "--review-merge", ISSUE, "801", "803"])
            .output()
            .unwrap();
        let calls = fs::read_to_string(dir.join("calls")).unwrap();
        assert_eq!(out.status.code(), Some(exit), "{out:?} {calls} {rows:?}");
        assert_eq!(
            fs::read_to_string(dir.join("deleted")).unwrap(),
            if exit == 0 { "801" } else { "" }
        );
        if exit == 0 {
            assert!(String::from_utf8_lossy(&out.stdout).contains("deleted id=801"));
        }
        String::from_utf8(out.stderr).unwrap()
    }
}

#[test]
fn readiness_cleanup_protects_final_comments_and_overflow() {
    let p = Publisher::new();
    let dir = p.0.path();
    let target = issue_row(801, "bot", "Earlier draft");
    let ready = issue_row(803, "bot", "<!-- merge-readiness:actor=bot -->");
    let review = issue_row(804, "bot", MARK);
    let run = |rows: &[Value], id: &str, reason: &str| {
        let out = p
            .prepare(rows, "bot")
            .arg("delete-comment")
            .arg(root().join("skills"))
            .args(["--", "github", ISSUE, id, "803", "804"])
            .output()
            .unwrap();
        let calls = fs::read_to_string(dir.join("calls")).unwrap();
        let deleted = fs::read_to_string(dir.join("deleted")).unwrap();
        if reason.is_empty() {
            assert!(String::from_utf8_lossy(&success(out)).contains("deleted id=801"));
            assert_eq!(deleted, "801");
            assert!(calls.contains("api --include repos/acme/widgets/issues/comments/801"));
        } else {
            assert_eq!(out.status.code(), Some(4), "{out:?} {calls}");
            assert!(
                String::from_utf8_lossy(&out.stderr).contains(reason),
                "{out:?}"
            );
            assert!(deleted.is_empty());
            if id == "803" {
                assert!(calls.is_empty());
            }
        }
    };
    let rows = [target, ready, review];
    run(&rows, "803", "protected final comment");
    let mut missing = rows.clone();
    missing[1]["body"] = json!("Unmarked");
    run(
        &missing,
        "801",
        "does not carry the required merge-readiness marker",
    );
    let mut foreign = rows.clone();
    foreign[0]["user"]["login"] = json!("writer");
    run(&foreign, "801", "not owned by the authenticated actor");
    let mut other = rows.clone();
    other[2]["issue_url"] = json!("https://api.github.com/repos/acme/other/issues/42");
    run(
        &other,
        "801",
        "protected comment 804 belongs to a different repository",
    );
    for length in [10, 135168] {
        let mut overflow = rows.clone();
        overflow[0]["body"] = json!(format!(
            "<!-- agent-note:actor=bot -->\n## Pull-request body overflow\n\n{}",
            "a".repeat(length)
        ));
        run(
            &overflow,
            "801",
            "refusing to delete a pull-request body overflow comment",
        );
    }
    run(&rows, "801", "");
}

#[test]
fn legacy_thread_replies_prevent_resolution_across_pages() {
    let tmp = tempfile::tempdir().unwrap();
    let dir = tmp.path();
    let tools = dir.join(".local/bin");
    fs::create_dir_all(&tools).unwrap();
    fs::copy(bin("ai-agent-policy"), tools.join("ai-agent-policy")).unwrap();
    symlink("/bin/date", tools.join("date")).unwrap();
    fs::write(
        dir.join("gh.rs"),
        r#"
use std::{env,fs};
fn main(){
let args=env::args().skip(1).collect::<Vec<_>>();
assert_eq!(args[..3],["api","--hostname","github.com"]);
if args[3]=="user"{println!("bot");return;}
assert_eq!(args[3],"graphql");
let name=if args[5].starts_with("query=mutation"){
assert!(args.iter().any(|arg|arg=="threadId=answerable"));
fs::write("mutation","answerable").unwrap();
"result"
}else if args.iter().any(|arg|arg=="cursor=next"){
assert!(args.iter().any(|arg|arg=="threadId=answered"));
"more"
}else{
assert!(args.iter().any(|arg|arg=="number=42"));
"threads"
};
println!("{}",fs::read_to_string(name).unwrap());
}"#,
    )
    .unwrap();
    success(
        Command::new("rustc")
            .arg(dir.join("gh.rs"))
            .arg("-o")
            .arg(tools.join("gh"))
            .output()
            .unwrap(),
    );
    let id = "r-1234567890abcdef";
    let first = json!({"author":{"login":"bot"},"body":format!("<!-- cr-inline:actor=bot -->\n<!-- cr-inline:finding={id} -->")});
    let thread = |name: &str, next: bool| json!({"id":name,"isResolved":false,"comments":{"nodes":[first],"pageInfo":{"hasNextPage":next,"endCursor":"next"}}});
    let mut forged = thread("foreign", false);
    forged["comments"]["nodes"][0]["author"]["login"] = json!("another");
    let mut responded = thread("responded", false);
    responded["comments"]["nodes"]
        .as_array_mut()
        .unwrap()
        .push(json!({"author":{"login":"other"},"body":"Please wait"}));
    let rows = json!([
        thread("answerable", false),
        thread("answered", true),
        responded,
        forged
    ]);
    fs::write(dir.join("threads"),json!({"data":{"repository":{"pullRequest":{"reviewThreads":{"nodes":rows,"pageInfo":{"hasNextPage":false}}}}}}).to_string()).unwrap();
    fs::write(
        dir.join("result"),
        json!({"data":{"resolveReviewThread":{"thread":{"isResolved":true}}}}).to_string(),
    )
    .unwrap();
    let run = || {
        Command::new(bin("ai-team"))
            .env_clear()
            .current_dir(dir)
            .env("HOME", dir)
            .env("PATH", &tools)
            .env("AUDIT_TRAIL_ROLE", "april")
            .env("AUDIT_TRAIL_FILE", dir.join("ledger.audit"))
            .args(["review-resolve", PR, "--fixed", id])
            .output()
            .unwrap()
    };
    fs::write(dir.join("more"), r#"{"errors":[{"message":"partial"}]}"#).unwrap();
    assert_eq!(run().status.code(), Some(3));
    assert!(!dir.join("mutation").exists());
    assert!(!dir.join("ledger.audit").exists());
    let reply = json!({"author":{"login":"bot"},"body":"Please wait"});
    fs::write(
        dir.join("more"),
        json!({"data":{"node":{"comments":{"nodes":[reply],"pageInfo":{"hasNextPage":false}}}}})
            .to_string(),
    )
    .unwrap();
    let output = json(&success(run()));
    assert_eq!(
        output["resolved"],
        json!([{"finding_id":id,"thread_id":"answerable"}])
    );
    assert_eq!(
        output["has_reply"],
        json!([{"finding_id":id,"thread_id":"answered"},{"finding_id":id,"thread_id":"responded"}])
    );
    let ledger = fs::read_to_string(dir.join("ledger.audit")).unwrap();
    assert_eq!(ledger.lines().count(), 1);
    assert!(ledger.contains(id));
}

#[test]
fn github_rechecks_replies_immediately_before_deletion() {
    let publisher = Publisher::new();
    let cases: Vec<Value> = serde_json::from_str(include_str!("../fixtures/delete.json")).unwrap();
    assert_eq!(cases.len(), 62);
    for case in cases {
        let actor = case["login"].as_str().unwrap();
        let marker = format!("<!-- cr-comment:actor={actor} -->");
        let rows = [
            issue_row(
                801,
                actor,
                &format!("Round 1: the limit is 2 MB.\n\n{marker}"),
            ),
            issue_row(802, "reporter", case["body"].as_str().unwrap()),
            issue_row(803, actor, &format!("Round 2: merged.\n\n{marker}")),
        ];
        let exit = case["exit"].as_i64().unwrap() as i32;
        assert_eq!(exit == 0, case["deleted"].as_bool().unwrap());
        publisher.remove(&rows, actor, exit);
    }
}
#[test]
fn github_refuses_incomplete_threads_or_disguised_pull_requests() {
    let p = Publisher::new();
    let dir = p.0.path();
    let rows = [issue_row(801, "bot", MARK), issue_row(803, "bot", MARK)];
    let run = |target: &str, item: &str, mode: &str, args: &[&str], exit| {
        if !item.is_empty() {
            fs::write(dir.join("item"), item).unwrap();
        }
        let out = p
            .prepare(&rows, "bot")
            .env("CASE", mode)
            .arg("delete-comment")
            .arg(root().join("skills"))
            .args(["--", "github", "--review-merge", target])
            .args(args)
            .output()
            .unwrap();
        assert_eq!(
            out.status.code(),
            Some(exit),
            "{target} {item} {mode} {out:?}"
        );
        assert_eq!(fs::read(dir.join("deleted")).unwrap(), b"");
        if args == ["801", "803"] {
            assert!(
                !fs::read_to_string(dir.join("calls"))
                    .unwrap()
                    .contains("DELETE")
            );
            assert!(String::from_utf8_lossy(&out.stderr).contains("nothing is deleted"));
        }
    };
    let ids = &["801", "803"];
    for bad in [
        "",
        r#"{"number":43}"#,
        r#"{"message":"Not Found"}"#,
        "not json",
    ] {
        run(ISSUE, bad, "ok", ids, 3);
    }
    for pull in ["null", "{}", r#"{"url":"x"}"#] {
        let item = format!(r#"{{"number":42,"pull_request":{pull}}}"#);
        run(ISSUE, &item, "ok", ids, 4);
        run(&format!("{ISSUE}/"), &item, "ok", ids, 4);
    }
    let item = r#"{"number":42}"#;
    run(PR, item, "ok", ids, 1);
    run(ISSUE, item, "ok", &["801"], 1);
    run(ISSUE, item, "ok", &["803", "803"], 4);
    run(ISSUE, item, "missing", ids, 3);
}
#[test]
fn github_rechecks_ownership_markers_and_operator_lines() {
    let p = Publisher::new();
    let first = issue_row(
        801,
        "bot",
        &format!("Round 1: the limit is 2 MB.\n\n{MARK}"),
    );
    let last = issue_row(803, "bot", &format!("Round 2: merged.\n\n{MARK}"));
    let ready = "<!-- merge-readiness:actor=bot -->";
    p.remove(
        &[
            first.clone(),
            issue_row(802, "reporter", "Thanks, I will check it tomorrow."),
            last.clone(),
            issue_row(
                804,
                "bot",
                &format!("Carried over: Round 1: the limit is 2 MB.\n\n{ready}"),
            ),
        ],
        "bot",
        0,
    );
    for (login, reply) in [
        (
            "reporter",
            format!("See {ISSUE}#issuecomment-801 for the limit."),
        ),
        (
            "reporter",
            "> Round 1: the limit is 2 MB.\n\nWhy 2 MB?".to_owned(),
        ),
        (
            "bot",
            "Round 1: the limit is 2 MB. Agreed, raising it.".to_owned(),
        ),
    ] {
        p.remove(
            &[first.clone(), issue_row(802, login, &reply), last.clone()],
            "bot",
            4,
        );
    }
    let mut wrong = last.clone();
    wrong["issue_url"] = json!("https://api.github.com/repos/acme/widgets/issues/43");
    for carrier in [
        wrong,
        issue_row(803, "bot", "Missing marker"),
        issue_row(803, "stranger", MARK),
        issue_row(803, "bot", &format!("```\n{MARK}\n```")),
    ] {
        p.remove(&[first.clone(), carrier], "bot", 4);
    }
    for target in [
        issue_row(801, "bot", "Missing marker"),
        issue_row(801, "stranger", MARK),
        issue_row(801, "bot", ready),
        issue_row(801, "bot", &format!("{MARK}\n{ready}")),
    ] {
        p.remove(&[target, last.clone()], "bot", 4);
    }
    for pattern in [
        "Note\r```\n%s\n```",
        "```\n    ```\n%s\n```",
        "<div>\n```\n</div>\n\n```\n%s",
        "- Finding 2:\n\n  ```\n```\n%s\n```",
        "```\n~~~\n%s\n```",
        "````\n```\n%s\n````",
    ] {
        let quoted = pattern.replace("%s", MARK);
        let err = p.remove(
            &[
                first.clone(),
                issue_row(803, "bot", &format!("Round 2: merged.\n\n{quoted}")),
            ],
            "bot",
            4,
        );
        assert!(err.contains("does not carry this actor's cr-comment marker"));
        let err = p.remove(
            &[
                issue_row(801, "bot", &format!("Round 1.\n\n{quoted}")),
                last.clone(),
            ],
            "bot",
            4,
        );
        assert!(err.contains("the comment does not carry this actor's cr-comment marker"));
    }
    p.remove(
        &[
            issue_row(
                801,
                "bot",
                &format!("Round 1: fix it so.\n\n```php\n$limit = 2;\n```\n\n{MARK}"),
            ),
            last.clone(),
        ],
        "bot",
        0,
    );
    let edited = issue_row(
        801,
        "bot",
        &format!(
            "Round 1: the limit is 2 MB.\n\nDecision: keep the 2 MB limit.\n\n<!-- cr-comment:lines=1c281f44 -->\n{MARK}"
        ),
    );
    p.remove(&[edited.clone(), last], "bot", 4);
    for (line, exit) in [
        ("The operator decided to keep the limit.", 4),
        ("Decision: keep the 2 MB limit.", 0),
    ] {
        p.remove(
            &[
                edited.clone(),
                issue_row(803, "bot", &format!("Round 2: merged.\n\n{line}\n\n{MARK}")),
            ],
            "bot",
            exit,
        );
    }
}

#[test]
fn github_updates_only_the_requested_review_on_the_same_issue() {
    let p = Publisher::new();
    let dir = p.0.path();
    // Invalid arguments can close stdin before the parent gets scheduled to write.
    let body = dir.join("body.txt");
    fs::write(&body, b"Merged text.\n").unwrap();
    let run = |rows: &[Value], args: &[&str], exit| {
        let out = p
            .prepare(rows, "bot")
            .arg("github-comment")
            .arg(root().join("skills"))
            .args(args)
            .stdin(fs::File::open(&body).unwrap())
            .output()
            .unwrap();
        let calls = fs::read_to_string(dir.join("calls")).unwrap();
        let patch = fs::read_to_string(dir.join("payload")).unwrap();
        assert_eq!(out.status.code(), Some(exit), "{out:?} {calls}");
        if exit == 0 {
            assert!(String::from_utf8_lossy(&out.stderr).contains("action=updated id=801"));
            assert!(
                calls.contains("repos/acme/widgets/issues/comments/801")
                    && !calls.contains("issues/comments/803")
            );
            assert!(patch.contains("Merged text.") && patch.contains("cr-comment:actor=bot"));
        } else {
            assert!(patch.is_empty());
            assert!(!calls.contains("-X PATCH"));
        }
    };
    run(
        &[issue_row(801, "bot", MARK), issue_row(803, "bot", MARK)],
        &["--comment-id", "801", ISSUE, "-"],
        0,
    );
    let mut wrong = issue_row(806, "bot", MARK);
    wrong["issue_url"] = json!("https://api.github.com/repos/acme/widgets/issues/43");
    for c in [
        issue_row(802, "stranger", MARK),
        wrong,
        issue_row(805, "bot", "<!-- merge-readiness:actor=bot -->"),
        issue_row(804, "bot", "A plain note."),
    ] {
        let id = c["id"].to_string();
        run(&[c], &["--comment-id", &id, ISSUE, "-"], 3);
    }
    run(&[], &["--comment-id", "807", ISSUE, "-"], 3);
    for opts in [
        vec!["--comment-id", "0", ISSUE, "-"],
        vec!["--comment-id", "abc", ISSUE, "-"],
        vec!["--comment-id"],
        vec!["--comment-id", "801", ISSUE, "-", "agent-note"],
        vec!["--create", "--comment-id", "801", ISSUE, "-"],
    ] {
        run(&[], &opts, 1);
    }
}
