use super::*;
const REPORT: &str = include_str!("report.txt");
fn image(hex: &str) -> Vec<u8> {
    let (pairs, rest) = hex.trim().as_bytes().as_chunks::<2>();
    assert!(rest.is_empty());
    pairs
        .iter()
        .map(|p| u8::from_str_radix(std::str::from_utf8(p).unwrap(), 16).unwrap())
        .collect()
}
pub fn build(mode: &str, captured: bool) -> String {
    let report = if mode == "capture-security" {
        REPORT.replace("Critical 1. Save", "Critical 1. [security] Save")
    } else {
        REPORT.to_owned()
    };
    fs::write("report.md", &report).unwrap();
    let out = Command::new("ai-review-engine")
        .args([
            "extract-findings",
            "--round",
            "--repo",
            "example/project",
            "--pr",
            "7",
            "--input",
            "report.md",
        ])
        .output()
        .unwrap();
    assert!(out.status.success(), "{}", err(&out));
    let findings: Vec<Value> = String::from_utf8(out.stdout)
        .unwrap()
        .lines()
        .map(|line| serde_json::from_str(line).unwrap())
        .collect();
    let mut manifest = vec![];
    let mut evidence = vec![];
    let mut images = vec![];
    let mut assets = json!({});
    let dir = env::current_dir()
        .unwrap()
        .join(".codex/run/fixture.artifacts");
    fs::create_dir(&dir).unwrap();
    for (step, state, observed, english, label, hex) in [
        (
            "Save",
            "head",
            "Uložení selhalo.",
            "The save failed.",
            "HEAD",
            include_str!("save-head.png.hex"),
        ),
        (
            "Send",
            "head",
            "Odeslání selhalo.",
            "The dispatch failed.",
            "After the change (HEAD)",
            include_str!("send-head.png.hex"),
        ),
        (
            "Send",
            "base",
            "Zásilka přešla do stavu Odesláno.",
            "The delivery moved to Sent.",
            "Before the change (BASE)",
            include_str!("send-base.png.hex"),
        ),
    ] {
        let file = dir.join(format!("{}-{state}.png", step.to_lowercase()));
        fs::write("raw.png", image(hex)).unwrap();
        let sanitize = Command::new("ai-agent-policy")
            .args(["sanitize-png", "raw.png"])
            .arg(&file)
            .output()
            .unwrap();
        assert!(sanitize.status.success(), "{}", err(&sanitize));
        let fid = findings
            .iter()
            .find(|f| f["file"] == format!("src/{step}.php"))
            .unwrap()["finding_id"]
            .as_str()
            .unwrap();
        let fid = match (mode, step) {
            ("fabricated-id", "Save") => "f-0123456789abcdef",
            ("absent-id", "Save") => "r-0123456789abcdef",
            _ => fid,
        };
        let baseline = state == "base";
        let mut entry = json!({"file":file,"finding_id":fid,"finding_type":"bug","state":state,"do_not_file_publicly":false,"observed":observed,"observed_review":english});
        let mut proof = entry.clone();
        proof.as_object_mut().unwrap().extend(json!({"step":step,"viewport":"desktop","kind":"ui","verdict":if baseline{"passed"}else{"failed"},"own_pixels":true,"visually_verified":true,"secret_free":true,"regression":step=="Send","revision":if baseline{BASE}else{HEAD},"sha256":digest(fs::read(&file).unwrap())}).as_object().unwrap().clone());
        entry.as_object_mut().unwrap().extend(json!({"crop":"page","masking":"none","masked_in_capture_session":false,"not_error_page":true,"own_data_only":true,"default_branch":baseline.then_some("release")}).as_object().unwrap().clone());
        if mode == "sentence-mismatch" && step == "Save" {
            entry["observed"] = json!("Uložení nešlo.")
        }
        if mode == "bad-sentence" && step == "Send" && !baseline {
            proof["observed_review"] = json!("Dispatch *failed*.")
        }
        if mode == "capture-unverified" && step == "Save" {
            proof["visually_verified"] = json!(false);
        }
        evidence.push(proof);
        if captured && !(mode == "no-base" && baseline) {
            manifest.push(entry)
        }
        let key = format!("pr-7/{}-{fid}-{state}.png", &HEAD[..12]);
        assets[&key] = json!(file);
        let caption = format!("{label} – {english}");
        let image = format!(
            "**{caption}**\n![{caption}](https://github.com/example/project/blob/{}/{key}?raw=true)",
            "c".repeat(40)
        );
        let image = match (mode, step) {
            ("missing-bold", "Save") => image.split_once('\n').unwrap().1.to_owned(),
            ("wrong-alt", "Save") => {
                image.replace(&format!("![{caption}]"), "![Default branch (master)]")
            }
            ("duplicate-asset", "Save") => format!("{image}\n\n{image}"),
            ("wrong-caption", "Save") => image.replace(&caption, "Default branch (master)"),
            _ => image,
        };
        images.push(image);
    }
    save("assets", &assets);
    save(MANIFEST, &json!(manifest));
    save(
        ".codex/run/fixture.screenshot-evidence.json",
        &json!({"jira_source":URL,"target":PULL,"reviewed_head":HEAD,"captures":evidence}),
    );
    let encoded = report
        .trim_end()
        .replace('&', "&amp;")
        .replace('<', "&lt;")
        .replace('>', "&gt;");
    let body = format!(
        "{}\n<!-- cr-review-meta\n{encoded}\n-->\n<!-- cr-comment:actor=qa -->",
        images.join("\n")
    );
    save(
        "review",
        &json!({"id":9,"body":body,"state":"CHANGES_REQUESTED","commit_id":HEAD,"submitted_at":"2026-11-20T10:00:00Z","user":{"login":"qa"},"author_association":"MEMBER"}),
    );
    if matches!(mode, "legacy-review" | "superseded") {
        let body = format!(
            "{REPORT}\n{}\n<!-- cr-comment:actor=qa -->",
            images.join("\n")
        );
        save(
            "legacy-review",
            &json!({"id":10,"body":body,"created_at":"2026-11-21T10:00:00Z","user":{"login":"qa"},"author_association":"MEMBER"}),
        );
        if mode == "legacy-review" {
            return digest(body);
        }
    }
    digest(body)
}
