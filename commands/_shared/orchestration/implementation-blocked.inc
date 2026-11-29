# A `donatello` implementation blocked by the sandbox

Extracted from `commands/_shared/krang-workflow.inc` so the orchestrator does not carry it on every run. **Loading trigger:** `donatello` returns `Blocked: sandbox denied file write` in step 5. A section, a step, or a bullet this file names *above* or *below* without a file is in `commands/_shared/krang-workflow.inc`.

### `Blocked: sandbox denied file write`

If `donatello` returns `Blocked: sandbox denied file write` instead, **stop and escalate that blocker to the user with its remediation** (enable subagent file writes — see `docs/agents.md` *Troubleshooting — subagent file writes blocked*); never implement the change yourself in your own context to work around the denial (`@rules/compound-engineering/general.md` *Blocked delegation is a hard stop*). Run *Run cleanup* before that stop as well — the four scratch files (its `## PID` ownership gate is what clears them, and it passes here: this run wrote the brief and its own `mkdir` on the lock succeeded)
**and** the write-lock release (`rm -rf .claude/run/.krang-write.lock`), because this instance did acquire the lock earlier in this step, so it is the one that must give it back.

**Allowed mode keeps this stop.** While helper agents are allowed, this blocker is never a reason to implement in this session. Only a project that forbids helper agents runs the implementation in the session (`commands/_shared/orchestration/helper-agents.inc` *Allowed — nothing changes*).
