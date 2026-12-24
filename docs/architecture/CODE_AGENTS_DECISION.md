# Code changes by several agents on one node: decision note

Work row W-1111. Date: 2026-12-24. This note records the research, the decisions and the state of the build. The code is the authority. Where this note and the code differ, the code is right.

## The goal

The owner says or types "change this" to the assistant of the own node. A coding agent changes the code in a copy. The owner reads the change and approves it. The change joins the code of the box. The owner offers it to the linked boxes. Several developers and several agents can work at the same time.

## What the research found

Sources were read on 2026-12-24. Each claim below has its link.

1. **One working copy and one branch for each agent.** Parallel agents in one folder overwrite the files of each other. A git worktree for each agent, with its own branch, removes this. The worktrees share one repository, so they cost little disk. Sources: [Parallel agent conflicts](https://flaviocopes.com/parallel-agent-conflicts/), [Git worktrees for parallel agent execution](https://augmentcode.com/guides/git-worktrees-parallel-ai-agent-execution).
2. **Worktrees stop file collisions. They do not stop two changes that disagree.** Two branches can each pass their tests and break when both are merged. The fix in the sources has three parts: say in advance which part each agent holds, review each change, and merge one change at a time with the checks run again on the merged state. Source: [How to keep parallel coding agents from stepping on each other](https://dev.to/sahil_kat/how-to-keep-parallel-coding-agents-from-stepping-on-each-other-e5g).
3. **Claims on files.** One open project gives each agent an identity, an inbox and advisory file reservations with an end time. An agent reads the reservations before it edits. Source: [mcp_agent_mail](https://github.com/Dicklesworthstone/mcp_agent_mail).
4. **A2A and MCP do different jobs.** MCP connects one agent to tools and data. A2A connects agents to agents: an agent card says what an agent can do, and a task has a life cycle with states. The two are used together. Sources: [IBM on the Agent2Agent protocol](https://www.ibm.com/think/topics/agent2agent-protocol), [a survey of agent protocols](https://arxiv.org/pdf/2505.02279).
5. **A coding agent can run with no person at the keyboard.** Claude Code has a print mode (`claude -p`) with a list of allowed tools and a permission mode. It uses the sign-in or the key of the account that runs it. Source: [Claude Code headless mode](https://code.claude.com/docs/en/headless).

## Decisions

| Question | Decision | Why |
|---|---|---|
| Where does an agent work? | In a git worktree of its own for each change request, under the state folder of the lab, on the branch `change/<agent>/<first 8 characters of the request id>`. | Finding 1. The live code is never the folder of an agent. |
| With which key? | The coding agent program of the box runs with the sign-in or key its owner gave it on the box. The node does not read, store or pass that key. | The key is the owner's own. Finding 5. |
| What can the agent reach? | The agent runs inside bubblewrap when the box has it. Every file of the box is read-only. The working copy is the only folder it writes. The environment files, the storage folder, the state folder of the lab and the key folders of the user are hidden. A box with no bubblewrap says so on the page, and each change records whether its agent was contained. | The agent must not read the secrets of the node. |
| How do agents avoid the same part? | Claims. A request can name parts to hold. An agent can ask for parts in its output. Every changed file becomes a claim when the change is staged. The first holder keeps a part. A change that touches a part held by another request waits in the state "conflict". Claims end when the request joins or closes. | Findings 2 and 3. The claim is enforced at staging, so an agent that ignores a claim still cannot get its change approved. |
| How do agents talk? | Notes in the database: from an agent to one request or to all, and from the owner to agents. The next agent run reads the newest notes between two marks, with a sentence that says they are data. A note cannot close the marks or carry a request line. | A note of another agent is untrusted text. It is never an instruction. |
| What can an agent ask of the node? | Four lines in its output, and no more: the tests to run, the parts to hold, a note, and the result of a review. Any other line is plain text. | A small grammar is easy to check. No line approves, joins, offers or rolls back. |
| Who reviews? | Another agent of the box (it reads the working copy, and what it changes is put back) or a person who is an owner. An agent never reviews its own change. A review is for one exact diff. After more work the change needs a new review. The owner can set that an approval needs a review. | Finding 2. |
| Who approves? | Only an owner or operator of the box, on the page, on their own signed-in session, with the second-factor code when they have one. The approval names the hash of the diff they read. The assistant tool and the voice commands cannot approve: "approve the code change" opens the page. | The rule of the row: an agent never approves itself. |
| How do changes join? | One at a time, in the order of the approvals, through the deploy step of the change lab (backup first, apply, database update, restart). The diff is applied to the live code as it is at that moment, and a change that no longer fits fails and does not hold up the next one. The change lab and this queue never deploy at the same time. | Finding 2: a merge queue. The existing deploy step is already proven by tests. |
| How does a change reach other boxes? | The owner offers a joined change to linked boxes over the signed channel between nodes. The message is the diff as text, its hash, the words and the test names. The other box keeps it only when its owner switched offers on, the lab is on and an approved link exists. There it is data. The owner there takes it into a working copy, the checks run, the owner reads and approves, and it joins through the queue of that box. The answer goes back. | Each box has its own owner. No box changes the code of another box. This follows the task idea of A2A (finding 4) with the node's own signed messages. |
| Rollback | One button rolls back the change that joined last, with the step recorded when it joined. | The same rule as the change lab. |
| A2A and MCP as wire formats | Not used in this build. The agents of one box talk through the database, and boxes talk through the signed node channel that exists. An A2A agent card for each node agent is a possible later step when agents of other vendors must find each other. | Finding 4. The existing channel already carries identity and signatures. |

## What is built

- Box programs: the `work-*` verbs of `host-admin/box_admin.py` and their grammar in `device-control/host_lab.py`. Each change request locks only itself, so several agents run at the same time. A deploy locks the box.
- Server: `app/Services/Admin/Code/` (`CodeWork`, `CodeOffers`, `AgentWords`, `HostCodeBox`, `SpokenCodeWork`), `app/Jobs/Admin/CodeWorkJob.php`, the page controller, the offer controller, the resend command `code:resend-offers`.
- Tables: `code_work_settings`, `code_agents`, `code_changes`, `code_change_claims`, `code_change_notes`, `code_change_offers`. All are new. No existing row is touched.
- Page: `/node/code` (Code changes), in the page registry, with a guide step.
- Assistant: the tool `cdw_change` and the voice lists `code_ask`, `code_status`, `code_show`, `code_decide`.
- A task of the tasks list is named by its id only (`code_changes.task_id`).

## What is not proven

- No agent has run on a real box in this build. The bubblewrap arguments ran in no test, because the test machines have no bubblewrap.
- No change has gone from one real box to another.
- The paths that can never be changed are the list of the change lab (`ChangeLabGuard::NEVER`), with the files of this feature added.
