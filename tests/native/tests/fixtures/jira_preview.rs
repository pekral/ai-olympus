use std::{env, fs, io::Write, path::Path};
fn main() {
    let args: Vec<_> = env::args().skip(1).collect();
    let mode = env::var("CASE").unwrap();
    let mut calls = fs::OpenOptions::new()
        .create(true)
        .append(true)
        .open("calls")
        .unwrap();
    writeln!(calls, "{}", args.join(" ")).unwrap();
    match args[2].as_str() {
        "status" if mode == "no-email" => println!("Site: example.atlassian.net"),
        "view" if mode == "lookup-error" => std::process::exit(1),
        "status" => println!("Site: example.atlassian.net\nEmail: qa@example.test"),
        "search" if mode == "no-account" => println!("[]"),
        "search" => println!(r#"{{"issues":[{{"fields":{{"assignee":{{"accountId":"qa"}}}}}}]}}"#),
        "view" if mode == "note-old" => print!("{}", fs::read_to_string("before").unwrap()),
        "view" if Path::new("sent").exists() && mode != "missing" => {
            let sent = fs::read_to_string("sent").unwrap();
            let sent = if matches!(mode.as_str(), "enriched" | "wrong-mention") {
                assert!(sent.contains("712020:"));
                let prefix = if mode == "enriched" {
                    "712020:"
                } else {
                    "999999:"
                };
                sent.replace(
                    r#""id":"712020:"#,
                    &format!(r#""accessLevel":"","text":"＠Petr Example","id":"{prefix}"#),
                )
            } else {
                sent
            };
            if mode.starts_with("note") {
                println!(r#"[{{"id":"17","author":{{"accountId":"qa"}},"body":{sent}}}]"#);
                return;
            }
            println!(
                r#"{{"fields":{{"comment":{{"startAt":0,"total":1,"comments":[{{"id":"17","author":{{"accountId":"qa"}},"body":{sent}}}]}}}}}}"#
            );
        }
        "view" => print!("{}", fs::read_to_string("before").unwrap()),
        "comment" => {
            if args[3] == "delete" {
                assert_eq!(&args[6..], ["--id", "17"]);
                if mode == "note-stuck" {
                    std::process::exit(7);
                }
                return;
            }
            if mode == "note-create-error" && args[3] == "create" {
                std::process::exit(9);
            }
            if matches!(
                mode.as_str(),
                "note-update-error" | "note-stuck" | "note-remove"
            ) && args[3] == "update"
            {
                std::process::exit(1);
            }
            let file = match args[3].as_str() {
                "create" => &args[7],
                "update" => &args[9],
                _ => panic!(),
            };
            if args[3] == "create" {
                fs::copy(file, "created").unwrap();
            }
            fs::copy(file, "sent").unwrap();
            if matches!(mode.as_str(), "note-no-id" | "note-old") {
                println!("{{}}");
            } else {
                println!(r#"{{"id":"17"}}"#);
            }
            if mode == "refused" {
                std::process::exit(1)
            }
        }
        _ => panic!(),
    }
}
