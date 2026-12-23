use super::*;
use std::time::Instant;

#[derive(Clone, Copy, PartialEq, Eq, Debug)]
pub enum State {
    Waiting,
    Running,
    Done,
    Failed,
    Skipped,
}

pub struct Item {
    pub title: String,
    pub timeline: Timeline,
    pub state: State,
    pub resume: String,
    pub draft: SharedString,
    pub before_approval: Option<SharedString>,
    pub started: Option<Instant>,
    pub duration: Option<u64>,
    pub chatting: bool,
    pub resumable: bool,
}
impl Item {
    pub fn status(&self) -> (&'static str, u32) {
        if self.timeline.request != 0 {
            return ("Čeká na vás", ACCENT);
        }
        if self.chatting {
            return ("Odpovídá", 0x80bfff);
        }
        match self.state {
            State::Waiting => ("Čeká", MUTED),
            State::Running => ("Kontroluje se", ACCENT),
            State::Done => ("Hotovo", SUCCESS),
            State::Failed => ("Chyba", 0xff8894),
            State::Skipped => ("Nespuštěno", MUTED),
        }
    }
    pub fn writable(&self) -> bool {
        self.state == State::Running || self.resumable
    }
    pub fn elapsed(&self) -> u64 {
        self.duration
            .unwrap_or_else(|| self.started.map_or(0, |t| t.elapsed().as_secs()))
    }
}
pub struct Reviews {
    pub id: u64,
    pub selected: usize,
    pub current: usize,
    pub items: Vec<Item>,
    pub scroll: ScrollHandle,
}
impl Reviews {
    pub fn new(event: &Value) -> Self {
        let items = event["labels"]
            .as_array()
            .unwrap()
            .iter()
            .enumerate()
            .map(|(i, label)| {
                let url = event["links"][i].as_str().unwrap_or_default();
                let label = label.as_str().unwrap_or(url);
                let title = if label == url {
                    url.trim_start_matches("https://github.com/").to_owned()
                } else {
                    label.replace("    ", " · ")
                };
                Item {
                    title,
                    timeline: Timeline::default(),
                    state: State::Waiting,
                    resume: String::new(),
                    draft: SharedString::default(),
                    before_approval: None,
                    started: None,
                    duration: None,
                    chatting: false,
                    resumable: false,
                }
            })
            .collect();
        Self {
            id: event["id"].as_u64().unwrap(),
            selected: 0,
            scroll: ScrollHandle::new(),
            current: 0,
            items,
        }
    }
    pub fn apply(&mut self, index: usize, event: Value) {
        let item = &mut self.items[index];
        match event["type"].as_str() {
            Some("open") => {
                self.current = index;
                self.scroll.scroll_to_item(index);
                item.state = State::Running;
                item.started = Some(Instant::now());
                item.timeline.apply(event);
                item.timeline.session = item.title.clone();
            }
            Some("resume") => item.resume = event["text"].as_str().unwrap_or_default().into(),
            Some("review_end") => {
                item.timeline.ready = true;
                item.timeline.agents.clear();
                item.timeline.clear_prompt();
                item.chatting = false;
                item.resumable = event["resumable"] == true;
                let failed = event["error"].as_str();
                if let Some(error) = failed {
                    item.timeline.rows.push(timeline::Row::Note(error.into()))
                }
                if event["initial"] == true {
                    item.duration = Some(item.elapsed());
                    item.state = if failed.is_some() {
                        State::Failed
                    } else {
                        State::Done
                    };
                    if failed.is_some() {
                        for pending in &mut self.items[index + 1..] {
                            pending.state = State::Skipped
                        }
                    }
                }
            }
            Some("user") => {
                item.timeline.ready = false;
                item.chatting = item.state != State::Running;
                item.timeline.apply(event);
            }
            _ => item.timeline.apply(event),
        }
    }
    pub fn answer(&self, request: u64, text: String) -> (u64, String) {
        (self.id, json!([self.selected, request, text]).to_string())
    }
}

impl Cockpit {
    pub(crate) fn displayed(&self) -> &Timeline {
        self.reviews
            .as_ref()
            .map(|r| &r.items[r.selected].timeline)
            .unwrap_or(&self.timeline)
    }
    pub(crate) fn displayed_mut(&mut self) -> &mut Timeline {
        self.reviews
            .as_mut()
            .map(|r| &mut r.items[r.selected].timeline)
            .unwrap_or(&mut self.timeline)
    }
    pub(crate) fn send_message(&self, text: String) -> bool {
        let request = self.displayed().request;
        let answer = match &self.reviews {
            Some(r) => r.answer(request, text),
            None => (request, text),
        };
        self.answers.try_send(answer).is_ok()
    }
    pub(crate) fn show_review(&mut self, index: usize, w: &mut Window, cx: &mut Context<Self>) {
        let Some(run) = &mut self.reviews else { return };
        if index >= run.items.len() || run.items[index].started.is_none() {
            return;
        }
        let old = &mut run.items[run.selected];
        old.draft = self.input.read(cx).value();
        old.before_approval = self.draft.take();
        run.selected = index;
        run.scroll.scroll_to_item(index);
        let item = &mut run.items[index];
        self.draft = item.before_approval.take();
        let mut value = std::mem::take(&mut item.draft);
        if item.timeline.approval && self.draft.is_none() {
            self.draft = Some(std::mem::take(&mut value))
        }
        self.workspace.recipient = None;
        self.input
            .update(cx, |field, cx| field.set_value(value, w, cx));
        self.review_feed(w, cx);
    }
}

#[cfg(test)]
mod tests {
    use super::{Reviews, State, json};
    #[test]
    fn previews_are_isolated_and_replies_target_the_selected_review() {
        let mut r = Reviews::new(&json!({"id":8,"labels":["A","B","C"],"links":["a","b","c"]}));
        r.apply(0, json!({"type":"open","text":"a"}));
        assert_eq!(r.items[0].state, State::Running);
        assert_eq!(r.items[1].state, State::Waiting);
        r.apply(
            0,
            json!({"type":"review_end","initial":true,"resumable":true}),
        );
        r.apply(1, json!({"type":"open","text":"b"}));
        r.apply(1, json!({"type":"prompt","id":9,"text":"Approve?"}));
        assert_eq!(r.items[0].state, State::Done);
        assert_eq!(r.items[0].timeline.request, 0);
        assert_eq!(r.items[1].status().0, "Čeká na vás");
        assert_eq!(r.answer(0, "ask".into()), (8, r#"[0,0,"ask"]"#.into()));
        r.selected = 1;
        assert_eq!(r.answer(9, "n".into()), (8, r#"[1,9,"n"]"#.into()));
        r.apply(
            1,
            json!({"type":"review_end","initial":true,"error":"failed"}),
        );
        assert_eq!(r.items[1].state, State::Failed);
        assert_eq!(r.items[2].state, State::Skipped);
        assert_eq!(r.items[0].timeline.rows.len(), 1);
    }
}
