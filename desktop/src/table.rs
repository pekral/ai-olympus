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
                .child(value.to_string())
        }))
}
pub fn ticket(label: &str) -> Div {
    let (key, title) = label.split_once("    ").unwrap_or(("", label));
    cells(&[(key, 82.), (title, 0.)], false)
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
