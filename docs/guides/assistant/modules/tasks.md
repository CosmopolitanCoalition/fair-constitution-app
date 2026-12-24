# Assistant module: Tasks

Written by `php artisan assistant:module-docs` from the tool list of the assistant (`app/Services/Assistant/ToolCatalog.php`). Do not edit by hand.

Reads, adds and changes tasks.

## Set up

1. The tools of this module belong to the personal part of the box, which every box runs. A tool is offered only while the box runs its part.
2. Set up one way to reach the assistant. Each way has its own guide: [the app chat, with speech in the browser](../app.md), [a TV or another large screen](../tv.md), [a room speaker or a satellite](../speaker.md), [the phone channels](../phone.md).
3. Open Settings, then Assistant tools (`/settings/tools`). Each person switches the module, or one tool of it, on or off for their own assistant.
4. The owner of the box can switch the module off for everyone on the box. The head of a household can switch it off for the shared display of the household. A switch only takes away: nobody switches on what an owner above them switched off.

## Tools

### Tasks and reminders (`tasks`)

- What it does: List open tasks and add a task.
- Reads: Your open tasks and the lists your household shares.
- Writes: New tasks on your own list.
- Approval: It makes a change that you can undo.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- Words that start it: "Add a task", "Remind me".
- Guest: a guest at a shared display may use it to read only.
- Routines: a routine step may run it with no card when the owner approved that step while building the routine.
- State: Partly built.

### Read a task list (`tsk_list`)

- What it does: Read one task of a list by its number: its status, what blocks it, the tasks it waits on, who does it and its last change. Or read the open tasks, the blocked tasks, or the tasks given to the person.
- Reads: Your task lists, and the lists of your households and organizations that you may see.
- Writes: Nothing.
- Approval: It reads only. It changes nothing.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- Words that start it: "Status of task", "What is blocked", "Which tasks are blocked", "Which tasks are given to me".
- State: Built.

### Change a task of a list (`tsk_change`)

- What it does: Change one task of a list by its number: its status, its note, what blocks it, who does it, its section, or a task it waits on. Or add a task to a list. The history of the task names the assistant and you.
- Reads: The task and its list.
- Writes: The task and one line of its history, on a list that you may change.
- Approval: It makes a change that you can undo.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- Words that start it: "Set task", "Give task", "Note on task", "Assign task".
- State: Built.

## Limits

1. The assistant acts as the person who speaks or types. It reads and changes only what that person may read and change.
2. A tool that is switched off is not offered and does not run.
3. A tool that asks first shows a card with what it will do. Nothing happens before you approve the card.
