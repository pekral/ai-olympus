use super::*;
use process_wrap::tokio::{ChildWrapper, CommandWrap, KillOnDrop};
use project::Plan;

use std::{collections::BTreeMap, process::Stdio};
use tokio::{
    io::{AsyncBufReadExt, AsyncWriteExt, BufReader},
    process::{ChildStdin, Command},
};

// Dropping the chat future on Stop or window close must also stop the provider's tools.
struct SessionProcess(Box<dyn ChildWrapper>);
impl SessionProcess {
    fn spawn(mut cmd: Command) -> std::io::Result<Self> {
        cmd.stdin(Stdio::piped())
            .stdout(Stdio::piped())
            .stderr(Stdio::piped());
        let mut group = CommandWrap::from(cmd);
        group.wrap(KillOnDrop);
        #[cfg(unix)]
        group.wrap(process_wrap::tokio::ProcessGroup::leader());
        #[cfg(windows)]
        group.wrap(process_wrap::tokio::JobObject);
        group.spawn().map(Self)
    }
}
impl Drop for SessionProcess {
    fn drop(&mut self) {
        if self.0.id().is_some() {
            let _ = self.0.start_kill();
        }
    }
}

fn err(e: std::io::Error) -> String {
    e.to_string()
}
async fn send(pipe: &mut ChildStdin, msg: Value) -> ResultOf<()> {
    pipe.write_all(format!("{msg}\n").as_bytes())
        .await
        .map_err(err)
}
const NO_WORKTREES: &str = "Stay in the current checkout. Do not create, enter, modify or remove Git worktrees. Pass this instruction to every agent. If isolation is required, stop and explain.";
fn uses_worktree(input: &Value) -> bool {
    input["isolation"] == "worktree"
        || string(&input["command"])
            .split_whitespace()
            .any(|token| token.trim_matches(['\'', '"', ';']) == "worktree")
}
const MARKDOWN: &str = "Write replies in Markdown. Always format source code with line breaks and indentation inside fenced blocks labelled with the language, including PHP, HTML and JSON.";
fn instructions(worktrees: bool) -> String {
    if worktrees {
        MARKDOWN.into()
    } else {
        format!("{MARKDOWN}\n{NO_WORKTREES}")
    }
}
fn command(p: &Profile, plan: &Plan, backend: &Backend, servers: &[mcp::Server]) -> Command {
    let mut cmd = Command::new(p.binary());
    if p.claude {
        cmd.args([
            "-p",
            "--verbose",
            "--input-format",
            "stream-json",
            "--output-format",
            "stream-json",
            "--include-partial-messages",
            "--permission-prompt-tool",
            "stdio",
        ]);
        cmd.arg("--append-system-prompt")
            .arg(instructions(plan.worktrees));
        if !plan.worktrees {
            cmd.args([
                "--disallowedTools",
                "EnterWorktree",
                "ExitWorktree",
                "Bash(git worktree *)",
            ]);
        }
        if let Some(agent) = &plan.agent {
            cmd.args(["--agent", agent]);
        }
    } else {
        cmd.args(["app-server", "--listen", "stdio://"]);
    }
    let mut config = json!({});
    if let Some(origin) = &backend.browser {
        config["cockpit"] =
            json!({"command":"node","args":[backend.root.join("browser/server.cjs"),origin]});
    }
    mcp::configure(&mut cmd, p.claude, servers, config);
    cmd
}

