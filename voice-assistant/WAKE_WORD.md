# The wake word of a box

This guide is for the owner of a room box. The word of a box is "Computer", with no name for the
assistant. The legacy word "Hey Jarvis" keeps working beside it. A box can also wake on a word
of its own, for example "Hey Atlas".

## The word "Computer"
- The loop looks for the model files `computer.json` and `computer.tflite` (setting `wake_model`,
  default `"computer"`). No account with an outside service is needed for them.
- The two files belong in the `wakewords/` folder of this program (ruling of 2026-12-23: the trained file
  is part of the public code). On 2026-12-23 the training run was not complete, so the folder does not
  hold them yet. Until the files are on a box, the box says so in its log and on Settings, Voice sounds,
  and "Hey Jarvis" wakes it.
- Make the files with `tools/train_wake_word/` of this program (read its README.md): one command trains
  the word on a box and writes `computer.tflite` and `computer.json`. The steps below say the same by hand. Put them in the `wakewords/`
  folder of this program (all boxes get them with the next update) or in
  `~/.config/statecraft-voice/wakewords/` of one box.
- "Computer" is one short word. Speech from a television can wake the box. If it does, raise
  `wake_cutoff` a little.

## Change the word of a box
The word is a setting of the box (`wake_model` in its `settings.json`). On the node open Settings,
Voice sounds. Under Wake words each box has the list "The word of this box" with the words whose
files are on that box. Choose one. The box takes it in about one minute and writes it to its settings.

## Train a word

The loop runs wake word models with `pymicro-wakeword` (see `requirements.txt`). That package reads
models made with the open tool microWakeWord: https://github.com/kahrendt/microWakeWord.
The model of the word "Computer" belongs in this repository (see above). A model for the name of a box
is trained by the owner of the box.

## What you need
- A computer with Python. A graphics card makes training faster but is not needed.
- The name of the box as a phrase of three syllables or more. A short single word wakes the box by mistake more often.

## Steps
The folder `tools/train_wake_word/` does steps 1 to 3 with one command. By hand:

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
- Say "Computer", or the name of the box. The wake sound plays.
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
