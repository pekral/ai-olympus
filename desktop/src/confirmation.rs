use super::*;

fn card() -> Div {
    column()
        .flex_none()
        .p(px(26.))
        .gap(px(20.))
        .rounded(px(16.))
        .border_1()
        .border_color(rgb(LINE))
        .bg(rgb(PANEL))
}
fn info(key: &'static str, value: &str) -> Div {
    row()
        .justify_between()
        .child(small().flex_none().child(key))
        .child(div().min_w_0().text_right().child(value.to_owned()))
}
fn title(value: &str) -> Div {
    heading()
        .text_size(px(28.))
        .line_height(px(37.))
        .child(value.to_owned())
}
fn steps(workflow: &str) -> &'static [&'static str] {
    match workflow {
        "prepare-issue-for-merge" => &[
            "Ověřit zadání a najít příčinu",
            "Upravit kód a spustit testy",
            "Připravit pull request ke kontrole",
        ],
        "report-code-review" => &[
            "Načíst zadání a související pull request",
            "Prověřit změny a testy",
            "Připravit výsledek kontroly",
        ],
        "do-it" => &["Vyhodnotit zadání", "Rozdělit práci a ověřit výsledek"],
        _ => &["Spustit vybraného agenta nebo postup podle zadání"],
    }
}

impl Cockpit {
    pub(crate) fn confirmation(&self, w: &Window, cx: &mut Context<Self>) -> Div {
        let field = |key: &str| self.page[key].as_str().unwrap_or_default();
        let workflow = field("workflow");
        let text = field("text");
        let (key, summary) = field("label").split_once("    ").unwrap_or(("", text));
        let project = std::path::Path::new(&self.timeline.directory)
            .file_name()
            .unwrap_or_default()
            .to_string_lossy();
        let issue = workflow == "prepare-issue-for-merge";
        let expanded = self.page["expanded"] == true;
        let left = card()
            .flex_1()
            .min_w_0()
            .child(div().text_color(rgb(ACCENT)).child(if key.is_empty() {
                workflow.to_owned().into_any_element()
            } else {
                menu::service(
                    if key.starts_with('#') {
                        "github"
                    } else {
                        "jira"
                    },
                    key,
                )
                .into_any_element()
            }))
            .child(title(if summary.is_empty() {
                workflow
            } else {
                summary
            }))
            .when(!key.is_empty(), |d| d.child(small().child(text.to_owned())))
            .child(div().h(px(1.)).bg(rgb(LINE)))
            .child(heading().child("Co agent udělá"))
            .children(steps(workflow).iter().enumerate().map(|(i, step)| {
                row()
                    .child(
                        div()
                            .flex_none()
                            .rounded_full()
                            .bg(rgb(SURFACE))
                            .size(px(30.))
                            .flex()
                            .items_center()
                            .justify_center()
                            .text_color(rgb(ACCENT))
                            .child((i + 1).to_string()),
                    )
                    .child(*step)
            }))
            .child(
                div()
                    .rounded(px(9.))
                    .bg(rgb(if issue { 0x10251e } else { SURFACE }))
                    .px(px(14.))
                    .py(px(11.))
                    .text_color(rgb(if issue { SUCCESS } else { TEXT }))
                    .child(field("notice").to_owned()),
            );
        let (lead, portrait, _) = agent(field("lead"));
        let narrow = w.viewport_size().width < px(860.);
        let right = card()
            .when(!narrow, |d| d.w(px(375.)))
            .child(heading().child("Kde poběží úkol"))
            .child(info("Projekt", &project))
            .child(info(
                "Větev",
                self.page["branch"].as_str().unwrap_or("Bez větve"),
            ))
            .child(info("Pracovní složka", "Aktuální"))
            .child(small().child(self.timeline.directory.clone()))
            .when(self.page["worktrees"] == false, |d| {
                d.child(small().child("Git worktrees jsou vypnuté."))
            })
            .child(div().h(px(1.)).bg(rgb(LINE)))
            .child(
                row().child(portrait).child(
                    column()
                        .child(heading().child(lead))
                        .child(small().child(field("provider").to_owned())),
                ),
            )
            .child(info(
                "Model",
                self.page["model"].as_str().unwrap_or("Výchozí"),
            ))
            .child(
                action("start-task", "Spustit úkol   →")
                    .py(px(14.))
                    .on_click(cx.listener(|s, _, w, cx| s.select(1, w, cx))),
            )
            .child(
                button(
                    "instructions",
                    if expanded {
                        "Skrýt celé zadání   ⌃"
                    } else {
                        "Zobrazit celé zadání   ⌄"
                    },
                )
                .text_color(rgb(MUTED))
                .on_click(cx.listener(move |s, _, _, cx| {
                    s.page["expanded"] = json!(!expanded);
                    cx.notify()
                })),
            );
        let body = column()
            .w_full()
            .max_w(px(1068.))
            .flex_none()
            .p(px(24.))
            .gap(px(24.))
            .child(
                div()
                    .id("return-tasks")
                    .cursor_pointer()
                    .text_color(rgb(MUTED))
                    .hover(|d| d.text_color(rgb(TEXT)))
                    .child("←   Zpět na moje úkoly")
                    .on_click(cx.listener(|s, _, _, _| s.back())),
            )
            .child(title("Zkontrolujte zadání před spuštěním"))
            .child(
                div()
                    .flex()
                    .gap(px(22.))
                    .when(narrow, |d| d.flex_col())
                    .when(!narrow, |d| d.items_start())
                    .child(left.when(narrow, |d| d.flex_none()))
                    .child(right),
            )
            .when(expanded, |d| {
                d.child(
                    card()
                        .child(heading().child("Pokyny pro agenta"))
                        .child(field("detail").to_owned()),
                )
            });
        column()
            .size_full()
            .child(
                row()
                    .flex_none()
                    .h(px(64.))
                    .bg(rgb(PANEL))
                    .pl(px(if cfg!(target_os = "macos") { 102. } else { 22. }))
                    .pr(px(28.))
                    .border_b_1()
                    .border_color(rgb(LINE))
                    .child(menu::logo(30., 1.))
                    .child(heading().child("Cockpit"))
                    .child(small().flex_1().truncate().child(format!("/   {project}")))
                    .child(small().child("Potvrzení úkolu")),
            )
            .child(
                div()
                    .id("confirm-scroll")
                    .flex_1()
                    .min_h_0()
                    .overflow_y_scroll()
                    .child(
                        div()
                            .min_h_full()
                            .flex()
                            .flex_col()
                            .items_center()
                            .justify_center()
                            .child(body),
                    ),
            )
    }
}
