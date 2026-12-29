use super::*;

const START: &str = "h3. PR #11 — Synchronizuje nové objednávky a plní kritérium 1";
const BLOCK: &str = "{expand:⚠️ Akceptační kritéria}\nProšel jsem obě části na stejných verzích.\n* Hromadné odeslání vyžaduje opravu.\n{expand}";
const MARKER: &str = "{expand:Technická značka pro AI agenty}";
fn grouped() -> String {
    let scenario = SOURCE
        .split_once("{expand:⚠️ Testovací scénáře}")
        .unwrap()
        .1
        .split_once("# {color:#216e4e}")
        .unwrap()
        .0;
    let group = format!(
        "{START}

{{expand:✅ Nálezy z kontroly kódu}}
Celou změnu si můžeš projít tady: [kód změny na GitHubu|https://github.com/o/r/pull/11/files]
Kontrola nenašla žádný bod k vyřešení.
{{expand}}

{{expand:⚠️ Testovací scénáře}}{scenario}{{expand}}
{{expand:Co se změnilo a co to ovlivní}}
* Synchronizace obchodu nově zpracuje jen nové objednávky.
{{expand}}"
    );
    let other = group.replace("#11", "#12").replace("pull/11", "pull/12");
    format!(
        "{}\n\n{BLOCK}\n\n{group}\n\n{other}\n\n{MARKER}\n{{agent-marker}}\n{{expand}}",
        SOURCE.lines().next().unwrap()
    )
}
fn check_group(text: &str, opts: &[&str], exit: i32) -> String {
    let mut args = vec!["--pull-request", "11", "--pull-request", "12"];
    args.extend_from_slice(opts);
    check(text, &args, exit)
}

#[test]
fn report_applies_only_to_the_selected_pull_request() {
    let dir = tempfile::tempdir().unwrap();
    let path = dir.path().join("report.json");
    let observation = "Neprošlo, soubor obsahoval i smazanou objednávku.";
    let report = json!({"head":"a".repeat(40),"round":"round-1","scenarios":[{
        "channel":"browser","exception":null,"id":"deleted-orders","input":"export objednávek",
        "observation":observation,"scenario":"Export vynechá smazané objednávky.","verdict":"Failed"
    }]});
    fs::write(&path, report.to_string()).unwrap();
    let opts = &[
        "--scenario-report",
        path.to_str().unwrap(),
        "--scenario-pull-request",
        "12",
    ];
    let failure = grouped()
        .replace("#946f00", "#ae2e24")
        .replace("⚠️ Export", "❌ Export")
        .replace(
            "interaktivní test neproběhl, scénář není ověřený.",
            observation,
        );
    check_group(&failure, opts, 0);
    check_group(
        &failure.replacen(observation, "změněný výsledek.", 1),
        opts,
        0,
    );
    let mut selected = failure.clone();
    let start = selected.rfind(observation).unwrap();
    selected.replace_range(start..start + observation.len(), "změněný výsledek.");
    assert!(
        check_group(&selected, opts, 2)
            .contains("Test result does not match the accepted observation")
    );
}
#[test]
fn grouped_reviews_bind_titles_findings_and_links() {
    let clean = grouped();
    assert!(check_group(&clean, &[], 0).is_empty());
    let prefix = "h3. PR #11 — ";
    for (suffix, exit) in [("", 0), ("ě", 2), ("{{název}}", 2)] {
        let heading = format!(
            "{prefix}{}{suffix}",
            "ř".repeat(255 - "PR #11 — ".chars().count())
        );
        check_group(&clean.replace(START, &heading), &[], exit);
    }
    let wrong = clean.replace("pull/12/files", "pull/11/files");
    assert!(check_group(&wrong,&[],2).contains("violation: links: the whole-change link of a group points to the pull request of that group"));
    let pending = clean.replace("✅ Nálezy", "⚠️ Nálezy");
    let item = SOURCE[SOURCE.find("* 🔴").unwrap()..]
        .split_once("\n{expand}")
        .unwrap()
        .0;
    let shared = item.replace(
        "Blokuje sloučení: export zahrne i smazané objednávky.",
        "PR #11 a PR #12 sdílejí chybu.",
    );
    let stack=pending.replace(START,&format!("{{expand:⚠️ Nálezy z kontroly kódu}}\n{shared}\nPR #12 — {{{{Synchronizace}}}} čeká na samostatnou kontrolu.\n{{expand}}\n{START}"));
    check_group(&stack, &[], 0);
    check_group(
        &stack.replace("PR #12 — {{Synchronizace}}", "PR #999 — {{Synchronizace}}"),
        &[],
        2,
    );
    let both = shared.replace(
        &format!("PR #11 a PR #12 sdílejí chybu. [Zobrazit v kódu →|{BLOB}]"),
        "Obě části synchronizace (PR #11 a PR #12) po nasazení selžou.",
    );
    let above = pending.replace(
        BLOCK,
        &format!("{BLOCK}\n{{expand:⚠️ Nálezy z kontroly kódu}}\n{both}\n{{expand}}"),
    );
    assert!(check_group(&above, &[], 0).is_empty());
}
#[test]
fn criteria_and_changes_keep_actions_and_navigation_out() {
    let call = format!(
        "[~accountid:{AUTHOR}], potvrď prosím nález a oprav ho, nebo ho v odpovědi vyvrať."
    );
    let open = SOURCE.replace("✅ Akceptační", "⚠️ Akceptační").replace(
        "Všechna kritéria kód splňuje. Jednu odchylku od kritéria 2 schválila Jana 24. 11.",
        "* Hromadné odeslání není ověřené.",
    );
    assert!(check(&open, &[], 0).is_empty());
    for text in [open, grouped()] {
        let bad = text.replacen("\n{expand}", &format!("\n{call}\n{{expand}}"), 1);
        assert!(check_group(&bad, &[], 2).contains(&format!(
            "violation: criteria: the block calls on nobody: {call}"
        )));
    }
    for suffix in ["", "/files"] {
        let impact = SOURCE
            .lines()
            .find(|line| line.starts_with("* Export objednávek"))
            .unwrap();
        let bad = SOURCE.replace(
            impact,
            &format!("* [Celá změna|https://github.com/o/r/pull/7{suffix}]"),
        );
        assert!(check(&bad, &[], 2).contains("violation: links:"));
    }
    let end = "{expand}\n{expand:⚠️ Testovací scénáře}";
    let known=SOURCE.replace(end,&format!("\nh3. Už nahlášené v propojeném issue\n\n* *(bug):* Propojené issue už hlásí stejný problém. [TEST-12|https://jira.example.test/browse/TEST-12]\n{end}"));
    assert!(check(&known,&[],2).contains("violation: findings: a finding that an already created task covers is no finding; name it with its link in the opening paragraph only: "));
    let template =
        fs::read_to_string(root().join("skills/pr-summary/templates/pr-summary-jira.md")).unwrap();
    assert!(!template.contains("h3. Already reported in a linked issue"));
}
