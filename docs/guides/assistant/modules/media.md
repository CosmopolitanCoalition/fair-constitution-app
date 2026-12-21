# Assistant module: Media

Written by `php artisan assistant:module-docs` from the tool list of the assistant (`app/Services/Assistant/ToolCatalog.php`). Do not edit by hand.

Plays music and video.

## Set up

1. The tools of this module belong to the personal part of the box, which every box runs. A tool is offered only while the box runs its part.
2. Set up one way to reach the assistant. Each way has its own guide: [the app chat, with speech in the browser](../app.md), [a TV or another large screen](../tv.md), [a room speaker or a satellite](../speaker.md), [the phone channels](../phone.md).
3. Open Settings, then Assistant tools (`/settings/tools`). Each person switches the module, or one tool of it, on or off for their own assistant.
4. The owner of the box can switch the module off for everyone on the box. The head of a household can switch it off for the shared display of the household. A switch only takes away: nobody switches on what an owner above them switched off.

## Tools

### Play (`play`)

- What it does: Play a title from your media folder on a speaker, a speaker group or this screen. With no title, go on with what was playing.
- Reads: The file names in your media folder and the names of your speakers.
- Writes: What plays on a speaker or on this screen.
- Approval: It makes a change that you can undo.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- Words that start it: "Play music", "Keep playing".
- Routines: a routine step may run it with no card when the owner approved that step while building the routine.
- State: Built.

### Pause (`pause`)

- What it does: Pause or stop what plays on a speaker or on this screen.
- Reads: The names of your speakers.
- Writes: What plays on a speaker or on this screen.
- Approval: It makes a change that you can undo.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- Words that start it: "Pause the music", "Stop the music".
- Routines: a routine step may run it with no card when the owner approved that step while building the routine.
- State: Built.

### Next (`next`)

- What it does: Skip to the next title, or go back one, on a speaker or on this screen.
- Reads: The names of your speakers.
- Writes: What plays on a speaker or on this screen.
- Approval: It makes a change that you can undo.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- Words that start it: "Next song", "Skip this song".
- Routines: a routine step may run it with no card when the owner approved that step while building the routine.
- State: Built.

### Volume (`volume`)

- What it does: Set the volume of a speaker, or turn it up or down.
- Reads: The names of your speakers.
- Writes: The volume of a speaker or of this screen.
- Approval: It makes a change that you can undo.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- Routines: a routine step may run it with no card when the owner approved that step while building the routine.
- State: Built.

### Find music (`mus_find`)

- What it does: Find tracks by title, artist or album in your music and in the music your household shares with you. Give the words in query.
- Reads: The titles, artists and albums of the music you may hear.
- Writes: Nothing.
- Approval: It reads only. It changes nothing.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- Words that start it: "Find the song", "Find music".
- State: Built.

### Play music in a room (`mus_play`)

- What it does: Play a playlist, found tracks, or the list you had open last, in a room, on a speaker or on this screen. Give what and where. A room with no speaker plays on this screen.
- Reads: Your playlists, the playlists your household shares, the music you may hear and the names of your rooms.
- Writes: What plays in a room.
- Approval: It makes a change that you can undo.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- Words that start it: "Play it in the", "Play my playlist".
- State: Built.

### Music in a room (`mus_control`)

- What it does: Play, pause, stop, skip, go back or set the volume of the music in a room. Give where, the action and, for the volume, a level from 0 to 100.
- Reads: The names of your rooms.
- Writes: What plays in a room and its volume.
- Approval: It makes a change that you can undo.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- Words that start it: "Pause the music in the", "Next song in the".
- State: Built.

## Limits

1. The assistant acts as the person who speaks or types. It reads and changes only what that person may read and change.
2. A tool that is switched off is not offered and does not run.
3. A tool that asks first shows a card with what it will do. Nothing happens before you approve the card.
