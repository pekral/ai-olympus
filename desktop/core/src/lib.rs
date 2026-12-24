mod issues;
pub mod mcp;
mod project;
mod provider;
mod queue;
mod redaction;
mod tasks;
pub use tasks::{github_link, jira_project_url};

use async_channel::{Receiver, Sender};
use laravel::{Application, config::Env, process::Process, time::ToSpan};
use project::{Entry, Job, Profile};
use serde_json::{Value, json};
use std::{env, fs, path::PathBuf};

#[derive(Clone)]
pub struct Backend {
    pub root: PathBuf,
    pub php: String,
    pub browser: Option<String>,
    pub events: Sender<Value>,
    pub cancel: Receiver<()>,
    pub answers: Receiver<(u64, String)>,
}

pub fn origin(value: &str) -> Result<String, String> {
    let url = url::Url::parse(value).map_err(|e| e.to_string())?;
    if matches!(url.scheme(), "http" | "https")
        && matches!(url.host_str(), Some("localhost" | "127.0.0.1" | "[::1]"))
        && url.path() == "/"
        && url.username().is_empty()
        && url.password().is_none()
        && url.query().is_none()
        && url.fragment().is_none()
    {
        Ok(url.origin().ascii_serialization())
    } else {
        Err("Použijte místní adresu, například --browser=http://localhost:8000".into())
    }
}

type ResultOf<T> = Result<T, String>;

impl Backend {
    pub fn run(self) -> ResultOf<()> {
        let runtime = tokio::runtime::Builder::new_current_thread()
            .enable_all()
            .build()
            .map_err(|e| e.to_string())?;
        runtime.block_on(async {
            let path = env::current_dir().map_err(|e| e.to_string())?;
            let app = Application::configure()
                .replace_env(Env::default())
                .with_config(move |config, _| config.app.base_path = path)
                .try_create()
                .map_err(|e| e.to_string())?;
            app.boot().await.map_err(|e| e.to_string())?;
            app.scope(async || {
                Ui {
                    backend: self,
                    sequence: 0,
                    slot: None,
                    session: None,
                    filter: Default::default(),
                }
                .run_workspace()
                .await
            })
            .await
        })
    }
}

struct Ui {
    backend: Backend,
    sequence: u64,
    slot: Option<usize>,
    session: Option<String>,
    filter: redaction::Redaction,
}

