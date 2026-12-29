use super::*;

#[test]
fn questions_only_require_the_confirmed_owner_or_author() {
    let dir = tempfile::tempdir().unwrap();
    let file = dir.path().join("questions");
    for extra in [
        "",
        "* Další krok. Navrhuju pokračovat. Souhlasíš?",
        "[Odkaz|https://example.com]",
        "h2. Závěr",
        "Ani jedno sloučení neblokuje.",
        "[~accountid:other] Jak ověříme mezní datum?",
        "Report jsem aktualizoval.",
    ] {
        let text = format!(
            "[~accountid:{OWNER}] údaje se obnovují v poledne. Navrhuju polední obnovu zachovat. Souhlasíš?\n\n[~accountid:example-author] Jak ověříme jiný termín u Free účtů?"
        );
        fs::write(&file, format!("{text}\n\n{extra}\n")).unwrap();
        let out = Command::new(bin("ai-review-engine"))
            .args([
                "jira-comment",
                "--questions-only",
                "--product-owner",
                OWNER,
                "--author",
                "example-author",
            ])
            .arg(&file)
            .output()
            .unwrap();
        assert_eq!(
            out.status.code(),
            Some(if extra.is_empty() { 0 } else { 2 }),
            "{extra}: {out:?}"
        );
    }
}

#[test]
fn only_confirmed_people_with_an_action_receive_mentions() {
    let text = mentioned();
    let unknown =
        "violation: mention: every mention is the author of the changes or the product owner";
    for (flag, account, missing) in [
        ("--author", AUTHOR, OWNER),
        ("--product-owner", OWNER, AUTHOR),
    ] {
        assert!(check(&text, &[flag, account], 2).contains(&format!("{unknown}: {missing:?}")));
    }
    let item = SOURCE[SOURCE.find("* 🔴").unwrap()..]
        .split_once("\n{expand}")
        .unwrap()
        .0;
    let verdict = SOURCE.lines().next().unwrap();
    let anonymous = current_findings(verdict, &format!("{item}\n* ℹ️ *(question):* Platí to?"));
    check(&anonymous, &[], 0);
    let tester = current_findings(
        "[~accountid:712020:tester] prosím ověř otázku níž.",
        &format!(
            "{item}\n* ℹ️ *(question):* [~accountid:712020:tester] ověří tester obnovení po timeoutu?"
        ),
    );
    check(&tester, &["--tester", "712020:tester"], 0);
    assert!(check(&tester, &[], 2).contains(unknown));
    let q = current_findings(
        verdict,
        "* ℹ️ *(question):* Má export přeskočit zrušené objednávky?",
    );
    check(&q, &[], 0);
    for source in [q, SOURCE.to_string()] {
        assert!(
            check(&source.replace("⚠️ Nálezy", "✅ Nálezy"), &[], 2)
                .contains("warning title for an open finding")
        );
    }
}

#[test]
fn jira_mentions_must_start_the_action_and_match_the_opening_paragraph() {
    let text = mentioned();
    let args = &["--author", AUTHOR, "--product-owner", OWNER];
    let actor = format!("[~accountid:{AUTHOR}]");
    let owner = format!("[~accountid:{OWNER}]");
    let ask = format!(
        "{actor} prosím tě oprav to v tomhle ticketu, oprava je rychlá a navazující úkol nenavrhuji."
    );
    let plain = "oprava je rychlá a navazující úkol nenavrhuji.";
    let q = "Má export přeskočit zrušené objednávky?";
    let question = format!("{owner} má export přeskočit zrušené objednávky?");
    let position =
        "only the opening paragraph, a line \"Fix in this ticket\" and a question mention anyone: ";
    let fix = "a line \"Fix in this ticket\" starts with the mention of the author";
    let recipient = "a question starts with its confirmed product owner, author or tester";
    let missing = "the opening paragraph mentions each person who must act: the author for fixes and every confirmed question recipient";
    let reject = |from: &str, to: &str, reason: &str| {
        assert!(text.contains(from), "{from}");
        let out = check(&text.replace(from, to), args, 2);
        assert!(
            out.contains(&format!("violation: mention: {reason}")),
            "{from}: {out}"
        );
    };
    reject(&ask, plain, fix);
    reject(
        &format!(", {owner} potřebuju"),
        &format!(" a {owner} potřebuju"),
        &format!("{position}Před"),
    );
    reject(
        "  *Kroky:* Otevřít",
        &format!("  *Kroky:* {actor} Otevřít"),
        &format!("{position}  *Kroky:*"),
    );
    reject(
        "teď je vynechá.",
        &format!("teď je vynechá. {owner}"),
        &format!("{position}* Export"),
    );
    reject(
        " Úkol zatím",
        &format!(" {actor} Úkol zatím"),
        &format!("{position}  *Navazující úkol:*"),
    );
    reject(
        "Blokuje sloučení:",
        &format!("{actor} Blokuje sloučení:"),
        &format!("{position}* 🔴"),
    );
    reject(
        &question,
        &question.replace(OWNER, "other"),
        &format!("{position}* ℹ️ *(question):*"),
    );
    reject(&question, q, recipient);
    reject(&ask, &format!("{plain} {actor}"), fix);
    reject(&question, &format!("{q} {owner}"), recipient);
    reject(
        &format!("{actor} prosím tě oprav bod"),
        "prosím tě oprav bod",
        missing,
    );
    reject(&format!("{owner} potřebuju"), "potřebuju", missing);
    reject(
        &ask,
        &ask.replace(AUTHOR, OWNER),
        &format!("{position}  *Opravit v tomhle ticketu:*"),
    );
    let idle = SOURCE.replace(SOURCE.lines().next().unwrap(), text.lines().next().unwrap());
    assert!(check(&idle, args, 2).contains(&format!("{position}Před")));
}

#[test]
fn repeat_review_keeps_closed_questions_visible_and_reopens_blockers() {
    let answer = "  ✅ *Odpověď* (Anna Nová, 30. 11.): zrušené objednávky se přeskočí. Kód to splňuje. Sloučení to neblokuje. [Odpověď ve vlákně|https://jira.example.test/browse/TEST-1?focusedCommentId=123]";
    let question = format!(
        "* ℹ️ *(question):* [~accountid:{OWNER}] má export přeskočit zrušené objednávky? Blokuje sloučení.\n{answer}"
    );
    let review = current_findings(
        "V druhém kole jsem ověřil opravený export. Nic není sloučené ani nasazené.",
        &question,
    )
    .replace("⚠️ Nálezy", "✅ Nálezy");
    let start = review.find("Prošel jsem si").unwrap();
    let end = review.find("\n{expand}").unwrap();
    let text = review.replace(
        &review[start..end],
        &format!(
            "Prošel jsem dohodnuté chování.\n* Má export přeskočit zrušené objednávky?\n{answer}"
        ),
    );
    let args = &["--repeat-review", "--product-owner", OWNER];
    check(&text, args, 0);
    let out = check(
        &text.replace("Sloučení to neblokuje.", "Sloučení to blokuje."),
        args,
        2,
    );
    assert!(
        out.contains("warning title for an open finding")
            && out.contains("criteria title must show a warning"),
        "{out}"
    );
}
