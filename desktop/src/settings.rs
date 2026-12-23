use super::*;
use jsonc_parser::cst::{CstInputValue, CstRootNode};
use std::{fs, io::Write, path::Path};

pub enum Control {
    Switch(bool),
    Count(u64, u64, u64),
    Options(&'static [(&'static str, &'static str)]),
    Text(&'static str),
}
use Control::*;

pub struct Field(
    pub &'static str,
    pub &'static str,
    pub &'static str,
    pub Control,
);
pub const FIELDS: &[Field] = &[
    Field(
        "helper-agents",
        "Pomocní agenti",
        "Rozdělí práci mezi více agentů a umožní nezávislou kontrolu.",
        Switch(true),
    ),
    Field(
        "interactive-testing",
        "Testování v prohlížeči",
        "Agent může vyzkoušet chování aplikace jako uživatel.",
        Switch(true),
    ),
    Field(
        "parallel.max-units",
        "Souběžné úkoly",
        "Nižší počet šetří paměť. Bez vlastní volby běží podle typu práce dva až tři úkoly.",
        Count(1, 3, 2),
    ),
    Field(
        "lock.cpu-slots",
        "Náročné operace",
        "Kolik testů nebo instalací smí počítač spustit najednou.",
        Count(1, 8, 2),
    ),
    Field(
        "voice",
        "Styl odpovědí",
        "Jak mají agenti vysvětlovat výsledky.",
        Options(&[("relaxed", "Srozumitelný"), ("technical", "Technický")]),
    ),
    Field(
        "language.github",
        "Jazyk na GitHubu",
        "Platí pro názvy změn, popisy a komentáře.",
        Options(&[
            ("cs", "Čeština"),
            ("en", "Angličtina"),
            ("sk", "Slovenština"),
        ]),
    ),
    Field(
        "product-docs",
        "Nápověda pro zákazníky",
        "Adresa návodu, podle kterého se kontroluje chování aplikace.",
        Text("https://…"),
    ),
    Field(
        "timezone",
        "Časové pásmo",
        "V jakém čase má projekt pracovat s daty.",
        Options(&[
            ("Europe/Prague", "Praha"),
            ("Europe/Bratislava", "Bratislava"),
            ("UTC", "UTC"),
        ]),
    ),
    Field(
        "auto-install",
        "Automatická instalace",
        "Při aktualizaci balíčků přepíše místní soubory AI Olympusu.",
        Switch(false),
    ),
    Field(
        "review.max-iterations",
        "Počet kol kontroly",
        "Po tomto počtu kol rozhoduje o dalších připomínkách koordinátor.",
        Count(1, 10, 2),
    ),
    Field(
        "review.blocking-threshold",
        "Závažnost pro zastavení",
        "Které připomínky musí tým vždy vyřešit.",
        Options(&[
            ("critical", "Kritické"),
            ("high", "Vysoké"),
            ("medium", "Střední"),
            ("low", "Všechny"),
        ]),
    ),
    Field(
        "recurrence.threshold",
        "Opakovaná chyba",
        "V kolika změnách se musí objevit stejný problém.",
        Count(2, 999, 2),
    ),
    Field(
        "recurrence.window-days",
        "Sledované období ve dnech",
        "Jak daleko do minulosti hledat opakované chyby.",
        Count(1, 3650, 90),
    ),
    Field(
        "promotion.min-occurrences",
        "Počet příkladů",
        "Kolik příkladů je potřeba pro návrh nového pravidla.",
        Count(2, 999, 3),
    ),
    Field(
        "promotion.min-distinct-tasks",
        "Různé úkoly",
        "Z kolika různých úkolů musí příklady pocházet.",
        Count(2, 999, 2),
    ),
    Field(
        "promotion.min-confidence",
        "Minimální úspěšnost v procentech",
        "Jak často musí navržené řešení fungovat.",
        Count(0, 100, 0),
    ),
    Field(
        "merge.low-risk-path",
        "Zjednodušené slučování",
        "Pouze pro málo rizikové změny s určenými citlivými místy.",
        Switch(false),
    ),
    Field(
        "tenancy",
        "Oddělení zákazníků",
        "Zvolte pouze tehdy, má-li každý zákazník vlastní databázi.",
        Options(&[("database", "Samostatná databáze")]),
    ),
    Field(
        "jira.project",
        "Projekt v Jiře",
        "Vložte odkaz na projekt nebo jeho úkol. Zobrazí se jen vaše úkoly z tohoto projektu.",
        Text("https://…/browse/SHOP-123"),
    ),
    Field(
        "jira.product-owner",
        "Vlastník produktu v Jira",
        "Identifikátor uživatele odpovědného za produkt.",
        Text("Identifikátor účtu"),
    ),
    Field(
        "coverage.ci-check",
        "Kontrola pokrytí testy",
        "Název kontroly na GitHubu, která ověřuje pokrytí změn.",
        Text("Název kontroly"),
    ),
    Field(
        "git-worktrees",
        "Oddělené pracovní složky (Git worktrees)",
        "Agent je může použít na vyžádání. Změna platí od další relace.",
        Switch(true),
    ),
];

pub struct Tab(
    pub &'static str,
    pub &'static [(&'static str, &'static [&'static str])],
);
pub const TABS: &[Tab] = &[
    Tab(
        "Agenti",
        &[
            (
                "Spolupráce",
                &["helper-agents", "git-worktrees", "interactive-testing"],
            ),
            ("Výkon počítače", &["parallel.max-units", "lock.cpu-slots"]),
        ],
    ),
    Tab(
        "Projekt",
        &[
            ("Komunikace", &["voice", "language.github", "timezone"]),
            ("Jira", &["jira.project", "jira.product-owner"]),
            ("Nápověda", &["product-docs"]),
        ],
    ),
    Tab(
        "Kontrola změn",
        &[
            (
                "Kontrola kódu",
                &[
                    "review.max-iterations",
                    "review.blocking-threshold",
                    "coverage.ci-check",
                ],
            ),
            ("Sloučení změn", &["merge.low-risk-path"]),
        ],
    ),
    Tab(
        "Učení",
        &[
            (
                "Opakované chyby",
                &["recurrence.threshold", "recurrence.window-days"],
            ),
            (
                "Návrhy pravidel",
                &[
                    "promotion.min-occurrences",
                    "promotion.min-distinct-tasks",
                    "promotion.min-confidence",
                ],
            ),
        ],
    ),
    Tab("MCP", &[]),
    Tab(
        "Systém",
        &[("Instalace a data", &["auto-install", "tenancy"])],
    ),
];

