# Set up a room speaker or satellite

Written by `scripts/learn/write_setup_docs.mjs` from the text of the app. Do not edit by hand.
The app shows the same guide on the Learn page at `/learn?guide=assistant-speaker`.

A room speaker hears the wake word, turns your request into text on the speaker, sends it to your box and speaks the answer. The sound never leaves the speaker.

## What you need

1. A Linux computer with a microphone and speakers. The simplest one is the box itself.
2. The speech services: speech to text and speech output. They run on the same computer as the voice program.
3. The voice program from the voice-assistant folder of this app, installed on that computer.

## Steps

1. On that computer, start the speech services with the first command below.
2. Install the voice program and its parts, as the README file of the voice-assistant folder says.
3. Pair the speaker with the second command below. It shows a short code.
4. On your phone or computer, open Settings, then Apps and devices. Type the code under Pair a device, and allow Voice. The speaker saves its own key.
5. Put the speaker in a room under Household, Rooms. With several speakers, the loudest one answers.
6. If you want, teach the speaker your voice on the Your voice page.

Commands to run on the box:

```sh
docker compose up -d whisper piper
python -m statecraft_voice.pair "Living room"
```

## Check that it works

1. Say the wake word, then: what time is it. The speaker answers.
2. On Box health, read the speech accuracy that the box measured.

## What it may do

1. It is level S1: it hears and speaks. It opens no screen.
2. It answers as the person who owns its key, with that person's tools and limits.
3. After it asks for approval, a yes or no counts for a few seconds without the wake word.

## What it may not do

1. A high risk request is read back first. Only a clear yes after that approves it by voice.
2. Your voice alone never opens your private items, a locked area, a payment or a vote.
3. When you remove the device under Apps and devices, its key stops working at once.

## Pages it uses

- Apps and devices: `/settings/interfaces`
- Household: `/household`
- Your voice: `/settings/voice-print`
- Sound and speakers: `/settings/sound`
- Box health: `/node/health`
