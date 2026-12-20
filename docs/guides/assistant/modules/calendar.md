# Assistant module: Calendar

Written by `php artisan assistant:module-docs` from the tool list of the assistant (`app/Services/Assistant/ToolCatalog.php`). Do not edit by hand.

Reads your events and books new ones.

## Set up

1. The tools of this module belong to the personal part of the box, which every box runs. A tool is offered only while the box runs its part.
2. Set up one way to reach the assistant. Each way has its own guide: [the app chat, with speech in the browser](../app.md), [a TV or another large screen](../tv.md), [a room speaker or a satellite](../speaker.md), [the phone channels](../phone.md).
3. Open Settings, then Assistant tools (`/settings/tools`). Each person switches the module, or one tool of it, on or off for their own assistant.
4. The owner of the box can switch the module off for everyone on the box. The head of a household can switch it off for the shared display of the household. A switch only takes away: nobody switches on what an owner above them switched off.

## Tools

### Agenda (`agenda`)

- What it does: Read today's and this week's events.
- Reads: Your calendar and the calendars your household shares.
- Writes: Nothing.
- Approval: It reads only. It changes nothing.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- Words that start it: "What is on today", "What is my week".
- Guest: a guest at a shared display may use it to read only.
- State: Built.

### Scheduling (`schedule`)

- What it does: Book an event on the calendar. Asks the owner first.
- Reads: Nothing.
- Writes: One new event on your own calendar, after you approve it.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Book a meeting".
- State: Built.

## Limits

1. The assistant acts as the person who speaks or types. It reads and changes only what that person may read and change.
2. A tool that is switched off is not offered and does not run.
3. A tool that asks first shows a card with what it will do. Nothing happens before you approve the card.
