use super::{GREEN, LINE, MUTED, ORANGE};
use gpui::{prelude::*, *};
use serde_json::Value;

#[derive(Default)]
pub struct Timeline {
    pub session: String,
    pub directory: String,
    pub rows: Vec<Row>,
    pub request: u64,
    pub prompt: String,
    pub approval: bool,
    agents: Vec<String>,
}

pub enum Row {
    User(String),
    Note(String),
    Agent {
        name: String,
        lead: bool,
        time: String,
        text: String,
    },
}

impl Timeline {
    pub fn apply(&mut self, event: Value) {
        let field = |key: &str| event[key].as_str().unwrap_or_default().to_owned();
        match event["type"].as_str().unwrap_or_default() {
            "open" => {
                self.directory = field("directory");
                self.session = format!("{}  /  {}", field("project"), field("session"));
                self.rows.push(Row::User(field("text")));
            }
            "agents" => {
                self.agents = serde_json::from_value(event["names"].clone()).unwrap_or_default()
            }
            "speaker" => self.rows.push(Row::Agent {
                name: field("name"),
                lead: event["lead"] == true,
                time: chrono::Local::now().format("%H:%M").to_string(),
                text: String::new(),
            }),
            "text" => {
                if let Some(Row::Agent { text, .. }) = self.rows.last_mut() {
                    text.push_str(&field("text"));
                }
            }
            "user" => self.rows.push(Row::User(field("text"))),
            "note" => self.rows.push(Row::Note(field("text"))),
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
            0 if self.request > 0 => "● Čekám na odpověď".into(),
            0 => "● Hlavní relace".into(),
            1 => format!("● Pracuje {}", self.agents[0]),
            n @ 2..=4 => format!("●  {n} agenti pracují"),
            n => format!("●  {n} agentů pracuje"),
        }
    }
}

fn role(key: &str) -> Option<&'static str> {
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

impl Row {
    pub fn render(&self, compact: bool) -> Div {
        let gutter = if compact { 72. } else { 95. };
        let row = div().flex().px(px(4.)).pt(px(30.));
        let label = div().w(px(gutter)).flex_none();
        let minor = div()
            .text_color(rgb(MUTED))
            .text_size(px(if compact { 14. } else { 18. }));
        match self {
            Self::User(text) => row
                .pb(px(19.))
                .border_b_1()
                .border_color(rgb(LINE))
                .child(
                    label
                        .text_color(rgb(MUTED))
                        .font_weight(FontWeight::BOLD)
                        .child("Vy"),
                )
                .child(div().min_w_0().flex_1().child(text.clone())),
            Self::Note(text) => minor.ml(px(gutter + 4.)).mt(px(7.)).child(text.clone()),
            Self::Agent {
                name,
                lead,
                time,
                text,
            } => {
                let key = name
                    .rsplit('/')
                    .next()
                    .unwrap_or_default()
                    .split(" #")
                    .next()
                    .unwrap_or_default()
                    .to_lowercase();
                let color = if *lead {
                    ORANGE
                } else if key == "donatello" {
                    GREEN
                } else {
                    0x8ec6ff
                };
                let role = role(&key);
                let mut title = name.clone();
                if let Some(first) = title.get_mut(0..1) {
                    first.make_ascii_uppercase();
                }
                row.min_h(px(121.))
                    .pr(px(11.))
                    .child(label.when(role.is_some(), |d| {
                        let path = std::path::PathBuf::from(
                            std::env::args_os().nth(1).unwrap_or_else(|| {
                                concat!(env!("CARGO_MANIFEST_DIR"), "/../assets/agents/thumbnails")
                                    .into()
                            }),
                        )
                        .join(format!("{key}.png"));
                        d.child(img(path).size(px(if compact { 54. } else { 72. })))
                    }))
                    .child(
                        div()
                            .flex_1()
                            .min_w_0()
                            .child(
                                div()
                                    .flex()
                                    .items_center()
                                    .gap(px(21.))
                                    .child(
                                        div()
                                            .min_w(px(if compact { 120. } else { 173. }))
                                            .font_weight(FontWeight::BOLD)
                                            .text_color(rgb(color))
                                            .child(title),
                                    )
                                    .child(minor.flex_1().child(role.unwrap_or(if *lead {
                                        "Hlavní agent"
                                    } else {
                                        "Agent"
                                    })))
                                    .child(
                                        div()
                                            .text_size(px(17.))
                                            .text_color(rgb(MUTED))
                                            .child(time.clone()),
                                    ),
                            )
                            .child(div().mt(px(10.)).child(text.clone())),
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
