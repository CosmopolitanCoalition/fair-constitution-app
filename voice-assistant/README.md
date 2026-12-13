# Statecraft room voice assistant

Say "Hey Jarvis". The loop hears the wake word on the room microphone, records the request, turns it into text
with local Whisper, sends it to Statecraft, and speaks the reply with local Piper. Audio never leaves the machine.

Statecraft answers as the owner of the voice key and checks that person's rights before every tool run
(`POST /api/v1/assistant/voice`, scope `assistant:voice`). With no model endpoint set (`ASSISTANT_ENDPOINT`,
`ASSISTANT_MODEL`, `ASSISTANT_API_KEY` in `.env`) the assistant answers by phrase only.

## Install on a node with a microphone and speakers (Linux, PipeWire)
1. `docker compose up -d whisper piper` after adding `docker-compose.voice-assistant.yml` to `COMPOSE_FILE`.
2. `python3 -m venv ~/statecraft-voice/venv && ~/statecraft-voice/venv/bin/pip install -r requirements.txt`
3. Pair the satellite with the person Jarvis acts as: `~/statecraft-voice/venv/bin/python -m statecraft_voice.pair "Living room"`.
   It shows a short code. The person types the code on the node under Settings, Apps and devices, and allows Voice.
   The satellite then saves its own key (scope `assistant:voice`) as `~/.config/statecraft-voice/api_key` with mode 600.
   Removing the device on that page revokes the key at once. A key made by hand on the same page also works. Never commit it.
4. Copy `statecraft-voice.service` to `~/.config/systemd/user/`, then enable it.
5. Settings go in `~/.config/statecraft-voice/settings.json` or `STATECRAFT_VOICE_<NAME>` variables (see `config.py`).

## What it does
- Wake word "Hey Jarvis" (local model). The wake word during speech stops the speech.
- Stop words: stop, cancel, never mind, thanks.
- Exact commands with no model: time and date.
- Follow-up: if the reply asks a question, the microphone stays open for six seconds.
