# Statecraft room voice assistant

Say "Hey Jarvis". The loop hears the wake word on the room microphone, records the request, turns it into text
with local Whisper, sends it to Statecraft, and speaks the reply with local Piper. Audio never leaves the machine.

Statecraft answers as the owner of the voice key and checks that person's rights before every tool run
(`POST /api/v1/assistant/voice`, scope `assistant:voice`). The assistant uses the model saved on the node
settings page, or else `ASSISTANT_ENDPOINT` and `ASSISTANT_MODEL` in `.env` (`ASSISTANT_API_KEY` is needed only when the
model server asks for a key). With no model in either place, the assistant answers by phrase only.

## Install on a node with a microphone and speakers (Linux, PipeWire)
1. `docker compose up -d whisper piper` after adding `docker-compose.voice-assistant.yml` to `COMPOSE_FILE`.
2. `python3 -m venv ~/statecraft-voice/venv && ~/statecraft-voice/venv/bin/pip install -r requirements.txt`
3. Pair the satellite with the person Jarvis acts as: `~/statecraft-voice/venv/bin/python -m statecraft_voice.pair "Living room"`.
   It shows a short code. The person types the code on the node under Settings, Apps and devices, and allows Voice.
   The satellite then saves its own key (scope `assistant:voice`) as `~/.config/statecraft-voice/api_key` with mode 600.
   Removing the device on that page revokes the key at once. A key made by hand on the same page also works. Never commit it.
4. Copy `statecraft-voice.service` to `~/.config/systemd/user/`, then enable it.
5. Settings go in `~/.config/statecraft-voice/settings.json` or `STATECRAFT_VOICE_<NAME>` variables (see `config.py`).

## Install on a box with no desktop (a TV box, W-0797)
On a box with no desktop, nobody signs in, so no sound session starts by itself. One account, the room
account, runs the screen, the voice loop and the device control. Linger keeps its session and its sound
(PipeWire) running from the start of the box. The screen and the voice share sound only when both run as
that account, because PipeWire is a session of one account and the loop reads the sound socket of its own
account (`statecraft_voice/audio.py`).

1. Set up the voice, as the room account (or as root with `ROOM_USER=<account>`):
   `sh scripts/install/room-headless.sh` (add `ROOM_YES=1` to run with no question).
   It turns on linger and the PipeWire, pipewire-pulse and WirePlumber user services, looks for a microphone and
   a speaker, makes the Python environment, writes `statecraft-voice.service` and `statecraft-device.service`
   with the real paths of the box and turns them on, adds `docker-compose.voice-assistant.yml` to `COMPOSE_FILE`
   in `.env` and starts whisper, whisper-live and piper. It says in one line whether `.env` sets a model. That check cannot see a model saved on the node settings page.
   It prints each step with its time, and at the end what it could not do. It is safe to run again.
   Every path and account comes from the box or from a variable (see the head of the script).
2. Set up the screen as the same account: put `KIOSK_USER=<room account>` in the screen settings file, then
   `sudo sh scripts/install-kiosk-display.sh <settings file>`. The screen opens `<node>/pair` in cage on the first screen.
3. Pair the voice (step 3 above), then `systemctl --user start statecraft-voice`.
4. Check it. A picture of the screen: `sudo sh scripts/ops/room_capture.sh` prints the path of a PNG (it needs grim).
   The log: note the time, say the wake word and one request, then
   `sudo sh scripts/ops/room_proof.sh --user <room account> --since '<that time>'`. It prints PASS when the log holds a
   wake word, a transcript and a spoken answer after that time.

The loop writes three lines to its log for each request: `wake word heard (...)`, `transcript: <the words of the request>`
and `answer sent to the speaker: <count> words`. The words of a request stay in the log of the box. The answer is
logged as a count of words only. A light install that changes to the full install removes `COMPOSE_FILE`: run
`room-headless.sh` again after it.

## Pairing sequence
`statecraft_voice/pair.py` uses two calls. Any device can use the same two calls. Neither call needs a key.
`<node>` is the address of the node.

1. Ask for a code. `POST <node>/api/v1/devices/pair` with JSON `{"name": "Living room", "kind": "voice"}`.
   `kind` is `voice`, `tv`, `phone` or `other`. A screen can add `"layout": "car"` or `"layout": "standard"`.
   The answer has status 201 and holds `code` (show it to the person), `poll_token` (keep it, never show it),
   `expires_in` (seconds the code works), `interval` (seconds between polls) and `approve_at` (the page where the person types the code).
