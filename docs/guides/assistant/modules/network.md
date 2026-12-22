# Assistant module: Machines and network

Written by `php artisan assistant:module-docs` from the tool list of the assistant (`app/Services/Assistant/ToolCatalog.php`). Do not edit by hand.

Reads the open Zabbix problems, acknowledges one after you approve it, graphs a measure and finds the access point of a device.

## Set up

1. The tools of this module belong to the personal part of the box, which every box runs. A tool is offered only while the box runs its part.
2. Set up one way to reach the assistant. Each way has its own guide: [the app chat, with speech in the browser](../app.md), [a TV or another large screen](../tv.md), [a room speaker or a satellite](../speaker.md), [the phone channels](../phone.md).
3. Open Settings, then Assistant tools (`/settings/tools`). Each person switches the module, or one tool of it, on or off for their own assistant.
4. The owner of the box can switch the module off for everyone on the box. The head of a household can switch it off for the shared display of the household. A switch only takes away: nobody switches on what an owner above them switched off.

## Tools

### Open machine problems (`nvc_problems`)

- What it does: Read the open Zabbix problems aloud, one sentence each, with the machine and the time each one started, and say which of the devices this box watches itself (SNMP) are offline.
- Reads: The open problems of the Zabbix connections and the watched devices you may use: your own, and those of your household or organization.
- Writes: Nothing.
- Approval: It reads only. It changes nothing.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- Words that start it: "What problems are open", "Which problems are open", "Any open problems", "Read the open problems", "Which devices are offline".
- State: Built.

### Acknowledge a machine problem (`nvc_ack`)

- What it does: Acknowledge one open Zabbix problem. Give words from its name in problem, for example disk. With one match a card shows the problem, and Zabbix is told only after you approve it. With more than one match it asks which.
- Reads: The open problems of the Zabbix connections you may use.
- Writes: One acknowledgement in Zabbix with a note that names you, after you approve the card.
- Approval: It makes a change that you can undo.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Acknowledge the", "Acknowledge".
- State: Built.

### Graph a measure (`nvc_graph`)

- What it does: Draw a line chart of one Zabbix measure for the last hour, day or week on your screen, and say the low, the high and the latest value. Give the measure and the range.
- Reads: The history of one measure of the Zabbix connections you may use, in a bounded number of points.
- Writes: Nothing. The chart shows on your screen for a short time.
- Approval: It reads only. It changes nothing.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- Words that start it: "Show a graph of", "Make a graph of", "Show me a graph of".
- State: Built.

### Which access point (`nvc_ap`)

- What it does: Name the access point a device is on and its signal. Give the name of the device.
- Reads: The clients of the UniFi connections you may use, and the device table of the box.
- Writes: Nothing.
- Approval: It reads only. It changes nothing.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- Words that start it: "Which access point is", "What access point is", "Which ap is".
- State: Built.

## Limits

1. The assistant acts as the person who speaks or types. It reads and changes only what that person may read and change.
2. A tool that is switched off is not offered and does not run.
3. A tool that asks first shows a card with what it will do. Nothing happens before you approve the card.
