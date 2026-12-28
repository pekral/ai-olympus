use std::{env, fs, process};
fn main() {
    let exe = env::current_exe().unwrap();
    let args: Vec<_> = env::args().skip(1).collect();
    if args == ["--version"] {
        return;
    }
    match exe.file_name().unwrap().to_str().unwrap() {
        "ai-team" if args[0] == "jira-load" => {
            if !std::path::Path::new("source.json").exists() {
                process::exit(3);
            }
            print!("{}", fs::read_to_string("source.json").unwrap());
        }
        "curl" if args.iter().any(|a| a == "--output") => {
            let url = args.last().unwrap();
            assert!(env::var_os("JIRA_API_TOKEN").is_none());
            assert!(args.iter().any(|a| a == "--config"));
            fs::OpenOptions::new()
                .create_new(true)
                .write(true)
                .open("called")
                .unwrap();
            fs::write("called", url).unwrap();
            let index = args.iter().position(|v| v == "--output").unwrap();
            fs::copy("sample.png", &args[index + 1]).unwrap();
        }
        "curl" | "gh" => process::exit(1),
        _ => process::exit(93),
    }
}
