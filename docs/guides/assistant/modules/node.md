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
