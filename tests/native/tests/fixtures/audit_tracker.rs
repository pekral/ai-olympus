//! Offline tracker responses. No network calls.
use std::{
    env, fs,
    io::{self, Read},
    process::exit,
};
fn main() {
    let args: Vec<_> = env::args().skip(1).collect();
    let command = args.join(" ");
    let mode = env::var("OUTCOME").unwrap();
    if mode == "triage" {
        match command.as_str() {
            "repo view --json nameWithOwner --jq .nameWithOwner" => println!("o/r"),
            "label list --limit 1000 --json name --jq .[].name" => {
                println!("bug\npriority: high\neffort: small\neffort: medium\neffort: large")
            }
            "issue view 11 --json number,title,body,labels,state" => println!(
                r#"{{"number":11,"title":"fix: correct typo","body":"Correct a typo in README.md","labels":[],"state":"OPEN"}}"#
            ),
            _ if command.starts_with("issue edit 11 ") => {
                use std::io::Write;
                writeln!(
                    fs::OpenOptions::new()
                        .create(true)
                        .append(true)
                        .open("edits")
                        .unwrap(),
                    "{command}"
                )
                .unwrap();
            }
            _ => panic!("unexpected triage call {command}"),
        }
        return;
    }

    if env::args().next().unwrap().ends_with("acli") {
        use std::io::Write;
        writeln!(
            fs::OpenOptions::new().append(true).open("calls").unwrap(),
            "{command}"
        )
        .unwrap();
        match command.as_str() {
            "jira auth status" => println!("Site: example.atlassian.net\nEmail: agent@example.com"),
            "jira workitem view ACME-1234 --fields comment --json" => print!(
                "{}",
                fs::read_to_string(if std::path::Path::new("deleted").exists() {
                    "after"
                } else {
                    "before"
                })
                .unwrap()
            ),
            "jira workitem comment delete --key ACME-1234 --id 123" => {
                if mode == "reject" {
                    exit(6)
                }
                fs::write("deleted", "123").unwrap();
            }
            _ => panic!("unexpected call {command}"),
        }
    } else if env::args().next().unwrap().ends_with("curl") {
        let mut auth = String::new();
        io::stdin().read_to_string(&mut auth).unwrap();
        assert_eq!(auth, "Authorization: token synthetic\n");
        let url = args
            .last()
            .unwrap()
            .strip_prefix("https://api.bugsnag.com/")
            .unwrap();
        let (body, status) = match url.split('?').next().unwrap() {
            "user/organizations" => (r#"[{"slug":"o","id":"1"}]"#, 200),
            "organizations/1/projects" => (r#"[{"slug":"p","id":"2"}]"#, 200),
            "projects/2/errors/abc123/comments" => {
                (r#"{"id":"c9"}"#, if mode == "reject" { 500 } else { 201 })
            }
            _ => panic!("unexpected fixture route {url}"),
        };
        let i = args.iter().position(|s| s == "-o").unwrap();
        fs::write(&args[i + 1], body).unwrap();
        print!("{status}");
    } else if command.starts_with("api --hostname github.com repos/o/r --jq ") {
        println!("o/r");
    } else if command == "api user --jq .login" {
        println!("bot")
    } else if command == "api --method DELETE repos/o/r/issues/comments/123" {
        if mode == "fail-delete" {
            exit(9)
        }
        fs::write("deleted", "123").unwrap();
    } else if command == "api --include repos/o/r/issues/comments/123" {
        assert!(std::path::Path::new("deleted").exists());
        println!("HTTP/2 404");
        exit(1)
    } else if command == "api repos/o/r/issues/5/comments --paginate" {
        if mode == "list-error" {
            exit(1)
        }
        print!("{}", fs::read_to_string("list.json").unwrap());
    } else if command == "api repos/o/r/issues/comments/123"
        && std::path::Path::new("target.json").exists()
    {
        print!("{}", fs::read_to_string("target.json").unwrap());
    } else if let Some(id) = command.strip_prefix("api repos/o/r/issues/comments/") {
        assert!(matches!(id, "123" | "900" | "901"));
        println!(
            r#"{{"id":{id},"issue_url":"https://api.github.com/repos/o/r/issues/5","user":{{"login":"bot"}},"body":"<!-- merge-readiness:actor=bot --> <!-- cr-comment:actor=bot -->"}}"#
        )
    } else if command.starts_with("issue create --repo o/r ") {
        let mut body = String::new();
        io::stdin().read_to_string(&mut body).unwrap();
        assert_eq!(body, "The finding body");
        if mode == "fail-create" {
            exit(5)
        }
        println!("https://github.com/o/r/issues/8")
    } else if command.starts_with("api --hostname github.com graphql") {
        if command.contains("addSubIssue") {
            if mode == "fail-link" {
                exit(6)
            }
            println!("{{}}")
        } else if command.contains("subIssues") {
            println!(
                "{}",
                r#"{"data":{"repository":{"issue":{"subIssues":{"nodes":[{"number":8}]}}}}}"#
            )
        } else {
            let id = if command.ends_with("n=8") {
                "CHILD"
            } else {
                "NODE"
            };
            println!(r#"{{"data":{{"repository":{{"issue":{{"id":"{id}"}}}}}}}}"#)
        }
    } else {
        panic!("unexpected fixture operation {command}")
    }
}
