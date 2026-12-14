# Third-party assets

- `wakewords/hey_jarvis.json` and `wakewords/hey_jarvis.tflite`: microWakeWord model "Hey Jarvis" by Kevin Ahrendt,
  from the Open Home Foundation `linux-voice-assistant` project. License: Apache 2.0.
- `sounds/wake_word_triggered.flac`: wake chime from the same project. License: Apache 2.0.
- `pymicro-wakeword` (Python package) runs the model. License: Apache 2.0.
- Whisper and Piper run in their own containers (`rhasspy/wyoming-whisper`, `rhasspy/wyoming-piper`).
- `sounds/*.wav` (wake, acknowledge, done, error, notice, dictation_start, dictation_end): made in code by
  `tools/make_sounds.py` in this repository. They are not third-party assets.
