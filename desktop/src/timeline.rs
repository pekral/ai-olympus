use super::{ACCENT, LINE, MUTED, SUCCESS, SURFACE};
use gpui::{prelude::*, *};
use serde_json::Value;
use std::time::{Duration, Instant};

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
    pub(crate) running_since: Option<Instant>,
    pub(crate) worked: Duration,
    pub(crate) last_activity: Option<Instant>,
}

#[derive(PartialEq)]
pub enum Message {
    Summary,
    Reply,
    Final,
}

pub enum Row {
    Tool { name: String, labels: Vec<String>, changed: Instant, time: String },
    User(String),
    Note(String),
    Agent {
        name: String,
        lead: bool,
        message: Message,
        time: String,
        text: String,
    },
}

impl Timeline {
    pub fn apply(&mut self, event: Value) {
        self.apply_at(event, Instant::now());
    }

    fn apply_at(&mut self, event: Value, now: Instant) {
        let field = |key: &str| event[key].as_str().unwrap_or_default().to_owned();
        let kind = event["type"].as_str().unwrap_or_default();
        if matches!(kind, "activity" | "agents" | "speaker" | "text" | "tool") && self.running_since.is_some() {
            self.last_activity = Some(now);
        }
        match kind {
            "open" => {
                self.running_since = Some(now);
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
            "ready" | "review_end" => {
                self.pause(now);
                if event["error"].is_null()
                    && let Some(Row::Agent { message, lead: true, .. }) = self.rows.iter_mut().rev()
                        .find(|row| matches!(row, Row::User(_) | Row::Agent { lead: true, .. } | Row::Tool { .. }))
                    && *message == Message::Reply
                {
                    *message = Message::Final;
                }
                self.ready = true;
                self.agents.clear();
                self.clear_prompt();
            }
            "agents" => {
                self.agents = serde_json::from_value(event["names"].clone()).unwrap_or_default()
            }
            "tool" => {
                let name = field("name");
                let label = field("text").split_whitespace().collect::<Vec<_>>().join(" ");
                let previous = self.rows.iter().enumerate().rev()
                    .take_while(|(_, row)| !matches!(row, Row::User(_)))
                    .find(|(_, row)| matches!(row, Row::Tool { name: owner, .. } if owner == &name))
                    .map(|(i, _)| i);
                let mut labels = match previous.map(|i| self.rows.remove(i)) {
                    Some(Row::Tool { labels, .. }) => labels,
                    _ => Vec::new(),
                };
                labels.retain(|old| old != &label);
                labels.insert(0, label);
                labels.truncate(8);
                self.rows.push(Row::Tool {
                    name, labels, changed: now,
                    time: chrono::Local::now().format("%H:%M").to_string(),
                });
            }
            "speaker" => self.rows.push(Row::Agent {
                name: field("name"),
                lead: event["lead"] == true,
                message: if event["progress"] == true {
                    Message::Summary
                } else {
                    Message::Reply
                },
                time: chrono::Local::now().format("%H:%M").to_string(),
                text: String::new(),
            }),
            "text" => {
                if let Some(Row::Agent { text, .. }) = self.rows.last_mut() {
                    text.push_str(&field("text"));
                }
            }
            "user" => {
                self.ready = false;
                if self.request == 0 {
                    self.running_since.get_or_insert(now);
                }
                self.rows.push(Row::User(field("text")));
            }
            "note" => self.rows.push(Row::Note(field("text"))),
            "prompt" => {
                self.pause(now);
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

    pub fn result_index(&self) -> Option<usize> {
        self.rows
            .iter()
            .rposition(|row| matches!(row, Row::User(_)) || row.is_final())
            .filter(|&i| self.rows[i].is_final())
    }

    pub fn elapsed(&self, now: Instant) -> u64 {
        (self.worked + self.running_since.map_or(Duration::ZERO, |start| now - start)).as_secs()
    }

    pub fn activity(&self, now: Instant) -> Option<(String, u32)> {
        let start = self.running_since?;
        let seconds = (now - self.last_activity.unwrap_or(start)).as_secs();
        Some(match (self.last_activity, seconds) {
            (_, 30..) => (format!("Bez nové aktivity · {seconds} s"), ACCENT),
            (None, _) => (format!("Čekám na první odezvu · {seconds} s"), MUTED),
            (_, 0..=2) => ("Aktivita právě teď".into(), SUCCESS),
            _ => (format!("Poslední aktivita před {seconds} s"), MUTED),
        })
    }

    fn pause(&mut self, now: Instant) {
        self.last_activity = None;
        if let Some(start) = self.running_since.take() {
            self.worked += now - start;
        }
    }

    pub fn answered(&mut self, now: Instant) {
        self.ready = false;
        self.clear_prompt();
        self.running_since.get_or_insert(now);
    }

    fn clear_prompt(&mut self) {
        self.approval = false;
        self.prompt.clear();
        self.request = 0;
    }

    pub fn waiting(&self) -> Option<&'static str> {
        if self.approval {
            Some("Čeká na schválení")
        } else if self.request != 0 || self.ready {
            Some("Čeká na vás")
        } else {
            None
        }
    }

    pub fn status(&self) -> String {
        if let Some(label) = self.waiting() {
            return format!("● {label}");
        }
        match self.agents.len() {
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
fn tool_label<'a>(
    labels: &'a [String], changed: Instant, running_since: Option<Instant>, now: Instant, query: &str,
) -> &'a str {
    if !query.is_empty() {
        return labels.iter().find(|label| label.to_lowercase().contains(query)).unwrap_or(&labels[0]);
    }
    let age = now.saturating_duration_since(changed).as_secs();
    if running_since.is_some_and(|start| start <= changed) && age < 30 {
        return &labels[(age / 2) as usize % labels.len()];
    }
    &labels[0]
}

impl Row {
    pub fn is_final(&self) -> bool {
        matches!(self, Self::Agent { message: Message::Final, .. })
    }

    pub fn matches(&self, q: &str) -> bool {
        q.is_empty()
            || match self {
                Self::User(t) | Self::Note(t) => t.to_lowercase().contains(q),
                Self::Tool { name, labels, .. } => {
                    name.to_lowercase().contains(q) || labels.iter().any(|label| label.to_lowercase().contains(q))
                }
                Self::Agent { name, text, .. } => {
                    name.to_lowercase().contains(q) || text.to_lowercase().contains(q)
                }
            }
    }
    pub fn render(&self, running_since: Option<Instant>, now: Instant, query: &str) -> Div {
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
            Self::Tool { name, labels, changed, time } => div()
                .flex()
                .items_center()
                .gap(px(10.))
                .mb(px(8.))
                .px(px(12.))
                .py(px(8.))
                .rounded(px(7.))
                .bg(rgb(crate::PANEL))
                .text_size(px(14.))
                .child(div().flex_none().text_color(rgb(ACCENT)).child(">_  Nástroj"))
                .child(div().flex_none().text_color(rgb(MUTED)).child(name.clone()))
                .child(div().flex_1().min_w_0().truncate().child(
                    tool_label(labels, *changed, running_since, now, query).to_owned(),
                ))
                .child(minor.flex_none().child(time.clone())),
            Self::Agent {
                name,
                lead,
                message,
                time,
                text,
            } => {
                let (title, portrait, _) = agent(name);
                let (label, color) = match message {
                    Message::Summary => ("Shrnutí postupu", 0x9bc4ff),
                    Message::Reply => ("Zpráva", MUTED),
                    Message::Final => ("Finální odpověď", SUCCESS),
                };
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
                                    .child(div().text_size(px(14.)).text_color(rgb(color)).child(label))
                                    .child(minor.child(time.clone())),
                            )
                            .child(
                                div()
                                    .mt(px(6.))
                                    .when(*message == Message::Final, |d| {
                                        d.border_t_1().border_color(rgb(SUCCESS)).pt(px(12.))
                                    })
                                    .when(*message == Message::Summary, |d| {
                                        d.text_color(rgb(MUTED))
                                            .text_size(px(14.))
                                            .bg(rgb(crate::PANEL))
                                            .border_l_2()
                                            .border_color(rgb(color))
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
    use std::time::{Duration, Instant};

    #[test]
    fn tools_share_one_row_per_agent_and_turn() {
        let mut t = Timeline::default();
        let start = Instant::now();
        t.apply_at(json!({"type":"open","text":"Task"}), start);
        for (name, text) in [("A", "Read"), ("B", "Edit"), ("A", "Bash"), ("A", "Bash")] {
            t.apply_at(json!({"type":"tool", "name":name, "text":text}), start);
        }
        assert_eq!(t.rows.len(), 3);
        assert!(t.rows[1].matches("edit"));
        assert!(t.rows[2].matches("read"));
        let Row::Tool { labels, .. } = &t.rows[2] else { panic!() };
        let at = |s, running, query| super::tool_label(labels, start, running, start + Duration::from_secs(s), query);
        assert_eq!(at(0, Some(start), ""), "Bash");
        assert_eq!(at(2, Some(start), ""), "Read");
        assert_eq!(at(4, Some(start), ""), "Bash");
        assert_eq!(at(30, Some(start), ""), "Bash");
        assert_eq!(at(2, None, ""), "Bash");
        assert_eq!(at(0, None, "read"), "Read");
        t.apply(json!({"type":"ready"}));
        t.apply(json!({"type":"user","text":"Next"}));
        t.apply(json!({"type":"tool","name":"A","text":"Write"}));
        assert_eq!(t.rows.len(), 5);
    }

    #[test]
    fn tools_and_summaries_do_not_become_final_answers() {
        let mut t = Timeline::default();
        for event in [
            json!({"type":"open","text":"Task"}),
            json!({"type":"speaker","lead":true,"progress":true}),
            json!({"type":"text","text":"Checking"}),
            json!({"type":"tool","name":"Krang","text":"Bash"}),
            json!({"type":"speaker","lead":true}),
            json!({"type":"text","text":"Done"}),
            json!({"type":"ready"}),
        ] {
            t.apply(event);
        }
        assert_eq!(t.rows.len(), 4);
        assert!(t.rows[2].matches("bash"));
        assert_eq!(t.result_index(), Some(3));
        t.apply(json!({"type":"user","text":"Next"}));
        t.apply(json!({"type":"tool","name":"Krang","text":"Read"}));
        t.apply(json!({"type":"review_end","error":"Failed"}));
        assert_eq!(t.result_index(), None);
        assert_eq!(t.rows.iter().filter(|r| r.is_final()).count(), 1);
    }

    #[test]
    fn activity_expires_until_the_agent_reports_progress_again() {
        let mut t = Timeline::default();
        let start = Instant::now();
        let at = |s| start + Duration::from_secs(s);
        t.apply_at(json!({"type":"open","text":"Task"}), start);
        assert_eq!(t.activity(at(1)).unwrap().0, "Čekám na první odezvu · 1 s");
        t.apply_at(json!({"type":"activity"}), at(2));
        assert_eq!(t.activity(at(2)).unwrap().0, "Aktivita právě teď");
        t.apply_at(json!({"type":"user","text":"Status?"}), at(31));
        assert_eq!(t.activity(at(32)).unwrap().0, "Bez nové aktivity · 30 s");
        t.apply_at(json!({"type":"speaker","name":"Krang"}), at(35));
        t.apply_at(json!({"type":"text","text":"OK"}), at(40));
        assert_eq!(t.activity(at(46)).unwrap().0, "Poslední aktivita před 6 s");
        t.apply_at(json!({"type":"prompt","id":9}), at(48));
        assert!(t.activity(at(49)).is_none());
        t.answered(at(50));
        assert_eq!(t.activity(at(51)).unwrap().0, "Čekám na první odezvu · 1 s");
        t.apply_at(json!({"type":"ready"}), at(52));
        assert!(t.activity(at(60)).is_none());
    }

    #[test]
    fn only_agent_work_counts_across_questions_and_followups() {
        let mut t = Timeline::default();
        let start = Instant::now();
        let at = |s| start + Duration::from_secs(s);
        t.apply_at(json!({"type":"open","text":"Task"}), start);
        t.apply_at(json!({"type":"prompt","id":1,"text":"Which?"}), at(3));
        assert_eq!(t.status(), "● Čeká na vás");
        assert_eq!(t.elapsed(at(63)), 3);
        t.answered(at(63));
        t.apply_at(json!({"type":"user","text":"More context"}), at(65));
        t.apply_at(json!({"type":"ready"}), at(70));
        assert_eq!(t.status(), "● Čeká na vás");
        assert_eq!(t.elapsed(at(120)), 10);
        t.apply_at(json!({"type":"user","text":"Next"}), at(120));
        assert_eq!(t.elapsed(at(125)), 15);
        assert!(!t.ready);
    }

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
        assert_eq!(t.status(), "● Čeká na schválení");
        assert!(t.approval);
        assert_eq!(t.request, 5);
        t.answered(Instant::now());
        assert!(t.status().contains("2 agenti"));
        assert_eq!(t.request, 0);
        assert!(!t.approval);
    }
}
