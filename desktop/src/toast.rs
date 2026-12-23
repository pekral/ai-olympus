use super::*;
use std::time::{Duration, Instant};

const LIFE: Duration = Duration::from_secs(8);

pub enum Kind {
    Success,
    Info,
    Warning,
    Error,
}

impl Kind {
    fn palette(&self) -> (u32, u32, u32, &'static str) {
        match self {
            Kind::Success => (0x10251e, 0x205540, SUCCESS, "success.svg"),
            Kind::Info => (0x142638, 0x275782, 0x80bfff, "info.svg"),
            Kind::Warning => (0x2b2213, 0x735426, 0xeab308, "warning.svg"),
            Kind::Error => (0x30181c, 0x71333e, 0xff8894, "error.svg"),
        }
    }
}
pub fn notice(kind: Kind, text: impl Into<SharedString>) -> Div {
    let (bg, border, ink, icon) = kind.palette();
    div()
        .flex()
        .gap(px(10.))
        .items_center()
        .p(px(12.))
        .rounded(px(8.))
        .border_1()
        .border_color(rgb(border))
        .bg(rgb(bg))
        .text_color(rgb(ink))
        .text_size(px(14.))
        .line_height(px(20.))
        .child(
            svg()
                .path(icon)
                .size(px(17.))
                .flex_none()
                .text_color(rgb(ink)),
        )
        .child(div().min_w_0().flex_1().child(text.into()))
}

pub struct Toast {
    kind: Kind,
    text: SharedString,
    remaining: Duration,
    running_since: Option<Instant>,
}

impl Toast {
    fn left(&self, now: Instant) -> Duration {
        self.remaining.saturating_sub(
            self.running_since
                .map_or(Duration::ZERO, |start| now.saturating_duration_since(start)),
        )
    }
    fn hover(&mut self, over: bool, now: Instant) {
        self.remaining = self.left(now);
        self.running_since = (!over).then_some(now);
    }
}

impl Cockpit {
    pub fn flash(&mut self, kind: Kind, message: &str, cx: &mut Context<Self>) {
        self.toast = Some(Toast {
            kind,
            text: message.to_owned().into(),
            remaining: LIFE,
            running_since: Some(Instant::now()),
        });
        cx.notify();
    }

    pub fn notification(
        &mut self,
        window: &mut Window,
        cx: &mut Context<Self>,
    ) -> Option<impl IntoElement + use<>> {
        let toast = self.toast.as_ref()?;
        let left = toast.left(Instant::now());
        if left.is_zero() {
            self.toast = None;
            return None;
        }
        if toast.running_since.is_some() {
            window.request_animation_frame();
        }
        let (bg, border, ink, icon) = toast.kind.palette();
        let info = matches!(toast.kind, Kind::Info);
        let width = if self.page.is_null() && self.workspace.right_visible(window) {
            232.
        } else {
            356.
        };

        Some(
            div()
                .absolute()
                .right(px(20.))
                .bottom(px(24.))
                .w(px(width))
                .id("notification")
                .occlude()
                .on_hover(cx.listener(|this, over, _, cx| {
                    if let Some(t) = this.toast.as_mut() {
                        t.hover(*over, Instant::now());
                        cx.notify();
                    }
                }))
                .child(
                    div()
                        .relative()
                        .flex()
                        .items_center()
                        .gap(px(8.))
                        .p(px(16.))
                        .rounded(px(10.))
                        .overflow_hidden()
                        .border_1()
                        .border_color(rgb(border))
                        .bg(rgb(bg))
                        .text_color(rgb(ink))
                        .text_size(px(13.))
                        .line_height(px(19.))
                        .font_weight(FontWeight::MEDIUM)
                        .child(
                            svg()
                                .path(icon)
                                .size(px(16.))
                                .flex_none()
                                .text_color(rgb(if info { ACCENT } else { ink })),
                        )
                        .child(div().flex_1().min_w_0().child(toast.text.clone()))
                        .child(
                            div()
                                .absolute()
                                .left_0()
                                .bottom_0()
                                .h(px(2.))
                                .w(relative(left.as_secs_f32() / LIFE.as_secs_f32()))
                                .bg(rgb(if info { ACCENT } else { ink }))
                                .opacity(0.45),
                        ),
                )
                .child(
                    div()
                        .absolute()
                        .top(px(-8.))
                        .right(px(-8.))
                        .size(px(24.))
                        .rounded_full()
                        .bg(rgb(SURFACE))
                        .border_1()
                        .border_color(rgb(0x444953))
                        .text_color(rgb(TEXT))
                        .flex()
                        .justify_center()
                        .items_center()
                        .cursor_pointer()
                        .id("Zavřít upozornění")
                        .hover(|s| s.bg(rgb(0x383e47)))
                        .child(svg().path("close.svg").size(px(16.)).text_color(rgb(TEXT)))
                        .on_click(cx.listener(|this, _, _, cx| {
                            this.toast = None;
                            cx.notify();
                        })),
                ),
        )
    }
}

#[cfg(test)]
mod tests {
    use super::{Duration, Instant, Kind, LIFE, Toast};
    #[test]
    fn countdown_only_counts_time_off_the_toast() {
        let start = Instant::now();
        let mut t = Toast {
            kind: Kind::Info,
            text: "test".into(),
            remaining: LIFE,
            running_since: Some(start),
        };
        t.hover(true, start + Duration::from_secs(3));
        assert_eq!(
            t.left(start + Duration::from_secs(20)),
            Duration::from_secs(5)
        );
        t.hover(false, start + Duration::from_secs(20));
        assert_eq!(
            t.left(start + Duration::from_secs(24)),
            Duration::from_secs(1)
        );
        assert!(t.left(start + Duration::from_secs(25)).is_zero());
    }
}
