use super::confirmation::{card, frame, title};
use super::*;
use gpui_component::input::Input;

impl Cockpit {
    fn paste_review_link(&mut self, w: &mut Window, cx: &mut Context<Self>) {
        let Some(text) = cx
            .read_from_clipboard()
            .and_then(|item| item.text())
            .filter(|s| cockpit_core::valid_review_link(s.trim()))
        else {
            self.flash(
                Kind::Warning,
                "Ve schránce není platný odkaz na GitHub issue nebo pull request.",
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
        let direct=column().gap(px(22.)).when(!narrow,|d|d.w(px(372.)).flex_none())
          .child(card().child(heading().child("Mám odkaz")).child(small().child("Vložte adresu pull requestu nebo issue na GitHubu."))
            .child(input)
            .child(action("continue-link","Pokračovat   →").py(px(12.)).on_click(cx.listener(|s,_,_,cx|s.submit_link(cx)))))
          .child(column().px(px(12.)).gap(px(9.)).child(heading().child("Co bude následovat")).child(small().child("Nejdřív zkontrolujete zadání a projekt. Agent začne pracovat až po potvrzení.")));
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
                row()
                    .mb(px(8.))
                    .justify_between()
                    .child(heading().child(menu::service("github", "Otevřené issues")))
                    .when(total > 0, |d| {
                        d.child(small().child(format!("{total} celkem")))
                    }),
            )
            .when(total == 0, |d| d.child(small().child(detail.clone())))
            .children(
                self.options(cx)
                    .into_iter()
                    .filter(|(i, _)| Some(*i as u64) != next && Some(*i as u64) != previous)
                    .map(|(i, label)| {
                        let (number, text) =
                            label.split_once("    ").unwrap_or(("", label.as_str()));
                        row()
                            .id(("issue", i))
                            .cursor_pointer()
                            .border_1()
                            .border_color(rgb(
                                if self.cursor == i && self.input.read(cx).value().is_empty() {
                                    ACCENT
                                } else {
                                    LINE
                                },
                            ))
                            .rounded(px(10.))
                            .px(px(16.))
                            .py(px(14.))
                            .hover(|d| d.bg(rgb(SURFACE)))
                            .when(!number.is_empty(), |d| {
                                d.child(small().child(number.to_owned()))
                            })
                            .child(div().min_w_0().flex_1().child(text.to_owned()))
                            .child(small().child("›"))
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
            menu::service("github", repository),
            body,
            "review-scroll",
        )
    }
}
