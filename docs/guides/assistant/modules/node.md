# Assistant module: This box

Written by `php artisan assistant:module-docs` from the tool list of the assistant (`app/Services/Assistant/ToolCatalog.php`). Do not edit by hand.

Health of this box and outside accounts.

## Set up

1. The tools of this module belong to the personal part of the box, which every box runs. A tool is offered only while the box runs its part.
2. Set up one way to reach the assistant. Each way has its own guide: [the app chat, with speech in the browser](../app.md), [a TV or another large screen](../tv.md), [a room speaker or a satellite](../speaker.md), [the phone channels](../phone.md).
3. Open Settings, then Assistant tools (`/settings/tools`). Each person switches the module, or one tool of it, on or off for their own assistant.
4. The owner of the box can switch the module off for everyone on the box. The head of a household can switch it off for the shared display of the household. A switch only takes away: nobody switches on what an owner above them switched off.

## Tools

### Backup status (`bkp_status`)

- What it does: Say whether the backups of this box ran and passed their checks.
- Reads: The backup status of this box: the newest backup of each kind, its check and its copy.
- Writes: Nothing.
- Approval: It reads only. It changes nothing.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- Words that start it: "Did the backup run", "Did the backups run", "Backup status", "How are the backups", "When was the last backup", "Is the backup done".
- State: Built.

### Server status (`server_status`)

- What it does: Read box and service health.
- Reads: Memory, disk and service health of this box.
- Writes: Nothing.
- Approval: It reads only. It changes nothing.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- Words that start it: "Server status", "How is the system doing".
- State: Built.

### Provider admin (Twilio, cloud reads) (`admin`)

- What it does: Allow-listed actions on outside accounts.
- Reads: Account details at an outside provider.
- Writes: Changes at an outside provider, only after you approve them.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- State: Not built yet. The assistant does not offer it.

## Limits

1. The assistant acts as the person who speaks or types. It reads and changes only what that person may read and change.
2. A tool that is switched off is not offered and does not run.
3. A tool that asks first shows a card with what it will do. Nothing happens before you approve the card.
