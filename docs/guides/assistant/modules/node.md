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
- State: Built.

### Connections to offer (`cnl_connections`)

- What it does: Say which outside services are connected, put off or not wanted. Put one off with a reminder tonight, tomorrow, at the weekend or next week, say no to one, or offer one again.
- Reads: The names of your connected services and your answers for the others. No key.
- Writes: Your answer for one connection, and one task with the reminder.
- Approval: It makes a change that you can undo.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- Words that start it: "What is connected", "Which accounts are connected", "What are my connections", "List my connections", "What did I put off", "Which connections did I put off".
- State: Built.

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

### Mail line and names at home (`nbx_status`)

- What it does: Say how the mail line of this box and its names at home stood at the last test.
- Reads: The last test of the mail line and of the names at home.
- Writes: Nothing.
- Approval: It reads only. It changes nothing.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- Words that start it: "How is the mail line", "Mail line status", "Is the mail port open", "Is port 25 open", "How are the names at home".
- State: Built.

### Test the mail line (`nbx_mail_test`)

- What it does: Test if this box can send mail to other mail servers, and if mail from outside reaches it.
- Reads: The answer of two mail servers and of one linked box.
- Writes: The result of the test, after you approve it.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Test the mail line", "Test my mail line", "Test the mail port", "Test port 25".
- State: Built.

### Write the mail records (`nbx_records`)

- What it does: Put the DNS records of the mail names of this box in place, where this box may write them.
- Reads: The mail names of this box and their DNS records.
- Writes: The mail records in the DNS, after you approve it. A record a person made stays.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Write the mail records", "Publish the mail records", "Put the mail records in place".
- State: Built.

### Test the names at home (`nbx_names_test`)

- What it does: Look if each name of your boxes goes straight to its box on the home network.
- Reads: The answer of the DNS server at home, and of each linked box.
- Writes: The result of the test, after you approve it.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Test the names at home", "Check the names at home", "Test the local names".
- State: Built.

### Make a tunnel (`nbx_tunnel`)

- What it does: Make a tunnel so that people reach this box from outside at one name. This box must keep the DNS key of the domain. Give the full name.
- Reads: The domain and the tunnels of your account at the DNS provider.
- Writes: One tunnel and one DNS record at the provider, and the outside address of this box, after you approve it.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Make a tunnel for", "Make the tunnel for", "Make me a tunnel for", "Open a tunnel for".
- State: Built.

### Bridges to outside chats (`brg_status`)

- What it does: Say which bridges to outside chats run on this box: WhatsApp, Signal, Telegram and Discord.
- Reads: The last report of the box on each bridge.
- Writes: Nothing.
- Approval: It reads only. It changes nothing.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- Words that start it: "Which bridges run", "Which chat bridges run", "Status of the bridges", "Does the WhatsApp bridge run", "Does the Signal bridge run", "Does the Telegram bridge run", "Does the Discord bridge run".
- State: Built.

### Start a bridge (`brg_start`)

- What it does: Start the bridge to WhatsApp, Signal, Telegram or Discord on this box. Only the owner of the box.
- Reads: Whether the bridge has what it needs.
- Writes: One request to start the program, after you approve it.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Start the WhatsApp bridge", "Start the Signal bridge", "Start the Telegram bridge", "Start the Discord bridge", "Turn on the bridge to", "Start the bridge to".
- State: Built.

### Stop a bridge (`brg_stop`)

- What it does: Stop the bridge to WhatsApp, Signal, Telegram or Discord on this box. The chats that are here stay. Only the owner of the box.
- Reads: Nothing.
- Writes: One request to stop the program, after you approve it.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Stop the WhatsApp bridge", "Stop the Signal bridge", "Stop the Telegram bridge", "Stop the Discord bridge", "Turn off the bridge to", "Stop the bridge to".
- State: Built.

### Linked chat accounts (`brg_accounts`)

- What it does: Say which of your own WhatsApp, Signal, Telegram and Discord accounts are linked to this box, and if a link must be made again.
- Reads: The state of your own links. No message is read.
- Writes: Nothing.
- Approval: It reads only. It changes nothing.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Which chat accounts are linked", "Is my WhatsApp linked", "Is my Signal linked", "Is my Telegram linked", "Is my Discord linked", "Does my WhatsApp link work".
- State: Built.

### Unlink a chat account (`brg_unlink`)

- What it does: Unlink your own WhatsApp, Signal, Telegram or Discord account from this box. The chats that are here stay.
- Reads: The state of your own links.
- Writes: It signs your account out of the bridge, after you approve it.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Unlink my WhatsApp", "Unlink my Signal", "Unlink my Telegram", "Unlink my Discord", "Take my WhatsApp off this box", "Take my Signal off this box".
- State: Built.

### Delete stored outside chats (`brg_forget`)

- What it does: Delete the WhatsApp, Signal, Telegram or Discord chats that stayed on this box after you unlinked the account.
- Reads: The number of your chats of that service.
- Writes: It deletes these chats from this box, after you approve it. This cannot be undone.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Delete my WhatsApp chats from this box", "Delete my Signal chats from this box", "Delete my Telegram chats from this box", "Delete my Discord chats from this box", "Delete the chats of my WhatsApp".
- State: Built.

### Call an outside chat (`brg_call`)

- What it does: Post a link to a call in one of your WhatsApp, Signal, Telegram or Discord chats. The people open it in a browser and need no account.
- Reads: The names of your outside chats.
- Writes: One call room of yours and one message in that chat, after you approve it.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Send a call link to", "Post a call link in", "Post a call link to", "Send the link of a call to", "Start a group call with".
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