pub struct Document {
    original: String,
    pub values: Value,
}
const INVALID: &str =
    "Nastavení projektu nelze přečíst. Zkontrolujte složku projektu a soubor composer.json.";
const CHANGED: &str = "Projekt se mezitím změnil. Otevřete nastavení znovu.";
const FAILED: &str = "Nastavení se nepodařilo uložit. Ověřte oprávnění k zápisu.";

impl Document {
    fn load(path: &Path) -> Result<Self, &'static str> {
        if path.is_symlink() || !path.is_file() {
            return Err(INVALID);
        }
        let original = fs::read_to_string(path).map_err(|_| INVALID)?;
        let root: Value = serde_json::from_str(&original).map_err(|_| INVALID)?;
        let mut current = &root;
        for key in ["extra", "ai-olympus"] {
            match current.as_object().ok_or(INVALID)?.get(key) {
                Some(child) => current = child,
                None => {
                    return Ok(Self {
                        original,
                        values: json!({}),
                    });
                }
            }
        }
        if !current.is_object() {
            return Err(INVALID);
        }
        Ok(Self {
            original,
            values: current.clone(),
        })
    }
    pub fn value(&self, key: &str) -> &Value {
        key.split('.').fold(&self.values, |v, k| &v[k])
    }
    fn save(&self, path: &Path, changes: &[(&str, Value)]) -> Result<(), &'static str> {
        let root = CstRootNode::parse(&self.original, &Default::default()).map_err(|_| INVALID)?;
        let obj = root
            .object_value()
            .ok_or(INVALID)?
            .object_value_or_create("extra")
            .ok_or(INVALID)?
            .object_value_or_create("ai-olympus")
            .ok_or(INVALID)?;
        let mut expected = self.values.clone();
        for (key, value) in changes {
            let (parent, field, destination) = if let Some((group, k)) = key.split_once('.') {
                let parent = obj.object_value_or_create(group).ok_or(
                    "Tato skupina už má vlastní nastavení. Ostatní volby zůstanou beze změny.",
                )?;
                (parent, k, &mut expected[group])
            } else {
                (obj.clone(), *key, &mut expected)
            };
            if value.is_null() {
                if let Some(prop) = parent.get(field) {
                    prop.remove();
                }
                if let Some(map) = destination.as_object_mut() {
                    map.remove(field);
                }
                continue;
            }
            let input: CstInputValue = match value {
                Value::Bool(v) => (*v).into(),
                Value::String(v) => v.clone().into(),
                Value::Number(v) => v.as_u64().ok_or(INVALID)?.into(),
                _ => return Err(INVALID),
            };
            if let Some(prop) = parent.get(field) {
                prop.set_value(input)
            } else {
                parent.append(field, input);
            }
            destination[field] = value.clone();
        }
        let output = root.to_string();
        let checked: Value = serde_json::from_str(&output).map_err(|_| INVALID)?;
        if checked["extra"]["ai-olympus"] != expected {
            return Err(INVALID);
        }
        let mut tmp = tempfile::NamedTempFile::new_in(path.parent().unwrap_or(Path::new(".")))
            .map_err(|_| FAILED)?;
        tmp.write_all(output.as_bytes()).map_err(|_| FAILED)?;
        tmp.as_file()
            .set_permissions(fs::metadata(path).map_err(|_| FAILED)?.permissions())
            .map_err(|_| FAILED)?;
        if path.is_symlink() || fs::read_to_string(path).map_err(|_| CHANGED)? != self.original {
            return Err(CHANGED);
        }
        tmp.persist(path).map_err(|_| FAILED)?;
        Ok(())
    }
}

