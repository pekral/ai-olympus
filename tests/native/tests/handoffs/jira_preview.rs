use super::*;
use sha2::{Digest, Sha256};
use std::sync::LazyLock;
const BODY: &str = "
Model verdict.
{expand:✅ Acceptance criteria}
All criteria are met.
{expand}
{expand:✅ Findings from the code review}
* Save !example.png|thumbnail!
{screenshot:f-0123456789abcdef:head}
{expand}
{expand:Technical marker for AI agents}
{agent-marker}
{expand}";
const BYLINE: &str = "AI Olympus · Model verdict.";
static MARKER: LazyLock<String> = LazyLock::new(|| {
    format!(
        "cr-comment:actor={}",
        &format!("{:x}", Sha256::digest(b"qa@example.test"))[..16]
    )
});
struct Preview(tempfile::TempDir);
struct ResultData {
    rc: i32,
    err: String,
    calls: String,
    sent: String,
}
fn page(comments: Value) -> Value {
    json!({"fields":{"comment":{"startAt":0,"total":comments.as_array().unwrap().len(),"comments":comments}},"key":"TEST-1","id":"123","self":"https://jira-prod-eu-33-as-3.prod.atl-paas.net/rest/api/3/issue/123"})
}
impl Preview {
    fn new() -> Self {
        let d = tempfile::tempdir().unwrap();
        let local = d.path().join(".local/bin");
        fs::create_dir_all(&local).unwrap();
        for name in ["ai-review-engine", "ai-agent-policy", "ai-team"] {
            fs::copy(bin(name), local.join(name)).unwrap();
        }
        symlink("/usr/bin/git", local.join("git")).unwrap();
        symlink("/bin/date", local.join("date")).unwrap();
        success(
            Command::new("rustc")
                .arg("--edition=2024")
                .arg(root().join("tests/native/tests/fixtures/jira_preview.rs"))
                .arg("-o")
                .arg(local.join("acli"))
                .output()
                .unwrap(),
        );
        Self(d)
    }
    fn publish(&self, source: &str, before: Value, prior: Option<Value>, mode: &str) -> ResultData {
        let dir = tempfile::tempdir().unwrap();
        let d = dir.path().canonicalize().unwrap();
        git(&d, &["init", "--quiet"]);
        fs::create_dir_all(d.join(".codex/run")).unwrap();
        let ledger = d.join(".codex/run/preview.audit");
        fs::write(&ledger,if mode=="intent"{"april|time|note|jira attachment example.atlassian.net/TEST-1/missing.png|upload intent; no automatic retry\n"}else{""}).unwrap();
        fs::write(d.join("before"), before.to_string()).unwrap();
        let mut cmd = Command::new(bin("ai-team"));
        cmd.current_dir(&d)
            .env_clear()
            .env("HOME", self.0.path())
            .env("PATH", self.0.path().join(".local/bin"))
            .env("CASE", mode)
            .env("AUDIT_TRAIL_ROLE", "april")
            .env("AUDIT_TRAIL_FILE", ledger)
            .arg("jira-upsert");
        if mode != "ready" {
            cmd.arg("--summary");
        }
        if let Some(previous) = prior {
            fs::write(d.join("prior"), previous.to_string()).unwrap();
            cmd.args(["--comment-id", "17", "--previous-adf"])
                .arg(d.join("prior"));
        } else {
            cmd.arg("--create");
        }
        if mode == "ready" {
            cmd.args([
                "--merge-readiness",
                "--criteria",
                "present",
                "--repository",
                "acme/app",
                "--pull-request",
                "42",
                "--",
                "TEST-1",
                "-",
                "merge-readiness",
            ]);
        } else {
            cmd.args(["TEST-1", "-"]);
        }
        let out = invoke(&mut cmd, source.as_bytes());
        let calls = fs::read_to_string(d.join("calls")).unwrap();
        assert!(
            !calls.contains("qa@example.test")
                && !calls.contains("comment delete")
                && !calls.contains("attachment"),
            "{calls}"
        );
        ResultData {
            rc: out.status.code().unwrap(),
            err: String::from_utf8(out.stderr).unwrap(),
            calls,
            sent: fs::read_to_string(d.join("sent")).unwrap_or_default(),
        }
    }
}
#[test]
fn preview_requires_one_marker_in_the_final_block() {
    let p = Preview::new();
    let good = p.publish(BODY, page(json!([])), None, "plain");
    assert_eq!(good.rc, 0, "{}", good.err);
    assert!(
        good.err.contains("action=created id=17") && !good.err.contains("audit-trail:"),
        "{}",
        good.err
    );
    assert_eq!(good.calls.matches("comment create").count(), 1);
    assert!(!good.calls.contains("comment update"));
    for token in ["{screenshot:", "{agent-marker}", "\"media\""] {
        assert!(!good.sent.contains(token));
    }
    let body = json(good.sent.as_bytes());
    assert_eq!(good.sent.matches(":actor=").count(), 1);
    assert_eq!(
        body["content"].as_array().unwrap().last().unwrap(),
        &marker_block(&MARKER, false)
    );
}
fn marker_block(value: &str, quoted: bool) -> Value {
    let mark = if quoted {
        json!({"type":"text","text":"See details","marks":[{"type":"link","attrs":{"href":value}}]})
    } else {
        json!({"type":"text","text":value,"marks":[{"type":"em"}]})
    };
    json!({"type":"expand","attrs":{"title":"Technical marker for AI agents"},"content":[{"type":"paragraph","content":[mark]}]})
}
fn no_write(result: &ResultData) {
    assert!(
        result.sent.is_empty()
            && !result.calls.contains("comment create")
            && !result.calls.contains("comment update"),
        "{}",
        result.calls
    );
}
#[test]
fn syntax_errors_are_not_ambiguous_writes() {
    let p = Preview::new();
    let category = "All criteria are met.";
    for text in [
        BODY.replace(category, "All criteria are met.\n{agent-marker}"),
        BODY.replace(
            category,
            "All criteria are met.\n_cr-comment:actor=0123456789abcdef_",
        ),
        BODY.replace("{agent-marker}", "_cr-comment:actor=0123456789abcdef_"),
        format!("{BYLINE}\n{{expand:✅ Findings from the code review}}\n* Save\n{{expand}}"),
    ] {
        let bad = p.publish(&text, page(json!([])), None, "malformed");
        no_write(&bad);
        assert_eq!(bad.rc, 1, "{}", bad.err);
        assert!(
            text.starts_with(BYLINE)
                || bad
                    .err
                    .contains("technical template content outside its marker slot"),
            "{}",
            bad.err
        );
    }
    let missing = BODY.split_once("{expand:Technical").unwrap().0;
    let mut partial = page(json!([]));
    partial["fields"]["comment"]["total"] = json!(1);
    for (body, before) in [
        (BODY, partial),
        (BODY, json!({"results":[]})),
        (missing, page(json!([]))),
    ] {
        let bad = p.publish(body, before, None, "incomplete");
        assert_ne!(bad.rc, 0);
        no_write(&bad);
    }
}
#[test]
fn only_unchanged_owned_legacy_summaries_can_migrate_once() {
    let p = Preview::new();
    let marker = format!("{} lines=1234abcd", *MARKER);
    for mode in [
        "legacy",
        "other-account",
        "other-email",
        "empty-account",
        "no-account",
        "quoted",
        "edited",
        "current",
    ] {
        let mut content = vec![
            json!({"type":"paragraph","content":[{"type":"text","text":BYLINE}]}),
            marker_block(&marker, mode == "quoted"),
        ];
        if mode == "current" {
            content = vec![marker_block(&MARKER, false)];
        }
        let doc = json!({"type":"doc","version":1,"content":content});
        let mut prior = doc.clone();
        if mode == "edited" {
            prior["content"][1] = marker_block(&format!("{marker},cafefeed"), false);
        }
        let account = match mode {
            "other-account" => "stranger",
            "empty-account" => "",
            _ => "qa",
        };
        let email = if mode == "other-email" {
            "other@example.test"
        } else {
            "qa@example.test"
        };
        let before = page(
            json!([{"id":"17","author":{"accountId":account,"emailAddress":email},"body":doc}]),
        );
        let result = p.publish(BODY, before, Some(prior), mode);
        assert!(!result.calls.contains("comment create"));
        match mode {
            "legacy" => {
                assert_eq!(result.rc, 0, "{}", result.err);
                assert!(result.sent.contains(&marker));
                assert_eq!(result.calls.matches("comment update").count(), 1);
            }
            "current" => {
                no_write(&result);
                assert_eq!(result.rc, 1);
                assert!(result.err.contains("changes only through --operator-edit"));
            }
            _ => {
                no_write(&result);
                assert_eq!(result.rc, 3);
            }
        }
    }
}
#[test]
fn uncertain_writes_and_stored_captures_do_not_trigger_compensation() {
    let p = Preview::new();
    let intent = p.publish(BODY, page(json!([])), None, "intent");
    assert_eq!(intent.rc, 3);
    no_write(&intent);
    for mode in ["refused", "missing"] {
        let first = p.publish(BODY, page(json!([])), None, mode);
        assert_eq!(first.rc, 3, "{}", first.err);
        assert_eq!(first.calls.matches("comment create").count(), 1);
        assert!(!first.calls.contains("comment update"));
        if mode != "missing" {
            continue;
        }
        for bold in [false, true] {
            let mut stored = json(first.sent.as_bytes());
            let findings = stored["content"]
                .as_array_mut()
                .unwrap()
                .iter_mut()
                .find(|v| v["attrs"]["title"] == "✅ Findings from the code review")
                .unwrap();
            let list = findings["content"]
                .as_array_mut()
                .unwrap()
                .iter_mut()
                .find(|v| v["type"] == "bulletList")
                .unwrap();
            let parts = list["content"][0]["content"].as_array_mut().unwrap();
            let mut text = json!({"type":"text","text":"This change"});
            if bold {
                text["marks"] = json!([{"type":"strong"}]);
            }
            parts.push(json!({"type":"paragraph","content":[text]}));
            parts.push(json!({"type":"mediaSingle","content":[{"type":"media","attrs":{"alt":"This change","type":"file"}}]}));
            let retry = p.publish(
                BODY,
                page(json!([{"id":"17","author":{"accountId":"qa"},"body":stored}])),
                None,
                "retry",
            );
            assert_eq!(retry.rc, 3);
            no_write(&retry);
        }
    }
}

#[path = "jira_notes.rs"]
mod notes;
