use super::*;

struct NoteResult {
    rc: i32,
    calls: String,
    sent: Value,
    created: Value,
    audit: String,
    stdout: String,
    stderr: String,
}
impl Preview {
    fn note(
        &self,
        before: Value,
        text: &str,
        namespace: &str,
        create: bool,
        case: &str,
    ) -> NoteResult {
        let dir = tempfile::tempdir().unwrap();
        let d = dir.path().canonicalize().unwrap();
        git(&d, &["init", "--quiet"]);
        fs::create_dir_all(d.join(".codex/run")).unwrap();
        let ledger = d.join(".codex/run/notes.audit");
        fs::write(&ledger, []).unwrap();
        fs::write(d.join("before"), before.to_string()).unwrap();
        let mut cmd = Command::new(bin("ai-team"));
        cmd.current_dir(&d)
            .env_clear()
            .env("HOME", self.0.path())
            .env("PATH", self.0.path().join(".local/bin"))
            .env("CASE", case)
            .env("AUDIT_TRAIL_ROLE", "publisher")
            .env("AUDIT_TRAIL_FILE", &ledger)
            .arg("jira-upsert");
        if case == "note-decision" {
            cmd.arg("--operator-decision");
        }
        if create {
            cmd.arg("--create");
        }
        cmd.args(["TEST-1", "-"]);
        if !namespace.is_empty() {
            cmd.arg(namespace);
        }
        // Invalid namespaces exit before reading stdin. Preload the same input so
        // an early rejection cannot race the parent's write to a pipe.
        let input = d.join("note.stdin");
        fs::write(&input, text).unwrap();
        let out = cmd.stdin(fs::File::open(input).unwrap()).output().unwrap();

        let read = |name: &str| {
            fs::read(d.join(name))
                .map(|bytes| json(&bytes))
                .unwrap_or(Value::Null)
        };
        NoteResult {
            rc: out.status.code().unwrap(),
            calls: fs::read_to_string(d.join("calls")).unwrap_or_default(),
            sent: read("sent"),
            created: read("created"),
            audit: fs::read_to_string(ledger).unwrap(),
            stdout: String::from_utf8(out.stdout).unwrap(),
            stderr: String::from_utf8(out.stderr).unwrap(),
        }
    }
}
fn paragraph(text: &str) -> Value {
    json!({"type":"paragraph","content":[{"type":"text","text":text}]})
}
fn tag(text: &str) -> Value {
    json!({"type":"paragraph","content":[{"type":"text","text":text,"marks":[{"type":"em"}]}]})
}
fn document(parts: Value) -> Value {
    json!({"type":"doc","version":1,"content":parts})
}
#[test]
fn notes_are_rendered_before_create_and_audited_after_verified_update() {
    let p = Preview::new();
    let mut expected = json(include_bytes!("../fixtures/jira_note.json"));
    expected["content"]
        .as_array_mut()
        .unwrap()
        .push(tag(&format!(
            "{} lines=1bcbf1dc,6d93965b,feba81db,19618850,9373fcfc,49718f42",
            *MARKER
        )));
    let result = p.note(
        json!([]),
        include_str!("../fixtures/jira_note.wiki"),
        "",
        false,
        "note",
    );
    assert_eq!(result.rc, 0, "{}", result.stderr);
    assert_eq!(result.created, expected);
    assert_eq!(result.sent, expected);
    assert!(
        result
            .calls
            .contains("comment create --key TEST-1 --body-file")
    );
    assert!(
        result
            .calls
            .contains("comment update --key TEST-1 --id 17 --body-adf")
    );
    assert!(!result.sent.to_string().contains("qa@example.test"));
    assert_eq!(
        result.stdout,
        "https://example.atlassian.net/browse/TEST-1?focusedCommentId=17\n"
    );
    assert_eq!(result.audit.lines().count(), 1);
    assert!(result.audit.contains("|external-write|https://example.atlassian.net/browse/TEST-1?focusedCommentId=17|created (exit 0)"),"{}",result.audit);
}
#[test]
fn carry_operator_text_only_on_owned_updates() {
    let p = Preview::new();
    let operator = paragraph("Rozhodnuto: limit zůstává 100 položek.");
    let marker = |text: &str| {
        tag(&format!(
            "{} lines={}",
            *MARKER,
            &format!("{:x}", Sha256::digest(text.as_bytes()))[..8]
        ))
    };
    let before = document(json!([
        paragraph("Round one"),
        operator,
        marker("Round one")
    ]));
    for create in [false, true] {
        let notes =
            json!([{"id":if create {"15"} else {"17"},"author":{"accountId":"qa"},"body":before}]);
        let result = p.note(notes, "Round two", "", create, "note");
        assert_eq!(result.rc, 0, "{}", result.stderr);
        let mut expected = vec![paragraph("Round two")];
        if !create {
            expected.push(operator.clone());
            assert!(
                result
                    .stderr
                    .contains("carried_lines=1\ncarried: Rozhodnuto: limit zůstává 100 položek."),
                "{}",
                result.stderr
            );
        }
        expected.push(marker("Round two"));
        assert_eq!(result.sent, document(json!(expected)));
        assert_eq!(result.calls.contains("comment create"), create);
    }
}