pub struct Form {
    pub document: Result<Document, &'static str>,
    pub draft: Vec<Value>,
    pub inputs: Vec<Option<Entity<InputState>>>,
    pub mcp: Option<Result<Vec<workspace::mcp_view::Draft>, &'static str>>,
    pub tab: usize,
}
impl Form {
    pub fn open(window: &mut Window, cx: &mut Context<Cockpit>) -> Self {
        let document = Document::load(Path::new("composer.json"));
        let draft: Vec<_> = FIELDS
            .iter()
            .map(|f| {
                document
                    .as_ref()
                    .map(|d| d.value(f.0).clone())
                    .unwrap_or_default()
            })
            .collect();
        let inputs = FIELDS
            .iter()
            .zip(&draft)
            .map(|(f, v)| match f.3 {
                Text(hint) => Some(cx.new(|cx| {
                    InputState::new(window, cx)
                        .placeholder(hint)
                        .default_value(v.as_str().unwrap_or_default().to_owned())
                })),
                _ => None,
            })
            .collect();
        Self {
            document,
            draft,
            inputs,
            tab: 0,
            mcp: None,
        }
    }
    pub fn save(&self, cx: &App) -> Result<bool, &'static str> {
        let doc = self.document.as_ref().map_err(|e| *e)?;
        let mut changes = vec![];
        for (i, f) in FIELDS.iter().enumerate() {
            let value = if let Some(input) = &self.inputs[i] {
                let s = input.read(cx).value();
                if s.as_ref() == doc.value(f.0).as_str().unwrap_or_default() {
                    continue;
                }
                if s.trim().is_empty() {
                    Value::Null
                } else if f.0 == "jira.project" {
                    json!(
                        cockpit_core::jira_project_url(s.as_ref())
                            .ok_or("Vložte HTTPS odkaz na projekt v Jiře nebo na jeho úkol.")?
                    )
                } else {
                    json!(s.trim())
                }
            } else {
                self.draft[i].clone()
            };
            if &value == doc.value(f.0) {
                continue;
            }
            if f.0 == "product-docs"
                && !value.is_null()
                && !cockpit_core::valid_docs(value.as_str().unwrap_or_default())
            {
                return Err("Zadejte celou adresu nápovědy začínající https:// nebo http://.");
            }
            if f.0 == "merge.low-risk-path"
                && value == true
                && doc
                    .value("risk.critical-paths")
                    .as_array()
                    .is_none_or(Vec::is_empty)
            {
                return Err("Pro zjednodušené slučování musí být v projektu určena citlivá místa.");
            }
            changes.push((f.0, value));
        }
        if changes.is_empty() {
            return Ok(false);
        }
        doc.save(Path::new("composer.json"), &changes)?;
        Ok(true)
    }
}

