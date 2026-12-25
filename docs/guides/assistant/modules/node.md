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

### Status of the linked boxes (`msh_status`)

- What it does: Say which linked box answers and what needs attention: a box that does not answer, a key that is not accepted, messages that wait. The owner of the box also hears about copies, backups, certificates, domains, versions and requests to join.
- Reads: The state of the linked boxes and the list of what needs attention, as you see them on the page of the linked boxes.
- Writes: Nothing.
- Approval: It reads only. It changes nothing.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Which boxes answer", "Are the linked boxes on", "Are all boxes on", "Is every box on", "How are the linked boxes", "How are the other boxes", "Mesh status", "What needs my attention on this box", "What needs attention on the box".
- State: Built.

### Check the linked boxes now (`msh_check`)

- What it does: Ask every linked box now if it is there, and send the messages that wait again. Only the owner of the box.
- Reads: The state of the linked boxes.
- Writes: The result of the check, and the messages that waited, sent again. It runs after your approval.
- Approval: It makes a change that you can undo.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Check the linked boxes", "Check all boxes now", "Check the other boxes", "Ask the other boxes now", "Try the other boxes again", "Send the waiting messages again".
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

### What is open on this box (`nbx_ports`)

- What it does: Say which services of this box answer, from where, and which open port is not on the list.
- Reads: What the firewall helper saw on this box.
- Writes: Nothing.
- Approval: It reads only. It changes nothing.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- Words that start it: "What is open on this box", "Which ports are open", "Is the box closed", "How is the firewall".
- State: Built.

### Close the box (`nbx_close`)

- What it does: Close this box to everything that is not on its list. It opens again after two minutes unless you keep it closed.
- Reads: The list of services of this box.
- Writes: The firewall of this box, after you approve it.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Close the box to all else", "Close this box", "Switch on the firewall".
- State: Built.

### Keep the box closed (`nbx_keep`)

- What it does: Keep this box closed after you saw that it still works. Only in the two minutes after you closed it.
- Reads: The state of the firewall.
- Writes: The firewall of this box, after you approve it.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Keep the box closed", "Keep it closed", "Keep the firewall on".
- State: Built.

### Stop blocking (`nbx_open`)

- What it does: Let the firewall of this box only watch again, so nothing is blocked.
- Reads: The state of the firewall.
- Writes: The firewall of this box, after you approve it.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Stop blocking", "Open the firewall", "Switch off the firewall", "Let the firewall only watch".
- State: Built.

### Who reaches a service (`nbx_port_reach`)

- What it does: Say from where one service of this box may be reached: this box only, at home, linked boxes, or everywhere.
- Reads: The list of services of this box.
- Writes: The list of services and the firewall, after you approve it.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Change who reaches a service", "Let everybody reach", "Let only my home reach", "Let linked boxes reach".
- State: Built.

### State of the private network (`pvn_state`)

- What it does: Say whether this box is on the private network, which box is the meeting point, and which boxes are there.
- Reads: The private network of this box.
- Writes: Nothing.
- Approval: It reads only. It changes nothing.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- Words that start it: "How is the private network", "Is this box on the private network", "Which box is the meeting point", "Who is on the private network".
- State: Built.

### Be the meeting point (`pvn_serve`)

- What it does: Make this box a meeting point of the private network. The first one is in use, the others stand ready.
- Reads: The name of this box.
- Writes: The two programs of the private network on this box, after you approve it.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Make this box a meeting point", "Make this box the meeting point", "Start the meeting point".
- State: Built.

### Stop the meeting point (`pvn_stop`)

- What it does: Stop the meeting point on this box. A box that stands ready takes the role.
- Reads: The private network of this box.
- Writes: The meeting point on this box, after you approve it.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Stop the meeting point", "Switch off the meeting point".
- State: Built.

### Join the private network (`pvn_join`)

- What it does: Bring this box onto the private network of a linked box. Give the name of the box when more than one offers it.
- Reads: The meeting points of linked boxes.
- Writes: The private network of this box, after you approve it.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Join the private network", "Use the meeting point of", "Put this box on the private network".
- State: Built.

### Leave the private network (`pvn_leave`)

- What it does: Take this box off the private network. Linked boxes still reach it the way they did before.
- Reads: The private network of this box.
- Writes: The private network of this box, after you approve it.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Leave the private network", "Take this box off the private network".
- State: Built.

### Move the meeting point (`pvn_move`)

- What it does: Give the role of the meeting point to another box that stands ready, or take it to this box when the other one is gone.
- Reads: The boxes on the private network.
- Writes: Which box is the meeting point, after you approve it.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Move the meeting point", "Move the meeting point to", "Take over the meeting point".
- State: Built.

### Move the role by itself (`pvn_itself`)

- What it does: Say whether this box takes the role of the meeting point by itself when the other box is gone.
- Reads: The private network of this box.
- Writes: One switch of this box, after you approve it.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Let the meeting point move", "The meeting point moves by itself", "The meeting point does not move by itself".
- State: Built.

### Come in through a linked box (`pvn_enter`)

- What it does: Let the visitors of this box come in through a linked box that has a public address. The nearest one is used, or the one you name.
- Reads: The linked boxes that let others in, and the names of this box.
- Writes: The way in of this box and the DNS record of its name, after you approve it.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Let visitors come in through a linked box", "Come in through the box", "Use a linked box as the way in".
- State: Built.

### Stop the way in through a linked box (`pvn_enter_stop`)

- What it does: Close the way in through the linked box. Visitors from outside do not reach this box that way any more.
- Reads: The way in of this box.
- Writes: The way in of this box, after you approve it.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Stop coming in through a linked box", "Close the way in through the linked box".
- State: Built.

### Let linked boxes in (`pvn_carry`)

- What it does: Say whether linked boxes may come in through this box, for all of them or for one box that you name.
- Reads: The linked boxes that come in through this box.
- Writes: One switch of this box, after you approve it.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Let linked boxes in through this box", "Do not let linked boxes in through this box", "Stop the way in of the box", "Let the box in again".
- State: Built.

### Devices on the private network (`pvd_list`)

- What it does: Say which of your phones and computers are on the private network, and which need a new code.
- Reads: Your devices on the private network.
- Writes: Nothing.
- Approval: It reads only. It changes nothing.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- Words that start it: "Which of my phones are on the private network", "Which devices are on the private network", "Is my phone on the private network".
- State: Built.

### Remove a device from the private network (`pvd_remove`)

- What it does: Take one of your phones or computers off the private network, for example a lost phone.
- Reads: Your devices on the private network.
- Writes: The list of devices, after you approve it.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Take the device off the private network", "I lost my phone", "Remove the phone from the private network".
- State: Built.

### Internet through this box (`pvd_exit`)

- What it does: Say whether the devices of the household may send all their internet traffic through this box.
- Reads: The private network of this box.
- Writes: One switch of this box, after you approve it.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Send the internet through this box", "Let the devices use the internet through this box", "Do not send the internet through this box", "Switch off the exit node".
- State: Built.

### Let devices of a linked box in (`pvd_let`)

- What it does: Say whether the phones and computers of a linked box of your household may open this box.
- Reads: The boxes that are linked with this box.
- Writes: One switch of this box, after you approve it.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Let the devices of the box open this box", "Do not let the devices of the box open this box".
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
