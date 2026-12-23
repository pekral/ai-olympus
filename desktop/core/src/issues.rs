use super::*;

const QUERY: &str = "query($owner:String!,$name:String!,$after:String){repository(owner:$owner,name:$name){issues(first:5,after:$after,states:OPEN,orderBy:{field:CREATED_AT,direction:DESC}){totalCount nodes{number title url} pageInfo{hasNextPage endCursor}}}}";
const UNAVAILABLE: &str =
    "Issues se nepodařilo načíst. Ověřte přihlášení přes gh a GitHub repozitář projektu.";

struct Page {
    issues: Vec<(String, String)>,
    total: u64,
    next: Option<String>,
}

impl Page {
    fn parse(raw: &str) -> Option<Self> {
        let response: Value = serde_json::from_str(raw).ok()?;
        let data = response.pointer("/data/repository/issues")?;
        let mut issues = Vec::new();
        for issue in data["nodes"].as_array()? {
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
            issues,
            total: data["totalCount"].as_u64()?,
            next,
        })
    }

    async fn load(after: Option<&String>) -> Option<Self> {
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
        let query = format!("query={QUERY}");
        args.push(&query);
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

impl Ui {
    pub(super) async fn review(&mut self) -> ResultOf<Option<Job>> {
        let mut cursors = Vec::new();
        loop {
            self.emit(json!({"type":"busy","text":"Načítám GitHub issues…"}))
                .await?;
            let page = Page::load(cursors.last()).await;
            let mut labels = Vec::new();
            let detail = match &page {
                None => {
                    labels.push("Zkusit znovu");
                    UNAVAILABLE.to_owned()
                }
                Some(page) => {
                    labels.extend(page.issues.iter().map(|(label, _)| label.as_str()));
                    if page.next.is_some() {
                        labels.push("Další stránka  →");
                    }
                    if page.total == 0 {
                        "Žádné otevřené GitHub issues.".into()
                    } else {
                        format!(
                            "{} celkem  ·  Strana {} z {}",
                            page.total,
                            cursors.len() + 1,
                            page.total.div_ceil(5)
                        )
                    }
                }
            };
            if !cursors.is_empty() {
                labels.push("←  Předchozí stránka");
            }
            let Some(answer) = self
                .page(
                    "Kontrola PR",
                    &detail,
                    labels.iter().map(|s| s.to_string()).collect(),
                    false,
                )
                .await?
            else {
                return Ok(None);
            };
            if let Some(url) = answer.strip_prefix("url:") {
                match Job::quick(url, true) {
                    Ok(job) => return Ok(Some(job)),
                    Err(e) => self.toast("error", &e).await?,
                }
                continue;
            }
            let Some(i) = answer.parse::<usize>().ok().filter(|i| *i < labels.len()) else {
                continue;
            };
            if !cursors.is_empty() && i == labels.len() - 1 {
                cursors.pop();
            } else if let Some(page) = page {
                if let Some((label, url)) = page.issues.get(i) {
                    match Job::quick(url, true) {
                        Ok(mut job) => {
                            job.label = Some(label.clone());
                            return Ok(Some(job));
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
    fn page_uses_issue_urls_and_only_offers_real_next_pages() {
        let mut data = json!({"data":{"repository":{"issues":{"totalCount":6,"nodes":[{"number":42,"title":"Fix cart","url":"https://github.com/x/y/issues/42"}],"pageInfo":{"hasNextPage":true,"endCursor":"cursor"}}}}});
        let first = Page::parse(&data.to_string()).unwrap();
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