#[cfg(test)]
mod tests {
    use super::{CHANGED, Document, fs, json};
    #[test]
    fn each_field_has_one_section() {
        let keys: Vec<_> = super::TABS
            .iter()
            .flat_map(|tab| tab.1.iter().flat_map(|(_, keys)| keys.iter().copied()))
            .collect();
        assert_eq!(keys.len(), super::FIELDS.len());
        for f in super::FIELDS {
            assert!(keys.contains(&f.0));
        }
    }
    #[test]
    fn only_selected_fields_change() {
        let folder = tempfile::tempdir().unwrap();
        let path = folder.path().join("composer.json");
        let raw = r#"{"name":"shop/site","extra":{"other": [1, 2],"ai-olympus":{"env":{"TOKEN":"private"},"helper-agents":true,"fast-checks":[{"command":"lint","files":"abc"}]}}}"#;
        fs::write(&path, raw).unwrap();
        let doc = Document::load(&path).unwrap();
        doc.save(
            &path,
            &[
                ("helper-agents", json!(false)),
                ("git-worktrees", json!(false)),
                ("parallel.max-units", json!(2)),
            ],
        )
        .unwrap();
        let saved = Document::load(&path).unwrap();
        assert_eq!(saved.value("helper-agents"), false);
        assert_eq!(saved.value("git-worktrees"), false);
        assert_eq!(saved.value("parallel.max-units"), 2);
        assert_eq!(saved.value("env.TOKEN"), "private");
        assert!(saved.original.contains(r#""other": [1, 2]"#));
        assert_eq!(saved.value("fast-checks"), doc.value("fast-checks"));
        assert_eq!(
            doc.save(&path, &[("voice", json!("technical"))]),
            Err(CHANGED)
        );
        saved
            .save(&path, &[("helper-agents", json!(null))])
            .unwrap();
        assert!(
            Document::load(&path)
                .unwrap()
                .value("helper-agents")
                .is_null()
        );
    }
    #[test]
    fn missing_settings_are_created_but_invalid_projects_are_preserved() {
        let folder = tempfile::tempdir().unwrap();
        let path = folder.path().join("composer.json");
        for raw in [
            "broken",
            "[]",
            r#"{"extra":false}"#,
            r#"{"extra":{"ai-olympus":[]}}"#,
        ] {
            fs::write(&path, raw).unwrap();
            assert!(Document::load(&path).is_err());
        }
        fs::write(&path, "{}").unwrap();
        Document::load(&path)
            .unwrap()
            .save(&path, &[("language.github", json!("cs"))])
            .unwrap();
        assert_eq!(
            Document::load(&path).unwrap().value("language.github"),
            "cs"
        );
    }
}
