#!/bin/bash
# Work row W-0743: trains a wake word model with microWakeWord. Read README.md of this folder first.
# The work is in stages. A stage that is done is skipped, so a run that stopped goes on where it stopped.
# The phrase is WAKE_PHRASE (default "computer"). The file name is WAKE_NAME (default: the phrase, lower case, _ for a space).
set -euo pipefail
cd /work
WAKE_PHRASE="${WAKE_PHRASE:-computer}"
WAKE_NAME="${WAKE_NAME:-$(printf '%s' "$WAKE_PHRASE" | tr 'A-Z ' 'a-z_' | tr -cd 'a-z0-9_')}"
TOOLS="${TOOLS:-/tools}"
exec >>/work/train.log 2>&1
say(){ echo "=== $(date -u +%FT%TZ) $*"; }
stage(){ [ -e "/work/.done-$1" ]; }
mark(){ touch "/work/.done-$1"; say "stage $1 done"; }
export PIP_DISABLE_PIP_VERSION_CHECK=1 HF_HUB_DISABLE_TELEMETRY=1 TF_CPP_MIN_LOG_LEVEL=2
if ! stage apt; then say apt; apt-get update -qq && apt-get install -y -qq unzip ffmpeg libsndfile1 >/dev/null; mark apt; fi
command -v ffmpeg >/dev/null || { apt-get update -qq && apt-get install -y -qq unzip ffmpeg libsndfile1 >/dev/null; }
[ -d /work/venv ] || python -m venv /work/venv
. /work/venv/bin/activate
if ! stage pip; then say pip
  pip install -q 'git+https://github.com/whatsnowplaying/audio-metadata@d4ebb238e6a401bb1a5aaaac60c9e2b3cb30929f'
  [ -d microWakeWord ] || git clone -q https://github.com/kahrendt/microWakeWord
  pip install -q -e ./microWakeWord
  pip install -q 'datasets<4' soundfile librosa scipy tqdm
  pip install -q torch==2.5.1 torchaudio==2.5.1 --index-url https://download.pytorch.org/whl/cpu || pip install -q torch==2.5.1 torchaudio==2.5.1
  pip install -q piper-phonemize-cross==1.2.1 || pip install -q piper-phonemize
  pip install -q webrtcvad-wheels
  pip freeze > /work/pip-freeze.txt
  mark pip
fi
if ! stage psg; then say piper-sample-generator
  [ -d piper-sample-generator ] || git clone -q https://github.com/rhasspy/piper-sample-generator
  (cd piper-sample-generator && git checkout -q v2.0.0 2>/dev/null || true; git log --oneline -1)
  mkdir -p piper-sample-generator/models
  wget -q -O piper-sample-generator/models/en_US-libritts_r-medium.pt 'https://github.com/rhasspy/piper-sample-generator/releases/download/v2.0.0/en_US-libritts_r-medium.pt'
  # The settings file of the voice is in the code of the generator, not in a release. Seen on 2026-12-23: the
  # v2.0.0 code holds no such file and the release address answers 404, which left an empty file and stopped
  # the next stage. An empty file is a failure of this stage.
  cfg=piper-sample-generator/models/en_US-libritts_r-medium.pt.json
  [ -s "$cfg" ] || wget -q -O "$cfg" 'https://raw.githubusercontent.com/rhasspy/piper-sample-generator/master/models/en_US-libritts_r-medium.pt.json'
  [ -s "$cfg" ]
  mark psg
fi
if ! stage samples; then say samples
  rm -rf generated_samples
  python piper-sample-generator/generate_samples.py "$WAKE_PHRASE" --max-samples 1500 --batch-size 50 --output-dir generated_samples
  n=$(ls generated_samples/*.wav | wc -l); say "samples: $n"; [ "$n" -ge 1000 ]
  mark samples
fi
if ! stage rirs; then say rirs; rm -rf mit_rirs; python "$TOOLS"/stage_rirs.py; mark rirs; fi
if ! stage audioset; then say audioset
  mkdir -p audioset audioset_16k
  wget -q -c -O audioset/00.parquet https://huggingface.co/datasets/agkphysics/AudioSet/resolve/main/data/bal_train/00.parquet
  python -c "import pyarrow" 2>/dev/null || pip install -q pyarrow
  python "$TOOLS"/stage_audioset.py audioset/00.parquet audioset_16k 1500
  say "audioset wavs: $(ls audioset_16k | wc -l)"; rm -rf audioset
  mark audioset
fi
if ! stage fma; then say fma
  mkdir -p fma fma_16k
  wget -q -c -O fma/fma_xs.zip https://huggingface.co/datasets/mchl914/fma_xsmall/resolve/main/fma_xs.zip
  (cd fma && unzip -q -o fma_xs.zip)
  find fma -name '*.mp3' | while read -r f; do o="fma_16k/$(basename "${f%.mp3}").wav"; [ -s "$o" ] || ffmpeg -nostdin -loglevel error -y -i "$f" -ac 1 -ar 16000 -sample_fmt s16 "$o" || true; done
  say "fma wavs: $(ls fma_16k | wc -l)"; rm -rf fma
  mark fma
fi
if ! stage negatives; then say negatives
  mkdir -p negative_datasets
  for f in dinner_party dinner_party_eval no_speech speech; do
    [ -d "negative_datasets/$f" ] && continue
    wget -q -c -O "negative_datasets/$f.zip" "https://huggingface.co/datasets/kahrendt/microwakeword/resolve/main/$f.zip"
    unzip -q -o "negative_datasets/$f.zip" -d negative_datasets && rm "negative_datasets/$f.zip"
    say "negative $f ready"
  done
  mark negatives
fi
if ! stage features; then say features; rm -rf generated_augmented_features; python "$TOOLS"/stage_features.py; mark features; fi
if ! stage train; then say train
  python "$TOOLS"/stage_config.py
  python -m microwakeword.model_train_eval --training_config=training_parameters.yaml --train 1 --restore_checkpoint 1 \
    --test_tf_nonstreaming 0 --test_tflite_nonstreaming 0 --test_tflite_nonstreaming_quantized 0 --test_tflite_streaming 0 \
    --test_tflite_streaming_quantized 1 --use_weights best_weights mixednet --pointwise_filters "64,64,64,64" \
    --repeat_in_block "1, 1, 1, 1" --mixconv_kernel_sizes '[5], [7,11], [9,15], [23]' --residual_connection "0,0,0,0" \
    --first_conv_filters 32 --first_conv_kernel_size 5 --stride 3
  ls -la trained_models/wakeword/tflite_stream_state_internal_quant/
  mark train
fi
mkdir -p out
cp trained_models/wakeword/tflite_stream_state_internal_quant/stream_state_internal_quant.tflite "out/$WAKE_NAME.tflite"
python "$TOOLS"/write_manifest.py "$WAKE_PHRASE" "$WAKE_NAME" out
say "model files: out/$WAKE_NAME.tflite out/$WAKE_NAME.json"
say ALL-DONE
