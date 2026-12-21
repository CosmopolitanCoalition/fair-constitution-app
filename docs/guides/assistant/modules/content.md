# Assistant module: Video projects

Written by `php artisan assistant:module-docs` from the tool list of the assistant (`app/Services/Assistant/ToolCatalog.php`). Do not edit by hand.

Says where your video projects stand, and starts a cut, a translation or the preparation of a recording after you approve it.

## Set up

1. The tools of this module belong to the personal part of the box, which every box runs. A tool is offered only while the box runs its part.
2. Set up one way to reach the assistant. Each way has its own guide: [the app chat, with speech in the browser](../app.md), [a TV or another large screen](../tv.md), [a room speaker or a satellite](../speaker.md), [the phone channels](../phone.md).
3. Open Settings, then Assistant tools (`/settings/tools`). Each person switches the module, or one tool of it, on or off for their own assistant.
4. The owner of the box can switch the module off for everyone on the box. The head of a household can switch it off for the shared display of the household. A switch only takes away: nobody switches on what an owner above them switched off.

## Tools

### Make a cut (`ctl_cut`)

- What it does: Start a cut of a master of one of your video projects: a clip, a vertical clip, a square clip or a short. Give the project (or "this" on its page), the shape and the part, for example the first minute or from 1:00 to 1:30. A card shows every value, and the work starts only after you approve it.
- Reads: The names of the video projects you see and of their masters.
- Writes: One job of the media worker for a project you own or manage, after you approve it.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Make a clip", "Make a vertical clip", "Make a square clip", "Make a short", "Cut a clip", "Cut a short", "Make a vertical video", "Make a square video".
- State: Built.

### Translate captions (`ctl_translate`)

- What it does: Start a translation of the captions or the transcript of one of your video projects into one language. Text only. It uses your own model connection. A card shows every value, and the work starts only after you approve it.
- Reads: The names of the video projects you see and of their caption files and transcripts.
- Writes: One translation job of the media worker for a project you own or manage, after you approve it.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Translate the captions", "Translate the subtitles", "Translate the transcript", "Translate my captions", "Translate captions", "Translate subtitles".
- State: Built.

### Where is my video (`ctl_status`)

- What it does: Say where each of your video projects stands, or the one you name, with the work in progress, its steps and the time left.
- Reads: The video projects you see, their stage and their jobs.
- Writes: Nothing.
- Approval: It reads only. It changes nothing.
- Smallest device level: S2 (a device that speaks and shows what the owner shares).
- Words that start it: "Where is my video", "Where are my videos", "How is my video", "Status of my video", "My video projects", "Video project status".
- State: Built.

### Prepare a recording (`ctl_prepare`)

- What it does: Start "Prepare this recording" on a recording of one of your video projects: the transcript, the list of repeated lines, the trimmed master, the audio, the captions and the thumbnails. A card shows the recording, and the work starts only after you approve it.
- Reads: The names of the video projects you see and of their recordings.
- Writes: The first job of the preparation for a project you own or manage, after you approve it.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Prepare the recording", "Prepare this recording", "Prepare my recording", "Prepare a recording".
- State: Built.

## Limits

1. The assistant acts as the person who speaks or types. It reads and changes only what that person may read and change.
2. A tool that is switched off is not offered and does not run.
3. A tool that asks first shows a card with what it will do. Nothing happens before you approve the card.
