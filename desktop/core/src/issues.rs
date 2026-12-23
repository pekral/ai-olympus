use super::*;

const QUERY: &str = "query($owner:String!,$name:String!,$after:String){repository(owner:$owner,name:$name){nameWithOwner issues(first:5,after:$after,states:OPEN,orderBy:{field:CREATED_AT,direction:DESC}){totalCount nodes{number title url} pageInfo{hasNextPage endCursor}}}}";
const SEARCH: &str = "query($owner:String!,$name:String!,$term:String!,$after:String){repository(owner:$owner,name:$name){nameWithOwner} search(type:ISSUE,query:$term,first:5,after:$after){totalCount:issueCount nodes{... on Issue{number title url state repository{nameWithOwner}}} pageInfo{hasNextPage endCursor}}}";
fn search_term(text: &str) -> String {
    let words = text
        .split_whitespace()
        .map(|word| format!("\"{}\"", word.replace(['"', '\\', '{', '}'], " ")))
        .collect::<Vec<_>>()
        .join(" ");
    format!("term=repo:{{owner}}/{{repo}} is:open is:issue in:title,body,comments {words}")
}
const UNAVAILABLE: &str =
    "Issues se nepodařilo načíst. Ověřte přihlášení přes gh a GitHub repozitář projektu.";

struct Page {
    repository: String,
    issues: Vec<(String, String)>,
    total: u64,
    next: Option<String>,
}

impl Page {
    fn parse(raw: &str) -> Option<Self> {
        let response: Value = serde_json::from_str(raw).ok()?;
        let repo = response
            .pointer("/data/repository/nameWithOwner")
            .and_then(Value::as_str)
            .unwrap_or_default();
        let search = response.pointer("/data/search");
        let data = search
            .or_else(|| response.pointer("/data/repository/issues"))
            .or_else(|| response.pointer("/data/repository/pullRequests"))?;
        let mut issues = Vec::new();
        for issue in data["nodes"].as_array()? {
            if search.is_some()
                && (repo.is_empty()
                    || issue["repository"]["nameWithOwner"] != repo
                    || issue["state"] != "OPEN")
            {
                return None;
            }
            let number = issue["number"].as_u64()?;
            let title = issue["title"].as_str()?.replace(['\n', '\r'], " ");
            let url = issue["url"].as_str()?;
            issues.push((format!("#{number}    {title}"), url.to_owned()));
        }
        let info = &data["pageInfo"];
        let next = if info["hasNextPage"].as_bool()? {
            Some(info["endCursor"].as_str()?.into())
        } else {
            None
        };
        Some(Self {
            repository: repo.into(),
            issues,
            total: data["totalCount"].as_u64()?,
            next,
        })
    }

    async fn load(after: Option<&String>, text: &str, source: &str) -> Option<Self> {
        if source == "jira" {
            let mut issues = tasks::review_tickets().await?;
            issues.retain(|(title, _)| title.to_lowercase().contains(&text.to_lowercase()));
            let total = issues.len() as u64;
            let start = after
                .and_then(|s| s.parse::<usize>().ok())
                .unwrap_or_default();
            return Some(Self {
                repository: "Jira".into(),
                issues: issues.into_iter().skip(start).take(5).collect(),
                total,
                next: ((start + 5) < total as usize).then(|| (start + 5).to_string()),
            });
        }
        let mut args = vec![
            "gh",
            "api",
            "graphql",
            "-F",
            "owner={owner}",
            "-F",
            "name={repo}",
            "-f",
        ];
        let query = format!("query={}", if text.is_empty() { QUERY } else { SEARCH });
        let query = if source == "pr" {
            query
                .replace(" issues(", " pullRequests(")
                .replace("on Issue{", "on PullRequest{")
        } else {
            query
        };
        args.push(&query);
        let term;
        if !text.is_empty() {
            term = if source == "pr" {
                search_term(text).replacen("is:issue", "is:pr", 1)
            } else {
                search_term(text)
            };
            args.extend(["-F", &term]);
        }
        let cursor;
        if let Some(after) = after {
            cursor = format!("after={after}");
            args.extend(["-f", &cursor]);
        }
        let response = Process::new(args).timeout(10.seconds()).run().await.ok()?;
        if !response.successful() {
            return None;
        }
        Self::parse(&response.output())
    }
}

fn review_choices(page: Option<&Page>, number: usize, id: u64) -> Value {
    let mut labels = Vec::new();
    let mut data = json!({"type":"issues","title":"Kontrola PR","id":id,"detail":UNAVAILABLE});
    if let Some(p) = page {
        labels.extend(p.issues.iter().map(|(label, _)| label.clone()));
        data["links"] = json!(p.issues.iter().map(|(_, url)| url).collect::<Vec<_>>());
        data["repository"] = json!(p.repository);
        data["total"] = json!(p.total);
        let detail = if p.total == 0 {
            "Žádné otevřené GitHub issues.".to_string()
        } else {
            format!("{number} z {}", p.total.div_ceil(5))
        };
        data["detail"] = json!(detail);
        if p.next.is_some() {
            data["next"] = json!(labels.len());
            labels.push("Další stránka  →".into());
        }
    } else {
        labels.push("Zkusit znovu".into());
    }
    if number > 1 {
        data["previous"] = json!(labels.len());
        labels.push("←  Předchozí stránka".into());
    }
    data["options"] = json!(labels);
    data
}

