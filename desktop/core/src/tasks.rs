mod links;
use super::*;
use url::Url;

struct JiraProject {
    site: String,
    key: String,
}

impl JiraProject {
    fn parse(raw: &str) -> Option<Self> {
        let u = Url::parse(raw.trim()).ok()?;
        if u.scheme() != "https"
            || !u.has_host()
            || !u.username().is_empty()
            || u.password().is_some()
        {
            return None;
        }
        let parts: Vec<_> = u.path_segments()?.collect();
        let key = match parts.as_slice() {
            ["browse", issue, ..] => match issue.split_once('-') {
                Some((key, n)) if !n.is_empty() && n.bytes().all(|c| c.is_ascii_digit()) => key,
                _ => issue,
            },
            _ => parts.windows(2).find(|p| p[0] == "projects")?[1],
        }
        .to_ascii_uppercase();
        if !key.starts_with(|c: char| c.is_ascii_uppercase())
            || !key
                .bytes()
                .all(|c| c.is_ascii_uppercase() || c.is_ascii_digit() || c == b'_')
        {
            return None;
        }
        Some(Self {
            site: u.origin().ascii_serialization(),
            key,
        })
    }
    fn local() -> Option<Self> {
        let doc: Value = serde_json::from_str(&fs::read_to_string("composer.json").ok()?).ok()?;
        Self::parse(doc.pointer("/extra/ai-olympus/jira/project")?.as_str()?)
    }
    fn jql(&self) -> String {
        format!(
            "project = \"{}\" AND assignee = currentUser() AND statusCategory != Done ORDER BY updated DESC",
            self.key
        )
    }
    fn accepts(&self, item: &Value) -> bool {
        item["fields"]["project"]["key"] == self.key
            && item["key"]
                .as_str()
                .and_then(|k| k.split_once('-'))
                .is_some_and(|(key, n)| {
                    key == self.key && !n.is_empty() && n.bytes().all(|c| c.is_ascii_digit())
                })
            && item["self"]
                .as_str()
                .and_then(|s| Url::parse(s).ok())
                .is_some_and(|u| u.origin().ascii_serialization() == self.site)
    }
}

pub(super) fn local_jira_issue(raw: &str) -> bool {
    let Some(project) = JiraProject::local() else {
        return false;
    };
    raw.strip_prefix(&format!("{}/browse/{}-", project.site, project.key))
        .is_some_and(|n| !n.is_empty() && n.bytes().all(|c| c.is_ascii_digit()))
}
pub(super) async fn review_tickets() -> Option<Tickets> {
    let project = JiraProject::local()?;
    Some(
        jira_items(&project, "key,summary,project")
            .await?
            .iter()
            .filter_map(|item| ticket(item, Some(&project)))
            .collect(),
    )
}
pub fn jira_project_url(raw: &str) -> Option<String> {
    let project = JiraProject::parse(raw)?;
    Some(format!("{}/browse/{}", project.site, project.key))
}

fn ticket(item: &Value, project: Option<&JiraProject>) -> Option<(String, String)> {
    let (key, title, link) = if let Some(project) = project {
        if !project.accepts(item) {
            return None;
        }
        let key = item["key"].as_str()?;
        (
            key.to_owned(),
            item["fields"]["summary"].as_str()?,
            format!("{}/browse/{key}", project.site),
        )
    } else {
        (
            format!("#{}", item["number"].as_u64()?),
            item["title"].as_str()?,
            item["url"].as_str()?.to_owned(),
        )
    };
    (Job::quick(&link, false).ok()?.name == "resolve-issue").then(|| {
        (
            format!("{key}    {}", title.replace(['\n', '\r'], " ")),
            link,
        )
    })
}

async fn command(args: &[&str]) -> Option<Value> {
    let result = Process::new(args.to_vec())
        .timeout(12.seconds())
        .run()
        .await
        .ok()?;
    if !result.successful() {
        return None;
    }
    serde_json::from_str(&result.output()).ok()
}

async fn jira_items(project: &JiraProject, fields: &str) -> Option<Vec<Value>> {
    let items = command(&[
        "acli",
        "jira",
        "workitem",
        "search",
        "--jql",
        &project.jql(),
        "--fields",
        fields,
        "--limit",
        "100",
        "--json",
    ])
    .await?;
    serde_json::from_value(items).ok()
}

async fn assigned(project: Option<&JiraProject>) -> Option<(Tickets, Vec<Value>)> {
    let items = if let Some(project) = project {
        jira_items(
            project,
            "key,summary,project,labels,description,comment,issuelinks",
        )
        .await?
    } else {
        links::issues().await?
    };
    let (tickets, items): (Tickets, Vec<_>) = items
        .into_iter()
        .filter_map(|item| Some((ticket(&item, project)?, item)))
        .unzip();
    let mut details = if project.is_some() && !items.is_empty() {
        links::jira(&items).await
    } else {
        items.iter().map(links::github).collect()
    };
    links::complete_labels(&mut details).await;
    Some((tickets, details))
}

