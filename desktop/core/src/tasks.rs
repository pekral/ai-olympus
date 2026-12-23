use super::*;
use url::Url;

const JIRA: &[&str] = &[
    "acli",
    "jira",
    "workitem",
    "search",
    "--jql",
    "assignee = currentUser() AND statusCategory != Done ORDER BY updated DESC",
    "--fields",
    "key,summary",
    "--limit",
    "100",
    "--json",
];
const GITHUB: &[&str] = &[
    "gh",
    "issue",
    "list",
    "--assignee",
    "@me",
    "--state",
    "open",
    "--limit",
    "100",
    "--json",
    "number,title,url",
];

fn ticket(item: &Value, jira: bool) -> Option<(String, String)> {
    let (key, title, link) = if jira {
        let key = item["key"].as_str()?;
        let mut u = Url::parse(item["self"].as_str()?).ok()?;
        if u.scheme() != "https"
            || !key
                .bytes()
                .all(|c| c.is_ascii_alphanumeric() || matches!(c, b'-' | b'_'))
        {
            return None;
        }
        u.set_query(None);
        u.set_fragment(None);
        u.set_path(&format!("/browse/{key}"));
        (
            key.to_owned(),
            item["fields"]["summary"].as_str()?,
            u.to_string(),
        )
    } else {
        (
            format!("#{}", item["number"].as_u64()?),
            item["title"].as_str()?,
            item["url"].as_str()?.to_owned(),
        )
    };
    (Job::quick(&link, false).ok()?.name == "prepare-issue-for-merge").then(|| {
        (
            format!("{key}    {}", title.replace(['\n', '\r'], " ")),
            link,
        )
    })
}

async fn assigned(jira: bool) -> Option<Vec<(String, String)>> {
    let args = if jira { JIRA } else { GITHUB };
    let result = Process::new(args.to_vec())
        .timeout(12.seconds())
        .run()
        .await
        .ok()?;
    if !result.successful() {
        return None;
    }
    let items: Vec<Value> = serde_json::from_str(&result.output()).ok()?;
    items.iter().map(|item| ticket(item, jira)).collect()
}

type Tickets = Vec<(String, String)>;
fn selection<'a>(answer: &'a str, lists: &'a [Option<Tickets>; 2]) -> Option<&'a str> {
    if let Some(text) = answer.strip_prefix("input:") {
        return Some(text);
    }
    let (source, row) = answer.split_once(':')?;
    let list = lists.get(source.parse::<usize>().ok()?)?.as_ref()?;
    Some(&list.get(row.parse::<usize>().ok()?)?.1)
}

impl Ui {
    pub(super) async fn quick(&mut self) -> ResultOf<Option<Job>> {
        self.sequence += 1;
        let id = self.sequence;
        self.emit(json!({"type":"page","id":id,"title":"Vyřešit úkol","input":true}))
            .await?;
        let jira = assigned(true);
        let github = assigned(false);
        tokio::pin!(jira, github);
        let mut lists = [None, None];
        loop {
            let (index, items) = tokio::select! {
                items=&mut jira, if lists[0].is_none() => (0,items),
                items=&mut github, if lists[1].is_none() => (1,items),
                reply=self.reply(id)=>{
                    let answer=reply?;
                    if answer=="\u{1b}" {return Ok(None)}
                    let Some(text)=selection(&answer,&lists) else {continue};
                    match Job::quick(text,false) {
                        Ok(job)=>return Ok(Some(job)),
                        Err(e)=>{self.toast("warning",&e).await?;continue}
                    }
                }
            };
            let labels = items
                .as_ref()
                .map(|list| list.iter().map(|(label, _)| label).collect::<Vec<_>>());
            self.emit(json!({"type":"tasks","id":id,"source":if index==0{"jira"}else{"github"},"labels":labels})).await?;
            lists[index] = Some(items.unwrap_or_default());
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    #[test]
    fn only_assigned_open_tickets_are_requested_and_routed() {
        assert!(JIRA.contains(
            &"assignee = currentUser() AND statusCategory != Done ORDER BY updated DESC"
        ));
        assert!(
            GITHUB
                .windows(4)
                .any(|a| a == ["--assignee", "@me", "--state", "open"])
        );
        let j = json!({"key":"APP-52","self":"https://tracker.example.test/rest/api/3/issue/123","fields":{"summary":"Bug"}});
        assert_eq!(
            ticket(&j, true).unwrap().1,
            "https://tracker.example.test/browse/APP-52"
        );
        let g = json!({"number":42,"title":"Fix","url":"https://github.com/x/y/issues/42"});
        assert_eq!(ticket(&g, false).unwrap().0, "#42    Fix");
        assert!(ticket(&json!({}), false).is_none());
        let lists = [None, Some(vec![ticket(&g, false).unwrap()])];
        assert_eq!(selection("0:0", &lists), None);
        assert_eq!(
            selection("1:0", &lists),
            Some("https://github.com/x/y/issues/42")
        );
        assert_eq!(selection("input:1:0", &lists), Some("1:0"));
    }
}