#[test]
fn notes_are_scoped_to_the_verified_author_and_namespace() {
    let p = Preview::new();
    let own = json!({"accountId":"qa"});
    let row = |id: &str, author: &Value, body: &Value| json!({"id":id,"author":author,"body":body,"updated":format!("2026-01-{id}")});
    let marked = |ns: &str| document(json!([tag(&MARKER.replace("cr-comment", ns))]));
    let cr = marked("cr-comment");
    let other = marked("release-status");
    let guest = json!({"accountId":"other","emailAddress":"other@example.test"});
    for (ns, old, newer) in [
        ("", &cr, &other),
        ("cr-comment", &cr, &other),
        ("release-status", &other, &cr),
    ] {
        let before = json!([
            row("17", &own, old),
            row("19", &own, newer),
            row("20", &guest, old)
        ]);
        let result = p.note(before, "Hotovo", ns, false, "note");
        assert_eq!(result.rc, 0, "{}", result.stderr);
        assert!(
            result
                .calls
                .contains("comment update --key TEST-1 --id 17 --body-adf")
        );
        assert!(!result.calls.contains("comment create"));
        assert!(result.sent.to_string().contains(
            &MARKER.replace("cr-comment", if ns.is_empty() { "cr-comment" } else { ns })
        ));
    }
    for (ns, prior, case) in [
        ("status", "release-status", "note"),
        ("agent-note", "agent-note", "note-no-id"),
        ("", "release-status", "note"),
    ] {
        let result = p.note(
            json!([row("15", &own, &marked(prior))]),
            "Keep the header row.",
            ns,
            false,
            case,
        );
        assert_eq!(result.rc, 0, "{}", result.stderr);
        assert!(result.calls.contains("comment create"));
        assert!(!result.calls.contains("--id 15"));
        assert!(result.stderr.contains("action=created id=17"));
    }
    let operator = p.note(
        json!([]),
        "Keep the header row.",
        "",
        false,
        "note-decision",
    );
    assert_eq!(operator.rc, 0, "{}", operator.stderr);
    assert!(
        operator
            .sent
            .to_string()
            .contains(&MARKER.replace("cr-comment", "operator-decision"))
    );
    for ns in ["Some Value", "operator-decision"] {
        let bad = p.note(json!([]), "Keep the header row.", ns, false, "note");
        assert_eq!(bad.rc, 1);
        assert!(bad.calls.is_empty());
        assert!(
            bad.stderr.contains("MARKER_KEY must match"),
            "{ns}: {}",
            bad.stderr
        );
    }
    for (case, ns, author) in [
        ("no-email", "", own.clone()),
        ("no-email", "agent-note", own),
        ("lookup-error", "", json!({})),
        ("note", "", json!({"displayName":"qa"})),
        ("note", "", json!({})),
    ] {
        let bad = p.note(json!([row("17", &author, &cr)]), "Publish", ns, false, case);
        assert_eq!(bad.rc, 3, "{case} {}", bad.stderr);
        assert!(!bad.calls.contains("workitem comment"));
        let reason = match case {
            "no-email" => "cannot derive the agent marker",
            "lookup-error" => "comment lookup failed on TEST-1, nothing was published",
            _ => "author identity could not be verified from the acli response",
        };
        assert!(bad.stderr.contains(reason), "{}", bad.stderr);
        if case == "note" {
            assert!(bad.stderr.contains(
                "refusing to create a duplicate — comment 17 on TEST-1 carries this actor's marker"
            ));
        }
    }
}
#[test]
fn collapsed_markers_are_inserted_and_found_on_the_next_edit() {
    let p = Preview::new();
    let wiki = "It cannot be deployed yet.\n\n{expand:Findings from the code review}\n* One finding.\n{expand}\n\n----\n\n_Generated._\n\n{expand:Technical marker for AI agents}\n{agent-marker}\n{expand}";
    let first = p.note(json!([]), wiki, "", true, "note");
    assert_eq!(first.rc, 0, "{}", first.stderr);
    let last = first.sent["content"].as_array().unwrap().last().unwrap();
    assert_eq!(last["type"], "expand");
    assert!(last.to_string().contains(&*MARKER));
    assert!(!first.sent.to_string().contains("{agent-marker}"));
    let result = p.note(
        json!([{"id":"17","author":{"emailAddress":"qa@example.test"},"body":first.sent}]),
        "Updated",
        "",
        false,
        "note",
    );
    assert_eq!(result.rc, 0, "{}", result.stderr);
    assert!(!result.calls.contains("comment create"));
    assert!(result.calls.contains("--id 17"));
}
#[test]
fn readiness_fingerprints_each_expand_child_and_rejects_empty_sections() {
    let p = Preview::new();
    let opening = "Ready to merge. I updated the retry limit. Nothing is merged or deployed.";
    let a = "The retry limit matches the requirement.";
    let b = "The regression test passed.";
    let wiki = format!(
        "{opening}\n\n{{expand:✅ Acceptance criteria}}\n{a}\n\n{b}\n{{expand}}\n\n{{expand:Technical marker for AI agents}}\n{{agent-marker}}\n{{expand}}\n"
    );
    let ok = p.publish(&wiki, page(json!([])), None, "ready");
    assert_eq!(ok.rc, 0, "{}", ok.err);
    assert_eq!(ok.calls.matches("comment create").count(), 1);
    assert!(!ok.calls.contains("comment update"));
    let body: Value = serde_json::from_str(&ok.sent).unwrap();
    let c = body["content"].as_array().unwrap();
    assert_eq!(
        c.iter()
            .map(|n| n["type"].as_str().unwrap())
            .collect::<Vec<_>>(),
        ["paragraph", "expand", "expand"]
    );
    let hashes = [opening, a, b]
        .map(|s| format!("{:x}", Sha256::digest(s.as_bytes()))[..8].to_owned())
        .join(",");
    let marker = tag(&format!(
        "{} lines={hashes}",
        MARKER.replace("cr-comment", "merge-readiness")
    ));
    assert_eq!(
        c[2],
        json!({"attrs":{"title":"Technical marker for AI agents"},"content":[marker],"type":"expand"})
    );
    let bad = p.publish(
        &wiki.replace(
            "{expand:Technical",
            "{expand:What changed and what it affects}\n{expand}\n\n{expand:Technical",
        ),
        page(json!([])),
        None,
        "ready",
    );
    assert_eq!(bad.rc, 3);
    no_write(&bad);
    assert!(
        bad.err.contains("expected a populated section"),
        "{}",
        bad.err
    );
}