impl Ui {
    async fn toast(&self, kind: &str, text: &str) -> ResultOf<()> {
        self.emit(json!({"type":"toast","kind":kind,"text":text}))
            .await
    }
    async fn emit(&self, mut v: Value) -> ResultOf<()> {
        self.filter.event(&mut v);
        if let Some(slot) = self.slot {
            v["slot"] = json!(slot)
        }
        self.backend
            .events
            .send(v)
            .await
            .map_err(|_| "closed".into())
    }
    async fn reply(&self, id: u64) -> ResultOf<String> {
        loop {
            let (n, s) = self
                .backend
                .answers
                .recv()
                .await
                .map_err(|_| "closed".to_owned())?;
            if n == id {
                return Ok(s);
            }
        }
    }
    async fn page(
        &mut self,
        title: &str,
        detail: &str,
        options: Vec<String>,
        input: bool,
    ) -> ResultOf<Option<String>> {
        self.sequence += 1;
        self.emit(json!({"type":"page","id":self.sequence,"title":title,"detail":detail,"options":options,"input":input})).await?;
        let text = self.reply(self.sequence).await?;
        Ok((text != "\u{1b}").then_some(text))
    }
    async fn menu(
        &mut self,
        title: &str,
        detail: &str,
        options: &[&str],
    ) -> ResultOf<Option<usize>> {
        let answer = self
            .page(
                title,
                detail,
                options.iter().map(|s| s.to_string()).collect(),
                false,
            )
            .await?;
        Ok(answer
            .and_then(|v| v.parse().ok())
            .filter(|i: &usize| *i < options.len()))
    }
    async fn run_workspace(&mut self) -> ResultOf<()> {
        let path = env::current_dir().map_err(|e| e.to_string())?;
        self.emit(json!({"type":"directory","text":path})).await?;
        let mut profile = match Profile::load() {
            Some(p) => p,
            None => match self.choose(false).await? {
                Some(p) => p,
                None => return Ok(()),
            },
        };
        let entries = project::catalog(&self.backend.root);
        let mut note = String::new();
        loop {
            if !note.is_empty() {
                self.toast("error", &note).await?;
                note.clear();
            }
            self.emit(json!({"type":"project","profile":profile.label()}))
                .await?;
            use tasks::Action::*;
            let jobs = match self.quick().await? {
                Start(job) => vec![job],
                Navigate(12) => {
                    if self
                        .menu("Ukončit Cockpit?", "", &["Zůstat", "Ukončit"])
                        .await?
                        == Some(1)
                    {
                        return Ok(());
                    }
                    continue;
                }
                Navigate(1) => self.review().await?,
                Navigate(n @ 2..=5) => self.explore(&entries, n).await?.into_iter().collect(),
                Navigate(6) => {
                    if let Some(next) = self.choose(true).await? {
                        profile = next
                    }
                    continue;
                }
                Navigate(n @ 8..=11) => {
                    self.workspace(n).await?;
                    continue;
                }
                Navigate(_) => continue,
            };
            if jobs.is_empty() {
                continue;
            }
            let labels = jobs
                .iter()
                .map(|j| j.label.clone().unwrap_or_else(|| j.text.clone()))
                .collect::<Vec<_>>();
            let label = jobs[0].label.clone();
            let workflow = jobs[0].name.clone();
            let plans = match jobs
                .into_iter()
                .map(|j| j.prepare(&profile))
                .collect::<ResultOf<Vec<_>>>()
            {
                Ok(plans) => plans,
                Err(e) => {
                    note = e;
                    continue;
                }
            };
            let servers = match mcp::load() {
                Ok(v) => v,
                Err(e) => {
                    note = e.into();
                    continue;
                }
            };
            let plan = &plans[0];
            let profile = profile.for_agent(plan.agent.as_deref());
            let branch = Process::new(vec!["git", "branch", "--show-current"])
                .timeout(3.seconds())
                .run()
                .await
                .ok()
                .filter(|r| r.successful())
                .map(|r| r.output().trim().to_owned())
                .filter(|s| !s.is_empty());
            self.sequence += 1;
            self.emit(json!({
                        "type":"page","id":self.sequence,"title":"Spustit v tomto projektu?",
                        "mcp":servers.iter().filter(|s|s.enabled).map(|s|s.name.as_str()).collect::<Vec<_>>().join(", "),"workflow":workflow,"label":label,"branch":branch,"lead":plan.lead,
                        "provider":if profile.claude{"Claude Code"}else{"Codex"},"model":profile.model,"effort":profile.effort,
                        "notice":plan.notice,"detail":plans.iter().map(|p|p.prompt.as_str()).collect::<Vec<_>>().join("\n\n"),"queue":plans.iter().map(|p|&p.text).collect::<Vec<_>>(),"text":plan.text,"worktrees":plan.worktrees,
                        "options":["Zrušit","Spustit"]
                    })).await?;
            if self.reply(self.sequence).await? == "1" {
                let cancel = self.backend.cancel.clone();
                while cancel.try_recv().is_ok() {}
                self.filter = redaction::Redaction::new(&servers);
                let outcome = tokio::select! {
                    result=async {
                        if plans[0].review {self.run_queue(profile,plans,servers,labels).await}
                        else{self.chat(&profile,&plans[0],&servers,None).await}
                    }=>result,
                    _=cancel.recv()=>Ok(()),
                };
                if let Err(e) = outcome {
                    if e == "closed" {
                        return Err(e);
                    }
                    note = e;
                    self.filter.mask(&mut note);
                }
                self.filter = Default::default();
            }
        }
    }
    async fn explore(&mut self, entries: &[Entry], category: usize) -> ResultOf<Option<Job>> {
        let group = ["Vše", "Dovednosti", "Agenti", "Workflow"][category - 2];
        let list: Vec<_> = entries
            .iter()
            .filter(|e| category == 2 || e.group == group)
            .collect();
        loop {
            let labels = list
                .iter()
                .map(|e| format!("{}\t{}\t{}", e.name, e.group, e.description))
                .collect();
            let Some(index) = self
                .page(group, "", labels, false)
                .await?
                .and_then(|v| v.parse::<usize>().ok())
            else {
                return Ok(None);
            };
            let Some(e) = list.get(index) else { continue };
            let detail = format!(
                "{}\n\n`{}` {}\n\n---\n\n{}",
                e.description,
                e.usage(),
                e.hint,
                e.body
            );
            if let Some(text) = self.page(&e.name, &detail, vec![], true).await? {
                if e.group == "Agenti" && text.is_empty() {
                    continue;
                }
                return Ok(Some(Job {
                    label: None,
                    group: e.group,
                    name: e.name.clone(),
                    text,
                    quick: false,
                }));
            }
        }
    }
    async fn choose(&mut self, settings: bool) -> ResultOf<Option<Profile>> {
        let mut labels = vec!["Claude Code", "Codex"];
        if settings {
            labels.push("Zapomenout výběr")
        }
        let Some(index) = self.menu("Výběr AI providera", "", &labels).await? else {
            return Ok(None);
        };
        if index == 2 {
            if let Err(e) = Profile::clear() {
                self.menu("Nastavení", &e, &["Zpět"]).await?;
            } else {
                self.toast("info", "Uložený výběr byl smazán.").await?;
            }
            return Ok(None);
        }
        let claude = index == 0;
        let p = Profile {
            claude,
            model: None,
            effort: None,
        };
        if let Err(e) = p.save() {
            self.toast("error", "Výběr se nepodařilo uložit.").await?;
            self.menu("Volbu nelze uložit", &e, &["Pokračovat"]).await?;
        } else {
            self.toast("success", "Nastavení AI bylo uloženo.").await?;
        }
        Ok(Some(p))
    }
    async fn workspace(&mut self, n: usize) -> ResultOf<()> {
        let title = ["Statistiky", "Graf znalostí", "Paměť revizí", "Spojení"][n - 8];
        let mut args = vec![
            self.backend.php.clone(),
            self.backend
                .root
                .join("bin/ai-olympus")
                .to_string_lossy()
                .into_owned(),
        ];
        if n == 9 {
            let Some(term) = self
                .page(title, "Soubor, třída nebo symbol", vec![], true)
                .await?
            else {
                return Ok(());
            };
            args.extend(["graph".into(), "query".into(), term]);
        } else if n == 10 {
            args.extend(["memory".into(), "stats".into()]);
        } else {
            args.push("stats".into())
        }
        self.emit(json!({"type":"busy","text":"Načítám…"})).await?;
        let output = match n {
            11 => project::connections().await,
            _ => match Process::new(args).timeout(15.seconds()).run().await {
                Ok(result) => {
                    if result.successful() {
                        project::summary(&result.output())
                    } else {
                        format!("{}{}", result.output(), result.error_output())
                    }
                }
                Err(e) => e.to_string(),
            },
        };
        self.menu(title, &output, &["Zpět"]).await?;
        Ok(())
    }
}

pub fn valid_review_link(text: &str) -> bool {
    Job::quick(text, true).is_ok()
}
pub fn valid_docs(value: &str) -> bool {
    url::Url::parse(value).is_ok_and(|u| {
        matches!(u.scheme(), "https" | "http")
            && u.has_host()
            && u.username().is_empty()
            && u.password().is_none()
    })
}
pub fn valid_task(text: &str) -> bool {
    Job::quick(text, false).is_ok()
}
