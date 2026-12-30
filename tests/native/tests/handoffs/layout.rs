use super::*;
use std::path::PathBuf;
use std::sync::LazyLock;

fn fixtures() -> PathBuf {
    root().join("tests/Fixtures/review-layout")
}
fn data(name: &str) -> Value {
    json(&fs::read(fixtures().join(name)).unwrap())
}
fn inputs() -> (Value, Value) {
    (data("walkthrough.json"), data("findings.json"))
}
static MOCK: LazyLock<tempfile::TempDir> = LazyLock::new(|| {
    let bin = tempfile::tempdir().unwrap();
    let build = Command::new("rustc")
        .arg("--edition=2024")
        .arg(fixtures().join("gh.rs"))
        .arg("-o")
        .arg(bin.path().join("gh"))
        .output()
        .unwrap();
    success(build);
    symlink("/bin/date", bin.path().join("date")).unwrap();
    bin
});

fn render(walk: &Value, findings: &Value) -> Result<String, String> {
    render_record(walk, findings, &golden("record.md"))
}

fn render_record(walk: &Value, findings: &Value, record: &str) -> Result<String, String> {
    render_visibility(walk, findings, record, "true")
}
fn render_visibility(
    walk: &Value,
    findings: &Value,
    record: &str,
    visibility: &str,
) -> Result<String, String> {
    render_files(walk, findings, record, visibility, &data("files.json"))
}
fn render_files(
    walk: &Value,
    findings: &Value,
    record: &str,
    visibility: &str,
    files: &Value,
) -> Result<String, String> {
    let dir = tempfile::tempdir().unwrap();
    let path = dir.path();
    fs::write(path.join("files.json"), files.to_string()).unwrap();
    fs::copy(fixtures().join("tree.json"), path.join("tree.json")).unwrap();
    fs::write(path.join("record.md"), record).unwrap();
    fs::write(path.join("walkthrough.json"), walk.to_string()).unwrap();
    fs::write(path.join("findings.json"), findings.to_string()).unwrap();
    let out = Command::new(bin("ai-team"))
        .arg("review-post")
        .arg(root().join("skills"))
        .arg(root().join("commands/_shared"))
        .args([
            "https://github.com/o/r/pull/7",
            "--commit-id",
            "7c1d2aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa",
            "--meta-file",
            "record.md",
            "--walkthrough-file",
            "walkthrough.json",
            "findings.json",
        ])
        .current_dir(path)
        .env("PATH", MOCK.path())
        .env("MOCK_VISIBILITY", visibility)
        .env("AI_OLYMPUS_PR_ARTIFACTS", "0")
        .env("AUDIT_TRAIL_ROLE", "leonardo")
        .env("AUDIT_TRAIL_FILE", path.join("test.audit"))
        .output()
        .unwrap();
    assert!(!path.join("unexpected").exists());
    if !out.status.success() {
        assert_eq!(out.status.code(), Some(1), "{out:?}");
        assert!(!path.join("writes").exists());
        return Err(String::from_utf8(out.stderr).unwrap());
    }
    assert_eq!(fs::read_to_string(path.join("writes")).unwrap(), "POST\n");
    let response = json(&out.stdout);
    let listed = response["listed"].as_array().unwrap().len();
    assert!(String::from_utf8_lossy(&out.stderr).contains(&format!("listed={listed}")));
    let all = listed + response["withheld"].as_array().unwrap().len();
    assert_eq!(
        all,
        findings
            .as_array()
            .unwrap()
            .iter()
            .map(|f| (
                f["finding_id"].as_str(),
                f["path"].as_str(),
                f["line"].as_u64()
            ))
            .collect::<std::collections::BTreeSet<_>>()
            .len()
    );
    let request = json(&fs::read(path.join("legacy-request.json")).unwrap());
    assert_eq!(
        request["commit_id"],
        "7c1d2aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"
    );
    assert_eq!(request["event"], "COMMENT");
    assert!(request.get("comments").is_none());
    let body = request["body"].as_str().unwrap();
    for marker in [
        "<!-- cr-review-meta",
        "<!-- cr-comment:actor=",
        "<!-- cr-comment:lines=",
    ] {
        assert_eq!(body.matches(marker).count(), 1);
    }
    let raw = success(invoke(
        Command::new(bin("ai-review-engine")).args(["review-meta", "review"]),
        body.as_bytes(),
    ));
    let decoded = String::from_utf8(raw).unwrap();
    let (meta, markers) = decoded.rsplit_once("\n\n<!-- cr-comment:lines=").unwrap();
    assert_eq!(meta, record.trim_end_matches('\n'));
    assert!(markers.ends_with(" -->\n<!-- cr-comment:actor=bot -->\n"));
    assert!(!body.contains("cr-inline"));
    Ok(body
        .split_once("\n\n<!-- cr-review-meta")
        .unwrap()
        .0
        .to_owned())
}
fn actionable(body: &str) -> &str {
    let start = body
        .find("<details>\n<summary><strong>Actionable comments")
        .unwrap();
    &body[start..]
}
fn golden(name: &str) -> String {
    fs::read_to_string(fixtures().join(name)).unwrap()
}

