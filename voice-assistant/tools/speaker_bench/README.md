# The speaker bench

These files measure speaker recognition methods on the processor of a small box (work row W-0976).
The report with the numbers is `docs/architecture/VOICE_SPEAKER_METHODS.md`.
No account with an outside service is needed. The bench runs in one container, so nothing is installed on the box itself.

## What it measures
For each method: the memory it uses, the time of one check, the time of an enrolment, and two error rates.
- False accept: a check of another person passes as this person.
- False reject: a check of the person does not pass. The screen then asks, as today.

A person enrols with three clips of 4 seconds, as the display does. A check is one clip of 3 seconds or of 1.5 seconds.
The people are put into households of four. Voices of one sex are closer, so households of one sex are counted apart.

## The methods
| Name | Model | Runs with |
|---|---|---|
| `resemblyzer` | Resemblyzer, the method of `statecraft_voice/speaker.py` today (https://github.com/resemble-ai/Resemblyzer) | PyTorch |
| `wespeaker-resnet34` | WeSpeaker ResNet34 (https://github.com/wenet-e2e/wespeaker) | sherpa-onnx |
| `campplus` | CAM++ of 3D-Speaker (https://github.com/modelscope/3D-Speaker) | sherpa-onnx |
| `titanet-small` | TitaNet small of NVIDIA NeMo (https://github.com/NVIDIA/NeMo) | sherpa-onnx |

The three ONNX model files come from the model page of sherpa-onnx
(https://github.com/k2-fsa/sherpa-onnx/releases/tag/speaker-recongition-models). Read the licence of a model
at its own project before you ship the file with a product.

## Run it on public voices
The public voices are LibriSpeech test-clean (https://www.openslr.org/12): 40 people who read books aloud,
licence CC BY 4.0. The download is 350 MB.

```sh
mkdir -p ~/speaker-bench
docker run -d --name speaker-bench --cpus 2 \
  -v ~/speaker-bench:/work -v "$PWD/voice-assistant/tools/speaker_bench":/tools:ro \
  python:3.11-bookworm bash /tools/run.sh
tail -f ~/speaker-bench/bench.log
```
- The stages are apt, pip, fetch, one `embed` for each method, and `score`. A run that stopped goes on at the
  first stage that is not done: `docker start speaker-bench`.
- The log ends with `ALL-DONE`. The numbers are in `~/speaker-bench/results-public.json`.
- `BENCH_THREADS` is the number of threads of one check (default 2). `BENCH_METHODS` names the methods.
- Disk: 3 GB. Memory: 1 GB. Time on a Raspberry Pi 5: about 30 minutes after the downloads.

## Run it on the voices of one household
```sh
sh voice-assistant/tools/speaker_bench/household.sh anna ben cara dan
```
Each person agrees on the screen, then reads 13 phrases (about two minutes). The recordings stay in
`~/speaker-bench/samples` on this box, in a folder only this account reads. The bench runs, prints the
numbers, and deletes every recording and every voice print of the run. When the bench stops before its end
the recordings stay and the command says how to go on or how to delete them. The numbers stay in `~/speaker-bench/results-household.json`.

## The changing phrase
`challenge.py` makes a phrase of three words that changes each time, and checks the answer that speech to
text wrote down. A recording made earlier holds other words, so it does not pass. `phrase_check.py`
measures this with the speech services of a box:

```sh
~/statecraft-voice/venv/bin/python voice-assistant/tools/speaker_bench/phrase_check.py voice-assistant 20
```
These two files are a design aid. They are not wired into the display.

## Limits
- LibriSpeech is clean speech read close to a microphone. A room microphone is harder. Measure the household
  before a threshold is used for an act.
- The bench does not change who may confirm an act by voice.
- Remove the work when you are done: `docker rm -f speaker-bench`, then delete `~/speaker-bench`
  (the files belong to root: use sudo).

## Tests
`python -m unittest tests.test_speaker_bench` from `voice-assistant/`: the error rates, the households, the
rule of the display, the changing phrase and the sample recorder. No model and no audio is needed.
