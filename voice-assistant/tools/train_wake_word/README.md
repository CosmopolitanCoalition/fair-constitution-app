# Train a wake word on a box

These files train one wake word model with the open tool microWakeWord
(https://github.com/kahrendt/microWakeWord). They follow the basic training notebook of that tool.
No account with an outside service is needed. The files run in one container, so nothing is installed on the box itself.

## What you need
- A box with Docker, 8 GB of memory and 40 GB of free disk. A Raspberry Pi 5 is enough when it does no other work.
  The run used 18 GB before its last download was complete. Do not run it on a box that other work shares.
- Time. On a Raspberry Pi 5 with no other work the run takes several hours. A stronger computer is faster.
- An internet connection. The run downloads the tools, room echo recordings, background sound and speech that is not the word.

## Start
```sh
mkdir -p ~/wake-word-work
docker run -d --name wake-word-train --cpus 3 \
  -e WAKE_PHRASE="computer" \
  -v ~/wake-word-work:/work -v "$PWD/voice-assistant/tools/train_wake_word":/tools:ro \
  python:3.11-bookworm nice -n 19 bash /tools/run.sh
tail -f ~/wake-word-work/train.log
```
- `WAKE_PHRASE` is the word as people say it. `WAKE_NAME` is the file name (default: the phrase in lower case).
- The run works in stages: apt, pip, psg, samples, rirs, audioset, fma, negatives, features, train.
  A finished stage leaves a file `.done-<stage>` in the work folder. A run that stopped goes on at the
  first stage that is not done: `docker start wake-word-train`.
- The log ends with the line `ALL-DONE`. The two model files are then in `~/wake-word-work/out/`.

## Use the model
1. Copy `out/<name>.tflite` and `out/<name>.json` to `~/.config/statecraft-voice/wakewords/` of the box.
2. Restart the loop: `systemctl --user restart statecraft-voice`.
3. Check it: `sh scripts/ops/room_proof.sh --feed --wake "Computer" --request "What time is it"`.
4. Remove the work: `docker rm -f wake-word-train`, then delete `~/wake-word-work` (the files belong to root: use sudo).

## Limits
- The spoken samples are made by a speech synthesizer. No recording of a person is used.
- The background sound and the speech that is not the word come from public data sets. Each set has its
  own licence, and some allow personal use only. Read the notes of the microWakeWord notebook before
  you give a model file to other people.
- State of this tool on 2026-12-22: the stages apt, pip, psg, samples, rirs, audioset and fma ran to the end
  on a Raspberry Pi 5, and three of the four downloads of the stage negatives. The run was then stopped
  because the box was shared and its disk became full. The stages features and train follow the notebook
  and have not run yet. No model file exists yet.