impl Ui {
    pub(super) async fn review(&mut self) -> ResultOf<Vec<Job>> {
        let mut source = String::from("issues");
        let mut cursors = Vec::new();
        let mut search = String::new();
        loop {
            self.sequence += 1;
            let id = self.sequence;
            self.emit(json!({"type":"page","id":id,"title":"Kontrola PR","search":search,"source":source,"detail":"Načítám…","options":[]})).await?;
            let mut page = None;
            let mut count = 0;
            let answer = tokio::select! {
                reply=self.reply(id)=>reply?,
                loaded=Page::load(cursors.last(),&search,&source)=>{
                    page=loaded;
                    let mut data=review_choices(page.as_ref(),cursors.len()+1,id);
                    data["source"]=json!(source);
                    if source=="jira" && page.is_none(){data["detail"]=json!("Zkontrolujte nastavený projekt Jira a přihlášení v acli.");}
                    if data["total"]==0{data["detail"]=json!("Žádné otevřené položky.");}
                    data["search"]=json!(search);
                    if !search.is_empty() && data["total"]==0{data["detail"]=json!("Žádné výsledky hledání.");}
                    count=data["options"].as_array().unwrap().len();
                    self.emit(data).await?;
                    self.reply(id).await?
                }
            };
            if answer == "\u{1b}" {
                return Ok(vec![]);
            }
            if let Some(tab) = answer
                .strip_prefix("source:")
                .filter(|s| matches!(*s, "issues" | "pr" | "jira"))
            {
                source = tab.into();
                cursors.clear();
                search.clear();
                continue;
            }
            if let Some(raw) = answer.strip_prefix("queue:") {
                let entries: Vec<(String, String)> =
                    serde_json::from_str(raw).map_err(|_| "Neplatná fronta")?;
                let jobs = entries
                    .into_iter()
                    .map(|(label, url)| {
                        let mut job = Job::quick(&url, true)?;
                        job.label = Some(label);
                        Ok(job)
                    })
                    .collect::<ResultOf<Vec<_>>>();
                match jobs {
                    Ok(jobs) => return Ok(jobs),
                    Err(e) => self.toast("error", &e).await?,
                }
                continue;
            }
            if let Some(query) = answer.strip_prefix("search:") {
                search = query.trim().to_owned();
                cursors.clear();
                continue;
            }
            if let Some(url) = answer.strip_prefix("url:") {
                match Job::quick(url, true) {
                    Ok(job) => return Ok(vec![job]),
                    Err(e) => self.toast("error", &e).await?,
                }
                continue;
            }
            let Some(i) = answer.parse::<usize>().ok().filter(|i| *i < count) else {
                continue;
            };
            if !cursors.is_empty() && i + 1 == count {
                cursors.pop();
            } else if let Some(page) = page {
                if let Some((label, url)) = page.issues.get(i) {
                    match Job::quick(url, true) {
                        Ok(mut job) => {
                            job.label = Some(label.clone());
                            return Ok(vec![job]);
                        }
                        Err(e) => self.toast("error", &e).await?,
                    }
                } else if let Some(next) = page.next {
                    cursors.push(next);
                }
            }
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    #[test]
    fn search_scopes_text_and_checks_results() {
        assert_eq!(
            search_term("košík repo:other"),
            r#"term=repo:{owner}/{repo} is:open is:issue in:title,body,comments "košík" "repo:other""#
        );
        let mut response = json!({"data":{"repository":{"nameWithOwner":"x/y"},"search":{"totalCount":1,"nodes":[{"number":12,"title":"Fix","state":"OPEN","repository":{"nameWithOwner":"x/y"},"url":"https://github.com/x/y/issues/12"}],"pageInfo":{"hasNextPage":false}}}});
        assert_eq!(Page::parse(&response.to_string()).unwrap().issues.len(), 1);
        response["data"]["search"]["nodes"][0]["state"] = json!("CLOSED");
        assert!(Page::parse(&response.to_string()).is_none());
        response["data"]["search"]["nodes"][0]["state"] = json!("OPEN");
        response["data"]["search"]["nodes"][0]["repository"]["nameWithOwner"] = json!("x/z");
        assert!(Page::parse(&response.to_string()).is_none());
    }
    #[test]
    fn page_uses_issue_urls_and_only_offers_real_next_pages() {
        let mut data = json!({"data":{"repository":{"issues":{"totalCount":6,"nodes":[{"number":42,"title":"Fix cart","url":"https://github.com/x/y/issues/42"}],"pageInfo":{"hasNextPage":true,"endCursor":"cursor"}}}}});
        let first = Page::parse(&data.to_string()).unwrap();
        let page = review_choices(Some(&first), 1, 7);
        assert_eq!(page["next"], 1);
        assert!(page["previous"].is_null());
        let failed = review_choices(None, 2, 8);
        assert_eq!(failed["options"][0], "Zkusit znovu");
        assert_eq!(failed["previous"], 1);
        assert_eq!(first.next.as_deref(), Some("cursor"));
        assert_eq!(first.issues[0].0, "#42    Fix cart");
        let job = Job::quick(&first.issues[0].1, true).unwrap();
        assert_eq!(job.name, "report-code-review");
        assert_eq!(job.text, "https://github.com/x/y/issues/42");
        data["data"]["repository"]["issues"]["pageInfo"]["hasNextPage"] = json!(false);
        assert!(Page::parse(&data.to_string()).unwrap().next.is_none());
        assert!(Page::parse("{}").is_none());
    }
}
