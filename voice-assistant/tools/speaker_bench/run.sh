#!/bin/bash
# Work row W-0976: the speaker bench, in one container. Read README.md of this folder first.
# The work is in stages. A stage that is done is skipped, so a run that stopped goes on where it stopped.
#   BENCH_THREADS   threads of one check (default 2: what a display has free beside its other work)
#   BENCH_METHODS   the methods (default: all four)
#   BENCH_SAMPLES   a folder under /work with recordings of one household (FOLDER/<person>/*.wav). Empty: the public voices.
set -euo pipefail
cd /work
TOOLS="${TOOLS:-/tools}"
THREADS="${BENCH_THREADS:-2}"
METHODS="${BENCH_METHODS:-resemblyzer wespeaker-resnet34 campplus titanet-small}"
SAMPLES="${BENCH_SAMPLES:-}"
exec >>/work/bench.log 2>&1
say(){ echo "=== $(date -u +%FT%TZ) $*"; }
stage(){ [ -e "/work/.done-$1" ]; }
mark(){ touch "/work/.done-$1"; say "stage $1 done"; }
export PIP_DISABLE_PIP_VERSION_CHECK=1
if ! stage apt; then say apt; apt-get update -qq && apt-get install -y -qq libsndfile1 >/dev/null; mark apt; fi
python -c "import soundfile" 2>/dev/null || { apt-get update -qq && apt-get install -y -qq libsndfile1 >/dev/null; }
[ -d /work/venv ] || python -m venv /work/venv
. /work/venv/bin/activate
if ! stage pip; then say pip
  pip install -q numpy soundfile sherpa-onnx
  pip install -q torch --index-url https://download.pytorch.org/whl/cpu || pip install -q torch
  pip install -q resemblyzer
  pip freeze > /work/pip-freeze.txt
  mark pip
fi
if [ -z "$SAMPLES" ]; then
  if ! stage fetch; then say fetch; python "$TOOLS"/bench.py fetch --work /work; mark fetch; fi
  for m in $METHODS; do
    say "embed $m"; python "$TOOLS"/bench.py embed --work /work --method "$m" --threads "$THREADS"
  done
  python "$TOOLS"/bench.py score --work /work
else
  if ! stage models; then say models; python - <<PY
import sys; sys.path.insert(0, "$TOOLS")
import bench, os
os.makedirs("/work/models", exist_ok=True)
for kind, file in bench.METHODS.values():
    if file: bench.download([bench.MODELS + file], "/work/models/" + file)
PY
  mark models; fi
  for m in $METHODS; do
    say "embed $m (household)"; python "$TOOLS"/bench.py embed --work /work --method "$m" --threads "$THREADS" --samples "/work/$SAMPLES"
  done
  python "$TOOLS"/bench.py score --work /work --samples "/work/$SAMPLES"
fi
say ALL-DONE
