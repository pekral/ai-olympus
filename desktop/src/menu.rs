use super::*;
use std::borrow::Cow;

pub struct Assets;
impl AssetSource for Assets {
    fn load(&self, path: &str) -> gpui::Result<Option<Cow<'static, [u8]>>> {
        Ok(ASSETS
            .iter()
            .find(|(name, _)| *name == path)
            .map(|(_, data)| Cow::Borrowed(*data)))
    }
    fn list(&self, _: &str) -> gpui::Result<Vec<SharedString>> {
        Ok(ASSETS.iter().map(|(name, _)| (*name).into()).collect())
    }
}
const ASSETS: &[(&str, &[u8])] = &[
    ("gear.svg", include_bytes!("../assets/gear.svg")),
    ("github.svg", include_bytes!("../assets/github.svg")),
    ("jira.svg", include_bytes!("../assets/jira.svg")),
    ("mark.svg", include_bytes!("../assets/mark.svg")),
    ("success.svg", include_bytes!("../assets/success.svg")),
    ("info.svg", include_bytes!("../assets/info.svg")),
    ("warning.svg", include_bytes!("../assets/warning.svg")),
    ("error.svg", include_bytes!("../assets/error.svg")),
    ("close.svg", include_bytes!("../assets/close.svg")),
];
pub fn service(source: &str, label: &str) -> Div {
    div()
        .flex()
        .gap(px(9.))
        .items_center()
        .child(if source == "jira" {
            div()
                .size(px(22.))
                .flex_none()
                .rounded(px(6.))
                .bg(rgb(0xffffff))
                .child(svg().path("jira.svg").size_full().text_color(rgb(0x1868db)))
                .into_any_element()
        } else {
            svg()
                .path("github.svg")
                .flex_none()
                .size(px(21.))
                .text_color(rgb(0xffffff))
                .into_any_element()
        })
        .child(div().min_w_0().truncate().child(label.to_owned()))
}
pub fn logo(size: f32, progress: f32) -> Div {
    let spin = 1. - (1. - (progress * 1.7).min(1.)).powi(3);
    let dot = ((progress - 0.18) * 2.5).clamp(0., 1.);
    div()
        .relative()
        .flex()
        .items_center()
        .justify_center()
        .size(px(size))
        .child(
            svg()
                .path("mark.svg")
                .size_full()
                .text_color(rgb(TEXT))
                .with_transformation(Transformation::rotate(radians((spin - 1.) * 4.4))),
        )
        .child(
            div()
                .absolute()
                .left(px(size * (0.37 + 0.58 * (1. - dot).powi(2))))
                .size(px(size * 0.26))
                .rounded_full()
                .bg(rgb(ACCENT))
                .opacity(dot),
        )
}
impl Cockpit {
    pub fn intro(&mut self, cx: &mut Context<Self>) -> Div {
        let p = (self.started.elapsed().as_secs_f32() / 1.5).min(1.);
        if p < 1. {
            cx.spawn(async move |view, cx| {
                Timer::after(std::time::Duration::from_millis(25)).await;
                let _ = view.update(cx, |_, cx| cx.notify());
            })
            .detach();
        }
        div()
            .size_full()
            .bg(rgb(BACKGROUND))
            .flex()
            .items_center()
            .justify_center()
            .gap(px(18.))
            .font_family(FONT)
            .on_mouse_down(
                MouseButton::Left,
                cx.listener(|this, _, _, cx| {
                    this.skip = true;
                    cx.notify()
                }),
            )
            .child(logo(98., p))
            .child(
                div()
                    .text_size(crate::font_px(62.))
                    .font_weight(FontWeight::BOLD)
                    .text_color(rgb(TEXT))
                    .opacity(((p - 0.28) * 3.).clamp(0., 1.))
                    .child("Cockpit"),
            )
    }
    pub fn options(&self, cx: &App) -> Vec<(usize, String)> {
        let query = self.input.read(cx).value().to_lowercase();
        self.page["options"]
            .as_array()
            .into_iter()
            .flatten()
            .enumerate()
            .filter_map(|(i, v)| {
                let s = v.as_str()?;
                (self.page["title"] == "Kontrola PR"
                    || self.page["options"].as_array()?.len() <= 5
                    || s.to_lowercase().contains(query.trim()))
                .then(|| (i, s.to_owned()))
            })
            .collect()
    }
    pub fn select(&mut self, index: usize, window: &mut Window, cx: &mut Context<Self>) {
        if let Some(url) = self.page["links"][index].as_str() {
            self.enqueue(
                self.page["options"][index]
                    .as_str()
                    .unwrap_or_default()
                    .into(),
                url.into(),
                cx,
            );
            return;
        }
        if let Some(id) = self.page["id"].as_u64() {
            let _ = self.answers.try_send((id, index.to_string()));
            self.page["id"] = Value::Null;
            if self.page["title"] != "Kontrola PR" {
                self.input.update(cx, |i, cx| i.set_value("", window, cx));
            }
        }
    }
    pub(crate) fn submit_link(&mut self, cx: &mut Context<Self>) {
        let link = self.input.read(cx).value();
        if !cockpit_core::valid_review_link(link.trim()) {
            self.flash(
                Kind::Warning,
                "Vložte odkaz na GitHub PR, issue nebo úkol z nastaveného projektu Jira.",
                cx,
            );
            return;
        }
        self.enqueue(link.trim().into(), link.trim().into(), cx);
    }
    fn task_list(
        &self,
        source: &'static str,
        index: usize,
        title: &str,
        cx: &mut Context<Self>,
    ) -> Div {
        if index == 0 && self.page["jiraProject"].is_null() {
            return div()
                .flex_1()
                .min_w_0()
                .flex()
                .flex_col()
                .gap(px(12.))
                .child(
                    div()
                        .text_size(px(18.))
                        .font_weight(FontWeight::BOLD)
                        .child(service("jira", "Jira")),
                )
                .child(toast::notice(
                    Kind::Info,
                    "V nastavení na záložce Projekt vložte odkaz na projekt v Jiře.",
                ))
                .child(
                    div()
                        .id("configure-jira")
                        .cursor_pointer()
                        .text_color(rgb(ACCENT))
                        .child("Nastavit projekt v Jiře  →")
                        .on_click(cx.listener(|s, _, w, cx| s.open_jira_settings(w, cx))),
                );
        }
        let tasks = self.page.get(source);
        let labels = tasks.and_then(Value::as_array);
        let detail = match tasks {
            None => "Načítám…".to_string(),
            Some(Value::Null) => format!(
                "Ověřte přihlášení a připojení přes {}.",
                if index == 0 { "acli" } else { "gh" }
            ),
            _ => match labels.map_or(0, Vec::len) {
                0 => "Žádné otevřené úkoly".into(),
                100 => "Prvních 100 úkolů".into(),
                n => n.to_string(),
            },
        };
        div()
            .flex_1()
            .min_w_0()
            .flex()
            .flex_col()
            .gap(px(12.))
            .child(
                div()
                    .flex()
                    .items_center()
                    .gap(px(8.))
                    .text_size(px(17.))
                    .font_weight(FontWeight::BOLD)
                    .child(service(source, title).min_w_0())
                    .when_some(labels, |d, l| {
                        d.child(table::badge(if l.len() == 100 {
                            "100+".to_owned()
                        } else {
                            l.len().to_string()
                        }))
                    }),
            )
            .when(labels.is_none_or(Vec::is_empty), |d| {
                d.child(toast::notice(
                    if tasks == Some(&Value::Null) {
                        Kind::Error
                    } else {
                        Kind::Info
                    },
                    detail,
                ))
            })
            .when(labels.is_some_and(|l| !l.is_empty()), |d| {
                d.child(table::cells(&[("Číslo", 82.), ("Úkol", 0.)], true))
            })
            .child(
                div()
                    .id(source)
                    .min_h_0()
                    .flex_1()
                    .overflow_y_scroll()
                    .children(labels.into_iter().flatten().enumerate().map(|(i, label)| {
                        let detail = &self.page[format!("{source}Details")][i];
                        let label = label.as_str().unwrap_or_default();
                        let (key, title) = label.split_once("    ").unwrap_or(("", label));
                        let select = div()
                            .id((source, i))
                            .cursor_pointer()
                            .flex_1()
                            .min_w_0()
                            .hover(|d| d.text_color(rgb(ACCENT)))
                            .child(title.to_owned())
                            .on_click(cx.listener(move |this, _, _, _| {
                                if let Some(id) = this.page["id"].as_u64() {
                                    let _ = this.answers.try_send((id, format!("{index}:{i}")));
                                    this.page["id"] = Value::Null;
                                }
                            }));
                        let key = if let Some(url) = detail["url"].as_str() {
                            table::github_link(format!("issue-{i}"), key.to_owned(), url)
                        } else {
                            div().child(key.to_owned())
                        };
                        div()
                            .px(px(12.))
                            .py(px(10.))
                            .border_b_1()
                            .border_color(rgb(LINE))
                            .text_size(px(15.))
                            .line_height(px(21.))
                            .child(
                                div()
                                    .flex()
                                    .gap(px(12.))
                                    .child(key.w(px(82.)).flex_none())
                                    .child(select),
                            )
                            .child(table::labels(detail))
                            .children(
                                detail["pulls"]
                                    .as_array()
                                    .into_iter()
                                    .flatten()
                                    .enumerate()
                                    .map(|(n, pr)| {
                                        table::pull_row(format!("{source}-{i}-pr-{n}"), pr)
                                    }),
                            )
                    })),
            )
    }
    pub fn page_submit(&mut self, window: &mut Window, cx: &mut Context<Self>) {
        if self.page["title"] == "Kontrola PR" && !self.input.read(cx).value().trim().is_empty() {
            self.submit_link(cx);
        } else if self.page["input"] == true {
            if let Some(id) = self.page["id"].as_u64() {
                let value = self.input.read(cx).value();
                let text = value.trim();
                if self.page["title"] == "Vyřešit úkol" {
                    if text.is_empty() || !cockpit_core::valid_task(text) {
                        self.flash(Kind::Warning, "Zadejte úkol nebo platnou adresu.", cx);
                        return;
                    }
                    let _ = self.answers.try_send((id, format!("input:{text}")));
                } else {
                    let _ = self.answers.try_send((id, text.to_owned()));
                }
                self.page["id"] = Value::Null;
            }
        } else if let Some((index, _)) = self.options(cx).get(self.cursor) {
            self.select(*index, window, cx)
        }
    }
    pub fn back(&mut self) {
        if let Some(id) = self.page["id"].as_u64() {
            let _ = self.answers.try_send((id, "\u{1b}".into()));
            self.page["id"] = Value::Null;
        }
    }
    pub fn menu(&self, cx: &mut Context<Self>) -> Div {
        let options = self.options(cx);
        let title = self.page["title"]
            .as_str()
            .or(self.page["text"].as_str())
            .unwrap_or("Cockpit")
            .to_owned();
        let catalog = matches!(title.as_str(), "Vše" | "Dovednosti" | "Agenti" | "Workflow");
        let report = matches!(
            title.as_str(),
            "Statistiky" | "Spojení" | "Graf znalostí" | "Paměť revizí"
        ) && self.page["input"] != true;
        let provider = title == "Výběr AI providera";
        let detail = self.page["detail"].as_str().unwrap_or("").to_owned();
        let input = self.page["input"] == true;
        let document = input && !detail.is_empty() && !self.task_page();
        let search =
            title != "Kontrola PR" && self.page["options"].as_array().is_some_and(|o| o.len() > 5);
        div()
            .flex_1()
            .min_h_0()
            .flex()
            .flex_col()
            .px(px(if self.task_page() { 32. } else { 56. }))
            .pb(px(26.))
            .when(!self.task_page(), |d| {
                d.child(
                    div()
                        .flex()
                        .items_center()
                        .h(px(77.))
                        .when(cfg!(target_os = "macos"), |d| d.pl(px(56.)))
                        .flex_none()
                        .gap(px(12.))
                        .border_b_1()
                        .border_color(rgb(LINE))
                        .child(logo(36., 1.))
                        .child(
                            div()
                                .text_size(crate::font_px(22.))
                                .font_weight(FontWeight::BOLD)
                                .child("Cockpit"),
                        )
                        .child(
                            div()
                                .flex_1()
                                .min_w_0()
                                .truncate()
                                .text_right()
                                .text_color(rgb(MUTED))
                                .text_size(crate::font_px(16.))
                                .child(self.timeline.directory.clone()),
                        ),
                )
            })
            .when(provider, |d| {
                d.child(
                    div()
                        .flex()
                        .flex_col()
                        .mt(px(58.))
                        .gap(px(18.))
                        .child(
                            div()
                                .text_size(font_px(17.))
                                .text_color(rgb(ACCENT))
                                .font_weight(FontWeight::BOLD)
                                .child("AI OLYMPUS"),
                        )
                        .child(
                            div()
                                .text_size(font_px(54.))
                                .line_height(font_px(64.))
                                .font_weight(FontWeight::BOLD)
                                .child("Vyberte AI pro svůj projekt."),
                        )
                        .child(
                            div().flex().gap(px(16.)).items_center().children(
                                [
                                    "krang",
                                    "donatello",
                                    "leonardo",
                                    "splinter",
                                    "raphael",
                                    "michelangelo",
                                    "april",
                                    "casey",
                                ]
                                .iter()
                                .map(|name| img(crate::avatar(name)).size(px(52.))),
                            ),
                        ),
                )
            })
            .child(
                div()
                    .mt(px(27.))
                    .mb(px(15.))
                    .text_size(crate::font_px(33.))
                    .line_height(crate::font_px(42.))
                    .font_weight(FontWeight::BOLD)
                    .flex()
                    .items_center()
                    .gap(px(10.))
                    .child(if provider {
                        "Výběr providera".to_owned()
                    } else {
                        title
                    })
                    .when(catalog, |d| d.child(table::badge(options.len()))),
            )
            .when(!detail.is_empty(), |d| {
                d.child(
                    div()
                        .id("detail")
                        .when(report || document, |d| d.flex_1().min_h_0())
                        .when(!report && !document, |d| d.max_h(px(240.)))
                        .overflow_y_scroll()
                        .text_color(rgb(MUTED))
                        .text_size(crate::font_px(18.))
                        .line_height(crate::font_px(27.))
                        .mb(px(18.))
                        .when(report, |d| d.child(table::report(&detail)))
                        .when(!report, |d| {
                            d.text_color(rgb(TEXT)).child(rich_text::render(&detail))
                        }),
                )
            })
            .when(input || search, |d| {
                d.child(
                    div()
                        .flex()
                        .items_center()
                        .flex_none()
                        .h(px(60.))
                        .mb(px(14.))
                        .gap(px(14.))
                        .px(px(16.))
                        .rounded(px(12.))
                        .bg(rgb(PANEL))
                        .border_1()
                        .border_color(rgb(ACCENT))
                        .child(div().text_color(rgb(ACCENT)).child(if input {
                            "›"
                        } else {
                            "⌕"
                        }))
                        .child(
                            div().flex_1().child(
                                Input::new(&self.input)
                                    .appearance(false)
                                    .font_family(FONT)
                                    .text_size(crate::font_px(21.)),
                            ),
                        )
                        .when(input, |d| {
                            d.child(
                                div()
                                    .id("continue")
                                    .cursor_pointer()
                                    .text_color(rgb(ACCENT))
                                    .child("Pokračovat  ↵")
                                    .on_click(cx.listener(|this, _, w, cx| this.submit(w, cx))),
                            )
                        }),
                )
            })
            .when(self.page["title"] == "Vyřešit úkol", |d| {
                d.child(
                    div()
                        .mt(px(12.))
                        .mb(px(16.))
                        .text_color(rgb(ACCENT))
                        .child("Přiřazeno mně"),
                )
                .child(
                    div()
                        .flex()
                        .flex_1()
                        .min_h_0()
                        .gap(px(20.))
                        .child(self.task_list(
                            "jira",
                            0,
                            &format!(
                                "Jira · {}",
                                self.page["jiraProject"].as_str().unwrap_or_default()
                            ),
                            cx,
                        ))
                        .child(self.task_list("github", 1, "GitHub issues · tento projekt", cx)),
                )
            })
            .when(catalog, |d| {
                d.child(table::cells(
                    &[("Název", 218.), ("Kategorie", 106.), ("Popis", 0.)],
                    true,
                ))
            })
            .child(
                div()
                    .when(self.task_page() || document, |d| d.hidden())
                    .id("list")
                    .when(!report, |d| d.flex_1())
                    .when(report, |d| d.h(px(52.)))
                    .min_h_0()
                    .overflow_y_scroll()
                    .track_scroll(&self.scroll)
                    .when(search && options.is_empty(), |d| d.child("Žádné výsledky"))
                    .children(
                        options
                            .into_iter()
                            .enumerate()
                            .map(|(row, (index, label))| {
                                let selected = row == self.cursor;
                                if catalog {
                                    let mut parts = label.splitn(3, '\t');
                                    let name = parts.next().unwrap_or_default();
                                    let category = parts.next().unwrap_or_default();
                                    let desc = parts.next().unwrap_or_default();
                                    let desc = if desc.chars().count() > 116 {
                                        format!("{}…", desc.chars().take(115).collect::<String>())
                                    } else {
                                        desc.to_string()
                                    };
                                    return table::catalog_entry(name, category, &desc)
                                        .id(("choice", index))
                                        .cursor_pointer()
                                        .when(selected, |d| {
                                            d.bg(rgb(SELECTED)).text_color(rgb(ACCENT))
                                        })
                                        .hover(|d| d.bg(rgb(SURFACE)))
                                        .on_click(
                                            cx.listener(move |s, _, w, cx| s.select(index, w, cx)),
                                        );
                                }
                                div()
                                    .id(("choice", index))
                                    .cursor_pointer()
                                    .mb(px(6.))
                                    .h(px(48.))
                                    .rounded(px(10.))
                                    .border_1()
                                    .px(px(18.))
                                    .flex()
                                    .items_center()
                                    .justify_between()
                                    .bg(rgb(if selected { SELECTED } else { PANEL }))
                                    .border_color(rgb(if selected { ACCENT } else { LINE }))
                                    .text_size(crate::font_px(18.))
                                    .when(selected, |d| d.text_color(rgb(ACCENT)))
                                    .hover(|d| d.border_color(rgb(ACCENT)))
                                    .child(div().min_w_0().flex_1().truncate().child(label))
                                    .child(if selected { "↵" } else { "›" })
                                    .on_click(cx.listener(move |this, _, window, cx| {
                                        this.select(index, window, cx)
                                    }))
                            }),
                    ),
            )
            .child(
                div()
                    .flex()
                    .justify_between()
                    .mt(px(12.))
                    .text_size(crate::font_px(16.))
                    .text_color(rgb(MUTED))
                    .child(
                        div()
                            .id("back")
                            .cursor_pointer()
                            .child(if self.task_page() {
                                "Esc   Ukončit"
                            } else {
                                "←  Esc   Zpět"
                            })
                            .on_click(cx.listener(|this, _, _, _| this.back())),
                    )
                    .child(if input {
                        "Enter   Pokračovat"
                    } else {
                        "↑ ↓   Vybrat      Enter   Otevřít"
                    }),
            )
    }
    pub fn keys(&mut self, event: &KeyDownEvent, window: &mut Window, cx: &mut Context<Self>) {
        let key = &event.keystroke;
        if key.modifiers.control && key.key == "c" {
            cx.quit();
            return;
        }
        if !self.skip && self.started.elapsed().as_secs_f32() < 1.5 {
            self.skip = true;
            cx.stop_propagation();
            cx.notify();
            return;
        }
        if key.key == "escape" && self.toast.take().is_some() {
            cx.stop_propagation();
            cx.notify();
            return;
        }
        if self.page["title"] == "Kontrola PR"
            && key.key == "enter"
            && self
                .issue_search
                .read(cx)
                .focus_handle(cx)
                .is_focused(window)
        {
            self.search_issues(cx);
            cx.stop_propagation();
            return;
        }
        if self.page["workflow"].is_string() {
            match key.key.as_str() {
                "escape" => self.back(),
                "enter" if key.modifiers.platform || key.modifiers.control => {
                    self.select(1, window, cx)
                }
                _ => return,
            }
            cx.stop_propagation();
            return;
        }
        if (self.task_page() || self.page.is_null()) && self.workspace_key(key, window, cx) {
            cx.stop_propagation();
            cx.notify();
            return;
        }
        if self.settings_open() {
            return;
        }
        if !self.page.is_null() {
            match key.key.as_str() {
                "escape" => self.back(),
                "up" | "down" => {
                    let n = self.options(cx).len().max(1);
                    self.cursor = (self.cursor + if key.key == "up" { n - 1 } else { 1 }) % n;
                    self.scroll.scroll_to_item(self.cursor);
                }
                "enter" => self.page_submit(window, cx),
                _ => return,
            }
            cx.stop_propagation();
            cx.notify();
        } else if key.key == "escape" {
            if self.displayed().request != 0 && self.send_message("\u{1b}".into()) {
                self.displayed_mut().answered(std::time::Instant::now());
            }
            let draft = self.draft.take().unwrap_or_default();
            self.input
                .update(cx, |i, cx| i.set_value(draft, window, cx));
        }
    }
}
