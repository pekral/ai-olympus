mod issues;
mod project;
mod provider;

use async_channel::{Receiver, Sender};
use laravel::{Application, config::Env, process::Process, time::ToSpan};
use project::{Entry, Job, Profile};
use serde_json::{Value, json};
use std::{env, fs, path::PathBuf};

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
                }
                .dashboard()
                .await
            })
            .await
        })
    }
}

struct Ui {
    backend: Backend,
    sequence: u64,
}

impl Ui {
    async fn toast(&self, kind: &str, text: &str) -> ResultOf<()> {
        self.emit(json!({"type":"toast","kind":kind,"text":text}))
            .await
    }
    async fn emit(&self, v: Value) -> ResultOf<()> {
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
    async fn dashboard(&mut self) -> ResultOf<()> {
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
            let branch = fs::read_to_string(".git/HEAD").unwrap_or_default();
            let project = path.file_name().unwrap_or_default().to_string_lossy();
            let branch = branch.trim().trim_start_matches("ref: refs/heads/");
            let title = if branch.is_empty() {
                project.into_owned()
            } else {
                format!("{project}   ·   {branch}")
            };
            if !note.is_empty() {
                self.toast(
                    "error",
                    "Úkol se nepodařilo spustit. Podrobnosti najdete pod názvem projektu.",
                )
                .await?;
            }
            let detail = format!(
                "{}   {}\n{}",
                profile.label(),
                self.backend.browser.as_deref().unwrap_or(""),
                note
            );
            self.emit(json!({"type":"project","profile":profile.label(),"settings":project::settings(&fs::read_to_string("composer.json").unwrap_or_default())})).await?;
            let choice = self
                .menu(
                    &title,
                    detail.trim(),
                    &[
                        "Vyřešit úkol",
                        "Zkontrolovat pull request",
                        "Všechny dovednosti, agenti a workflow",
                        "Dovednosti",
                        "Agenti",
                        "Workflow",
                        "Provider, model a úsilí",
                        "Nastavení projektu",
                        "Statistiky",
                        "Graf znalostí",
                        "Paměť revizí",
                        "Spojení s GitHub a Jira",
                        "Ukončit",
                    ],
                )
                .await?;
            note.clear();
            let job = match choice {
                None | Some(12) => {
                    if self
                        .menu("Ukončit Cockpit?", "", &["Zůstat", "Ukončit"])
                        .await?
                        == Some(1)
                    {
                        return Ok(());
                    }
                    continue;
                }
                Some(0) => self.quick(false).await?,
                Some(1) => self.review().await?,
                Some(n @ 2..=5) => self.explore(&entries, n).await?,
                Some(6) => {
                    if let Some(next) = self.choose(true).await? {
                        profile = next
                    }
                    continue;
                }
                Some(n) => {
                    self.workspace(n).await?;
                    continue;
                }
            };
            let Some(job) = job else { continue };
            match job.prepare(&profile) {
                Err(e) => note = e,
                Ok(plan) => {
                    let detail = format!("{}\n{}\n\n{}", profile.label(), plan.notice, plan.prompt);
                    if self
                        .menu("Spustit v tomto projektu?", &detail, &["Zrušit", "Spustit"])
                        .await?
                        == Some(1)
                    {
                        let cancel = self.backend.cancel.clone();
                        while cancel.try_recv().is_ok() {}
                        let outcome = tokio::select! {
                            result = self.chat(&profile, plan) => result,
                            _ = cancel.recv() => Ok(()),
                        };
                        if let Err(e) = outcome {
                            if e == "closed" {
                                return Err(e);
                            }
                            note = e;
                        }
                    }
                }
            }
        }
    }
    async fn quick(&mut self, review: bool) -> ResultOf<Option<Job>> {
        let mut error = String::new();
        loop {
            let Some(text) = self
                .page(
                    if review {
                        "URL pull requestu nebo issue na GitHubu"
                    } else {
                        "Zadání nebo odkaz na úkol"
                    },
                    &error,
                    vec![],
                    true,
                )
                .await?
            else {
                return Ok(None);
            };
            match Job::quick(&text, review) {
                Ok(job) => return Ok(Some(job)),
                Err(e) => error = e,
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
                .map(|e| format!("{}   ·   {}", e.name, e.group))
                .collect();
            let Some(index) = self
                .page(group, "", labels, false)
                .await?
                .and_then(|v| v.parse::<usize>().ok())
            else {
                return Ok(None);
            };
            let Some(e) = list.get(index) else { continue };
            let detail = format!("{}\n\n{}\n{}", e.description, e.usage(), e.hint);
            if let Some(text) = self.page(&e.name, &detail, vec![], true).await? {
                if e.group == "Agenti" && text.is_empty() {
                    continue;
                }
                return Ok(Some(Job {
                    group: e.group,
                    name: e.name.clone(),
                    text,
                    quick: false,
                }));
            }
        }
    }
    async fn choose(&mut self, settings: bool) -> ResultOf<Option<Profile>> {
        loop {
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
            self.emit(json!({"type":"busy","text":"Načítám modely…"}))
                .await?;
            let models = project::models(claude).await;
            let mut p = Profile {
                claude,
                model: None,
                effort: None,
            };
            if models.is_empty() {
                self.toast(
                    "warning",
                    "Modely se nepodařilo načíst. Použije se výchozí model CLI.",
                )
                .await?;
                return Ok(Some(p));
            }
            let mut names = vec!["Výchozí model CLI"];
            names.extend(models.iter().map(|(name, _)| name.as_str()));
            let Some(i) = self.menu("Model", "", &names).await? else {
                continue;
            };
            if i > 0 {
                let (model, levels) = &models[i - 1];
                p.model = Some(model.clone());
                if !levels.is_empty() {
                    let mut values = vec!["Výchozí úsilí"];
                    values.extend(levels.iter().map(String::as_str));
                    let Some(j) = self.menu("Úsilí", model, &values).await? else {
                        continue;
                    };
                    if j > 0 {
                        p.effort = Some(values[j].into())
                    }
                }
            }
            if let Err(e) = p.save() {
                self.toast("error", "Výběr se nepodařilo uložit.").await?;
                self.menu("Volbu nelze uložit", &e, &["Pokračovat"]).await?;
            } else {
                self.toast("success", "Nastavení AI bylo uloženo.").await?;
            }
            return Ok(Some(p));
        }
    }
    async fn workspace(&mut self, n: usize) -> ResultOf<()> {
        let title = [
            "Nastavení projektu",
            "Statistiky",
            "Graf znalostí",
            "Paměť revizí",
            "Spojení",
        ][n - 7];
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
            7 => project::settings(&fs::read_to_string("composer.json").unwrap_or_default()),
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
