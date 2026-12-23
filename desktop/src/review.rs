use super::confirmation::{card, frame, title};
use super::*;
use gpui_component::input::Input;

impl Cockpit {
    pub(crate) fn enqueue(&mut self, label: String, url: String, cx: &mut Context<Self>) {
        if self.queue.iter().any(|(_, v)| v == &url) {
            self.flash(Kind::Info, "Položka už je ve frontě.", cx);
            return;
        }
        self.queue.push((label, url));
        cx.notify()
    }
    fn review_answer(&mut self, answer: String) {
        if let Some(id) = self.page["id"].as_u64() {
            let _ = self.answers.try_send((id, answer));
            self.page["id"] = Value::Null;
        }
    }
    fn review_queue(&self, cx: &mut Context<Self>) -> Div {
        let count = self.queue.len();
        card().gap(px(8.)).child(row().child(heading().child("Pořadí kontrol")).child(table::badge(count)))
        .when(count==0,|d|d.child(toast::notice(Kind::Info,"Přidejte položky kliknutím do tabulky nebo vložte odkaz. Každá kontrola poběží ve vlastní relaci.")))
        .when(count>0,|d|d.child(action("review-submit","Zkontrolovat zadání   →").on_click(cx.listener(|s,_,_,_|s.review_answer(format!("queue:{}",json!(s.queue)))))))
        .children(self.queue.iter().enumerate().map(|(i,(label,url))|{
            let title=if label==url{url.trim_start_matches("https://github.com/").to_string()}else{label.replace("    "," · ")};
            column().id(("queue",i)).border_b_1().border_color(rgb(LINE)).py(px(6.))
            .child(row().child(table::badge(i+1)).child(div().flex_1().min_w_0().child(title)))
            .child(row().justify_end()
             .when(i>0,|d|d.child(button("up","↑").on_click(cx.listener(move|s,_,_,cx|{s.queue.swap(i-1,i);cx.notify()}))))
             .when(i+1<count,|d|d.child(button("down","↓").on_click(cx.listener(move|s,_,_,cx|{s.queue.swap(i,i+1);cx.notify()}))))
             .child(button("remove","Odebrat").text_color(rgb(MUTED)).on_click(cx.listener(move|s,_,_,cx|{s.queue.remove(i);cx.notify()}))))
        }))
    }
    pub(crate) fn search_issues(&mut self, cx: &mut Context<Self>) {
        if let Some(id) = self.page["id"].as_u64() {
            let query = self.issue_search.read(cx).value();
            let _ = self
                .answers
                .try_send((id, format!("search:{}", query.trim())));
            self.page["id"] = Value::Null;
        }
    }
    fn paste_review_link(&mut self, w: &mut Window, cx: &mut Context<Self>) {
        let Some(text) = cx
            .read_from_clipboard()
            .and_then(|item| item.text())
            .filter(|s| cockpit_core::valid_review_link(s.trim()))
        else {
            self.flash(
                Kind::Warning,
                "Zkopírujte odkaz na GitHub PR, issue nebo úkol nastaveného projektu Jira.",
                cx,
            );
            return;
        };
        self.input.update(cx, |field, cx| {
            field.set_value(text.trim().to_owned(), w, cx);
            field.focus(w, cx)
        });
    }
    pub(crate) fn review_page(&self, w: &Window, cx: &mut Context<Self>) -> Div {
        let project = std::path::Path::new(&self.timeline.directory)
            .file_name()
            .unwrap_or_default()
            .to_string_lossy();
        let narrow = w.viewport_size().width < px(860.);
        let repository = self.page["repository"]
            .as_str()
            .filter(|s| !s.is_empty())
            .unwrap_or("GitHub");
        let detail = self.page["detail"].as_str().unwrap_or_default().to_string();
        let total = self.page["total"].as_u64().unwrap_or(0);
        let previous = self.page["previous"].as_u64();
        let next = self.page["next"].as_u64();
        let input = row()
            .rounded(px(9.))
            .bg(rgb(BACKGROUND))
            .border_1()
            .border_color(rgb(LINE))
            .p(px(8.))
            .child(
                div().min_w_0().flex_1().child(
                    Input::new(&self.input)
                        .appearance(false)
                        .font_family(FONT)
                        .text_size(px(15.)),
                ),
            )
            .child(
                button("paste-link", "Vložit")
                    .text_color(rgb(MUTED))
                    .on_click(cx.listener(|s, _, w, cx| s.paste_review_link(w, cx))),
            );
        let source = self.page["source"].as_str().unwrap_or("issues");
        let (icon, label) = match source {
            "jira" => ("jira", "Moje úkoly v Jiře"),
            "pr" => ("github", "Otevřené pull requesty"),
            _ => ("github", "Otevřené issues"),
        };
        let direct = column()
            .gap(px(22.))
            .when(!narrow, |d| d.w(px(372.)).flex_none())
            .child(
                card()
                    .child(heading().child("Mám odkaz"))
                    .child(small().child("Vložte odkaz na GitHub PR, issue nebo úkol z Jiry."))
                    .child(input)
                    .child(
                        button("continue-link", "Přidat do fronty   +")
                            .text_color(rgb(ACCENT))
                            .on_click(cx.listener(|s, _, w, cx| {
                                let count = s.queue.len();
                                s.submit_link(cx);
                                if s.queue.len() > count {
                                    s.input.update(cx, |field, cx| field.set_value("", w, cx))
                                }
                            })),
                    ),
            )
            .child(self.review_queue(cx));
        let page_button = |id, label, index: Option<u64>, cx: &mut Context<Self>| {
            button(id, label)
                .text_color(rgb(if index.is_some() { ACCENT } else { MUTED }))
                .when_some(index, |d, i| {
                    d.when(self.cursor == i as usize, |d| d.bg(rgb(SELECTED)))
                        .on_click(cx.listener(move |s, _, w, cx| s.select(i as usize, w, cx)))
                })
                .when(index.is_none(), |d| d.cursor_default().opacity(0.55))
        };
        let list = card()
            .gap(px(9.))
            .when(!narrow, |d| d.flex_1().min_w_0())
            .child(
                row().flex_wrap().children(
                    [
                        ("issues", "Issues"),
                        ("pr", "Pull requesty"),
                        ("jira", "Jira"),
                    ]
                    .into_iter()
                    .map(|(id, name)| {
                        button(id, name)
                            .when(id == source, |d| {
                                d.bg(rgb(SELECTED)).text_color(rgb(ACCENT))
                            })
                            .on_click(cx.listener(move |s, _, _, _| {
                                s.review_answer(format!("source:{id}"))
                            }))
                    }),
                ),
            )
            .child(
                row()
                    .my(px(8.))
                    .child(heading().min_w_0().child(menu::service(icon, label)))
                    .when(self.page["total"].is_number(), |d| {
                        d.child(table::badge(total))
                    }),
            )
            .child(
                row()
                    .rounded(px(9.))
                    .bg(rgb(BACKGROUND))
                    .border_1()
                    .border_color(rgb(LINE))
                    .p(px(8.))
                    .mb(px(6.))
                    .child(
                        div().min_w_0().flex_1().child(
                            Input::new(&self.issue_search)
                                .appearance(false)
                                .font_family(FONT)
                                .text_size(px(15.)),
                        ),
                    )
                    .when(!self.issue_search.read(cx).value().is_empty(), |d| {
                        d.child(
                            button("clear-query", "×").on_click(cx.listener(|s, _, w, cx| {
                                s.issue_search
                                    .update(cx, |field, cx| field.set_value("", w, cx))
                            })),
                        )
                    })
                    .child(
                        button("search-issues", "Hledat")
                            .text_color(rgb(ACCENT))
                            .on_click(cx.listener(|s, _, _, cx| s.search_issues(cx))),
                    ),
            )
            .when(total == 0, |d| {
                d.child(toast::notice(
                    if self.page["type"] == "issues" && self.page["total"].is_null() {
                        Kind::Error
                    } else {
                        Kind::Info
                    },
                    detail.clone(),
                ))
            })
            .when(total > 0, |d| {
                d.child(table::cells(
                    &[("Číslo", 82.), ("Název", 0.), ("Fronta", 54.)],
                    true,
                ))
            })
            .children(
                self.options(cx)
                    .into_iter()
                    .filter(|(i, _)| Some(*i as u64) != next && Some(*i as u64) != previous)
                    .map(|(i, label)| {
                        let (number, text) =
                            label.split_once("    ").unwrap_or(("", label.as_str()));
                        let position = self
                            .queue
                            .iter()
                            .position(|(_, url)| self.page["links"][i] == *url)
                            .map(|pos| format!("✓ {}", pos + 1))
                            .unwrap_or_else(|| "+".into());
                        table::cells(&[(number, 82.), (text, 0.), (&position, 54.)], false)
                            .id(("issue", i))
                            .cursor_pointer()
                            .when(i == self.cursor, |d| d.bg(rgb(SELECTED)))
                            .hover(|d| d.bg(rgb(SURFACE)))
                            .on_click(cx.listener(move |s, _, w, cx| s.select(i, w, cx)))
                    }),
            )
            .when(total > 0 || previous.is_some(), |d| {
                d.child(
                    row()
                        .mt(px(12.))
                        .justify_between()
                        .child(page_button("previous", "←  Předchozí", previous, cx))
                        .when(total > 0, |d| d.child(small().child(detail)))
                        .child(page_button("next", "Další   →", next, cx)),
                )
            });
        let body = column()
            .w_full()
            .max_w(px(1088.))
            .flex_none()
            .p(px(24.))
            .gap(px(22.))
            .child(
                row().justify_between().child(title("Kontrola PR")).child(
                    button("return-tasks", "←   Zpět na moje úkoly")
                        .text_color(rgb(MUTED))
                        .on_click(cx.listener(|s, _, _, _| s.back())),
                ),
            )
            .child(
                div()
                    .flex()
                    .gap(px(26.))
                    .when(narrow, |d| d.flex_col())
                    .when(!narrow, |d| d.items_start())
                    .child(list)
                    .child(direct),
            );
        frame(
            &project,
            menu::service(icon, repository),
            body,
            "review-scroll",
        )
    }
}

