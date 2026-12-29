//! Only the synthetic transports are on PATH. No request leaves this process.
use super::*;
use std::io::{Read, Write};
use std::os::unix::process::CommandExt;

pub fn dispatch(tool: &str, mode: &str) {
    if tool == "acli" {
        assert_eq!(
            PathBuf::from(env::var_os("ACLI_CONFIG_DIR").unwrap()),
            env::current_dir().unwrap().join("profile")
        );
    }
    let args: Vec<_> = env::args().skip(1).collect();
    let a: Vec<_> = args.iter().map(String::as_str).collect();
    match tool {
        "curl" => curl(&a, mode),
        "acli" => match &a[..3] {
            ["jira", "auth", "status"] => println!("Site: {SITE}\nEmail: qa@example.test"),
            ["jira", "workitem", "search"] => {
                println!("{}", json!([{"fields":{"assignee":{"accountId":"qa"}}}]))
            }
            ["jira", "workitem", "view"] => println!(
                "{}",
                json!({"fields":{"comment":{"startAt":0,"total":0,"comments":[]}}})
            ),
            _ => panic!("unexpected acli operation"),
        },
        "gh" => github(&a, mode),
        "ai-agent-policy" => {
            assert!(matches!(mode, "sync" | "sync-edit"));
            if a.starts_with(&["audit-trail", "record"]) {
                assert!(a.last().unwrap().starts_with("publication reserved;"));
                fs::write("intent-blocked", []).unwrap()
            } else {
                panic!(
                    "{}",
                    Command::new(env::var_os("FIXTURE_POLICY").unwrap())
                        .args(a)
                        .exec()
                )
            }
        }
        _ => panic!("unexpected transport"),
    }
}
fn counter(file: &str) -> usize {
    let n = fs::read_to_string(file)
        .unwrap_or_default()
        .parse()
        .unwrap_or(0);
    fs::write(file, (n + 1).to_string()).unwrap();
    n
}
fn github(a: &[&str], mode: &str) {
    if a.starts_with(&["pr", "view"]) {
        assert_eq!(a[2], PULL);
        let head = if counter("heads") > 0 && mode == "head-moved" {
            BASE
        } else {
            HEAD
        };
        let title = if mode.starts_with("report-link-") {
            "Save deliveries"
        } else {
            "TEST-1 Save deliveries"
        };
        println!(
            "{}",
            json!({"url":PULL,"headRefOid":head,"isCrossRepository":false,"title":title})
        );
        return;
    }
    assert!(a.starts_with(&["api", "--hostname", "github.com"]) && !a.contains(&"-X"));
    let endpoint = a
        .iter()
        .find(|x| x.starts_with("repos/example/project"))
        .unwrap();
    if endpoint.contains("/reviews?") {
        let mut review = read("review");
        let count = counter("reviews");
        if mode == "review-moved" && count > 0 || mode == "review-before-comment" && count >= 4 {
            review["id"] = json!(10)
        }
        println!("{}", json!([[review]]));
    } else if endpoint.contains("/comments?") {
        println!(
            "{}",
            if matches!(mode, "legacy-review" | "superseded") {
                json!([[read("legacy-review")]])
            } else {
                json!([[]])
            }
        );
    } else if endpoint.contains("/compare/") {
        println!("{}", json!({"status":"ahead"}))
    } else if let Some((_, name)) = endpoint.split_once("/contents/") {
        let image = fs::read(
            read("assets")[name.split('?').next().unwrap()]
                .as_str()
                .unwrap(),
        )
        .unwrap();
        if a.contains(&"Accept: application/vnd.github.raw+json") {
            eprintln!("transform: short source buffer");
            std::process::exit(1)
        }
        if a.contains(&"Accept: application/vnd.github.raw") {
            assert_eq!(a.last(), Some(&"Accept: application/vnd.github.raw"));
            std::io::stdout().write_all(&image).unwrap()
        } else if a.contains(&"--jq") {
            println!("{}", image.len())
        } else {
            println!("{}", json!({"type":"file","size":image.len()}))
        }
    } else if endpoint.ends_with("/branches/release") {
        println!("{BASE}")
    } else {
        assert_eq!(*endpoint, "repos/example/project");
        println!(
            "{}",
            if a.last().unwrap().contains(".permissions.push") {
                "example/project"
            } else {
                "release"
            }
        )
    }
}
fn response(status: u16, body: &[u8], location: &str) {
    print!("HTTP/2 {status}\r\n");
    if !location.is_empty() {
        print!("Location: {location}\r\n")
    }
    print!("\r\n");
    std::io::stdout().write_all(body).unwrap()
}
fn reply(status: u16, data: Value) {
    response(status, data.to_string().as_bytes(), "")
}
fn curl(a: &[&str], mode: &str) {
    assert!(
        a.starts_with(&["-q", "--config", "-"]) && !a.contains(&"--location") && !a.contains(&"-L")
    );
    assert!(env::var_os("JIRA_API_TOKEN").is_none());
    let mut config = String::new();
    std::io::stdin().read_to_string(&mut config).unwrap();
    assert!(
        config
            == format!(
                "header = \"Authorization: Basic {}\"\n",
                base64::Engine::encode(
                    &base64::engine::general_purpose::STANDARD,
                    b"qa@example.test:fixture-token"
                )
            )
    );
    let arg = |key: &str| a.windows(2).find(|p| p[0] == key).map(|p| p[1]);
    let path = arg("--url")
        .unwrap()
        .strip_prefix(&format!("https://{SITE}"))
        .unwrap();
    let method = arg("--request").unwrap_or("GET");
    writeln!(
        fs::OpenOptions::new().append(true).open("calls").unwrap(),
        "{method} {path}"
    )
    .unwrap();
    if method == "GET" {
        return get(path, mode);
    }
    let body = fs::read(arg("--data-binary").unwrap().strip_prefix('@').unwrap()).unwrap();
    mutate(method, path, &body, mode)
}
fn get(path: &str, mode: &str) {
    if path == "/rest/api/3/myself" {
        return reply(
            200,
            json!({"accountId":if mode=="actor"{"other"}else{"qa"}}),
        );
    }
    if let Some(q) = path.strip_prefix("/rest/api/3/attachment/content/") {
        let (number, redirect) = q.split_once("?redirect=").unwrap();
        let n = number.parse::<usize>().unwrap();
        if redirect == "false" {
            if mode == "late-base" && n == 40 && counter("baseline-observed") > 0 {
                return response(200, &[], "");
            }
            return response(200, &fs::read(format!("attachment-{n}")).unwrap(), "");
        }
        assert_eq!(redirect, "true");
        return response(
            303,
            &[],
            &format!(
                "https://api.media.atlassian.com/file/{}/binary?token=redacted-in-tests",
                media_id(n)
            ),
        );
    }
    let id = if mode == "issue" { "456" } else { "123" };
    let mut data =
        json!({"id":id,"key":KEY,"self":format!("https://{BACKEND}/rest/api/3/issue/{id}")});
    let route = path.strip_prefix(ISSUE).unwrap();
    match route {
        "?fields=project" => {
            data["fields"] = json!({"project":{"projectTypeKey":match mode{"platform"=>"software","platform-edit"=>"business","unknown-project"=>"unknown",_=>"service_desk"}}})
        }
        "?fields=attachment" => data["fields"] = json!({"attachment":read("attachments")}),
        "?fields=description" => {
            data["fields"] = json!({"description":if mode=="report-link-description"{adf(json!({"type":"text","text":format!("Pull request: {PULL}")}))}else{Value::Null}})
        }
        _ if route.starts_with("/comment?") => {
            let mut comments = read("comments");
            if mode == "report-link-removed" && counter("comment-snapshot-count") >= 2 {
                comments.as_array_mut().unwrap().retain(|v| v["id"] != "15")
            }
            data = json!({"startAt":0,"total":comments.as_array().unwrap().len()+usize::from(mode=="partial"),"comments":comments})
        }
        _ => {
            let id = route.strip_prefix("/comment/").unwrap();
            let comments = read("comments");
            let Some(comment) = comments.as_array().unwrap().iter().find(|v| v["id"] == id) else {
                return reply(404, json!({}));
            };
            data = comment.clone()
        }
    }
    reply(200, data)
}
fn mutate(method: &str, path: &str, body: &[u8], mode: &str) {
    let ledger = fs::read_to_string(".codex/run/fixture.audit").unwrap();
    let questions = mode.starts_with("questions-")
        || mode.starts_with("report-") && ledger.contains("top-level question comment intent");
    if !questions {
        assert!(ledger.contains("publication reserved;"))
    }
    if path == format!("{ISSUE}/attachments") {
        assert!(method == "POST" && ledger.contains("upload intent; no automatic retry"));
        let mut items = read("attachments");
        let n = 40 + items.as_array().unwrap().len();
        let mid = body.windows(4).position(|v| v == b"\r\n\r\n").unwrap();
        let header = std::str::from_utf8(&body[..mid]).unwrap();
        let file = header
            .split_once("filename=\"")
            .unwrap()
            .1
            .split('"')
            .next()
            .unwrap();
        let end = body.windows(4).rposition(|v| v == b"\r\n--").unwrap();
        let png = &body[mid + 4..end];
        let item = json!({"id":n.to_string(),"filename":file,"size":png.len(),"mimeType":"image/png","author":{"accountId":"qa"},"content":format!("https://{BACKEND}/rest/api/3/attachment/content/{n}")});
        items.as_array_mut().unwrap().push(item.clone());
        save("attachments", &items);
        fs::write(format!("attachment-{n}"), png).unwrap();
        if mode == "upload-lost" {
            std::process::exit(28)
        }
        return reply(200, json!([item]));
    }
    assert!(ledger.contains("comment intent; no automatic retry"));
    assert!(matches!(method, "POST" | "PUT"));
    assert_eq!(
        path,
        format!(
            "{ISSUE}/comment{}",
            if method == "PUT" { "/17" } else { "" }
        )
    );
    let document: Value = serde_json::from_slice(body).unwrap();
    assert_eq!(document.as_object().unwrap().len(), 1);
    let mut saved = stored(document["body"].clone());
    let mut comments = read("comments");
    if questions {
        assert_eq!(method, "POST");
        assert!(ledger.contains("top-level question comment intent; no automatic retry"));
        assert!(!document.to_string().contains("cr-comment:actor="));
        assert!(
            document["body"]["content"]
                .as_array()
                .unwrap()
                .iter()
                .all(|v| v["type"] == "paragraph")
        );
        saved["id"] = json!("18");
    } else {
        if matches!(mode, "platform" | "platform-edit") {
            saved.as_object_mut().unwrap().remove("jsdPublic");
        }
        if mode.starts_with("edit-mention") {
            fn enrich(node: &mut Value, other: bool) -> usize {
                if node["type"] == "mention" {
                    node["attrs"]["text"] = json!("＠Petr Example");
                    node["attrs"]["accessLevel"] = json!("");
                    if other {
                        node["attrs"]["id"] = json!("another-account");
                    }
                    return 1;
                }
                node.get_mut("content")
                    .and_then(Value::as_array_mut)
                    .into_iter()
                    .flatten()
                    .map(|n| enrich(n, other))
                    .sum()
            }
            assert_eq!(saved["jsdPublic"], true);
            assert!(enrich(&mut saved["body"], mode == "edit-mention-other") > 0);
        }
        if mode == "mismatched-readback" {
            saved["body"]["content"][0]["content"][0]["text"] =
                json!("Edited between write and confirmation.")
        }
        if mode.starts_with("report-") {
            saved["updated"] = json!(UPDATED)
        }
        if !mode.starts_with("report-") || matches!(mode, "report-update" | "report-update-round") {
            comments = json!([])
        }
    }
    comments.as_array_mut().unwrap().push(saved.clone());
    save("comments", &comments);
    if matches!(mode, "create-lost" | "questions-lost") {
        std::process::exit(28)
    }
    if mode == "edit-lost" {
        return reply(502, json!({"private-error":"unexpected internal response"}));
    }
    response(
        if method == "PUT" { 200 } else { 201 },
        saved.to_string().as_bytes(),
        &format!("{URL}?focusedCommentId={}", saved["id"].as_str().unwrap()),
    )
}
