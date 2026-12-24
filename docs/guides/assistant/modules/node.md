# Assistant module: This box

Written by `php artisan assistant:module-docs` from the tool list of the assistant (`app/Services/Assistant/ToolCatalog.php`). Do not edit by hand.

Health of this box and outside accounts.

## Set up

1. The tools of this module belong to the personal part of the box, which every box runs. A tool is offered only while the box runs its part.
2. Set up one way to reach the assistant. Each way has its own guide: [the app chat, with speech in the browser](../app.md), [a TV or another large screen](../tv.md), [a room speaker or a satellite](../speaker.md), [the phone channels](../phone.md).
3. Open Settings, then Assistant tools (`/settings/tools`). Each person switches the module, or one tool of it, on or off for their own assistant.
4. The owner of the box can switch the module off for everyone on the box. The head of a household can switch it off for the shared display of the household. A switch only takes away: nobody switches on what an owner above them switched off.

## Tools

### Code changes (`cdw_change`)

- What it does: Ask the coding agent of this box for a change of its code, or say where the newest change request stands. Give the person's words in text, for example: change the code so that the task page shows the due day, how is my code change going, show my code changes. To file a change whose words have another form, give the change in request. Only an owner of the box can ask. The owner reads and approves each change on the code changes page; this tool cannot approve one.
- Reads: The change requests of this box and what the coding agent printed.
- Writes: One new change request. No code of the box changes before the owner approves it on the page.
- Approval: It makes a change that you can undo.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- Words that start it: "Change the code", "Make a code change", "Ask the coding agent", "How is my code change going", "Show my code changes".
- State: Built.

### Backup status (`bkp_status`)

- What it does: Say whether the backups of this box ran and passed their checks.
- Reads: The backup status of this box: the newest backup of each kind, its check and its copy.
- Writes: Nothing.
- Approval: It reads only. It changes nothing.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- Words that start it: "Did the backup run", "Did the backups run", "Backup status", "How are the backups", "When was the last backup", "Is the backup done".
- State: Built.

### Backups: run, plan and test (`bkp_act`)

- What it does: Start a backup now, set how often a kind of backup runs, test that the newest backup can be restored, or let the backup drive go so it can be unplugged. A card shows the act first, and it runs only after you approve it.
- Reads: The plan of the backups and the place they go to.
- Writes: The plan of a backup, or the start of one backup or one restore test, after you approve it.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Back up the whole database", "Back up the database", "Back up the messages", "Back up the files", "Copy the whole database", "Turn off the database backup", "Stop the database backup", "Test the backup", "Test the backups", "Test the restore", "Test a restore", "Run a restore test", "Unplug the backup drive", "Get the backup drive ready to unplug", "Let the backup drive go", "Use the backup drive again".
### Map data status (`mbd_status`)

- What it does: Say whether this box holds the map and the communities of Earth, and how far a download is.
- Reads: The state of the map data files of this box and of their download.
- Writes: Nothing.
- Approval: It reads only. It changes nothing.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- Words that start it: "Do we have the map data", "Is the map of Earth here", "Is the map data here", "How far is the map data", "Map data status".
- State: Built.

### Get the map data (`mbd_get`)

- What it does: Ask this box to download the map and the communities of Earth from another box, in the background. Only the owner of the box.
- Reads: The state of the map data files of this box.
- Writes: The request for the files. The download starts after your approval.
- Approval: It makes a change that you can undo.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- Words that start it: "Get the map data now", "Download the map of Earth", "Download the map data", "Start the map data download".
- State: Built.

### Stop the map data download (`mbd_stop`)

- What it does: Stop the download of the map data. The part that is here stays. Only the owner of the box.
- Reads: The state of the map data files of this box.
- Writes: The stop of the download.
- Approval: It makes a change that you can undo.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- Words that start it: "Stop the map data download", "Stop downloading the map", "Halt the map data".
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
