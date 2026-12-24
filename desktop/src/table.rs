use super::*;

pub fn badge(count: impl ToString) -> Div {
    div()
        .flex_none()
        .rounded_full()
        .px(px(9.))
        .py(px(2.))
        .bg(rgb(SELECTED))
        .text_color(rgb(ACCENT))
        .text_size(px(13.))
        .line_height(px(18.))
        .font_weight(FontWeight::BOLD)
        .child(count.to_string())
}
pub fn cells(fields: &[(&str, f32)], header: bool) -> Div {
    row_cells(fields, header, false)
}

pub fn catalog_entry(name: &str, category: &str, description: &str) -> Div {
    row_cells(
        &[(name, 218.), (category, 106.), (description, 0.)],
        false,
        true,
    )
}

fn row_cells(fields: &[(&str, f32)], header: bool, catalog: bool) -> Div {
    div()
        .flex()
        .items_center()
        .gap(px(12.))
        .px(px(12.))
        .py(px(10.))
        .border_b_1()
        .border_color(rgb(LINE))
        .when(header, |d| {
            d.bg(rgb(SURFACE))
                .font_weight(FontWeight::BOLD)
                .text_color(rgb(MUTED))
        })
        .text_size(px(if header { 13. } else { 15. }))
        .line_height(px(20.))
        .children(fields.iter().map(|(value, width)| {
            div()
                .min_w_0()
                .when(*width == 0., |d| d.flex_1())
                .when(*width > 0., |d| d.w(px(*width)).flex_none())
                .when_else(
                    catalog && *width == 0.,
                    |d| d.child(rich_text::render(value)),
                    |d| d.child(value.to_string()),
                )
        }))
}
pub fn report(detail: &str) -> Div {
    let mut rows = div()
        .flex()
        .flex_col()
        .child(cells(&[("Položka", 175.), ("Hodnota", 0.)], true));
    for line in detail.lines().filter(|l| !l.trim().is_empty()) {
        if let Ok(Value::Object(mut map)) = serde_json::from_str(line) {
            let key = ["slug", "name", "id", "path"]
                .into_iter()
                .find_map(|k| map.remove(k))
                .unwrap_or_default();
            let data = map
                .iter()
                .filter(|(_, v)| !v.is_null())
                .map(|(k, v)| {
                    let label = match k.as_str() {
                        "offered" => "Nabídnuto",
                        "used" => "Použito",
                        "last_used" => "Naposledy použito",
                        "last_offered" => "Naposledy nabídnuto",
                        other => other,
                    };
                    format!(
                        "{label}  {}",
                        v.as_str()
                            .map(String::from)
                            .unwrap_or_else(|| v.to_string())
                    )
                })
                .collect::<Vec<_>>()
                .join("   ·   ");
            rows = rows.child(cells(
                &[(key.as_str().unwrap_or("Záznam"), 175.), (&data, 0.)],
                false,
            ));
        } else {
            let line = line.trim();
            let (key, value) = line
                .split_once("   ·   ")
                .or_else(|| line.split_once("  "))
                .unwrap_or(("Informace", line));
            rows = rows.child(cells(&[(key, 175.), (value.trim(), 0.)], false));
        }
    }
    rows
}

pub fn labels(item: &Value) -> Div {
    let labels = item["labels"]
        .as_array()
        .into_iter()
        .flatten()
        .filter_map(Value::as_str);
    div()
        .flex()
        .flex_wrap()
        .gap(px(5.))
        .when(
            item["labels"].as_array().is_some_and(|l| !l.is_empty()),
            |d| d.mt(px(6.)),
        )
        .children(labels.map(|label| badge(label).max_w_full().whitespace_normal()))
}

pub fn github_link(id: String, text: String, url: &str) -> Div {
    let url = url.to_owned();
    if !cockpit_core::github_link(&url) {
        return div().child(text);
    }
    div().child(
        div()
            .id(SharedString::from(id))
            .cursor_pointer()
            .text_color(rgb(ACCENT))
            .hover(|d| d.underline())
            .child(text)
            .on_click(move |_, _, cx| cx.open_url(&url)),
    )
}

fn pull_status(pr: &Value) -> (&'static str, u32) {
    match pr["state"].as_str() {
        Some("MERGED") => ("✓ Sloučeno", 0xc49bff),
        Some("CLOSED") => ("× Zavřeno", 0xff8585),
        Some("OPEN") if pr["draft"] == true => ("Návrh", MUTED),
        Some("OPEN") => ("Otevřeno", SUCCESS),
        _ => ("Stav neznámý", MUTED),
    }
}

pub fn pull_row(id: String, pr: &Value) -> Div {
    let url = pr["url"].as_str().unwrap_or_default();
    let number = url.rsplit('/').next().unwrap_or_default();
    let title = pr["title"].as_str().unwrap_or("Otevřít na GitHubu");
    let (state, color) = pull_status(pr);
    div()
        .ml(px(12.))
        .mt(px(10.))
        .pl(px(12.))
        .border_l_2()
        .border_color(rgb(color))
        .child(
            div()
                .flex()
                .flex_wrap()
                .gap(px(7.))
                .items_center()
                .child(badge(state).bg(rgb(SURFACE)).text_color(rgb(color)))
                .child(github_link(id, format!("PR #{number}  {title} ↗"), url).min_w_0()),
        )
        .child(labels(pr))
}

#[cfg(test)]
mod tests {
    use super::pull_status;
    use serde_json::json;
    #[test]
    fn closed_pulls_are_distinct_from_merged_and_open_pulls() {
        assert_eq!(
            pull_status(&json!({"state":"CLOSED","draft":true})).0,
            "× Zavřeno"
        );
        assert_eq!(pull_status(&json!({"state":"MERGED"})).0, "✓ Sloučeno");
        assert_eq!(
            pull_status(&json!({"state":"OPEN","draft":true})).0,
            "Návrh"
        );
        assert_eq!(pull_status(&json!({"state":"OPEN"})).0, "Otevřeno");
    }
}