type Tickets = Vec<(String, String)>;
fn selection<'a>(
    answer: &'a str,
    lists: &'a [Option<Tickets>; 2],
) -> Option<(&'a str, Option<&'a str>)> {
    if let Some(text) = answer.strip_prefix("input:") {
        return Some((text, None));
    }
    let (source, row) = answer.split_once(':')?;
    let list = lists.get(source.parse::<usize>().ok()?)?.as_ref()?;
    let (label, url) = list.get(row.parse::<usize>().ok()?)?;
    Some((url, Some(label)))
}

pub(super) enum Action {
    Start(Job),
    Navigate(usize),
}

impl Ui {
    pub(super) async fn quick(&mut self) -> ResultOf<Action> {
        self.sequence += 1;
        let id = self.sequence;
        let project = JiraProject::local();
        self.emit(json!({"type":"page","id":id,"title":"Vyřešit úkol","input":true,"jiraProject":project.as_ref().map(|p|&p.key)}))
            .await?;
        let jira = async { assigned(Some(project.as_ref()?)).await };
        let github = assigned(None);
        tokio::pin!(jira, github);
        let mut lists = [None, None];
        loop {
            let (index, items) = tokio::select! {
                items=&mut jira, if lists[0].is_none() => (0,items),
                items=&mut github, if lists[1].is_none() => (1,items),
                reply=self.reply(id)=>{
                    let answer=reply?;
                    if answer=="\u{1b}" {return Ok(Action::Navigate(12))}
                    if let Ok(index)=answer.parse(){return Ok(Action::Navigate(index))}
                    let Some((text,label))=selection(&answer,&lists) else {continue};
                    match Job::quick(text,false) {
                        Ok(mut job)=>{job.label=label.map(str::to_owned);return Ok(Action::Start(job))},
                        Err(e)=>{self.toast("warning",&e).await?;continue}
                    }
                }
            };
            let (items, details) = items.unzip();
            let labels = items
                .as_ref()
                .map(|list| list.iter().map(|(label, _)| label).collect::<Vec<_>>());
            self.emit(json!({"type":"tasks","id":id,"source":if index==0{"jira"}else{"github"},"labels":labels,"details":details})).await?;
            lists[index] = Some(items.unwrap_or_default());
        }
    }
}

pub fn github_link(url: &str) -> bool {
    use std::sync::LazyLock;
    static LINK: LazyLock<regex::Regex> = LazyLock::new(|| {
        regex::Regex::new(
            r"^https://github\.com/[A-Za-z0-9-]+/[A-Za-z0-9_.-]+/(issues|pull)/[1-9][0-9]*$",
        )
        .unwrap()
    });
    LINK.is_match(url) && !url.contains("/../") && !url.contains("/./")
}

#[cfg(test)]
mod tests {
    use super::*;
    #[test]
    fn jira_requires_an_explicit_site_and_project() {
        for raw in [
            "",
            "APP",
            "https://tracker.example.test/",
            "https://tracker.example.test/browse/APP%22",
            "https://tracker.example.test/projects/A%20OR%20B",
        ] {
            assert!(jira_project_url(raw).is_none());
        }
        assert_eq!(
            jira_project_url("https://tracker.example.test/browse/APP-53?view=board").as_deref(),
            Some("https://tracker.example.test/browse/APP")
        );
    }
    #[test]
    fn only_assigned_open_tickets_are_requested_and_routed() {
        let project =
            JiraProject::parse("https://tracker.example.test/jira/software/projects/APP/boards/22")
                .unwrap();
        assert_eq!(
            project.jql(),
            r#"project = "APP" AND assignee = currentUser() AND statusCategory != Done ORDER BY updated DESC"#
        );
        let j = json!({"key":"APP-52","self":"https://tracker.example.test/rest/api/3/issue/123","fields":{"summary":"Bug","project":{"key":"APP"}}});
        assert!(project.accepts(&j));
        for (path, value) in [
            ("/key", "APPX-52"),
            ("/fields/project/key", "OTHER"),
            ("/self", "https://other.example.test/rest/api/3/issue/123"),
        ] {
            let mut other = j.clone();
            *other.pointer_mut(path).unwrap() = json!(value);
            assert!(ticket(&other, Some(&project)).is_none());
        }
        assert_eq!(
            ticket(&j, Some(&project)).unwrap().1,
            "https://tracker.example.test/browse/APP-52"
        );
        let g = json!({"number":42,"title":"Fix","url":"https://github.com/x/y/issues/42"});
        assert_eq!(ticket(&g, None).unwrap().0, "#42    Fix");
        assert!(ticket(&json!({}), None).is_none());
        let lists = [None, Some(vec![ticket(&g, None).unwrap()])];
        assert_eq!(selection("0:0", &lists), None);
        assert_eq!(
            selection("1:0", &lists),
            Some(("https://github.com/x/y/issues/42", Some("#42    Fix")))
        );
        assert_eq!(selection("input:1:0", &lists), Some(("1:0", None)));
    }
}
