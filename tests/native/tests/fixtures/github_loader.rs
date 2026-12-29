use std::{env, fs, io::Write, process::exit};
fn main() {
    assert_eq!(env::var("GH_HOST").unwrap(), "github.com");
    let cmd = env::args().skip(1).collect::<Vec<_>>().join(" ");
    writeln!(
        fs::OpenOptions::new()
            .append(true)
            .create(true)
            .open("calls")
            .unwrap(),
        "{cmd}"
    )
    .unwrap();
    let case = env::var("CASE").unwrap();
    if cmd == "api repos/acme/widgets/issues/445" {
        if case == "no-item" {
            exit(1)
        }
        println!("{}", env::var("ITEM").unwrap());
        return;
    }
    if cmd == "api user --jq .login" {
        if case == "no-actor" {
            exit(1)
        }
        println!("{}", env::var("ACTOR").unwrap());
        return;
    }
    let data = if cmd.starts_with("issue view 445 --repo acme/widgets --json ") {
        if case == "missing" {
            exit(1)
        }
        "issue"
    } else if cmd.starts_with("pr view 123 --repo acme/widgets --json ") {
        "pr"
    } else if cmd.starts_with("repo view acme/widgets ") {
        if case == "unknown" {
            exit(1)
        }
        println!("{}", case == "private");
        return;
    } else if cmd.starts_with("api graphql ") {
        if case == "fail" || case == "no-sub" && cmd.contains("subIssues(first") {
            exit(1)
        }
        "relations"
    } else if cmd == "api --method GET --paginate repos/acme/widgets/pulls/123/comments --slurp" {
        if case == "no-review" {
            exit(1)
        }
        "review"
    } else if cmd == "api --method GET --paginate repos/acme/widgets/issues/123/comments --slurp" {
        if case == "no-timeline" {
            exit(1)
        }
        "timeline"
    } else {
        panic!("unrecognized operation {cmd}")
    };
    println!("{}", fs::read_to_string(data).unwrap());
}
