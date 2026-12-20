# Assistant module: The item in front of you

Written by `php artisan assistant:module-docs` from the tool list of the assistant (`app/Services/Assistant/ToolCatalog.php`). Do not edit by hand.

Tells you about the election, bill, petition, court case, organization or place you have open.

## Set up

1. The tools of this module belong to the personal part of the box, which every box runs. A tool is offered only while the box runs its part.
2. Set up one way to reach the assistant. Each way has its own guide: [the app chat, with speech in the browser](../app.md), [a TV or another large screen](../tv.md), [a room speaker or a satellite](../speaker.md), [the phone channels](../phone.md).
3. Open Settings, then Assistant tools (`/settings/tools`). Each person switches the module, or one tool of it, on or off for their own assistant.
4. The owner of the box can switch the module off for everyone on the box. The head of a household can switch it off for the shared display of the household. A switch only takes away: nobody switches on what an owner above them switched off.

## Tools

### What is this (`this_item`)

- What it does: Tell about the one election, race, bill, petition, court case, organization or place the person has open: its name, its state, its dates and what the person can do there. Give the kind and the id of the item.
- Reads: The public facts of the item you have open, and your own standing on it.
- Writes: Nothing.
- Approval: It reads only. It changes nothing.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- State: Built.

### Save this to my notes (`this_keep`)

- What it does: Save the election, race, bill, petition, court case, organization or place the person has open as one note of their own. Asks the owner first. Give the kind and the id of the item.
- Reads: The public facts of the item you have open.
- Writes: One new note of your own, after you approve it.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- State: Built.

## Limits

1. The assistant acts as the person who speaks or types. It reads and changes only what that person may read and change.
2. A tool that is switched off is not offered and does not run.
3. A tool that asks first shows a card with what it will do. Nothing happens before you approve the card.
