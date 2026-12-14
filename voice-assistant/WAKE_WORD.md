# Train a wake word for the name of a box

This guide is for the owner of a room box. It makes the box wake on its own name, for example
"Hey Atlas". The legacy word "Hey Jarvis" keeps working beside it.

The loop runs wake word models with `pymicro-wakeword` (see `requirements.txt`). That package reads
models made with the open tool microWakeWord: https://github.com/kahrendt/microWakeWord.
No model file for a box name is kept in this repository. Each owner trains their own.

## What you need
- A computer with Python. A graphics card makes training faster but is not needed.
- The name of the box as a phrase of three syllables or more. A short single word wakes the box by mistake more often.

## Steps
1. Follow the training notebook of microWakeWord. It makes spoken samples of your phrase with a speech
   synthesizer, mixes them with background sound, and trains a small model. Use only synthetic voices
   or recordings of people who agreed. Never use a recording of a person without their consent.
2. The training gives a model file, for example `my_box.tflite`.
3. Write a manifest beside it, `my_box.json`, in the same form as `wakewords/hey_jarvis.json` of this folder.
   Set `wake_word` to the phrase as people say it, `model` to the model file name, and keep the `micro` block.
   The `probability_cutoff` of the manifest is replaced by `wake_cutoff` of the loop settings.
4. Copy both files to the room box, into `~/.config/statecraft-voice/wakewords/`.
5. In `~/.config/statecraft-voice/settings.json` set:

   ```json
   { "wake_model": "my_box", "wake_aliases": ["hey_jarvis"] }
   ```

6. Restart the loop: `systemctl --user restart statecraft-voice`.

## Check that it works
- Say the name of the box. The wake sound plays.
- Say "Hey Jarvis". The wake sound plays too.
- Open Settings, Voice sounds, on the node. Under Wake words the box lists both words.

## When it does not work
- The settings page and the loop log say in one sentence which word does not work and why.
  "is missing" means the loop found no `my_box.json` in either wakewords folder.
  "did not load" means the files are there but the model could not be read. Train it again.
- With no model for the name, the alias still wakes the box. With no word at all, the loop keeps
  running and the settings page says that no wake word works.
- If the box wakes by mistake, raise `wake_cutoff` a little (for example from 0.8 to 0.9).
  If it misses the name, lower it a little.