#[test]
fn review_questions_and_enriched_mentions_survive_presentation() {
    let p = Preview::new();
    let source = include_str!("../../../Fixtures/jira-cr-comment/review.wiki");
    let tuned=source.replace("*{color} Když podpora zamítne doménu","*{color} *Zamítnutí ze staré zprávy se neuloží* Když podpora zamítne doménu")
        .replace("# {color:#216e4e}*✅ Dvě zamítnuté domény.*{color} {color:#216e4e}(lokálně: ano){color}","# {color:#ae2e24}*❌ Dvě zamítnuté domény.*{color} {color:#ae2e24}(lokálně: ano){color}")
        .replace("  *Výsledek testu:* splněno.\n# {color:#946f00}","  *Výsledek testu:* Neprošlo v automatizovaném testu.\n  *Nález:* 1\n# {color:#946f00}");
    let out = p.publish(&tuned, page(json!([])), None, "enriched");
    assert_eq!(out.rc, 0, "{}", out.err);
    assert!(out.err.contains("action=created id=17") && out.sent.contains("ℹ️"));
    let body: Value = serde_json::from_str(&out.sent).unwrap();
    let blocks = body["content"].as_array().unwrap();
    assert_eq!(
        blocks
            .iter()
            .filter_map(|n| n["attrs"]["title"].as_str())
            .collect::<Vec<_>>(),
        [
            "❌ Nálezy z kontroly kódu",
            "⚠️ Co interaktivně otestovat před sloučením",
            "Co se změnilo a co to ovlivní",
            "Technická značka pro AI agenty"
        ]
    );
    let findings = &blocks[0]["content"][1];
    assert_eq!(findings["type"], "orderedList");
    let first = &findings["content"][0]["content"];
    assert_eq!(
        first[0]["content"]
            .as_array()
            .unwrap()
            .iter()
            .map(|n| n["text"].as_str().unwrap())
            .collect::<Vec<_>>(),
        ["❌ Zamítnutí ze staré zprávy se neuloží", " (bug)"]
    );
    let scenario = &first[2]["content"];
    assert_eq!(scenario[0]["text"], "❌ Dvě zamítnuté domény");
    assert!(
        scenario[0]["marks"]
            .as_array()
            .unwrap()
            .contains(&json!({"type":"textColor","attrs":{"color":"#ae2e24"}}))
    );
    assert_eq!(
        scenario[2],
        json!({"type":"text","text":"Neprošlo v automatizovaném testu","marks":[{"type":"strong"}]})
    );
    assert_eq!(first[3]["content"][0]["text"], "Oprava: ");
    assert_eq!(
        blocks[1]["content"][0]["content"].as_array().unwrap().len(),
        1
    );
    assert_eq!(
        blocks.last().unwrap()["content"][0]["text"],
        "Celá změna na GitHubu"
    );
    let mismatch = p.publish(&tuned, page(json!([])), None, "wrong-mention");
    assert_eq!(mismatch.rc, 3);
    assert_eq!(mismatch.calls.matches("comment create").count(), 1);
    for icon in ["🤖", "❌"] {
        let retired = p.publish(
            &source.replacen("ℹ️", icon, 1),
            page(json!([])),
            None,
            "plain",
        );
        assert_eq!(retired.rc, 1);
        assert!(retired.err.contains("retired icon"));
        no_write(&retired);
    }
}
#[test]
fn notes_never_reuse_old_ids_or_delete_existing_comments_on_update_failure() {
    let p = Preview::new();
    let before = |ns: &str| json!([{"id":"17","author":{"accountId":"qa"},"body":document(json!([paragraph("Hotovo"),tag(&MARKER.replace("cr-comment",ns))]))}]);
    let missing = p.note(
        before("agent-note"),
        "Hotovo",
        "agent-note",
        false,
        "note-old",
    );
    assert_eq!(missing.rc, 3);
    assert!(missing.stderr.contains("ID is missing; ADF update aborted"));
    assert!(!missing.calls.contains("--id 17"));
    let bad = p.note(
        before("cr-comment"),
        "Hotovo",
        "",
        false,
        "note-update-error",
    );
    assert_eq!(bad.rc, 3);
    assert!(
        bad.stderr
            .contains("ADF update failed on TEST-1 comment 17"),
        "{}",
        bad.stderr
    );
    assert!(!bad.calls.contains("comment delete"));
    assert!(
        bad.stderr
            .contains("the existing comment was left unchanged")
    );
    assert_eq!(bad.calls.matches("comment update").count(), 1);
    let fail = p.note(json!([]), "Hotovo", "", false, "note-create-error");
    assert_eq!(fail.rc, 3);
    assert_eq!(fail.audit.lines().count(), 1);
    assert!(
        fail.audit
            .contains("|note|jira comment create on TEST-1|write failed (exit 9)"),
        "{}",
        fail.audit
    );
    let created = p.note(json!([]), "Hotovo", "", false, "note-no-id");
    assert_eq!(created.rc, 0);
    let retry = p.note(
        json!([{"id":"17","author":{"accountId":"qa"},"body":created.sent}]),
        "Hotovo",
        "",
        false,
        "note",
    );
    assert_eq!(retry.rc, 0);
    assert!(retry.stderr.contains("action=updated id=17"));
    assert!(!retry.calls.contains("comment create"));
}

