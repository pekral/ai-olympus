use super::*;
const SOURCE: &str = include_str!("../fixtures/approved.wiki");
fn check(body: &str, opts: &[&str], status: i32) -> String {
    check_revision(body, opts, status, Some(&"a".repeat(40)))
}
fn check_revision(body: &str, opts: &[&str], status: i32, revision: Option<&str>) -> String {
    let dir = tempfile::tempdir().unwrap();
    let file = dir.path().join("source");
    fs::write(&file, body).unwrap();
    let out = Command::new(bin("ai-review-engine"))
        .arg("jira-comment")
        .args(opts)
        .args([
            "--criteria",
            "present",
            "--repository",
            "o/r",
            "--pull-request",
            "7",
            "--jira-issue",
            "https://jira.example.test/browse/TEST-1",
        ])
        .args(revision.into_iter().flat_map(|sha| ["--revision", sha]))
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

#[test]
fn jira_length_counts_rendered_characters_and_excludes_addresses() {
    let phrase = "Blokuje sloučení: export";
    let huge = SOURCE.replace(phrase, &format!("{} {phrase}", "ž".repeat(4500)));
    let out = check(&huge, &[], 2);
    let len = out
        .strip_prefix("violation: length: ")
        .unwrap()
        .trim_end()
        .strip_suffix(" characters, the limit is 4500")
        .unwrap();
    assert_eq!(len.len(), 4);
    assert!(len.parse::<usize>().unwrap() > 4500);
    let item = SOURCE[SOURCE.find("* 🔴").unwrap()..]
        .split_once("\n{expand}")
        .unwrap()
        .0;
    let short = item.replace(
        "export musí smazané objednávky vynechat, smazaná objednávka pak v souboru nebude.",
        "smazané objednávky vynechat.",
    );
    let mut expanded = String::new();
    for i in 1..=14 {
        expanded.push_str(&short.replace(phrase, &format!("Bod {i}: export")));
        expanded.push('\n');
    }
    expanded.push_str(item);
    let many = SOURCE.replace(item, &expanded);
    assert!(many.chars().count() > 4500);
    assert!(check(&many, &[], 0).is_empty());
}

#[test]
fn summary_and_support_reject_the_same_developer_tokens() {
    let dir = tempfile::tempdir().unwrap();
    let file = dir.path().join("support");
    for (line, token) in [
        ("{code:php}echo 1;{code}", "{code"),
        ("* Oprava je v commitu a3f9c2d41b.", "a3f9c2d41b"),
        ("* Hodnota {{price_vat}} je špatně.", "{{"),
    ] {
        let reason = format!("violation: developer token: {token}");
        let change = SOURCE
            .lines()
            .find(|line| line.starts_with("* Export objednávek"))
            .unwrap();
        assert!(check(&SOURCE.replace(change, line), &[], 2).contains(&reason));
        fs::write(&file, format!("*Verdikt.*\n{line}")).unwrap();
        let support = Command::new(bin("ai-review-engine"))
            .arg("support-comment")
            .arg(&file)
            .output()
            .unwrap();
        assert!(String::from_utf8(support.stdout).unwrap().contains(&reason));
    }
}

const BLOB: &str = "https://github.com/o/r/blob/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa/src/Export/OrderExport.php#L117";
fn targets(doc: &Value) -> Vec<&str> {
    let mut values = Vec::new();
    if doc["type"] == "mention" {
        values.push(doc["attrs"]["id"].as_str().unwrap());
    }
    for mark in doc["marks"].as_array().into_iter().flatten() {
        if mark["type"] == "link" {
            values.push(mark["attrs"]["href"].as_str().unwrap());
        }
    }
    for child in doc["content"].as_array().into_iter().flatten() {
        values.extend(targets(child));
    }
    values
}
fn rejected_link(body: &str, href: &str, revision: Option<&str>) {
    assert!(targets(&adf(body)).contains(&href), "{href}");
    let out = check_revision(body, &[], 2, revision);
    assert!(out.contains(&format!("violation: links: a link points into a pull request of the task or to an issue of its JIRA site: {href:?}")),"{href}: {out}");
}
#[test]
fn jira_links_match_the_reviewed_repo_revision_and_issue() {
    let rev = "a".repeat(40);
    let revision = Some(rev.as_str());
    assert!(targets(&adf(SOURCE)).contains(&BLOB));
    assert!(check(SOURCE, &[], 0).is_empty());
    rejected_link(SOURCE, BLOB, None);
    for url in [
        BLOB.replace("/o/r/", "/stranger/fork/"),
        BLOB.replace(&rev, "main"),
        BLOB.replace(&rev, &"1".repeat(40)),
        BLOB.replace(&rev, &"0123456789abcdef".repeat(4)),
        BLOB.replace("https:", "http:"),
        BLOB.replace("src/Export/OrderExport.php", "src/../A.php"),
        BLOB.replace("src/Export/OrderExport.php", "./A.php"),
        BLOB.replace("src/Export/OrderExport.php", "src/%2e%2e/A.php"),
        BLOB.replace("src/Export/OrderExport.php", "src%2FA.php"),
        format!("https://github.com/o/r/commit/{rev}"),
        "https://other.example/login".into(),
        format!(
            "https://github.com/stranger/fork/pull/7/files#diff-{}R1",
            "a".repeat(64)
        ),
        "http://other.example/a".into(),
        "https://example.net/browse/TEST-1".into(),
        "https://github.com/o/r/pull/9/files".into(),
    ] {
        rejected_link(&SOURCE.replace(BLOB, &url), &url, revision);
    }
    for (text, url) in [
        (
            "[Zobrazit v kódu →\n|https://github.com/stranger/fork/pull/9/files]",
            "https://github.com/stranger/fork/pull/9/files",
        ),
        (
            "Reporter wrote: [open\nthis|javascript:alert(1)] please",
            "javascript:alert(1)",
        ),
    ] {
        let body = SOURCE.replace("* 🔴", &format!("{{quote}}\n{text}\n{{quote}}\n* 🔴"));
        rejected_link(&body, url, revision);
    }
}

#[test]
fn code_link_builder_and_jira_agree_on_diff_and_blob_positions() {
    for revision in [None, Some("a".repeat(40))] {
        let out = Command::new(bin("ai-team"))
            .args([
                "pr-code-link",
                "https://github.com/o/r/pull/7",
                "src/Sync/Order Sync.php",
                "42",
            ])
            .args(revision)
            .output()
            .unwrap();
        let link = String::from_utf8(success(out)).unwrap();
        let link = link.trim();
        assert!(check(&SOURCE.replace(BLOB, link), &[], 0).is_empty());
        let verdict = SOURCE.lines().next().unwrap();
        let label = format!("[Zobrazit v kódu →|{link}]");
        let bad = format!("{verdict} {label}");
        let out = check(&SOURCE.replace(verdict, &bad), &[], 2);
        assert!(
            out.contains(&format!(
                "violation: links: a code link stands only at the end of a finding: {bad}"
            )),
            "{out}"
        );
        let misplaced = SOURCE.replace(
            &format!("i smazané objednávky. [Zobrazit v kódu →|{BLOB}]"),
            &format!("{label} i smazané objednávky."),
        );
        let out = check(&misplaced, &[], 2);
        assert!(
            out.contains("violation: links: a code link ends a finding: "),
            "{out}"
        );
    }
}

const AUTHOR: &str = "712020:a1b2c3d4e5f6-0a1b-4c2d-9e8f-a1b2c3d4e5f6";
const OWNER: &str = "712020:f6e5d4c3b2a1-0a1b-4c2d-9e8f-f6e5d4c3b2a1";
fn current_findings(verdict: &str, items: &str) -> String {
    let start = SOURCE.find("Nový problém").unwrap();
    let end = start + SOURCE[start..].find("\n{expand}").unwrap();
    let mut source = SOURCE.to_owned();
    source.replace_range(start..end, items);
    source.replace(SOURCE.lines().next().unwrap(), verdict)
}
fn mentioned() -> String {
    let verdict = format!(
        "Před sloučením zbývá opravit jeden rychlý bod a potvrdit jednu otázku. [~accountid:{AUTHOR}] prosím tě oprav bod označený „Opravit v tomhle ticketu“, [~accountid:{OWNER}] potřebuju tvoje rozhodnutí k otázce níž."
    );
    let first = SOURCE[SOURCE.find("* 🔴").unwrap()..]
        .split_once("\n{expand}")
        .unwrap()
        .0
        .replace(
            "oprava je rychlá",
            &format!("[~accountid:{AUTHOR}] prosím tě oprav to v tomhle ticketu, oprava je rychlá"),
        );
    let items = format!("{first}
* ℹ️ *(question):* [~accountid:{OWNER}] má export přeskočit zrušené objednávky?

Z minulé kontroly pořád platí tenhle bod:

* 🟡 {{color:#946f00}}*(bug):*{{color}} Objednávka bez zákazníka selže. Autor odpověděl 10. 11. 2026 v komentáři [TEST-2|https://jira.example.test/browse/TEST-2]. [Zobrazit v kódu →|{BLOB}]
  *Jak opravit:* nová verze ji musí umět dokončit.
  *Navazující úkol:* oprava zabere víc času a sloučení nemusí blokovat. Úkol zatím nezakládám, založím ho, až bude potřeba.");
    current_findings(&verdict, &items)
}

#[test]
fn jira_restricts_published_targets_to_the_task_and_confirmed_people() {
    let source = mentioned();
    let doc = adf(&source);
    assert_eq!(doc["content"][0]["type"], "paragraph");
    assert!(
        doc["content"]
            .as_array()
            .unwrap()
            .iter()
            .any(|v| v["type"] == "expand")
    );
    for markup in ["h2.", "{expand"] {
        assert!(!doc.to_string().contains(markup));
    }
    let args = |author| ["--author", author, "--product-owner", OWNER];
    assert!(check(&source, &args(AUTHOR), 0).is_empty());
    assert_eq!(
        targets(&doc),
        [
            AUTHOR,
            OWNER,
            "https://github.com/o/r/pull/7/files",
            BLOB,
            AUTHOR,
            OWNER,
            "https://jira.example.test/browse/TEST-2",
            BLOB
        ]
    );
    let other = source.replace(
        "* 🔴",
        "{quote}\nOdpověď [~accountid:acc-someone-else] zní ano.\n{quote}\n* 🔴",
    );
    assert!(targets(&adf(&other)).contains(&"acc-someone-else"));
    for author in [AUTHOR, "none"] {
        let out = check(&other, &args(author), 2);
        assert!(out.contains("violation: mention: every mention is the author of the changes or the product owner: \"acc-someone-else\""),"{out}");
    }
}
#[test]
fn jira_only_closes_an_attributed_reply_on_the_same_issue() {
    let reply = "https://jira.example.test/browse/TEST-1?focusedCommentId=123";
    let items = format!(
        "* ℹ️ *(question):* [~accountid:{OWNER}] má export přeskočit zrušené objednávky?\n  ✅ *Odpověď* (Anna Nová, 30. 11.): zrušené objednávky se přeskočí. [Odpověď ve vlákně|{reply}]"
    );
    let source = current_findings("Otázka k exportu je zodpovězená.", &items)
        .replace("⚠️ Nálezy", "✅ Nálezy");
    assert!(check(&source, &["--product-owner", OWNER], 0).is_empty());
    let doc = adf(&source);
    let published = targets(&doc);
    assert!(published.contains(&reply) && published.contains(&OWNER));
    assert!(
        check(&source.replace("TEST-1?", "TEST-2?"), &[], 2)
            .contains("links: a link points into a pull request")
    );
    assert!(
        check(&source.replace(" (Anna Nová, 30. 11.)", ""), &[], 2)
            .contains("warning title for an open finding")
    );
}

#[test]
fn jira_requires_one_whole_change_link_above_the_findings() {
    let line = SOURCE
        .lines()
        .find(|line| line.starts_with("Celou změnu"))
        .unwrap();
    let duplicate = "[Celá změna|https://github.com/o/r/pull/7/files]";
    for replacement in [
        line.replace("kód změny na GitHubu", "Celá změna"),
        line.replace("kód změny na GitHubu", "kód v pull requestu"),
        format!("* {line}"),
        String::new(),
    ] {
        let out = check(&SOURCE.replace(line, &replacement), &[], 2);
        assert!(out.contains("violation: links: the findings block opens with one line that links the whole change of the pull request"),"{out}");
    }
    let out = check(
        &SOURCE.replace("* 🔴", &format!("{duplicate}\n* 🔴")),
        &[],
        2,
    );
    assert!(
        out.contains(&format!(
            "violation: links: the whole-change link only opens a findings block: {duplicate}"
        )),
        "{out}"
    );
}

// Jira enriches mentions and can split a single run without changing its marks.
fn comparable(mut node: Value) -> Value {
    node.as_object_mut().unwrap().remove("version");
    if node["type"] == "mention" {
        node["attrs"] = json!({"id":node["attrs"]["id"].as_str().unwrap()});
    }
    if let Some(children) = node.get_mut("content") {
        let mut merged: Vec<Value> = Vec::new();
        for child in children.as_array_mut().unwrap().drain(..).map(comparable) {
            if let Some(last) = merged.last_mut()
                && last["type"] == "text"
                && child["type"] == "text"
                && last["marks"] == child["marks"]
            {
                last["text"] = json!(format!(
                    "{}{}",
                    last["text"].as_str().unwrap(),
                    child["text"].as_str().unwrap()
                ));
            } else {
                merged.push(child);
            }
        }
        *children = Value::Array(merged);
    }
    node
}
#[test]
fn jira_reference_document_matches_after_rendering_and_validates_before_publication() {
    let path = root().join("tests/Fixtures/jira-cr-comment");
    let file = path.join("review.wiki");
    let out = Command::new(bin("ai-review-engine"))
        .args([
            "jira-comment",
            "--criteria",
            "none",
            "--author",
            "712020:00000000-0000-4000-8000-00000000a001",
            "--product-owner",
            "712020:00000000-0000-4000-8000-00000000b002",
            "--repository",
            "acme/app",
            "--pull-request",
            "7",
            "--jira-issue",
            "https://example.atlassian.net/browse/ACME-1",
        ])
        .arg(&file)
        .output()
        .unwrap();
    assert!(success(out).is_empty());
    let marked = fs::read_to_string(file).unwrap().replace(
        "\n{agent-marker}\n",
        "\n_cr-comment:actor=0123456789abcdef_\n",
    );
    let expected = json(&fs::read(path.join("reference.adf.json")).unwrap());
    assert_eq!(comparable(adf(&marked)), comparable(expected));
}

#[path = "jira_people.rs"]
mod people;

#[path = "jira_groups.rs"]
mod groups;
