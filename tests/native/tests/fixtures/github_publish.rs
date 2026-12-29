use std::{
    env, fs,
    io::{self, Read, Write},
    process::exit,
};
fn main() {
    let command = env::args().skip(1).collect::<Vec<_>>().join(" ");
    writeln!(
        fs::OpenOptions::new()
            .create(true)
            .append(true)
            .open("calls")
            .unwrap(),
        "{command}"
    )
    .unwrap();
    match command.as_str() {
        "api user --jq .login" => println!("{}", env::var("ACTOR").unwrap_or("bot".into())),
        "api --hostname github.com repos/acme/widgets --jq if .permissions.push == true then .full_name else empty end" => {
            println!("acme/widgets")
        }
        "api repos/acme/widgets/issues/42" => {
            println!("{}", fs::read_to_string("item").unwrap_or_else(|_| exit(1)))
        }
        "api --method DELETE repos/acme/widgets/issues/comments/801" => {
            fs::write("deleted", "801").unwrap()
        }
        "api --include repos/acme/widgets/issues/comments/801"
            if fs::read_to_string("deleted").unwrap() == "801" =>
        {
            println!("HTTP/2 404 Not Found");
            exit(1)
        }
        "api repos/acme/widgets/issues/comments/801"
        | "api repos/acme/widgets/issues/comments/803"
        | "api repos/acme/widgets/issues/comments/802"
        | "api repos/acme/widgets/issues/comments/804"
        | "api repos/acme/widgets/issues/comments/805"
        | "api repos/acme/widgets/issues/comments/806"
        | "api repos/acme/widgets/issues/comments/807" => println!(
            "{}",
            fs::read_to_string(&command[command.len() - 3..]).unwrap_or_else(|_| exit(1))
        ),
        "api repos/acme/widgets/issues/comments/801 -X PATCH --input -" => {
            let mut data = String::new();
            io::stdin().read_to_string(&mut data).unwrap();
            fs::write("payload", data).unwrap();
            println!(
                "{}",
                r#"{"id":801,"html_url":"https://github.com/acme/widgets/issues/42#issuecomment-801"}"#
            );
        }
        "api repos/acme/widgets/issues/42/comments --paginate" => {
            if env::var("CASE").unwrap() == "missing" {
                eprintln!("gh: Not Found (HTTP 404)");
                exit(1)
            }
            print!("{}", fs::read_to_string("list").unwrap())
        }
        "api repos/acme/widgets/issues/comments/959" => {
            print!("{}", fs::read_to_string("direct").unwrap())
        }
        "api repos/acme/widgets/issues/42/comments -X POST --input -"
        | "api repos/acme/widgets/issues/comments/502 -X PATCH --input -"
        | "api repos/acme/widgets/issues/comments/959 -X PATCH --input -" => {
            let mut data = String::new();
            io::stdin().read_to_string(&mut data).unwrap();
            fs::write("payload", data).unwrap();
            if env::var("CASE").unwrap() == "reject" {
                println!(
                    "{}",
                    r#"{"message":"Resource not accessible by integration"}"#
                );
                exit(1)
            }
            let id = if command.contains("POST") {
                960
            } else if command.contains("502") {
                502
            } else {
                959
            };
            println!(
                r#"{{"id":{id},"html_url":"https://github.com/acme/widgets/pull/42#issuecomment-{id}"}}"#
            )
        }
        _ => panic!("unexpected call {command}"),
    }
}
