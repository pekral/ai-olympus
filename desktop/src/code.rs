use super::{LINE, MUTED, PANEL, TEXT};
use gpui::{prelude::*, *};
use regex::Regex;
use std::sync::LazyLock;

static TOKENS: LazyLock<Regex> = LazyLock::new(|| {
    Regex::new(r#"(?s:<!--.*?-->|/\*.*?\*/)|//[^\n]*|"(?:\\.|[^"\\])*"|'(?:\\.|[^'\\])*'|\$\w+|</?[\w:-]+|\b(?:fn|function|echo|class|public|private|return|const|let|var|if|else|use|namespace|new|true|false|null|async|await|import|from|def|for|in|while|match|struct|impl|SELECT|FROM|WHERE)\b|\b\d+(?:\.\d+)?\b"#).unwrap()
});

pub fn detect(text: &str) -> Option<&'static str> {
    let s = text.trim();
    if s.starts_with("<?php") {
        Some("php")
    } else if s.starts_with(['[', '{']) && serde_json::from_str::<serde_json::Value>(s).is_ok() {
        Some("json")
    } else if s.starts_with('<')
        && s.ends_with('>')
        && (s.contains("</") || s.ends_with("/>") || s.starts_with("<!DOCTYPE"))
    {
        Some("html")
    } else {
        None
    }
}

// Insert whitespace only. A JSON value round-trip could lose duplicate keys or number precision.
fn pretty_json(raw: &str) -> String {
    let mut result = String::new();
    let mut depth = 0usize;
    let mut quoted = false;
    let mut escape = false;
    for c in raw.chars() {
        if quoted {
            result.push(c);
            if !escape && c == '"' {
                quoted = false
            }
            escape = !escape && c == '\\';
            continue;
        }
        match c {
            '"' => {
                quoted = true;
                result.push(c);
            }
            '{' | '[' | ',' => {
                result.push(c);
                if c != ',' {
                    depth += 1
                }
                result.push('\n');
                result.push_str(&"  ".repeat(depth));
            }
            '}' | ']' => {
                depth = depth.saturating_sub(1);
                result.truncate(result.trim_end().len());
                if !result.ends_with(['[', '{']) {
                    result.push('\n');
                    result.push_str(&"  ".repeat(depth));
                }
                result.push(c);
            }
            ':' => result.push_str(": "),
            c if c.is_whitespace() => {}
            _ => result.push(c),
        }
    }
    result
}

pub fn render(raw: &str, lang: Option<&str>) -> Div {
    let lang = lang
        .filter(|v| !v.is_empty())
        .or_else(|| detect(raw))
        .unwrap_or("kód");
    let source = if lang.eq_ignore_ascii_case("json") && detect(raw) == Some("json") {
        pretty_json(raw)
    } else {
        raw.to_owned()
    };
    let spans = TOKENS.find_iter(&source).map(|token| {
        let color = match token.as_str().as_bytes()[0] {
            b'/' => MUTED,
            b'<' if token.as_str().starts_with("<!--") => MUTED,
            b'"' | b'\'' => 0x85d7a1,
            b'0'..=b'9' => 0xf5c580,
            b'$' => 0x94c9ff,
            _ => 0xfa9568,
        };
        (
            token.range(),
            HighlightStyle {
                color: Some(rgb(color).into()),
                ..Default::default()
            },
        )
    });
    let text = StyledText::new(source.clone()).with_highlights(spans);
    let font = if cfg!(target_os = "macos") {
        "Menlo"
    } else if cfg!(windows) {
        "Consolas"
    } else {
        "DejaVu Sans Mono"
    };
    div()
        .w_full()
        .min_w_0()
        .rounded(px(9.))
        .bg(rgb(PANEL))
        .border_1()
        .border_color(rgb(LINE))
        .child(
            div()
                .px(px(14.))
                .py(px(5.))
                .border_b_1()
                .border_color(rgb(LINE))
                .text_size(px(13.))
                .text_color(rgb(MUTED))
                .child(lang.to_uppercase()),
        )
        .child(
            div()
                .p(px(14.))
                .font_family(font)
                .text_color(rgb(TEXT))
                .text_size(px(14.))
                .line_height(px(22.))
                .child(text),
        )
}

#[cfg(test)]
mod tests {
    use super::{detect, pretty_json, render};
    #[test]
    fn code_is_inert_and_json_preserves_literals() {
        let raw = r#"{"n":1.2300,"n":2,"title":"č, \"{ok}\"","list":[{},true]}"#;
        assert_eq!(detect(raw), Some("json"));
        let formatted = pretty_json(raw);
        assert!(formatted.contains("\n  \"n\": 1.2300,\n  \"n\": 2,"));
        assert!(formatted.contains(r#""č, \"{ok}\"""#));
        assert!(formatted.contains("\n    {},"));
        assert_eq!(detect("<?php echo 'hi';"), Some("php"));
        assert_eq!(detect("<b>Příliš</b>"), Some("html"));
        assert_eq!(detect("[Odkaz](https://example.test)"), None);
        let _ = render("{\"n\":", Some("json"));
    }
}
