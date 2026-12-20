# Assistant module: Community

Written by `php artisan assistant:module-docs` from the tool list of the assistant (`app/Services/Assistant/ToolCatalog.php`). Do not edit by hand.

Reads the public record of the communities you live in.

## Set up

1. The tools of this module belong to the personal part of the box, which every box runs and to the community part of the box. A tool is offered only while the box runs its part.
2. Set up one way to reach the assistant. Each way has its own guide: [the app chat, with speech in the browser](../app.md), [a TV or another large screen](../tv.md), [a room speaker or a satellite](../speaker.md), [the phone channels](../phone.md).
3. Open Settings, then Assistant tools (`/settings/tools`). Each person switches the module, or one tool of it, on or off for their own assistant.
4. The owner of the box can switch the module off for everyone on the box. The head of a household can switch it off for the shared display of the household. A switch only takes away: nobody switches on what an owner above them switched off.

## Tools

### Open elections (`community_elections`)

- What it does: List the elections that are open for you now, with the stage, the closing time and the page of each.
- Reads: The elections of the places you are a resident of.
- Writes: Nothing.
- Approval: It reads only. It changes nothing.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- Words that start it: "Which elections are open", "Elections open", "Any elections", "Can I vote".
- State: Built.

### My representatives (`community_representatives`)

- What it does: Name the members who represent you, for each of your places and each chamber.
- Reads: The seated members of the legislatures of the places you are a resident of.
- Writes: Nothing.
- Approval: It reads only. It changes nothing.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- Words that start it: "Who represents me", "My representatives".
- State: Built.

### Bill status (`community_bills`)

- What it does: Give the status of a bill you name, or of the newest bills in your legislatures. Give the name of the bill in query.
- Reads: The bills of the legislatures of the places you are a resident of.
- Writes: Nothing.
- Approval: It reads only. It changes nothing.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- Words that start it: "Bill status", "Status of the bill", "Status of bill", "Bills in my legislature".
- State: Built.

### Meeting agenda (`community_meeting`)

- What it does: Give the time and the agenda of the next meeting of your legislature, or of a place or committee you name in body.
- Reads: The sessions and committee meetings of the legislatures of the places you are a resident of.
- Writes: Nothing.
- Approval: It reads only. It changes nothing.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- Words that start it: "Meeting agenda", "Next meeting", "Next session", "Agenda of the".
- State: Built.

### My cases (`community_cases`)

- What it does: List the court cases you are a party to, where each one stands and its next step.
- Reads: The cases in which you are an active party. Never the cases of another person.
- Writes: Nothing.
- Approval: It reads only. It changes nothing.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "My cases", "My court cases".
- State: Built.

### My balance (`community_balance`)

- What it does: Give the balance of your wallet and your last entries.
- Reads: Your own wallet and its newest entries. Never the wallet of another person.
- Writes: Nothing.
- Approval: It reads only. It changes nothing.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "My balance", "What is my balance".
- State: Built.

### New laws where I live (`rtn_new_laws`)

- What it does: Read the newest laws in force in the places where you are a resident.
- Reads: The public record of laws of the communities you live in.
- Writes: Nothing.
- Approval: It reads only. It changes nothing.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- State: Built.

## Limits

1. The assistant acts as the person who speaks or types. It reads and changes only what that person may read and change.
2. A tool that is switched off is not offered and does not run.
3. A tool that asks first shows a card with what it will do. Nothing happens before you approve the card.
