# Assistant module: My settings

Written by `php artisan assistant:module-docs` from the tool list of the assistant (`app/Services/Assistant/ToolCatalog.php`). Do not edit by hand.

Changes one of a short list of your own settings, after you approve it.

## Set up

1. The tools of this module belong to the personal part of the box, which every box runs. A tool is offered only while the box runs its part.
2. Set up one way to reach the assistant. Each way has its own guide: [the app chat, with speech in the browser](../app.md), [a TV or another large screen](../tv.md), [a room speaker or a satellite](../speaker.md), [the phone channels](../phone.md).
3. Open Settings, then Assistant tools (`/settings/tools`). Each person switches the module, or one tool of it, on or off for their own assistant.
4. The owner of the box can switch the module off for everyone on the box. The head of a household can switch it off for the shared display of the household. A switch only takes away: nobody switches on what an owner above them switched off.

## Tools

### How you show on the map (`mpc_read`)

- What it does: Say how the person shows on the map and who sees it. The operator also hears it for this box.
- Reads: Your own map choice.
- Writes: Nothing.
- Approval: It reads only. It changes nothing.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "How do I show on the map", "How am I shown on the map", "Who sees me on the map", "Am I on the map", "My map choice".
- State: Built.

### Change how you show on the map (`mpc_set`)

- What it does: Hide the person on the map, count them without a name, or show them as a whole area of their confirmed home. A closer square is picked on the Map settings page.
- Reads: Your own map choice and the names of the places of your confirmed home.
- Writes: Your map choice, after you approve the sentence that says what will show and who sees it.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Hide me on the map", "Hide me from the map", "Take me off the map", "Count me on the map", "Put me on the map", "Show me on the map", "Change how I show on the map", "Hide this box on the map", "Hide the box on the map", "Take this box off the map", "Show this box on the map".
- State: Built.

### Who shows on the map (`mpc_who`)

- What it does: Say how many people, organizations and boxes show on the map to the person, for the whole map or one place, and the names they opened.
- Reads: The map entries that were opened to you, on this box and from linked boxes.
- Writes: Nothing.
- Approval: It reads only. It changes nothing.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Who is on the map", "Who shows on the map", "Who can I see on the map", "Who is shown on the map", "Which boxes are on the map", "Which organizations are on the map", "Which people are on the map".
- State: Built.

### Change one of my settings (`pac_setting`)

- What it does: Change one of these settings of yours: theme, language, time zone, notification choices, quiet hours, captions. It never changes a password, a key, a sharing setting or a security setting.
- Reads: Nothing.
- Writes: One of your own settings from a fixed list, after you approve it.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Set my", "Change my".
- State: Built.

## Limits

1. The assistant acts as the person who speaks or types. It reads and changes only what that person may read and change.
2. A tool that is switched off is not offered and does not run.
3. A tool that asks first shows a card with what it will do. Nothing happens before you approve the card.
