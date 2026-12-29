use super::*;
const SOURCE: &str = include_str!("../fixtures/approved.wiki");
fn check(body: &str, opts: &[&str], status: i32) -> String {
    let dir = tempfile::tempdir().unwrap();
    let file = dir.path().join("source");
    fs::write(&file, body).unwrap();
    let out = Command::new(bin("ai-review-engine"))
        .args([
            "jira-comment",
            "--criteria",
            "present",
            "--repository",
            "o/r",
            "--pull-request",
            "7",
            "--jira-issue",
            "https://jira.example.test/browse/TEST-1",
            "--revision",
            &"a".repeat(40),
        ])
        .args(opts)
        .arg(file)
        .output()
        .unwrap();
    assert_eq!(out.status.code(), Some(status), "{opts:?} {out:?}");
    String::from_utf8(out.stdout).unwrap()
}

#[test]
fn approved_jira_report_preserves_the_documentation_anchor() {
    let prose = SOURCE.replace("* Export objednávek dřív", "* *Export objednávek.* Dřív");
    assert_eq!(check(&prose, &[], 0), "");
    for url in [
        "https://github.com/acme/vendor/blob/v1/docs/orders.md#deleted-orders",
        "https://docs.example.test/exports/orders#deleted-orders",
    ] {
        let linked = SOURCE.replace(
            "[Zobrazit v kódu →|",
            &format!("[Dokumentace|{url}] [Zobrazit v kódu →|"),
        );
        check(&linked, &["--documentation-link", url], 0);
        assert!(
            check(SOURCE, &["--documentation-link", url], 2)
                .contains("links: missing documentation link")
        );
        assert!(
            check(
                &linked,
                &["--documentation-link", url.split_once('#').unwrap().0],
                2
            )
            .contains(url)
        );
    }
}

#[test]
fn accepted_jira_scenarios_bind_observations_titles_and_findings() {
    let dir = tempfile::tempdir().unwrap();
    let file = dir.path().join("report.json");
    let mut report = json!({"head":"a".repeat(40),"round":"round-1","scenarios":[
{"channel":"browser","exception":null,"id":"deleted-orders","input":"export objednávek","observation":"Neprošlo, soubor obsahoval i smazanou objednávku.","scenario":"Export vynechá smazané objednávky.","verdict":"Failed"},
{"channel":"browser","exception":null,"id":"active-orders","input":"export aktivních objednávek","observation":"prošlo, soubor se stáhl a obsahoval jednu objednávku.","scenario":"Export aktivních objednávek se stáhne.","verdict":"Passed"}]});
    fs::write(&file, report.to_string()).unwrap();
    let bound = &["--scenario-report", file.to_str().unwrap()];
    let failure = SOURCE
        .replace("#946f00", "#ae2e24")
        .replace("⚠️ Export", "❌ Export")
        .replace(
            "interaktivní test neproběhl, scénář není ověřený.",
            "Neprošlo, soubor obsahoval i smazanou objednávku.\n  *Nález:* 1",
        );
    check(&failure, bound, 0);
    let mismatch = "title or verdict does not match the accepted report";
    assert!(check(SOURCE, bound, 2).contains(mismatch));
    for (old, new, reason) in [
        (
            "prošlo, soubor se stáhl a obsahoval jednu objednávku.",
            "prošlo, ale jinak.",
            "Test result does not match the accepted observation",
        ),
        (
            "Export aktivních objednávek se stáhne.",
            "Změněný export aktivních objednávek se stáhne.",
            mismatch,
        ),
        (
            "  *Nález:* 1",
            "  *Nález:* 2",
            "a failed scenario must reference an existing numbered finding",
        ),
    ] {
        assert!(
            check(&failure.replace(old, new), bound, 2).contains(reason),
            "{reason}"
        );
    }
    let yellow = SOURCE.replace(
        "interaktivní test neproběhl, scénář není ověřený.",
        "Neprošlo, soubor obsahoval i smazanou objednávku.",
    );
    assert!(check(&yellow, &[], 2).contains("and has the colour of its result"));
    report["scenarios"][0]["verdict"] = json!("Partial");
    fs::write(&file, report.to_string()).unwrap();
    check(&failure, bound, 0);
}
fn adf(source: &str) -> Value {
    json(&success(invoke(
        Command::new(bin("ai-team")).arg("wiki-to-adf"),
        source.as_bytes(),
    )))
}

#[test]
fn approved_wiki_keeps_the_five_sections_and_styled_scenarios() {
    let marked = SOURCE.replace("{agent-marker}", "_cr-comment:actor=0123456789abcdef_");
    let expected: Value = serde_json::from_str(include_str!("../fixtures/approved.json")).unwrap();
    let actual = adf(&marked);
    assert_eq!(actual, expected);
    assert!(!actual.to_string().contains("agent-marker"));
    assert_eq!(
        adf(SOURCE)["content"].as_array().unwrap()[..5],
        actual["content"].as_array().unwrap()[..5]
    );
}

#[test]
fn wiki_list_indentation_and_colours_survive_conversion() {
    for mark in ["#", "*"] {
        let result = adf(&format!(
            "{mark} První\n  Druhý odstavec\n  *Třetí* odstavec\n{mark} Další položka\n"
        ));
        let rows = &result["content"];
        assert_eq!(rows.as_array().unwrap().len(), 1);
        let items = &rows[0]["content"];
        assert_eq!(items[0]["content"].as_array().unwrap().len(), 3);
        assert_eq!(items[1]["content"].as_array().unwrap().len(), 1);
        assert_eq!(
            items[0]["content"][2]["content"][0],
            json!({"type":"text","text":"Třetí","marks":[{"type":"strong"}]})
        );
    }
    for (prefix, kind) in [
        ("# Položka\n\t", "orderedList"),
        ("Odstavec\n  ", "paragraph"),
        ("# Položka\n   ", "orderedList"),
    ] {
        let result = adf(&format!("{prefix}Odsazený řádek\n"));
        assert_eq!(
            result["content"]
                .as_array()
                .unwrap()
                .iter()
                .map(|n| &n["type"])
                .collect::<Vec<_>>(),
            [kind, "paragraph"]
        );
    }
    let result = adf(
        "* 🟡 {color:#946F00}*(tests):*{color} Text {color:#216e4e}{{kód}} a _důraz_{color}.\n",
    );
    let green = json!({"type":"textColor","attrs":{"color":"#216e4e"}});
    assert_eq!(
        result["content"][0]["content"][0]["content"][0]["content"],
        json!([
{"type":"text","text":"🟡 "},{"type":"text","text":"(tests):","marks":[{"type":"strong"},{"type":"textColor","attrs":{"color":"#946f00"}}]},
{"type":"text","text":" Text "},{"type":"text","text":"kód","marks":[{"type":"code"}]},
{"type":"text","text":" a ","marks":[green]},{"type":"text","text":"důraz","marks":[{"type":"em"},green]},{"type":"text","text":"."}])
    );
    for text in [
        "{color:red}text{color}",
        "{color:#ae2e2}text{color}",
        "{color:#ae2e24}text",
    ] {
        assert_eq!(
            adf(&format!("{text}\n"))["content"][0]["content"],
            json!([{"type":"text","text":text}])
        );
    }
}