2. Poll. `POST <node>/api/v1/devices/pair/poll` with JSON `{"poll_token": "..."}`, once every `interval` seconds.
   - Status 200 and `"status": "waiting"`: nobody approved the code yet. Poll again.
   - Status 200 and `"status": "paired"`: the answer holds `key`, `allowed` (`display`, `voice` or `both`), `scopes` and `layout`.
     The key is given in this one answer only. Save it so that only the device account can read it.
   - Status 410: the code ran out, was refused, or the key was already collected. Stop, and start again from step 1.
   - Status 429: too many calls. Wait three intervals, then poll again.
3. Use the key as `Authorization: Bearer <key>`. A voice key calls `POST <node>/api/v1/assistant/voice`.
   A screen key calls `POST <node>/api/v1/kiosk/ticket` and opens the `url` of the answer in its browser.

Stop polling when `expires_in` has passed and no answer came. The person removes the device under
Settings, Apps and devices. The key stops working at once.

A screen with a browser needs none of this. It opens `<node>/pair`, which shows the code and signs the screen in after approval.
`scripts/install-kiosk-display.sh` sets up a Linux box that starts into that page.

When the person allows "Screen and voice", `pair.py` also saves the key as `~/.config/statecraft-kiosk/kiosk_key`,
where `kiosk/kiosk.sh` reads it in TV mode.

## What it does
- Wake word "Hey Jarvis" (local model), and a model trained on the name of the box when one is set (see "Wake words" below).
  The wake word during speech stops the speech.
- Stop words: stop, cancel, never mind, thanks.
- Exact commands with no model: time and date.
- Follow-up: if the reply asks a question, the microphone stays open for six seconds.
- Long requests: a request ends on a real pause (`silence_ms`). When the words so far stop mid sentence
  ("and", "the", a comma) the loop waits `mid_sentence_ms`. No request runs past `listen_max_s`.
- Approval by voice: when the answer asks for approval, the next yes or no counts without the wake word.
  It counts only for a few seconds after the question ends (`VOICE_APPROVAL_WINDOW_S` on the node, default 8),
  only from the same listening session and the same voice key. Other words in that time run nothing.
  A high risk request (a form filing) is read back first. Only a clear yes after that read-back approves it:
  "yes", "I confirm" or "approve". "Okay" and "sure" do not. A ballot card and a file write of the coding agent
  are approved on the screen only. A ballot is cast by voice in the ballot guide.
- The microphone closes after each answer. The screen shows the true state at every moment: listening,
  waiting for yes or no with the seconds left, writing down your words (the microphone closed, the words are
  not written down yet; on a helper box until the node returns them), thinking, speaking, closed, no
  microphone, or not running. Each box keeps its own state, so a screen shows the loop of its own box.
  Every change of state is sent to the screen in order; only word updates of one state are joined.
- Failures: no microphone, speech to text down, speech output down, node not reachable, model down,
  tool refused, no permission and a refused key are each said and shown in one plain sentence that says
  what to do. The sentences are in `statecraft_voice/failures.py` and on the node in `VoiceFailures.php`.

## Speed and load
- The wake word to the recording: the mode read and the echo cancel check run beside the wake sound. Only the
  sound from before the wake word is dropped. With echo cancelling, words said straight after the wake word are
  kept. With no echo cancelling, words said while the wake sound plays are not written down, because they cannot
  be told apart from the wake sound. With `log_level` set to `debug` the log holds one `timing:` line for each
  step of a request.
- The loop behind the microphone: each chunk carries the time its sound was made, also when the sound waited in
  PipeWire, ffmpeg or the pipe before the loop read it. When the sound it reads is older than `stale_s`, the old
  sound is dropped with one log line, and a wake word in it is ignored. 0 derives the bound: `wait_s` and one
  chunk of sound.
- A microphone gap: no sound for `no_mic_s` writes one log line. The loop says that no microphone works only after
  `no_mic_say_s`, one time until the sound comes back. Then one log line says the microphone is back.
- Speech to text: `language` goes with each request, so the engine does not detect the language. When the streaming
  engine is off or fails, the whole request goes to the larger engine in one call. Then no words show while you
  speak, and the longer pause after unfinished words does not apply. `stt_warm_up` sends one second
  of quiet to each engine at start, so the model loads before the first request.
- Speech output: an answer that takes longer than `piper_timeout_s` is tried once more with twice the time. Then the
  failure shows. The loop asks the service every `piper_timeout_s` and clears the failure when it answers.

## Speech accuracy
`voice-assistant/testphrases/phrases.json` holds short test sentences. On the node,
`php artisan voice:measure-accuracy --make` first makes the missing test audio with the local speech output
(Piper), then sends each file to speech to text (Whisper) and counts the words it got wrong.
The share of words heard right is stored and shown on the system page (`/node/health`) with the date.
The test audio is synthetic. Never add a recording of a real person. Both services run on the CPU.
Run the tests of the loop with `python -m unittest discover -s voice-assistant/tests`.

