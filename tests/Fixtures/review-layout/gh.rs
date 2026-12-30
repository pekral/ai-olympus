use std::{env, fs, io, io::Write};
fn main() {
    let args = env::args().skip(1).collect::<Vec<_>>();
    let scenario = env::var("REVIEW_SCENARIO").unwrap_or_default();
    let mut sha = "7c1d2aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa".to_owned();
    if args
        .get(3)
        .is_some_and(|route| route == "repos/o/r/pulls/7")
    {
        if scenario == "stale" || scenario == "moved" && fs::metadata("seen").is_ok() {
            sha = "b".repeat(40);
        }
        fs::write("seen", "1").unwrap();
    }
    if scenario == "tree"
        && args
            .get(3)
            .is_some_and(|route| route.contains("/git/trees/"))
    {
        std::process::exit(1);
    }
    if args[0] == "repo" {
        assert_eq!(
            args[1..],
            [
                "view",
                "https://github.com/o/r",
                "--json",
                "isPrivate",
                "--jq",
                ".isPrivate"
            ]
        );
        let value = env::var("MOCK_VISIBILITY").unwrap_or_else(|_| "true".to_owned());
        if value == "error" {
            std::process::exit(1);
        }
        println!("{value}");
        return;
    }
    assert_eq!(args[..3], ["api", "--hostname", "github.com"]);
    let route = &args[3];
    let answer = match route.as_str() {
        "repos/o/r/pulls/7/reviews"
            if env::var("AI_OLYMPUS_PR_ARTIFACTS").as_deref() == Ok("0") =>
        {
            assert_eq!(args[4..], ["-X", "POST", "--input", "-"]);
            fs::write(
                "legacy-request.json",
                io::read_to_string(io::stdin()).unwrap(),
            )
            .unwrap();
            let mut records = fs::OpenOptions::new()
                .append(true)
                .create(true)
                .open("writes")
                .unwrap();
            writeln!(records, "POST").unwrap();
            if scenario == "write" {
                std::process::exit(1);
            }
            r#"{"html_url":"https://github.com/o/r/pull/7#pullrequestreview-17","id":17}"#.into()
        }
        "user" => "bot".into(),
        "repos/o/r/pulls/7" if args.len() > 4 => sha,
        "repos/o/r/pulls/7" => format!(r#"{{"head":{{"sha":"{sha}"}}}}"#),
        "repos/o/r/pulls/7/files" => fs::read_to_string("files.json").unwrap(),
        s if s.starts_with("repos/o/r/git/trees/") => fs::read_to_string("tree.json").unwrap(),
        s if s.starts_with("repos/o/r/pulls/7/artifacts?") => "[]".into(),
        "repos/o/r/pulls/7/artifacts/17" => fs::read_to_string("saved").unwrap(),
        s if s.starts_with("repos/o/r/pulls/7/artifacts/Code-review-") => {
            assert_eq!(args[4..], ["-X", "PUT", "--input", "-"]);
            let name = s.rsplit('/').next().unwrap();
            let input = io::read_to_string(io::stdin()).unwrap();
            let mut records = fs::OpenOptions::new()
                .append(true)
                .create(true)
                .open("writes")
                .unwrap();
            writeln!(records, "PUT").unwrap();
            if env::var_os("AMBIGUOUS").is_some() {
                std::process::exit(1);
            }
            let data = input.strip_prefix('{').unwrap();
            let response = format!(
                r#"{{"artifact":{{"number":17,"name":"{name}",{data},"versions":[{{"version":1}}],"has_next_page":false}}"#
            );
            fs::write("saved", response).unwrap();
            r#"{"number":17}"#.into()
        }
        other => {
            fs::write("unexpected", other).unwrap();
            std::process::exit(97);
        }
    };
    println!("{answer}");
}