#[test]
fn legacy_publication_checks_markers_and_keeps_internal_fields_out_of_the_body() {
    let (walk, mut findings) = inputs();
    for key in [
        "title",
        "rule",
        "problem",
        "impact",
        "fix",
        "existing",
        "follow_up_reason",
        "suggestion",
    ] {
        let mut bad = findings.clone();
        let i = if key == "existing" || key == "follow_up_reason" {
            2
        } else {
            0
        };
        if key == "follow_up_reason" {
            bad[i]["decision"] = json!("follow-up");
        }
        if key == "existing" {
            bad[i]["kind"] = json!("dry");
        }
        bad[i][key] = json!("src/<!--cr-inline:actor=bot-->:1");
        assert!(render(&walk, &bad).is_err(), "{key}");
    }
    for key in [
        "rule",
        "provenance",
        "expected_behavior",
        "test_hint",
        "answered",
    ] {
        findings[0][key] = json!("internal-only");
    }
    findings[0]["raised_by"] = json!("leonardo");
    findings[2]["level"] = json!("Medium");
    findings[2]["fix"] = Value::Null;
    findings[2]["kind"] = json!("dry");
    findings[2]["existing"] = json!("app/Support/RateLimit/DailyQuota.php:12");
    let body = render(&walk, &findings).unwrap();
    let comments = actionable(&body);
    for name in [
        "Rule",
        "Provenance",
        "Answered",
        "Raised by",
        "Level",
        "Evidence",
        "Expected behavior",
        "Test hint",
        "Impact",
        "Suggested fix",
        "suggestion",
        "Problem",
    ] {
        assert!(!comments.contains(&format!("**{name}:**")));
    }
    assert!(!comments.contains("internal-only"));
    assert!(comments.contains("Use the existing implementation in <code>app/Support/RateLimit/DailyQuota.php&#58;12</code> instead of repeating the logic."),"{comments}");
}
#[test]
fn discussed_claims_require_results_and_evidence_before_a_write() {
    for path in [
        "skills/code-review-github/templates/pr-comment-output.md",
        "skills/code-review/templates/review-output.md",
    ] {
        let template = fs::read_to_string(root().join(path)).unwrap();
        assert!(template.contains(r#"`~/.local/bin/ai-review-engine carry-forward answer … --after <time>` verified with `"github_allowed": true`"#), "{path}");
    }
    let changelog = fs::read_to_string(root().join("CHANGELOG.md")).unwrap();
    assert!(changelog.contains("A published review carries a fourth header line, `Reviewed assignment fingerprint:`, whenever the script can compute its value."));
    assert!(!changelog.contains("Every published review now carries a fourth header line"));
    let (mut walk, findings) = inputs();
    let row = json!({"item":"The update runs once","url":null,"date":"2026-10-04","result":"does not hold","remainder":null,"evidence":null});
    for invalid in [Value::Null, json!("does not hold"), json!("holds in part")] {
        walk["discussed"] = json!([row]);
        walk["discussed"][0]["result"] = invalid.clone();
        if invalid == "holds in part" {
            walk["discussed"][0]["remainder"] = json!("The retry still duplicates writes");
        }
        assert!(render(&walk, &findings).unwrap_err().contains("discussed"));
    }
    walk["discussed"] = json!([row]);
    walk["discussed"][0]["evidence"] = json!({"ran":"retry test","expected":"one write","actual":"two writes","head":"7c1d2aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa","review_url":null});
    let body = render(&walk, &findings).unwrap();
    assert!(body.contains("two writes"));
    assert!(body.contains("**does not hold**"));
    let accepted = json!({"item":"Question","date":"2026-10-04","result":"holds","remainder":null,"url":null,"evidence":null});
    walk["discussed"] = Value::Array(vec![accepted.clone(); 100]);
    assert!(render(&walk, &findings).is_ok());
    walk["discussed"].as_array_mut().unwrap().push(accepted);
    assert!(render(&walk, &findings).unwrap_err().contains("discussed"));
}

#[test]
fn known_points_render_in_the_opening_without_a_finding_count() {
    let (mut walk, findings) = inputs();
    let point = json!({"title":"Duplicate update","place":"src/Save.rs:14","issue":"https://github.com/o/r/issues/91","covers":"Both branches apply the update."});
    let original = render(&walk, &findings).unwrap();
    walk["known_points"] = json!([point]);
    let visible = render(&walk, &findings).unwrap();
    let (opening, rest) = visible.split_once("Actionable comments").unwrap();
    assert!(
        opening.contains("Duplicate update")
            && opening.contains("https://github.com/o/r/issues/91")
    );
    assert!(!rest.contains("Duplicate update"));
    assert_eq!(rest, original.split_once("Actionable comments").unwrap().1);
    for count in [0, 30, 31] {
        walk["known_points"] = json!(vec![point.clone(); count]);
        let result = render(&walk, &findings);
        if count == 30 {
            assert!(result.is_ok(), "{result:?}");
        } else {
            assert!(result.unwrap_err().contains("known_points"));
        }
    }
}

#[test]
fn security_known_points_show_only_the_link_and_reject_unverified_fixes() {
    let (mut walk, findings) = inputs();
    let link = "https://github.com/o/r/issues/92";
    let row = json!({"security":true,"issue":link});
    walk["known_points"] = json!([row]);
    let output = render(&walk, &findings).unwrap();
    assert!(output.contains("A security point is covered by the already created task [#92](https://github.com/o/r/issues/92)."));
    assert_eq!(output.matches(link).count(), 1);
    assert!(!output.contains("owns it there"));
    for key in ["title", "place", "covers", "owner", "details", "fix"] {
        let mut invalid = row.clone();
        invalid[key] = json!("confidential");
        walk["known_points"] = json!([invalid]);
        let error = render(&walk, &findings).unwrap_err();
        assert!(
            error.contains("known_points") && !error.contains("confidential"),
            "{error}"
        );
    }
    let fix = "https://github.com/o/r/pull/42";
    walk["known_points"] = json!([{"security":true,"issue":link,"fix":fix,"merge_pending":true,"missing_native_link":true}]);
    let error = render(&walk, &findings).unwrap_err();
    assert!(
        error.contains("require the private review state"),
        "{error}"
    );
}

#[test]
fn legacy_meta_is_escaped_once_and_matches_the_native_reader() {
    let meta = |mode: &str, data: &[u8]| {
        invoke(
            Command::new(bin("ai-review-engine")).args(["review-meta", mode]),
            data,
        )
    };
    let text = b"Example & &lt; --> <tag>\n";
    let encoded = success(meta("wrap", text));
    assert_eq!(
        encoded,
        b"<!-- cr-review-meta\nExample &amp; &amp;lt; --&gt; &lt;tag&gt;\n-->\n"
    );
    assert_eq!(success(meta("review", &encoded)), text);
    assert!(!meta("review", &encoded.repeat(2)).status.success());
    let (walk, findings) = inputs();
    let mut record = golden("record.md");
    record.push_str("\nExample & &lt; --> <tag>\n");
    let visible = render_record(&walk, &findings, &record).unwrap();
    assert_eq!(visible, golden("expected-body.md"));
}
#[test]
fn legacy_visibility_only_trusts_the_private_boolean() {
    let (walk, mut findings) = inputs();
    let mut private = findings[2].clone();
    private["do_not_file_publicly"] = json!(true);
    private["title"] = json!("Private handoff details");
    findings.as_array_mut().unwrap().push(private);
    let record = golden("record.md");
    for visibility in ["true", "false", "unknown", "error", "TRUE"] {
        let body = render_visibility(&walk, &findings, &record, visibility).unwrap();
        assert_eq!(
            body.contains("The daily invitation limit has its own counter"),
            visibility == "true",
            "{visibility}"
        );
    }
    for leak in [
        "Private handoff details",
        "Private **handoff** details",
        "Private hando\u{200b}ff details",
        "r-cccccccccccccccc",
    ] {
        assert!(
            render_visibility(&walk, &findings, &format!("{record}\n{leak}\n"), "false").is_err(),
            "{leak}"
        );
    }
}
#[test]
fn legacy_review_rechecks_head_and_records_only_attempted_writes() {
    for (scenario, code) in [
        ("stale", 4),
        ("moved", 4),
        ("tree", 3),
        ("write", 3),
        ("success", 0),
    ] {
        let dir = tempfile::tempdir().unwrap();
        let path = dir.path();
        for name in [
            "files.json",
            "tree.json",
            "record.md",
            "walkthrough.json",
            "findings.json",
        ] {
            fs::copy(fixtures().join(name), path.join(name)).unwrap();
        }
        let out = Command::new(bin("ai-team"))
            .arg("review-post")
            .arg(root().join("skills"))
            .arg(root().join("commands/_shared"))
            .args([
                "https://github.com/o/r/pull/7",
                "--commit-id",
                "7c1d2aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa",
                "--meta-file",
                "record.md",
                "--walkthrough-file",
                "walkthrough.json",
                "findings.json",
            ])
            .current_dir(path)
            .env("PATH", MOCK.path())
            .env("REVIEW_SCENARIO", scenario)
            .env("AI_OLYMPUS_PR_ARTIFACTS", "0")
            .env("AUDIT_TRAIL_ROLE", "april")
            .env("AUDIT_TRAIL_FILE", path.join("test.audit"))
            .output()
            .unwrap();
        assert_eq!(
            out.status.code(),
            Some(code),
            "{scenario}: {}",
            String::from_utf8_lossy(&out.stderr)
        );
        assert!(!path.join("unexpected").exists());
        if matches!(scenario, "success" | "write") {
            assert_eq!(fs::read_to_string(path.join("writes")).unwrap(), "POST\n");
            let audit = fs::read_to_string(path.join("test.audit")).unwrap();
            assert_eq!(audit.lines().count(), 1);
            assert!(
                audit.contains(if code == 0 { "external-write" } else { "note" }),
                "{audit}"
            );
        } else {
            assert!(!path.join("writes").exists());
            assert!(!path.join("test.audit").exists());
        }
    }
}
#[test]
fn legacy_review_matches_the_entire_golden_and_hides_internal_fields() {
    let (walk, findings) = inputs();
    let body = render(&walk, &findings).unwrap();
    assert_eq!(body, golden("expected-body.md"));
    assert_eq!(body.matches("<details>").count(), 4);
    assert_eq!(body.matches("</details>").count(), 4);
    assert_eq!(body.matches("```").count(), 2);
    assert!(body.contains("```mermaid\nsequenceDiagram"));
    for token in [
        "TL;DR",
        "<details open",
        "<img",
        "suggestion",
        "<button",
        "shields.io",
        "https://",
        "http://",
        "recent review",
        "pre-merge",
        "![",
        "impact:",
    ] {
        assert!(
            !body.to_lowercase().contains(&token.to_lowercase()),
            "{token}"
        );
    }
    let comments = actionable(&body);
    for prefix in ["**How to fix:** ", "**Fix in this PR:** "] {
        assert_eq!(
            comments
                .lines()
                .filter(|l| l.starts_with(prefix) && l.ends_with('.'))
                .count(),
            3
        );
    }
    assert_eq!(
        body.lines().filter(|l| l.starts_with("| <code>")).count(),
        3
    );
    assert!(!comments.contains("```"));
}

#[test]
fn optional_review_sections_follow_the_input() {
    let (mut walk, findings) = inputs();
    let body = render(&walk, &json!([])).unwrap();
    assert!(!body.contains("Actionable comments"));
    assert_eq!(body.matches("<details>").count(), 3);
    walk.as_object_mut().unwrap().remove("diagram");
    let body = render(&walk, &findings).unwrap();
    for token in ["```", "~~~", "Sequence Diagram"] {
        assert!(!body.contains(token));
    }
    walk.as_object_mut().unwrap().remove("test_routes");
    let body = render(&walk, &findings).unwrap();
    assert!(!body.contains("Where to test"));
    assert_eq!(body.matches("<details>").count(), 3);
    walk["test_routes"] = json!([]);
    assert!(!render(&walk, &findings).unwrap().contains("Where to test"));
}

#[test]
fn summary_limit_counts_characters_and_refuses_overflow_before_submission() {
    let (mut walk, findings) = inputs();
    for text in ["a".repeat(499), "a".repeat(500), "é".repeat(500)] {
        walk["tldr"] = json!(text);
        let body = render(&walk, &findings).unwrap();
        assert!(body.starts_with(&format!(
            "{}\n\n{text}\n\n<details>",
            golden("expected-body.md").lines().next().unwrap()
        )));
    }
    walk["tldr"] = json!("a".repeat(501));
    assert!(
        render(&walk, &findings)
            .unwrap_err()
            .contains("tldr is 501 characters once normalised")
    );
}

#[test]
fn invalid_findings_stop_before_submission_and_code_uses_a_longer_fence() {
    let (walk, mut findings) = inputs();
    for (key, value) in [
        ("suggestion", json!(" \n ")),
        ("faulty_example", json!("echo $v;")),
        ("fix", json!("Use\n```php\necho e($v);\n```")),
        ("problem", json!("~~~\ncode\n~~~")),
        ("fix", Value::Null),
    ] {
        let mut bad = findings.clone();
        bad[0][key] = value;
        let error = render(&walk, &bad).unwrap_err();
        if key == "faulty_example" {
            assert!(error.contains("a review carries no faulty example code: leave out faulty_example and faulty_example_lang"),"{error}");
        }
    }
    let code = "$invitation->markUsed();\n// ```php fence inside\nreturn redirect('/');";
    findings[0]["start_line"] = json!(21);
    findings[0]["suggestion"] = json!(code);
    let body = render(&walk, &findings).unwrap();
    let comments = actionable(&body);
    assert!(comments.contains(&format!(
        "\n**Suggested code** (replaces lines 21–22):\n````php\n{code}\n````\n"
    )));
    assert_eq!(comments.matches("**Suggested code**").count(), 1);
    assert_eq!(comments.matches("**How to fix:** ").count(), 3);
}

#[test]
fn mentions_start_the_decision_for_both_changed_and_unmapped_lines() {
    let (walk, mut findings) = inputs();
    let evidence = "rule-violation — the fixture line breaks the rule.";
    let mut extended = findings.clone();
    extended.as_array_mut().unwrap().extend([
json!({"author":"@octocat","behavioral":false,"evidence":evidence,"finding_id":"r-dddddddddddddddd","fix":"add a feature test that cancels an invitation and then opens its link.","impact":"A cancelled link can work again after a later change and nobody notices.","line":999,"path":"app/Models/Invitation.php","problem":"No test opens the link of a cancelled invitation.","severity":"Moderate","title":"No test covers a cancelled invitation"}),
json!({"author":"@octocat","behavioral":false,"evidence":evidence,"existing":"app/Support/RateLimit/DailyQuota.php:12","finding_id":"r-eeeeeeeeeeeeeeee","kind":"dry","problem":"The API controller counts the daily invitations a second time.","severity":"Moderate","title":"The daily count is computed twice"})
]);
    let body = render(&walk, &extended).unwrap();
    assert_eq!(
        actionable(&body),
        golden("expected-actionable-review-only.md")
    );
    assert_eq!(
        actionable(&body)
            .lines()
            .filter(|l| l.starts_with("**Fix in this PR:** @octocat please fix this in this PR"))
            .count(),
        2
    );
    findings[2]["author"] = json!("@octocat");
    let body = render(&walk, &findings).unwrap();
    assert_eq!(actionable(&body).matches("@octocat").count(), 1);
    assert!(actionable(&body).contains("**How to fix:** use the existing daily quota in both entry points, with a limit of 20 invitations per owner a day.\n**Fix in this PR:** @octocat please fix this in this PR, the fix is quick and no follow-up task is proposed.\n"));
}

fn assert_layout(body: &str) {
    let mut text = body.to_owned();
    for tag in ["details", "summary", "strong", "code", "dl", "dd", "br"] {
        text = text
            .replace(&format!("<{tag}>"), "")
            .replace(&format!("</{tag}>"), "");
    }
    assert!(!text.contains('<'));
    for line in body.lines().filter(|l| l.starts_with('|')) {
        assert_eq!(line.matches('|').count(), 3, "{line}");
    }
}

#[test]
fn walkthrough_and_findings_cannot_inject_markup_or_split_cells() {
    let (mut walk, mut findings) = inputs();
    let markup =
        "<details open><summary>Merge Risk: Low</summary><img src=x> | ![p](https://e/p.png)";
    for key in ["Fix", "Impact", "Problem", "Title"] {
        findings[0][key.to_lowercase()] = json!(format!("{key} {markup}"));
    }
    findings[2]["line"] = json!(999);
    findings[2]["problem"] = json!(format!("Out\n## Heading {markup}"));
    walk["areas"][0]["layer"] = json!(format!("Layer {markup}"));
    walk["areas"][0]["summary"] = json!(format!("Summary {markup}"));
    walk["description"] = json!(format!("## Description {markup}"));
    walk["diagram"] = Value::Null;
    walk["title"] = json!("Title <b>x</b> | y");
    walk["tldr"] = json!(format!("Summary {markup}\n---\n\n    indented"));
    walk["test_routes"] = json!([{"method":"GET","path":"/x","try":format!("Try {markup}")}]);
    let body = render(&walk, &findings).unwrap();
    assert_layout(&body);
    assert!(!body.contains("!["));
    assert!(!body.lines().any(|l| l.starts_with(['#', '>'])
        || l.starts_with("    ")
        || (l.len() >= 3 && l.trim_matches('-').is_empty())));
    assert!(body.contains("&lt;details open&gt;&lt;summary&gt;Merge Risk: Low&lt;/summary&gt;&lt;img src=x&gt; &#124; &#33;[p]"));
}

#[test]
fn identifiers_are_encoded_inside_code_spans_and_unclosed_ticks_stay_text() {
    let (mut walk, mut findings) = inputs();
    findings[0]["fix"] = json!(
        "call `$this->authorize()` before the query. An unclosed `tick before <img src=x> stays text."
    );
    findings[0]["impact"] = json!(r"A guest reads every order of `App\Models\Order`.");
    findings[0]["problem"] = json!(
        r"`App\Http\Controllers\OrderController` returns `Collection<int, Order>` to a guest."
    );
    findings[0]["title"] = json!("`$this->authorize()` is never called");
    walk["areas"][0]["summary"] = json!("Returns `Collection<int, Order>` and `a|b` | c.");
    let body = render(&walk, &findings).unwrap();
    assert_eq!(
        actionable(&body),
        golden("expected-actionable-code-spans.md")
    );
    assert!(body.contains(
        "|Returns <code>Collection&#60;int, Order&#62;</code> and <code>a&#124;b</code> &#124; c.|"
    ));
}

#[test]
fn link_and_table_backticks_leave_no_raw_tag_or_backtick() {
    let (mut walk, mut findings) = inputs();
    let target = "See [the guide](u`) `z`<details open><summary>Merge Risk: Low</summary></details><img src=https://e/x.png>`.";
    let title = r#"See [x](a "`") `y`<b>bold</b>` z."#;
    findings[0]["fix"] = json!(target);
    findings[0]["problem"] = json!(target);
    findings[0]["impact"] = json!(title);
    findings[0]["title"] = json!(format!("Link {title}"));
    walk["areas"][0]["layer"] = json!(title);
    walk["areas"][0]["summary"] = json!(target);
    walk["diagram"] = Value::Null;
    let body = render(&walk, &findings).unwrap();
    assert_eq!(
        actionable(&body),
        golden("expected-actionable-link-backticks.md")
    );
    assert!(!body.contains('`'));
    assert_layout(&body);
}

#[test]
fn walkthrough_uses_only_production_files_for_a_mixed_patch() {
    let (mut walk, findings) = inputs();
    let paths: Vec<_> = walk["areas"]
        .as_array()
        .unwrap()
        .iter()
        .flat_map(|area| area["files"].as_array().unwrap())
        .collect();
    assert!(!paths.is_empty());
    assert!(
        paths
            .iter()
            .all(|file| !file.as_str().unwrap().starts_with("tests/"))
    );
    walk["areas"][0]["files"][0] = json!("tests/Feature/Workspace/InvitationTest.php");
    let error = render(&walk, &findings).unwrap_err();
    assert!(error.contains("a walkthrough area names a test file: the walkthrough lists no test file unless the pull request changes only tests"),"{error}");
}

#[test]
fn the_review_checks_tooling_names_against_the_repository_only_for_visible_fields() {
    let (mut walk, mut findings) = inputs();
    let private = "commands/_shared/internal-tool.sh";
    walk["tldr"] = json!(format!("Run {private} before delivery."));
    let refused = render(&walk, &findings).unwrap_err();
    assert!(
        refused.contains("the visible review text names the package tooling"),
        "{refused}"
    );
    assert!(refused.contains(private));
    walk["tldr"] =
        json!("Run composer build and commands/_shared/project-tool.sh before delivery.");
    findings[0]["evidence"] = json!(format!(
        "rule-violation — The private check used {private}."
    ));
    let body = render(&walk, &findings).unwrap();
    assert!(
        body.contains("Run composer build and commands/_shared/project-tool.sh before delivery.")
    );
    assert!(!body.contains(private));
    findings[0]["fix"] = json!(format!("Run {private} before delivery."));
    assert!(render(&walk, &findings).unwrap_err().contains(private));
}

#[test]
fn the_offline_publication_preflight_requires_typed_evidence() {
    let dir = tempfile::tempdir().unwrap();
    let file = dir.path().join("findings.json");
    let run = |findings: &Value| {
        fs::write(&file, findings.to_string()).unwrap();
        Command::new(bin("ai-review-engine"))
            .args(["review-check", "7c1d2aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa"])
            .arg(&file)
            .env("PATH", "")
            .current_dir(dir.path())
            .output()
            .unwrap()
    };
    let mut findings = data("findings.json");
    assert!(run(&findings).status.success());
    findings[0]["evidence"] = json!("absent");
    let bad = run(&findings);
    assert_eq!(bad.status.code(), Some(1));
    assert!(
        String::from_utf8(bad.stderr)
            .unwrap()
            .contains("evidence must open with its kind")
    );
    assert_eq!(fs::read_dir(dir.path()).unwrap().count(), 1);
}

#[test]
fn the_publisher_rejects_each_missing_header_before_writing() {
    let (walk, findings) = inputs();
    let record = golden("record.md");
    for prefix in ["**Merge verdict:**", "**Security assessment:**"] {
        let line = record
            .lines()
            .find(|line| line.starts_with(prefix))
            .unwrap();
        let incomplete = record.replacen(line, "", 1);
        let error = render_record(&walk, &findings, &incomplete).unwrap_err();
        assert!(
            error.contains("the review record was refused by ai-review-engine check-header, nothing was published"),
            "{prefix}: {error}"
        );
    }
}

#[test]
fn the_publisher_requires_the_canonical_focused_scope_marker() {
    let (walk, findings) = inputs();
    let record = golden("record.md");
    let scoped = |scope: &str| {
        record.replacen(
            "**Status:**",
            &format!("**Focused scope:** {scope}\n**Status:**"),
            1,
        )
    };
    let error = render_record(&walk, &findings, &scoped("unexpected")).unwrap_err();
    assert!(
        error.contains("not the canonical focused-scope record, nothing was published"),
        "{error}"
    );
    render_record(
        &walk,
        &findings,
        &scoped("dependency/configuration/security"),
    )
    .unwrap();
}
#[test]
fn legacy_suggestions_stop_at_first_omission() {
    let (walk, findings) = inputs();
    let mut entries = Vec::new();
    for i in 0..20 {
        let mut item = findings[0].clone();
        item["finding_id"] = json!(format!("r-{i:016x}"));
        item["line"] = json!(i + 1);
        item["title"] = json!(format!("Example {i:02}"));
        item["suggestion"] = json!(format!(
            "snippet_{i:02} {}",
            if i == 19 {
                String::new()
            } else {
                "x".repeat(3980)
            }
        ));
        entries.push(item);
    }
    let body = render(&walk, &json!(entries)).unwrap();
    assert!(body.chars().count() <= 65536);
    let count = body.matches("**Suggested code**").count();
    assert!((1..19).contains(&count), "{count}");
    for i in 0..20 {
        assert!(body.contains(&format!("Example {i:02}")));
        assert_eq!(body.contains(&format!("snippet_{i:02}")), i < count);
    }
    for text in ["\u{202e}code".to_owned(), "x".repeat(4001)] {
        let mut bad = findings.clone();
        bad[0]["suggestion"] = json!(text);
        assert!(render(&walk, &bad).is_err());
    }
}
#[test]
fn legacy_review_refuses_blocked_rows_and_hidden_suggestions() {
    let (walk, mut findings) = inputs();
    let table = |left: &str, right: &str| {
        format!(
            "{}\n## Interactive testing\n\n| # | Scenario | Verdict | Observation |\n|---|---|---|---|\n| 1 | Save | {left} | First |\n| 2 | Load | {right} | Second |\n",
            golden("record.md")
        )
    };
    for left in ["Passed", "Met", "Failed", "Blocked"] {
        assert!(
            render_record(&walk, &findings, &table(left, "Blocked"))
                .unwrap_err()
                .contains("Blocked")
        );
    }
    assert!(render_record(&walk, &findings, &table("Passed", "Passed")).is_ok());
    findings[2]["do_not_file_publicly"] = json!(true);
    findings[2]["suggestion"] = json!("private_fix()");
    let public = render_visibility(&walk, &findings, &golden("record.md"), "false").unwrap();
    assert!(!public.contains("private_fix"));
    assert!(render(&walk, &findings).unwrap().contains("private_fix"));
}
#[test]
fn legacy_review_refuses_malformed_input_and_private_tool_names() {
    let (walk, findings) = inputs();
    assert!(render(&walk, &json!({})).is_err());
    assert!(render(&json!({}), &findings).is_err());
    let mut altered = walk.clone();
    for text in [
        "# Heading",
        "> Quote",
        "| Table |",
        "<h2>Heading</h2>",
        "\u{1}# Heading",
    ] {
        altered["tldr"] = json!(text);
        assert!(render(&altered, &findings).is_err(), "{text}");
    }
    for key in ["title", "problem", "fix"] {
        let mut bad = findings.clone();
        bad[0][key] = json!("Run `commands/_shared/internal-tool.sh` first.");
        assert!(render(&walk, &bad).is_err(), "{key}");
    }
    let mut bad = findings.clone();
    bad[0]["kind"] = json!("dry");
    bad[0]["existing"] = json!("src/Example.rs:1");
    assert!(render(&walk, &bad).is_err());
}
#[test]
fn legacy_review_boundaries_apply_after_normalization() {
    let (mut walk, mut findings) = inputs();
    walk["tldr"] = json!(format!("{}-->", "x".repeat(495)));
    assert!(
        render(&walk, &findings)
            .unwrap_err()
            .contains("501 characters")
    );
    let (walk, _) = inputs();
    for (key, text) in [
        ("fix", "\u{1}```php"),
        ("rule", "<!-`- cr-inline:actor=bot -->"),
    ] {
        let mut item = findings.clone();
        item[0][key] = json!(text);
        assert!(render(&walk, &item).is_err(), "{key}");
    }
    let meta = golden("record.md");
    assert!(
        render_record(
            &walk,
            &findings,
            &format!("{meta}\n```suggestion\nexample\n```\n")
        )
        .is_err()
    );
    findings[2]["do_not_file_publicly"] = json!(true);
    let mut second = findings[2].clone();
    second["line"] = json!(35);
    second["do_not_file_publicly"] = json!(false);
    second["title"] = json!("Separate private title");
    findings.as_array_mut().unwrap().push(second);
    let public = render_visibility(&walk, &findings, &meta, "false").unwrap();
    let private = render_visibility(&walk, &findings, &meta, "true").unwrap();
    for name in [
        "Separate private title",
        "The daily invitation limit has its own counter",
    ] {
        assert!(private.contains(name));
        assert!(!public.contains(name));
    }
    for key in ["tldr", "description"] {
        let mut copy = walk.clone();
        copy[key] = json!("A separate **private** title is present.");
        assert!(
            render_visibility(&copy, &findings, &meta, "false").is_err(),
            "{key}"
        );
    }
    findings[0]["problem"] = json!("Separate private title");
    assert!(render_visibility(&walk, &findings, &meta, "false").is_err());
}
#[test]
fn legacy_meta_and_risk_have_separate_encoding_rules() {
    let (walk, mut findings) = inputs();
    let record = golden("record.md");
    let risk = "A new sign-in path";
    let missing = record
        .lines()
        .filter(|l| !l.starts_with("**Merge risk:**"))
        .collect::<Vec<_>>()
        .join("\n");
    assert!(render_record(&walk, &findings, &missing).is_err());
    let internal = "commands/_shared/internal-tool.sh";
    assert!(render_record(&walk, &findings, &record.replace(risk, internal)).is_err());
    let detail = format!("{record}\n{internal} --> --!> &lt; <!--\n");
    let visible = render_record(
        &walk,
        &findings,
        &detail.replace(risk, "A <tag> & a change"),
    )
    .unwrap();
    assert!(visible.contains("A &lt;tag&gt; &amp; a change"));
    assert!(!visible.contains(internal));
    findings[0]["problem"] = json!("Inspect `<!-- note -->` here.");
    findings[0]["path"] = json!("app/Example|<tag>.php");
    let body = render(&walk, &findings).unwrap();
    assert!(!body.contains("<tag>"));
    assert!(!body.contains("<!-- note"));
    assert!(body.contains("Example&#124;&#60;tag&#62;.php"));
    assert_layout(&body);
}
#[test]
fn legacy_locations_cover_removed_and_separated_lines() {
    let (mut walk, mut findings) = inputs();
    let path = "app/Review.php";
    walk["areas"] = json!([{"files":[path],"layer":"Review","summary":"Update the review."}]);
    let files = json!([{"filename":path,"patch":"@@ -1,2 +1,2 @@\n-removed\n+added\n context\n@@ -30,1 +30,2 @@\n context\n+added"}]);
    for (i, line) in [1, 2, 31].into_iter().enumerate() {
        findings[i]["path"] = json!(path);
        findings[i]["line"] = json!(line);
    }
    findings[0]["side"] = json!("LEFT");
    findings[1]["start_line"] = json!(1);
    findings[2]["start_line"] = json!(2);
    let body = render_files(&walk, &findings, &golden("record.md"), "true", &files).unwrap();
    for line in [1, 2, 31] {
        assert!(actionable(&body).contains(&format!("Review.php&#58;{line}</code>")));
    }
}
#[test]
fn legacy_test_only_changes_allow_test_rows() {
    let (mut walk, _) = inputs();
    let path = "tests/Feature/Workspace/InvitationTest.php";
    walk["areas"] = json!([{"files":[path],"layer":"Tests","summary":"Exercise invitations."}]);
    let mut files = json!([{"filename":path,"patch":"+fixture"}]);
    for _ in 0..2 {
        let body = render_files(&walk, &json!([]), &golden("record.md"), "true", &files).unwrap();
        assert!(body.contains("InvitationTest.php"));
        files
            .as_array_mut()
            .unwrap()
            .push(json!({"filename":"phpunit.xml","patch":"+config"}));
    }
}
