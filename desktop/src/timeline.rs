use super::{ACCENT, LINE, MUTED, SURFACE};
use gpui::{prelude::*, *};
use serde_json::Value;

#[derive(Default)]
pub struct Timeline {
    pub lead: String,
    pub session: String,
    pub directory: String,
    pub rows: Vec<Row>,
    pub request: u64,
    pub prompt: String,
    pub approval: bool,
    pub agents: Vec<String>,
    pub ready: bool,
}

pub enum Row {
    User(String),
    Note(String),
    Agent {
        name: String,
        lead: bool,
        progress: bool,
        time: String,
        text: String,
    },
}

impl Timeline {
    pub fn apply(&mut self, event: Value) {
        let field = |key: &str| event[key].as_str().unwrap_or_default().to_owned();
        match event["type"].as_str().unwrap_or_default() {
            "open" => {
                self.lead = field("lead");
                self.session = event["text"]
                    .as_str()
                    .unwrap_or_default()
                    .lines()
                    .next()
                    .unwrap_or_default()
                    .chars()
                    .take(24)
                    .collect();
                if field("text").chars().count() > 24 {
                    self.session.push('…');
                }
                if self.session.trim().is_empty() {
                    self.session = self.lead.clone();
                }
                self.rows.push(Row::User(field("text")));
            }
            "ready" => self.ready = true,
            "agents" => {
                self.agents = serde_json::from_value(event["names"].clone()).unwrap_or_default()
            }
            "speaker" => self.rows.push(Row::Agent {
                name: field("name"),
                lead: event["lead"] == true,
                progress: event["progress"] == true,
                time: chrono::Local::now().format("%H:%M").to_string(),
                text: String::new(),
            }),
            "text" => {
                if let Some(Row::Agent { text, .. }) = self.rows.last_mut() {
                    text.push_str(&field("text"));
                }
            }
            "user" => self.rows.push(Row::User(field("text"))),
            "note" | "queue_resume" => self.rows.push(Row::Note(field("text"))),
            "prompt" => {
                self.request = event["id"].as_u64().unwrap_or_default();
                self.prompt = field("text");
                self.approval = event["approval"] == true;
            }
            _ => return,
        }
        if self.rows.len() > 500 {
            self.rows.drain(..50);
        }
    }

    pub fn clear_prompt(&mut self) {
        self.approval = false;
        self.prompt.clear();
        self.request = 0;
    }

    pub fn status(&self) -> String {
        match self.agents.len() {
            0 if self.ready || self.request > 0 => "● Čekám na odpověď".into(),
            0 => "● Hlavní relace".into(),
            1 => format!("● Pracuje {}", self.agents[0]),
            n @ 2..=4 => format!("●  {n} agenti pracují"),
            n => format!("●  {n} agentů pracuje"),
        }
    }
}

pub fn role(key: &str) -> Option<&'static str> {
    Some(match key {
        "krang" => "Koordinace",
        "leonardo" => "Kontrola kódu",
        "donatello" => "Implementace",
        "raphael" => "Testování",
        "april" => "Publikace",
        "michelangelo" => "Návrh",
        "splinter" => "Bezpečnost",
        "casey" => "Databáze",
        "baxter" => "Kontrola testů",
        _ => return None,
    })
}

pub fn agent(name: &str) -> (String, Div, &'static str) {
    let key = name
        .rsplit('/')
        .next()
        .unwrap_or_default()
        .split(" #")
        .next()
        .unwrap_or_default()
        .to_lowercase();
    let mut title = name.to_owned();
    if let Some(first) = title.get_mut(0..1) {
        first.make_ascii_uppercase();
    }
    let portrait = div()
        .flex_none()
        .size(px(40.))
        .rounded_full()
        .overflow_hidden()
        .bg(rgb(SURFACE))
        .flex()
        .items_center()
        .justify_center();
    let portrait = if role(&key).is_some() {
        portrait.child(img(crate::avatar(&key)).size_full())
    } else {
        portrait.child(title.chars().next().unwrap_or('?').to_string())
    };
    (title, portrait, role(&key).unwrap_or("Agent"))
}
impl Row {
    pub fn matches(&self, q: &str) -> bool {
        q.is_empty()
            || match self {
                Self::User(t) | Self::Note(t) => t.to_lowercase().contains(q),
                Self::Agent { name, text, .. } => {
                    name.to_lowercase().contains(q) || text.to_lowercase().contains(q)
                }
            }
    }
    pub fn render(&self) -> Div {
        let minor = div().text_color(rgb(MUTED)).text_size(px(14.));
        match self {
            Self::User(text) => div()
                .rounded(px(12.))
                .bg(rgb(SURFACE))
                .p(px(17.))
                .mb(px(24.))
                .child(minor.child("Vy"))
                .child(div().mt(px(4.)).child(crate::rich_text::render(text))),
            Self::Note(text) => minor.mb(px(16.)).child(crate::rich_text::render(text)),
            Self::Agent {
                name,
                lead,
                progress,
                time,
                text,
            } => {
                let (title, portrait, _) = agent(name);
                div()
                    .flex()
                    .gap(px(16.))
                    .child(
                        div()
                            .flex()
                            .flex_col()
                            .items_center()
                            .child(portrait)
                            .child(div().flex_1().w(px(1.)).bg(rgb(LINE))),
                    )
                    .child(
                        div()
                            .flex_1()
                            .min_w_0()
                            .pb(px(28.))
                            .child(
                                div()
                                    .flex()
                                    .gap(px(12.))
                                    .items_center()
                                    .child(
                                        div()
                                            .font_weight(FontWeight::BOLD)
                                            .when(*lead, |d| d.text_color(rgb(ACCENT)))
                                            .child(title),
                                    )
                                    .child(minor.child(format!(
                                        "{}   ·   {time}",
                                        if *progress { "Postup" } else { "Odpověď" }
                                    ))),
                            )
                            .child(
                                div()
                                    .mt(px(6.))
                                    .when(*progress, |d| {
                                        d.text_color(rgb(MUTED))
                                            .text_size(px(14.))
                                            .bg(rgb(crate::PANEL))
                                            .border_l_2()
                                            .border_color(rgb(ACCENT))
                                            .px(px(14.))
                                            .py(px(10.))
                                    })
                                    .child(crate::rich_text::render(text)),
                            ),
                    )
            }
        }
    }
}

#[cfg(test)]
mod tests {
    use super::{Row, Timeline};
    use serde_json::json;

    #[test]
    fn interleaved_stream_and_approval() {
        let mut t = Timeline::default();
        for event in [
            json!({"type":"agents","names":["leonardo","donatello"]}),
            json!({"type":"speaker","name":"leonardo"}),
            json!({"type":"text","text":"Hel"}),
            json!({"type":"text","text":"lo!"}),
            json!({"type":"speaker","name":"donatello"}),
            json!({"type":"text","text":"Test"}),
            json!({"type":"prompt","approval":true,"id":5,"text":"Approve?"}),
        ] {
            t.apply(event);
        }
        assert!(matches!(&t.rows[0],Row::Agent{text,..} if text=="Hello!"));
        assert!(matches!(&t.rows[1],Row::Agent{text,..} if text=="Test"));
        assert!(t.status().contains("2 agenti"));
        assert!(t.approval);
        assert_eq!(t.request, 5);
        t.clear_prompt();
        assert_eq!(t.request, 0);
        assert!(!t.approval);
    }
}
