# Assistant module: Watches

Written by `php artisan assistant:module-docs` from the tool list of the assistant (`app/Services/Assistant/ToolCatalog.php`). Do not edit by hand.

Tells you when something happens: a measure crosses a value, a device changes, a timer ends or an event starts.

## Set up

1. The tools of this module belong to the personal part of the box, which every box runs. A tool is offered only while the box runs its part.
2. Set up one way to reach the assistant. Each way has its own guide: [the app chat, with speech in the browser](../app.md), [a TV or another large screen](../tv.md), [a room speaker or a satellite](../speaker.md), [the phone channels](../phone.md).
3. Open Settings, then Assistant tools (`/settings/tools`). Each person switches the module, or one tool of it, on or off for their own assistant.
4. The owner of the box can switch the module off for everyone on the box. The head of a household can switch it off for the shared display of the household. A switch only takes away: nobody switches on what an owner above them switched off.

## Tools

### Watches (`wch_watches`)

- What it does: Make, list and cancel your own watches. A watch tells you once when something happens, or every time if you say so. Give the person's words in text, for example: tell me if WAN latency goes above 80 ms, tell me when the front door opens, list my watches, cancel that watch.
- Reads: The measures of your monitoring service, the states of your devices in Home Assistant, your timers and your calendar, as far as you let the assistant read them.
- Writes: Your own watches. Nothing in the outside service.
- Approval: It makes a change that you can undo.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- State: Built.

## Limits

1. The assistant acts as the person who speaks or types. It reads and changes only what that person may read and change.
2. A tool that is switched off is not offered and does not run.
3. A tool that asks first shows a card with what it will do. Nothing happens before you approve the card.