#[test]
fn failed_formatting_records_creation_before_failure_and_cleanup() {
    let p = Preview::new();
    for (mode, rc, kind) in [
        ("note-stuck", 7, "note"),
        ("note-remove", 0, "external-write"),
    ] {
        let out = p.note(json!([]), "Hotovo", "", false, mode);
        assert_eq!(out.rc, 3, "{}", out.stderr);
        assert!(out.stdout.is_empty());
        let audit = out
            .audit
            .lines()
            .map(|line| line.split('|').collect::<Vec<_>>())
            .collect::<Vec<_>>();
        assert_eq!(audit.len(), 3, "{}", out.audit);
        assert!(audit.iter().all(|fields| fields.len() == 5));
        assert_eq!(
            &audit[0][2..4],
            ["external-write", "jira comment 17 on TEST-1"]
        );
        assert!(audit[0][4].contains("created"));
        assert_eq!(
            &audit[1][2..4],
            ["note", "jira comment 17 ADF update on TEST-1"]
        );
        assert!(audit[1][4].contains("write failed (exit 1)"));
        assert_eq!(&audit[2][2..4], [kind, "jira comment 17 delete on TEST-1"]);
        assert!(audit[2][4].contains(&format!("(exit {rc})")));
        assert_eq!(
            out.stderr.contains("the created comment was removed"),
            rc == 0
        );
        if rc != 0 {
            assert!(out.stderr.contains("could not be removed (acli exit 7)"));
        }
    }
}