impl Cockpit {
    pub(super) fn queue_panel(&self, narrow: bool, cx: &mut Context<Self>) -> Div {
        let run = self.reviews.as_ref().unwrap();
        let done = run
            .items
            .iter()
            .filter(|item| item.state == reviews::State::Done)
            .count();
        column()
            .flex_none()
            .bg(rgb(PANEL))
            .border_color(rgb(LINE))
            .when(narrow, |d| d.h(px(190.)).border_b_1())
            .when(!narrow, |d| d.w(px(288.)).border_r_1())
            .p(px(14.))
            .gap(px(12.))
            .child(
                row()
                    .justify_between()
                    .child(heading().child("Fronta kontrol"))
                    .child(table::badge(format!("{done} / {}", run.items.len()))),
            )
            .child(
                column()
                    .flex_1()
                    .id("live-queue")
                    .track_scroll(&run.scroll)
                    .overflow_y_scroll()
                    .children(run.items.iter().enumerate().map(|(i, item)| {
                        let (status, color) = item.status();
                        let selected = i == run.selected;
                        let active = item.started.is_some();
                        column()
                            .id(("review-session", i))
                            .flex_none()
                            .p(px(12.))
                            .gap(px(6.))
                            .border_b_1()
                            .border_color(rgb(LINE))
                            .when(selected, |d| d.bg(rgb(SELECTED)).rounded(px(9.)))
                            .when(active, |d| {
                                d.cursor_pointer().hover(|s| s.bg(rgb(SURFACE))).on_click(
                                    cx.listener(move |s, _, w, cx| s.show_review(i, w, cx)),
                                )
                            })
                            .child(
                                row()
                                    .gap(px(8.))
                                    .child(small().child(format!("{}.", i + 1)))
                                    .child(
                                        small()
                                            .text_color(rgb(color))
                                            .font_weight(FontWeight::BOLD)
                                            .child(status),
                                    ),
                            )
                            .child(
                                div()
                                    .text_size(px(15.))
                                    .line_height(px(20.))
                                    .when(!active, |d| d.text_color(rgb(MUTED)))
                                    .child(item.title.clone()),
                            )
                    })),
            )
    }
}
