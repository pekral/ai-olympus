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
