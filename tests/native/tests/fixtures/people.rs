use std::{env, fs, io::Write, path::Path, process::exit};
fn main() {
    let exe = env::args().next().unwrap();
    let name = Path::new(&exe).file_name().unwrap().to_str().unwrap();
    let args = env::args().skip(1).collect::<Vec<_>>();
    let q = args.join(" ");
    writeln!(
        fs::OpenOptions::new()
            .create(true)
            .append(true)
            .open("calls")
            .unwrap(),
        "{name} {q}"
    )
    .unwrap();
    let mode = env::var("CASE").unwrap();
    let file = match name {
        "ai-team" if args[0] == "person-match" => {
            assert_eq!(args[2], "lookup");
            let out = std::process::Command::new(env::var_os("NATIVE_TEAM").unwrap())
                .args(&args)
                .status()
                .unwrap();
            exit(out.code().unwrap());
        }
        "ai-team" if q == "jira-load TEAM-42" => {
            let id = fs::read_to_string("assigned").unwrap_or_default();
            println!(r#"{{"key":"TEAM-42","assigneeAccountId":"{id}"}}"#);
            return;
        }
        "gh" if q == "api user --jq .login" => {
            println!("operator");
            return;
        }
        "acli" if q == "jira workitem assign --key TEAM-42 --assignee jira-100 --yes --json" => {
            fs::write(
                "assigned",
                if mode == "lost" { "other" } else { "jira-100" },
            )
            .unwrap();
            return;
        }
        "ai-team" if q == "github-load https://github.com/acme/app/pull/12" => "pr",
        "gh" => match q.as_str() {
            s if s.starts_with("api --hostname github.com repos/acme/app --jq") => {
                println!("acme/app");
                return;
            }
            s if s.starts_with("api --hostname github.com repos/other/lib --jq") => exit(1),
            "api repos/acme/app" => "repo",
            "api users/pat" => "user",
            "api repos/acme/app/collaborators/pat/permission" => "permission",
            "api repos/acme/app/collaborators/pat" => exit(if mode == "outsider" { 1 } else { 0 }),
            s if s.starts_with("api repos/acme/app/pulls/12/commits?per_page=100&page=") => {
                "commits"
            }
            s if s.starts_with("api repos/acme/app/commits?author=pat&per_page=100&page=") => {
                "history"
            }
            _ => panic!("{q}"),
        },
        "acli" if q == "jira auth status" => "site",
        "acli" if q.starts_with("jira workitem search --jql project = TEAM AND ") => {
            if mode == "fail" {
                exit(1)
            }
            if args[4].contains("assignee =") {
                "assignee"
            } else {
                "reporter"
            }
        }
        _ => panic!("{name} {q}"),
    };
    print!("{}", fs::read_to_string(file).unwrap_or_else(|_| exit(1)));
}
