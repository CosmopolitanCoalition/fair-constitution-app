# Speaker recognition methods for a room box: measured comparison (W-0976)

Date of the measurement: 2026-12-23. Status: research with numbers. No product code was changed by this document.

The question of the row: which speaker recognition method can tell the people of one household apart on the
processor of a small box, and can a voice confirm an act when a recording of that voice must not pass.

## How it was measured
- Box: Vinculum, a Raspberry Pi 5 (4 cores, 8 GB). Two threads for one check. Another job used the box at the
  same time (load 8 to 15), so the times below are upper values.
- Voices: LibriSpeech test-clean, 40 people (20 women, 20 men), licence CC BY 4.0
  (https://www.openslr.org/12). These are public voices. No voice of the household was used.
- Enrolment as the display does it: three clips of 4 seconds for each person.
- Checks: ten clips for each person, cut to 3 seconds and to 1.5 seconds. No check clip is an enrolment clip.
- Households: groups of four. "Mixed" is two women and two men. "Same" is four people of one sex.
  Each household is also tried with three people from outside it.
- Size of the test: 400 checks of members and 2,400 scores of other people for each row.
  With 400 checks, one error is 0.25 percent. A rate of 0 means "less than about 1 in 400", not zero.
- The tool: `voice-assistant/tools/speaker_bench/` (read its README.md). One command repeats the run.

## Result
| Method | Memory in use | Load time | One check of 3 s | Enrolment (12 s of speech) | Equal error rate, 3 s | Equal error rate, 1.5 s |
|---|---|---|---|---|---|---|
| Resemblyzer (the method of `statecraft_voice/speaker.py` today) | 459 MB | 25.7 s | 0.30 s | 1.04 s | 2.2 % | 3.5 % |
| WeSpeaker ResNet34 | 131 MB | 1.1 s | 0.41 s | 1.74 s | 0.25 % | 0.96 % |
| CAM++ (3D-Speaker) | 140 MB | 1.5 s | 0.16 s | 0.75 s | 0.27 % | 1.0 % |
| TitaNet small (NeMo) | 175 MB | 0.9 s | 0.13 s | 0.55 s | 0.98 % | 1.5 % |

The equal error rate is the point where false accepts and false rejects are equal. The values are for mixed
households. Households of one sex gave: Resemblyzer 2.75 %, WeSpeaker 0.21 %, CAM++ 0.25 %, TitaNet 1.25 % (3 s).

False rejects at the lowest threshold with no false accept in this test (3 second check, mixed households):

| Method | Threshold | False accept | False reject |
|---|---|---|---|
| Resemblyzer | 0.807 | 0 of 2,400 | 9.25 % |
| WeSpeaker ResNet34 | 0.475 | 0 of 2,400 | 1.0 % |
| CAM++ | 0.519 | 0 of 2,400 | 1.25 % |
| TitaNet small | 0.442 | 0 of 2,400 | 1.25 % |

The three ONNX methods run with sherpa-onnx (https://github.com/k2-fsa/sherpa-onnx, Apache-2.0). They need no
PyTorch on the box. Resemblyzer needs PyTorch.

## The method named: CAM++
- Its error at 3 seconds is equal to the best method within one check of 400.
- It is 2.6 times faster than WeSpeaker ResNet34 and uses a third of the memory of the method of today.
- It loads in 1.5 seconds. The method of today loads in 25.7 seconds on this box.
- Code licence of 3D-Speaker: Apache-2.0 (https://github.com/modelscope/3D-Speaker). The licence of the model
  file must be read at the project before the file is shipped with the product. That check is not done here.

### Threshold for the rule of the display
The display rule (`app/Services/Display/SpeakerGate.php`): the best member must reach the strong limit and lead
the next member by the margin. Otherwise the screen asks who it is.

CAM++ with a strong limit of 0.55 and a margin of 0.08:

| Check length | Member named right | Member named wrong | Screen asks | Outsider taken as a member |
|---|---|---|---|---|
| 3 s | 390 of 400 | 0 | 10 | 0 of 300 |
| 1.5 s | 347 of 400 | 0 | 53 | 0 of 300 |

- Strong limit 0.55: above the lowest limit with no false accept (0.519), with a small reserve.
- Weak limit 0.39: the limit with 1 percent false accept. Below it a voice is nobody's.
- Margin 0.08: unchanged.
- A check needs 3 seconds of speech. At 1.5 seconds the screen asks seven times more often.

**The limits of today do not fit another method.** The limits in `config/display.php` are 0.80, 0.55 and 0.08.
No measurement was found for them. With Resemblyzer at 0.80 the rule named 362 of 400 members right and the
screen asked 38 times (3 s). The scores of each method have their own scale: with CAM++ at 0.80 the rule
names only 173 of 400. A change of method must change the limits in the same step.

## A recording of the voice (replay)
A voice print cannot tell a live voice from a recording of the same voice. None of the four methods can.
The measure tried here is a phrase that changes each time:
- The box shows and says three words from fixed lists (1,280 phrases). The person says them.
- Speech to text writes down what it heard. The answer passes only with these three words, once, within 20 seconds.
- The voice print is taken from the same audio.

Measured on Vinculum with the speech services of the box (`phrase_check.py`, the voice of the box as speaker):
- The right phrase passed 20 of 20 times.
- A recording of an older phrase passed 0 of 400 times.
- Speech to text took 8.7 seconds in the middle case, on a box under load.

Limits of this measure:
- It stops a recording made earlier. It does not stop a voice that a program makes live from samples of the
  person. No method tested here detects that.
- The test voice was a synthetic voice with clear speech. A person in a room will fail more often.
- The phrase check is a design aid in the tool folder. It is not part of the display.

For these reasons the screen stays the fallback: a weak match, no match, a failed phrase or a refused act
goes to the tap on the screen, as today.

## Found during the work
- `statecraft_voice/speaker.py` loads Resemblyzer and treats every failure as "not installed". With PyTorch 2.16
  the load fails: PyTorch 2.6 and later refuse the old format of the weights file unless the caller asks for it.
  On the Pi 5 the model also stopped with "could not create a primitive" until the oneDNN path was switched off.
  The bench has both workarounds. The product does not. A fresh box with a current PyTorch gets no voice prints
  and reports nothing.
- Vinculum has no speaker model installed (no torch, no resemblyzer, no sherpa-onnx in the voice environment).
  Voice prints are off on that box.

## Not done
- No voice of the household was measured. `sh voice-assistant/tools/speaker_bench/household.sh <four names>`
  records four people (about two minutes each), runs the same bench and deletes the recordings.
- Room conditions (distance, noise, a television) were not measured. LibriSpeech is clean speech.
- The product was not changed to CAM++. That is a separate build step after the household numbers.

## The raw numbers
The run writes `results-public.json` (all rates and times) and `bench.log`. The file list of the tool folder:
`bench.py`, `score.py`, `challenge.py`, `phrase_check.py`, `record_samples.py`, `household.sh`, `run.sh`.

## The names of the speakers in a meeting (W-1119)
- The service `meeting-voices` of `docker-compose.voice-assistant.yml` tells the voices of one device apart. It uses
  the speaker model of `statecraft_voice/speaker.py`, so its numbers compare with the voice prints of the people.
  The two loading faults named above are repaired in that file.
- Start it with `docker compose --profile speakers up -d --build meeting-voices`. The build loads PyTorch from
  https://download.pytorch.org/whl/cpu and Resemblyzer from PyPI.
- Statecraft asks it at `CGA_SPEAKERS_HOST` and `CGA_SPEAKERS_PORT`. An empty host turns it off.
  `CGA_SPEAKERS_SAME` (0.72) is how near two voices must be to count as one. This value was not measured with
  the real model.
- A name is written only for a person who agreed on the page `/settings/voice-print`. The limits are those of the display.
