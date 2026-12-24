mod code;
mod rich_text;
use cockpit_core::Backend;
use gpui::{prelude::*, *};
use gpui_component::{
    Root, Theme, ThemeMode,
    input::{Input, InputEvent, InputState},
};
use serde_json::{Value, json};
mod menu;
mod reviews;
mod settings;
mod table;
mod workspace;

mod timeline;
mod toast;
use timeline::Timeline;
use toast::Kind;

struct Cockpit {
    workspace: workspace::Workspace,
    toast: Option<toast::Toast>,
    focus: FocusHandle,
    timeline: Timeline,
    input: Entity<InputState>,
    reviews: Option<reviews::Reviews>,
    queue: Vec<(String, String)>,
    issue_search: Entity<InputState>,
    scroll: ScrollHandle,
    draft: Option<SharedString>,
    page: Value,
    cursor: usize,
    started: std::time::Instant,
    skip: bool,
    answers: async_channel::Sender<(u64, String)>,
}

impl Cockpit {
    fn new(window: &mut Window, cx: &mut Context<Self>) -> Self {
        let issue_search = cx.new(|cx| {
            InputState::new(window, cx).placeholder("Hledat v názvu, popisu a komentářích…")
        });
        cx.subscribe_in(&issue_search, window, |s, _, event, _, cx| {
            if s.page["title"] == "Kontrola PR"
                && matches!(event, InputEvent::Change)
                && s.issue_search.read(cx).value().is_empty()
                && s.page["search"].as_str().is_some_and(|q| !q.is_empty())
            {
                s.search_issues(cx);
            }
        })
        .detach();
        let input = cx.new(|cx| InputState::new(window, cx).placeholder("Zeptat se agenta…"));
        input.update(cx, |input, cx| input.focus(window, cx));
        cx.subscribe_in(&input, window, |view, _, event, window, cx| {
            if matches!(event, InputEvent::Change) && !view.page.is_null() {
                view.cursor = 0;
                view.scroll.set_offset(point(px(0.), px(0.)));
                cx.notify();
            }
            if matches!(event, InputEvent::PressEnter { .. }) {
                view.submit(window, cx);
            }
        })
        .detach();

        let (tx, rx) = async_channel::bounded::<Value>(256);
        let (stop_chat, cancel) = async_channel::bounded(1);
        let (answers, rx_answers) = async_channel::bounded(32);
        let mut args = std::env::args().skip(1);
        let root = args
            .next()
            .map(std::path::PathBuf::from)
            .unwrap_or_else(|| std::path::PathBuf::from(env!("CARGO_MANIFEST_DIR")).join(".."));
        let php = args.next().unwrap_or_else(|| "php".into());
        let browser = args
            .next()
            .map(|flag| cockpit_core::origin(flag.strip_prefix("--browser=").unwrap_or("")))
            .transpose()
            .unwrap_or_else(|e| {
                eprintln!("{e}");
                std::process::exit(1)
            });
        if browser.is_some() && !root.join("browser/node_modules/@playwright/mcp").is_dir() {
            eprintln!("Install Cockpit browser dependencies first. See README.md.");
            std::process::exit(1)
        }
        let interrupt = tx.clone();
        let _ = ctrlc::set_handler(move || {
            let _ = interrupt.send_blocking(json!({"type":"quit"}));
        });
        let resume = std::rc::Rc::new(std::cell::RefCell::new(String::new()));
        let on_exit = resume.clone();
        let close = rx.clone();
        let stop = answers.clone();
        let (finished, done) = async_channel::bounded(1);
        gpui::App::on_app_quit(cx, move |_| {
            if !on_exit.borrow().is_empty() {
                println!("\nPokračovat v relaci\n{}", on_exit.borrow());
            }
            close.close();
            stop.close();
            let done = done.clone();
            async move {
                let _ = done.recv().await;
            }
        })
        .detach();
        std::thread::spawn(move || {
            let backend = Backend {
                cancel,
                root,
                php,
                browser,
                events: tx.clone(),
                answers: rx_answers,
            };
            if let Err(e) = backend.run() {
                if e != "closed" {
                    eprintln!("Cockpit: {e}")
                }
            }
            let _ = finished.try_send(());
            let _ = tx.send_blocking(json!({"type":"quit"}));
        });
        cx.spawn_in(window, async move |view, cx| {
            while let Ok(event) = rx.recv().await {
                let _ = view.update_in(cx, |view, window, cx| {
                    let follow = view.scroll.max_offset().height + view.scroll.offset().y < px(48.);
                    for event in std::iter::once(event)
                        .chain(std::iter::from_fn(|| rx.try_recv().ok()).take(255))
                    {
                        if let Some(slot) = event["slot"].as_u64().map(|n| n as usize) {
                            let follow_queue = view.follow_queue();
                            let Some(run) = view.reviews.as_mut() else {
                                continue;
                            };
                            let advance = event["type"] == "open"
                                && follow_queue
                                && slot != run.current
                                && run.selected == run.current
                                && view.input.read(cx).value().is_empty()
                                && !run.items[run.selected].chatting;
                            let prompt = event["type"] == "prompt";
                            let received_id = event["type"] == "resume";
                            run.apply(slot, event);
                            if received_id {
                                *resume.borrow_mut() = run
                                    .items
                                    .iter()
                                    .filter(|i| !i.resume.is_empty())
                                    .map(|i| i.resume.as_str())
                                    .collect::<Vec<_>>()
                                    .join("\n");
                            }
                            if advance {
                                view.show_review(slot, window, cx)
                            }
                            if view.reviews.as_ref().unwrap().selected != slot {
                                if prompt {
                                    view.flash(
                                        Kind::Info,
                                        &format!("Kontrola č. {} čeká na vaši odpověď.", slot + 1),
                                        cx,
                                    )
                                }
                                continue;
                            }
                            if view.displayed().approval && view.draft.is_none() {
                                view.draft = Some(view.input.read(cx).value());
                                view.input
                                    .update(cx, |field, cx| field.set_value("", window, cx));
                            }
                            continue;
                        }
                        match event["type"].as_str() {
                            Some("project") => {
                                view.workspace.project = event;
                                continue;
                            }
                            Some("issues") => {
                                if view.page["id"] == event["id"] {
                                    view.page = event;
                                }
                                continue;
                            }
                            Some("tasks") => {
                                if view.page["id"] == event["id"]
                                    && let Some(source) = event["source"].as_str()
                                {
                                    view.page[source] = event["labels"].clone();
                                    view.page[format!("{source}Details")] =
                                        event["details"].clone();
                                }
                                continue;
                            }
                            Some("toast") => {
                                let kind = match event["kind"].as_str() {
                                    Some("success") => Kind::Success,
                                    Some("warning") => Kind::Warning,
                                    Some("error") => Kind::Error,
                                    _ => Kind::Info,
                                };
                                view.flash(kind, event["text"].as_str().unwrap_or_default(), cx);
                                continue;
                            }
                            Some("quit") => {
                                cx.quit();
                                return;
                            }
                            Some("resume") => {
                                *resume.borrow_mut() =
                                    event["text"].as_str().unwrap_or_default().into();
                                continue;
                            }
                            Some("directory") => {
                                view.timeline.directory =
                                    event["text"].as_str().unwrap_or_default().into();
                                continue;
                            }
                            Some("page" | "busy" | "open" | "queue") => {
                                let chat = event["type"] == "open" || event["type"] == "queue";
                                resume.borrow_mut().clear();
                                view.cursor = 0;
                                view.draft = None;
                                view.scroll = ScrollHandle::new();
                                let directory = std::mem::take(&mut view.timeline.directory);
                                view.workspace.reset();
                                view.reviews = None;
                                view.timeline = Timeline {
                                    directory,
                                    ..Default::default()
                                };
                                let review = event["title"] == "Kontrola PR";
                                let paging = review && view.page["title"] == "Kontrola PR";
                                if review && (!paging || event["source"] != view.page["source"]) {
                                    view.page["search"] = Value::Null;
                                    view.issue_search
                                        .update(cx, |field, cx| field.set_value("", window, cx));
                                }
                                view.input.update(cx, |i, cx| {
                                    if !paging {
                                        i.set_value("", window, cx);
                                    }
                                    i.set_placeholder(
                                        if chat {
                                            "Zeptat se agenta…"
                                        } else if event["title"] == "Kontrola PR" {
                                            "https://github.com/…"
                                        } else if event["input"] == true {
                                            "Napište zadání…"
                                        } else {
                                            "Hledat…"
                                        },
                                        window,
                                        cx,
                                    );
                                    if !paging {
                                        i.focus(window, cx)
                                    }
                                });
                                if !chat {
                                    if event["title"] != "Kontrola PR"
                                        && event["input"] != true
                                        && event["options"].as_array().is_none_or(|o| o.len() <= 5)
                                    {
                                        view.focus.focus(window);
                                    }
                                    view.page = event;
                                    if view.task_page() {
                                        if let Some(action) = view.workspace.next.take() {
                                            view.select(action, window, cx);
                                        }
                                    }
                                    continue;
                                }
                                view.workspace.project["model"] = event["model"].clone();
                                view.workspace.project["effort"] = event["effort"].clone();
                                view.page = Value::Null;
                                if event["type"] == "queue" {
                                    view.queue.clear();
                                    view.reviews = Some(reviews::Reviews::new(&event));
                                    continue;
                                }
                            }
                            _ => {}
                        }
                        view.timeline.apply(event);
                        if view.timeline.approval && view.draft.is_none() {
                            view.draft = Some(view.input.read(cx).value());
                            view.input
                                .update(cx, |input, cx| input.set_value("", window, cx));
                        }
                    }
                    if follow && view.page.is_null() {
                        view.scroll.scroll_to_bottom();
                    }
                    cx.notify();
                });
                Timer::after(std::time::Duration::from_millis(16)).await;
            }
            let _ = cx.update(|_, cx| cx.quit());
        })
        .detach();
        Self {
            workspace: workspace::Workspace::new(stop_chat, window, cx),
            toast: None,
            focus: cx.focus_handle(),
            timeline: Timeline::default(),
            input,
            issue_search,
            reviews: None,
            queue: vec![],
            scroll: ScrollHandle::new(),
            draft: None,
            page: json!({"type":"busy"}),
            cursor: 0,
            answers,
            started: std::time::Instant::now(),
            skip: false,
        }
    }

