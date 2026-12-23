use super::*;
use cockpit_core::mcp::{self, Server};

pub(crate) struct Draft {
    fields: Vec<Entity<InputState>>,
    original: Server,
}
impl Draft {
    fn new(original: Server, w: &mut Window, cx: &mut Context<Cockpit>) -> Self {
        let fields = [
            ("Název bez mezer", original.name.clone()),
            (
                "https://…/mcp nebo cesta k programu",
                original.endpoint.clone(),
            ),
            (
                "Argumenty programu, každý na nový řádek",
                original.args.join("\n"),
            ),
            (
                "Např. SERVICE_API_KEY pro místní program",
                original.variable.clone(),
            ),
            (
                if original.secret.is_empty() {
                    "Volitelný token"
                } else {
                    "Uloženo · vyplňte jen pro změnu"
                },
                String::new(),
            ),
        ]
        .into_iter()
        .enumerate()
        .map(|(i, (hint, value))| {
            cx.new(|cx| {
                let input = InputState::new(w, cx)
                    .placeholder(hint)
                    .default_value(value)
                    .masked(i == 4);
                if i == 2 {
                    input.multi_line(true).auto_grow(1, 5)
                } else {
                    input
                }
            })
        })
        .collect();
        Self { fields, original }
    }
    fn value(&self, cx: &App) -> Result<Server, &'static str> {
        let value = |i: usize| self.fields[i].read(cx).value().trim().to_owned();
        let mut secret = value(4);
        if secret.is_empty()
            && !self.original.secret.is_empty()
            && (value(1) != self.original.endpoint
                || value(2) != self.original.args.join("\n")
                || value(3) != self.original.variable)
        {
            return Err("Po změně cíle zadejte token znovu nebo odeberte uložený token.");
        }
        if secret.is_empty() {
            secret = self.original.secret.clone()
        }
        Ok(Server {
            name: value(0),
            enabled: self.original.enabled,
            endpoint: value(1),
            args: value(2).lines().map(String::from).collect(),
            variable: value(3),
            secret,
        })
    }
}
impl Cockpit {
    pub(super) fn load_mcp(&mut self, w: &mut Window, cx: &mut Context<Self>) {
        let form = self.workspace.form.as_mut().unwrap();
        if form.mcp.is_none() {
            form.mcp = Some(
                mcp::load()
                    .map(|servers| servers.into_iter().map(|s| Draft::new(s, w, cx)).collect()),
            )
        }
    }
    fn drafts(&mut self) -> &mut Vec<Draft> {
        self.workspace
            .form
            .as_mut()
            .unwrap()
            .mcp
            .as_mut()
            .unwrap()
            .as_mut()
            .unwrap()
    }
    pub(super) fn mcp_view(&self, cx: &mut Context<Self>) -> Div {
        let data = self.workspace.form.as_ref().unwrap().mcp.as_ref().unwrap();
        let Ok(items) = data else {
            return div().child(toast::notice(Kind::Error, *data.as_ref().err().unwrap()));
        };
        column().flex_1().gap(px(12.))
    .child(toast::notice(Kind::Info,"Servery a tokeny jsou šifrované jen na tomto počítači pro aktuální projekt. Připojujte pouze důvěryhodné služby. Token patří výhradně do pole Token."))
    .child(column().id("mcp-list").flex_1().overflow_y_scroll()
      .children(items.iter().enumerate().map(|(i,draft)|{
        let enabled=draft.original.enabled;
        column().id(("mcp",i)).flex_none().gap(px(8.)).py(px(14.)).border_b_1().border_color(rgb(LINE))
        .child(row().child(heading().flex_1().child(format!("Server {}",i+1)))
         .child(button("enabled",if enabled{"Zapnuto"}else{"Vypnuto"}).text_color(rgb(if enabled{SUCCESS}else{MUTED})).on_click(cx.listener(move|s,_,_,cx|{s.drafts()[i].original.enabled=!enabled;cx.notify()})))
         .child(button("delete","Odebrat").on_click(cx.listener(move|s,_,_,cx|{s.drafts().remove(i);cx.notify()}))))
        .children(["Název","Adresa nebo program","Argumenty","Proměnná tokenu","Token"].into_iter().zip(&draft.fields).map(|(label,input)|row().child(small().w(px(150.)).child(label)).child(div().min_w_0().flex_1().child(Input::new(input)))))
        .when(!draft.original.secret.is_empty(),|d|d.child(button("forget","Odebrat uložený token").on_click(cx.listener(move|s,_,_,cx|{s.drafts()[i].original.secret.clear();cx.notify()}))))
      })))
    .child(row().justify_between()
      .child(button("add-server","+ Přidat server").on_click(cx.listener(|s,_,w,cx|{let mut server=Server::default();server.enabled=true;s.drafts().push(Draft::new(server,w,cx));cx.notify()})))
      .child(action("save-mcp","Uložit servery").on_click(cx.listener(|s,_,w,cx|{
        let servers=match s.drafts().iter().map(|d|d.value(cx)).collect::<Result<Vec<_>,_>>(){
            Ok(servers)=>servers,Err(e)=>{s.flash(Kind::Error,e,cx);return}
        };
        match mcp::save(&servers){
            Ok(())=>{*s.drafts()=servers.into_iter().map(|v|Draft::new(v,w,cx)).collect();s.flash(Kind::Success,"Servery byly uloženy pro nové relace.",cx)}
            Err(e)=>s.flash(Kind::Error,e,cx)
        }
      }))))
    }
}
