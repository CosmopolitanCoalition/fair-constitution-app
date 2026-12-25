# Assistant module: Phone and texts

Written by `php artisan assistant:module-docs` from the tool list of the assistant (`app/Services/Assistant/ToolCatalog.php`). Do not edit by hand.

Calls and text messages.

## Set up

1. The tools of this module belong to the personal part of the box, which every box runs. A tool is offered only while the box runs its part.
2. Set up one way to reach the assistant. Each way has its own guide: [the app chat, with speech in the browser](../app.md), [a TV or another large screen](../tv.md), [a room speaker or a satellite](../speaker.md), [the phone channels](../phone.md).
3. Open Settings, then Assistant tools (`/settings/tools`). Each person switches the module, or one tool of it, on or off for their own assistant.
4. The owner of the box can switch the module off for everyone on the box. The head of a household can switch it off for the shared display of the household. A switch only takes away: nobody switches on what an owner above them switched off.

## Tools

### Texts (`texts`)

- What it does: Send a text to a contact or a number. It is sent only after you approve it.
- Reads: The number of the contact you name.
- Writes: A text, sent only after you approve it.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Send a text", "Text".
- State: Built.

### Softphone (`phone`)

- What it does: Call a contact or a number. Asks you before every dial.
- Reads: The number of the contact you name.
- Writes: A phone call, placed only after you approve it.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Call", "Dial", "Phone".
- State: Built.

### Calls the phone assistant answered (`pha_calls`)

- What it does: Say what the callers wanted that your phone assistant answered: when each call came, how it ended and its summary.
- Reads: The summaries and the messages of the calls your phone assistant answered.
- Writes: Nothing.
- Approval: It reads only. It changes nothing.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "What did callers say", "What did my callers say", "What did the callers want", "Who called", "Who called the phone assistant", "Did anyone call", "Read my phone messages", "Phone messages".
- State: Built.

### Switch the phone assistant (`pha_switch`)

- What it does: Switch the phone assistant of your telephone numbers on or off. Give state on or off, or the person's words in text. On also adds the rule that sends callers to it.
- Reads: Your telephone numbers and their rules for calls.
- Writes: The switch of your phone assistant, and one rule for calls when you switch it on.
- Approval: It makes a change that you can undo.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Turn on the phone assistant", "Turn off the phone assistant", "Switch on the phone assistant", "Switch off the phone assistant", "Turn the phone assistant on", "Turn the phone assistant off", "Start the phone assistant", "Stop the phone assistant", "Let the phone assistant answer my calls".
- State: Built.

### What runs in my call (`mtg_state`)

- What it does: Say what runs in the call you are in now: the transcript, the speaker names, the recording, the captions, the broadcast and the streams of other tools, who turned each one on, and what you may change.
- Reads: The call you are in, and the state of its room.
- Writes: Nothing.
- Approval: It reads only. It changes nothing.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "What is on in my call", "What is on in my meeting", "What runs in my call", "What runs in my meeting", "Is my call transcribed", "Is my call broadcast".
- State: Built.

### Turn a part of my call on or off (`mtg_turn`)

- What it does: Turn the transcript, the speaker names or the captions of the call you are in on or off, or stop a recording or a broadcast. Give item and state, or the person's words in text. To stop the transcript of a public body, give the reason. A recording and a broadcast start in the call window, where the person makes the choice. For the item streams (a stream of OBS, a camera or another box in the call): on lets the waiting one in, off takes it out, mute and unmute change its sound.
- Reads: The call you are in, and the state of its room.
- Writes: The transcript, the speaker names, the recording, your captions, the broadcast or the streams of the room, as far as the rules of the room let you.
- Approval: It makes a change that you can undo.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Turn on the transcript of my call", "Turn off the transcript of my call", "Turn on the transcript", "Turn off the transcript", "Start the transcript", "Stop the transcript".
- State: Built.

### My voice in meetings (`mtg_voice`)

- What it does: Say whether meetings may use your voice print to write your name beside your words, or take that agreement back. Give state off, or the person's words in text. To give the agreement, the person presses the switch on the page Your voice.
- Reads: Whether this box has your voice print, and your agreement.
- Writes: Your agreement, when you take it back.
- Approval: It makes a change that you can undo.
- Smallest device level: S1 (a device that only speaks).
- Words that start it: "Do meetings use my voice", "May meetings use my voice", "Is my voice used in meetings", "Stop using my voice in meetings", "Do not use my voice in meetings", "Use my voice in meetings", "Let meetings use my voice".
- State: Built.

### Send on a messaging channel (`chn_send`)

- What it does: Send one text through your own Telegram bot or WhatsApp Business number. Give the channel (telegram or whatsapp), the receiver and the full text. It is sent only after you approve it.
- Reads: Nothing.
- Writes: One message on Telegram or WhatsApp, sent only after you approve it.
- Approval: It asks you first. It acts only after you approve the card.
- Smallest device level: S1 (a device that only speaks).
- State: Built.

## Limits

1. The assistant acts as the person who speaks or types. It reads and changes only what that person may read and change.
2. A tool that is switched off is not offered and does not run.
3. A tool that asks first shows a card with what it will do. Nothing happens before you approve the card.
