use std::{env, fs, io::Write, process::exit};
fn main() {
    let args: Vec<_> = env::args().skip(1).collect();
    let cmd = args.join(" ");
    writeln!(
        fs::OpenOptions::new()
            .create(true)
            .append(true)
            .open("calls")
            .unwrap(),
        "{cmd}"
    )
    .unwrap();
    if cmd == "--mime-type -b -" {
        println!("text/plain");
        return;
    }
    if cmd == "--version" {
        return;
    }
    if env::args().next().unwrap().ends_with("curl") {
        let n = args.iter().position(|v| v == "--output").unwrap();
        fs::write(&args[n + 1], "plain text").unwrap();
        return;
    }
    assert!(env::var_os("JIRA_API_TOKEN").is_none());
    assert!(env::var_os("JIRA_API_EMAIL").is_none());
    if cmd.starts_with("jira workitem transition --key ACME-1234 --status ") {
        assert_eq!(args[6], fs::read_to_string("target").unwrap());
        assert_eq!(args[7], "--yes");
        if env::var_os("FAIL_TRANSITION").is_some() {
            exit(4);
        }
        fs::copy("after", "view").unwrap();
        return;
    }
    if cmd.starts_with("jira workitem assign --key ACME-1234 ") {
        assert_eq!(args[6], "@me");
        return;
    }
    if cmd == "jira auth status" {
        println!("Site: acme.atlassian.net\nEmail: agent@example.com");
        return;
    }
    if cmd == "jira workitem comment delete --key ACME-1234 --id 10001" {
        fs::copy("after", "view").unwrap();
        fs::write("deleted", "10001").unwrap();
        return;
    }
    if cmd.starts_with("jira workitem comment update --key ACME-1234 --id 10001 --body-adf ") {
        fs::copy(args.last().unwrap(), "updated").unwrap();
        return;
    }
    let file = if cmd.starts_with("jira workitem view ACME-1234 ") {
        "view"
    } else if cmd.starts_with("jira workitem view ACME-2 ") {
        "subtask"
    } else if cmd.starts_with("jira workitem search ") {
        "search"
    } else if cmd.starts_with("jira workitem comment list --key ACME-1234 ") {
        "comments"
    } else {
        exit(1)
    };
    print!("{}", fs::read_to_string(file).unwrap_or_else(|_| exit(1)))
}
