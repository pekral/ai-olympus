use super::*;
use project::Plan;
use std::sync::Arc;
use tokio::task::JoinSet;

const RETRY: &str = "Relace se právě uzavírá. Odešlete zprávu znovu.";

struct Review {
    plan: Arc<Plan>,
    session: Option<String>,
    input: Option<Sender<(u64, String)>>,
}

impl Ui {
    // Only the scheduler starts reviews. Reading an earlier conversation never
    // starts a provider. A follow-up reopens its saved thread on demand.
    pub(super) async fn run_queue(
        &mut self,
        profile: Profile,
        plans: Vec<Plan>,
        servers: Vec<mcp::Server>,
        labels: Vec<String>,
    ) -> ResultOf<()> {
        self.sequence += 1;
        let run = self.sequence;
        let total = plans.len();
        self.emit(json!({"type":"queue","id":run,"labels":labels,"links":plans.iter().map(|p|&p.text).collect::<Vec<_>>(),"model":profile.model,"effort":profile.effort})).await?;
        let mut reviews: Vec<_> = plans
            .into_iter()
            .map(|plan| Review {
                plan: Arc::new(plan),
                session: None,
                input: None,
            })
            .collect();
        let profile = Arc::new(profile);
        let servers = Arc::new(servers);
        let mut tasks = JoinSet::new();
        let mut start = Some((0, None::<String>));
        loop {
            if let Some((index, message)) = start.take() {
                let review = &mut reviews[index];
                let (input, answers) = async_channel::bounded(32);
                review.input = Some(input);
                let mut worker = Ui {
                    backend: Backend {
                        answers,
                        ..self.backend.clone()
                    },
                    sequence: 0,
                    filter: redaction::Redaction::new(&servers),
                    slot: Some(index),
                    session: review.session.clone(),
                };
                let (profile, servers, plan) =
                    (profile.clone(), servers.clone(), review.plan.clone());
                tasks.spawn(async move {
                    let result = worker
                        .chat(&profile, &plan, &servers, message.as_deref())
                        .await;
                    (index, message.is_none(), worker.session, result)
                });
            }
            tokio::select! {
                _=self.backend.events.closed()=>return Err("closed".into()),
                result=tasks.join_next(),if !tasks.is_empty()=>{
                    let (i,initial,session,result)=result.unwrap().map_err(|_|"Relace byla přerušena.")?;
                    // The provider may have completed while a follow-up was in transit.
                    if reviews[i].input.take().is_some_and(|input| !input.is_empty()) {
                        self.toast("warning", RETRY).await?;
                    }
                    reviews[i].session=session;
                    let mut error=result.err();
                    if let Some(e)=&mut error{self.filter.mask(e)}
                    self.emit(json!({"type":"review_end","slot":i,"initial":initial,"error":error,"resumable":reviews[i].session.is_some()})).await?;
                    if initial && error.is_none() && i+1<total{start=Some((i+1,None))}
                }
                answer=self.reply(run)=>{
                    let Ok((index,request,text))=serde_json::from_str::<(usize,u64,String)>(&answer?) else{continue};
                    let Some(review)=reviews.get(index) else{continue};
                    if request==0 && text=="/exit"{return Ok(())}
                    if let Some(input)=&review.input{
                        if input.try_send((request,text)).is_err(){
                            self.toast("warning", RETRY).await?;
                        }
                    }else if request==0 && review.session.is_some(){
                        start=Some((index,Some(text)));
                    }
                }
            }
        }
    }
}