    fn submit(&mut self, window: &mut Window, cx: &mut Context<Self>) {
        if !self.page.is_null() {
            self.page_submit(window, cx);
            return;
        }
        let value = self.input.read(cx).value();
        let text = value.trim();
        if self
            .reviews
            .as_ref()
            .is_some_and(|r| !r.items[r.selected].writable())
        {
            return;
        }
        if self.displayed().approval && !matches!(text, "y" | "n") {
            self.flash(
                Kind::Warning,
                "Pro schválení napište y, pro zamítnutí n.",
                cx,
            );
            return;
        }
        if text.is_empty() {
            return;
        }
        let message = if self.displayed().request == 0
            && let Some(agent) = &self.workspace.recipient
        {
            format!("@{agent} {text}")
        } else {
            text.to_owned()
        };
        if !self.send_message(message) {
            self.flash(Kind::Error, "Zprávu se nepodařilo odeslat.", cx);
            return;
        }
        self.displayed_mut().answered(std::time::Instant::now());
        let draft = self.draft.take().unwrap_or_default();
        self.input
            .update(cx, |input, cx| input.set_value(draft, window, cx));
        cx.notify();
    }
}

fn font_px(base: f32) -> Pixels {
    px(base * 0.75)
}

// pekral.cz uses orange for actions and green for active states.
const BACKGROUND: u32 = 0x0b0c0f;
const PANEL: u32 = 0x121417;
const SURFACE: u32 = 0x202327;
const TEXT: u32 = 0xe1e6ea;
const ACCENT: u32 = 0xf37e30;
const SUCCESS: u32 = 0x1cca79;
const SELECTED: u32 = 0x302117;
const MUTED: u32 = 0x929caa;
const LINE: u32 = 0x272a30;
const FONT: &str = "Instrument Sans";

