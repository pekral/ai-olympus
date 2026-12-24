#[path = "confirmation.rs"]
mod confirmation;
#[path = "mcp_view.rs"]
pub(crate) mod mcp_view;
#[path = "review.rs"]
mod review;
use super::*;
use gpui_component::scroll::{Scrollbar, ScrollbarShow};
use std::time::Instant;
use timeline::{Row, agent};

#[derive(Default, PartialEq)]
enum Panel {
    #[default]
    Feed,
    Results,
    Settings,
    Stop(Option<usize>),
}

pub struct Workspace {
    pub project: Value,
    pub next: Option<usize>,
    pub recipient: Option<String>,
    cancel: async_channel::Sender<()>,
    form: Option<settings::Form>,
    panel: Panel,
    search: Entity<InputState>,
    searching: bool,
    left: Option<bool>,
    right: Option<bool>,
    ticking: bool,
}

impl Workspace {
    pub fn right_visible(&self, w: &Window) -> bool {
        self.right.unwrap_or(w.viewport_size().width >= px(1050.))
    }
    pub fn new(
        cancel: async_channel::Sender<()>,
        window: &mut Window,
        cx: &mut Context<Cockpit>,
    ) -> Self {
        let search = cx.new(|cx| InputState::new(window, cx).placeholder("Hledat ve zprávách…"));
        cx.subscribe(&search, |_, _, _: &InputEvent, cx| cx.notify())
            .detach();
        Self {
            project: Value::Null,
            next: None,
            recipient: None,
            cancel,
            form: None,
            panel: Panel::Feed,
            search,
            searching: false,
            left: None,
            right: None,
            ticking: false,
        }
    }
    pub fn reset(&mut self) {
        self.form = None;
        self.panel = Panel::Feed;
        self.recipient = None;
        self.searching = false;
    }
}
fn row() -> Div {
    div().flex().items_center().gap(px(12.))
}
fn column() -> Div {
    div().flex().flex_col().min_h_0().min_w_0()
}
fn small() -> Div {
    div().text_color(rgb(MUTED)).text_size(px(14.))
}
fn heading() -> Div {
    div().font_weight(FontWeight::BOLD).text_size(px(20.))
}
fn button(id: &'static str, label: impl IntoElement) -> Stateful<Div> {
    row()
        .id(id)
        .cursor_pointer()
        .rounded(px(9.))
        .px(px(12.))
        .py(px(8.))
        .text_size(px(15.))
        .hover(|s| s.bg(rgb(SURFACE)))
        .child(label)
}
fn action(id: &'static str, label: &'static str) -> Stateful<Div> {
    button(id, label)
        .bg(rgb(ACCENT))
        .text_color(rgb(BACKGROUND))
        .font_weight(FontWeight::BOLD)
        .justify_center()
        .hover(|s| s.bg(rgb(0xff9a55)))
}
fn divider() -> Div {
    div().h(px(1.)).bg(rgb(LINE)).my(px(14.))
}
impl Cockpit {
    pub fn task_page(&self) -> bool {
        self.page["title"] == "Vyřešit úkol" && self.page["input"] == true
    }
    pub fn open_jira_settings(&mut self, w: &mut Window, cx: &mut Context<Self>) {
        self.change_panel(Panel::Settings, w, cx);
        if let Some(form) = self.workspace.form.as_mut() {
            form.tab = 1;
        }
    }
    fn change_panel(&mut self, panel: Panel, window: &mut Window, cx: &mut Context<Self>) {
        if panel == Panel::Settings {
            if self.workspace.form.is_none() {
                self.workspace.form = Some(settings::Form::open(window, cx));
            }
        } else {
            self.workspace.form = None;
        }
        self.workspace.panel = panel;
        self.workspace.searching = false;
        self.scroll = ScrollHandle::new();
        if self.workspace.panel == Panel::Feed {
            self.input.update(cx, |i, cx| i.focus(window, cx));
        } else {
            self.focus.focus(window);
        }
        cx.notify();
    }
    fn find(&mut self, w: &mut Window, cx: &mut Context<Self>) {
        if self.task_page() {
            self.select(2, w, cx);
            return;
        }
        self.change_panel(Panel::Feed, w, cx);
        if self.page.is_null() {
            self.workspace.searching = true;
            self.workspace.search.update(cx, |i, cx| {
                i.set_value("", w, cx);
                i.focus(w, cx)
            });
        }
    }
    pub fn settings_open(&self) -> bool {
        self.workspace.panel == Panel::Settings
    }
    pub fn workspace_key(
        &mut self,
        key: &Keystroke,
        w: &mut Window,
        cx: &mut Context<Self>,
    ) -> bool {
        if self.workspace.panel == Panel::Settings {
            if key.key == "escape" {
                self.change_panel(Panel::Feed, w, cx);
                return true;
            }
            return false;
        }
        if (key.modifiers.platform || key.modifiers.control) && key.key == "k" {
            self.find(w, cx);
            return true;
        }
        if self.workspace.searching && key.key == "enter" {
            self.change_panel(Panel::Feed, w, cx);
            return true;
        }
        if self.workspace.searching || !matches!(self.workspace.panel, Panel::Feed | Panel::Results)
        {
            if key.key == "escape" {
                self.change_panel(Panel::Feed, w, cx);
                return true;
            }
            return !self.workspace.searching;
        }
        false
    }
    fn navigate(&mut self, index: usize, w: &mut Window, cx: &mut Context<Self>) {
        if self.task_page() {
            self.select(index, w, cx)
        } else {
            self.change_panel(Panel::Stop(Some(index)), w, cx)
        }
    }
    pub(crate) fn follow_queue(&self) -> bool {
        self.workspace.panel == Panel::Feed && !self.workspace.searching
    }
    pub(crate) fn review_feed(&mut self, w: &mut Window, cx: &mut Context<Self>) {
        self.change_panel(Panel::Feed, w, cx);
        self.scroll.scroll_to_bottom()
    }
    fn navigation(&self, cx: &mut Context<Self>) -> Div {
        let live = self.page.is_null();
        let sidebar = column()
            .w(px(235.))
            .flex_none()
            .bg(rgb(PANEL))
            .border_r_1()
            .border_color(rgb(LINE))
            .p(px(16.));
        sidebar.child(
            div().id("navigation").overflow_y_scroll().child(
                column()
                    .gap(px(6.))
                    .child(
                        button("solve", "✓   Vyřešit úkol")
                            .when(!live && self.workspace.panel == Panel::Feed, |d| {
                                d.text_color(rgb(ACCENT))
                            })
                            .on_click(cx.listener(|s, _, w, cx| s.navigate(0, w, cx))),
                    )
                    .child(
                        button("review", menu::service("github", "Kontrola PR"))
                            .on_click(cx.listener(|s, _, w, cx| s.navigate(1, w, cx))),
                    )
                    .when(live, |d| {
                        d.child(small().mt(px(20.)).child("AKTIVNÍ RELACE")).child(
                            button(
                                "current",
                                div().truncate().child(self.timeline.session.clone()),
                            )
                            .bg(rgb(SELECTED))
                            .text_color(rgb(ACCENT))
                            .on_click(
                                cx.listener(|s, _, w, cx| s.change_panel(Panel::Feed, w, cx)),
                            ),
                        )
                    })
                    .child(divider())
                    .child(
                        button("catalog", "Všechny nástroje")
                            .on_click(cx.listener(|s, _, w, cx| s.navigate(2, w, cx))),
                    )
                    .when(!live, |d| {
                        d.children(
                            [
                                (3, "Dovednosti"),
                                (4, "Agenti"),
                                (5, "Workflow"),
                                (8, "Statistiky"),
                                (9, "Graf znalostí"),
                                (10, "Paměť revizí"),
                                (11, "Spojení"),
                            ]
                            .into_iter()
                            .map(|(index, name)| {
                                button(name, name).on_click(
                                    cx.listener(move |s, _, w, cx| s.navigate(index, w, cx)),
                                )
                            }),
                        )
                    })
                    .child(
                        button("config", "Nastavení projektu")
                            .when(self.workspace.panel == Panel::Settings, |d| {
                                d.text_color(rgb(ACCENT))
                            })
                            .on_click(
                                cx.listener(|s, _, w, cx| s.change_panel(Panel::Settings, w, cx)),
                            ),
                    ),
            ),
        )
    }
    fn team(&self, cx: &mut Context<Self>) -> Div {
        let t = self.displayed();
        let mut names = vec![];
        for name in std::iter::once(&t.lead)
            .chain(t.agents.iter())
            .chain(t.rows.iter().filter_map(|r| {
                if let Row::Agent { name, .. } = r {
                    Some(name)
                } else {
                    None
                }
            }))
        {
            if !name.is_empty() && !names.contains(name) {
                names.push(name.clone())
            }
        }
        let live = self.page.is_null();
        column()
            .w(px(272.))
            .flex_none()
            .bg(rgb(PANEL))
            .border_l_1()
            .border_color(rgb(LINE))
            .px(px(18.))
            .py(px(24.))
            .child(
                div()
                    .id("team")
                    .overflow_y_scroll()
                    .when(live, |d| {
                        d.child(heading().child("Tým"))
                            .child(small().child(t.status()))
                            .children(names.into_iter().enumerate().map(|(i, name)| {
                                let (title, avatar, role) = agent(&name);
                                let state = if t.agents.contains(&name) {
                                    "Pracuje"
                                } else if name == t.lead {
                                    if t.ready || t.request > 0 {
                                        "Čeká"
                                    } else {
                                        "Řídí úkol"
                                    }
                                } else {
                                    "Neaktivní"
                                };
                                row()
                                    .id(("agent", i))
                                    .py(px(12.))
                                    .cursor_pointer()
                                    .hover(|d| d.bg(rgb(SELECTED)))
                                    .child(avatar)
                                    .child(
                                        column()
                                            .flex_1()
                                            .child(
                                                div()
                                                    .truncate()
                                                    .font_weight(FontWeight::BOLD)
                                                    .child(title),
                                            )
                                            .child(small().child(role)),
                                    )
                                    .child(
                                        small()
                                            .text_size(px(12.))
                                            .when(state != "Neaktivní", |d| {
                                                d.text_color(rgb(SUCCESS))
                                            })
                                            .child(state),
                                    )
                                    .on_click(cx.listener(move |s, _, w, cx| {
                                        s.workspace.recipient = Some(name.clone());
                                        s.change_panel(Panel::Feed, w, cx)
                                    }))
                            }))
                            .child(divider())
                    })
                    .child(heading().mb(px(10.)).child(if live {
                        "Relace"
                    } else {
                        "Nastavení AI"
                    }))
                    .children(
                        [
                            ("Provider", "profile"),
                            ("Model", "model"),
                            ("Úsilí", "effort"),
                        ]
                        .into_iter()
                        .filter_map(|(k, key)| self.workspace.project[key].as_str().map(|v| (k, v)))
                        .map(|(k, v)| {
                            row().py(px(6.)).child(small().child(k)).child(
                                div()
                                    .flex_1()
                                    .truncate()
                                    .text_right()
                                    .text_size(px(14.))
                                    .child(v.trim().to_owned()),
                            )
                        }),
                    )
                    .child(divider())
                    .when(!live, |d| {
                        d.child(
                            button("provider", "Změnit AI")
                                .on_click(cx.listener(|s, _, w, cx| s.select(6, w, cx))),
                        )
                    })
                    .child(button("project", "Nastavení projektu").on_click(
                        cx.listener(|s, _, w, cx| s.change_panel(Panel::Settings, w, cx)),
                    )),
            )
    }
    fn conversation(&self, right: bool, cx: &mut Context<Self>) -> Div {
        let t = self.displayed();
        let result = self.workspace.panel == Panel::Results;
        let q = if self.workspace.searching {
            self.workspace.search.read(cx).value().to_lowercase()
        } else {
            String::new()
        };
        let selected = self.reviews.as_ref().map(|r| &r.items[r.selected]);
        let now = Instant::now();
        let elapsed = t.elapsed(now);
        let status = selected.map(|i| i.status()).unwrap_or_else(|| {
            t.waiting()
                .map_or(("Probíhá", SUCCESS), |label| (label, ACCENT))
        });
        let last = t.result_index();
        let rows = t
            .rows
            .iter()
            .enumerate()
            .filter(|(i, r)| (!result || (t.ready && last == Some(*i))) && r.matches(&q))
            .map(|(_, r)| r.render(t.running_since, now, &q))
            .collect::<Vec<_>>();
        column()
            .flex_1()
            .p(px(26.))
            .child(
                row()
                    .child(
                        heading()
                            .flex_1()
                            .truncate()
                            .text_size(px(24.))
                            .child(t.session.clone()),
                    )
                    .child(
                        small()
                            .text_color(rgb(status.1))
                            .font_weight(FontWeight::BOLD)
                            .child(status.0),
                    )
                    .child(small().child(format!("{:02}:{:02}", elapsed / 60, elapsed % 60)))
                    .child(
                        button(
                            "stop",
                            if self.reviews.is_some() {
                                "Zavřít frontu"
                            } else {
                                "□  Zastavit"
                            },
                        )
                        .bg(rgb(SURFACE))
                        .on_click(
                            cx.listener(|s, _, w, cx| s.change_panel(Panel::Stop(None), w, cx)),
                        ),
                    ),
            )
            .child(
                row()
                    .mt(px(12.))
                    .mb(px(20.))
                    .border_b_1()
                    .border_color(rgb(LINE))
                    .child(
                        button("feed", "Časová osa")
                            .when(!result, |d| d.text_color(rgb(ACCENT)).border_b_2())
                            .on_click(
                                cx.listener(|s, _, w, cx| s.change_panel(Panel::Feed, w, cx)),
                            ),
                    )
                    .child(
                        button("result", "Výsledky")
                            .when(result, |d| d.text_color(rgb(ACCENT)).border_b_2())
                            .on_click(
                                cx.listener(|s, _, w, cx| s.change_panel(Panel::Results, w, cx)),
                            ),
                    )
                    .child(
                        button("timeline-bottom", "↓  Na konec")
                            .text_color(rgb(MUTED))
                            .on_click(cx.listener(|s, _, _, cx| {
                                s.scroll.scroll_to_bottom();
                                cx.notify();
                            })),
                    )
                    .when_some(t.activity(now), |d, (label, color)| {
                        d.child(div().flex_1()).child(
                            small()
                                .text_color(rgb(color))
                                .child(format!("●  {label}")),
                        )
                    }),
            )
            .when(self.workspace.searching, |d| {
                d.child(
                    row()
                        .mb(px(10.))
                        .child(div().flex_1().child(Input::new(&self.workspace.search)))
                        .child(button("end-search", "Esc").on_click(
                            cx.listener(|s, _, w, cx| s.change_panel(Panel::Feed, w, cx)),
                        )),
                )
            })
            .child(
                div()
                    .relative()
                    .flex_1()
                    .min_h_0()
                    .child(
                        div()
                            .id("timeline")
                            .size_full()
                            .pr(px(16.))
                            .overflow_y_scroll()
                            .track_scroll(&self.scroll)
                            .when(rows.is_empty(), |d| {
                                d.child(small().child(if !q.is_empty() {
                                    "Žádné výsledky"
                                } else if result && t.ready {
                                    "Bez finální odpovědi"
                                } else if result {
                                    "Čekám na dokončení odpovědi…"
                                } else {
                                    "Čekám na první zprávu…"
                                }))
                            })
                            .children(rows),
                    )
                    .child(
                        div()
                            .absolute()
                            .top_0()
                            .right_0()
                            .h_full()
                            .w(px(16.))
                            .child(Scrollbar::vertical(&self.scroll).scrollbar_show(ScrollbarShow::Always)),
                    ),
            )
            .when(!t.prompt.is_empty(), |d| {
                d.child(
                    div()
                        .id("question")
                        .max_h(px(120.))
                        .overflow_y_scroll()
                        .text_color(rgb(ACCENT))
                        .child(t.prompt.clone()),
                )
            })
            .when(!right && self.toast.is_some(), |d| d.pb(px(96.)))
            .when(selected.is_some_and(|i| !i.writable()), |d| {
                d.child(toast::notice(
                    Kind::Info,
                    "Provider neposkytl ID pro pokračování v této relaci.",
                ))
            })
            .when(selected.is_none_or(|i| i.writable()), |d| {
                d.child(
                    column()
                        .flex_none()
                        .mt(px(12.))
                        .rounded(px(14.))
                        .border_1()
                        .border_color(rgb(ACCENT))
                        .bg(rgb(PANEL))
                        .p(px(12.))
                        .gap(px(10.))
                        .child(
                            Input::new(&self.input)
                                .appearance(false)
                                .font_family(FONT)
                                .text_size(font_px(21.)),
                        )
                        .child(
                            row()
                                .child(small().child("Komu"))
                                .child(
                                    button(
                                        "recipient",
                                        div().truncate().child(
                                            self.workspace
                                                .recipient
                                                .as_ref()
                                                .map(|n| format!("@{n}  ×"))
                                                .unwrap_or_else(|| "Celý tým".into()),
                                        ),
                                    )
                                    .on_click(cx.listener(
                                        |s, _, w, cx| {
                                            if s.workspace.recipient.take().is_none() {
                                                s.workspace.right = Some(true)
                                            }
                                            s.input.update(cx, |i, cx| i.focus(w, cx));
                                            cx.notify();
                                        },
                                    )),
                                )
                                .child(
                                    small().flex_1().truncate().child(
                                        self.workspace.project["profile"]
                                            .as_str()
                                            .unwrap_or("")
                                            .split('·')
                                            .next()
                                            .unwrap_or("")
                                            .to_owned(),
                                    ),
                                )
                                .child(
                                    action(
                                        "send",
                                        if t.approval {
                                            "y / n  ↑"
                                        } else {
                                            "Odeslat  ↑"
                                        },
                                    )
                                    .on_click(cx.listener(|s, _, w, cx| s.submit(w, cx))),
                                ),
                        ),
                )
            })
    }
    fn center(&self, right: bool, cx: &mut Context<Self>) -> Div {
        let completed = self.reviews.as_ref().is_some_and(|run| {
            run.items.iter().all(|i| {
                !i.chatting && !matches!(i.state, reviews::State::Running | reviews::State::Waiting)
            })
        });
        let body = column().flex_1().p(px(30.)).gap(px(18.)).child(
            button("return", "←  Zpět   Esc")
                .on_click(cx.listener(|s, _, w, cx| s.change_panel(Panel::Feed, w, cx))),
        );
        match self.workspace.panel {
            Panel::Settings => self.settings_view(cx),
            Panel::Stop(next) => body
                .child(heading().child(if completed {
                    "Zavřít dokončenou frontu?"
                } else if self.reviews.is_some() {
                    "Zastavit frontu kontrol?"
                } else {
                    "Zastavit aktuální relaci?"
                }))
                .child(toast::notice(
                    if completed { Kind::Info } else { Kind::Error },
                    if completed {
                        "Zavřením se seznam kontrol a jejich zprávy odstraní z okna."
                    } else {
                        "Práce agentů se zastaví a zprávy zmizí z okna."
                    },
                ))
                .child(
                    row()
                        .child(button("cancel", "Pokračovat v práci").on_click(
                            cx.listener(|s, _, w, cx| s.change_panel(Panel::Feed, w, cx)),
                        ))
                        .child(
                            action("confirm", if completed { "Zavřít" } else { "Zastavit" })
                                .on_click(cx.listener(move |s, _, _, _| {
                                    s.workspace.next = next;
                                    let _ = s.workspace.cancel.try_send(());
                                })),
                        ),
                ),
            _ if self.task_page() => self.menu(cx),
            _ => self.conversation(right, cx),
        }
    }
    pub fn workspace_view(&mut self, w: &Window, cx: &mut Context<Self>) -> Div {
        let width = w.viewport_size().width;
        let queue = self.reviews.is_some();
        let right = self.workspace.right_visible(w) && (!queue || width >= px(1110.));
        let left =
            self.workspace.left.unwrap_or(width >= px(860.)) && (!right || width >= px(1010.));
        if self.page.is_null() && self.displayed().running_since.is_some() && !self.workspace.ticking {
            self.workspace.ticking = true;
            cx.spawn(async move |view, cx| {
                Timer::after(std::time::Duration::from_secs(1)).await;
                let _ = view.update(cx, |s, cx| {
                    s.workspace.ticking = false;
                    cx.notify();
                });
            })
            .detach();
        }
        let project = std::path::Path::new(&self.timeline.directory)
            .file_name()
            .unwrap_or_default()
            .to_string_lossy()
            .into_owned();
        column()
            .size_full()
            .child(
                row()
                    .h(px(64.))
                    .flex_none()
                    .bg(rgb(PANEL))
                    .border_b_1()
                    .border_color(rgb(LINE))
                    .pl(px(if cfg!(target_os = "macos") { 102. } else { 20. }))
                    .pr(px(16.))
                    .child(menu::logo(30., 1.))
                    .child(heading().child("Cockpit"))
                    .child(small().flex_1().truncate().child(format!("/   {project}")))
                    .when(!queue, |d| {
                        d.child(
                            button("left", "☰").on_click(cx.listener(move |s, _, _, cx| {
                                s.workspace.left = Some(!left);
                                if !left && width < px(1010.) {
                                    s.workspace.right = Some(false)
                                }
                                cx.notify()
                            })),
                        )
                    })
                    .child(
                        button(
                            "find",
                            if width > px(850.) {
                                if cfg!(target_os = "macos") {
                                    "Hledat   ⌘ K"
                                } else {
                                    "Hledat   Ctrl K"
                                }
                            } else {
                                "Hledat"
                            },
                        )
                        .on_click(cx.listener(|s, _, w, cx| s.find(w, cx))),
                    )
                    .when(!queue || width >= px(1110.), |d| {
                        d.child(
                            button("right", "Tým").on_click(cx.listener(move |s, _, _, cx| {
                                s.workspace.right = Some(!right);
                                cx.notify()
                            })),
                        )
                    })
                    .child(
                        button(
                            "settings",
                            svg().path("gear.svg").size(px(21.)).text_color(rgb(TEXT)),
                        )
                        .tooltip(|w, cx| {
                            gpui_component::tooltip::Tooltip::new("Nastavení projektu").build(w, cx)
                        })
                        .on_click(
                            cx.listener(|s, _, w, cx| s.change_panel(Panel::Settings, w, cx)),
                        ),
                    ),
            )
            .child(
                div()
                    .flex()
                    .flex_1()
                    .min_h_0()
                    .when(queue && width < px(860.), |d| d.flex_col())
                    .when(queue, |d| d.child(self.queue_panel(width < px(860.), cx)))
                    .when(left && !queue, |d| d.child(self.navigation(cx)))
                    .child(self.center(right, cx))
                    .when(right, |d| d.child(self.team(cx))),
            )
    }
}

#[path = "settings_view.rs"]
mod settings_view;
