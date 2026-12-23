use gpui::{prelude::*, *};
use gpui_component::{
    Root, Theme, ThemeMode,
    input::{Input, InputEvent, InputState},
};
use serde_json::{Value, json};
use std::io::{self, BufRead};

mod timeline;
use timeline::Timeline;

struct Cockpit {
    timeline: Timeline,
    input: Entity<InputState>,
    scroll: ScrollHandle,
    draft: Option<SharedString>,
}

impl Cockpit {
    fn new(window: &mut Window, cx: &mut Context<Self>) -> Self {
        let input = cx.new(|cx| InputState::new(window, cx).placeholder("Zeptat se agenta…"));
        input.update(cx, |input, cx| input.focus(window, cx));
        cx.subscribe_in(&input, window, |view, _, event, window, cx| {
            if matches!(event, InputEvent::PressEnter { .. }) {
                view.submit(window, cx);
            }
        })
        .detach();

        let (tx, rx) = async_channel::bounded::<Value>(256);
        std::thread::spawn(move || {
            for line in io::stdin().lock().lines().map_while(Result::ok) {
                if let Ok(event) = serde_json::from_str(&line) {
                    if tx.send_blocking(event).is_err() {
                        break;
                    }
                }
            }
        });
        cx.spawn_in(window, async move |view, cx| {
            while let Ok(event) = rx.recv().await {
                let _ = view.update_in(cx, |view, window, cx| {
                    let follow = view.scroll.max_offset().height + view.scroll.offset().y < px(48.);
                    for event in std::iter::once(event)
                        .chain(std::iter::from_fn(|| rx.try_recv().ok()).take(255))
                    {
                        view.timeline.apply(event);
                        if view.timeline.approval && view.draft.is_none() {
                            view.draft = Some(view.input.read(cx).value());
                            view.input
                                .update(cx, |input, cx| input.set_value("", window, cx));
                        }
                    }
                    if follow {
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
            timeline: Timeline::default(),
            input,
            scroll: ScrollHandle::new(),
            draft: None,
        }
    }

    fn submit(&mut self, window: &mut Window, cx: &mut Context<Self>) {
        let value = self.input.read(cx).value();
        let text = value.trim();
        if text.is_empty() || (self.timeline.approval && !matches!(text, "y" | "n")) {
            return;
        }
        println!("{}", json!({"id":self.timeline.request,"text":text}));
        self.timeline.clear_prompt();
        let draft = self.draft.take().unwrap_or_default();
        self.input
            .update(cx, |input, cx| input.set_value(draft, window, cx));
        cx.notify();
    }
}

const ORANGE: u32 = 0xffac67;
const MUTED: u32 = 0xa2b0c1;
const GREEN: u32 = 0x77d8b2;
const LINE: u32 = 0x33404f;

#[cfg(target_os = "macos")]
const FONT: &str = "Menlo";
#[cfg(target_os = "windows")]
const FONT: &str = "Consolas";
#[cfg(not(any(target_os = "macos", target_os = "windows")))]
const FONT: &str = "DejaVu Sans Mono";

impl Render for Cockpit {
    fn render(&mut self, window: &mut Window, cx: &mut Context<Self>) -> impl IntoElement {
        let compact = window.viewport_size().width < px(970.);
        let t = &self.timeline;
        div()
            .size_full()
            .flex()
            .flex_col()
            .bg(rgb(0x10151c))
            .text_color(rgb(0xedf1f6))
            .font_family(FONT)
            .text_size(px(if compact { 16. } else { 21. }))
            .line_height(px(32.))
            .capture_key_down(cx.listener(|this, event: &KeyDownEvent, window, cx| {
                let key = &event.keystroke;
                if key.modifiers.control && key.key == "c" {
                    cx.quit();
                }
                if key.key == "escape" {
                    let deny = this.timeline.approval;
                    this.input.update(cx, |i, cx| {
                        i.set_value(if deny { "n" } else { "" }, window, cx)
                    });
                    if deny {
                        this.submit(window, cx);
                    }
                }
            }))
            .child(
                div()
                    .h(px(54.))
                    .flex_none()
                    .flex()
                    .items_center()
                    .justify_center()
                    .bg(rgb(0x1d2530))
                    .text_size(px(17.))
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
                                    .text_color(rgb(ORANGE))
                                    .w(px(if compact { 110. } else { 181. }))
                                    .child("▲ COCKPIT"),
                            )
                            .child(div().flex_1().min_w_0().truncate().child(t.session.clone()))
                            .child(
                                div()
                                    .text_color(rgb(GREEN))
                                    .font_weight(FontWeight::BOLD)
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
                                .text_color(rgb(ORANGE))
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
                            .bg(rgb(0x18212c))
                            .border_l(px(4.))
                            .border_color(rgb(ORANGE))
                            .child(
                                div()
                                    .text_color(rgb(ORANGE))
                                    .font_weight(FontWeight::BOLD)
                                    .child("?"),
                            )
                            .child(
                                div().flex_1().min_w_0().child(
                                    Input::new(&self.input).appearance(false).font_family(FONT),
                                ),
                            )
                            .child(
                                div()
                                    .id("send")
                                    .cursor_pointer()
                                    .text_color(rgb(GREEN))
                                    .font_weight(FontWeight::BOLD)
                                    .text_size(px(18.))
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
                            .text_size(px(if compact { 14. } else { 18. }))
                            .child("Esc  Zrušit dotaz")
                            .child("Ctrl+C  Ukončit a zobrazit příkaz pro návrat"),
                    ),
            )
    }
}

fn main() {
    Application::new().run(|cx| {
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