impl Render for Cockpit {
    fn render(&mut self, window: &mut Window, cx: &mut Context<Self>) -> impl IntoElement {
        if !self.skip && self.started.elapsed().as_secs_f32() < 1.5 {
            return self
                .intro(cx)
                .track_focus(&self.focus)
                .capture_key_down(cx.listener(Self::keys));
        }
        let notification = self.notification(window, cx);

        let base = div()
            .track_focus(&self.focus)
            .size_full()
            .flex()
            .flex_col()
            .bg(rgb(BACKGROUND))
            .text_color(rgb(TEXT))
            .font_family(FONT)
            .text_size(crate::font_px(21.))
            .line_height(crate::font_px(32.))
            .capture_key_down(cx.listener(Self::keys));
        if self.page["title"] == "Kontrola PR" && self.page["input"] != true {
            base.child(self.review_page(window, cx))
                .children(notification)
        } else if self.page["workflow"].is_string() {
            base.child(self.confirmation(window, cx))
                .children(notification)
        } else if self.page.is_null() || self.task_page() {
            base.child(self.workspace_view(window, cx))
                .children(notification)
        } else {
            base.child(self.menu(cx)).children(notification)
        }
    }
}

#[cfg(target_os = "macos")]
fn dock_icon() {
    use objc2::{AnyThread, MainThreadMarker};
    use objc2_app_kit::{NSApplication, NSImage};
    use objc2_foundation::NSData;
    let app = NSApplication::sharedApplication(MainThreadMarker::new().expect("GPUI main thread"));
    let data = NSData::with_bytes(include_bytes!("../assets/cockpit.png"));
    if let Some(icon) = NSImage::initWithData(NSImage::alloc(), &data) {
        // SAFETY: AppKit requires a non-null NSImage, set on the main thread.
        unsafe { app.setApplicationIconImage(Some(&icon)) };
    }
}

