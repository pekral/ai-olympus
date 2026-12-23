use super::*;
use settings::{Control::*, FIELDS};

impl Cockpit {
    fn choose_setting(
        &self,
        i: usize,
        option: usize,
        label: impl IntoElement,
        value: Value,
        selected: bool,
        cx: &mut Context<Self>,
    ) -> Stateful<Div> {
        row()
            .id(("option", i * 10 + option))
            .cursor_pointer()
            .px(px(11.))
            .py(px(5.))
            .rounded(px(8.))
            .text_size(px(14.))
            .bg(rgb(if selected { SELECTED } else { SURFACE }))
            .when(selected, |d| d.text_color(rgb(ACCENT)))
            .hover(|d| d.bg(rgb(0x453123)))
            .child(label)
            .on_click(cx.listener(move |s, _, _, cx| {
                if let Some(form) = &mut s.workspace.form {
                    form.draft[i] = value.clone();
                    cx.notify();
                }
            }))
    }

    fn setting_row(&self, i: usize, form: &settings::Form, cx: &mut Context<Self>) -> Div {
        let field = &FIELDS[i];
        let value = &form.draft[i];
        let controls = match field.3 {
            Switch(default) => {
                let on = value.as_bool().unwrap_or(default);
                row().child(self.choose_setting(
                    i,
                    0,
                    if on { "✓  Zapnuto" } else { "Vypnuto" },
                    json!(!on),
                    on,
                    cx,
                ))
            }
            Count(min, max, default) => {
                let num = value.as_u64().unwrap_or(default).clamp(min, max);
                row()
                    .child(self.choose_setting(
                        i,
                        0,
                        "−",
                        json!(num.saturating_sub(1).max(min)),
                        false,
                        cx,
                    ))
                    .child(div().min_w(px(26.)).text_center().child(
                        if value.is_null()
                            && matches!(field.0, "parallel.max-units" | "review.max-iterations")
                        {
                            "2–3".into()
                        } else {
                            num.to_string()
                        },
                    ))
                    .child(self.choose_setting(i, 1, "＋", json!((num + 1).min(max)), false, cx))
            }
            Options(items) => row()
                .flex_wrap()
                .gap(px(5.))
                .children(items.iter().enumerate().map(|(n, (v, label))| {
                    self.choose_setting(
                        i,
                        n,
                        *label,
                        json!(v),
                        value.as_str() == Some(*v)
                            || (value.is_null()
                                && matches!(
                                    (field.0, *v),
                                    ("voice", "relaxed")
                                        | ("review.blocking-threshold", "critical")
                                )),
                        cx,
                    )
                }))
                .when(
                    value
                        .as_str()
                        .is_some_and(|s| !items.iter().any(|(v, _)| *v == s)),
                    |d| d.child(small().child("Vlastní volba")),
                ),
            Text(_) => row().child(
                div()
                    .flex_1()
                    .min_w_0()
                    .child(Input::new(form.inputs[i].as_ref().unwrap())),
            ),
        };
        let narrow = matches!(field.3, Switch(_) | Count(..));
        column()
            .py(px(15.))
            .gap(px(7.))
            .border_b_1()
            .border_color(rgb(LINE))
            .child(
                row()
                    .child(div().flex_1().font_weight(FontWeight::BOLD).child(field.1))
                    .when(!matches!(field.3, Text(_)), |d| {
                        d.child(if value.is_null() {
                            small()
                                .text_size(px(12.))
                                .child("Výchozí")
                                .into_any_element()
                        } else {
                            self.choose_setting(i, 9, "Obnovit výchozí", Value::Null, false, cx)
                                .into_any_element()
                        })
                    }),
            )
            .child(
                row()
                    .when(!narrow, |d| d.flex_col().items_start())
                    .child(small().when(narrow, |d| d.flex_1()).child(field.2))
                    .child(controls.when(!narrow, |d| d.w_full())),
            )
    }
    pub(super) fn settings_view(&self, cx: &mut Context<Self>) -> Div {
        let form = self.workspace.form.as_ref().unwrap();
        let base = column().flex_1().p(px(24.)).gap(px(12.)).child(
            row()
                .justify_between()
                .child(heading().child("Nastavení projektu"))
                .child(
                    button("cancel-settings", "Zrušit   Esc")
                        .on_click(cx.listener(|s, _, w, cx| s.change_panel(Panel::Feed, w, cx))),
                ),
        );
        let Ok(document) = &form.document else {
            return base.child(toast::notice(
                Kind::Error,
                *form.document.as_ref().err().unwrap(),
            ));
        };
        let mut sections = div()
            .id(("settings-tab", form.tab))
            .flex_1()
            .min_h_0()
            .overflow_y_scroll();
        for &(name, keys) in settings::TABS[form.tab].1 {
            sections = sections.child(heading().mt(px(16.)).mb(px(8.)).text_size(px(17.)).child(
                if name == "Jira" {
                    menu::service("jira", name).into_any_element()
                } else {
                    name.into_any_element()
                },
            ));
            for &key in keys {
                let i = FIELDS.iter().position(|f| f.0 == key).unwrap();
                sections = sections.child(self.setting_row(i, form, cx));
            }
        }
        let base = base.child(
            row()
                .flex_wrap()
                .children(settings::TABS.iter().enumerate().map(|(i, tab)| {
                    button(tab.0, tab.0)
                        .when(form.tab == i, |d| {
                            d.bg(rgb(SELECTED)).text_color(rgb(ACCENT))
                        })
                        .on_click(cx.listener(move |s, _, w, cx| {
                            if tab.0 == "MCP" {
                                s.load_mcp(w, cx)
                            }
                            if let Some(form) = &mut s.workspace.form {
                                form.tab = i;
                                cx.notify();
                            }
                        }))
                })),
        );
        if settings::TABS[form.tab].0 == "MCP" {
            return base.child(self.mcp_view(cx));
        }
        base.child(sections.when(form.tab == settings::TABS.len() - 1, |d| {
            d.child(heading().mt(px(24.)).child("Technická nastavení"))
                .child(small().child(
                    "Při ukládání zůstanou tato pravidla zachována. Citlivé údaje jsou skryté.",
                ))
                .children(
                    [
                        ("pr-gate", "Automatické opravy"),
                        ("fast-checks", "Rychlé kontroly"),
                        ("gate", "Úplné kontroly"),
                        ("gate-fresh", "Vždy opakované kontroly"),
                        ("history-exposure.allow", "Výjimky auditu historie"),
                        ("env", "Chráněné proměnné"),
                        ("risk.critical-paths", "Citlivá místa"),
                        ("risk.bulk-calls", "Hromadné operace"),
                        ("validation.executables", "Povolené nástroje"),
                        ("bug.labels", "Štítky chyb"),
                        ("coverage.command", "Měření pokrytí testy"),
                        ("gate-evidence", "Ukládání výsledků"),
                    ]
                    .into_iter()
                    .filter_map(|(key, label)| {
                        let v = document.value(key);
                        if v.is_null() {
                            return None;
                        }
                        let count = match v {
                            Value::Object(map) => map.len().to_string(),
                            Value::Array(items) => items.len().to_string(),
                            _ => "Nastaveno".into(),
                        };
                        Some(
                            row()
                                .py(px(9.))
                                .justify_between()
                                .child(label)
                                .child(small().child(count)),
                        )
                    }),
                )
        }))
        .child(
            row()
                .child(
                    small()
                        .flex_1()
                        .text_size(px(13.))
                        .child("Uloží nastavení projektu. Servery MCP se ukládají samostatně."),
                )
                .child(
                    action("save-settings", "Uložit změny").on_click(cx.listener(|s, _, w, cx| {
                        let Some(form) = &s.workspace.form else {
                            return;
                        };
                        match form.save(cx) {
                            Ok(saved) => {
                                s.change_panel(Panel::Feed, w, cx);
                                if saved {
                                    if s.task_page() {
                                        s.select(0, w, cx);
                                    }
                                    s.flash(Kind::Success, "Nastavení projektu bylo uloženo.", cx)
                                } else {
                                    s.flash(Kind::Info, "Nastavení se nezměnilo.", cx)
                                }
                            }
                            Err(e) => s.flash(Kind::Error, e, cx),
                        }
                    })),
                ),
        )
    }
}
