use super::*;
use regex::Regex;
use std::collections::BTreeMap;

const ISSUES: &str = r#"
query($owner:String!, $name:String!, $login:String!) {
  repository(owner:$owner, name:$name) {
    issues(first:100, states:OPEN, filterBy:{assignee:$login}, orderBy:{field:CREATED_AT,direction:DESC}) {
      nodes {
        id number title url
        labels(first:100) { nodes { name } }
        closedByPullRequestsReferences(first:20, includeClosedPrs:true) { pageInfo { hasNextPage endCursor } nodes { ...pr } }
        timelineItems(first:25, itemTypes:[CROSS_REFERENCED_EVENT]) {
          pageInfo { hasNextPage endCursor }
          nodes { ... on CrossReferencedEvent { source { ...pr } } }
        }
      }
    }
  }
}
"#;
const PULL: &str =
    "fragment pr on PullRequest { title url state isDraft labels(first:100) { nodes { name } } }";

pub(super) async fn issues() -> Option<Vec<Value>> {
    let viewer = command(&["gh", "api", "user"]).await?;
    let login = viewer["login"].as_str()?;
    let mut result = command(&[
        "gh",
        "api",
        "graphql",
        "-F",
        "owner={owner}",
        "-F",
        "name={repo}",
        "-f",
        &format!("login={login}"),
        "-f",
        &format!("query={ISSUES} {PULL}"),
    ])
    .await?;
    let mut items: Vec<Value> =
        serde_json::from_value(result.pointer_mut("/data/repository/issues/nodes")?.take()).ok()?;
    for item in &mut items {
        for field in ["closedByPullRequestsReferences", "timelineItems"] {
            if item[field]["pageInfo"]["hasNextPage"] == true {
                more_pulls(item, field).await?;
            }
        }
    }
    Some(items)
}

async fn more_pulls(item: &mut Value, field: &str) -> Option<()> {
    let selection = if field == "timelineItems" {
        "timelineItems(first:100, after:$cursor, itemTypes:[CROSS_REFERENCED_EVENT]) { nodes { ... on CrossReferencedEvent { source { ...pr } } }"
    } else {
        "closedByPullRequestsReferences(first:100, after:$cursor, includeClosedPrs:true) { nodes { ...pr }"
    };
    let query = format!(
        "query=query($id:ID!, $cursor:String!) {{ node(id:$id) {{ ... on Issue {{ {selection} pageInfo {{ hasNextPage endCursor }} }} }} }} }} {PULL}"
    );
    let id = format!("id={}", item["id"].as_str()?);
    while item[field]["pageInfo"]["hasNextPage"] == true {
        let cursor = item[field]["pageInfo"]["endCursor"].as_str()?;
        let mut next = command(&[
            "gh",
            "api",
            "graphql",
            "-f",
            &id,
            "-f",
            &format!("cursor={cursor}"),
            "-f",
            &query,
        ])
        .await?;
        let page = &mut next["data"]["node"][field];
        if page["pageInfo"]["endCursor"] == cursor {
            return None;
        }
        item[field]["nodes"]
            .as_array_mut()?
            .append(page["nodes"].as_array_mut()?);
        item[field]["pageInfo"] = page["pageInfo"].take();
    }
    Some(())
}

// A GraphQL connection returns at most 100 labels. GitHub lists PR labels on the issue endpoint too.
pub(super) async fn complete_labels(rows: &mut [Value]) {
    for row in rows {
        all_labels(row).await;
        if let Some(pulls) = row["pulls"].as_array_mut() {
            for pr in pulls {
                all_labels(pr).await;
            }
        }
    }
}

async fn all_labels(row: &mut Value) {
    if row["labels"]
        .as_array()
        .is_none_or(|labels| labels.len() < 100)
    {
        return;
    }
    let Some(url) = row["url"].as_str().filter(|url| github_link(url)) else {
        return;
    };
    let mut path = url
        .trim_start_matches("https://github.com/")
        .rsplitn(3, '/');
    let number = path.next().unwrap();
    let repo = path.nth(1).unwrap();
    let endpoint = format!("repos/{repo}/issues/{number}/labels?per_page=100");
    if let Some(Value::Array(pages)) =
        command(&["gh", "api", "--paginate", "--slurp", &endpoint]).await
    {
        row["labels"] = json!(pages.iter().flat_map(names).collect::<Vec<_>>());
    }
}

fn names(labels: &Value) -> Vec<&str> {
    labels
        .get("nodes")
        .unwrap_or(labels)
        .as_array()
        .into_iter()
        .flatten()
        .filter_map(|l| l.as_str().or_else(|| l["name"].as_str()))
        .collect()
}

fn pull(url: &str, data: &Value) -> Value {
    json!({"url":url,"title":data["title"],"state":data["state"],"draft":data["isDraft"],"labels":names(&data["labels"])})
}

pub(super) fn github(item: &Value) -> Value {
    let mut pulls = BTreeMap::new();
    let direct = item["closedByPullRequestsReferences"]["nodes"]
        .as_array()
        .into_iter()
        .flatten();
    let mentions = item["timelineItems"]["nodes"]
        .as_array()
        .into_iter()
        .flatten()
        .map(|event| &event["source"]);
    for pr in direct.chain(mentions) {
        if let Some(url) = pr["url"].as_str() {
            pulls.insert(url, pull(url, pr));
        }
    }
    json!({"url":item["url"], "labels":names(&item["labels"]), "pulls":pulls.into_values().collect::<Vec<_>>()})
}