## Rooms: several microphones, screens and speakers in one home
Put each satellite and screen in a room on the node, under Household, Rooms. Put the room's speakers and TV
there too (from Home Assistant or a direct connector). Then the loop does this (`statecraft_voice/rooms.py`):
- On the wake word it sends `POST <node>/api/v1/rooms/wake` with `{"level": <decibels above the room noise>}`.
  It waits the given `wait_ms`, then asks `POST <node>/api/v1/rooms/wake/<report>/decide`.
- One microphone of the household takes the turn: the loudest, then the room of the last turn, then the lowest id.
  The others stay silent. Their room screens show which room answers.
- While the turn runs, the node lowers the room's speakers and TV. The loop sends the answer to
  `POST <node>/api/v1/rooms/turns/<turn>/answer` for the room's screen, and `POST .../turns/<turn>/end` when
  the answer has been read. The end step always runs. The node also returns the sound by itself after three minutes.
- A room with no listening, or in its quiet hours, stays silent.
- A satellite in no room, or a node without rooms, answers by itself as before. Set `"rooms": false` to never ask.

## Guided flows by voice

A guided flow of the box runs with no screen. The assistant says the step. You answer. It confirms and goes on.

- "What can I practice" lists the guides. "Practice a chamber vote" or "teach me to vote" starts a practice. "Start the hearing guide" starts the real guide. "Continue the guide" takes up the open one.
- In a step, say an option or its number, yes or no, or a short text. Say next, back, repeat, skip or stop at any step. "Show me" opens the step on your screen.
- The run is the same run the flow page shows. You can start by voice and finish on a screen, or the reverse.
- A practice runs fully by voice. Nothing is saved. A real act that files a form is not done by voice: a card comes on your screen and you approve it there.
- A ballot's order is secret. The loop writes those words in no log, no file and no screen update. It reads the order back aloud and that is all.
- The microphone waits `flow_wait_s` (20 s) for the answer of a step. When it closes, say the wake word and go on.
- A satellite sends sound, not words, so it does not run flows by voice. Use a screen there.

The loop only chooses where the words go (`statecraft_voice/flows.py`). The node decides everything else.

## Short sounds in place of spoken confirmations
The node says how to confirm each answer in the `confirm` field of its reply: a sound, a sentence, or both
(`statecraft_voice/sounds.py`, `app/Services/Assistant/Voice/VoiceConfirm.php` on the node).
- A device, media or screen action that worked plays the done sound and says nothing.
- An answer that carries information is always said.
- A failure plays the error sound, then one plain sentence.
- A request that waits for approval plays the notice sound, then the question.
- The wake word plays the wake sound. A stop word plays the acknowledge sound. Dictation plays its own sound at the start and at the end.
- Under Settings, Voice sounds, a person or a room turns "say a sentence after an action" on, for a person
  who cannot hear the difference between the tones, or turns the sounds off. Then a sentence is always said.
- A display that takes spoken requests in its browser plays the same files. The node serves them at `/voice-sounds/<name>.wav`.

The sounds are made in code: `python tools/make_sounds.py` writes `sounds/*.wav`. The script writes the same bytes
each time, and a test checks that the committed files came from it. To change a sound, change its shape in the script
and run it again.

## Wake words
Two settings in `settings.json` choose the wake words:
- `wake_model`: the word of this box. The default is `"computer"`. Empty means none. A person also changes it on the node:
  Settings, Voice sounds, "The word of this box". The box asks the node every `wake_check_s` seconds (60) and writes the choice here.
- `wake_aliases`: more words that also wake the box. The default is `["hey_jarvis"]`.

A name is looked up as `<name>.json` in `~/.config/statecraft-voice/wakewords/`, then in `wakewords/` of this folder.
Every word that loads wakes the box. A word whose model is missing, or does not load, is written in the log in one
plain sentence, and the loop keeps running with the other words. The loop sends the list to the node, and
Settings, Voice sounds, shows which words work on each box. `WAKE_WORD.md` says how to train a model for the name of a box.

## Satellite mode: a small board with no Docker and no speech model
The same program runs as a voice satellite when the setting `"mode"` is `"satellite"`. Nothing else changes in the code.
- The board runs only the wake word. After the wake sound it records the request in memory.
- It sends the request to the node in pieces of at most `sat_chunk_bytes` (and never more than the node takes),
  with its paired voice key. The node turns it into text with its own speech to text, answers through the same voice path
  as a full box, and turns the answer into speech with its own text to speech. The board plays it.