fn main() {
    Application::new().with_assets(menu::Assets).run(|cx| {
        #[cfg(target_os = "macos")]
        dock_icon();
        cx.text_system()
            .add_fonts(vec![std::borrow::Cow::Borrowed(include_bytes!(
                "../assets/InstrumentSans.ttf"
            ))])
            .expect("Instrument Sans");
        gpui_component::init(cx);
        Theme::change(ThemeMode::Dark, None, cx);
        let theme = Theme::global_mut(cx);
        theme.colors.background = rgb(BACKGROUND).into();
        theme.colors.foreground = rgb(TEXT).into();
        theme.colors.muted_foreground = rgb(MUTED).into();
        theme.colors.caret = rgb(ACCENT).into();
        theme.colors.ring = rgb(ACCENT).into();
        theme.colors.input = rgb(LINE).into();
        cx.on_window_closed(|cx| cx.quit()).detach();
        let bounds = Bounds::centered(None, size(px(1280.), px(820.)), cx);
        cx.open_window(
            WindowOptions {
                app_id: Some("cz.pekral.Cockpit".to_owned()),
                window_bounds: Some(WindowBounds::Maximized(bounds)),
                window_min_size: Some(size(px(680.), px(500.))),
                titlebar: Some(TitlebarOptions {
                    title: Some("Cockpit".into()),
                    appears_transparent: cfg!(target_os = "macos"),
                    traffic_light_position: Some(point(px(22.), px(20.))),
                    ..Default::default()
                }),
                ..Default::default()
            },
            |window, cx| {
                let view = cx.new(|cx| Cockpit::new(window, cx));
                cx.new(|cx| Root::new(view, window, cx))
            },
        )
        .expect("Cannot open Cockpit");
        cx.activate(true);
    });
}

fn avatar(key: &str) -> std::path::PathBuf {
    std::env::args_os()
        .nth(1)
        .map(std::path::PathBuf::from)
        .unwrap_or_else(|| std::path::PathBuf::from(env!("CARGO_MANIFEST_DIR")).join(".."))
        .join("assets/agents/thumbnails")
        .join(format!("{key}.png"))
}
