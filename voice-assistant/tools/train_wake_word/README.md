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
  own licence. The licence each data set page stated on 2026-12-23:

  | Stage | Data set | Licence on its page |
  |---|---|---|
  | rirs | https://huggingface.co/datasets/davidscripka/MIT_environmental_impulse_responses | unknown |
  | audioset | https://huggingface.co/datasets/agkphysics/AudioSet | CC BY 4.0 |
  | fma | https://huggingface.co/datasets/mchl914/fma_xsmall | MIT |
  | negatives | https://huggingface.co/datasets/kahrendt/microwakeword | CC BY-NC 4.0 (no commercial use) |

  The model file is trained with these sets. The owner of the node decides whether a model trained with
  the set of the stage negatives goes into public code. That decision is open.
- State of this tool on 2026-12-22: the stages apt, pip, psg, samples, rirs, audioset and fma ran to the end
  on a Raspberry Pi 5, and three of the four downloads of the stage negatives. The run was then stopped
  because the box was shared and its disk became full.
- State on 2026-12-23: a second run on a shared computer (7.8 GB of memory, another job with a virtual
  machine on the same disk). The stages apt, pip, psg, samples and rirs ran to the end. The stage pip took
  66 minutes and the stage audioset wrote 96 of 1,500 files in 6 minutes and then waited on the disk for
  more than one hour. The stages features and train follow the notebook and have not run yet.
  No model file exists yet. The rule above holds: run it on a box that does no other work.

## Put the model of the word "computer" into the program
The model of the word "computer" is part of the public code (ruling of 2026-12-23). When a run ends with `ALL-DONE`:
1. Copy `out/computer.tflite` and `out/computer.json` to `voice-assistant/wakewords/` of the repository.
2. Add the two files to `voice-assistant/NOTICE.md`, with the tool and the data sets of the table above.
3. Correct the line about the missing files in `voice-assistant/WAKE_WORD.md`.
4. Check the word on a box: `sh scripts/ops/room_proof.sh --feed --wake "Computer" --request "What time is it"`,
   and the same with `--wake "Hey Jarvis"`.