- The confirm sounds play from the files in `sounds/`, so they work when the node is slow.
- When the node cannot be reached, the board plays the error sound and the sentence "I cannot reach the node".
  The node said that sentence once when it was reachable, and the board keeps it in `~/.config/statecraft-voice/sentences/`.
  The board then asks the node again after a wait that doubles each time, up to `sat_backoff_max_s`.
- A recorded request is never written to disk on the board. The node keeps the pieces only until the request is sent
  (at most `VOICE_SAT_CHUNK_KEEP_S` seconds) and writes no audio to a table or a file.
- The node takes a request of at most `VOICE_SAT_MAX_SECONDS` seconds, in pieces of at most `VOICE_SAT_CHUNK_MAX_BYTES`
  bytes, at a sample rate in `VOICE_SAT_RATES`. A key that is not the key of a paired device is refused, and so is a room
  that is not the room the device was paired for (set `"room"` in the settings to have the node check it).
  A device removed under Settings, Apps and devices is refused at its next call.

Install on the board (Raspberry Pi OS Bookworm or Debian 12 or newer, with a microphone and a speaker; the wake word
wheels need glibc 2.35 or newer, and a 32-bit board also needs a C compiler for the sound features package):
1. `sudo apt install python3-venv ffmpeg`
2. Copy this folder to the board, then run `sh install-satellite.sh http://<node address>:8080`.
   It makes a Python environment from `requirements-satellite.txt` (the wake word package only), writes
   `settings.json` with `"mode": "satellite"`, and writes the service file `statecraft-voice-satellite.service`.
3. Pair the board from this folder: `python3 -m statecraft_voice.pair "Kitchen satellite"`. It shows a short code. On the node, open
   Settings, Apps and devices, type the code, choose Voice, and type the room of the board.
4. `systemctl --user enable --now statecraft-voice-satellite`, and `sudo loginctl enable-linger $USER` so it starts at boot.

A board that is also a paired screen (scripts/install-kiosk-display.sh) is set up by the room installer instead:
`sudo ROOM_YES=1 ROOM_SPEECH=node ROOM_USER=<screen account> sh scripts/install/room-headless.sh`.
It reads the node address from `NODE_URL` in `/etc/statecraft-kiosk/kiosk.conf` (or `ROOM_NODE_URL`), installs
`requirements-satellite.txt` only, writes `"mode": "satellite"` and the node's `api_url` into `settings.json`, starts no
speech service, and checks that the node answers its satellite calls. The voice then needs its own pairing with Voice:
the screen keeps its key in its browser, where the voice loop cannot read it.

Memory of the wake word part: the Python process with `pymicro-wakeword` 2.5.0 and the `hey_jarvis` model held 31 MB
(resident) after one minute of sound, measured on x86-64 Windows on 2026-12-17. The microphone reader (ffmpeg) held 18 MB
on the same machine. The answer is played by ffplay while it speaks. None of this was measured on an ARM board yet.

The devices page marks the board as a voice satellite, with its room and the time it was last seen. Remove it there.
A Raspberry Pi 5 with Whisper and Piper keeps running in full mode, as before.

## The stream bridge of the phone assistant (W-0622)

The phone assistant answers a telephone call for a person or an organization. It has two ways to hear and speak.

- In turns. The telephone provider hears and speaks. This needs nothing from this folder and works on every box.
- On a stream. The provider sends the sound of the call to the box, and the speech services of the box hear and speak. This needs the bridge `statecraft_voice/phone_stream.py`.

The bridge uses the Python standard library only. It keeps no sound.

1. Start the bridge on the box: `docker compose --profile phone up -d phone_stream`. The web server of the box passes the address `/phone-stream` on to it. No port is opened.
2. Set `PHONE_STREAM_URL=wss://<the outside address of the box>/phone-stream` in the settings file of the box.
3. On the page People outside the mesh, part Phone numbers, open the phone assistant of the number and choose "This box hears and speaks".

The bridge posts each piece of sound only to the node address it was started with (`PHONE_STREAM_NODE`, default `http://127.0.0.1:8080`). The node checks the one-call mark on every piece. When the bridge or a speech service does not answer, the call goes on in turns.

On a box where the bridge runs outside Docker, start `python -m statecraft_voice.phone_stream` or fill in the system service file `statecraft-phone-stream.service`. Then pass a `wss://` address on to it in the web server (`PHONE_STREAM_BIND`, `PHONE_STREAM_PORT`, default `127.0.0.1:8766`).

Test, with a pretend provider and a pretend node on this machine: `python -m unittest tests.test_phone_stream`.
