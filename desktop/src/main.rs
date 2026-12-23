use cockpit_core::Backend;
use gpui::{prelude::*, *};
use gpui_component::{
    Root, Theme, ThemeMode,
    input::{Input, InputEvent, InputState},
};
use serde_json::{Value, json};
mod menu;

mod timeline;
use timeline::Timeline;

struct Cockpit {
    focus: FocusHandle,
    timeline: Timeline,
    input: Entity<InputState>,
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
        let stop = answers.clone();
        let (finished, done) = async_channel::bounded(1);
        gpui::App::on_app_quit(cx, move |_| {
            if !on_exit.borrow().is_empty() {
                println!("\nPokračovat v relaci\n{}", on_exit.borrow());
            }
            stop.close();
            let done = done.clone();
            async move {
                let _ = done.recv().await;
            }
        })
        .detach();
        std::thread::spawn(move || {
            let backend = Backend {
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
                        match event["type"].as_str() {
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
                            Some("page" | "busy" | "open") => {
                                let chat = event["type"] == "open";
                                resume.borrow_mut().clear();
                                view.cursor = 0;
                                view.draft = None;
                                view.scroll = ScrollHandle::new();
                                let directory = std::mem::take(&mut view.timeline.directory);
                                view.timeline = Timeline {
                                    directory,
                                    ..Default::default()
                                };
                                view.input.update(cx, |i, cx| {
                                    i.set_value("", window, cx);
                                    i.set_placeholder(
                                        if chat {
                                            "Zeptat se agenta…"
                                        } else if event["input"] == true {
                                            "Napište zadání…"
                                        } else {
                                            "Hledat…"
                                        },
                                        window,
                                        cx,
                                    );
                                    i.focus(window, cx)
                                });
                                if !chat {
                                    if event["input"] != true
                                        && event["options"].as_array().is_none_or(|o| o.len() <= 5)
                                    {
                                        view.focus.focus(window);
                                    }
                                    view.page = event;
                                    continue;
                                }
                                view.page = Value::Null;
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
            focus: cx.focus_handle(),
            timeline: Timeline::default(),
            input,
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
        if text.is_empty() || (self.timeline.approval && !matches!(text, "y" | "n")) {
            return;
        }
        if self
            .answers
            .try_send((self.timeline.request, text.into()))
            .is_err()
        {
            return;
        }
        self.timeline.ready = false;
        self.timeline.clear_prompt();
        let draft = self.draft.take().unwrap_or_default();
        self.input
            .update(cx, |input, cx| input.set_value(draft, window, cx));
        cx.notify();
    }
}

fn font_px(base: f32) -> Pixels {
    px(base * 0.75)
}

const GREEN: u32 = 0x7ddf3c;
const MUTED: u32 = 0xb6baba;
const LINE: u32 = 0x333333;
const FONT: &str = "Instrument Sans";

impl Render for Cockpit {
    fn render(&mut self, window: &mut Window, cx: &mut Context<Self>) -> impl IntoElement {
        let compact = window.viewport_size().width < px(970.);
        if !self.skip && self.started.elapsed().as_secs_f32() < 1.5 {
            return self
                .intro(cx)
                .track_focus(&self.focus)
                .capture_key_down(cx.listener(Self::keys));
        }
        let t = &self.timeline;
        let base = div()
            .track_focus(&self.focus)
            .size_full()
            .flex()
            .flex_col()
            .bg(rgb(0x090909))
            .text_color(rgb(0xe7eaea))
            .font_family(FONT)
            .text_size(crate::font_px(if compact { 16. } else { 21. }))
            .line_height(crate::font_px(32.))
            .capture_key_down(cx.listener(Self::keys));
        if !self.page.is_null() {
            return base.child(self.menu(cx));
        }
        base.child(
            div()
                .h(px(54.))
                .flex_none()
                .flex()
                .items_center()
                .justify_center()
                .bg(rgb(0x121212))
                .text_size(crate::font_px(17.))
                .text_color(rgb(MUTED))
                .truncate()
                .child(format!("Cockpit   —   {}", t.directory)),
        )
        .child(
            div()
                .flex_1()
                .min_h_0()
                .flex()
                .flex_col()
                .px(px(if compact { 20. } else { 44. }))
                .child(
                    div()
                        .h(px(83.))
                        .flex_none()
                        .flex()
                        .items_center()
                        .gap(px(if compact { 20. } else { 40. }))
                        .border_b_1()
                        .border_color(rgb(LINE))
                        .child(
                            div()
                                .font_weight(FontWeight::BOLD)
                                .text_color(rgb(0xe7eaea))
                                .w(px(if compact { 110. } else { 181. }))
                                .flex()
                                .items_center()
                                .gap(px(10.))
                                .child(menu::logo(36., 1.))
                                .child("Cockpit"),
                        )
                        .child(div().flex_1().min_w_0().truncate().child(t.session.clone()))
                        .child(
                            div()
                                .text_color(rgb(GREEN))
                                .font_weight(FontWeight::BOLD)
                                .max_w(relative(0.55))
                                .truncate()
                                .mr(px(22.))
                                .child(t.status()),
                        ),
                )
                .child(
                    div()
                        .id("timeline")
                        .flex_1()
                        .min_h_0()
                        .overflow_y_scroll()
                        .track_scroll(&self.scroll)
                        .children(t.rows.iter().map(|row| row.render(compact))),
                )
                .when(!t.prompt.is_empty(), |d| {
                    d.child(
                        div()
                            .id("question")
                            .max_h(px(180.))
                            .overflow_y_scroll()
                            .text_color(rgb(GREEN))
                            .child(t.prompt.clone()),
                    )
                })
                .child(
                    div()
                        .flex_none()
                        .mt(px(15.))
                        .h(px(78.))
                        .flex()
                        .items_center()
                        .px(px(20.))
                        .gap(px(12.))
                        .bg(rgb(0x10291c))
                        .border_l(px(4.))
                        .border_color(rgb(GREEN))
                        .child(
                            div()
                                .text_color(rgb(GREEN))
                                .font_weight(FontWeight::BOLD)
                                .child("?"),
                        )
                        .child(
                            div().flex_1().min_w_0().child(
                                Input::new(&self.input)
                                    .appearance(false)
                                    .font_family(FONT)
                                    .text_size(crate::font_px(21.)),
                            ),
                        )
                        .child(
                            div()
                                .id("send")
                                .cursor_pointer()
                                .text_color(rgb(GREEN))
                                .font_weight(FontWeight::BOLD)
                                .text_size(crate::font_px(18.))
                                .child(if t.approval {
                                    "y Ano   n Ne"
                                } else {
                                    "Enter  Odeslat"
                                })
                                .on_click(
                                    cx.listener(|this, _, window, cx| this.submit(window, cx)),
                                ),
                        ),
                )
                .child(
                    div()
                        .flex_none()
                        .h(px(78.))
                        .flex()
                        .items_center()
                        .justify_between()
                        .text_color(rgb(MUTED))
                        .text_size(crate::font_px(if compact { 14. } else { 18. }))
                        .child("Esc  Zrušit dotaz")
                        .child("Ctrl+C  Ukončit a zobrazit příkaz pro návrat"),
                ),
        )
    }
}

fn main() {
    Application::new().with_assets(menu::Assets).run(|cx| {
        cx.text_system()
            .add_fonts(vec![std::borrow::Cow::Borrowed(include_bytes!(
                "../assets/InstrumentSans.ttf"
            ))])
            .expect("Instrument Sans");
        gpui_component::init(cx);
        Theme::change(ThemeMode::Dark, None, cx);
        cx.on_window_closed(|cx| cx.quit()).detach();
        let bounds = Bounds::centered(None, size(px(1280.), px(820.)), cx);
        cx.open_window(
            WindowOptions {
                window_bounds: Some(WindowBounds::Windowed(bounds)),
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
