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
        "status" => println!("Site: example.atlassian.net\nEmail: qa@example.test"),
        "search" if mode == "no-account" => println!("[]"),
        "search" => println!(r#"{{"issues":[{{"fields":{{"assignee":{{"accountId":"qa"}}}}}}]}}"#),
        "view" if Path::new("sent").exists() && mode != "missing" => {
            let sent = fs::read_to_string("sent").unwrap();
            println!(
                r#"{{"fields":{{"comment":{{"startAt":0,"total":1,"comments":[{{"id":"17","author":{{"accountId":"qa"}},"body":{sent}}}]}}}}}}"#
            );
        }
        "view" => print!("{}", fs::read_to_string("before").unwrap()),
        "comment" => {
            let file = match args[3].as_str() {
                "create" => &args[7],
                "update" => &args[9],
                _ => panic!(),
            };
            fs::copy(file, "sent").unwrap();
            println!(r#"{{"id":"17"}}"#);
            if mode == "refused" {
                std::process::exit(1)
            }
        }
        _ => panic!(),
    }
}