#[derive(Default)]
struct Stream {
    active: BTreeMap<String, String>,
    background: Vec<String>,
    speaker: Option<String>,
    streamed: bool,
    progress: bool,
    commentary: std::collections::HashSet<String>,
    lead: String,
}
impl Stream {
    fn activity(&mut self, id: &str, name: &str, running: bool, out: &mut Vec<Value>) {
        if id.is_empty() {
            return;
        }
        if running {
            if self
                .active
                .get(id)
                .is_some_and(|n| !n.starts_with("Agent") || name.is_empty())
            {
                return;
            }
            let base = if name.is_empty() { "Agent" } else { name };
            let mut label = base.to_string();
            let mut i = 2;
            while self.active.values().any(|n| *n == label) {
                label = format!("{base} #{i}");
                i += 1;
            }
            self.active.insert(id.into(), label);
        } else if self.active.remove(id).is_none() {
            return;
        }
        self.speaker = None;
        out.push(json!({"type":"agents","names":self.active.values().collect::<Vec<_>>()}));
    }
    fn text(&mut self, id: &str, text: &Value, progress: bool, out: &mut Vec<Value>) {
        let Some(s) = text.as_str().filter(|s| !s.is_empty()) else {
            return;
        };
        if !self.active.contains_key(id) && !id.is_empty() {
            self.activity(id, "", true, out)
        }
        if self.speaker.as_deref() != Some(id) || self.progress != progress {
            self.progress = progress;
            out.push(json!({"type":"speaker","progress":progress,"name":self.active.get(id).unwrap_or(&self.lead),"lead":id.is_empty()}));
            self.speaker = Some(id.into());
        }
        if id.is_empty() && !progress {
            self.streamed = true
        }
        out.push(json!({"type":"text","text":s}));
    }
    fn tool(&mut self, id: &str, label: &str, out: &mut Vec<Value>) {
        self.speaker = None;
        out.push(json!({"type":"tool","name":self.active.get(id).unwrap_or(&self.lead),"text":label}));
    }
    fn claude(&mut self, v: &Value) -> Vec<Value> {
        let mut out = vec![];
        for block in v["message"]["content"].as_array().into_iter().flatten() {
            if block["type"] == "tool_use" && let Some(name) = block["name"].as_str() {
                self.tool(string(&v["parent_tool_use_id"]), name, &mut out);
            }
            if matches!(block["name"].as_str(), Some("Task" | "Agent")) {
                let id = string(&block["id"]);
                let name = block["input"]["subagent_type"]
                    .as_str()
                    .unwrap_or(string(&block["input"]["name"]));
                self.activity(id, name, true, &mut out);
                if block["input"]["run_in_background"] == true {
                    self.background.push(id.into())
                }
            }
            if block["type"] == "tool_result" {
                let id = string(&block["tool_use_id"]);
                if block["is_error"] == true || !self.background.iter().any(|x| x == id) {
                    self.activity(id, "", false, &mut out)
                }
            }
        }
        let id = string(&v["tool_use_id"]);
        if v["subtype"] == "task_started" && v["is_backgrounded"] == true {
            self.background.push(id.into())
        }
        if v["subtype"] == "task_notification" {
            self.background.retain(|x| x != id);
            self.activity(id, "", false, &mut out)
        }
        if v["event"]["type"] == "content_block_stop" {
            self.speaker = None
        }
        if v["subtype"] == "task_progress" {
            let speaker = if self.active.contains_key(id) {
                id
            } else {
                string(&v["parent_tool_use_id"])
            };
            let summary = string(&v["summary"]);
            let description = string(&v["description"]);
            if summary.starts_with("Running ") {
                self.tool(speaker, summary, &mut out);
            } else if description.starts_with("Running ") || v["last_tool_name"].is_string() {
                let label = if description.is_empty() { string(&v["last_tool_name"]) } else { description };
                self.tool(speaker, label, &mut out);
                self.text(speaker, &v["summary"], true, &mut out);
            } else if summary.is_empty() {
                self.text(speaker, &v["description"], true, &mut out);
            } else {
                self.text(speaker, &v["summary"], true, &mut out);
            }
            self.speaker = None;
        }
        self.text(
            string(&v["parent_tool_use_id"]),
            &v["event"]["delta"]["text"],
            false,
            &mut out,
        );
        if v["type"] == "result" && (!self.streamed || v["is_error"] == true) {
            self.text("", &v["result"], false, &mut out)
        }
        if out.is_empty()
            && (matches!(string(&v["type"]), "tool_progress" | "assistant" | "stream_event")
                || v["subtype"] == "task_progress")
        {
            out.push(json!({"type":"activity"}));
        }
        out
    }
    fn codex(&mut self, v: &Value, root: &str) -> Vec<Value> {
        let mut out = vec![];
        let p = &v["params"];
        let method = string(&v["method"]);
        let t = &p["thread"];
        if method == "thread/started" && t["parentThreadId"] == root {
            self.activity(
                string(&t["id"]),
                t["agentRole"]
                    .as_str()
                    .unwrap_or(string(&t["agentNickname"])),
                true,
                &mut out,
            );
        }
        let id = p["threadId"].as_str().filter(|s| *s != root).unwrap_or("");
        if !id.is_empty() && !self.active.contains_key(id) {
            return out;
        }
        match method {
            "item/started"
                if p["item"]["type"] == "agentMessage" && p["item"]["phase"] == "commentary" =>
            {
                if let Some(key) = p["item"]["id"].as_str() {
                    self.commentary.insert(key.into());
                }
            }
            "item/started" => {
                let label = match string(&p["item"]["type"]) {
                    "commandExecution" => "Příkaz",
                    "fileChange" => "Úprava souborů",
                    "webSearch" => "Vyhledávání na webu",
                    "mcpToolCall" | "dynamicToolCall" => p["item"]["tool"].as_str().unwrap_or("MCP"),
                    "collabAgentToolCall" => "Spolupráce agentů",
                    _ => "",
                };
                if !label.is_empty() {
                    self.tool(id, label, &mut out);
                }
            }
            "item/reasoning/summaryTextDelta" => self.text(id, &p["delta"], true, &mut out),
            "item/agentMessage/delta" => self.text(
                id,
                &p["delta"],
                p["phase"] == "commentary" || self.commentary.contains(string(&p["itemId"])),
                &mut out,
            ),
            "turn/completed" => self.activity(id, "", false, &mut out),
            "item/completed" => {
                let item = &p["item"];
                match string(&item["type"]) {
                    "agentMessage" => {
                        self.commentary.remove(string(&item["id"]));
                        self.speaker = None
                    }
                    "reasoning" => self.speaker = None,
                    "subAgentActivity" => self.status(
                        string(&item["agentThreadId"]),
                        string(&item["kind"]),
                        string(&item["agentPath"]),
                        &mut out,
                    ),
                    "collabAgentToolCall" => {
                        for (k, state) in item["agentsStates"].as_object().into_iter().flatten() {
                            self.status(k, string(&state["status"]), "", &mut out)
                        }
                    }
                    _ => {}
                }
            }
            _ => {}
        }
        if out.is_empty()
            && matches!(
                method,
                "item/started"
                    | "item/completed"
                    | "item/commandExecution/outputDelta"
                    | "item/fileChange/outputDelta"
            )
        {
            out.push(json!({"type":"activity"}));
        }
        out
    }
    fn status(&mut self, id: &str, status: &str, name: &str, out: &mut Vec<Value>) {
        match status {
            "started" | "pendingInit" | "running" => self.activity(id, name, true, out),
            "completed" | "interrupted" | "errored" | "shutdown" | "notFound" => {
                self.activity(id, name, false, out)
            }
            _ => {}
        }
    }
}
fn string(v: &Value) -> &str {
    v.as_str().unwrap_or("")
}
fn resume(claude: bool, id: &str) -> Option<String> {
    if !id.starts_with(|c: char| c.is_ascii_alphanumeric())
        || id.len() > 128
        || !id
            .chars()
            .all(|c| c.is_ascii_alphanumeric() || "_-".contains(c))
    {
        return None;
    }
    Some(format!(
        "{} {id}",
        if claude {
            "claude --resume"
        } else {
            "codex resume"
        }
    ))
}
fn message(
    claude: bool,
    text: &str,
    thread: &str,
    turn: &str,
    effort: &Option<String>,
    id: u64,
) -> Value {
    if claude {
        return json!({"type":"user","message":{"role":"user","content":text}});
    }
    let mut params = json!({"threadId":thread,"input":[{"type":"text","text":text}]});
    let method = if turn.is_empty() {
        if effort.is_some() {
            params["effort"] = json!(effort)
        }
        "turn/start"
    } else {
        params["expectedTurnId"] = json!(turn);
        "turn/steer"
    };
    json!({"id":id,"method":method,"params":params})
}

