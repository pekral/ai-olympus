// Display provider Markdown as inert native elements. Never load embedded files or URLs.
use super::{ACCENT, LINE, SURFACE};
use gpui::{prelude::*, *};
use markdown::{ParseOptions, mdast::Node, to_mdast};
use std::ops::Range;

#[derive(Default)]
struct Inline {
    text: String,
    spans: Vec<(Range<usize>, HighlightStyle)>,
}
impl Inline {
    fn append(&mut self, node: &Node, mut style: HighlightStyle) {
        match node {
            Node::Strong(_) => style.font_weight = Some(FontWeight::BOLD),
            Node::Emphasis(_) => style.font_style = Some(FontStyle::Italic),
            Node::InlineCode(_) => {
                style.color = Some(rgb(ACCENT).into());
                style.background_color = Some(rgb(SURFACE).into());
            }
            Node::Delete(_) => style.strikethrough = Some(Default::default()),
            Node::Link(_) | Node::LinkReference(_) => style.underline = Some(Default::default()),
            _ => {}
        }
        if let Some(children) = node.children() {
            for child in children {
                self.append(child, style)
            }
        } else {
            let start = self.text.len();
            match node {
                Node::Break(_) => self.text.push('\n'),
                Node::Image(i) => self.text.push_str(&i.alt),
                Node::ImageReference(i) => self.text.push_str(&i.alt),
                _ => self.text.push_str(&node.to_string()),
            }
            if self.text.len() > start && style != HighlightStyle::default() {
                self.spans.push((start..self.text.len(), style));
            }
        }
    }
}

fn block(node: &Node) -> Div {
    let base = div().min_w_0();
    let children = node.children().map(Vec::as_slice).unwrap_or_default();
    match node {
        Node::Root(_) | Node::ListItem(_) | Node::Blockquote(_) => base
            .flex()
            .flex_col()
            .gap(px(7.))
            .when(matches!(node, Node::Blockquote(_)), |d| {
                d.border_l_2().border_color(rgb(LINE)).pl(px(12.))
            })
            .children(
                children
                    .iter()
                    .filter(|n| !matches!(n, Node::Definition(_)))
                    .map(block),
            ),
        Node::List(list) => {
            base.flex()
                .flex_col()
                .gap(px(4.))
                .children(children.iter().enumerate().map(|(i, item)| {
                    let marker = match item {
                        Node::ListItem(it) if it.checked.is_some() => if it.checked == Some(true) {
                            "☑"
                        } else {
                            "☐"
                        }
                        .to_owned(),
                        _ if list.ordered => format!("{}.", list.start.unwrap_or(1) as usize + i),
                        _ => "•".into(),
                    };
                    div()
                        .flex()
                        .gap(px(9.))
                        .child(div().text_color(rgb(ACCENT)).child(marker))
                        .child(block(item).flex_1())
                }))
        }
        Node::Table(_) => base.children(children.iter().enumerate().map(|(i, r)| {
            block(r).when(i == 0, |d| d.font_weight(FontWeight::BOLD).bg(rgb(SURFACE)))
        })),
        Node::TableRow(_) => base
            .flex()
            .border_b_1()
            .border_color(rgb(LINE))
            .children(children.iter().map(|cell| block(cell).flex_1().p(px(5.)))),
        Node::Code(code) => crate::code::render(&code.value, code.lang.as_deref()),
        Node::Html(html) => crate::code::render(&html.value, None),
        Node::ThematicBreak(_) => base.h(px(1.)).bg(rgb(LINE)),
        _ => {
            let mut inline = Inline::default();
            inline.append(node, Default::default());
            base.when_some(
                if let Node::Heading(h) = node {
                    Some(h.depth)
                } else {
                    None
                },
                |d, level| {
                    d.font_weight(FontWeight::BOLD)
                        .text_size(px(23. - level.min(5) as f32))
                        .line_height(px(28.))
                },
            )
            .child(StyledText::new(inline.text).with_highlights(inline.spans))
        }
    }
}

pub fn render(text: &str) -> Div {
    if let Some(lang) = crate::code::detect(text) {
        return crate::code::render(text, Some(lang));
    }
    match to_mdast(text, &ParseOptions::gfm()) {
        Ok(root) => block(&root),
        Err(_) => div().child(text.to_owned()),
    }
}

#[cfg(test)]
mod tests {
    use super::{Inline, Node, ParseOptions, render, to_mdast};
    #[test]
    fn markdown_reassembles_across_chunks() {
        let mut text = String::from("## Výsledek\n\n**Čá");
        let _ = render(&text);
        text.push_str("st** a `kód`\n\n- jedna\n- dvě\n\n```rs\n42\n```");
        let root = to_mdast(&text, &ParseOptions::gfm()).unwrap();
        let nodes = root.children().unwrap();
        assert!(matches!(
            &nodes[..],
            [
                Node::Heading(_),
                Node::Paragraph(_),
                Node::List(_),
                Node::Code(_)
            ]
        ));
        let mut inline = Inline::default();
        inline.append(&nodes[1], Default::default());
        assert_eq!(inline.text, "Část a kód");
        assert_eq!(&inline.text[inline.spans[0].0.clone()], "Část");
        assert_eq!(inline.spans.len(), 2);
    }
}
