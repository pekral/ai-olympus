use std::{env, fs, io::Write, path::Path, process::exit};

fn read(name: &str) -> String {
    fs::read_to_string(name).unwrap_or_else(|_| exit(1))
}
fn main() {
    let args = env::args().skip(1).collect::<Vec<_>>();
    let exe = env::args().next().unwrap();
    let name = Path::new(&exe).file_name().unwrap().to_str().unwrap();
    let request = args.join(" ");
    writeln!(
        fs::OpenOptions::new()
            .create(true)
            .append(true)
            .open("calls")
            .unwrap(),
        "{name} {request}"
    )
    .unwrap();
    match name {
        "ai-team" if request == "jira-load TEAM-42" => {
            let status = if Path::new("transition").exists() {
                "Ready to Deploy"
            } else {
                "Code Review"
            };
            let assignee = if Path::new("assigned").exists() {
                "Pat Author"
            } else {
                ""
            };
            println!(
                r#"{{"key":"TEAM-42","status":"{status}","assignee":"{assignee}","url":"https://example.atlassian.net/browse/TEAM-42"}}"#
            )
        }
        "ai-team" => {
            assert_eq!(args[0], "github-load");
            let kind = match args[1].as_str() {
                "https://github.com/acme/app/pull/12" => "pr",
                "https://github.com/acme/app/issues/11" => "issue",
                _ => panic!("{request}"),
            };
            let field = |key: &str| {
                fs::read_to_string(format!("{kind}-{key}"))
                    .map(|v| format!("\"{v}\""))
                    .unwrap_or_default()
            };
            print!(
                "{}",
                read(kind)
                    .replace("LABEL", &field("label"))
                    .replace("ASSIGNEE", &field("assignee"))
            );
        }
        "acli" => match request.as_str() {
            "jira auth status" => {
                println!("Site: example.atlassian.net\nEmail: operator@example.invalid")
            }
            "jira workitem transition --key TEAM-42 --status Ready to Deploy --yes" => {
                fs::write("transition", []).unwrap()
            }
            s if s.starts_with("jira workitem search --jql key = TEAM-42 AND assignee = ") => {
                if Path::new("assigned").exists() {
                    println!(r#"[{{"key":"TEAM-42"}}]"#)
                } else {
                    println!("[]")
                }
            }
            "jira workitem assign --key TEAM-42 --assignee @me --yes --json"
            | "jira workitem assign --key TEAM-42 --assignee pat@example.invalid --yes --json" => {
                if env::var("CASE").unwrap() != "unconfirmed" {
                    fs::write("assigned", []).unwrap();
                }
            }
            _ => panic!("{request}"),
        },

        "gh" => match request.as_str() {
            s if s.starts_with("api --hostname github.com repos/acme/app --jq") => {
                println!("acme/app")
            }
            "api user/emails" => {
                println!(r#"[{{"email":"operator@example.invalid","verified":true}}]"#)
            }
            "api user --jq .login" => println!("operator"),
            s if s.starts_with("label list ") => print!("{}", read("labels")),
            "api repos/acme/app" => println!(r#"{{"default_branch":"main"}}"#),
            s if s.starts_with("api ") => {
                let path = args
                    .last()
                    .unwrap()
                    .strip_prefix("repos/acme/app/git/")
                    .unwrap();
                print!("{}", read(&path.replace('/', "_")))
            }
            s if s.starts_with("pr edit 12 --repo acme/app ")
                || s.starts_with("issue edit 11 --repo acme/app ") =>
            {
                assert_eq!(args.len(), 7);
                let field = match args[5].as_str() {
                    "--add-label" => "label",
                    "--add-assignee" => "assignee",
                    _ => panic!("{s}"),
                };
                if !Path::new("lost").exists() {
                    fs::write(format!("{}-{field}", args[0]), &args[6]).unwrap();
                }
            }
            _ => panic!("{request}"),
        },
        _ => panic!("{name}"),
    }
}