fn jira_links(item: &Value, recent: &[Value]) -> BTreeMap<String, Value> {
    let mut urls = BTreeMap::new();
    let fields = &item["fields"];
    let text = json!([
        fields["description"],
        fields["comment"],
        fields["issuelinks"]
    ])
    .to_string();
    static PATTERN: std::sync::LazyLock<Regex> = std::sync::LazyLock::new(|| {
        Regex::new(r"(?i)https://github\.com/[a-z0-9-]+/[a-z0-9_.-]+/pull/[1-9][0-9]*\b").unwrap()
    });
    for found in PATTERN.find_iter(&text) {
        let url = found.as_str().to_ascii_lowercase();
        if github_link(&url) {
            urls.insert(url.clone(), pull(&url, &Value::Null));
        }
    }
    let key = item["key"].as_str().unwrap();
    let exact = Regex::new(&format!(r"(?i)\b{}\b", regex::escape(key))).unwrap();
    for pr in recent {
        let Some(url) = pr["url"].as_str() else {
            continue;
        };
        let normalized = url.to_ascii_lowercase();
        if urls.contains_key(&normalized)
            || ["title", "headRefName", "body"]
                .iter()
                .any(|field| pr[*field].as_str().is_some_and(|s| exact.is_match(s)))
        {
            urls.insert(normalized, pull(url, pr));
        }
    }
    urls
}

pub(super) async fn jira(items: &[Value]) -> Vec<Value> {
    let recent = command(&[
        "gh",
        "pr",
        "list",
        "--state",
        "all",
        "--limit",
        "100",
        "--json",
        "url,title,headRefName,body,state,isDraft,labels",
    ])
    .await
    .unwrap_or_default();
    let mut rows = items.iter().map(|item| {
        let links = jira_links(item, recent.as_array().map(Vec::as_slice).unwrap_or_default());
        json!({"labels":names(&item["fields"]["labels"]),"pulls":links.into_values().collect::<Vec<_>>()})
    }).collect::<Vec<_>>();
    // Preserve every direct link even when GitHub is slow or the PR is private.
    let _ = tokio::time::timeout(std::time::Duration::from_secs(12), enrich_links(&mut rows)).await;
    rows
}

async fn enrich_links(rows: &mut [Value]) {
    let mut cache = BTreeMap::new();
    for row in rows {
        for pr in row["pulls"].as_array_mut().into_iter().flatten() {
            if !pr["title"].is_null() {
                continue;
            }
            let Some(url) = pr["url"].as_str() else {
                continue;
            };
            let data = match cache.entry(url.to_owned()) {
                std::collections::btree_map::Entry::Occupied(entry) => entry.into_mut(),
                std::collections::btree_map::Entry::Vacant(entry) => entry.insert(
                    command(&[
                        "gh",
                        "pr",
                        "view",
                        url,
                        "--json",
                        "title,state,isDraft,labels",
                    ])
                    .await
                    .unwrap_or_default(),
                ),
            };
            *pr = pull(url, data);
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn direct_and_referenced_pulls_share_one_row_per_url() {
        let closed = json!({"url":"https://github.com/x/y/pull/42","title":"Patch","state":"CLOSED","labels":{"nodes":[{"name":"fix"},{"name":"api"}]}});
        let merged = json!({"url":"https://github.com/x/y/pull/43","state":"MERGED"});
        let row = github(&json!({
            "closedByPullRequestsReferences":{"nodes":[closed]},
            "timelineItems":{"nodes":[{"source":{}},{"source":closed},{"source":merged}]}
        }));
        assert_eq!(row["pulls"].as_array().unwrap().len(), 2);
        assert_eq!(row["pulls"][0]["labels"], json!(["fix", "api"]));
        assert_eq!(row["pulls"][0]["state"], "CLOSED");
        assert_eq!(row["pulls"][1]["state"], "MERGED");
    }

    #[test]
    fn jira_links_use_the_exact_key_and_canonical_github_urls() {
        let item = json!({"key":"APP-52","fields":{
            "description":{"attrs":{"url":"https://github.com/Org/Repo/pull/7/files"}},
            "comment":{"comments":[{"body":"https://github.com/org/repo/pull/7#issuecomment-99 https://github.com/org/repo/pull/8"}]}
        }});
        let recent = [
            json!({"url":"https://github.com/org/repo/pull/7","title":"Patch","state":"CLOSED","labels":[{"name":"bug"}]}),
            json!({"url":"https://github.com/org/repo/pull/9","headRefName":"feat/APP-52-fix"}),
            json!({"url":"https://github.com/org/repo/pull/10","title":"APP-520"}),
        ];
        let rows = jira_links(&item, &recent);
        assert_eq!(rows.len(), 3);
        assert_eq!(
            rows["https://github.com/org/repo/pull/7"]["labels"],
            json!(["bug"])
        );
        assert!(rows.contains_key("https://github.com/org/repo/pull/8"));
        assert!(rows.contains_key("https://github.com/org/repo/pull/9"));
    }

    #[test]
    fn only_direct_github_destinations_are_clickable() {
        assert!(github_link("https://github.com/Org/Repo/issues/1"));
        assert!(github_link("https://github.com/org/repo/pull/2"));
        for bad in [
            "file:///tmp/x",
            "https://github.com.evil.test/x/y/pull/1",
            "https://github.com/x/../pull/1",
            "https://github.com/x/y/pull/1?next=evil",
        ] {
            assert!(!github_link(bad));
        }
    }
}