impl Ui {
    async fn ask(&mut self, text: &str, approval: bool) -> ResultOf<String> {
        self.sequence += 1;
        self.emit(json!({"type":"prompt","text":text,"approval":approval,"id":self.sequence}))
            .await?;
        self.reply(self.sequence).await
    }
    async fn questions(&mut self, questions: &Value, claude: bool) -> ResultOf<Value> {
        let mut answers = json!({});
        for q in questions.as_array().into_iter().flatten() {
            let key = string(&q[if claude { "question" } else { "id" }]);
            if key.is_empty() || q["isSecret"] == true || !q["question"].is_string() {
                return Ok(Value::Null);
            }
            let mut text = string(&q["question"]).to_owned();
            let labels: Vec<_> = q["options"]
                .as_array()
                .into_iter()
                .flatten()
                .filter_map(|v| v["label"].as_str())
                .collect();
            for (i, label) in labels.iter().enumerate() {
                text.push_str(&format!("\n{}  {label}", i + 1))
            }
            let answer = self.ask(&text, false).await?;
            if answer == "\u{1b}" || answer.is_empty() {
                return Ok(Value::Null);
            }
            let value = answer
                .parse::<usize>()
                .ok()
                .and_then(|i| i.checked_sub(1))
                .and_then(|i| labels.get(i))
                .copied()
                .unwrap_or(&answer);
            answers[key] = if claude {
                json!(value)
            } else {
                json!({"answers":[value]})
            };
        }
        Ok(answers)
    }
    async fn request(&mut self, v: &Value, claude: bool, worktrees: bool) -> ResultOf<Value> {
        if claude {
            let r = &v["request"];
            let mut input = r["input"].clone();
            let mut decision = json!({"behavior":"deny","message":"Denied by user."});
            if r["subtype"] == "can_use_tool" && r["tool_name"].is_string() && input.is_object() {
                let allowed = if !worktrees
                    && (matches!(string(&r["tool_name"]), "EnterWorktree" | "ExitWorktree")
                        || uses_worktree(&input))
                {
                    decision["message"] = json!(NO_WORKTREES);
                    false
                } else if r["tool_name"] == "AskUserQuestion" {
                    let a = self.questions(&input["questions"], true).await?;
                    let ok = a.as_object().is_some_and(|o| !o.is_empty());
                    input["answers"] = a;
                    ok
                } else {
                    self.ask(&format!("Claude · {}\n{input}", r["tool_name"]), true)
                        .await?
                        == "y"
                };
                if allowed {
                    decision = json!({"behavior":"allow","updatedInput":input})
                }
            }
            return Ok(
                json!({"type":"control_response","response":{"subtype":"success","request_id":v["request_id"],"response":decision}}),
            );
        }
        let id = &v["id"];
        let result = match string(&v["method"]) {
            "item/tool/requestUserInput" => {
                let a = self.questions(&v["params"]["questions"], false).await?;
                json!({"answers":a.as_object().cloned().unwrap_or_default()})
            }
            "item/commandExecution/requestApproval" | "item/fileChange/requestApproval" => {
                let ok = (worktrees || !uses_worktree(&v["params"]))
                    && self
                        .ask(&format!("Codex · {}\n{}", v["method"], v["params"]), true)
                        .await?
                        == "y";
                json!({"decision":if ok{"accept"}else{"decline"}})
            }
            _ => {
                return Ok(
                    json!({"id":id,"error":{"code":-32601,"message":"Unsupported interactive request"}}),
                );
            }
        };
        Ok(json!({"id":id,"result":result}))
    }
    pub(super) async fn chat(
        &mut self,
        p: &Profile,
        plan: &Plan,
        servers: &[mcp::Server],
        followup: Option<&str>,
    ) -> ResultOf<()> {
        let mut cmd = command(p, plan, &self.backend, servers);
        let previous = followup.and(self.session.clone());
        if p.claude
            && let Some(id) = &previous
        {
            cmd.args(["--resume", id]);
        }
        if let Some(text) = followup {
            self.emit(json!({"type":"user","text":text})).await?;
        } else {
            self.emit(json!({"type":"open","project":env::current_dir().unwrap_or_default().file_name().unwrap_or_default().to_string_lossy(),"session":p.label(),"model":p.model,"effort":p.effort,"lead":plan.lead,"text":plan.text})).await?;
        }
        let mut session = SessionProcess::spawn(cmd).map_err(|e| format!("{}: {e}", p.binary()))?;
        let child = &mut session.0;
        let mut pipe = child.stdin().take().unwrap();
        let mut lines = BufReader::new(child.stdout().take().unwrap()).lines();
        let mut errors = BufReader::new(child.stderr().take().unwrap()).lines();
        let mut stderr = true;
        let mut thread = String::new();
        let mut turn = String::new();
        let mut suffix = String::new();
        let mut stream = Stream {
            lead: plan.lead.clone(),
            ..Default::default()
        };
        let mut id = 3;
        let mut pending = Some(id);
        let mut saved = false;
        let c = p.claude;
        if c {
            send(
                &mut pipe,
                message(
                    true,
                    followup.unwrap_or(&plan.prompt),
                    "",
                    "",
                    &p.effort,
                    id,
                ),
            )
            .await?;
            pending = None
        } else {
            send(&mut pipe,json!({"id":1,"method":"initialize","params":{"clientInfo":{"name":"cockpit","version":"1.0"}}})).await?
        }
        loop {
            let line = tokio::select! {
                _=self.backend.events.closed()=>return Err("closed".into()),
                line=lines.next_line()=>line.map_err(err)?,
                result=errors.next_line(),if stderr=>{
                    if let Some(text)=result.map_err(err)? {if !servers.is_empty(){continue} stream.speaker=None;self.emit(json!({"type":"note","text":text})).await?}else{stderr=false}
                    continue
                }
                answer=self.reply(0),if pending.is_none()=>{
                    let text=answer?;
                    if text=="/exit"{break}
                    stream.speaker=None;
                    self.emit(json!({"type":"user","text":text})).await?;
                    id+=1;
                    if !c&&turn.is_empty(){pending=Some(id)}
                    send(&mut pipe,message(c,&text,&thread,&turn,&p.effort,id)).await?;
                    continue
                }
                _=tokio::time::sleep(std::time::Duration::from_secs(30)),if pending.is_some()=>return Err("Codex neodpovídá.".into())
            };
            let Some(line) = line else {
                return Err(format!("{} ukončil spojení.", p.binary()));
            };
            let Ok(v) = serde_json::from_str::<Value>(&line) else {
                continue;
            };
            if !v["error"].is_null() {
                let error = v["error"].to_string();
                if pending.is_some() {
                    return Err(error);
                }
                stream.speaker = None;
                self.emit(json!({"type":"note","text":error})).await?;
            }
            if !c && v["method"].is_null() {
                match v["id"].as_u64() {
                    Some(1) => {
                        send(&mut pipe, json!({"method":"initialized","params":{}})).await?;
                        let mut params = json!({"cwd":env::current_dir().map_err(err)?});
                        if p.model.is_some() {
                            params["model"] = json!(p.model)
                        }
                        let method = if let Some(id) = &previous {
                            params["threadId"] = json!(id);
                            "thread/resume"
                        } else {
                            "thread/start"
                        };
                        send(&mut pipe, json!({"id":2,"method":method,"params":params})).await?;
                    }
                    Some(2) => {
                        thread = v["result"]["thread"]["id"]
                            .as_str()
                            .ok_or("Chybí ID relace")?
                            .into();
                        if previous.as_ref().is_some_and(|id| id != &thread) {
                            return Err("Provider vrátil jinou relaci.".into());
                        }
                        // Keep any developer instructions configured by the project.
                        let prompt = format!("{}\n\n{}", instructions(plan.worktrees), plan.prompt);
                        send(
                            &mut pipe,
                            message(
                                false,
                                followup.unwrap_or(&prompt),
                                &thread,
                                "",
                                &p.effort,
                                id,
                            ),
                        )
                        .await?;
                    }
                    Some(n) if pending == Some(n) => {
                        turn = v["result"]["turn"]["id"]
                            .as_str()
                            .ok_or("Chybí ID odpovědi")?
                            .into();
                        pending = None
                    }
                    _ => {}
                }
            }
            let session = if c { string(&v["session_id"]) } else { &thread };
            if !saved
                && v["parent_tool_use_id"].is_null()
                && let Some(cmd) = resume(c, session)
            {
                if previous.as_deref().is_some_and(|id| id != session) {
                    return Err("Provider vrátil jinou relaci.".into());
                }
                saved = true;
                if self.slot.is_some() {
                    self.session = Some(session.to_owned());
                }
                self.emit(json!({"type":"resume","text":cmd})).await?;
            }
            if (c && v["type"] == "control_request")
                || (!c && v["method"].is_string() && !v["id"].is_null())
            {
                stream.speaker = None;
                send(&mut pipe, self.request(&v, c, plan.worktrees).await?).await?;
                continue;
            }
            let events = if c {
                stream.claude(&v)
            } else {
                stream.codex(&v, &thread)
            };
            for mut event in events {
                if event["type"] == "text" {
                    if let Value::String(s) = &mut event["text"] {
                        self.filter.chunk(&mut suffix, s)
                    }
                } else if event["type"] != "activity" && !suffix.is_empty() {
                    self.emit(json!({"type":"text","text":std::mem::take(&mut suffix)}))
                        .await?;
                }
                self.emit(event).await?
            }
            if (c && v["type"] == "result")
                || (!c && v["method"] == "turn/completed" && v["params"]["threadId"] == thread)
            {
                if !suffix.is_empty() {
                    self.emit(json!({"type":"text","text":std::mem::take(&mut suffix)}))
                        .await?;
                }
                turn.clear();
                stream.speaker = None;
                stream.streamed = false;
                if let Some(error) = v
                    .pointer("/params/turn/error/message")
                    .and_then(Value::as_str)
                {
                    self.emit(json!({"type":"note","text":error})).await?
                }
                if self.slot.is_some() {
                    self.backend.answers.close();
                    if (c && (v["is_error"] == true || v["subtype"] != "success"))
                        || (!c && v["params"]["turn"]["status"] != "completed")
                    {
                        return Err("Provider nedokončil odpověď.".into());
                    }
                    break;
                }
                self.emit(json!({"type":"ready"})).await?;
            }
        }
        drop(pipe);
        if tokio::time::timeout(std::time::Duration::from_secs(2), child.wait())
            .await
            .is_err()
        {
            let _ = child.start_kill();
        }
        Ok(())
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    #[cfg(unix)]
    #[tokio::test]
    async fn cancelling_a_provider_closes_its_worker_pipes() {
        let mut cmd = Command::new("sh");
        cmd.args(["-c", "sleep 5 & echo ready; wait"]);
        let mut child = SessionProcess::spawn(cmd).unwrap();
        let mut lines = BufReader::new(child.0.stdout().take().unwrap()).lines();
        assert_eq!(lines.next_line().await.unwrap().as_deref(), Some("ready"));
        drop(child);
        let eof = tokio::time::timeout(std::time::Duration::from_secs(2), lines.next_line()).await;
        assert!(
            matches!(eof, Ok(Ok(None))),
            "worker still running after Stop"
        );
    }
    #[test]
    fn resume_only_uses_safe_identifiers() {
        for id in ["", "--help", "abc; echo", "bad\n"] {
            assert!(resume(false, id).is_none())
        }
        assert_eq!(resume(true, "good-1").unwrap(), "claude --resume good-1");
    }
    #[test]
    fn tools_are_distinct_from_public_summaries_and_answers() {
        let mut stream = Stream { lead: "Krang".into(), ..Default::default() };
        let claude = stream.claude(&json!({"type":"assistant","message":{"content":[
            {"type":"tool_use","name":"Bash","input":{"command":"private"}}
        ]}}));
        assert_eq!(claude, [json!({"type":"tool","name":"Krang","text":"Bash"})]);
        let task = stream.claude(&json!({"subtype":"task_progress","description":"Running tests"}));
        assert_eq!(task[0]["type"], "tool");
        let task = stream.claude(&json!({"subtype":"task_progress","summary":"Running Read"}));
        assert_eq!(task[0]["type"], "tool");
        let summary = stream.codex(&json!({"method":"item/reasoning/summaryTextDelta","params":{"delta":"Checking"}}), "root");
        assert_eq!(summary[0]["progress"], true);
        let codex = stream.codex(&json!({"method":"item/started","params":{"threadId":"root","item":{"type":"commandExecution","command":"private"}}}), "root");
        assert_eq!(codex, [json!({"type":"tool","name":"Krang","text":"Příkaz"})]);
        let answer = stream.codex(&json!({"method":"item/agentMessage/delta","params":{"delta":"Done"}}), "root");
        assert_eq!(answer[0]["progress"], false);
    }

    #[test]
    fn tool_progress_signals_activity_without_forwarding_payloads() {
        let mut stream = Stream::default();
        let signal = vec![json!({"type":"activity"})];
        assert_eq!(
            stream.claude(&json!({"type":"tool_progress","tool_name":"private"})),
            signal
        );
        assert_eq!(
            stream.codex(
                &json!({"method":"item/commandExecution/outputDelta","params":{"threadId":"root","delta":"private"}}),
                "root"
            ),
            signal
        );
        assert!(stream.codex(
            &json!({"method":"item/started","params":{"threadId":"other"}}),
            "root"
        ).is_empty());
    }

    #[test]
    fn progress_is_separate_from_answers() {
        let mut stream = Stream::default();
        stream.codex(&json!({"method":"item/started","params":{"item":{"id":"a","type":"agentMessage","phase":"commentary"}}}),"root");
        let delta =
            |id| json!({"method":"item/agentMessage/delta","params":{"itemId":id,"delta":"text"}});
        assert_eq!(stream.codex(&delta("a"), "root")[0]["progress"], true);
        assert_eq!(stream.codex(&delta("b"), "root")[0]["progress"], false);
        assert!(
            stream
                .codex(
                    &json!({"method":"item/reasoning/textDelta","params":{"delta":"private"}}),
                    "root"
                )
                .is_empty()
        );
        assert_eq!(
            stream.claude(&json!({"subtype":"task_progress","summary":"test"}))[0]["progress"],
            true
        );
        assert!(uses_worktree(
            &json!({"command":"git -C . worktree add example"})
        ));
        assert!(uses_worktree(&json!({"isolation":"worktree"})));
        assert!(!uses_worktree(&json!({"command":"git status"})));
    }
    #[test]
    fn providers_normalize_parallel_activity_and_split_text() {
        let (mut a, mut b) = (Stream::default(), Stream::default());
        for id in ["a", "b"] {
            assert_eq!(a.claude(&json!({"message":{"content":[{"name":"Agent","id":id,"input":{"subagent_type":"leonardo","run_in_background":true}}]}})),
                       b.codex(&json!({"method":"thread/started","params":{"thread":{"id":id,"parentThreadId":"root","agentRole":"leonardo"}}}),"root"));
        }
        assert_eq!(a.active["b"], "leonardo #2");
        for (id, text) in [("a", "He"), ("a", "llo"), ("b", "Test"), ("a", "!")] {
            assert_eq!(a.claude(&json!({"parent_tool_use_id":id,"event":{"delta":{"text":text}}})),b.codex(&json!({"method":"item/agentMessage/delta","params":{"threadId":id,"delta":text}}),"root"));
        }
        a.claude(&json!({"message":{"content":[{"type":"tool_result","tool_use_id":"a"}]}}));
        assert_eq!(a.active.len(), 2);
        a.claude(&json!({"subtype":"task_notification","tool_use_id":"a"}));
        assert_eq!(a.active.len(), 1);
        assert!(b.codex(&json!({"method":"item/agentMessage/delta","params":{"threadId":"unrelated","delta":"bad"}}),"root").is_empty());
    }
}
