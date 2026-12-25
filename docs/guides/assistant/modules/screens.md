# Assistant module: Screens

Written by `php artisan assistant:module-docs` from the tool list of the assistant (`app/Services/Assistant/ToolCatalog.php`). Do not edit by hand.

Opens a page on this screen or on one of your paired screens.

## Set up

1. The tools of this module belong to the personal part of the box, which every box runs. A tool is offered only while the box runs its part.
2. Set up one way to reach the assistant. Each way has its own guide: [the app chat, with speech in the browser](../app.md), [a TV or another large screen](../tv.md), [a room speaker or a satellite](../speaker.md), [the phone channels](../phone.md).
3. Open Settings, then Assistant tools (`/settings/tools`). Each person switches the module, or one tool of it, on or off for their own assistant.
4. The owner of the box can switch the module off for everyone on the box. The head of a household can switch it off for the shared display of the household. A switch only takes away: nobody switches on what an owner above them switched off.

## Tools

### Open an assistant (`ast_assistants`)

- What it does: Open one of your named or shared assistants by its name, list them, make a new one, keep a throwaway one, pin one or put one away, or add one to a private room of yours, say who is in it, agree to one there or remove one. Give the person's words in text, for example: talk to the network administrator, list my assistants, make a writer assistant, add the writer assistant to the family room. It deletes none.
- Reads: The names of the assistants you can read now, whose they are, and the assistants of your private rooms.
- Writes: Which assistant your voice talks to, a new assistant of your own, the marks on your own list, and the assistants of a private room as its admins allow.
- Approval: It makes a change that you can undo.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "List my assistants", "Which assistants do I have", "Make a new assistant", "Who am I talking to".
- State: Built.

### Show a page on a screen (`show_page`)

- What it does: Open a page on this screen, or on one of your paired screens when you name it. Give the page, for example calendar, tasks, notes, messages, home or media, or a named item of the public record: the housing bill, the Smith case, the Riverton election, the Riverside Club organization, the community of Riverton.
- Reads: The names of your paired screens and of the screens of your household.
- Writes: Which page a screen shows. Nothing you said is kept.
- Approval: It makes a change that you can undo.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- Words that start it: "Show my", "Show the", "Open my", "Open the", "Go to my", "Go to", "Take me to", "Navigate to", "Switch to".
- Routines: a routine step may run it with no card when the owner approved that step while building the routine.
- State: Built.

### Screen layout (`vcj_layout`)

- What it does: Change the layout of this screen: one screen, split (side by side), top and bottom, three, four, six or eight screens. Give the layout.
- Reads: The size of this screen.
- Writes: The layout of this screen. The layout before it is kept, so back returns to it.
- Approval: It makes a change that you can undo.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- State: Built.

### Put a page in a tile (`vcj_place`)

- What it does: Put a page, a connected service or the assistant in one tile of the screen layout. Give the tile number from 1 to 8 and what to show, for example calendar.
- Reads: The pages open to you and the names of your connected services.
- Writes: What one tile of this screen shows.
- Approval: It makes a change that you can undo.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- State: Built.

### Close a tile (`vcj_close`)

- What it does: Close one tile of the screen layout. The tiles after it move up. Give the tile number from 1 to 8.
- Reads: The layout of this screen.
- Writes: The layout of this screen.
- Approval: It makes a change that you can undo.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- State: Built.

### Earlier layout (`vcj_back`)

- What it does: Return this screen to the layout before the last change.
- Reads: The earlier layouts of this screen.
- Writes: The layout of this screen.
- Approval: It makes a change that you can undo.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- State: Built.

### Undo the last action (`vcj_undo`)

- What it does: Set back your last device, media or mode action on this screen, within a short time after it. A message, a post or a purchase cannot be undone.
- Reads: Your last action on this screen.
- Writes: The state your last action replaced.
- Approval: It makes a change that you can undo.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- State: Built.

### Change the mode (`vcj_mode`)

- What it does: Change the assistant mode of this room screen, for example Home, Network, Media or Dictation. Give the name of the mode.
- Reads: The modes you and your household have.
- Writes: The mode of this room screen.
- Approval: It makes a change that you can undo.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- State: Built.

### USB drives of the display (`box_drives`)

- What it does: Say which USB drives are plugged in at this display, open one on the screen, or eject one so that it is safe to pull out. Give the action and, with more than one drive, its name.
- Reads: The names of the USB drives in this display box.
- Writes: Which drive is open or ejected. Nothing on a drive.
- Approval: It makes a change that you can undo.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- State: Built.

### Bluetooth of the display (`box_bluetooth`)

- What it does: List the Bluetooth devices of this display, connect or disconnect a paired speaker, headset or game controller, or open the pairing screen for a new one. Give the action, and the name or the kind of the device.
- Reads: The names of the Bluetooth devices this display box knows.
- Writes: Which paired device is connected. A new device is paired on the screen by a person.
- Approval: It makes a change that you can undo.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- State: Built.

## Limits

1. The assistant acts as the person who speaks or types. It reads and changes only what that person may read and change.
2. A tool that is switched off is not offered and does not run.
3. A tool that asks first shows a card with what it will do. Nothing happens before you approve the card.
